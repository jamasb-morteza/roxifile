import assert from 'node:assert/strict';
import test from 'node:test';
import { mediaPageSizes, mediaPageSize, lastMediaPage, mediaPageNumbers, parseMediaPage } from '../../resources/js/lib/mediaPagination.ts';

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

test('direct page navigation validates whole numbers and current page bounds', () => {
    for (const [input, expected] of [['1', 1], ['140', 140], [' 70 ', 70], ['۰۰۷', 7], ['١٤٠', 140]]) {
        assert.equal(parseMediaPage(input, 140), expected);
    }
    for (const input of ['', ' ', '0', '-1', '+1', '1.5', '1.0', '1e2', '0x10', '141', '1 2', 'Infinity', '9007199254740993']) {
        assert.equal(parseMediaPage(input, 140), null, input);
    }
    assert.equal(parseMediaPage('2', 1), null);
    assert.equal(parseMediaPage('1', 1), 1);
});
