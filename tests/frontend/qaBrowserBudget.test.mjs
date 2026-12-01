import { test } from 'node:test';
import assert from 'node:assert/strict';
import { qaBrowserBudget } from '../Live/qa-browser-budget.mjs';

test('live QA browser survives multiple bounded transfer attempts and client abort', () => {
    const { clientMs, browserMs } = qaBrowserBudget(true);
    // Three 75-second attempts plus backoff for three separate operations.
    assert.ok(clientMs > 3 * (3 * 75_000 + 5_000 + 10_000));
    assert.ok(browserMs > clientMs);
    assert.ok(browserMs < 1_200_000);
});

test('synthetic QA retains its short client budget with browser cleanup grace', () => {
    const { clientMs, browserMs } = qaBrowserBudget(false);
    assert.equal(clientMs, 90_000);
    assert.ok(browserMs > clientMs);
    assert.ok(browserMs < 240_000);
});
