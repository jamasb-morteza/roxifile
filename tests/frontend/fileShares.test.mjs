import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { shareStatus } from '../../resources/js/lib/fileShares.ts';
test('share statuses distinguish revoked, expired, exhausted and active links', () => {
    const share = { revoked_at: null, expires_at: null, download_count: 0, download_limit: null };
    const now = Date.parse('2026-11-29T00:00:00Z');
    assert.equal(shareStatus(share, now), 'active');
    assert.equal(shareStatus({ ...share, revoked_at: '2026-11-28' }, now), 'revoked');
    assert.equal(shareStatus({ ...share, expires_at: '2026-11-28' }, now), 'expired');
    assert.equal(shareStatus({ ...share, download_count: 2, download_limit: 2 }, now), 'exhausted');
});
test('file and folder context menus and bulk selection connect to the share dialog', () => {
    const page = readFileSync(new URL('../../resources/js/pages/files/Index.vue', import.meta.url), 'utf8');
    assert.equal((page.match(/@share="shareEntry\(dir, 'directory'\)"/g) ?? []).length, 2);
    assert.equal((page.match(/@share="shareEntry\(file, 'file'\)"/g) ?? []).length, 2);
    assert.match(page, /@click="shareSelected"/);
    assert.match(page, /<FileShareDialog v-model:open="shareOpen"/);
});
