<script setup lang="ts">
import { computed } from 'vue';
import { Plus, X, ListTree } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import FileConditionRule from '@/components/FileConditionRule.vue';
import { countFileConditionNodes, isFileConditionGroup, MAX_CONDITION_GROUP_DEPTH, MAX_CONDITION_NODES, newFileCondition, type FileConditionMode, type FileConditionNode } from '@/lib/savedFileViews';

const props = withDefaults(defineProps<{ conditions: FileConditionNode[]; mode: FileConditionMode; tags: { id: number; name: string }[]; connections: { id: number; name: string; chat_title: string | null }[]; depth?: number; remaining?: number; groupRemovable?: boolean }>(), { depth: 0, groupRemovable: true });
const emit = defineEmits<{ 'update:conditions': [value: FileConditionNode[]]; 'update:mode': [value: FileConditionMode]; remove: [] }>();
const { t } = useLocalization();
const available = computed(() => props.remaining ?? Math.max(0, MAX_CONDITION_NODES - countFileConditionNodes(props.conditions)));
const canRemove = computed(() => props.depth === 0 || props.conditions.length > 1);
function replace(index: number, node: FileConditionNode): void {
    emit('update:conditions', props.conditions.map((condition, i) => i === index ? node : condition));
}
function remove(index: number): void {
    if (canRemove.value) emit('update:conditions', props.conditions.filter((_, i) => i !== index));
}
function updateGroup(index: number, updates: Partial<{ mode: FileConditionMode; conditions: FileConditionNode[] }>): void {
    const group = props.conditions[index];
    if (isFileConditionGroup(group)) replace(index, { ...group, ...updates });
}
function addCondition(): void {
    if (available.value > 0) emit('update:conditions', [...props.conditions, newFileCondition()]);
}
function addGroup(): void {
    if (available.value >= 2 && props.depth < MAX_CONDITION_GROUP_DEPTH) {
        emit('update:conditions', [...props.conditions, { mode: 'any', conditions: [newFileCondition()] }]);
    }
}
</script>

<template>
    <section class="min-w-0 space-y-3 rounded-lg border p-3" :class="depth ? 'border-s-2 border-s-primary/50 bg-background/70' : 'bg-muted/20'" :data-test="depth ? 'nested-file-conditions' : 'advanced-file-conditions'">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="flex items-center gap-1.5 text-sm font-medium"><ListTree v-if="depth" class="size-4 text-primary" />{{ depth ? t('Condition group') : t('Advanced conditions') }}</h3>
            <div class="flex items-center gap-1">
                <select :value="mode" class="bg-background rounded-md border p-1.5 text-xs" :aria-label="t('Match conditions')" @change="emit('update:mode', ($event.target as HTMLSelectElement).value as FileConditionMode)">
                    <option value="all">{{ t('All conditions (AND)') }}</option>
                    <option value="any">{{ t('Any condition (OR)') }}</option>
                </select>
                <Button v-if="depth" type="button" size="icon" variant="ghost" class="size-7" :disabled="!groupRemovable" :aria-label="t('Remove group')" @click="emit('remove')"><X class="size-4" /></Button>
            </div>
        </div>
        <p v-if="!depth" class="text-muted-foreground text-xs">{{ t('The condition group is combined with the basic filters above using AND.') }} <span class="tabular-nums">({{ countFileConditionNodes(conditions) }}/{{ MAX_CONDITION_NODES }})</span></p>
        <div v-for="(condition, index) in conditions" :key="index" class="min-w-0 space-y-1">
            <span v-if="index" class="text-muted-foreground text-xs font-medium">{{ mode === 'all' ? 'AND' : 'OR' }}</span>
            <FileConditionBuilder v-if="isFileConditionGroup(condition)" :conditions="condition.conditions" :mode="condition.mode" :tags="tags" :connections="connections" :depth="depth + 1" :remaining="available" :group-removable="canRemove" @update:conditions="value => updateGroup(index, { conditions: value })" @update:mode="value => updateGroup(index, { mode: value })" @remove="remove(index)" />
            <FileConditionRule v-else :condition="condition" :removable="canRemove" :tags="tags" :connections="connections" @update:condition="value => replace(index, value)" @remove="remove(index)" />
        </div>
        <div class="flex flex-wrap gap-2">
            <Button type="button" size="sm" variant="outline" :disabled="available < 1" @click="addCondition"><Plus class="size-3.5" />{{ t('Add condition') }}</Button>
            <Button v-if="depth < MAX_CONDITION_GROUP_DEPTH" type="button" size="sm" variant="outline" :disabled="available < 2" @click="addGroup"><ListTree class="size-3.5" />{{ t('Add group') }}</Button>
        </div>
    </section>
</template>
