import assert from 'node:assert/strict';
import test from 'node:test';
import { spectrumBands, smoothBands } from '../../resources/js/lib/mediaVisualizer.ts';

test('spectrum represents actual audio energy and silence', () => {
    assert.deepEqual(spectrumBands(new Uint8Array(1024), 48000, 64), Array(64).fill(0));
    assert.deepEqual(spectrumBands(new Uint8Array(1024).fill(255), 48000, 64), Array(64).fill(1));
    assert.equal(spectrumBands(new Uint8Array(1024), 48000, 64).length, 64);
});
test('visualizer attacks faster than it decays', () => {
    assert.deepEqual(smoothBands([0], [1]), [0.55]);
    assert.deepEqual(smoothBands([1], [0]), [0.87]);
});
