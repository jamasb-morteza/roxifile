import assert from 'node:assert/strict';
import test from 'node:test';
import { mediaResumeKey, readMediaResume, writeMediaResume, resumeQueue, resumePosition, resumeTimeLabel } from '../../resources/js/lib/mediaResume.ts';

const state = { version: 1, epoch: 'epoch', playlistId: 9, queue: [3, -4, 1], unshuffled: [1, 3, -4], trackId: -4, position: 92.5, shuffle: true, repeat: 'playlist' };
function storage() {
    const values = new Map();
    return { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) };
}

test('resume saves exact mixed queue, position, playlist and playback modes per account and login epoch', () => {
    const local = storage();
    writeMediaResume(local, 2, state);
    assert.deepEqual(readMediaResume(local, 2, 'epoch'), state);
    assert.equal(readMediaResume(local, 3, 'epoch'), null);
    assert.equal(readMediaResume(local, 2, 'new-epoch'), null);
});

test('corrupt and invalid resume data cannot break playback', () => {
    const local = storage();
    local.setItem(mediaResumeKey(2), '{broken');
    assert.equal(readMediaResume(local, 2, 'epoch'), null);
    local.setItem(mediaResumeKey(2), JSON.stringify({ ...state, trackId: 55 }));
    assert.equal(readMediaResume(local, 2, 'epoch'), null);
    local.setItem(mediaResumeKey(2), JSON.stringify({ ...state, queue: [3, -4, -4, 0, '1'], position: -9 }));
    const restored = readMediaResume(local, 2, 'epoch');
    assert.deepEqual(restored.queue, [3, -4]);
    assert.equal(restored.position, 0);
    assert.doesNotThrow(() => writeMediaResume({ setItem() { throw Error('quota'); } }, 2, state));
});

test('resume uses fresh catalog, preserves saved order, and excludes unavailable tracks', () => {
    const current = { id: -4, name: 'current' };
    const other = { id: 1, name: 'other' };
    assert.deepEqual(resumeQueue(state, [other, current]), { track: current, queue: [-4, 1], unshuffled: [1, -4], tracks: [current, other] });
    assert.equal(resumeQueue(state, [other]).track, undefined);
});

test('resume position clamps to shorter media and formats elapsed time', () => {
    assert.equal(resumePosition(92.5, 120), 92.5);
    assert.equal(resumePosition(92.5, 40), 39.75);
    assert.equal(resumePosition(0, 0), 0);
    assert.equal(resumeTimeLabel(92.5), '1:32');
});
