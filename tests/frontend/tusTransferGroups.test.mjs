import test from 'node:test';
import assert from 'node:assert/strict';
import { groupTusTransfers, tusGroup } from '../../resources/js/lib/tusTransferGroups.ts';

const row = {state:'receiving', telegram_state:'forwarding', received:80, acknowledged:40, length:100};
test('active states include fully ingressed and acknowledged files until publication',()=>{
    for (const status of ['waiting','forwarding','retrying','parts_ready','finalizing','reconciling'])
        assert.equal(tusGroup({...row,state:'received',received:100,acknowledged:100,telegram_state:status}),'active');
    assert.equal(tusGroup({...row,state:'retiring'}),'active');
});
test('completed requires confirmed publication and complete counters; unknown and review need attention',()=>{
    assert.equal(tusGroup({...row,state:'cleaned',telegram_state:'published',received:100,acknowledged:100}),'completed');
    for (const status of ['published','failed','needs_review','unknown'])
        assert.equal(tusGroup({...row,telegram_state:status}),'failed');
});
test('only explicit cancellation is cancelled; absent or expired rows are not invented',()=>{
    assert.equal(tusGroup({...row,state:'cancelled'}),'cancelled');
    assert.equal(tusGroup({...row,telegram_state:'cancelled'}),'cancelled');
    assert.equal(tusGroup({...row,state:'retiring'}),'active');
    assert.deepEqual(groupTusTransfers([]),{active:[],completed:[],failed:[],cancelled:[]});
});
test('groups are mutually exclusive and preserve ordering within each group',()=>{
    const rows=[{...row,id:'1'},{...row,id:'2',telegram_state:'failed'},{...row,id:'3',telegram_state:'published',received:100,acknowledged:100},{...row,id:'4',state:'cancelled'},{...row,id:'5'}];
    const groups=groupTusTransfers(rows);
    assert.deepEqual(Object.fromEntries(Object.entries(groups).map(([k,v])=>[k,v.map(r=>r.id)])),{active:['1','5'],completed:['3'],failed:['2'],cancelled:['4']});
});
