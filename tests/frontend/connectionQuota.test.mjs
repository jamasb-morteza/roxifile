import test from 'node:test';
import assert from 'node:assert/strict';
import { quotaBytes, connectionQuotaState } from '../../resources/js/lib/storageDashboard.ts';

test('quota input converts exact whole byte, MiB and GiB units and rejects unsafe values',()=>{
    assert.equal(quotaBytes('1','GiB'),1024**3);
    assert.equal(quotaBytes(' 23 ','MiB'),23*1024**2);
    assert.equal(quotaBytes('9007199254740991','bytes'),Number.MAX_SAFE_INTEGER);
    for(const input of ['','0','-1','1.5','1e9','9007199254740992','Infinity','NaN'])assert.equal(quotaBytes(input,'bytes'),null);
    assert.equal(quotaBytes('9999999999999','GiB'),null);
});
test('connection warning threshold is independent of account threshold and an optional cap stays optional',()=>{
    const row={id:1,name:'chat',status:'connected',limit_bytes:100,used_bytes:49,remaining_bytes:51,effective_remaining_bytes:51,warning_percent:50,revision:0};
    assert.equal(connectionQuotaState(row),'normal');
    assert.equal(connectionQuotaState({...row,used_bytes:50}),'near');
    assert.equal(connectionQuotaState({...row,used_bytes:99,warning_percent:100}),'normal');
    assert.equal(connectionQuotaState({...row,used_bytes:100,warning_percent:100}),'full');
    assert.equal(connectionQuotaState({...row,used_bytes:150}),'full');
    assert.equal(connectionQuotaState({...row,limit_bytes:null,used_bytes:150}),'normal');
});
