(() => {
 const form=document.getElementById('tbml-form');if(!form)return;
 const q=s=>form.querySelector(s),phone=q('[data-phone]'),purpose=q('[data-purpose]'),status=q('[data-status]'),start=q('[data-start]'),verify=q('[data-verify]'),box=q('[data-verify-box]');let challenge='',savedPhone='',savedPurpose='',busy=false;
 async function go(op){if(busy)return;busy=true;start.disabled=verify.disabled=true;try{
  if(op==='verify'&&(!challenge||phone.value!==savedPhone||purpose.value!==savedPurpose))throw new Error('Request a new code for this number.');
  const data=new URLSearchParams({action:'tbml_otp',nonce:form.dataset.nonce,op,purpose:purpose.value,phone:phone.value,challenge,otp:q('[data-otp]').value,password:purpose.value==='link'?(q('[data-password]')?.value||''):''});
  const res=await fetch(form.dataset.ajax,{method:'POST',credentials:'same-origin',cache:'no-store',body:data});const json=await res.json();if(!res.ok||!json.success)throw new Error(typeof json.data==='string'?json.data:'Please try again.');
  if(op==='start'){challenge=json.data.challenge;savedPhone=phone.value;savedPurpose=purpose.value;box.hidden=false;status.textContent='Enter your WhatsApp code. It expires in five minutes.';q('[data-otp]').focus();}else{status.textContent='Verified.';if(q('[data-password]'))q('[data-password]').value='';if(json.data.redirect){const target=new URL(json.data.redirect,location.origin);if(target.origin===location.origin)location.assign(target.href);}}
 }catch(e){status.textContent=e.message||'Unable to continue.';}finally{busy=false;start.disabled=verify.disabled=false;}}
 start.addEventListener('click',()=>go('start'));verify.addEventListener('click',()=>go('verify'));
})();
