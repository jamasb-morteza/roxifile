<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { BookOpen, Globe, FolderGit2 } from '@lucide/vue';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import { documentation } from '@/routes';

defineProps<{ guides: { en: string; fa: string } }>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Documentation', href: documentation().url }] },
});

const { locale, t } = useLocalization();
const language = ref<'en' | 'fa'>(locale.value);
watch(locale, value => { language.value = value; });
</script>

<template>
    <Head :title="t('Documentation')" />
    <div class="mx-auto w-full max-w-5xl space-y-5 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-4 md:p-5">
            <div class="flex min-w-0 items-center gap-3">
                <div class="grid size-11 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><BookOpen class="size-5" /></div>
                <div>
                    <h1 class="text-xl font-semibold">{{ t('Documentation') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('RoxiFile user guide') }}</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <Globe class="size-4 text-muted-foreground" />
                <div class="flex rounded-lg border p-0.5" role="group" :aria-label="t('Language')">
                    <Button size="sm" :variant="language === 'en' ? 'default' : 'ghost'" :aria-pressed="language === 'en'" lang="en" @click="language = 'en'">English</Button>
                    <Button size="sm" :variant="language === 'fa' ? 'default' : 'ghost'" :aria-pressed="language === 'fa'" lang="fa" @click="language = 'fa'">فارسی</Button>
                </div>
            </div>
        </header>
        <!-- Content is generated from fixed, repository-controlled Markdown files with unsafe HTML and links disabled. -->
        <article :key="language" :lang="language" :dir="language === 'fa' ? 'rtl' : 'ltr'" class="guide-content min-w-0 rounded-xl border bg-card p-5 md:p-8" v-html="guides[language]" />
        <footer class="flex items-center justify-end">
            <Button variant="outline" as-child><a href="https://github.com/jamasb-morteza/roxifile" target="_blank" rel="noopener noreferrer"><FolderGit2 class="size-4" />{{ t('Repository') }}</a></Button>
        </footer>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.guide-content { overflow-wrap: anywhere; line-height: 1.85; }
.guide-content :deep(h1) { @apply mb-4 text-2xl font-bold tracking-tight; }
.guide-content :deep(h2) { @apply mt-8 mb-3 border-b pb-2 text-xl font-semibold; }
.guide-content :deep(h3) { @apply mt-5 mb-2 text-lg font-semibold; }
.guide-content :deep(p) { @apply my-3 text-sm; }
.guide-content :deep(ul) { @apply my-3 list-disc space-y-1 ps-6 text-sm; }
.guide-content :deep(ol) { @apply my-3 list-decimal space-y-1 ps-6 text-sm; }
.guide-content :deep(blockquote) { @apply my-4 border-s-4 border-primary/40 bg-muted/50 px-4 py-1 text-muted-foreground; }
.guide-content :deep(table) { @apply my-4 w-full border-collapse text-start text-sm; }
.guide-content :deep(th) { @apply border bg-muted/60 p-2 text-start font-semibold; }
.guide-content :deep(td) { @apply border p-2 align-top; }
.guide-content :deep(code) { @apply rounded bg-muted px-1 py-0.5 text-xs; }
.guide-content :deep(a) { @apply text-primary underline underline-offset-2; }
</style>
