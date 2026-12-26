<?php
// Standalone mocked PHP contract test. Never contacts Meta or a WordPress database.
define('ABSPATH', __DIR__.'/');
define('TBML_ENABLED',true);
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
$GLOBALS['mock_response']=array('code'=>200,'body'=>'{}');
check(!tbml_send_otp('919000000009','123456'),'missing provider message id fails closed');
$h=tbml_otp_hash('challenge-a','123456');
check(strlen($h)===64&&!str_contains($h,'123456')&&!hash_equals($h,tbml_otp_hash('challenge-b','123456')),'keyed challenge-specific hash');
echo "ALL MOCK TESTS PASSED\n";
