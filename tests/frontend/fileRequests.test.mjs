import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileRequestStatus } from '../../resources/js/lib/fileRequests.ts';
test('request status includes both count and aggregate-byte exhaustion', () => {
    const now = Date.parse('2026-11-29T00:00:00Z');
    const link = {expires_at:'2026-12-01T00:00:00Z',revoked_at:null,max_files:2,max_total_mib:1,submission_count:0,submitted_bytes:0};
    assert.equal(fileRequestStatus(link,now),'active');
    assert.equal(fileRequestStatus({...link,submission_count:2},now),'exhausted');
    assert.equal(fileRequestStatus({...link,submitted_bytes:1048576},now),'exhausted');
    assert.equal(fileRequestStatus({...link,expires_at:'2026-11-28'},now),'expired');
    assert.equal(fileRequestStatus({...link,revoked_at:'2026-11-28'},now),'revoked');
});
test('file request actions are available from the sidebar and both folder views', () => {
    const read = path => readFileSync(new URL('../../'+path, import.meta.url),'utf8');
    assert.match(read('resources/js/components/AppSidebar.vue'), /href: fileRequestsIndex\(\)/);
    assert.equal((read('resources/js/pages/files/Index.vue').match(/@file-request="\s*router\.get\(fileRequestsIndex\.url\(\)/g)??[]).length,2);
    const page = read('resources/views/public-file-request.blade.php');
    assert.match(page,/public-file-requests.submit/);
    assert.match(page,/public-file-requests.status/);
    assert.doesNotMatch(page,/public-shares.download|files.download/);
});
