import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { permitsWorkspace, roles } from '../../resources/js/lib/workspaces.ts';

test('workspace capabilities are cumulative with owner at the highest rank', () => {
    for (const [index, role] of roles.entries()) {
        for (const [required, minimum] of roles.entries()) {
            assert.equal(permitsWorkspace(role, minimum), index >= required);
        }
    }
});
test('workspace screens link through generated routes and expose role-gated controls', () => {
    const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
    const page = read('resources/js/pages/workspaces/Show.vue');
    assert.match(page, /v-if="canUpload"/);
    assert.match(page, /v-if="canEdit"/);
    assert.match(page, /v-if="canDownload"/);
    assert.match(page, /v-if="canManage"/);
    assert.match(page, /filesRoutes.download.url/);
    assert.match(read('resources/js/components/AppSidebar.vue'), /href: workspacesIndex\(\)/);
    assert.match(read('resources/js/pages/files/Index.vue'), /@workspace="\s*router\.get\(workspacesIndex\.url\(\)/);
});
