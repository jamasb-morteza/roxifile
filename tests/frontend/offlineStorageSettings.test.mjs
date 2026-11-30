import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    offlineSettingsGuard,
    preferredOfflineDriver,
    setPreferredOfflineDriver,
    summarizeOfflineUsage,
} from '../../resources/js/lib/offlineStorageSettings.ts';
import { defaultOfflineStorageDriver } from '../../resources/js/lib/offlineStorage.ts';
import english from '../../lang/en.json' with { type: 'json' };
import persian from '../../lang/fa.json' with { type: 'json' };

function setup(context) {
    const values = new Map([['roxifile.browser-account', '7']]);
    const previous = Object.getOwnPropertyDescriptor(
        globalThis,
        'localStorage',
    );
    Object.defineProperty(globalThis, 'localStorage', {
        configurable: true,
        value: {
            getItem: (key) => values.get(key) ?? null,
            setItem: (key, value) => values.set(key, value),
        },
    });
    context.after(() => {
        if (previous)
            Object.defineProperty(globalThis, 'localStorage', previous);
        else delete globalThis.localStorage;
    });
    return values;
}

test('offline preference defaults to OPFS and only a connected local directory can be selected', (context) => {
    setup(context);
    assert.equal(preferredOfflineDriver(7), 'opfs');
    for (const status of [
        'unsupported',
        'unconfigured',
        'permission-required',
        'permission-denied',
        'missing-directory',
    ]) {
        assert.throws(
            () => setPreferredOfflineDriver(7, 'local', status),
            /Connect/,
        );
        assert.equal(preferredOfflineDriver(7), 'opfs');
    }
    setPreferredOfflineDriver(7, 'local', 'ready');
    assert.equal(preferredOfflineDriver(7), 'local');
    assert.equal(defaultOfflineStorageDriver.id, 'opfs');
});

test('disconnected local storage retains its preference until explicit fallback', (context) => {
    setup(context);
    setPreferredOfflineDriver(7, 'local', 'ready');
    assert.throws(
        () => setPreferredOfflineDriver(7, 'local', 'permission-denied'),
        /Connect/,
    );
    assert.equal(preferredOfflineDriver(7), 'local');
    setPreferredOfflineDriver(7, 'opfs', 'permission-denied');
    assert.equal(preferredOfflineDriver(7), 'opfs');
    assert.throws(
        () => setPreferredOfflineDriver(7, 'unknown', 'ready'),
        /Unknown/,
    );
});

test('preferences are account scoped and logout invalidates a pending settings action', (context) => {
    const values = setup(context);
    setPreferredOfflineDriver(7, 'local', 'ready');
    const current = offlineSettingsGuard(7);
    assert.equal(current(), true);
    values.set('roxifile.browser-account', '8');
    assert.equal(current(), false);
    assert.equal(preferredOfflineDriver(8), 'opfs');
    assert.throws(() => preferredOfflineDriver(7), /active account changed/);
    assert.throws(
        () => setPreferredOfflineDriver(7, 'opfs', 'ready'),
        /active account changed/,
    );
    values.set('roxifile.browser-account', '7');
    values.set('roxifile.browser-epoch.7', 'logged-out');
    assert.equal(current(), false);
    assert.equal(preferredOfflineDriver(7), 'local');
});

test('usage counts legacy OPFS, local and unavailable copies without reading plaintext metadata', () => {
    const copies = [
        { size: 100, available: true },
        { storage_driver: 'opfs', size: 50, available: false },
        { storage_driver: 'local', size: 200, available: true },
        { storage_driver: 'local', size: 400, available: false },
        { storage_driver: 'local', size: -1, available: false },
        { storage_driver: 'unknown', size: 999, available: true },
    ];
    assert.deepEqual(summarizeOfflineUsage(copies), {
        opfs: { count: 2, bytes: 150, available: 1, availableBytes: 100 },
        local: { count: 3, bytes: 600, available: 1, availableBytes: 200 },
    });
    assert.deepEqual(summarizeOfflineUsage([]).local, {
        count: 0,
        bytes: 0,
        available: 0,
        availableBytes: 0,
    });
});

test('offline settings navigation and UI expose localized explicit actions without changing the download driver', () => {
    const source = readFileSync(
        new URL(
            '../../resources/js/pages/settings/OfflineStorage.vue',
            import.meta.url,
        ),
        'utf8',
    );
    const navigation = readFileSync(
        new URL(
            '../../resources/js/layouts/settings/Layout.vue',
            import.meta.url,
        ),
        'utf8',
    );
    assert.match(
        navigation,
        /title: 'Offline Storage & Sync'[\s\S]*?href: editOfflineStorage\(\)/,
    );
    assert.match(source, /localFilesystemStorage\.select\(id\)/);
    assert.match(source, /localFilesystemStorage\.prepareReconnect\(id\)/);
    assert.match(source, /setPreferredOfflineDriver\(id, driver, status\)/);
    assert.match(source, /preferred === 'local'\s*&&\s*localStatus !== 'ready'/);
    assert.match(source, /@click="chooseDriver\(driver.id\)"/);
    assert.match(source, /summarizeOfflineUsage\(catalog.value.copies\)/);
    for (const key of [
        'Offline Storage & Sync',
        'Browser Storage',
        'Local File System',
        'Choose directory',
        'Change directory',
        'Reconnect directory',
        'Permission denied',
        'Use Browser Storage',
        'Your preferred local storage is unavailable.',
        ':count available offline',
        'Offline storage usage',
    ]) {
        assert.ok(english[key], key);
        assert.ok(persian[key], key);
        assert.notEqual(persian[key], english[key], key);
    }
});

test('migration settings expose both directions, cancellation and a distinct localized removal confirmation', () => {
    const source = readFileSync(new URL('../../resources/js/pages/settings/OfflineStorage.vue', import.meta.url), 'utf8');
    assert.match(source, /@click="selectMigrationSource\('opfs'\)"/);
    assert.match(source, /@click="selectMigrationSource\('local'\)"/);
    assert.match(source, /@click="startMigration\(\)"/);
    assert.match(source, /@click="migrationRequest\?\.abort\(\)"/);
    assert.match(source, /<Dialog v-model:open="confirmRemoval">[\s\S]*?@click="startMigration\(true\)"/);
    assert.match(source, /if \(removeSources && !confirmRemoval.value\) return/);
    for (const key of [
        'Migrate existing offline copies',
        'Browser Storage to Local File System',
        'Local File System to Browser Storage',
        'Copy or resume migration',
        'Verifying offline bytes…',
        'Migration paused. Run the same direction again to resume.',
        'Remove verified source copies?',
        'Confirm source removal',
    ]) {
        assert.ok(english[key], key);
        assert.ok(persian[key], key);
        assert.notEqual(persian[key], english[key], key);
    }
});

test('recovery settings expose explicit code saving, directory restore and separate destructive confirmations', () => {
    const source = readFileSync(
        new URL(
            '../../resources/js/pages/settings/OfflineStorage.vue',
            import.meta.url,
        ),
        'utf8',
    );
    assert.match(source, /@click="generateRecoveryCode"/);
    assert.match(source, /!recoveryCodeSaved.value/);
    assert.match(source, /@click="restoreRecovery"/);
    assert.match(
        source,
        /<Dialog v-model:open="confirmOrphans">[\s\S]*?@click="cleanOrphans"/,
    );
    assert.match(
        source,
        /<Dialog v-model:open="confirmPrivateOrphans">[\s\S]*?@click="cleanPrivateOrphans"/,
    );
    for (const key of [
        'Recovery code',
        'Enable encrypted recovery',
        'Choose folder and recover catalog',
        'Offline file contents changed',
        'Possible renamed offline file; restore its original name',
        'Confirm orphan cleanup',
    ]) {
        assert.ok(english[key], key);
        assert.ok(persian[key], key);
        assert.notEqual(persian[key], english[key], key);
    }
});

test('selective pin controls are wired to files, media and the settings manager with localized budget and confirmation', () => {
    const read = path => readFileSync(new URL('../../resources/js/'+path,import.meta.url),'utf8');
    assert.match(read('pages/files/Index.vue'), /OfflinePinButton[^>]+kind="folder"/);
    assert.match(read('pages/files/Index.vue'), /OfflinePinButton[^>]+kind="file"/);
    assert.match(read('pages/media/Index.vue'), /OfflinePinButton[^>]+kind="playlist"/);
    assert.match(read('pages/media/Index.vue'), /OfflinePinButton[^>]+kind="favorites"/);
    assert.match(read('pages/settings/OfflineStorage.vue'), /<OfflinePinManager :account="account"/);
    assert.match(read('components/OfflinePinManager.vue'), /freeUnpinnedOfflineSpace\([\s\S]*?true/);
    for(const key of ['Pin for offline sync','Selective offline sync','Sync pins now','Pause offline sync','Offline storage budget','Free up space','Confirm offline removal']) {
        assert.ok(english[key],key);
        assert.ok(persian[key],key);
        assert.notEqual(english[key],persian[key],key);
    }
});
