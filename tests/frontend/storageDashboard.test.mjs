import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { usagePercent, quotaState, usageSegments } from '../../resources/js/lib/storageDashboard.ts';

test('quota bars clamp to the available width while preserving over-quota warnings',()=>{
    assert.equal(usagePercent(0,100),0);
    assert.equal(usagePercent(40,100),40);
    assert.equal(usagePercent(120,100),100);
    assert.equal(usagePercent(1,0),100);
    assert.equal(usagePercent(-1,100),0);
    assert.equal(usagePercent(NaN,100),0);
    assert.equal(quotaState(79,100),'normal');
    assert.equal(quotaState(80,100),'near');
    assert.equal(quotaState(100,100),'full');
    assert.equal(quotaState(0,0),'full');
});
test('stacked bars never exceed 100 percent, including over-quota and empty accounts',()=>{
    assert.deepEqual(usageSegments([25,15,10],100),[25,15,10]);
    assert.deepEqual(usageSegments([80,20,100],100),[40,10,50]);
    assert.deepEqual(usageSegments([0,0],0),[0,0]);
    assert.deepEqual(usageSegments([-1,NaN,20],100),[0,0,20]);
});
test('dashboard is read-only and links to existing scoped file manager workflows',async()=>{
    const page=await readFile(new URL('../../resources/js/pages/files/StorageDashboard.vue',import.meta.url),'utf8');
    const groups=await readFile(new URL('../../resources/js/components/StorageUsageBreakdown.vue',import.meta.url),'utf8');
    assert.match(page,/router\.reload\(\{only:\['storage'\]/);
    assert.match(page,/trash:1,scope:'all'/);
    assert.match(page,/scope:'all',duplicates_only:1/);
    assert.match(page,/file:file.uuid/);
    assert.doesNotMatch(page,/router\.(post|delete|patch)|fetch\(/);
    assert.match(groups,/directory_id:id/);
    assert.match(groups,/telegram_connection_id:id/);
    assert.match(groups,/telegram_account_id:id/);
    assert.match(groups,/scope:'all',file_type:row.id/);
});
