import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { createTabIconController, mediaTabIcon, mediaTabTitle, nextTabFrame, tabFrameInterval } from '../../resources/js/lib/mediaTabTitle.ts';

test('title retains filename; playback uses recolored original PNG frames', () => {
    assert.equal(mediaTabTitle('Song.mp3'), 'Song.mp3 · Media Player');
    assert.equal(mediaTabTitle(null), 'Media Player');
    assert.equal(mediaTabIcon('Song.mp3', false, 2), null);
    assert.equal(mediaTabIcon(null, false, 0), null);
    const frames = [];
    for (let i = 0; i < 4; i++) {
        const icon = mediaTabIcon('Song.mp3', true, i);
        assert.equal(icon, '/media-icons/roxifile-' + i + '.png');
        const png = readFileSync(new URL('../../public' + icon, import.meta.url));
        assert.equal(png.subarray(1, 4).toString(), 'PNG');
        assert.equal(png.readUInt32BE(16), 64);
        assert.equal(png.readUInt32BE(20), 64);
        frames.push(png.toString('base64'));
    }
    assert.equal(new Set(frames).size, 4);
});
test('favicon cycles through four distinct frames every half second', () => {
    assert.equal(tabFrameInterval, 500);
    let frame = 0;
    for (const expected of [1, 2, 3, 0, 1, 2, 3, 0]) {
        frame = nextTabFrame(frame);
        assert.equal(frame, expected);
    }
});
test('favicon updates only when needed and restores the original on pause or navigation', () => {
    const attrs = new Map([['href', '/favicon.png'], ['type', 'image/png']]);
    let writes = 0;
    const controller = createTabIconController({ querySelector: () => ({
        getAttribute: name => attrs.get(name) ?? null,
        setAttribute: (name, value) => { writes++; attrs.set(name, value); },
        removeAttribute: name => attrs.delete(name),
    }) });
    controller.update('/media-icons/roxifile-2.png');
    assert.equal(attrs.get('type'), 'image/png');
    assert.equal(attrs.get('href'), '/media-icons/roxifile-2.png');
    controller.update('/media-icons/roxifile-2.png');
    assert.equal(writes, 2);
    controller.update(null);
    assert.equal(attrs.get('href'), '/favicon.png');
    controller.update('/media-icons/roxifile-3.png');
    controller.restore();
    assert.equal(attrs.get('href'), '/favicon.png');
    assert.equal(attrs.get('type'), 'image/png');
});
