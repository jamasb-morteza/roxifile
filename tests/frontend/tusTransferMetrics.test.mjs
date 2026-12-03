import test from 'node:test';
import assert from 'node:assert/strict';
import { createTusTransferMetrics } from '../../resources/js/lib/tusTransferMetrics.ts';

const row = { id: 'a', length: 10000, received: 2000, acknowledged: 1000, generation: 1, state: 'receiving', telegram_state: 'forwarding' };
test('independent sampled rates and backlog; ETA only after ingress completion', () => {
    const tracker = createTusTransferMetrics();
    assert.deepEqual(tracker.update([row], 1000).get('a'), { ingressRate: null, telegramRate: null, backlog: 1000, etaSeconds: null });
    assert.deepEqual(tracker.update([{ ...row, received: 4000, acknowledged: 2000 }], 6000).get('a'), { ingressRate: 400, telegramRate: 200, backlog: 2000, etaSeconds: null });
    const final = tracker.update([{ ...row, received: 10000, acknowledged: 5000 }], 11000).get('a');
    assert.deepEqual(final, { ingressRate: null, telegramRate: 400, backlog: 5000, etaSeconds: 13 });
});
test('generation rollback, stale samples, terminal state and removal invalidate measurements', () => {
    const tracker = createTusTransferMetrics();
    tracker.update([row], 1000);
    const reset = tracker.update([{ ...row, generation: 2, acknowledged: 0 }], 6000).get('a');
    assert.equal(reset.telegramRate, null);
    assert.equal(tracker.update([{ ...row, generation: 2 }], 40000).get('a').telegramRate, null);
    assert.equal(tracker.update([{ ...row, generation: 2, telegram_state: 'failed' }], 45000).get('a').telegramRate, null);
    tracker.update([], 46000);
    assert.equal(tracker.update([row], 47000).get('a').ingressRate, null);
});
test('retry and finalization do not promise a completion time', () => {
    const tracker = createTusTransferMetrics();
    tracker.update([{ ...row, received: 10000 }], 1000);
    for (const state of ['retrying', 'finalizing', 'needs_review']) {
        const metrics = tracker.update([{ ...row, received: 10000, acknowledged: 5000, telegram_state: state }], 6000).get('a');
        assert.equal(metrics.etaSeconds, null);
    }
});

test('out-of-order ACK rates use unique total bytes, not cursor jumps',()=>{
    const tracker=createTusTransferMetrics();
    tracker.update([{...row,total_acknowledged:1500}],1000);
    const later=tracker.update([{...row,received:5000,acknowledged:1000,total_acknowledged:3000}],6000).get('a');
    assert.equal(later.telegramRate,300);assert.equal(later.backlog,2000);
    // Folding already-acknowledged parts must not count them a second time.
    const folded=tracker.update([{...row,received:5000,acknowledged:3000,total_acknowledged:3000}],11000).get('a');
    assert.equal(folded.telegramRate,150);
    assert.equal(tracker.update([{...row,generation:2,total_acknowledged:0,acknowledged:0}],16000).get('a').telegramRate,null);
});
