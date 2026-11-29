import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');

test('footer points to RoxiFile repository and opens internal documentation through Inertia', () => {
    const sidebar = read('resources/js/components/AppSidebar.vue');
    const footer = read('resources/js/components/NavFooter.vue');
    assert.match(sidebar, /href: 'https:\/\/github\.com\/jamasb-morteza\/roxifile',\s*external: true/);
    assert.match(sidebar, /href: documentation\(\)/);
    assert.doesNotMatch(sidebar, /laravel\/vue-starter-kit|laravel\.com\/docs\/starter-kits/);
    assert.match(footer, /v-if="item.external"/);
    assert.match(footer, /<Link v-else :href="item.href">/);
});

test('documentation has paired sections and switches content direction with language', () => {
    const en = read('docs/USER_GUIDE.en.md');
    const fa = read('docs/USER_GUIDE.fa.md');
    assert.equal((en.match(/^## /gm) ?? []).length, 9);
    assert.equal((fa.match(/^## /gm) ?? []).length, 9);
    const page = read('resources/js/pages/Documentation.vue');
    assert.match(page, /ref<'en' \| 'fa'>\(locale.value\)/);
    assert.match(page, /:dir="language === 'fa' \? 'rtl' : 'ltr'"/);
    assert.match(page, /v-html="guides\[language\]"/);
});
