<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { Music2, Plus, Users, Globe, Lock } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import SharedPlaylistSettings from '@/components/SharedPlaylistSettings.vue';
import { useLocalization } from '@/composables/useLocalization';
import type { SharedPlaylist, SourcePlaylist } from '@/lib/sharedPlaylists';
import type { WorkspacePage } from '@/lib/workspaces';
import * as routes from '@/routes/shared-playlists';
const props=defineProps<{mine:WorkspacePage<SharedPlaylist>;publicPlaylists:WorkspacePage<SharedPlaylist>;sources:SourcePlaylist[]}>();
const {t}=useLocalization();const page=usePage();
const tab=ref<'mine'|'public'>('mine'), open=ref(false), initial=ref<number|null>(null);
const listing=computed(()=>tab.value==='mine'?props.mine:props.publicPlaylists);
onMounted(()=>{const id=Number(new URLSearchParams(page.url.split('?')[1]??'').get('source_playlist_id'));if(props.sources.some(item=>item.id===id)){initial.value=id;open.value=true;}});
function saved(item:SharedPlaylist):void{router.visit(item.url);}
function changePage(next:number):void{router.get(routes.index.url(),{mine_page:tab.value==='mine'?next:props.mine.current_page,public_page:tab.value==='public'?next:props.publicPlaylists.current_page},{preserveState:true,preserveScroll:true});}
</script>
<template>
    <Head :title="t('Shared playlists')" />
    <div class="space-y-4 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 class="flex items-center gap-2 text-xl font-semibold"><Music2 class="size-5 text-primary"/>{{ t('Shared playlists') }}</h1><p class="text-sm text-muted-foreground">{{ t('Listen together, discover playlists and contribute tracks.') }}</p></div>
            <Button @click="initial=null;open=true"><Plus class="size-4"/>{{ t('Share playlist') }}</Button>
        </header>
        <div class="flex gap-2"><Button :variant="tab==='mine'?'default':'outline'" @click="tab='mine'"><Users class="size-4"/>{{ t('My shared playlists') }}</Button><Button :variant="tab==='public'?'default':'outline'" @click="tab='public'"><Globe class="size-4"/>{{ t('Discover playlists') }}</Button></div>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <Link v-for="item in listing.data" :key="item.id" :href="item.url" class="group flex gap-3 rounded-xl border bg-card p-4 hover:border-primary/50">
                <div class="grid size-14 shrink-0 place-items-center overflow-hidden rounded-lg bg-primary/10 text-primary"><img v-if="item.cover_url" :src="item.cover_url" alt="" class="size-full object-cover"/><Music2 v-else class="size-7"/></div>
                <div class="min-w-0 flex-1 space-y-1"><h2 class="truncate font-semibold group-hover:text-primary">{{ item.name }}</h2><p class="line-clamp-2 text-xs text-muted-foreground">{{ item.description }}</p><Badge variant="outline"><Lock v-if="item.visibility==='private'" class="size-3"/>{{ t(item.visibility==='private'?'Invited members only':item.visibility==='unlisted'?'Unlisted playlist':'Public playlist') }}</Badge></div>
            </Link>
        </div>
        <p v-if="!listing.data.length" class="rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground">{{ t('No shared playlists yet.') }}</p>
        <div v-if="listing.last_page>1" class="flex items-center justify-between"><Button variant="outline" :disabled="listing.current_page<=1" @click="changePage(listing.current_page-1)">{{ t('Previous') }}</Button><span>{{ listing.current_page }}/{{ listing.last_page }}</span><Button variant="outline" :disabled="listing.current_page>=listing.last_page" @click="changePage(listing.current_page+1)">{{ t('Next') }}</Button></div>
        <SharedPlaylistSettings v-model:open="open" :sources="sources" :initial-source="initial" @saved="saved"/>
    </div>
</template>
