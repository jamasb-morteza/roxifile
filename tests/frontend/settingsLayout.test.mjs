import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');

test('settings uses available content width without the previous desktop cap', () => {
    const layout = source('layouts/settings/Layout.vue');
    assert.doesNotMatch(layout, /max-w-(?:7xl|2xl)/);
    assert.match(layout, /@container\/settings min-w-0 flex-1/);
});

test('management settings adapt columns to available content width', () => {
    for (const page of ['Connections', 'Proxies', 'Users', 'Telegram']) {
        assert.match(source(`pages/settings/${page}.vue`), /@min-\[60rem\]\/settings:grid-cols-2/);
    }
});

test('compact connection cards expose details and secondary actions through info popovers', () => {
    const admin = source('pages/settings/Connections.vue');
    const roxi = source('components/RoxiSystemConnection.vue');
    const popover = source('components/CardInfoPopover.vue');

    assert.match(popover, /<PopoverTrigger as-child>/);
    assert.match(popover, /<PopoverPortal>/);
    assert.match(popover, /<PopoverContent/);
    assert.match(popover, /:aria-label="title"/);
    assert.match(admin, /<CardInfoPopover title="Worker details">[\s\S]*?data-test="worker-cli-hint"[\s\S]*?<\/CardInfoPopover>/);
    assert.match(admin, /<CardInfoPopover :title="connection.name"[\s\S]*?edit\(connection\)[\s\S]*?verify\(connection\)[\s\S]*?removal = connection[\s\S]*?<\/CardInfoPopover>/);
    assert.match(roxi, /<CardInfoPopover title="Roxi account details"[\s\S]*?<slot name="details"\s*\/>/);
    assert.match(roxi, /roxiLoginOpen && roxiLoginStep === 'awaiting_code'/);
});

test('compact proxy cards keep probing accessible and move management into info popovers', () => {
    const proxies = source('pages/settings/Proxies.vue');
    assert.match(proxies, /<CardInfoPopover title="Proxy management">/);
    assert.match(proxies, /data-test="proxy-probe-button"/);
    assert.match(proxies, /data-test="proxy-probe-summary"/);
    assert.match(proxies, /<CardInfoPopover :title="proxy\?\.name \?\? 'No Proxy'"[\s\S]*?data-test="proxy-probe-results"[\s\S]*?setDefault\(proxy\?\.id \?\? null\)[\s\S]*?edit\(proxy\)[\s\S]*?removal = proxy[\s\S]*?<\/CardInfoPopover>/);
    assert.match(proxies, /proxy\.connections_count > 0 \|\| default_proxy_id === proxy\.id/);
});
