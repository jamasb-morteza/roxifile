export const TEXT_EDITOR_MAX_BYTES = 256 * 1024;
export const TEXT_EDITOR_PREVIEW_CHARS = 32 * 1024;
const extensions = new Set('txt md markdown json csv tsv log ini conf toml yaml yml xml html htm css js ts jsx tsx php py rs sh bash sql vue go c h cpp java rb'.split(' '));
const applicationTypes = new Set(['application/json','application/xml','application/javascript','application/x-httpd-php','application/x-sh','application/x-shellscript','application/x-yaml']);
const controls = /[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u;

export type TextSource = {name:string; size:number; mime_type:string};
export type TextDocument = {text:string; bom:boolean; newline:'\n'|'\r\n'|'\r'};

export function textEditable(file: TextSource): boolean {
    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';
    return file.name.includes('.') && extensions.has(extension) && !/[\x00-\x1f\x7f/\\]/u.test(file.name)
        && Number.isSafeInteger(file.size) && file.size > 0 && file.size <= TEXT_EDITOR_MAX_BYTES
        && (file.mime_type.startsWith('text/') || applicationTypes.has(file.mime_type));
}

export function decodeText(bytes: Uint8Array): TextDocument {
    if (!bytes.length || bytes.length > TEXT_EDITOR_MAX_BYTES) throw new Error('Unsupported size');
    const bom = bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf;
    const raw = new TextDecoder('utf-8', {fatal:true, ignoreBOM:true}).decode(bom ? bytes.subarray(3) : bytes);
    if (controls.test(raw)) throw new Error('Binary text');
    const endings = new Set(raw.match(/\r\n|\n|\r/g) ?? []);
    if (endings.size > 1) throw new Error('Mixed line endings');
    return {text:raw.replace(/\r\n|\r/g,'\n'),bom,newline:(endings.values().next().value ?? '\n') as TextDocument['newline']};
}

export function encodeText(document: TextDocument, text: string): Uint8Array<ArrayBuffer> {
    if (text.length > TEXT_EDITOR_MAX_BYTES || controls.test(text) || /[\uD800-\uDFFF]/u.test(text)) throw new Error('Invalid text');
    const bytes = new TextEncoder().encode((document.bom ? '\uFEFF' : '') + text.replace(/\r\n|\r|\n/g,document.newline));
    if (!text.length || !bytes.length || bytes.length > TEXT_EDITOR_MAX_BYTES) throw new Error('Unsupported size');
    return bytes;
}

export async function readTextSource(response: Response, size: number, checksum: string, signal: AbortSignal): Promise<TextDocument> {
    if (response.status !== 200 || !response.body || !Number.isSafeInteger(size) || size < 1 || size > TEXT_EDITOR_MAX_BYTES || !/^[a-f0-9]{64}$/.test(checksum)) {
        await response.body?.cancel().catch(()=>{});
        throw new Error('Invalid source');
    }
    const bytes = new Uint8Array(size);
    const reader = response.body.getReader();
    const abort = () => { void reader.cancel(signal.reason).catch(()=>{}); };
    signal.addEventListener('abort',abort,{once:true});
    let offset = 0;
    try {
        signal.throwIfAborted();
        while (true) {
            const {done,value} = await reader.read();
            signal.throwIfAborted();
            if (done) break;
            if (value.byteLength > size - offset) throw new Error('Unexpected size');
            bytes.set(value,offset);
            offset += value.byteLength;
        }
        if (offset !== size) throw new Error('Incomplete source');
        const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)), byte=>byte.toString(16).padStart(2,'0')).join('');
        signal.throwIfAborted();
        if (digest !== checksum) throw new Error('Checksum mismatch');
        return decodeText(bytes);
    } finally {
        signal.removeEventListener('abort',abort);
        await reader.cancel().catch(()=>{});
        reader.releaseLock();
    }
}

export type TextToken = {kind:'plain'|'keyword'|'string'|'number'|'comment'|'strong'|'emphasis'|'code'; text:string};
export type MarkdownBlock = {kind:'heading'|'paragraph'|'list'|'quote'|'code'|'rule'|'space'; level?:number; text:string};

export function markdownBlocks(text: string): MarkdownBlock[] {
    const result: MarkdownBlock[] = [];
    let fence: string | null = null;
    let code: string[] = [];
    for (const line of text.slice(0,TEXT_EDITOR_PREVIEW_CHARS).split('\n')) {
        const marker = line.match(/^\s*(`{3,}|~{3,})/);
        if (fence) {
            if (marker && marker[1][0] === fence[0] && marker[1].length >= fence.length && line.trim() === marker[1]) {
                result.push({kind:'code',text:code.join('\n')});
                fence = null;
                code = [];
            } else code.push(line);
            continue;
        }
        if (marker) { fence = marker[1]; continue; }
        const heading = line.match(/^\s{0,3}(#{1,6})\s+(.*)$/);
        const list = line.match(/^\s*(?:[-+*]|\d+\.)\s+(.*)$/);
        const quote = line.match(/^\s*>\s?(.*)$/);
        if (heading) result.push({kind:'heading',level:heading[1].length,text:heading[2]});
        else if (list) result.push({kind:'list',text:list[1]});
        else if (quote) result.push({kind:'quote',text:quote[1]});
        else if (/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)) result.push({kind:'rule',text:''});
        else result.push({kind:line.trim() ? 'paragraph' : 'space',text:line});
    }
    if (fence) result.push({kind:'code',text:code.join('\n')});
    return result;
}

export function markdownInline(text: string): TextToken[] {
    return tokenize(text, /(`[^`\n]+`|\*\*[^*\n]+\*\*|__[^_\n]+__|\*[^*\n]+\*|_[^_\n]+_)/g, value => {
        if (value.startsWith('`')) return {kind:'code',text:value.slice(1,-1)};
        if (value.startsWith('**') || value.startsWith('__')) return {kind:'strong',text:value.slice(2,-2)};
        return {kind:'emphasis',text:value.slice(1,-1)};
    });
}

function tokenize(text: string, pattern: RegExp, classify: (value:string)=>TextToken): TextToken[] {
    const result: TextToken[] = [];
    let offset = 0;
    for (const match of text.matchAll(pattern)) {
        if (match.index > offset) result.push({kind:'plain',text:text.slice(offset,match.index)});
        result.push(classify(match[0]));
        offset = match.index + match[0].length;
    }
    if (offset < text.length) result.push({kind:'plain',text:text.slice(offset)});
    return result;
}

// A bounded lexical preview, not a full language parser. Tokens are rendered
// using Vue text interpolation, never HTML or executable markup.
export function codeTokens(text: string): TextToken[] {
    return tokenize(text.slice(0,TEXT_EDITOR_PREVIEW_CHARS), /(?:\/\*[^]*?\*\/|\/\/[^\n]*|#[^\n]*|"(?:\\.|[^"\\\n])*"|'(?:\\.|[^'\\\n])*'|\b(?:true|false|null|undefined|const|let|var|function|return|class|public|private|protected|import|export|from|if|else|for|while|match|async|await|fn|use|struct|impl|def|try|catch|throw|new|SELECT|FROM|WHERE|INSERT|UPDATE|DELETE)\b|\b\d+(?:\.\d+)?\b)/g, value => ({
        kind: value.startsWith('//') || value.startsWith('/*') || value.startsWith('#') ? 'comment'
            : value.startsWith('"') || value.startsWith("'") ? 'string'
            : /^\d/.test(value) ? 'number' : 'keyword',
        text:value,
    }));
}
