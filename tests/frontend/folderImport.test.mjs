import test from 'node:test';
import assert from 'node:assert/strict';
import { folderPlanFromFiles, folderPlanFromEntries } from '../../resources/js/lib/folderImport.ts';

const file = (name, path) => ({ name, webkitRelativePath: path });
const fileEntry = (name) => ({ name, isFile: true, isDirectory: false, file: resolve => resolve(file(name, '')) });
const dirEntry = (name, batches) => ({
    name, isFile: false, isDirectory: true,
    createReader() {
        let index = 0;
        return { readEntries: resolve => resolve(batches[index++] ?? []) };
    },
});

test('folder picker preserves nested destinations and only creates each ancestor once', () => {
    const files = [file('one.txt','Root/Docs/one.txt'), file('two.txt','Root/Docs/two.txt'), file('three.txt','Root/three.txt')];
    const plan = folderPlanFromFiles(files);
    assert.deepEqual(plan.paths, ['Root', 'Root/Docs']);
    assert.deepEqual(plan.files.map(row => row.directory), ['Root/Docs', 'Root/Docs', 'Root']);
    assert.equal(plan.files[0].file, files[0]);
});

test('folder drop reads all directory batches and preserves empty directories and loose files', async () => {
    const plan = await folderPlanFromEntries([
        dirEntry('Root', [[dirEntry('Empty', [])], [fileEntry('a.txt')], [dirEntry('Nested', [[fileEntry('b.txt')]])]]),
        fileEntry('loose.txt'),
    ], new AbortController().signal);
    assert.deepEqual(plan.paths, ['Root', 'Root/Empty', 'Root/Nested']);
    assert.deepEqual(plan.files.map(row => [row.file.name, row.directory]), [['a.txt','Root'], ['b.txt','Root/Nested'], ['loose.txt',null]]);
});

test('folder traversal rejects malformed paths, excessive files and cancellation', async () => {
    for (const path of ['Root/../a.txt', '/Root/a.txt', 'Root//a.txt', 'Root/other.txt', 'Root/ /a.txt']) {
        assert.throws(() => folderPlanFromFiles([file('a.txt',path)]));
    }
    assert.throws(() => folderPlanFromFiles(Array.from({length:501}, () => file('a.txt','Root/a.txt'))));
    const abort = new AbortController();
    abort.abort();
    await assert.rejects(folderPlanFromEntries([dirEntry('Root', [])], abort.signal), { name: 'AbortError' });
});
