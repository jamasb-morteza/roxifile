<script setup lang="ts">
import { computed, ref } from 'vue';
import { Heart, Star } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';

const props = defineProps<{ favorite: boolean; rating: number | null; disabled?: boolean }>();
const emit = defineEmits<{ favorite: [value: boolean]; rating: [value: number | null] }>();
const { t } = useLocalization();
const preview = ref<number | null>(null);
const displayed = computed(() => preview.value ?? props.rating ?? 0);
function choose(value: number): void {
    preview.value = null;
    emit('rating', props.rating === value ? null : value);
}
</script>

<template>
    <div class="flex shrink-0 items-center gap-1" @click.stop>
        <Button type="button" variant="ghost" size="icon" class="size-8" :disabled="disabled"
            :aria-pressed="favorite" :aria-label="favorite ? t('Remove from favorites') : t('Add to favorites')"
            :title="favorite ? t('Remove from favorites') : t('Add to favorites')" @click="emit('favorite', !favorite)">
            <Heart class="size-4" :class="favorite ? 'fill-rose-500 text-rose-500' : 'text-muted-foreground'" />
        </Button>
        <div dir="ltr" role="group" :aria-label="t('Rating')" class="flex items-center gap-0.5" @mouseleave="preview = null">
            <div v-for="star in 5" :key="star" class="relative flex h-7 w-5 shrink-0 items-center justify-center">
                <Star class="pointer-events-none size-4 text-muted-foreground/65" aria-hidden="true" />
                <div class="pointer-events-none absolute top-1/2 left-1/2 size-4 -translate-x-1/2 -translate-y-1/2 overflow-hidden"
                    :style="{ clipPath: 'inset(0 ' + (100 - Math.max(0, Math.min(2, displayed - (star - 1) * 2)) * 50) + '% 0 0)' }">
                    <Star class="size-4 fill-amber-400 text-amber-400" aria-hidden="true" />
                </div>
                <button v-for="half in 2" :key="half" type="button" class="absolute inset-y-0 w-1/2 rounded-sm focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none disabled:cursor-default"
                    :class="half === 1 ? 'left-0' : 'right-0'"
                    :disabled="disabled" :aria-label="(star * 2 - 2 + half) + ' / 10'"
                    :title="(star * 2 - 2 + half) + ' / 10'"
                    :aria-pressed="rating === star * 2 - 2 + half"
                    @mouseenter="!disabled && (preview = star * 2 - 2 + half)"
                    @focus="!disabled && (preview = star * 2 - 2 + half)" @blur="preview = null"
                    @click="choose(star * 2 - 2 + half)" />
            </div>
            <span class="text-muted-foreground ml-1 min-w-8 text-center text-[10px] tabular-nums" :title="t('Rating')">{{ displayed || '—' }}/10</span>
        </div>
    </div>
</template>
