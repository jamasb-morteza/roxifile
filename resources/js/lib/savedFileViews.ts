export type SavedFileFilters = {
    q: string | null;
    description: string | null;
    file_type: string | null;
    mime_type: string | null;
    tag_ids: number[];
    tag_mode: 'any' | 'all' | 'none';
    telegram_connection_id: number | null;
    created_after: string | null;
    created_before: string | null;
    min_size: number | null;
    max_size: number | null;
    directory_id: number | null;
    scope: 'folder' | 'all';
    sort: string;
    direction: string;
};
export type SavedFileView = { id: number; name: string; kind: 'smart_folder' | 'saved_search'; filters: SavedFileFilters };

export function savedFileFilters(filters: Partial<SavedFileFilters>, directoryId: number | null): SavedFileFilters {
    return {
        q: filters.q || null, description: filters.description || null,
        file_type: filters.file_type || null, mime_type: filters.mime_type || null,
        tag_ids: [...new Set((filters.tag_ids ?? []).map(Number))], tag_mode: filters.tag_mode ?? 'any',
        telegram_connection_id: filters.telegram_connection_id ?? null,
        created_after: filters.created_after || null, created_before: filters.created_before || null,
        min_size: filters.min_size ?? null, max_size: filters.max_size ?? null,
        directory_id: filters.scope === 'folder' ? directoryId : null,
        scope: directoryId !== null && filters.scope === 'folder' ? 'folder' : 'all',
        sort: filters.sort ?? 'updated_at', direction: filters.direction ?? 'desc',
    };
}
