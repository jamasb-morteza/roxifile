import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
test('public share saves only through authenticated scoped endpoints with a request ID',()=>{
    const page=read('resources/views/public-share.blade.php');
    assert.match(page, /@if \(\$canSave\)/);
    assert.match(page,/shared-copies.link/);
    assert.match(page,/shared-copies.options/);
    assert.match(page,/request_id:requestId/);
    assert.match(page,/file-operations.index/);
});
test('workspace save button is download-role gated and targets the recipient library',()=>{
    const page=read('resources/js/pages/workspaces/Show.vue');
    assert.match(page,/v-if="canDownload"[^>]*Save to my library/);
    const dialog=read('resources/js/components/SaveSharedFileDialog.vue');
    assert.match(dialog,/routes.workspace.url/);
    assert.match(dialog,/routes.options.url/);
    assert.match(dialog,/request_id:requestId.value/);
});
