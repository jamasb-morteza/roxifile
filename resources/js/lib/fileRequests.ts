export type FileRequestLink = {
    id:number; name:string; description:string|null; directory_id:number|null; connection_id:number|null;
    expires_at:string; revoked_at:string|null; max_files:number; max_file_mib:number; max_total_mib:number;
    submission_count:number; submitted_bytes:number; password_protected:boolean; url:string|null;
};
export type FileRequestSubmission = { id:number; filename:string; sender_name:string|null; size:number; created_at:string; status:string|null; progress:number|null; file_id:number|null; deleted_at:string|null; directory_id:number|null };
export type RequestConnection = {id:number; name:string; method:string};
export function fileRequestStatus(item: FileRequestLink, now = Date.now()): 'revoked'|'expired'|'exhausted'|'active' {
    if (item.revoked_at) return 'revoked';
    if (Date.parse(item.expires_at) <= now) return 'expired';
    if (item.submission_count >= item.max_files || item.submitted_bytes >= item.max_total_mib * 1048576) return 'exhausted';
    return 'active';
}
