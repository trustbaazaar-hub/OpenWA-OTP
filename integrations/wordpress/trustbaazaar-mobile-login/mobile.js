(() => {
 const form=document.getElementById('tbml-form');if(!form)return;
 const q=s=>form.querySelector(s),phone=q('[data-phone]'),purpose=q('[data-purpose]'),status=q('[data-status]'),start=q('[data-start]'),verify=q('[data-verify]'),box=q('[data-verify-box]'),entry=q('[data-entry]'),otp=q('[data-otp]'),resend=q('[data-resend]'),edit=q('[data-edit]'),countdown=q('[data-countdown]'),password=q('[data-password]'),back=q('[data-back-code]');
 let challenge='',savedPhone='',savedPurpose='',busy=false,retryAt=0,expiresAt=0;
 const msg=(value,error=false)=>{status.textContent=value;status.dataset.error=String(error);};
 const digits=v=>v.replace(/\D/g,'');
 const duration=n=>n>=3600?Math.floor(n/3600)+'h '+Math.ceil(n%3600/60)+'m':n>=60?Math.ceil(n/60)+'m':n+'s';
 const normalize=v=>{const n=digits(v);return n.length===12&&n.startsWith('91')?n.slice(2):n;};
 function sync(){
  const now=Date.now(), left=Math.max(0,Math.ceil((retryAt-now)/1000)), expiry=Math.max(0,Math.ceil((expiresAt-now)/1000));
  const pending=!!challenge&&expiry>0;
  const sameNumber=pending&&normalize(phone.value)===savedPhone&&purpose.value===savedPurpose;
  back.hidden=!pending||!box.hidden;back.disabled=busy;
  start.disabled=busy||(left>0&&!sameNumber);verify.disabled=busy||!challenge||expiry===0||!/^\d{6}$/.test(otp.value);
  resend.disabled=busy||left>0;edit.disabled=busy;
  start.textContent=busy?'Please wait…':sameNumber?'Continue with existing code':left>0?'Try again in '+duration(left):'Continue with WhatsApp';
  countdown.textContent=left>0?'Resend in '+duration(left):expiry>0?'Code valid for '+Math.floor(expiry/60)+':'+String(expiry%60).padStart(2,'0'):'Code expired — request a new one.';
 }
 function resume(){
  if(busy||!challenge||Date.now()>=expiresAt)return;
  phone.value=savedPhone;purpose.value=savedPurpose;
  entry.hidden=true;box.hidden=false;msg('Use the code already sent to this number.');otp.focus();sync();
 }
 async function go(op,forceResend=false){
  if(busy)return;
  if(op==='start'){
   phone.value=normalize(phone.value);
   if(!forceResend&&challenge&&Date.now()<expiresAt&&phone.value===savedPhone&&purpose.value===savedPurpose){resume();return;}
   if(Date.now()<retryAt)return;
   if(!/^[6-9]\d{9}$/.test(phone.value)){msg('Enter a valid 10-digit Indian mobile number.',true);phone.focus();return;}
   if(password&&!password.value){msg('Enter your current account password.',true);password.focus();return;}
  }else if(!challenge||Date.now()>=expiresAt||phone.value!==savedPhone||purpose.value!==savedPurpose||!/^\d{6}$/.test(otp.value)){msg('Enter a valid, unexpired six-digit code.',true);return;}
  busy=true;msg(op==='start'?'Requesting your WhatsApp code…':'Verifying your code…');sync();
  if(op==='start'){retryAt=Date.now()+30000;}
  try{
   const data=new URLSearchParams({action:'tbml_otp',nonce:form.dataset.nonce,op,purpose:purpose.value,phone:phone.value,challenge,otp:op==='verify'?otp.value:'',password:password?.value||''});
   const endpoint=new URL(form.dataset.ajax,location.origin);
   if(endpoint.origin!==location.origin)throw new Error('Login is unavailable. Please use password login.');
   const res=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',body:data});
   const json=await res.json();if(!res.ok||!json.success){
    const wait=Number(json.data?.retryAfter);
    if(op==='start'&&res.status===429&&Number.isFinite(wait)&&wait>0)retryAt=Date.now()+Math.min(86400,wait)*1000;
    throw new Error(typeof json.data==='string'?json.data:typeof json.data?.message==='string'?json.data.message:'Please try again later.');
   }
   if(op==='start'){
    if(typeof json.data.challenge!=='string'||!/^[a-f0-9]{64}$/.test(json.data.challenge))throw new Error('Unable to start verification.');
    retryAt=Date.now()+Math.min(60,Math.max(1,Number(json.data.resendAfter)||30))*1000;
    challenge=json.data.challenge;savedPhone=phone.value;savedPurpose=purpose.value;expiresAt=Date.now()+Math.min(300,Math.max(1,Number(json.data.expiresIn)||300))*1000;
    otp.value='';entry.hidden=true;box.hidden=false;q('[data-destination]').textContent='Enter the code sent to +91 '+savedPhone.slice(0,2)+'••••••'+savedPhone.slice(-2)+'.';
    msg('Code requested. Check WhatsApp.');otp.focus();
   }else{
    challenge='';otp.value='';if(password)password.value='';msg('Verified. Opening your account…');
    if(json.data.redirect){const target=new URL(json.data.redirect,location.origin);if(target.origin===location.origin){location.assign(target.href);return;}}
    throw new Error('Verified, but the account page could not be opened.');
   }
  }catch(e){msg(e.message||'Unable to continue.',true);}finally{busy=false;sync();}
 }
 start.addEventListener('click',()=>go('start'));verify.addEventListener('click',()=>go('verify'));resend.addEventListener('click',()=>go('start',true));
 back.addEventListener('click',resume);phone.addEventListener('input',sync);
 edit.addEventListener('click',()=>{otp.value='';box.hidden=true;entry.hidden=false;msg(challenge&&Date.now()<expiresAt?'You can go back to the existing code without requesting a new one.':'Enter your mobile number.');phone.focus();sync();});
 otp.addEventListener('input',()=>{otp.value=digits(otp.value).slice(0,6);sync();});
 for(const [el,op] of [[phone,'start'],[password,'start'],[otp,'verify']])if(el)el.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();go(op);}});
 sync();setInterval(sync,1000);
})();
