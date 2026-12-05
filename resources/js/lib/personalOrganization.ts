import { store } from '@/routes/file-organizer';

export type Collection = {id:number;name:string};
export type PinnedFolder = {id:number;name:string;path:string};
export type Organization = {starred_file_ids:number[];starred_directory_ids:number[];pins:PinnedFolder[];collections:Collection[]};
export type OrganizationCommand =
    | {operation:'star_files';file_ids:number[];enabled:boolean}
    | {operation:'star_directory'|'pin_directory';directory_id:number;enabled:boolean}
    | {operation:'record_open';file_ids:number[]}
    | {operation:'create_collection';name:string;file_ids?:number[]}
    | {operation:'rename_collection';collection_id:number;name:string}
    | {operation:'delete_collection';collection_id:number}
    | {operation:'add_files'|'remove_files';collection_id:number;file_ids:number[]}
    | {operation:'clear_recent'};
export const emptyOrganization = ():Organization => ({starred_file_ids:[],starred_directory_ids:[],pins:[],collections:[]});

export function canOrganizeFile(file:{status:string;encryption_mode:string;encryption_header:string|null;metadata_protected:boolean;connection_id:number|null}):boolean {
    return file.status==='uploaded' && file.encryption_mode==='none' && file.encryption_header===null && !file.metadata_protected && file.connection_id!==null;
}
export async function changeOrganization(command:OrganizationCommand,scope:string,signal:AbortSignal):Promise<Organization> {
    if(!/^[a-f0-9]{64}$/.test(scope))throw new Error('Invalid account scope');
    const csrf=decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)??'');
    const response=await fetch(store.url(),{
        method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf,'X-Roxifile-Offline-Scope':scope},
        body:JSON.stringify(command),cache:'no-store',redirect:'error',signal:AbortSignal.any([signal,AbortSignal.timeout(30000)]),
    });
    if(!response.ok)throw new Error('Organization update failed');
    const result=await response.json() as {organization:Organization};
    if(!result.organization)throw new Error('Invalid response');
    return result.organization;
}
