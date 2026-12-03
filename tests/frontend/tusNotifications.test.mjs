import test from 'node:test';
import assert from 'node:assert/strict';
import { createTusNotifications } from '../../resources/js/lib/tusNotifications.ts';
import { readCancelled, writeCancelled } from '../../resources/js/lib/tusCancelledHistory.ts';

const row={id:'4a8292cc-7ff8-4a46-9550-a97d408942e7',length:100,received:100,acknowledged:50,state:'received',telegram_state:'forwarding',generation:1};
test('notifications baseline initial history, dedupe polls and publication cleanup, never announce ingress as completion',()=>{
    const notices=createTusNotifications();
    assert.deepEqual(notices.update([row]),[]);
    assert.deepEqual(notices.update([{...row,acknowledged:100,telegram_state:'finalizing'}]),[]);
    const published={...row,acknowledged:100,telegram_state:'published',publication_confirmed:true};
    assert.deepEqual(notices.update([published]),[{id:row.id,generation:1,type:'completed'}]);
    assert.deepEqual(notices.update([{...published,state:'cleaned'}]),[]);
    assert.deepEqual(notices.update([]),[]);
    assert.deepEqual(notices.update([published]),[]);
    assert.deepEqual(notices.update([{...row,generation:2,telegram_state:'retrying'}]),[{id:row.id,generation:2,type:'retrying'}]);
    assert.deepEqual(notices.update([{...row,generation:2,telegram_state:'failed'}]),[{id:row.id,generation:2,type:'failed'}]);
    assert.deepEqual(notices.update([{...row,generation:2,telegram_state:'needs_review'}]),[{id:row.id,generation:2,type:'review'}]);
});
test('local confirmed cancellation receipt is scoped, redacted, bounded, clearable and expires',()=>{
    const m=new Map();const storage={getItem:k=>m.get(k)??null,setItem:(k,v)=>m.set(k,v)};
    const scope='a'.repeat(64);const other='b'.repeat(64);const now=123456789;
    assert.deepEqual(writeCancelled(scope,storage,row.id,false,now),[{id:row.id,at:now}]);
    assert.deepEqual(readCancelled(other,storage,now),[]);
    assert.deepEqual(readCancelled(scope,storage,now+86400000),[]);
    assert.deepEqual(writeCancelled(scope,storage,row.id,true,now),[]);
    assert.equal(JSON.stringify([...m.values()]).includes('filename'),false);
});
