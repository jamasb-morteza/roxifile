import test from 'node:test';
import assert from 'node:assert/strict';
import { crc32 } from 'node:zlib';
import { buildZipCollection, readZipEntry, ZIP_COLLECTION_MAX_BYTES } from '../../resources/js/lib/zipCollection.ts';

const encoder = new TextEncoder();
const decoder = new TextDecoder();
test('ZIP32 local and central directory offsets, UTF8 names, CRC and exact stored payloads', async () => {
    const source = ['123456789','content','', 'متن'].map(value => encoder.encode(value));
    const blob = buildZipCollection([
        {name:'../report.txt', bytes:source[0]},
        {name:'.._REPORT.txt', bytes:source[1]},
        {name:'CON', bytes:source[2]},
        {name:'پرونده.txt', bytes:source[3]},
    ]);
    assert.equal(blob.type, 'application/zip');
    const bytes = new Uint8Array(await blob.arrayBuffer());
    const view = new DataView(bytes.buffer);
    const u16 = at => view.getUint16(at,true);
    const u32 = at => view.getUint32(at,true);
    const end = bytes.length - 22;
    assert.equal(u32(end),0x06054b50);
    assert.equal(u16(end+10),4);
    let at = u32(end+16);
    assert.equal(at + u32(end+12),end);
    const names = [];
    for (let index = 0; index < source.length; index++) {
        assert.equal(u32(at),0x02014b50);
        assert.equal(u16(at+8),0x0800);
        const length = u16(at+28);
        const name = decoder.decode(bytes.subarray(at+46,at+46+length));
        names.push(name);
        const offset = u32(at+42);
        assert.equal(u32(offset),0x04034b50);
        assert.equal(u16(offset+6),0x0800);
        assert.equal(u16(offset+8),0);
        assert.equal(u32(offset+14),crc32(source[index]));
        assert.equal(u32(at+16),crc32(source[index]));
        const size = u32(at+24);
        assert.equal(size,source[index].length);
        assert.equal(u16(offset+26),length);
        assert.deepEqual(bytes.subarray(offset+30+length,offset+30+length+size),source[index]);
        assert.equal(decoder.decode(bytes.subarray(offset+30,offset+30+length)),name);
        at += 46+length;
    }
    assert.equal(at,end);
    assert.deepEqual(names,['.._report.txt','.._REPORT (2).txt','_CON','پرونده.txt']);
});
test('ZIP refuses excessive file counts and total bytes', () => {
    assert.throws(() => buildZipCollection([]));
    assert.throws(() => buildZipCollection(Array.from({length:101},()=>({name:'x',bytes:new Uint8Array()}))));
    assert.throws(() => buildZipCollection([{name:'x',bytes:new Uint8Array(ZIP_COLLECTION_MAX_BYTES+1)}]));
});
test('ZIP read rejects short, oversized, partial and aborted responses', async () => {
    const signal = new AbortController().signal;
    assert.deepEqual(await readZipEntry(new Response('abc'),3,signal),encoder.encode('abc'));
    await assert.rejects(readZipEntry(new Response('ab'),3,signal));
    await assert.rejects(readZipEntry(new Response('abcd'),3,signal));
    await assert.rejects(readZipEntry(new Response('abc',{status:206}),3,signal));
    const abort = new AbortController();
    abort.abort();
    await assert.rejects(readZipEntry(new Response('abc'),3,abort.signal), {name:'AbortError'});
});
