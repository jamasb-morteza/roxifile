<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { formatFileSize, formatNumber } from '@/lib/localization.js';
import { index as filesIndex } from '@/routes/files';
import { usagePercent, type StorageBreakdown, type StorageGroup } from '@/lib/storageDashboard';
const props=defineProps<{kind:'accounts'|'connections'|'folders'|'types';title:string;description:string;data:StorageBreakdown}>();
const {t,locale}=useLocalization();
const total=computed(()=>props.data.rows.reduce((sum,row)=>sum+row.bytes,0)+props.data.remaining_bytes);
const typeLabels={image:'Image',video:'Video',audio:'Audio',pdf:'PDF',document:'Document',spreadsheet:'Spreadsheet',presentation:'Presentation',archive:'Archive',text:'Text',other:'Other'} as const;
function label(row:StorageGroup):string {
    if(props.kind==='types')return t(typeLabels[row.label as keyof typeof typeLabels]??'Other');
    if(props.kind==='accounts'&&row.id!==null&&row.label===null)return t('Shared storage account');
    if(row.label)return row.label;
    return props.kind==='folders'?t('Root or unavailable folder'):t('Unattributed storage');
}
function href(row:StorageGroup):string|null {
    if(row.id===null)return null;
    const id=Number(row.id);
    if(props.kind==='types')return typeof row.id==='string'&&Object.hasOwn(typeLabels,row.id)?filesIndex.url({query:{scope:'all',file_type:row.id}}):null;
    if(!Number.isSafeInteger(id)||id<1)return null;
    if(props.kind==='folders')return filesIndex.url({query:{directory_id:id}});
    if(props.kind==='connections')return filesIndex.url({query:{scope:'all',telegram_connection_id:id}});
    return filesIndex.url({query:{scope:'all',telegram_account_id:id}});
}
</script>
<template>
    <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4">
        <div><h2 class="text-sm font-semibold">{{ title }}</h2><p class="text-muted-foreground text-xs">{{ description }}</p></div>
        <div v-if="data.rows.length" class="max-h-96 space-y-3 overflow-y-auto pe-1">
            <div v-for="row in data.rows" :key="String(row.id)" class="space-y-1">
                <div class="flex items-center justify-between gap-2 text-sm">
                    <Link v-if="href(row)" :href="href(row)!" class="group flex min-w-0 items-center gap-1 hover:underline" :title="label(row)"><span class="truncate" dir="auto">{{ label(row) }}</span><ArrowUpRight class="size-3 shrink-0 text-muted-foreground"/></Link>
                    <span v-else class="min-w-0 truncate" dir="auto">{{ label(row) }}</span>
                    <span class="shrink-0 font-medium tabular-nums" dir="ltr">{{ formatFileSize(row.bytes,locale) }}</span>
                </div>
                <div class="flex h-2 overflow-hidden rounded-full bg-muted" role="img" :aria-label="label(row)+' '+formatFileSize(row.bytes,locale)">
                    <div class="bg-primary/70" :style="{width:usagePercent(Math.max(0,row.bytes-row.trash_bytes),total)+'%'}"/>
                    <div class="bg-amber-500" :style="{width:usagePercent(row.trash_bytes,total)+'%'}"/>
                </div>
                <div class="flex flex-wrap justify-between gap-1 text-[11px] text-muted-foreground"><span>{{ formatNumber(row.count,locale) }} {{ t('Files') }}</span><span v-if="row.trash_bytes">{{ t('Trash') }}: {{ formatFileSize(row.trash_bytes,locale) }}</span></div>
            </div>
            <div v-if="data.remaining_groups" class="border-t pt-2 text-xs text-muted-foreground">
                <div class="flex justify-between gap-2"><span>{{ t('Other groups') }} ({{ formatNumber(data.remaining_groups,locale) }})</span><span>{{ formatFileSize(data.remaining_bytes,locale) }}</span></div>
                <p>{{ formatNumber(data.remaining_count,locale) }} {{ t('Files') }} · {{ t('Trash') }}: {{ formatFileSize(data.remaining_trash_bytes,locale) }}</p>
            </div>
        </div>
        <p v-else class="text-muted-foreground py-5 text-sm">{{ t('No recorded storage usage.') }}</p>
    </section>
</template>
