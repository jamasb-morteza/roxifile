export type SharedPlaylist = { id:number; name:string; description:string|null; visibility:'private'|'unlisted'|'public'; expires_at:string|null; url:string; allow_guests:boolean; guest_url:string|null; cover_url:string|null };
export type SharedPlaylistDetail = SharedPlaylist & {role:'owner'|'collaborator'|'listener'; member:boolean; revision:number; expired:boolean; following:boolean; liked:boolean; likes:number; followers:number};
export type SharedEntry = {id:number;name:string;mime_type:string;contributor_id:number;contributor:string;allow_copy:boolean;kind:'file'|'chat'};
export type SharedCandidate = {kind:'file'|'chat';id:number;name:string;mime_type:string};
export type SourcePlaylist = {id:number;name:string};
export function moveSharedEntry(ids:number[], id:number, delta:-1|1):number[] {
    const next=[...ids]; const index=next.indexOf(id);
    if(index<0 || index+delta<0 || index+delta>=next.length) return next;
    [next[index],next[index+delta]]=[next[index+delta],next[index]];
    return next;
}
