import assert from 'node:assert/strict';
import test from 'node:test';
import { spectrumBands, smoothBands, visualizerModes, visualizerPreference, readVisualizerMode, saveVisualizerMode } from '../../resources/js/lib/mediaVisualizer.ts';

test('spectrum represents actual audio energy and silence', () => {
    assert.deepEqual(spectrumBands(new Uint8Array(1024), 48000, 64), Array(64).fill(0));
    assert.deepEqual(spectrumBands(new Uint8Array(1024).fill(255), 48000, 64), Array(64).fill(1));
    assert.equal(spectrumBands(new Uint8Array(1024), 48000, 64).length, 64);
});
test('visualizer attacks faster than it decays', () => {
    assert.deepEqual(smoothBands([0], [1]), [0.55]);
    assert.deepEqual(smoothBands([1], [0]), [0.87]);
});

test('wave is the default and invalid or inaccessible preferences fall back safely', () => {
    const storage = { getItem: () => null };
    assert.equal(readVisualizerMode(storage), 'wave');
    assert.equal(readVisualizerMode({ getItem: () => 'invalid' }), 'wave');
    assert.equal(readVisualizerMode({ getItem: () => { throw new Error('blocked'); } }), 'wave');
});

test('every visualizer mode persists across player mounts', () => {
    const values = new Map();
    const storage = { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) };
    for (const mode of visualizerModes) {
        saveVisualizerMode(storage, mode);
        assert.equal(values.get(visualizerPreference), mode);
        assert.equal(readVisualizerMode(storage), mode);
    }
});
