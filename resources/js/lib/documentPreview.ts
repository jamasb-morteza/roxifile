export const PDF_MAX_BYTES = 16 * 1024 * 1024;
export const PDF_MAX_PAGES = 100;
export const PDF_THUMBNAIL_BATCH = 6;
export const PDF_MAX_TEXT_BYTES = 512 * 1024;

export function pdfOperationId(url:string,expectedPath:string,origin:string):number|null {
    try {
        const candidate=new URL(url,origin),expected=new URL(expectedPath,origin);
        if(candidate.origin!==origin||expected.origin!==origin||candidate.pathname!==expected.pathname||
            !['http:','https:'].includes(candidate.protocol)||candidate.username||candidate.password)return null;
        const ids=candidate.searchParams.getAll('operation_id');
        if(ids.length!==1||!/^[1-9][0-9]*$/.test(ids[0]))return null;
        const id=Number(ids[0]);return Number.isSafeInteger(id)?id:null;
    } catch {return null;}
}

export type PdfInfo = {pages:number;checksum:string};
export function validPdfInfo(value:unknown):value is PdfInfo {
    if(!value||typeof value!=='object')return false;
    const info=value as PdfInfo;
    return Number.isInteger(info.pages)&&info.pages>=1&&info.pages<=PDF_MAX_PAGES&&typeof info.checksum==='string'&&/^[a-f0-9]{64}$/.test(info.checksum);
}
export function normalizePage(value:unknown,pages:number):number|null {
    const page=typeof value==='number'?value:typeof value==='string'&&/^\d+$/.test(value.trim())?Number(value):NaN;
    return Number.isSafeInteger(page)&&page>=1&&page<=pages?page:null;
}
export function searchDocument(pages:readonly string[],query:string):{page:number;matches:number}[] {
    const needle=query.trim().normalize('NFC').toLowerCase();
    if(!needle||needle.length>128||pages.length>PDF_MAX_PAGES)return [];
    return pages.flatMap((page,index)=>{
        const text=page.normalize('NFC').toLowerCase();
        let offset=0,matches=0;
        while(matches<1000){
            const at=text.indexOf(needle,offset);
            if(at<0)break;
            matches++;offset=at+needle.length;
        }
        return matches?[{page:index+1,matches}]:[];
    });
}

type ResumeEntry={id:number;checksum:string;page:number};
type ResumeStorage=Pick<Storage,'getItem'|'setItem'>;
function key(account:number):string {
    if(!Number.isSafeInteger(account)||account<1)throw new Error('Invalid account');
    return 'roxifile.pdf.resume.v1.'+account;
}
function entries(storage:ResumeStorage,account:number):ResumeEntry[] {
    const raw=storage.getItem(key(account));
    if(!raw||raw.length>32768)return [];
    const rows:unknown=JSON.parse(raw);
    if(!Array.isArray(rows))return [];
    return rows.filter(row=>row&&Number.isSafeInteger(row.id)&&row.id>0&&typeof row.checksum==='string'&&/^[a-f0-9]{64}$/.test(row.checksum)&&normalizePage(row.page,PDF_MAX_PAGES)!==null&&typeof row.page==='number').slice(0,100);
}
export function resumeDocument(storage:ResumeStorage,account:number,id:number,info:PdfInfo):number {
    try {const entry=entries(storage,account).find(row=>row.id===id&&row.checksum===info.checksum);return normalizePage(entry?.page,info.pages)??1;}
    catch{return 1;}
}
export function rememberDocument(storage:ResumeStorage,account:number,id:number,info:PdfInfo,page:number|null):void {
    try {
        if(!Number.isSafeInteger(id)||id<1||!validPdfInfo(info))return;
        const old=entries(storage,account).filter(row=>row.id!==id);
        if(page!==null&&normalizePage(page,info.pages)!==null)old.unshift({id,checksum:info.checksum,page});
        storage.setItem(key(account),JSON.stringify(old.slice(0,100)));
    }catch{/* Local resume is optional; no document text is persisted. */}
}
