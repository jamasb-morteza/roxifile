import assert from 'node:assert/strict';
import test from 'node:test';
import { mediaPageSizes, mediaPageSize, lastMediaPage, mediaPageNumbers } from '../../resources/js/lib/mediaPagination.ts';

test('only supported page sizes are allowed, with a sensible default', () => {
    assert.deepEqual(mediaPageSizes, [10,20,30,40,50,100,500]);
    for (const size of mediaPageSizes) assert.equal(mediaPageSize(String(size)), size);
    assert.equal(mediaPageSize(null), 50);
    assert.equal(mediaPageSize(1000), 50);
    assert.equal(lastMediaPage(6998, 50), 140);
    assert.equal(lastMediaPage(0, 50), 1);
});
test('compact navigation keeps the first, last and adjacent pages visible', () => {
    assert.deepEqual(mediaPageNumbers(1, 140), [1, 2, 'gap-140', 140]);
    assert.deepEqual(mediaPageNumbers(70, 140), [1, 'gap-69', 69, 70, 71, 'gap-140', 140]);
    assert.deepEqual(mediaPageNumbers(1, 1), [1]);
});
