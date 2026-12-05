import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { textEditable, decodeText, encodeText, readTextSource, markdownBlocks, markdownInline, codeTokens, TEXT_EDITOR_MAX_BYTES } from '../../resources/js/lib/textEditor.ts';

const encoder=new TextEncoder();
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');

test('strict UTF-8 round trip preserves BOM and original newline style',()=>{
    for(const text of ['hello\nمتن\n','hello\r\nمتن\r\n','hello\rمتن\r','\uFEFFhello\r\nمتن','😀\nhello']){
        const bytes=encoder.encode(text);
        const doc=decodeText(bytes);
        assert.deepEqual(encodeText(doc,doc.text),bytes);
    }
    const doc=decodeText(encoder.encode('a\r\nb'));
    assert.deepEqual(encodeText(doc,'x\ny'),encoder.encode('x\r\ny'));
    assert.throws(()=>decodeText(new Uint8Array([0xff])));
    assert.throws(()=>decodeText(new Uint8Array([0])));
    assert.throws(()=>decodeText(encoder.encode('a\rb\nc')));
    assert.throws(()=>encodeText(doc,'\uD800'));
    assert.throws(()=>encodeText(doc,''));
    assert.throws(()=>encodeText(doc,'a'.repeat(TEXT_EDITOR_MAX_BYTES+1)));
    assert.throws(()=>encodeText(doc,'😀'.repeat(TEXT_EDITOR_MAX_BYTES/2)));
});

test('editor admits only bounded supported text types and safe names',()=>{
    assert.equal(textEditable({name:'notes.md',size:10,mime_type:'text/plain'}),true);
    assert.equal(textEditable({name:'data.json',size:10,mime_type:'application/json'}),true);
    for(const file of [
        {name:'a.exe',size:1,mime_type:'text/plain'},
        {name:'../notes.md',size:1,mime_type:'text/plain'},
        {name:'a.txt',size:1,mime_type:'image/png'},
        {name:'a.txt',size:0,mime_type:'text/plain'},
        {name:'a.txt',size:TEXT_EDITOR_MAX_BYTES+1,mime_type:'text/plain'},
    ]) assert.equal(textEditable(file),false);
});

test('verified download rejects altered, truncated, oversized, partial and cancelled sources',async()=>{
    const bytes=encoder.encode('abc');
    const signal=new AbortController().signal;
    assert.equal((await readTextSource(new Response(bytes),bytes.length,hash(bytes),signal)).text,'abc');
    for(const response of [new Response('abd'),new Response('ab'),new Response('abcd'),new Response('abc',{status:206})]){
        await assert.rejects(readTextSource(response,3,hash(bytes),signal));
    }
    const abort=new AbortController();abort.abort();
    await assert.rejects(readTextSource(new Response(bytes),3,hash(bytes),abort.signal),{name:'AbortError'});
});

test('markdown subset is structured but hostile HTML and external URLs remain literal text',async()=>{
    const payload='# Heading\n**bold** and *italic*\n- list\n> quote\n<script>alert(1)</script>\n![image](https://example.invalid/a)\n```js\nconst x = 1;\n```';
    const blocks=markdownBlocks(payload);
    assert.equal(blocks[0].kind,'heading');
    assert.equal(blocks[2].kind,'list');
    assert.equal(blocks[3].kind,'quote');
    assert.equal(blocks[4].text,'<script>alert(1)</script>');
    assert.equal(blocks[5].text,'![image](https://example.invalid/a)');
    assert.deepEqual(blocks[6],{kind:'code',text:'const x = 1;'});
    assert.deepEqual(markdownInline('**bold** and *italic*'),[{kind:'strong',text:'bold'},{kind:'plain',text:' and '},{kind:'emphasis',text:'italic'}]);
    const component=await readFile(new URL('../../resources/js/components/FileTextEditor.vue',import.meta.url),'utf8');
    assert.doesNotMatch(component,/v-html|innerHTML|<iframe|<img\b/);
    assert.match(component,/\{\{ token\.text \}\}/);
});

test('code highlighting is bounded and keeps literal token text unchanged',()=>{
    const source='const x = "hello"; // comment\nreturn 42;';
    const tokens=codeTokens(source);
    assert.equal(tokens.map(token=>token.text).join(''),source);
    assert.deepEqual(tokens.filter(token=>token.kind!=='plain').map(token=>token.kind),['keyword','string','comment','keyword','number']);
    assert.equal(codeTokens('x'.repeat(100000)).map(token=>token.text).join('').length,32768);
});

test('editor retries the same upload request after response loss and retains a completed independent file after a linking conflict',async()=>{
    const { runInNewContext } = await import('node:vm');
    const ts = (await import('typescript')).default;
    const source=await readFile(new URL('../../resources/js/components/FileTextEditor.vue',import.meta.url),'utf8');
    const start=source.indexOf('async function save()');
    const end=source.indexOf('\n}',start)+2;
    const script=ts.transpileModule(source.slice(start,end)+'\nthis.save=save;', {compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText;
    const calls=[];
    let reserveAttempts=0;
    let published=false;
    const response={operation_id:10,file_id:20,status:'completed',published:false};
    const context={
        props:{fileId:1},busy:{value:false},original:{value:decodeText(encoder.encode('old'))},
        source:{value:{name:'notes.md',checksum:hash(encoder.encode('old'))}},draft:{value:'edited'},
        dirty:{value:true},byteCount:{value:6},submission:{value:undefined},receipt:{value:undefined},
        account:{value:1},editorEpoch:'epoch',browserLogoutEpoch:()=> 'epoch',
        revision:{value:0},message:{value:''},progress:{value:0},encodeText,
        crypto:{randomUUID:()=> '00000000-0000-4000-8000-000000000001'},
        start:()=>({signal:new AbortController().signal,valid:()=>true}),
        AbortSignal,FormData,File,Number,csrf:()=>'',t:value=>value,
        edits:{store:{url:()=>'/store'},publish:{url:()=>'/publish'}},
        emit:event=>calls.push(event),
        fetch:async(url,options)=>{
            if(url==='/store'){
                calls.push([url,options.body.get('request_id'),await options.body.get('file').text(),options.body.get('expected_revision')]);
                if(++reserveAttempts===1) throw new Error('lost response');
                return {status:202,ok:true,json:async()=>response};
            }
            calls.push([url]);
            return published?{status:200,ok:true,json:async()=>({...response,published:true})}:{status:409,ok:false};
        },
    };
    runInNewContext(script,context);
    await context.save();
    assert.equal(context.message.value,'Save interrupted. Resume using the same request; your draft is still here.');
    await context.save();
    assert.deepEqual(calls[0],calls[1]);
    assert.deepEqual(calls[1].slice(2),['edited','0']);
    assert.equal(context.receipt.value.file_id,20);
    assert.equal(context.message.value,'The edited file is stored separately. Version linking was blocked; use Version history to resolve the conflict.');
    assert.equal(context.draft.value,'edited');
    published=true;
    await context.save();
    assert.equal(reserveAttempts,2);
    assert.deepEqual(calls.slice(-3),[['/publish'],'saved','close']);
    assert.equal(context.submission.value,undefined);
    assert.equal(context.original.value.text,'edited');
});
