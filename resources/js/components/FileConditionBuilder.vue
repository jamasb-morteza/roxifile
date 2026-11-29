<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocalization } from '@/composables/useLocalization';
import { conditionOperators, newFileCondition, type FileCondition } from '@/lib/savedFileViews';

const props = defineProps<{ conditions: FileCondition[]; mode: 'all' | 'any'; tags: { id: number; name: string }[]; connections: { id: number; name: string; chat_title: string | null }[] }>();
const emit = defineEmits<{ 'update:conditions': [value: FileCondition[]]; 'update:mode': [value: 'all' | 'any'] }>();
const { t } = useLocalization();
const fields = {
    name: 'Name', description: 'Description contains', extension: 'Extension', file_type: 'File type',
    mime_type: 'MIME type', size: 'Size (bytes)', created_at: 'Created date', updated_at: 'Updated date',
    tag: 'Tag', tagged: 'Tag presence', telegram_connection_id: 'Storage source', status: 'File status',
} as const;
const labels = { contains: 'Contains', not_contains: 'Does not contain', equals: 'Equals', not_equals: 'Does not equal', gte: 'At least', lte: 'At most', after: 'On or after', before: 'On or before', last_days: 'Within last N days' } as const;
const types = ['image', 'video', 'audio', 'pdf', 'document', 'spreadsheet', 'presentation', 'archive', 'text', 'other'];
const statuses = ['pending', 'uploaded', 'failed', 'deleting', 'deleted'];
function patch(index: number, updates: Partial<FileCondition>): void {
    emit('update:conditions', props.conditions.map((condition, i) => i === index ? { ...condition, ...updates } : condition));
}
function changeField(index: number, event: Event): void {
    patch(index, newFileCondition((event.target as HTMLSelectElement).value as keyof typeof conditionOperators));
}
function changeOperator(index: number, event: Event): void {
    const operator = (event.target as HTMLSelectElement).value;
    const previous = props.conditions[index];
    patch(index, { operator, ...(previous.field === 'created_at' || previous.field === 'updated_at' ? { value: operator === 'last_days' ? 7 : '' } : {}) });
}
function changeValue(index: number, value: string | number): void {
    const condition = props.conditions[index];
    patch(index, { value: condition.field === 'size' || condition.operator === 'last_days' ? (value === '' ? '' : Number(value)) : String(value) });
}
</script>

<template>
    <section class="space-y-3 rounded-lg border bg-muted/20 p-3" data-test="advanced-file-conditions">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-medium">{{ t('Advanced conditions') }}</h3>
            <select :value="mode" class="bg-background rounded-md border p-1.5 text-xs" :aria-label="t('Match conditions')" @change="emit('update:mode', ($event.target as HTMLSelectElement).value as 'all' | 'any')">
                <option value="all">{{ t('All conditions (AND)') }}</option>
                <option value="any">{{ t('Any condition (OR)') }}</option>
            </select>
        </div>
        <p class="text-muted-foreground text-xs">{{ t('The condition group is combined with the basic filters above using AND.') }}</p>
        <div v-for="(condition, index) in conditions" :key="index" class="space-y-1">
            <span v-if="index" class="text-muted-foreground text-xs font-medium">{{ mode === 'all' ? 'AND' : 'OR' }}</span>
            <div class="grid grid-cols-[1fr_auto] gap-2 rounded-md border bg-background p-2 sm:grid-cols-[1fr_1fr_1.2fr_auto]">
                <select :value="condition.field" class="min-w-0 rounded-md border bg-background px-2 text-xs" :aria-label="t('Rule field')" @change="changeField(index, $event)">
                    <option v-for="(label, field) in fields" :key="field" :value="field">{{ t(label) }}</option>
                </select>
                <Button type="button" size="icon" variant="ghost" class="size-8 row-start-1 col-start-2 sm:col-start-4" :aria-label="t('Remove condition')" @click="emit('update:conditions', conditions.filter((_, i) => i !== index))"><X class="size-4" /></Button>
                <select :value="condition.operator" class="min-w-0 rounded-md border bg-background px-2 py-1.5 text-xs col-span-2 sm:col-span-1 sm:row-start-1 sm:col-start-2" :aria-label="t('Rule operator')" @change="changeOperator(index, $event)">
                    <option v-for="operator in conditionOperators[condition.field as keyof typeof conditionOperators]" :key="operator" :value="operator">{{ t(labels[operator]) }}</option>
                </select>
                <div class="min-w-0 col-span-2 sm:col-span-1 sm:row-start-1 sm:col-start-3">
                    <select v-if="condition.field === 'tagged'" :value="String(condition.value)" class="w-full rounded-md border bg-background px-2 py-1.5 text-xs" :aria-label="t('Rule value')" @change="patch(index, { value: ($event.target as HTMLSelectElement).value === 'true' })">
                        <option value="false">{{ t('Untagged files') }}</option><option value="true">{{ t('Tagged files') }}</option>
                    </select>
                    <select v-else-if="condition.field === 'tag' || condition.field === 'telegram_connection_id'" :value="condition.value" required class="w-full rounded-md border bg-background px-2 py-1.5 text-xs" :aria-label="t('Rule value')" @change="patch(index, { value: Number(($event.target as HTMLSelectElement).value) || '' })">
                        <option value="" disabled>{{ t('Select value') }}</option>
                        <template v-if="condition.field === 'tag'">
                            <option v-if="condition.value !== '' && !tags.some(tag => tag.id === Number(condition.value))" :value="condition.value">{{ t('Unavailable reference') }} #{{ condition.value }}</option>
                            <option v-for="tag in tags" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                        </template>
                        <template v-else>
                            <option v-if="condition.value !== '' && !connections.some(connection => connection.id === Number(condition.value))" :value="condition.value">{{ t('Unavailable reference') }} #{{ condition.value }}</option>
                            <option v-for="connection in connections" :key="connection.id" :value="connection.id">{{ connection.chat_title || connection.name }}</option>
                        </template>
                    </select>
                    <select v-else-if="condition.field === 'file_type' || condition.field === 'status'" :value="condition.value" class="w-full rounded-md border bg-background px-2 py-1.5 text-xs" :aria-label="t('Rule value')" @change="patch(index, { value: ($event.target as HTMLSelectElement).value })">
                        <option v-for="value in condition.field === 'file_type' ? types : statuses" :key="value" :value="value">{{ value }}</option>
                    </select>
                    <Input v-else :model-value="String(condition.value)" :aria-label="t('Rule value')" required class="h-8 text-xs" :type="condition.field === 'size' || condition.operator === 'last_days' ? 'number' : ['created_at','updated_at'].includes(condition.field) ? 'date' : 'text'" :min="condition.operator === 'last_days' ? 1 : 0" :max="condition.operator === 'last_days' ? 3650 : undefined" :maxlength="condition.field === 'extension' ? 32 : 255" @update:model-value="value => changeValue(index, value)" />
                </div>
            </div>
        </div>
        <Button type="button" size="sm" variant="outline" :disabled="conditions.length >= 20" @click="emit('update:conditions', [...conditions, newFileCondition()])"><Plus class="size-3.5" />{{ t('Add condition') }}</Button>
    </section>
</template>
