import test from 'node:test';
import assert from 'node:assert/strict';
import { tusModeEnabled,useTusUpload,browserTransferError } from '../../resources/js/lib/tusUploadQueue.ts';
const scope={instance:'a'.repeat(64),account:'b'.repeat(64)};
const plain={method:'personal',encryption_mode:'none'};
const protectedMode={method:'roxi',encryption_mode:'contents_and_metadata'};
test('mode gates are explicit; bot and zero-byte plaintext stay legacy',()=>{
    assert.equal(useTusUpload(undefined,plain,scope,1),false);
    assert.equal(useTusUpload({plaintext:false,encrypted:true},plain,scope,1),false);
    assert.equal(useTusUpload({plaintext:true,encrypted:false},plain,scope,1),true);
    assert.equal(useTusUpload({plaintext:true,encrypted:false},protectedMode,scope,1),false);
    assert.equal(useTusUpload({plaintext:false,encrypted:true},protectedMode,scope,0),true);
    assert.equal(useTusUpload({plaintext:true,encrypted:true},{...plain,method:'bot'},scope,1),false);
    assert.equal(useTusUpload({plaintext:true,encrypted:true},plain,scope,0),false);
    assert.equal(useTusUpload({plaintext:true,encrypted:true},plain,null,1),false);
    assert.equal(tusModeEnabled({plaintext:true,encrypted:false},plain,1),true);
});
test('capacity, checksum and auth errors are categorized',()=>{
    assert.match(browserTransferError(503),/capacity/);
    assert.match(browserTransferError(460),/checksum/);
    assert.match(browserTransferError(403),/no longer/);
});
