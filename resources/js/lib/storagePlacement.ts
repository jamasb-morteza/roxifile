export const placementModes = ['none','contents','contents_and_metadata'] as const;
export type PlacementMode = typeof placementModes[number];
export const placementTypes = ['image','video','audio','pdf','document','spreadsheet','presentation','archive','text','other'] as const;
export type PlacementType = typeof placementTypes[number];
export type PlacementRule = {name:string;encryption_mode:PlacementMode;file_type:PlacementType|null;directory_id:number|null;min_bytes:number|null;max_bytes:number|null;destinations:number[]};
export type PlacementConnection = {id:number;name:string;available:boolean;method:string;encryption_mode:PlacementMode;remaining_bytes:number|null};
export type PlacementSnapshot = {revision:number;rules:PlacementRule[];connections:PlacementConnection[];connections_truncated:boolean;folders:{id:number;path:string}[];folders_truncated:boolean;remaining_bytes:number;max_upload_bytes:number};
export type PlacementFile = {name:string;type:string;size:number};
export type PlacementDecision = {index:number;connectionId:number|null;ruleIndex:number|null;bytes:number;reason:'matched'|'fallback'|'no-rule'|'unavailable'|'capacity'|'invalid'};

export function filePlacementType(mime:string):PlacementType {
    const type=mime.split(';',1)[0].trim().toLowerCase();
    if(type==='application/pdf')return 'pdf';
    if(type.startsWith('image/'))return 'image';
    if(type.startsWith('video/'))return 'video';
    if(type.startsWith('audio/'))return 'audio';
    if(['application/zip','application/x-zip-compressed','application/vnd.rar','application/x-rar-compressed','application/x-7z-compressed','application/x-tar','application/gzip','application/x-gzip','application/x-bzip2'].includes(type))return 'archive';
    if(['text/csv','application/vnd.ms-excel','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/vnd.oasis.opendocument.spreadsheet'].includes(type))return 'spreadsheet';
    if(['application/vnd.ms-powerpoint','application/vnd.openxmlformats-officedocument.presentationml.presentation','application/vnd.oasis.opendocument.presentation'].includes(type))return 'presentation';
    if(['application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/rtf','application/vnd.oasis.opendocument.text'].includes(type))return 'document';
    if(type.startsWith('text/')||['application/json','application/xml','application/javascript','application/x-php','application/x-sh','application/yaml'].includes(type))return 'text';
    return 'other';
}

export function planPlacement(snapshot:PlacementSnapshot,files:readonly PlacementFile[],directoryId:number|null,mode:PlacementMode,unlocked:readonly number[],encryptedSize:(size:number)=>number):PlacementDecision[] {
    const available=new Map(snapshot.connections.map(c=>[c.id,c]));
    const headroom=new Map(snapshot.connections.map(c=>[c.id,c.remaining_bytes??Infinity]));
    let remaining=snapshot.remaining_bytes;
    return files.map((file,index)=>{
        const failure=(reason:PlacementDecision['reason'],ruleIndex:number|null=null,bytes=0):PlacementDecision=>({index,connectionId:null,ruleIndex,bytes,reason});
        if(snapshot.connections_truncated||!placementModes.includes(mode)||!Number.isSafeInteger(file.size)||file.size<0||!Number.isSafeInteger(remaining)||remaining<0||
            (directoryId!==null&&!snapshot.folders.some(folder=>folder.id===directoryId)))return failure('invalid');
        let bytes:number;
        try{bytes=mode==='none'?file.size:encryptedSize(file.size);}catch{return failure('invalid');}
        if(!Number.isSafeInteger(bytes)||bytes<0)return failure('invalid');
        const ruleIndex=snapshot.rules.findIndex(rule=>rule.encryption_mode===mode&&(rule.directory_id===null||rule.directory_id===directoryId)&&
            (rule.file_type===null||rule.file_type===filePlacementType(file.type))&&(rule.min_bytes===null||file.size>=rule.min_bytes)&&(rule.max_bytes===null||file.size<=rule.max_bytes));
        if(ruleIndex<0)return failure('no-rule',null,bytes);
        const rule=snapshot.rules[ruleIndex];
        if(bytes>remaining)return failure('capacity',ruleIndex,bytes);
        let capacityBlocked=false;
        for(const [position,id] of rule.destinations.entries()){
            const destination=available.get(id);
            if(!destination||!destination.available||destination.encryption_mode!==mode||(mode!=='none'&&!unlocked.includes(id)))continue;
            const capacity=headroom.get(id)!;
            const maximum=Math.min(snapshot.max_upload_bytes,destination.method==='bot'?20*1024**2:Infinity);
            if(bytes>maximum||bytes>capacity){capacityBlocked=true;continue;}
            headroom.set(id,capacity-bytes);remaining-=bytes;
            return {index,connectionId:id,ruleIndex,bytes,reason:position===0?'matched':'fallback'};
        }
        // Never skip to a later rule or an unlisted chat.
        return failure(capacityBlocked?'capacity':'unavailable',ruleIndex,bytes);
    });
}
