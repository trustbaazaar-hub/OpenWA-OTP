// Official Meta provider only. The upstream unofficial sender/pairing implementation is not used.
const env = process.env;
const simulation = env.NODE_ENV !== 'production' && env.DEV_MODE === 'true';
export const PROVIDER = simulation ? 'dev' : 'meta';
const configured = () => Boolean(/^\d+$/.test(env.WHATSAPP_PHONE_NUMBER_ID || '') && env.WHATSAPP_ACCESS_TOKEN && /^[a-z0-9_]+$/.test(env.WHATSAPP_TEMPLATE_NAME || '') && /^v\d+\.\d+$/.test(env.WHATSAPP_API_VERSION || ''));
export async function initWhatsApp() {}
export function getSenderPoolSnapshot(){const ready=simulation||configured();return {provider:PROVIDER,ready,activeCount:ready?1:0,cooldownCount:0,bannedCount:0,totalCount:ready?1:0,rotationMode:'official-meta-only',senders:[]};}
export function getWhatsAppStatus(){const p=getSenderPoolSnapshot();return {...p,status:p.ready?'configured':'disconnected'};}
async function unavail(){throw Object.assign(new Error('Sender pairing is disabled. Configure the official Meta Cloud API in server environment settings.'),{status:400});}
export {unavail as addAndPairSender,unavail as pairExistingSender,unavail as toggleSenderPause,unavail as updateSenderLabel,unavail as removeSender};
export async function sendWhatsAppMessage({to,otp}){
  if(!/^\d{10,15}$/.test(to)||!/^\d{6}$/.test(otp))throw Object.assign(new Error('Invalid request'),{status:400});
  if(simulation)return {id:'simulation',senderId:'dev',senderLabel:'Simulation — no delivery'};
  if(!configured())throw Object.assign(new Error('Official provider is not configured'),{status:503});
  // Uses a user-approved Meta authentication template with copy-code/URL OTP button.
  const response=await fetch(`https://graph.facebook.com/${env.WHATSAPP_API_VERSION}/${env.WHATSAPP_PHONE_NUMBER_ID}/messages`,{
    method:'POST',headers:{Authorization:`Bearer ${env.WHATSAPP_ACCESS_TOKEN}`,'Content-Type':'application/json'},signal:AbortSignal.timeout(10000),
    body:JSON.stringify({messaging_product:'whatsapp',to,type:'template',template:{name:env.WHATSAPP_TEMPLATE_NAME,language:{code:env.WHATSAPP_TEMPLATE_LANG||'en_US'},components:[{type:'body',parameters:[{type:'text',text:otp}]},{type:'button',sub_type:'url',index:'0',parameters:[{type:'text',text:otp}]}]}})
  });
  const body=await response.json().catch(()=>({}));
  if(!response.ok||!body.messages?.[0]?.id)throw Object.assign(new Error('Meta delivery request failed'),{status:502});
  return {id:body.messages[0].id,senderId:'meta',senderLabel:'Meta Cloud API'};
}
