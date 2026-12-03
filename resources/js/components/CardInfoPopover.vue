<script setup lang="ts">
import { Info, X } from '@lucide/vue';
import { PopoverClose, PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';

defineProps<{ title: string; dir?: 'ltr' | 'rtl' }>();
const open = ref(false);
</script>

<template>
    <PopoverRoot v-model:open="open">
        <PopoverTrigger as-child>
            <Button type="button" size="icon-sm" variant="ghost" class="text-muted-foreground hover:text-foreground data-[state=open]:bg-accent" :aria-label="title" :title="title" data-test="card-info-trigger">
                <Info class="size-4" />
            </Button>
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                :aria-label="title"
                :dir="dir"
                align="end"
                :side-offset="8"
                :collision-padding="12"
                class="bg-popover text-popover-foreground data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=open]:fade-in-0 data-[state=closed]:fade-out-0 data-[state=open]:zoom-in-95 data-[state=closed]:zoom-out-95 z-50 w-80 max-w-[calc(100vw-1.5rem)] max-h-(--reka-popover-content-available-height) origin-(--reka-popover-content-transform-origin) overflow-y-auto rounded-xl border p-4 shadow-lg"
            >
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h3 class="min-w-0 break-words text-sm font-semibold">{{ title }}</h3>
                    <PopoverClose as-child>
                        <Button type="button" variant="ghost" size="icon-sm" aria-label="Close details" title="Close details"><X class="size-4" /></Button>
                    </PopoverClose>
                </div>
                <slot :close="() => { open = false; }" />
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
