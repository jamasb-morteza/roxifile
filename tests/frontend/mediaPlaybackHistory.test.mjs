import assert from 'node:assert/strict';
import test from 'node:test';

void test('queues playback once per event and keeps separate accounts isolated', async () => {
    const { pendingMediaPlayback, queueMediaPlayback } =
        await import('../../resources/js/lib/mediaPlaybackHistory.ts');
    const values = new Map();
    const storage = {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
    };

    queueMediaPlayback(storage, 4, { fileId: 12, eventId: 'event-1' });
    queueMediaPlayback(storage, 4, { fileId: 12, eventId: 'event-1' });
    queueMediaPlayback(storage, 5, { fileId: 12, eventId: 'event-2' });

    assert.deepEqual(pendingMediaPlayback(storage, 4), [
        { fileId: 12, eventId: 'event-1' },
    ]);
    assert.deepEqual(pendingMediaPlayback(storage, 5), [
        { fileId: 12, eventId: 'event-2' },
    ]);
});

void test('retains failed syncs and removes events after the server accepts them', async () => {
    const { pendingMediaPlayback, queueMediaPlayback, syncMediaPlayback } =
        await import('../../resources/js/lib/mediaPlaybackHistory.ts');
    const values = new Map([['roxifile.browser-account', '4']]);
    const storage = {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
    };
    queueMediaPlayback(storage, 4, { fileId: 12, eventId: 'event-1' });
    const previousDocument = globalThis.document;
    const previousFetch = globalThis.fetch;
    globalThis.document = { cookie: 'XSRF-TOKEN=test-token' };
    let status = 503;
    globalThis.fetch = async (url, options) => {
        assert.equal(url, '/media/tracks/12/playback');
        assert.equal(JSON.parse(options.body).event_id, 'event-1');
        return { ok: status === 204 };
    };
    try {
        assert.deepEqual(
            await syncMediaPlayback(
                storage,
                4,
                (id) => '/media/tracks/' + id + '/playback',
            ),
            [],
        );
        assert.equal(pendingMediaPlayback(storage, 4).length, 1);
        status = 204;
        assert.deepEqual(
            await syncMediaPlayback(
                storage,
                4,
                (id) => '/media/tracks/' + id + '/playback',
            ),
            [12],
        );
        assert.deepEqual(pendingMediaPlayback(storage, 4), []);
    } finally {
        globalThis.document = previousDocument;
        globalThis.fetch = previousFetch;
    }
});

test('listening duration measures real playback, excludes seeks and pauses and accounts for playback rate', async () => {
    const { listenedMilliseconds } = await import('../../resources/js/lib/mediaPlaybackHistory.ts');
    const sample = { position: 10, clock: 1000, rate: 1, playing: true, seeking: false };
    assert.equal(listenedMilliseconds(sample, { ...sample, position: 12, clock: 3000 }), 2000);
    assert.equal(listenedMilliseconds(sample, { ...sample, position: 120, clock: 3000, seeking: true }), 0);
    assert.equal(listenedMilliseconds(sample, { ...sample, position: 120, clock: 3000 }), 0);
    assert.equal(listenedMilliseconds({ ...sample, playing: false }, { ...sample, clock: 3000 }), 0);
    assert.equal(listenedMilliseconds({ ...sample, rate: 2 }, { ...sample, position: 14, clock: 3000 }), 2000);
    assert.equal(listenedMilliseconds(sample, { ...sample, position: 11, clock: 3000 }), 1000);
});

test('queued listening snapshots are monotonic even when a previous snapshot is in flight', async () => {
    const { pendingMediaPlayback, queueMediaPlayback, syncMediaPlayback } = await import('../../resources/js/lib/mediaPlaybackHistory.ts');
    const values = new Map([['roxifile.browser-account', '4']]);
    const storage = { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) };
    const event = { fileId: -12, eventId: 'event-1', listenedMs: 1000 };
    queueMediaPlayback(storage, 4, event);
    queueMediaPlayback(storage, 4, { ...event, listenedMs: 500 });
    assert.equal(pendingMediaPlayback(storage, 4)[0].listenedMs, 1000);
    const originalFetch = globalThis.fetch;
    const originalDocument = globalThis.document;
    globalThis.document = { cookie: '' };
    globalThis.fetch = async (url, options) => {
        assert.equal(JSON.parse(options.body).listened_ms, 1000);
        queueMediaPlayback(storage, 4, { ...event, listenedMs: 2000 });
        return { ok: true };
    };
    try {
        await syncMediaPlayback(storage, 4, id => '/media/chat-tracks/' + -id + '/playback');
        assert.equal(pendingMediaPlayback(storage, 4)[0].listenedMs, 2000);
    } finally {
        globalThis.fetch = originalFetch;
        globalThis.document = originalDocument;
    }
});
