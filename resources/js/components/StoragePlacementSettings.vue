<script setup lang="ts">
import { ref, watch } from 'vue';
import { ArrowUp, ArrowDown, Plus, X, Settings2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { useStoragePlacement } from '@/composables/useStoragePlacement';
import { placementModes, placementTypes, type PlacementRule } from '@/lib/storagePlacement';
const {t}=useLocalization();
const {snapshot,busy,error,scope,account,clear,load,save}=useStoragePlacement();
const open=ref(false),rules=ref<PlacementRule[]>([]);
const saved=ref(false);
function close(){open.value=false;clear();rules.value=[];saved.value=false;}
watch([account,scope],close,{flush:'sync'});
async function start(){clear();rules.value=[];saved.value=false;open.value=true;if(await load()&&snapshot.value)rules.value=snapshot.value.rules.map(rule=>({...rule,destinations:[...rule.destinations]}));}
function add(){if(rules.value.length<20)rules.value.push({name:'',encryption_mode:'none',file_type:null,directory_id:null,min_bytes:null,max_bytes:null,destinations:[]});}
function move<T>(rows:T[],index:number,step:number){const target=index+step;if(target>=0&&target<rows.length)[rows[index],rows[target]]=[rows[target],rows[index]];}
function append(rule:PlacementRule,event:Event){const input=event.target as HTMLSelectElement;const id=Number(input.value);if(id>0&&!rule.destinations.includes(id)&&rule.destinations.length<5)rule.destinations.push(id);input.value='';}
function numberValue(event:Event):number|null{const value=(event.target as HTMLInputElement).value;return value===''?null:Number(value);}
async function submit(){if(!snapshot.value||busy.value)return;if(await save(rules.value,snapshot.value.revision)){close();saved.value=true;}}
</script>
<template>
    <section class="min-w-0 rounded-xl border bg-card p-4">
        <div class="flex flex-wrap items-center justify-between gap-2"><div><h2 class="text-sm font-semibold">{{ t('Storage placement rules') }}</h2><p class="text-muted-foreground text-xs">{{ t('Choose destinations by file type, size and folder before uploading.') }}</p></div><Button size="sm" variant="outline" :disabled="!scope" @click="start"><Settings2 class="size-4"/>{{ t('Manage rules') }}</Button></div>
        <p v-if="saved" role="status" class="mt-2 text-xs">{{ t('Placement rules saved.') }}</p>
        <Dialog :open="open" @update:open="value=>{if(!value)close();}">
            <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
                <DialogTitle>{{ t('Storage placement rules') }}</DialogTitle>
                <DialogDescription>{{ t('First matching rule wins. Only its explicitly ordered destinations can be used. Rules apply to the selected encryption mode.') }}</DialogDescription>
                <p v-if="busy" role="status" class="text-xs">{{ t('Loading…') }}</p>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error==='conflict'?t('Placement rules changed. Reopen and retry.'):t('Could not load or save placement rules.') }}</p>
                <template v-if="snapshot">
                    <p v-if="snapshot.connections_truncated||snapshot.folders_truncated" class="text-xs text-muted-foreground">{{ t('The destination or folder list is limited. Missing choices cannot be selected.') }}</p>
                    <fieldset v-for="(rule,i) in rules" :key="i" :disabled="busy" class="min-w-0 space-y-2 rounded-md border p-3">
                        <div class="flex items-center gap-1"><span class="text-xs">{{ i+1 }}</span><input v-model="rule.name" maxlength="80" :aria-label="t('Rule name')" :placeholder="t('Rule name')" class="min-w-0 flex-1 rounded border bg-background p-1.5 text-sm"/><Button size="icon" variant="ghost" :aria-label="t('Move up')" :disabled="i===0" @click="move(rules,i,-1)"><ArrowUp class="size-4"/></Button><Button size="icon" variant="ghost" :aria-label="t('Move down')" :disabled="i===rules.length-1" @click="move(rules,i,1)"><ArrowDown class="size-4"/></Button><Button size="icon" variant="ghost" :aria-label="t('Remove rule')" @click="rules.splice(i,1)"><X class="size-4"/></Button></div>
                        <div class="grid gap-2 sm:grid-cols-2 text-xs">
                            <label>{{ t('Encryption mode') }}<select v-model="rule.encryption_mode" class="w-full rounded border bg-background p-2" @change="rule.destinations=[]"><option v-for="mode in placementModes" :key="mode" :value="mode">{{ mode }}</option></select></label>
                            <label>{{ t('File type') }}<select v-model="rule.file_type" class="w-full rounded border bg-background p-2"><option :value="null">{{ t('Any type') }}</option><option v-for="type in placementTypes" :key="type" :value="type">{{ type }}</option></select></label>
                            <label class="sm:col-span-2">{{ t('Folder (exact match)') }}<select v-model="rule.directory_id" class="w-full rounded border bg-background p-2"><option :value="null">{{ t('Any folder') }}</option><option v-if="rule.directory_id!==null&&!snapshot.folders.some(f=>f.id===rule.directory_id)" :value="rule.directory_id">{{ t('Unavailable folder') }} #{{ rule.directory_id }}</option><option v-for="folder in snapshot.folders" :key="folder.id" :value="folder.id">{{ folder.path }}</option></select></label>
                            <label>{{ t('Minimum bytes') }}<input type="number" min="0" :value="rule.min_bytes??''" class="w-full rounded border bg-background p-2" @input="rule.min_bytes=numberValue($event)"/></label>
                            <label>{{ t('Maximum bytes') }}<input type="number" min="0" :value="rule.max_bytes??''" class="w-full rounded border bg-background p-2" @input="rule.max_bytes=numberValue($event)"/></label>
                        </div>
                        <p class="text-xs font-medium">{{ t('Ordered destinations') }}</p>
                        <div v-for="(id,j) in rule.destinations" :key="id" class="flex items-center gap-1 text-xs"><span>{{ j+1 }}.</span><span class="min-w-0 flex-1 truncate">{{ snapshot.connections.find(c=>c.id===id)?.name??('#'+id) }}</span><Button variant="ghost" size="icon" :aria-label="t('Move up')" :disabled="j===0" @click="move(rule.destinations,j,-1)"><ArrowUp class="size-3"/></Button><Button variant="ghost" size="icon" :aria-label="t('Move down')" :disabled="j===rule.destinations.length-1" @click="move(rule.destinations,j,1)"><ArrowDown class="size-3"/></Button><Button variant="ghost" size="icon" :aria-label="t('Remove destination')" @click="rule.destinations.splice(j,1)"><X class="size-3"/></Button></div>
                        <select v-if="rule.destinations.length<5" class="w-full rounded border bg-background p-2 text-xs" :aria-label="t('Add destination')" @change="append(rule,$event)"><option value="">{{ t('Add destination') }}</option><option v-for="c in snapshot.connections.filter(c=>c.encryption_mode===rule.encryption_mode&&!rule.destinations.includes(c.id))" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                    </fieldset>
                    <Button variant="outline" size="sm" :disabled="rules.length>=20||busy" @click="add"><Plus class="size-4"/>{{ t('Add rule') }}</Button>
                </template>
                <DialogFooter><Button variant="outline" @click="close">{{ t('Cancel') }}</Button><Button :disabled="busy||!snapshot||rules.some(r=>!r.name.trim()||!r.destinations.length)" @click="submit">{{ t('Save') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </section>
</template>
