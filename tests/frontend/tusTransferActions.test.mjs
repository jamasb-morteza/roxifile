import test from 'node:test';
import assert from 'node:assert/strict';
import { tusActions, tusActionError, requestTusAction, TusActionError } from '../../resources/js/lib/tusTransferActions.ts';

const row = { id: '4a8292cc-7ff8-4a46-9550-a97d408942e7', state: 'receiving', telegram_state: 'failed', length: 1024, received: 768, acknowledged: 256 };
test('conservative controls never offer retry or cancellation during publication or retirement', () => {
    assert.deepEqual(tusActions(row), ['retry', 'cancel']);
    assert.deepEqual(tusActions({...row, acknowledged:768}), ['cancel']);
    for (const telegram_state of ['needs_review','reconciling','finalizing','published','unknown']) assert.deepEqual(tusActions({...row, telegram_state}), []);
    assert.deepEqual(tusActions({...row, state:'retiring'}), []);
    assert.deepEqual(tusActions({...row, id:'../../unsafe'}), []);
    assert.deepEqual(tusActions({...row, state:'cleaned', telegram_state:'published', received:1024, acknowledged:1024}), ['clear']);
    assert.deepEqual(tusActions({...row, state:'cleaned', telegram_state:'published'}), []);
});
test('action errors are localized categories and never raw server details', () => {
    assert.equal(tusActionError(409), 'Transfer state changed or action is unsafe');
    assert.equal(tusActionError(419), 'Transfer access expired or denied');
    assert.equal(tusActionError(429), 'Too many transfer requests. Try again later.');
});
test('owner endpoints use empty requests, CSRF, same origin and require 204', async t => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls.push({url, options});
        return new Response(null, {status: calls.length === 2 ? 409 : 204});
    });
    const signal = new AbortController().signal;
    await requestTusAction(row.id, 'retry', 'XSRF-TOKEN=abc%20def', signal);
    assert.equal(calls[0].url, '/files/tus/'+row.id+'/retry');
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.headers['X-XSRF-TOKEN'], 'abc def');
    assert.equal(calls[0].options.headers['Tus-Resumable'], '1.0.0');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(calls[0].options.redirect, 'error');
    assert.equal(calls[0].options.body, undefined);
    await assert.rejects(requestTusAction(row.id,'cancel','',signal), error => error instanceof TusActionError && error.status === 409);
    assert.equal(calls[1].options.method, 'DELETE');
    await assert.rejects(requestTusAction('../unsafe','retry','',signal));
    assert.equal(calls.length,2);
});

test('server action capabilities override stale client hints; DELETE intent/outcome are explicit',async t=>{
    assert.deepEqual(tusActions({...row,actions:{retry:false,cancel:false,clear:false}}),[]);
    assert.deepEqual(tusActions({...row,actions:{retry:true,cancel:false,clear:false}}),['retry']);
    t.mock.method(globalThis,'fetch',async (_,options)=>{
        assert.equal(options.headers['Roxi-Transfer-Action'],'cancel');
        assert.equal(options.headers['X-Roxifile-Offline-Scope'],'a'.repeat(64));
        return new Response(null,{status:204,headers:{'Roxi-Transfer-Outcome':'cancelled'}});
    });
    assert.equal(await requestTusAction(row.id,'cancel','',new AbortController().signal,'a'.repeat(64)),'cancelled');
});
