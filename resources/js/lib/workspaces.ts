export const roles = ['viewer', 'downloader', 'uploader', 'editor', 'manager', 'owner'] as const;
export type WorkspaceRole = typeof roles[number];
export const permitsWorkspace = (role: WorkspaceRole, minimum: WorkspaceRole): boolean => roles.indexOf(role) >= roles.indexOf(minimum);
export type Workspace = { id: number; name: string; description: string | null; role: WorkspaceRole; connection_id: number | null; unread: number; available: boolean };
export type WorkspaceMember = { id: number; name: string; email?: string; role: WorkspaceRole };
export type WorkspaceFile = { id: number; name: string; description: string | null; mime_type: string; size: number; can_preview: boolean };
export type WorkspaceFolder = { id: number; name: string; effective_role?: WorkspaceRole };
export type WorkspaceEvent = { id: number; event: 'workspace_created'|'workspace_updated'|'workspace_archived'|'member_added'|'member_updated'|'member_removed'|'comment'|'folder_created'|'folder_renamed'|'folder_moved'|'folder_trashed'|'folder_access_changed'|'upload_requested'|'file_updated'|'file_trashed'|'file_previewed'|'file_downloaded'|'file_save_requested'|'file_comment_added'|'invitation_created'|'invitation_accepted'|'invitation_declined'|'invitation_revoked'; body: string | null; actor: string | null; created_at: string };
export type WorkspacePage<T> = { data: T[]; current_page: number; last_page: number; total: number };
export type WorkspaceFileComment = { id: number; parent_id: number | null; body: string; created_at: string; actor: string | null; parent_body: string | null };
export type WorkspaceCommentPage = { comments: WorkspaceFileComment[]; next_before: number | null };
export type WorkspaceInvitation = { id: number; role: Exclude<WorkspaceRole,'owner'>; expires_at: string };
export type ReceivedWorkspaceInvitation = WorkspaceInvitation & { workspace_name: string; owner_name: string };
export type PendingWorkspaceInvitation = WorkspaceInvitation & { name: string; email: string };
export type WorkspaceConnection = { id: number; name: string };

export async function workspaceRequest<T = unknown>(url: string, method = 'GET', data?: object | FormData, signal?: AbortSignal): Promise<T> {
    const token = decodeURIComponent(document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) ?? '');
    const multipart = data instanceof FormData;
    const response = await fetch(url, {
        method, credentials: 'same-origin', cache: 'no-store', signal,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token, ...(multipart ? {} : { 'Content-Type': 'application/json' }) },
        body: data === undefined ? undefined : multipart ? data : JSON.stringify(data),
    });
    if (!response.ok) {
        const error = await response.json().catch(() => ({}));
        const message = response.status === 422 && error.errors ? Object.values(error.errors).flat().join(' ') : error.message;
        throw new Error(message || 'Request failed (' + response.status + ')');
    }
    return response.status === 204 ? undefined as T : await response.json() as T;
}
