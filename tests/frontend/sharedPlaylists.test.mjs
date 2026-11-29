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
    const media = read('resources/js/pages/media/Index.vue');
    assert.match(media,/router.get\(sharedPlaylistsIndex.url\(\), \{ source_playlist_id: id \}\)/);
    assert.match(media,/@share="activeChatPlaylist && sharePlaylist\(activeChatPlaylist.id\)"/);
    assert.match(media,/data-playlist-toolbar[\s\S]*?@click="sharePlaylist\(activePlaylist.id\)"/);
    assert.match(read('resources/js/components/ChatMusicPlaylist.vue'), /<header[\s\S]*?@click="emit\('share'\)"[\s\S]*?<\/header>/);
});

test('playlist context actions target the clicked row and dialogs remain available in chat view',()=>{
    const media=readFileSync(new URL('../../resources/js/pages/media/Index.vue',import.meta.url),'utf8');
    assert.match(media,/<ContextMenuRoot v-else[^>]*>[\s\S]*?<ContextMenuTrigger as-child>/);
    const menu=media.slice(media.indexOf('<ContextMenuContent'),media.indexOf('</ContextMenuContent>'));
    for(const action of ['sharePlaylist','playPlaylist','editPlaylistTags','editPlaylistRules','syncPlaylist','savePlaylistOffline','exportPlaylist']) assert.match(menu,new RegExp('@select="'+action+'\\(entry.id\\)"'));
    for(const action of ['rename','folder','cover','delete']) assert.ok(menu.includes("openPlaylistAction(entry.id, '"+action+"')"));
    assert.match(menu,/v-if="!offlineMode"/);
    assert.match(menu,/v-if="playlistMap.get\(entry.id\)\?\.smart_rules"/);
    assert.match(menu,/v-if="playlistMap.get\(entry.id\)\?\.media_source_id"/);
    assert.match(media,/const playlist = playlistMap.value.get\(target.id\)/);
    const outsideMain=media.slice(media.indexOf('</main>'));
    assert.match(outsideMain,/<Dialog v-model:open="smartPlaylistOpen">/);
    assert.match(outsideMain,/<Dialog v-model:open="exportOpen">/);
    assert.match(outsideMain,/<Dialog :open="playlistAction !== null"/);
});
