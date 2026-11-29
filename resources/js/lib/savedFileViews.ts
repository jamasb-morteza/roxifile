export type FileCondition = { field: string; operator: string; value: string | number | boolean };
export type FileConditionMode = 'all' | 'any';
export type FileConditionGroup = { mode: FileConditionMode; conditions: FileConditionNode[] };
export type FileConditionNode = FileCondition | FileConditionGroup;
export const MAX_CONDITION_NODES = 20;
export const MAX_CONDITION_GROUP_DEPTH = 3;
export function isFileConditionGroup(node: FileConditionNode): node is FileConditionGroup {
    return 'conditions' in node;
}
export function countFileConditionNodes(nodes: FileConditionNode[]): number {
    return nodes.reduce((count, node) => count + 1 + (isFileConditionGroup(node) ? countFileConditionNodes(node.conditions) : 0), 0);
}
export function cloneFileConditionNodes(nodes: FileConditionNode[]): FileConditionNode[] {
    return nodes.map(node => isFileConditionGroup(node) ? { mode: node.mode, conditions: cloneFileConditionNodes(node.conditions) } : { ...node });
}
export const conditionOperators = {
    name: ['contains', 'not_contains', 'equals', 'not_equals'],
    description: ['contains', 'not_contains'],
    extension: ['equals', 'not_equals'],
    file_type: ['equals', 'not_equals'],
    mime_type: ['equals', 'not_equals'],
    size: ['gte', 'lte'],
    created_at: ['after', 'before', 'last_days'],
    updated_at: ['after', 'before', 'last_days'],
    tag: ['equals', 'not_equals'],
    tagged: ['equals'],
    telegram_connection_id: ['equals', 'not_equals'],
    status: ['equals', 'not_equals'],
} as const;
export function newFileCondition(field: keyof typeof conditionOperators = 'name'): FileCondition {
    return { field, operator: conditionOperators[field][0], value: field === 'tagged' ? false : field === 'size' ? 0 : field === 'file_type' ? 'pdf' : field === 'status' ? 'uploaded' : '' };
}
export type SavedFileFilters = {
    condition_mode: FileConditionMode;
    conditions: FileConditionNode[];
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
        condition_mode: 'all', conditions: [],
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
