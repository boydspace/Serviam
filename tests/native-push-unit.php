<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__);
require_once dirname(__DIR__).'/mobile-push.php';

function check_native($valid,$message) {
    if (!$valid) throw new \RuntimeException($message);
}
function wp_json_encode($v) { return json_encode($v); }
function wp_generate_uuid4() { return 'local-test-id'; }
function mobile_epoch() { return 1; }
function transmission_paused() { return $GLOBALS['paused']??false; }
function openssl_sign($jwt,&$sig,$key,$alg) {$sig='fixture'; return true;}
function wp_remote_post($url,$options) {
    if ($url==='https://oauth2.googleapis.com/token') {
        check_native($options['redirection']===0 && !empty($options['body']['assertion']),'OAuth request');
        return ['access_token'=>'fixture-token'];
    }
    check_native($url==='https://exp.host/--/api/v2/push/send','Unexpected external request');
    $GLOBALS['legacyCalls'][]=json_decode($options['body'],true);
    return ['data'=>[['status'=>'ok','id'=>'old-1'],['status'=>'ok','id'=>'old-2']]];
}
function is_wp_error($r) {return false;}
function wp_remote_retrieve_response_code($r) {return 200;}
function wp_remote_retrieve_body($r) {return json_encode($r);}

$a='apns:'.str_repeat('ab',32);
$f='fcm:abc:'.str_repeat('X',80);
$e='ExpoPushToken[example_mobile_1234]';
$providers=['apns'=>true,'fcm'=>true];
foreach ([[$a,'ios'],[$f,'android']] as [$token,$os]) {
    check_native(push_token_allowed($token,$os,$providers),'valid registration');
    check_native(!push_token_allowed($token,$os,[]),'provider disabled');
    check_native(!push_token_allowed($token,$os==='ios'?'android':'ios',$providers),'platform mismatch');
    check_native(!push_token_allowed($token."\r\n",$os,$providers),'malformed token');
    check_native(push_token_allowed('',$os,[]),'disable');
    check_native(push_token_allowed($e,$os,[]),'legacy registration');
}
$packet=push_preview(['privatePreview'=>true],'Secret','Private text',true)+[
    'ttl'=>120,'priority'=>'high','data'=>['site'=>'https://example.org/','profile'=>3,'type'=>'announcement','month'=>'2027-01']];
$apple=native_payload('apns',$packet+['to'=>$a]);
$google=native_payload('fcm',$packet+['to'=>$f])['message'];
check_native($apple['body']===$packet['data'] && $apple['aps']['alert']['body']===$packet['body'],'Apple routing');
check_native(json_decode($google['data']['body'],true)===$packet['data'] && $google['android']['ttl']==='120s'
    && $google['data']['message']===$packet['body'] && $google['token']===substr($f,4),'Android routing');
check_native(!preg_match('/Secret|Private text/',json_encode([$apple,$google])),'private preview leak');
foreach ([['apns',200,'','ok'],['fcm',200,'{"name":"projects/test/messages/1"}','ok'],
    ['apns',410,'{"reason":"Unregistered"}','DeviceNotRegistered'],
    ['fcm',404,'{"error":{"details":[{"errorCode":"UNREGISTERED"}]}}','DeviceNotRegistered'],
    ['fcm',404,'{}','ProviderError'],['apns',400,'{"reason":"BadDeviceToken"}','ProviderError'],
    ['apns',403,'','InvalidCredentials'],['fcm',429,'','MessageRateExceeded'],['fcm',200,'','ProviderError']] as [$provider,$code,$body,$expected]) {
    $ticket=native_ticket($provider,$code,$body);
    check_native(($ticket['details']['error']??$ticket['status'])===$expected,'provider response '.$expected);
}
$packets=array_map(fn($t)=>['to'=>$t]+$packet,[$a,$e,$f,'invalid',$e]);
$tickets=push_http('send',$packets);
check_native(array_keys($tickets)===[1,4] && $tickets[4]['id']==='old-2' && $legacyCalls===[[$packets[1],$packets[4]]],'provider isolation and ordering');
$paused=true;
check_native(push_http('send',$packets)===[] && count($legacyCalls)===1,'pause');
echo "Native push registration, routing, privacy, provider responses and legacy isolation passed.\n";

// Exercise the actual dispatch loop without opening a network connection.
function curl_multi_init() {return true;}
function curl_init($url) {return (object)['url'=>$url];}
function curl_setopt_array($handle,$options) {$handle->options=$options; return true;}
function curl_multi_add_handle($pool,$handle) {$GLOBALS['sent'][]=$handle;}
function curl_multi_exec($pool,&$active) {$active=0;return CURLM_OK;}
function curl_multi_remove_handle($pool,$handle) {}
function curl_multi_close($pool) {}
function curl_errno($handle) {return 0;}
function curl_getinfo($handle,$info) {return 200;}
function curl_multi_getcontent($handle) {return str_contains($handle->url,'fcm.googleapis.com')?json_encode(['name'=>'test']):'';}
if (defined('CURL_HTTP_VERSION_2_0')) {
    $paused=false;
    $result=native_push_send([7=>$packets[0]],['apns'=>['pem'=>'dummy.pem','password'=>'']]);
    check_native($result[7]['status']==='ok' && count($sent)===1,'direct dispatch');
    check_native($sent[0]->url==='https://api.push.apple.com/3/device/'.substr($a,5)
        && !$sent[0]->options[CURLOPT_FOLLOWLOCATION] && $sent[0]->options[CURLOPT_SSL_VERIFYPEER]
        && in_array('apns-topic: org.myserviam.mobile',$sent[0]->options[CURLOPT_HTTPHEADER],true),'Apple destination and options');
    echo "Simulated APNs dispatch passed.\n";
}

if (defined('CURLM_OK')) {
    $paused=false;
    $sent=[];
    $result=native_push_send([5=>$packets[2]],['fcm'=>['project_id'=>'test','private_key'=>'fixture','client_email'=>'sender@example.test']]);
    check_native($result[5]['status']==='ok' && count($sent)===1,'FCM dispatch');
    check_native($sent[0]->url==='https://fcm.googleapis.com/v1/projects/test/messages:send'
        && in_array('Authorization: Bearer fixture-token',$sent[0]->options[CURLOPT_HTTPHEADER],true)
        && !str_contains($sent[0]->options[CURLOPT_POSTFIELDS],'fixture-token'),'FCM destination and options');
    echo "Simulated FCM dispatch passed.\n";
}
