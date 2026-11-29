import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { moveSharedEntry } from '../../resources/js/lib/sharedPlaylists.ts';
test('shared ordering is immutable and respects bounds',()=>{
    const ids=[10,20,30];
    assert.deepEqual(moveSharedEntry(ids,20,-1),[20,10,30]);
    assert.deepEqual(moveSharedEntry(ids,20,1),[10,30,20]);
    assert.deepEqual(moveSharedEntry(ids,10,-1),ids);
    assert.deepEqual(moveSharedEntry(ids,100,1),ids);
    assert.deepEqual(ids,[10,20,30]);
});
test('shared playback uses scoped generated routes, not owner media URLs',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const show=read('resources/js/pages/shared-playlists/Show.vue');
    assert.match(show,/entriesRoutes.stream.url/);
    assert.match(show,/entriesRoutes.prepare.url/);
    assert.match(show,/revision:props.playlist.revision/);
    assert.doesNotMatch(show,/routes\/media\/chat-tracks|routes\/files\/download/);
    assert.match(read('resources/js/components/AppSidebar.vue'),/href: sharedPlaylistsIndex\(\)/);
    assert.equal((read('resources/js/pages/media/Index.vue').match(/router.get\(sharedPlaylistsIndex.url\(\)/g)??[]).length,2);
});
