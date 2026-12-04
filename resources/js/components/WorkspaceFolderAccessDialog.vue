<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as accessRoutes from '@/routes/workspaces/folders/access';
import { workspaceRequest, type WorkspaceFolder, type WorkspaceMember } from '@/lib/workspaces';

const props = defineProps<{open:boolean; workspace:number; folder:WorkspaceFolder; members:WorkspaceMember[]}>();
const emit = defineEmits<{'update:open':[boolean]; saved:[]}>();
const {t} = useLocalization();
const caps = ['none','viewer','downloader','uploader','editor'] as const;
type Cap = typeof caps[number];
type Rule = {user_id:number;name:string;maximum_role:Cap};
const rules = ref<Rule[]>([]);
const member = ref<number|null>(null);
const maximum = ref<Cap>('none');
const busy = ref(false);
const saving = ref(false);
const error = ref('');
const available = computed(() => props.members.filter(item => item.role !== 'owner'));
let generation = 0;
let controller:AbortController|undefined;
function label(cap:Cap):string { return cap === 'none' ? t('No folder access') : t(cap); }
async function refresh():Promise<void> {
    const current = ++generation;
    controller?.abort();
    const request = new AbortController(); controller = request;
    busy.value = true; error.value = ''; rules.value = [];
    try {
        const result = await workspaceRequest<{rules:Rule[]}>(accessRoutes.index.url([props.workspace,props.folder.id]),'GET',undefined,request.signal);
        if (current === generation) rules.value = result.rules;
    } catch (reason) {
        if (current === generation) error.value = reason instanceof Error ? reason.message : t('Could not load folders.');
    } finally { if (current === generation) busy.value = false; }
}
watch(() => [props.open,props.workspace,props.folder.id] as const, ([open]) => {
    ++generation; controller?.abort(); busy.value = false; rules.value = []; error.value = ''; member.value = null; maximum.value = 'none';
    if (open) void refresh();
},{immediate:true});
onBeforeUnmount(() => { ++generation; controller?.abort(); });
async function save(id:number,cap:Cap|null):Promise<void> {
    if (saving.value || busy.value) return;
    const current = generation;
    saving.value = true; error.value = '';
    try {
        await workspaceRequest(accessRoutes.update.url([props.workspace,props.folder.id,id]),'PUT',{maximum_role:cap});
        if (current === generation) { emit('saved'); await refresh(); }
    } catch (reason) { if (current === generation) error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { saving.value = false; }
}
</script>
<template>
    <Dialog :open="open" @update:open="value => !saving && emit('update:open',value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
            <DialogTitle>{{ t('Folder access') }} — {{ folder.name }}</DialogTitle>
            <DialogDescription>{{ t('Rules restrict workspace roles and inherit to subfolders. A parent restriction cannot be overridden. Separate share links are unaffected.') }}</DialogDescription>
            <p v-if="busy" role="status" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
            <div v-else class="max-h-60 divide-y overflow-auto rounded-md border">
                <div v-for="rule in rules" :key="rule.user_id" class="flex flex-wrap items-center gap-2 p-2 text-sm">
                    <span class="min-w-0 flex-1 break-words">{{ rule.name }}</span><span>{{ label(rule.maximum_role) }}</span>
                    <Button type="button" size="sm" variant="outline" :disabled="saving" @click="save(rule.user_id,null)">{{ t('Remove restriction') }}</Button>
                </div>
                <p v-if="!rules.length" class="p-3 text-sm text-muted-foreground">{{ t('No explicit folder restrictions.') }}</p>
            </div>
            <form class="space-y-3" @submit.prevent="member !== null && save(member,maximum)">
                <label class="grid gap-1 text-sm">{{ t('Members') }}
                    <select v-model="member" required class="h-9 rounded-md border bg-background px-2" :disabled="saving || busy">
                        <option :value="null" disabled>{{ t('Choose a member') }}</option>
                        <option v-for="item in available" :key="item.id" :value="item.id">{{ item.name }} ({{ t(item.role) }})</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">{{ t('Maximum folder role') }}
                    <select v-model="maximum" class="h-9 rounded-md border bg-background px-2" :disabled="saving || busy">
                        <option v-for="cap in caps" :key="cap" :value="cap">{{ label(cap) }}</option>
                    </select>
                </label>
                <p class="text-xs text-muted-foreground">{{ t('Restrictions remain if a member leaves and rejoins. Only the owner can change them.') }}</p>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                <div class="flex flex-wrap justify-end gap-2"><Button type="button" variant="outline" :disabled="saving" @click="emit('update:open',false)">{{ t('Close') }}</Button><Button type="submit" :disabled="saving || busy || member === null">{{ t('Save') }}</Button></div>
            </form>
        </DialogContent>
    </Dialog>
</template>
