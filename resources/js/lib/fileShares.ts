export type FileShare = {
    id: number;
    name: string;
    kind: 'files' | 'folder';
    permission: 'viewer' | 'downloader';
    audience: 'link' | 'recipient';
    recipient_email?: string | null;
    url: string | null;
    expires_at: string | null;
    revoked_at: string | null;
    download_limit: number | null;
    download_count: number;
    password_protected: boolean;
};
export type ShareTarget = { kind: 'files'; name: string; file_ids: number[] } | { kind: 'folder'; name: string; directory_id: number };
export function localDateTime(date: Date): string {
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0,16);
}
export function shareStatus(share: FileShare, now = Date.now()): 'revoked' | 'expired' | 'exhausted' | 'active' {
    if (share.revoked_at) return 'revoked';
    if (share.expires_at && Date.parse(share.expires_at) <= now) return 'expired';
    if (share.download_limit !== null && share.download_count >= share.download_limit) return 'exhausted';
    return 'active';
}
