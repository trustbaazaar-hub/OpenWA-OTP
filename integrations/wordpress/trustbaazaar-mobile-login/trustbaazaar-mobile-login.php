<?php
/**
 * Plugin Name: Trustbaazaar Mobile Login (pilot)
 * Description: Verified mobile login and customer signup with the Trustbaazaar official-provider OTP gateway. Existing accounts must link from authenticated settings.
 * Version: 0.1.0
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
 purpose varchar(12) NOT NULL,
 user_id bigint unsigned NOT NULL DEFAULT 0,
 expires bigint unsigned NOT NULL,
 attempts int unsigned NOT NULL DEFAULT 0,
 consumed tinyint unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (challenge),
 KEY expires (expires)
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
function tbml_ready(){return defined('TBML_ENABLED')&&TBML_ENABLED===true&&defined('TBML_GATEWAY_URL')&&defined('TBML_GATEWAY_KEY')&&defined('TBML_GATEWAY_APP')&&defined('TBML_PHONE_PEPPER')&&strlen(TBML_PHONE_PEPPER)>=32&&strlen(TBML_GATEWAY_KEY)>=24&&preg_match('#^https://[a-z0-9.-]+$#D',TBML_GATEWAY_URL)&&preg_match('/^[a-z0-9-]{1,32}$/D',TBML_GATEWAY_APP);}
function tbml_phone($s){if(!is_string($s)||!preg_match('/^[+0-9 ()-]{10,20}$/D',$s))return ''; $p=preg_replace('/\D/','',$s);if(strlen($p)===10)$p='91'.$p;return preg_match('/^91[6-9][0-9]{9}$/D',$p)?$p:'';}
function tbml_hash($s){return hash_hmac('sha256',$s,TBML_PHONE_PEPPER);}
function tbml_rate($key,$max,$secs){global $wpdb;$t=tbml_table('rate');$b=tbml_hash('rate:'.$key.':'.floor(time()/$secs));$sql=$wpdb->query($wpdb->prepare("INSERT INTO $t (bucket,hits,expires) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE hits=hits+1",$b,time()+2*$secs));if($sql===false)return false;$n=$wpdb->get_var($wpdb->prepare("SELECT hits FROM $t WHERE bucket=%s",$b));return $n!==null&&(int)$n<=$max;}
function tbml_allowed($u){return $u instanceof WP_User&&count($u->roles)>0&&!array_diff($u->roles,array('customer','subscriber','marketplace_vendor','marketplace_reseller','whols_default_role'))&&!user_can($u,'manage_options')&&!user_can($u,'edit_users')&&!user_can($u,'manage_woocommerce')&&!user_can($u,'edit_others_posts');}
function tbml_gateway($operation,$data){$url=TBML_GATEWAY_URL.'/api/v1/apps/'.TBML_GATEWAY_APP.'/'.$operation;$r=wp_safe_remote_post($url,array('timeout'=>12,'redirection'=>0,'sslverify'=>true,'headers'=>array('Content-Type'=>'application/json','x-api-key'=>TBML_GATEWAY_KEY),'body'=>wp_json_encode($data)));if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200)return false;$j=json_decode(wp_remote_retrieve_body($r),true);return is_array($j)&&($j['ok']??false)===true&&($operation!=='verify-otp'||($j['verified']??false)===true);}
function tbml_error($message='Unable to verify. Please try again or sign in with your password.',$status=400){wp_send_json_error($message,$status);}
function tbml_login($u){if(!tbml_allowed($u))tbml_error('Please use your existing password login.',403);wp_set_current_user($u->ID);wp_set_auth_cookie($u->ID,false,is_ssl());do_action('wp_login',$u->user_login,$u);wp_send_json_success(array('redirect'=>wc_get_page_permalink('myaccount')));}
function tbml_request(){
 nocache_headers();if(!tbml_ready())tbml_error('Mobile login is not available yet.',503);
 $origin=$_SERVER['HTTP_ORIGIN']??'';$fetch=$_SERVER['HTTP_SEC_FETCH_SITE']??'';
 $site=wp_parse_url(home_url('/'));$expected=($site['scheme']??'').'://'.($site['host']??'');
 if(!empty($site['port']))$expected.=':'.$site['port'];
 if(!in_array($expected,array('https://trustbaazaar.in','https://staging.trustbaazaar.in'),true)||($_SERVER['REQUEST_METHOD']??'')!=='POST'||$origin!==$expected||($fetch!==''&&$fetch!=='same-origin'))tbml_error('Invalid request.',403);
 $op=sanitize_key(wp_unslash($_POST['op']??''));$purpose=sanitize_key(wp_unslash($_POST['purpose']??''));$phone=tbml_phone(wp_unslash($_POST['phone']??''));if(!$phone||!in_array($purpose,array('login','signup','link'),true))tbml_error('Enter a valid Indian mobile number.');
 $uid=get_current_user_id();if(($purpose==='link'&&(!$uid||!tbml_allowed(wp_get_current_user())||!check_ajax_referer('tbml_link','nonce',false)))||($purpose!=='link'&&$uid))tbml_error('Please use the correct account screen.',403);
 global $wpdb;$p=tbml_hash('phone:'.$phone);$ct=tbml_table('challenge');$mt=tbml_table('mobile');$ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');$browser=$_COOKIE['tbml_browser']??'';
 if(!is_string($browser)||!preg_match('/^[a-f0-9]{64}$/D',$browser)){if($op!=='start')tbml_error('Request a new code.');$browser=bin2hex(random_bytes(32));if(!setcookie('tbml_browser',$browser,array('expires'=>time()+900,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax')))tbml_error();}
 $bh=tbml_hash('browser:'.$browser);
 if($op==='start'){
  if(!tbml_rate('ip:'.$ip,12,900)||!tbml_rate('phone:'.$p,3,900)||!tbml_rate('global',100,86400))tbml_error('Too many requests. Please wait before trying again.',429);
  if(!tbml_gateway('send-otp',array('phone'=>$phone)))tbml_error('Code could not be sent. Wait and try again.',502);
  // Invalidate only after provider accepts a replacement, never on failed/cooldown requests.
  if($wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=1 WHERE phone_hash=%s AND consumed=0",$p))===false)tbml_error();
  $id=bin2hex(random_bytes(32));$ok=$wpdb->insert($ct,array('challenge'=>tbml_hash('challenge:'.$id),'browser_hash'=>$bh,'phone_hash'=>$p,'purpose'=>$purpose,'user_id'=>$uid,'expires'=>time()+300));if(!$ok)tbml_error();
  wp_send_json_success(array('challenge'=>$id,'expiresIn'=>300));
 }
 if($op!=='verify')tbml_error();$id=wp_unslash($_POST['challenge']??'');$code=wp_unslash($_POST['otp']??'');if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id)||!is_string($code)||!preg_match('/^\d{6}$/D',$code))tbml_error('Enter the six-digit code.');
 if(!tbml_rate('verify-ip:'.$ip,50,900)||!tbml_rate('verify-phone:'.$p,15,900))tbml_error('Too many requests. Please wait.',429);
 $key=tbml_hash('challenge:'.$id);$changed=$wpdb->query($wpdb->prepare("UPDATE $ct SET attempts=attempts+1 WHERE challenge=%s AND browser_hash=%s AND phone_hash=%s AND purpose=%s AND user_id=%d AND consumed=0 AND expires>%d AND attempts<5",$key,$bh,$p,$purpose,$uid,time()));if($changed!==1)tbml_error('Code expired or invalid. Request a new one.');
 if($purpose==='link'){$password=wp_unslash($_POST['password']??'');$u=wp_get_current_user();if(!is_string($password)||strlen($password)>1024||!wp_check_password($password,$u->user_pass,$uid))tbml_error('Your existing account password was not accepted.',403);}
 if(!tbml_gateway('verify-otp',array('phone'=>$phone,'otp'=>$code)))tbml_error('Code could not be verified.');
 if($wpdb->query($wpdb->prepare("UPDATE $ct SET consumed=1 WHERE challenge=%s AND consumed=0",$key))!==1)tbml_error('Code already used.');
 $mapped=(int)$wpdb->get_var($wpdb->prepare("SELECT user_id FROM $mt WHERE phone_hash=%s",$p));
 if($purpose==='login'){if(!$mapped)tbml_error('No verified mobile login found. Sign up or use your existing password to link this number.');tbml_login(get_userdata($mapped));}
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
function tbml_form(){if(!tbml_ready())return;$link=is_user_logged_in();if($link&&!tbml_allowed(wp_get_current_user()))return;
 $id='tbml-form';echo '<section id="'.$id.'" data-ajax="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr($link?wp_create_nonce('tbml_link'):'').'" style="padding:18px;border:1px solid #ddd;border-radius:12px;margin:18px 0;max-width:520px"><h3>'.($link?'Link mobile number':'Mobile number login / signup').'</h3><label>Mobile number (+91)<input type="tel" inputmode="tel" autocomplete="tel-national" data-phone maxlength="20"></label>';
 if($link)echo '<input type="hidden" data-purpose value="link"><label>Current account password<input type="password" autocomplete="current-password" data-password></label>';else echo '<label>Continue as<select data-purpose><option value="login">Existing verified mobile account</option><option value="signup">New customer signup</option></select></label><p>Already have an account? Sign in with your password first to link your mobile.</p>';
 echo '<button type="button" class="button" data-start>Send WhatsApp OTP</button><div data-verify-box hidden><label>Six-digit code<input inputmode="numeric" autocomplete="one-time-code" data-otp maxlength="6"></label><button type="button" class="button" data-verify>Verify &amp; continue</button></div><p role="status" aria-live="polite" data-status></p></section><script src="'.esc_url(plugins_url('mobile.js',__FILE__)).'" defer></script>';
}
add_action('woocommerce_before_customer_login_form','tbml_form',10);add_action('woocommerce_account_dashboard','tbml_form',30);
