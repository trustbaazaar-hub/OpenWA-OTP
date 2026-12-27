<?php
// Standalone mocked PHP contract test. Never contacts Meta or a WordPress database.
define('ABSPATH', __DIR__.'/');
define('TBML_ENABLED',true);
define('TBML_DAILY_SEND_CAP',3);
define('TBML_ALLOW_LIVE',true); // Staging must still refuse non-pilot numbers.
define('TBML_TEST_PHONE','9000000009');
define('TBML_META_TOKEN',str_repeat('TEST_NOT_A_REAL_TOKEN_',2));
define('TBML_META_PHONE_ID','123456789');
define('TBML_META_API_VERSION','v99.0'); // fictional version: never used on a network
define('TBML_META_TEMPLATE','test_authentication');
define('TBML_META_LANG','en_US');
define('TBML_PHONE_PEPPER',str_repeat('test-secret-not-production-',2));
$GLOBALS['home']='https://staging.trustbaazaar.in';
$GLOBALS['mock_response']=array('code'=>200,'body'=>'{"messages":[{"id":"mock-id"}]}');
$GLOBALS['calls']=0;
$GLOBALS['pause']='no';
$GLOBALS['uid']=42;
class WP_User {public $roles=array('customer');}
class WC_Order {
 private $owner;private $type;
 public function __construct($owner,$type='shop_order'){$this->owner=$owner;$this->type=$type;}
 public function get_customer_id(){return $this->owner;}
 public function get_type(){return $this->type;}
}
class TbmlMockWpdb {
 public $prefix='wp_'; public $last_error=''; public $found=42;
 public function prepare($sql,$uid){check(str_contains($sql,'WHERE user_id=%d')&&$uid===42,'link lookup scoped to account');return $sql;}
 public function get_var($sql){return $this->found;}
}
function get_current_user_id(){return $GLOBALS['uid'];}
function wp_get_current_user(){return new WP_User();}
function user_can($u,$cap){return false;}
function get_option($key,$default='no'){return $GLOBALS['pause'];}
function update_option($key,$value,$autoload){$GLOBALS['pause']=$value;return true;}
function wc_get_orders($query){
 check($query['customer_id']===42&&$query['limit']===5,'own-account order query');
 return array(new WC_Order(42),new WC_Order(87),new WC_Order(0),new WC_Order(42,'shop_order_refund'));
}
function register_activation_hook(...$args){}
function register_deactivation_hook(...$args){}
function add_action(...$args){}
function wp_parse_url($url){return parse_url($url);}
function home_url($path){return $GLOBALS['home'].$path;}
function is_ssl(){return true;}
function is_multisite(){return false;}
function wc_get_page_permalink($page){return $GLOBALS['home'].'/my-account/';}
function wp_json_encode($value){return json_encode($value);}
function is_wp_error($value){return false;}
function wp_remote_retrieve_response_code($r){return $r['code'];}
function wp_remote_retrieve_body($r){return $r['body'];}
function wp_safe_remote_post($url,$args){
 $GLOBALS['calls']++;
 check($url==='https://graph.facebook.com/v99.0/123456789/messages','fixed official endpoint');
 check($args['sslverify']===true&&$args['redirection']===0,'strict TLS and no redirects');
 check($args['headers']['Authorization']==='Bearer '.TBML_META_TOKEN,'private token header');
 $d=json_decode($args['body'],true);
 check($d['to']==='919000000009'&&$d['type']==='template','authorized template recipient');
 check($d['template']['components'][0]['parameters'][0]['text']==='123456','body OTP parameter');
 check($d['template']['components'][1]['parameters'][0]['text']==='123456','copy-code OTP parameter');
 return $GLOBALS['mock_response'];
}
function check($ok,$name){if(!$ok)throw new RuntimeException('FAILED: '.$name);echo 'PASS: '.$name.PHP_EOL;}
require __DIR__.'/../integrations/wordpress/trustbaazaar-mobile-login/trustbaazaar-mobile-login.php';
check(tbml_ready(),'configured staging pilot');
check(tbml_phone('9000000009')==='919000000009','mobile normalization');
check(tbml_phone('0000000000')===''&&tbml_phone(array())==='','invalid inputs rejected');
check(tbml_origin()==='https://staging.trustbaazaar.in','exact staging origin');
$GLOBALS['home']='https://staging.trustbaazaar.in.evil.invalid';
check(tbml_origin()===''&&!tbml_ready(),'lookalike domain rejected');
$GLOBALS['home']='https://staging.trustbaazaar.in';
check(tbml_recipient_allowed('919000000009')&&!tbml_recipient_allowed('919000000008'),'staging pilot recipient restriction');
check(!tbml_send_otp('919000000008','123456')&&$GLOBALS['calls']===0,'unauthorized recipient never calls provider');
check(!tbml_send_otp('919000000009','bad')&&$GLOBALS['calls']===0,'invalid OTP never calls provider');
check(tbml_send_otp('919000000009','123456')&&$GLOBALS['calls']===1,'mock provider successful response');
$GLOBALS['mock_response']=array('code'=>400,'body'=>'{"error":{"message":"mock error"}}');
check(!tbml_send_otp('919000000009','123456'),'mock provider failure fails closed');
check(tbml_delivery_paused(),'provider failure pauses sending');
$calls=$GLOBALS['calls'];
check(!tbml_send_otp('919000000009','123456')&&$GLOBALS['calls']===$calls,'paused sender never contacts provider');
$GLOBALS['pause']='no'; // explicit test reset only, not runtime auto-retry
$GLOBALS['mock_response']=array('code'=>200,'body'=>'{}');
check(!tbml_send_otp('919000000009','123456'),'missing provider message id fails closed');
$h=tbml_otp_hash('challenge-a','123456');
check(strlen($h)===64&&!str_contains($h,'123456')&&!hash_equals($h,tbml_otp_hash('challenge-b','123456')),'keyed challenge-specific hash');
check(tbml_delivery_paused(),'unexpected provider response pauses delivery');
$owned=tbml_recent_orders();
check(count($owned)===1&&$owned[0]->get_customer_id()===42,'other-account, guest and refund rows rejected');
$GLOBALS['wpdb']=new TbmlMockWpdb();
check(tbml_has_link(42)===true,'linked account hides re-link form');
check(tbml_has_link(87)===null,'other account cannot be queried');
$GLOBALS['wpdb']->found=null;
check(tbml_has_link(42)===false,'unlinked user gets link option');
$GLOBALS['wpdb']->last_error='mock database error';
check(tbml_has_link(42)===null,'link query error fails closed');
$GLOBALS['uid']=0;
check(tbml_recent_orders()===array(),'guest receives no account orders');
check(tbml_should_sign_in('continue',42),'unified flow signs in mapped accounts');
check(!tbml_should_sign_in('continue',0),'unified flow allows only unclaimed numbers through signup guards');
check(tbml_should_sign_in('login',0)&&!tbml_should_sign_in('signup',42),'legacy purpose semantics retained');
check(tbml_cooldown_seconds()===30,'30-second resend cooldown');
check(tbml_window_remaining(600,590)===10&&tbml_window_remaining(600,600)===600,'rate window retry duration');
class TbmlRateDb{
 public $prefix='wp_'; public $hits=0;
 public function prepare($sql,...$args){return array($sql,$args);}
 public function query($q){
  if(str_contains($q[0],'INSERT IGNORE')){if($this->hits===0){$this->hits=1;return 1;}return 0;}
  if(str_contains($q[0],'AND hits<%d')){if($this->hits<$q[1][1]){$this->hits++;return 1;}return 0;}
  return false;
 }
}
$GLOBALS['wpdb']=new TbmlRateDb();
check(tbml_rate('test',2,600)&&tbml_rate('test',2,600)&&!tbml_rate('test',2,600)&&$GLOBALS['wpdb']->hits===2,'rate limit rejects without incrementing saturated counter');
$GLOBALS['home']='https://staging.trustbaazaar.in';
$pilot=tbml_start_policy();
check(!tbml_public_mode()&&$pilot['global']===array(3,86400),'staging retains authorized pilot daily cap');
$GLOBALS['home']='https://trustbaazaar.in';
$public=tbml_start_policy();
check(tbml_public_mode()&&tbml_recipient_allowed('919000000008'),'explicit production switch allows verified format public recipients');
check(!isset($public['global']),'public production has no site-wide daily send cap');
check($public['public-minute']===array(20,60)&&$public['public-hour']===array(200,3600),'production aggregate burst protection remains');
check($public['browser']===array(6,600)&&$public['phone']===array(3,600)&&$public['phone-hour']===array(6,3600)&&$public['phone-day']===array(12,86400),'browser and recipient abuse limits remain');
$GLOBALS['home']='https://trustbaazaar.in.evil.invalid';
check(!tbml_public_mode()&&!tbml_recipient_allowed('919000000008'),'public sending cannot be enabled on lookalike domain');
echo "ALL MOCK TESTS PASSED\n";
