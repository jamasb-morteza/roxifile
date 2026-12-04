import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const cfg = JSON.parse(readFileSync(0,'utf8'));
assert.match(cfg.origin,/^http:\/\/127\.0\.0\.1:\d+$/);
assert.match(cfg.reverb,/^ws:\/\/127\.0\.0\.1:\d+\/app\//);
const sockets = [];
const wait = ms => new Promise(resolve=>setTimeout(resolve,ms));
async function until(test,label){
    for(let i=0;i<100;i++){const value=test();if(value)return value;await wait(100);}
    throw new Error(label+' timeout');
}
async function request(role,path,method='GET',body,expected=200){
    const res=await fetch(cfg.origin+path,{method,headers:{...cfg[role].headers,'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body),redirect:'manual',signal:AbortSignal.timeout(15000)});
    assert.equal(res.status,expected,role+' '+path+' HTTP '+res.status);
    return res.status===204?null:await res.json();
}
async function subscribe(role,other){
    const ws=new WebSocket(cfg.reverb);
    sockets.push(ws);
    let id,subscribed=false;
    const received=[];
    const channel='private-workspace-notifications.'+cfg[role].id;
    ws.addEventListener('message',({data})=>{
        const packet=JSON.parse(data);
        const payload=typeof packet.data==='string'&&packet.data!==''?JSON.parse(packet.data):packet.data;
        if(packet.event==='pusher:connection_established')id=payload.socket_id;
        if(packet.event==='pusher_internal:subscription_succeeded')subscribed=true;
        if(packet.event==='workspace.notifications.changed'){
            assert.equal(packet.channel,channel);
            assert.deepEqual(payload,{refresh:true});
            received.push(payload);
        }
    });
    await until(()=>id,'socket handshake');
    await request(role,'/broadcasting/auth','POST',{socket_id:id,channel_name:'private-workspace-notifications.'+cfg[other].id},403);
    const auth=await request(role,'/broadcasting/auth','POST',{socket_id:id,channel_name:channel});
    ws.send(JSON.stringify({event:'pusher:subscribe',data:{channel,auth:auth.auth}}));
    await until(()=>subscribed,'private subscription');
    return received;
}
try{
    const owner=await subscribe('owner','recipient');
    const recipient=await subscribe('recipient','owner');
    const invite=await request('owner','/workspaces/'+cfg.workspace+'/members','POST',{email:cfg.recipientEmail,role:'viewer'},202);
    await until(()=>recipient.length===1,'queued recipient refresh');
    assert.equal(owner.length,0);
    const snapshot=await request('recipient','/workspace-notifications');
    assert.equal(snapshot.unread,1);
    assert.deepEqual(Object.keys(snapshot.notifications[0]).sort(),['created_at','id','kind','read']);
    assert.equal(snapshot.notifications[0].kind,'invitation_created');
    await request('owner','/workspace-notifications/'+snapshot.notifications[0].id+'/read','POST',{},404);
    await request('recipient','/workspace-notifications/'+snapshot.notifications[0].id+'/read','POST',{},204);
    assert.equal((await request('recipient','/workspace-notifications')).unread,0);
    await request('recipient','/workspaces/invitations/'+invite.id+'/respond','POST',{decision:'accept'},204);
    await until(()=>owner.length===1,'queued owner refresh');
    assert.equal((await request('owner','/workspace-notifications')).notifications[0].kind,'invitation_accepted');
    await request('recipient','/workspaces/invitations/'+invite.id+'/respond','POST',{decision:'accept'},204);
    await wait(1200);
    assert.equal(owner.length,1);
    assert.equal(recipient.length,1);
    assert.equal((await request('owner','/workspace-notifications')).unread,1);
    console.log('Real Fortify sessions, two private Reverb channels, Redis queue, invite/accept, owner-only inbox and idempotent replay verified.');
}finally{
    for(const ws of sockets)ws.close();
}
