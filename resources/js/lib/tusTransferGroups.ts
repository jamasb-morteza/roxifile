export const tusGroups = ['active', 'completed', 'failed', 'cancelled'] as const;
export type TusGroup = (typeof tusGroups)[number];
export type TusFilter = 'all' | TusGroup;

type StatusRow = { state: string; telegram_state: string; received: number; acknowledged: number; length: number; publication_confirmed?: boolean };

export function tusGroup(row: StatusRow): TusGroup {
    // A confirmed publication is completion, not just 100% ingress or ACK.
    if (row.publication_confirmed !== false && row.telegram_state === 'published' && row.received === row.length && row.acknowledged === row.length && row.length > 0) return 'completed';
    // Retirement includes automatic expiry and deferred cleanup. Only an
    // explicit terminal status may enter the cancelled group.
    if (row.state === 'cancelled' || row.telegram_state === 'cancelled') return 'cancelled';
    if (row.state === 'retiring') return 'active';
    if (['receiving','received'].includes(row.state) &&
        ['waiting','forwarding','retrying','parts_ready','finalizing','reconciling'].includes(row.telegram_state)) return 'active';
    // Unknown or contradictory states require attention, never completion.
    return 'failed';
}

export function groupTusTransfers<T extends StatusRow>(rows: readonly T[]): Record<TusGroup, T[]> {
    const groups: Record<TusGroup,T[]> = {active:[],completed:[],failed:[],cancelled:[]};
    for (const row of rows) groups[tusGroup(row)].push(row);
    return groups;
}
