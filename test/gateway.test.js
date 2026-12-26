import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, cp, symlink, rm } from 'node:fs/promises';
import { randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

test('isolated gateway HTTP authorization, origin, simulation and cooldown', {timeout:30000}, async () => {
  const sandbox = await mkdtemp(join(tmpdir(), 'tb-otp-test-'));
  let child;
  try {
    await cp(resolve('src'), join(sandbox,'src'), {recursive:true});
    await cp(resolve('package.json'), join(sandbox,'package.json'));
    await symlink(resolve('node_modules'), join(sandbox,'node_modules'), 'dir');
    const reservation=createServer();
    reservation.listen(0,'127.0.0.1');
    await once(reservation,'listening');
    const port=reservation.address().port;
    await new Promise(resolve=>reservation.close(resolve));
    const base='http://127.0.0.1:'+port;
    const password=randomBytes(24).toString('hex');
    child=spawn(process.execPath,['src/index.js'],{cwd:sandbox,env:{PATH:process.env.PATH,NODE_ENV:'test',DEV_MODE:'true',PORT:String(port),PUBLIC_BASE_URL:base,ADMIN_PASSWORD:password,JWT_SECRET:randomBytes(32).toString('hex')},stdio:'ignore'});
    let health;
    for(let i=0;i<50;i++){
      try{health=await fetch(base+'/health').then(r=>r.json());break;}catch{await delay(100);}
    }
    assert.equal(health?.provider,'dev');
    const send=(path,body,headers={})=>fetch(base+path,{method:'POST',headers:{'content-type':'application/json',...headers},body:JSON.stringify(body)});
    assert.equal((await fetch(base+'/api/admin/apps')).status,401);
    assert.equal((await send('/api/admin/auth/login',{password},{origin:'https://untrusted.invalid'})).status,403);
    const login=await send('/api/admin/auth/login',{password},{origin:base});
    assert.equal(login.status,200);
    const token=(await login.json()).token;
    const app=await send('/api/admin/apps',{name:'Local integration test',slug:'trustbaazaar-login'},{authorization:'Bearer '+token});
    assert.equal(app.status,201);
    const {apiKey}=await app.json();
    const url='/api/v1/apps/trustbaazaar-login/send-otp';
    const body={phone:'919000000009'};
    assert.equal((await send(url,body)).status,401);
    assert.equal((await send(url,body,{'x-api-key':apiKey, origin:'https://untrusted.invalid'})).status,403);
    const first=await send(url,body,{'x-api-key':apiKey});
    assert.equal(first.status,200);
    const result=await first.json();
    assert.equal(result.messageId,'simulation');
    assert.equal(result.ok,true);
    assert.equal(Object.hasOwn(result,'otp'),false);
    assert.equal((await send(url,body,{'x-api-key':apiKey})).status,429);
    assert.equal((await send('/api/v1/apps/trustbaazaar-login/verify-otp',{...body,otp:'bad'},{'x-api-key':apiKey})).status,400);
  } finally {
    if(child && child.exitCode===null){child.kill();await once(child,'exit');}
    await rm(sandbox,{recursive:true,force:true});
  }
});
