import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync(new URL('../integrations/wordpress/trustbaazaar-mobile-login/mobile.js',import.meta.url),'utf8');
function setup(){
 const el=(value='')=>({value,hidden:false,disabled:false,dataset:{},textContent:'',handlers:{},addEventListener(k,f){this.handlers[k]=f;},focus(){this.focused=true;}});
 const fields={};for(const n of ['phone','purpose','status','start','verify','verify-box','entry','otp','resend','edit','countdown','destination','back-code'])fields[n]=el();
 fields.purpose.value='continue';fields['verify-box'].hidden=true;
 const requests=[],redirects=[];let now=0,nextResponse=null;
 const form={querySelector:s=>fields[s.slice(6,-1)]||null,dataset:{ajax:'https://staging.trustbaazaar.in/wp-admin/admin-ajax.php',nonce:''}};
 vm.runInNewContext(source,{document:{getElementById:()=>form},URL,URLSearchParams,location:{origin:'https://staging.trustbaazaar.in',assign:u=>redirects.push(u)},Date:{now:()=>now},setInterval:()=>{},fetch:async(url,opts)=>{const body=Object.fromEntries(opts.body.entries());requests.push(body);if(nextResponse){const r=nextResponse;nextResponse=null;return r;}return{ok:true,json:async()=>({success:true,data:body.op==='start'?{challenge:'a'.repeat(64),expiresIn:300}:{redirect:'https://staging.trustbaazaar.in/my-account/'}})};}});
 return{fields,requests,redirects,respond:r=>{nextResponse=r;},advance:ms=>{now+=ms;},press:async(n)=>{await fields[n].handlers.click();}};
}
test('invalid mobile does not send; one unified request and explicit OTP verification',async()=>{
 const t=setup();t.fields.phone.value='123';await t.press('start');assert.equal(t.requests.length,0);assert.match(t.fields.status.textContent,/valid/);
 t.fields.phone.value='+91 90000 00009';await t.press('start');assert.equal(t.requests.length,1);assert.equal(t.requests[0].phone,'9000000009');assert.equal(t.requests[0].purpose,'continue');assert.equal(t.fields.entry.hidden,true);assert.equal(t.fields['verify-box'].hidden,false);
 await t.press('resend');assert.equal(t.requests.length,1);
 t.fields.otp.value='123456';t.fields.otp.handlers.input();assert.equal(t.fields.verify.disabled,false);await t.press('verify');assert.equal(t.requests.length,2);assert.equal(t.requests[1].challenge,'a'.repeat(64));assert.equal(t.redirects.length,1);
});
test('accidental number edit resumes existing challenge without sending another OTP',async()=>{
 const t=setup();t.fields.phone.value='9000000009';await t.press('start');await t.press('edit');assert.equal(t.fields.entry.hidden,false);assert.equal(t.fields['verify-box'].hidden,true);assert.equal(t.fields['back-code'].hidden,false);
 t.fields.phone.value='9000000008';await t.press('back-code');assert.equal(t.fields.phone.value,'9000000009');assert.equal(t.fields['verify-box'].hidden,false);assert.equal(t.requests.length,1);
 t.fields.otp.value='123456';t.fields.otp.handlers.input();await t.press('verify');assert.equal(t.requests.length,2);assert.equal(t.requests[1].phone,'9000000009');
});
test('same number continues without resend; explicit resend respects cooldown',async()=>{
 const t=setup();t.fields.phone.value='9000000009';await t.press('start');await t.press('edit');await t.press('start');assert.equal(t.requests.length,1);assert.equal(t.fields['verify-box'].hidden,false);await t.press('resend');assert.equal(t.requests.length,1);
 t.advance(30001);await t.press('resend');assert.equal(t.requests.length,2);
});
test('expired challenge never submits verification',async()=>{
 const t=setup();t.fields.phone.value='9000000009';await t.press('start');t.advance(301000);t.fields.otp.value='123456';await t.press('verify');assert.equal(t.requests.length,1);
});

test('server throttling displays exact retry duration without retrying automatically',async()=>{
 const t=setup();t.fields.phone.value='9000000009';t.respond({ok:false,status:429,json:async()=>({success:false,data:{message:'Daily OTP service limit reached.',retryAfter:3600}})});
 await t.press('start');assert.equal(t.requests.length,1);assert.match(t.fields.status.textContent,/Daily OTP/);assert.match(t.fields.start.textContent,/1h/);
 t.advance(31000);await t.press('start');assert.equal(t.requests.length,1);
});
