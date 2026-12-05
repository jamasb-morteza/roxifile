export const optionalColumns = ['chat', 'file_type', 'size', 'created_at', 'updated_at'] as const;
export type OptionalColumn = typeof optionalColumns[number];
export type FileManagerView = {view:'list'|'grid';density:'compact'|'comfortable';columns:OptionalColumn[]};

export function defaultFileManagerView():FileManagerView {
    return {view:'grid',density:'comfortable',columns:[...optionalColumns]};
}

type PreferencesStorage = Pick<Storage,'getItem'|'setItem'>;

function storageKey(account:number):string {
    if(!Number.isSafeInteger(account)||account<1)throw new Error('Invalid account');
    return 'roxifile.files.view.v2.'+account;
}

export function readFileManagerView(storage:PreferencesStorage,account:number):FileManagerView {
    const defaults=defaultFileManagerView();
    try{
        const value:unknown=JSON.parse(storage.getItem(storageKey(account))??'null');
        if(!value||typeof value!=='object'||Array.isArray(value))return defaults;
        const row=value as Record<string,unknown>;
        return {
            view:row.view==='list'||row.view==='grid'?row.view:defaults.view,
            density:row.density==='compact'||row.density==='comfortable'?row.density:defaults.density,
            columns:Array.isArray(row.columns)?optionalColumns.filter(column=>(row.columns as unknown[]).includes(column)):defaults.columns,
        };
    }catch{return defaults;}
}

export function writeFileManagerView(storage:PreferencesStorage,account:number,value:FileManagerView):void {
    try{storage.setItem(storageKey(account),JSON.stringify({view:value.view,density:value.density,columns:optionalColumns.filter(column=>value.columns.includes(column))}));}catch{/* Preferences are optional. */}
}

/** Range order is the currently displayed files, never global file IDs. */
export function selectFileRange(pageIds:readonly number[],selected:readonly number[],anchor:number|null,target:number,range:boolean,additive:boolean,checked?:boolean):number[] {
    if(!pageIds.includes(target))return selected.filter(id=>pageIds.includes(id));
    const visible=new Set(pageIds);
    const previous=selected.filter(id=>visible.has(id));
    if(range){
        const from=anchor===null?-1:pageIds.indexOf(anchor),to=pageIds.indexOf(target);
        const span=from<0?[target]:pageIds.slice(Math.min(from,to),Math.max(from,to)+1);
        return additive?[...new Set([...previous,...span])]:span;
    }
    const next=new Set(previous);
    if(checked??!next.has(target))next.add(target);else next.delete(target);
    return [...next];
}

export type EntryKey = `f:${number}`|`d:${number}`;
export type NavigationRect = {key:EntryKey;left:number;top:number;width:number;height:number};

/** Spatial grid movement uses the rendered row geometry; RTL follows physical arrows. */
export function nextEntry(entries:readonly NavigationRect[],current:EntryKey,key:string,grid:boolean,rtl:boolean):EntryKey|null {
    const index=entries.findIndex(entry=>entry.key===current);
    if(index<0||!entries.length)return null;
    if(key==='Home')return entries[0].key;
    if(key==='End')return entries.at(-1)!.key;
    if(!grid){
        if(key==='ArrowUp')return entries[Math.max(0,index-1)].key;
        if(key==='ArrowDown')return entries[Math.min(entries.length-1,index+1)].key;
        return null;
    }
    if(key==='ArrowLeft'||key==='ArrowRight'){
        const step=(key==='ArrowRight'?1:-1)*(rtl?-1:1);
        return entries[Math.max(0,Math.min(entries.length-1,index+step))].key;
    }
    if(key!=='ArrowUp'&&key!=='ArrowDown')return null;
    const source=entries[index],direction=key==='ArrowDown'?1:-1;
    const candidates=entries.filter(entry=>(entry.top-source.top)*direction>2);
    if(!candidates.length)return current;
    const rowDistance=Math.min(...candidates.map(entry=>Math.abs(entry.top-source.top)));
    const center=source.left+source.width/2;
    return candidates.filter(entry=>Math.abs(Math.abs(entry.top-source.top)-rowDistance)<2)
        .sort((a,b)=>Math.abs(a.left+a.width/2-center)-Math.abs(b.left+b.width/2-center))[0].key;
}
