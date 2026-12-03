export type TransferCounters = {
    id: string;
    length: number;
    received: number;
    acknowledged: number;
    total_acknowledged?: number;
    generation: number;
    state: string;
    telegram_state: string;
};

export type TransferMetrics = {
    ingressRate: number | null;
    telegramRate: number | null;
    backlog: number;
    etaSeconds: number | null;
};

export function totalTusAck(row: TransferCounters): number {
    const total = row.total_acknowledged;
    return total !== undefined && Number.isSafeInteger(total) && total >= row.acknowledged && total <= row.received && total <= row.length
        ? total : row.acknowledged;
}
type Sample = { counters: TransferCounters; at: number };
const MAX_WINDOW_MS = 30000;

export function createTusTransferMetrics() {
    const history = new Map<string, Sample[]>();

    function update(rows: TransferCounters[], now: number): Map<string, TransferMetrics> {
        const ids = new Set(rows.map(row => row.id));
        for (const id of history.keys()) {
            if (!ids.has(id)) history.delete(id);
        }
        const metrics = new Map<string, TransferMetrics>();
        for (const row of rows) {
            let samples = history.get(row.id) ?? [];
            const last = samples.at(-1);
            if (last && (now <= last.at || now - last.at > MAX_WINDOW_MS ||
                row.generation !== last.counters.generation ||
                row.length !== last.counters.length ||
                row.received < last.counters.received ||
                row.acknowledged < last.counters.acknowledged ||
                totalTusAck(row) < totalTusAck(last.counters) ||
                (row.total_acknowledged === undefined) !== (last.counters.total_acknowledged === undefined))) samples = [];
            samples = samples.filter(sample => now - sample.at <= MAX_WINDOW_MS);
            const first = samples[0];
            const elapsed = first ? (now - first.at) / 1000 : 0;
            const terminal = row.state === 'retiring' || row.state === 'cleaned' ||
                ['failed', 'needs_review', 'published','cancelled'].includes(row.telegram_state) || row.state === 'cancelled';
            const ingressRate = !terminal && first && elapsed >= 1 && row.received < row.length
                ? (row.received - first.counters.received) / elapsed : null;
            const telegramRate = !terminal && first && elapsed >= 1 &&
                totalTusAck(row) < row.length && row.telegram_state === 'forwarding'
                ? (totalTusAck(row) - totalTusAck(first.counters)) / elapsed : null;
            // Do not predict publication or future ingress throughput. ETA applies
            // only to remaining Telegram bytes once all source bytes are present.
            const etaSeconds = row.received === row.length && telegramRate !== null && telegramRate > 0
                ? Math.ceil((row.length - totalTusAck(row)) / telegramRate) : null;
            metrics.set(row.id, { ingressRate, telegramRate, backlog: Math.max(0, row.received - totalTusAck(row)), etaSeconds });
            samples.push({ counters: { ...row }, at: now });
            history.set(row.id, samples.slice(-30));
        }
        return metrics;
    }

    return { update, reset: () => history.clear() };
}
