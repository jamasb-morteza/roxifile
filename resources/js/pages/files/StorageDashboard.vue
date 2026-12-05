<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { HardDrive, Trash2, ArrowUpDown, Files, RefreshCw, Copy, ArrowUpRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { SidebarTrigger } from '@/components/ui/sidebar';
import StorageUsageBreakdown from '@/components/StorageUsageBreakdown.vue';
import ConnectionQuotaSettings from '@/components/ConnectionQuotaSettings.vue';
import StoragePlacementSettings from '@/components/StoragePlacementSettings.vue';
import { useLocalization } from '@/composables/useLocalization';
import { formatFileSize, formatNumber, formatDate } from '@/lib/localization.js';
import { index as filesIndex } from '@/routes/files';
import { storageDashboard } from '@/routes';
import { quotaState, usagePercent, usageSegments, type StorageSnapshot } from '@/lib/storageDashboard';

defineOptions({layout:{breadcrumbs:[{title:'Storage overview',href:storageDashboard().url}]}});
const props=defineProps<{storage:StorageSnapshot}>();
const {t,locale}=useLocalization();
const refreshing=ref(false);
const quota=computed(()=>props.storage.quota);
const storageState=computed(()=>quotaState(quota.value.used_bytes,quota.value.limit_bytes));
const temporaryState=computed(()=>quotaState(quota.value.temp_bytes,quota.value.temp_limit_bytes));
const storageSegments=computed(()=>[
    {label:t('Stored files'),bytes:props.storage.stored.bytes,color:'bg-primary'},
    {label:t('Trash'),bytes:props.storage.trash.bytes,color:'bg-amber-500'},
    {label:t('Other charged files'),bytes:props.storage.other.bytes,color:'bg-slate-400'},
    {label:t('Import reservations'),bytes:quota.value.import_bytes,color:'bg-violet-500'},
    {label:t('Unpublished upload reservations'),bytes:quota.value.unpublished_upload_bytes,color:'bg-sky-500'},
]);
const storageWidths=computed(()=>usageSegments(storageSegments.value.map(row=>row.bytes),quota.value.limit_bytes));
const temporarySegments=computed(()=>[
    {label:t('File operation reservations'),bytes:quota.value.operation_temp_bytes,color:'bg-primary'},
    {label:t('TUS ingress reservations'),bytes:quota.value.ingress_temp_bytes,color:'bg-sky-500'},
]);
const temporaryWidths=computed(()=>usageSegments(temporarySegments.value.map(row=>row.bytes),quota.value.temp_limit_bytes));
const operationLabels={upload:'Upload',download:'Download',copy:'Copy',delete:'Delete',metadata:'Metadata',purge:'Delete'} as const;
function operationLabel(value:string):string{return Object.hasOwn(operationLabels,value)?t(operationLabels[value as keyof typeof operationLabels]):value;}
const bytes=(value:number)=>formatFileSize(value,locale.value);
const number=(value:number)=>formatNumber(value,locale.value);
function refresh():void{
    if(refreshing.value)return;
    refreshing.value=true;
    router.reload({only:['storage'],onFinish:()=>refreshing.value=false});
}
</script>

<template>
    <Head :title="t('Storage overview')"/>
    <div class="min-w-0 space-y-4 p-3 sm:p-5" data-test="storage-dashboard">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-2"><SidebarTrigger/><div><h1 class="text-xl font-semibold">{{ t('Storage overview') }}</h1><p class="text-muted-foreground text-xs">{{ t('Application quota and transfer reservations for your account.') }}</p></div></div>
            <div class="flex items-center gap-2"><span class="text-muted-foreground hidden text-xs sm:inline">{{ formatDate(storage.generated_at,locale) }}</span><Button variant="outline" size="sm" :disabled="refreshing" @click="refresh"><RefreshCw class="size-4" :class="refreshing?'animate-spin':''"/>{{ t('Refresh') }}</Button></div>
        </header>
        <div class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <section class="min-w-0 rounded-xl border bg-card p-4"><div class="flex items-center gap-2 text-muted-foreground text-xs"><HardDrive class="size-4"/>{{ t('Storage quota') }}</div><p class="mt-2 text-2xl font-semibold tabular-nums">{{ bytes(quota.used_bytes) }}</p><p class="text-muted-foreground text-xs">{{ t('Remaining capacity') }}: {{ bytes(quota.remaining_bytes) }}</p><div class="mt-3 h-2 rounded-full bg-muted overflow-hidden"><div class="h-full rounded-full" :class="storageState==='full'?'bg-destructive':storageState==='near'?'bg-amber-500':'bg-primary'" :style="{width:usagePercent(quota.used_bytes,quota.limit_bytes)+'%'}"/></div><p class="mt-1 text-xs text-muted-foreground">{{ bytes(quota.used_bytes) }} / {{ bytes(quota.limit_bytes) }}</p></section>
            <section class="min-w-0 rounded-xl border bg-card p-4"><div class="flex items-center gap-2 text-muted-foreground text-xs"><Files class="size-4"/>{{ t('Stored files') }}</div><p class="mt-2 text-2xl font-semibold tabular-nums">{{ bytes(storage.stored.bytes) }}</p><p class="text-muted-foreground text-xs">{{ number(storage.stored.count) }} {{ t('Files') }}</p><Button as-child variant="link" size="sm" class="mt-2 h-6 px-0"><Link :href="filesIndex({query:{scope:'all'}})">{{ t('Browse files') }}<ArrowUpRight class="size-3"/></Link></Button></section>
            <section class="min-w-0 rounded-xl border bg-card p-4"><div class="flex items-center gap-2 text-muted-foreground text-xs"><Trash2 class="size-4"/>{{ t('Trash') }}</div><p class="mt-2 text-2xl font-semibold tabular-nums">{{ bytes(storage.trash.bytes) }}</p><p class="text-muted-foreground text-xs">{{ number(storage.trash.count) }} {{ t('Files') }}</p><Button as-child variant="link" size="sm" class="mt-2 h-6 px-0"><Link :href="filesIndex({query:{trash:1,scope:'all'}})">{{ t('Review Trash') }}<ArrowUpRight class="size-3"/></Link></Button></section>
            <section class="min-w-0 rounded-xl border bg-card p-4"><div class="flex items-center gap-2 text-muted-foreground text-xs"><ArrowUpDown class="size-4"/>{{ t('Temporary reservations') }}</div><p class="mt-2 text-2xl font-semibold tabular-nums">{{ bytes(quota.temp_bytes) }}</p><p class="text-muted-foreground text-xs">{{ t('Remaining capacity') }}: {{ bytes(quota.remaining_temp_bytes) }}</p><div class="mt-3 h-2 rounded-full bg-muted overflow-hidden"><div class="h-full rounded-full" :class="temporaryState==='full'?'bg-destructive':temporaryState==='near'?'bg-amber-500':'bg-primary'" :style="{width:usagePercent(quota.temp_bytes,quota.temp_limit_bytes)+'%'}"/></div><p class="mt-1 text-xs text-muted-foreground">{{ bytes(quota.temp_bytes) }} / {{ bytes(quota.temp_limit_bytes) }}</p></section>
        </div>
        <p v-if="storageState!=='normal'||temporaryState!=='normal'" role="status" class="rounded-md border px-3 py-2 text-sm text-muted-foreground">{{ storageState==='full'||temporaryState==='full'?t('A storage or transfer quota has been reached.'):t('A storage or transfer quota is at least 80% used.') }}</p>
        <div class="grid min-w-0 grid-cols-1 gap-3 xl:grid-cols-2">
            <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4">
                <div><h2 class="text-sm font-semibold">{{ t('Quota composition') }}</h2><p class="text-muted-foreground text-xs">{{ t('Trash and pending reservations remain charged. These are logical application bytes, not Telegram disk usage.') }}</p></div>
                <div class="flex h-4 overflow-hidden rounded-full bg-muted" role="img" :aria-label="t('Quota composition')"><div v-for="(row,i) in storageSegments" :key="row.label" :class="row.color" :style="{width:storageWidths[i]+'%'}"/></div>
                <div class="space-y-2"><div v-for="row in storageSegments" :key="row.label" class="flex justify-between gap-2 text-sm"><span class="flex items-center gap-2"><span class="size-2.5 shrink-0 rounded-sm" :class="row.color"/>{{ row.label }}</span><span class="shrink-0 tabular-nums">{{ bytes(row.bytes) }}</span></div></div>
            </section>
            <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4">
                <div><h2 class="text-sm font-semibold">{{ t('Transfer capacity') }}</h2><p class="text-muted-foreground text-xs">{{ t('Reservations include retained download caches and unfinished uploads. Actual temporary disk usage may differ.') }}</p></div>
                <div class="flex h-4 overflow-hidden rounded-full bg-muted" role="img" :aria-label="t('Temporary reservations')"><div v-for="(row,i) in temporarySegments" :key="row.label" :class="row.color" :style="{width:temporaryWidths[i]+'%'}"/></div>
                <div v-for="row in temporarySegments" :key="row.label" class="flex justify-between gap-2 text-sm"><span class="flex items-center gap-2"><span class="size-2.5 shrink-0 rounded-sm" :class="row.color"/>{{ row.label }}</span><span>{{ bytes(row.bytes) }}</span></div>
                <div class="border-t pt-2"><div class="flex justify-between gap-2 text-sm"><span>{{ t('Transfer admission slots') }}</span><span>{{ number(quota.active_operations) }} / {{ number(quota.active_limit) }}</span></div><div class="mt-2 h-2 overflow-hidden rounded-full bg-muted"><div class="h-full bg-primary" :style="{width:usagePercent(quota.active_operations,quota.active_limit)+'%'}"/></div><p class="mt-1 text-xs text-muted-foreground">{{ t('File operations') }} {{ number(quota.active_file_operations) }} · {{ t('Import reservations') }} {{ number(quota.reserved_imports) }} · TUS {{ number(quota.reserved_uploads) }}</p></div>
                <div v-if="storage.temporary_operations.length" class="space-y-1 border-t pt-2 text-xs"><div v-for="row in storage.temporary_operations" :key="row.operation" class="flex justify-between gap-2"><span>{{ operationLabel(row.operation) }} ({{ number(row.count) }})</span><span>{{ bytes(row.bytes) }}</span></div></div>
            </section>
        </div>
        <ConnectionQuotaSettings v-if="storage.connection_quotas" :quotas="storage.connection_quotas"/>
        <StoragePlacementSettings/>
        <p class="text-muted-foreground text-xs">{{ t('Breakdowns include charged file records only, including Trash; pending import and unpublished upload reservations appear separately above.') }}</p>
        <div class="grid min-w-0 grid-cols-1 gap-3 lg:grid-cols-2">
            <StorageUsageBreakdown kind="types" :title="t('Usage by file type')" :description="t('Recorded file categories; protected metadata is not decrypted.')" :data="storage.types"/>
            <StorageUsageBreakdown kind="accounts" :title="t('Usage by Telegram account')" :description="t('Largest 20 groups by charged file bytes.')" :data="storage.accounts"/>
            <StorageUsageBreakdown kind="connections" :title="t('Usage by Storage Chat')" :description="t('Largest 20 groups by charged file bytes.')" :data="storage.connections"/>
            <StorageUsageBreakdown kind="folders" :title="t('Usage by folder')" :description="t('Direct folder contents only, not recursive subtree totals.')" :data="storage.folders"/>
        </div>
        <div class="grid min-w-0 grid-cols-1 gap-3 xl:grid-cols-2">
            <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4">
                <div class="flex flex-wrap items-center justify-between gap-2"><div><h2 class="text-sm font-semibold">{{ t('Largest files') }}</h2><p class="text-muted-foreground text-xs">{{ t('Top 10 uploaded plaintext files outside Trash.') }}</p></div><Button variant="outline" size="sm" as-child><Link :href="filesIndex({query:{scope:'all',sort:'size',direction:'desc'}})">{{ t('Browse files') }}</Link></Button></div>
                <div v-if="storage.largest.length" class="divide-y"><Link v-for="file in storage.largest" :key="file.id" :href="filesIndex({query:{file:file.uuid}})" class="hover:bg-muted/50 flex min-w-0 items-center gap-2 py-2"><Files class="size-4 shrink-0 text-muted-foreground"/><span class="min-w-0 flex-1 truncate text-sm" dir="auto">{{ file.name }}</span><span class="shrink-0 text-xs tabular-nums">{{ bytes(file.bytes) }}</span></Link></div>
                <p v-else class="text-muted-foreground text-sm">{{ t('No recorded storage usage.') }}</p>
            </section>
            <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4">
                <div class="flex items-center gap-2"><Copy class="size-4 text-muted-foreground"/><h2 class="text-sm font-semibold">{{ t('Cleanup opportunities') }}</h2></div>
                <div class="rounded-md border p-3"><p class="text-xs text-muted-foreground">{{ t('Theoretical duplicate bytes') }}</p><p class="text-xl font-semibold">{{ bytes(storage.duplicates.potential_bytes) }}</p><p class="text-xs text-muted-foreground">{{ number(storage.duplicates.groups) }} {{ t('Matching groups') }} · {{ number(storage.duplicates.extra_files) }} {{ t('Extra file records') }}</p></div>
                <p class="text-xs text-muted-foreground">{{ t('Duplicate estimates use stored checksums and sizes. Dependencies and remote message aliases may prevent deletion. Only permanent deletion releases quota; no cleanup runs automatically.') }}</p>
                <Button as-child variant="outline" size="sm"><Link :href="filesIndex({query:{scope:'all',duplicates_only:1}})">{{ t('Review duplicate files') }}<ArrowUpRight class="size-3"/></Link></Button>
            </section>
        </div>
    </div>
</template>
