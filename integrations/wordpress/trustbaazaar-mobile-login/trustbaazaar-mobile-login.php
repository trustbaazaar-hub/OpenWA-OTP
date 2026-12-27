<?php
/**
 * Plugin Name: Trustbaazaar Mobile Login
 * Description: Verified mobile login and customer signup using the official WhatsApp Cloud API directly on WordPress. Existing accounts must link from authenticated settings.
 * Version: 0.5.0
 * Requires PHP: 8.0
 * License: MIT
 */
defined('ABSPATH') || exit;
function tbml_table($name){global $wpdb;return $wpdb->prefix.'tbml_'.$name;}
function tbml_install(){global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$c=$wpdb->get_charset_collate();$m=tbml_table('mobile');$a=tbml_table('challenge');$r=tbml_table('rate');
 dbDelta("CREATE TABLE $m (
 phone_hash char(64) NOT NULL,
 user_id bigint unsigned DEFAULT NULL,
 created bigint unsigned NOT NULL,
 PRIMARY KEY  (phone_hash),
 UNIQUE KEY user_id (user_id)
 ) $c;");
 dbDelta("CREATE TABLE $a (
 challenge char(64) NOT NULL,
 browser_hash char(64) NOT NULL,
 phone_hash char(64) NOT NULL,
 otp_hash char(64) NOT NULL,
 purpose varchar(12) NOT NULL,
 user_id bigint unsigned NOT NULL DEFAULT 0,
 expires bigint unsigned NOT NULL,
 attempts int unsigned NOT NULL DEFAULT 0,
 consumed tinyint unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (challenge),
 KEY expires (expires),
 KEY phone_hash (phone_hash)
 ) $c;");
 dbDelta("CREATE TABLE $r (
 bucket char(64) NOT NULL,
 hits int unsigned NOT NULL DEFAULT 0,
 expires bigint unsigned NOT NULL,
 PRIMARY KEY  (bucket),
 KEY expires (expires)
 ) $c;");
}
register_activation_hook(__FILE__,'tbml_install');
function tbml_schedule(){if(!wp_next_scheduled('tbml_cleanup_expired'))wp_schedule_event(time()+3600,'hourly','tbml_cleanup_expired');}
register_activation_hook(__FILE__,'tbml_schedule');
register_deactivation_hook(__FILE__,function(){wp_clear_scheduled_hook('tbml_cleanup_expired');});
add_action('tbml_cleanup_expired',function(){global $wpdb;foreach(array('challenge','rate') as $name){$t=tbml_table($name);$wpdb->query($wpdb->prepare("DELETE FROM $t WHERE expires<%d LIMIT 1000",time()-3600));}});
function tbml_origin(){
 $site=wp_parse_url(home_url('/'));$origin=($site['scheme']??'').'://'.($site['host']??'');
 if(!empty($site['port']))$origin.=':'.$site['port'];
 return in_array($origin,array('https://trustbaazaar.in','https://staging.trustbaazaar.in'),true)?$origin:'';
}
function tbml_configured(){
 return defined('TBML_META_TOKEN')&&is_string(TBML_META_TOKEN)&&strlen(TBML_META_TOKEN)>=20
 &&defined('TBML_META_PHONE_ID')&&is_string(TBML_META_PHONE_ID)&&preg_match('/^[0-9]+$/D',TBML_META_PHONE_ID)
 &&defined('TBML_META_API_VERSION')&&is_string(TBML_META_API_VERSION)&&preg_match('/^v[0-9]+\.[0-9]+$/D',TBML_META_API_VERSION)
 &&defined('TBML_META_TEMPLATE')&&is_string(TBML_META_TEMPLATE)&&preg_match('/^[a-z0-9_]+$/D',TBML_META_TEMPLATE)
 &&defined('TBML_META_LANG')&&is_string(TBML_META_LANG)&&preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D',TBML_META_LANG)
 &&defined('TBML_PHONE_PEPPER')&&is_string(TBML_PHONE_PEPPER)&&strlen(TBML_PHONE_PEPPER)>=32;
}
function tbml_pilot_phone(){return defined('TBML_TEST_PHONE')?tbml_phone(TBML_TEST_PHONE):'';}
function tbml_public_mode(){return tbml_origin()==='https://trustbaazaar.in'&&defined('TBML_ALLOW_LIVE')&&TBML_ALLOW_LIVE===true;}
function tbml_recipient_allowed($phone){
 // Even with the public switch set, staging is restricted to the authorized test recipient.
 return (tbml_pilot_phone()!==''&&hash_equals(tbml_pilot_phone(),$phone))||tbml_public_mode();
}
function tbml_ready(){return defined('TBML_ENABLED')&&TBML_ENABLED===true&&tbml_origin()!==''&&is_ssl()&&!is_multisite()&&tbml_configured()&&function_exists('wc_get_page_permalink')&&(tbml_pilot_phone()!==''||tbml_public_mode());}
// Separate short-window production throughput limits from the small aggregate pilot daily cap.
function tbml_start_policy(){
 if(tbml_public_mode())return array(
  'browser'=>array(6,600),
  'phone'=>array(3,600),
  'phone-hour'=>array(6,3600),
  'phone-day'=>array(12,86400),
  'public-minute'=>array(20,60),
  'public-hour'=>array(200,3600)
 );
 return array('phone'=>array(3,600),'phone-day'=>array(6,86400),
  'global'=>array(defined('TBML_DAILY_SEND_CAP')?max(1,min(10,(int)TBML_DAILY_SEND_CAP)):10,86400));
}
function tbml_phone($s){if(!is_string($s)||!preg_match('/^[+0-9 ()-]{10,20}$/D',$s))return ''; $p=preg_replace('/\D/','',$s);if(strlen($p)===10)$p='91'.$p;return preg_match('/^91[6-9][0-9]{9}$/D',$p)?$p:'';}
function tbml_hash($s){return hash_hmac('sha256',$s,TBML_PHONE_PEPPER);}
// Atomic reservation: a denied request must not inflate a saturated counter.
function tbml_rate($key,$max,$secs){
 global $wpdb;$t=tbml_table('rate');$now=time();$b=tbml_hash('rate:'.$key.':'.floor($now/$secs));
 $insert=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (bucket,hits,expires) VALUES (%s,1,%d)",$b,$now+2*$secs));
 if($insert===1)return true;if($insert===false)return false;
 return $wpdb->query($wpdb->prepare("UPDATE $t SET hits=hits+1 WHERE bucket=%s AND hits<%d",$b,$max))===1;
}
function tbml_window_remaining($secs,$now=null){$now=$now??time();return max(1,$secs-($now%$secs));}
function tbml_rate_error($message,$seconds){
 $seconds=max(1,min(86400,(int)$seconds));
 if(!headers_sent())header('Retry-After: '.$seconds);
 wp_send_json_error(array('message'=>$message,'retryAfter'=>$seconds),429);
}
function tbml_allowed($u){return $u instanceof WP_User&&count($u->roles)>0&&!array_diff($u->roles,array('customer','subscriber','marketplace_vendor','marketplace_reseller','whols_default_role'))&&!user_can($u,'manage_options')&&!user_can($u,'edit_users')&&!user_can($u,'manage_woocommerce')&&!user_can($u,'edit_others_posts');}
function tbml_cooldown_seconds(){return 30;}
function tbml_cooldown($phone_hash){
 global $wpdb;$t=tbml_table('rate');$b=tbml_hash('cooldown:'.$phone_hash);$now=time();
 // One atomic winner across PHP workers. Do not release the lease if delivery fails.
 $n=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (bucket,hits,expires) VALUES (%s,1,%d)",$b,$now+tbml_cooldown_seconds()));
 if($n===1)return true;if($n===false)return false;
 return $wpdb->query($wpdb->prepare("UPDATE $t SET expires=%d,hits=1 WHERE bucket=%s AND expires<=%d",$now+tbml_cooldown_seconds(),$b,$now))===1;
}
function tbml_cooldown_remaining($phone_hash){
 global $wpdb;$t=tbml_table('rate');$b=tbml_hash('cooldown:'.$phone_hash);
 $expires=$wpdb->get_var($wpdb->prepare("SELECT expires FROM $t WHERE bucket=%s",$b));
 return max(1,min(60,$expires?(int)$expires-time():tbml_cooldown_seconds()));
}
function tbml_otp_hash($key,$code){return tbml_hash('otp:'.$key.':'.$code);}
function tbml_delivery_paused(){return get_option('tbml_delivery_paused','no')!=='no';}
function tbml_pause_delivery(){update_option('tbml_delivery_paused','yes',false);}
function tbml_send_otp($phone,$otp){
 if(tbml_delivery_paused()||!tbml_ready()||!tbml_recipient_allowed($phone)||!preg_match('/^[0-9]{6}$/D',$otp))return false;
 $url='https://graph.facebook.com/'.TBML_META_API_VERSION.'/'.TBML_META_PHONE_ID.'/messages';
 $param=array('type'=>'text','text'=>$otp);
 $data=array('messaging_product'=>'whatsapp','to'=>$phone,'type'=>'template','template'=>array(
 'name'=>TBML_META_TEMPLATE,'language'=>array('code'=>TBML_META_LANG),'components'=>array(
 array('type'=>'body','parameters'=>array($param)),
 array('type'=>'button','sub_type'=>'url','index'=>'0','parameters'=>array($param)))));
 $r=wp_safe_remote_post($url,array('timeout'=>10,'redirection'=>0,'sslverify'=>true,
 'headers'=>array('Content-Type'=>'application/json','Authorization'=>'Bearer '.TBML_META_TOKEN),'body'=>wp_json_encode($data)));
 if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200){tbml_pause_delivery();return false;}
 $j=json_decode(wp_remote_retrieve_body($r),true);
 if(!is_array($j)||!is_string($j['messages'][0]['id']??null)||$j['messages'][0]['id']===''){tbml_pause_delivery();return false;}
 return true;
}
function tbml_error($message='Unable to verify. Please try again or sign in with your password.',$status=400){wp_send_json_error($message,$status);}
function tbml_login($u){if(!tbml_allowed($u))tbml_error('Please use your existing password login.',403);$checked=apply_filters('wp_authenticate_user',$u,'');if(is_wp_error($checked)||!($checked instanceof WP_User)||$checked->ID!==$u->ID||!apply_filters('tbml_allow_otp_login',true,$u))tbml_error('Please use your existing password login.',403);wp_set_current_user($u->ID);wp_set_auth_cookie($u->ID,false,true);do_action('wp_login',$u->user_login,$u);wp_send_json_success(array('redirect'=>wc_get_page_permalink('myaccount')));}
function tbml_should_sign_in($purpose,$mapped){return $purpose==='login'||($purpose==='continue'&&(int)$mapped>0);}
function tbml_request(){
 nocache_headers();if(!tbml_ready())tbml_error('Mobile login is not available yet.',503);
 $origin=$_SERVER['HTTP_ORIGIN']??'';$fetch=$_SERVER['HTTP_SEC_FETCH_SITE']??'';
 $expected=tbml_origin();
 if($expected===''||($_SERVER['REQUEST_METHOD']??'')!=='POST'||$origin!==$expected||($fetch!==''&&$fetch!=='same-origin'))tbml_error('Invalid request.',403);
 $rawop=wp_unslash($_POST['op']??'');$rawpurpose=wp_unslash($_POST['purpose']??'');if(!is_string($rawop)||!is_string($rawpurpose))tbml_error();$op=sanitize_key($rawop);$purpose=sanitize_key($rawpurpose);$phone=tbml_phone(wp_unslash($_POST['phone']??''));if(!$phone||!in_array($purpose,array('login','signup','continue','link'),true))tbml_error('Enter a valid Indian mobile number.');
 if(!tbml_recipient_allowed($phone))tbml_error('Mobile login is limited to the authorized pilot number.',403);
 $uid=get_current_user_id();if(($purpose==='link'&&(!$uid||!tbml_allowed(wp_get_current_user())||!check_ajax_referer('tbml_link','nonce',false)))||($purpose!=='link'&&$uid))tbml_error('Please use the correct account screen.',403);
 global $wpdb;$p=tbml_hash('phone:'.$phone);$ct=tbml_table('challenge');$mt=tbml_table('mobile');$ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');$browser=$_COOKIE['tbml_browser']??'';
 if(!is_string($browser)||!preg_match('/^[a-f0-9]{64}$/D',$browser)){if($op!=='start')tbml_error('Request a new code.');$browser=bin2hex(random_bytes(32));if(!setcookie('tbml_browser',$browser,array('expires'=>time()+900,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax')))tbml_error();}
 $bh=tbml_hash('browser:'.$browser);
 if($op==='start'){
  if($purpose==='link'&&tbml_has_link($uid)!==false)tbml_error('Your mobile is already linked or account settings are unavailable. Contact support.',409);
  if(tbml_delivery_paused())tbml_error('Mobile verification is temporarily paused. Please use password login or contact support.',503);
  if(!tbml_rate('ip:'.$ip,12,900))tbml_rate_error('Too many requests from this connection. Please try again later.',tbml_window_remaining(900));
  if($purpose==='link'){$password=wp_unslash($_POST['password']??'');$u=wp_get_current_user();if(!is_string($password)||strlen($password)>1024||!wp_check_password($password,$u->user_pass,$uid))tbml_error('Your existing account password was not accepted.',403);}
  if(!tbml_cooldown($p))tbml_rate_error('Please wait before requesting another WhatsApp code.',tbml_cooldown_remaining($p));
  foreach(tbml_start_policy() as $kind=>$limits){
   $key=$kind;
   if($kind==='browser')$key.=':'.$bh;
   elseif(strpos($kind,'phone')===0)$key.=':'.$p;
   $messages=array(
    'browser'=>'Too many verification requests in this browser. Please wait before trying again.',
    'phone'=>'Three recent code requests for this number. Please wait before trying again.',
    'phone-hour'=>'Too many recent code requests for this number. Please use password login or wait.',
    'phone-day'=>'Daily verification request limit reached for this number. Please use password login or contact support.',
    'public-minute'=>'Mobile verification is busy. Please try again shortly.',
    'public-hour'=>'Mobile verification is temporarily busy. Please use password login or try again later.',
    'global'=>'Daily pilot OTP service limit reached. Please use password login or contact support.'
   );
   if(!tbml_rate($key,$limits[0],$limits[1]))tbml_rate_error($messages[$kind],tbml_window_remaining($limits[1]));
  }
  $id=bin2hex(random_bytes(32));$key=tbml_hash('challenge:'.$id);$otp=(string)random_int(100000,999999);
  // Invalidate older challenges and write a pending salted hash before network I/O; never store raw OTP.
  if($wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=1 WHERE phone_hash=%s AND consumed<>1",$p))===false)tbml_error();
  $ok=$wpdb->insert($ct,array('challenge'=>$key,'browser_hash'=>$bh,'phone_hash'=>$p,'otp_hash'=>tbml_otp_hash($key,$otp),'purpose'=>$purpose,'user_id'=>$uid,'expires'=>time()+300,'consumed'=>2));
  if($ok!==1)tbml_error();
  if(!tbml_send_otp($phone,$otp)){$wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=1 WHERE challenge=%s AND consumed=2",$key));tbml_error('Code could not be sent. Wait and try again.',502);}
  if($wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=0 WHERE challenge=%s AND consumed=2 AND expires>%d",$key,time()))!==1)tbml_error('Request a new code.');
  wp_send_json_success(array('challenge'=>$id,'expiresIn'=>300,'resendAfter'=>tbml_cooldown_seconds()));
 }
 if($op!=='verify')tbml_error();$id=wp_unslash($_POST['challenge']??'');$code=wp_unslash($_POST['otp']??'');if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id)||!is_string($code)||!preg_match('/^\d{6}$/D',$code))tbml_error('Enter the six-digit code.');
 if(!tbml_rate('verify-ip:'.$ip,50,900)||!tbml_rate('verify-phone:'.$p,15,900))tbml_error('Too many requests. Please wait.',429);
 $key=tbml_hash('challenge:'.$id);$changed=$wpdb->query($wpdb->prepare("UPDATE $ct SET attempts=attempts+1 WHERE challenge=%s AND browser_hash=%s AND phone_hash=%s AND purpose=%s AND user_id=%d AND consumed=0 AND expires>%d AND attempts<5",$key,$bh,$p,$purpose,$uid,time()));if($changed!==1)tbml_error('Code expired or invalid. Request a new one.');
 if($purpose==='link'){$password=wp_unslash($_POST['password']??'');$u=wp_get_current_user();if(!is_string($password)||strlen($password)>1024||!wp_check_password($password,$u->user_pass,$uid))tbml_error('Your existing account password was not accepted.',403);}
 $stored=$wpdb->get_var($wpdb->prepare("SELECT otp_hash FROM $ct WHERE challenge=%s AND consumed=0 AND expires>%d",$key,time()));
 $candidate=tbml_otp_hash($key,$code);
 if(!is_string($stored)||!hash_equals($stored,$candidate))tbml_error('Code could not be verified.');
 // The atomic conditional update consumes the challenge exactly once, including concurrent correct requests.
 if($wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=1 WHERE challenge=%s AND browser_hash=%s AND phone_hash=%s AND purpose=%s AND user_id=%d AND otp_hash=%s AND consumed=0 AND expires>%d AND attempts<=5",$key,$bh,$p,$purpose,$uid,$candidate,time()))!==1)tbml_error('Code expired or already used.');
 $mapped=(int)$wpdb->get_var($wpdb->prepare("SELECT user_id FROM $mt WHERE phone_hash=%s",$p));
 if(tbml_should_sign_in($purpose,$mapped)){if(!$mapped)tbml_error('No verified mobile login found. Sign up or use your existing password to link this number.');tbml_login(get_userdata($mapped));}
 if($purpose==='link'){
  if($mapped===$uid)wp_send_json_success(array('linked'=>true,'redirect'=>wc_get_page_permalink('myaccount')));
  if($mapped||$wpdb->get_var($wpdb->prepare("SELECT user_id FROM $mt WHERE user_id=%d",$uid)))tbml_error('This mobile or account is already linked. Contact support to change it.');
  if(!$wpdb->insert($mt,array('phone_hash'=>$p,'user_id'=>$uid,'created'=>time())))tbml_error('Mobile unavailable for linking.');wp_send_json_success(array('linked'=>true,'redirect'=>wc_get_page_permalink('myaccount')));
 }
 if($mapped)tbml_error('A verified account already exists. Use mobile login.');
 // Never claim an existing account using an unverified billing-phone field. Block probable duplicates.
 $existing=$wpdb->get_var($wpdb->prepare("SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key='billing_phone' AND (REGEXP_REPLACE(meta_value,'[^0-9]','')=%s OR REGEXP_REPLACE(meta_value,'[^0-9]','')=%s) LIMIT 1",$phone,substr($phone,2)));
 if($wpdb->last_error||$existing)tbml_error('Existing account may use this number. Sign in normally and link your mobile.');
 if(!get_role('customer'))tbml_error('Customer registration unavailable.',503);
 // Reserve the unique phone before creating an account. A deterministic username prevents concurrent duplicates.
 $name='tbm_'.substr($p,0,40);$reserve=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $mt (phone_hash,user_id,created) VALUES (%s,NULL,%d)",$p,time()));if($reserve!==1)tbml_error('Mobile is unavailable. Try login or contact support.');
 $new=wp_insert_user(array('user_login'=>$name,'user_pass'=>wp_generate_password(40,true,true),'role'=>'customer','display_name'=>'Trustbaazaar customer'));
 if(is_wp_error($new)||!$new){$wpdb->delete($mt,array('phone_hash'=>$p,'user_id'=>null));tbml_error('Could not create your account.');}
 if($wpdb->update($mt,array('user_id'=>$new),array('phone_hash'=>$p,'user_id'=>null))!==1)tbml_error('Account setup needs support. Password login remains available.');
 update_user_meta($new,'billing_phone','+'.$phone);tbml_login(get_userdata($new));
}
add_action('wp_ajax_nopriv_tbml_otp','tbml_request');add_action('wp_ajax_tbml_otp','tbml_request');
// Returns true for an authenticated account mapping, false if none, null on DB failure.
function tbml_has_link($uid){
 if(!$uid||$uid!==get_current_user_id())return null;
 global $wpdb;$table=tbml_table('mobile');
 $found=$wpdb->get_var($wpdb->prepare("SELECT user_id FROM $table WHERE user_id=%d LIMIT 1",$uid));
 if($wpdb->last_error)return null;
 return (int)$found===(int)$uid;
}
function tbml_assets(){
 wp_enqueue_style('tbml-mobile',plugins_url('mobile.css',__FILE__),array(),'0.5.0');
 wp_enqueue_script('tbml-mobile',plugins_url('mobile.js',__FILE__),array(),'0.5.0',true);
}
function tbml_form(){
 if(!tbml_ready())return;
 $link=is_user_logged_in();
 if($link&&!tbml_allowed(wp_get_current_user()))return;
 tbml_assets();
 if($link){
  $linked=tbml_has_link(get_current_user_id());
  if($linked===true){echo '<section class="tbml-card tbml-linked"><span class="tbml-check" aria-hidden="true">✓</span><div><strong>Mobile verified</strong><p>Your account is linked. Use WhatsApp to sign in next time.</p></div><a class="tbml-logout" href="'.esc_url(wp_logout_url(wc_get_page_permalink('myaccount'))).'">Log out</a></section>';return;}
  if($linked===null)return;
 }
 echo '<section id="tbml-form" class="tbml-card" data-ajax="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr($link?wp_create_nonce('tbml_link'):'').'">';
 echo '<div class="tbml-head"><span class="tbml-brand">Trustbaazaar</span><h2>'.($link?'Link your mobile number':'Welcome to Trustbaazaar').'</h2><p>'.($link?'Verify your number to make future sign-ins easier.':'Log in or create your account with a WhatsApp verification code.').'</p></div>';
 echo '<div data-entry><label class="tbml-label" for="tbml-phone">Mobile number</label><div class="tbml-phone"><span aria-hidden="true">+91</span><input id="tbml-phone" type="tel" inputmode="tel" autocomplete="tel-national" data-phone maxlength="20" placeholder="Enter mobile number"></div>';
 echo '<input type="hidden" data-purpose value="'.($link?'link':'continue').'">';
 if($link)echo '<label class="tbml-label" for="tbml-password">Current account password</label><input id="tbml-password" type="password" autocomplete="current-password" data-password>';
 else echo '<p class="tbml-hint">By continuing, we will sign you in or create a customer account if you are new. Already have a password account? Sign in below and link your mobile.</p>';
 echo '<button type="button" class="tbml-primary" data-start>Continue with WhatsApp</button><button type="button" class="tbml-text-btn" data-back-code hidden>Back to current verification</button></div>';
 echo '<div data-verify-box hidden><div class="tbml-verify-top"><strong>Check your WhatsApp</strong><button type="button" class="tbml-text-btn" data-edit>Change number</button></div><p class="tbml-hint" data-destination></p><label class="tbml-label" for="tbml-code">6-digit verification code</label><input id="tbml-code" type="text" inputmode="numeric" autocomplete="one-time-code" data-otp maxlength="6" placeholder="000000" pattern="[0-9]{6}"><button type="button" class="tbml-primary" data-verify>Verify &amp; continue</button><div class="tbml-resend"><span data-countdown></span><button type="button" class="tbml-text-btn" data-resend disabled>Resend code</button></div></div>';
 echo '<p role="status" aria-live="polite" class="tbml-status" data-status></p><div class="tbml-foot">Secure verification · Never share your OTP</div></section>';
}
add_action('woocommerce_before_customer_login_form','tbml_form',10);add_action('woocommerce_account_dashboard','tbml_form',30);
add_action('wp_enqueue_scripts',function(){if(function_exists('is_account_page')&&is_account_page()&&tbml_ready())tbml_assets();});

// Account hub uses only the authenticated WordPress user, never a supplied phone, email or order ID.
function tbml_recent_orders(){
 $uid=get_current_user_id();
 if(!$uid||!tbml_allowed(wp_get_current_user())||!function_exists('wc_get_orders'))return array();
 $orders=wc_get_orders(array('customer_id'=>$uid,'type'=>'shop_order','limit'=>5,'orderby'=>'date','order'=>'DESC','return'=>'objects'));
 if(!is_array($orders))return array();
 return array_values(array_filter($orders,function($order)use($uid){
  return $order instanceof WC_Order&&$order->get_type()==='shop_order'&&(int)$order->get_customer_id()===$uid;
 }));
}
function tbml_account_hub(){
 if(!defined('TBML_ACCOUNT_HUB_ENABLED')||TBML_ACCOUNT_HUB_ENABLED!==true||tbml_origin()===''||!is_ssl()||!is_user_logged_in()||!tbml_allowed(wp_get_current_user())||!function_exists('wc_get_account_endpoint_url'))return;
 echo '<section class="tbml-account-hub" style="margin:16px 0;padding:18px;border:1px solid #ddd;border-radius:12px"><h2>My Trustbaazaar account</h2><div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px">';
 foreach(array('orders'=>'My orders &amp; tracking','edit-address'=>'Saved addresses','edit-account'=>'Account details') as $endpoint=>$label){
  echo '<a class="button" href="'.esc_url(wc_get_account_endpoint_url($endpoint)).'">'.$label.'</a>';
 }
 echo '</div><h3>Recent orders</h3>';
 $orders=tbml_recent_orders();
 if(!$orders){echo '<p>No recent orders in this account.</p>';}
 foreach($orders as $order){
  $date=$order->get_date_created();
  echo '<article style="border-top:1px solid #ddd;padding:12px 0"><strong>Order #'.esc_html($order->get_order_number()).'</strong><p style="margin:4px 0">'.esc_html(wc_get_order_status_name($order->get_status())).($date?' · '.esc_html(wc_format_datetime($date)):'').' · '.wp_kses_post($order->get_formatted_order_total()).'</p><a href="'.esc_url($order->get_view_order_url()).'">View details</a></article>';
 }
 echo '<p style="font-size:13px">Orders are attached to your account, not imported from an unverified phone number. Open an order for available tracking and invoice options.</p></section>';
}
add_action('woocommerce_account_dashboard','tbml_account_hub',15);
