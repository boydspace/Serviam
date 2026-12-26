<?php
// Standalone test: no WordPress database, network, or real SMS.
namespace {
    define('ABSPATH', __DIR__);
    function add_action(...$args) {}
    function add_shortcode(...$args) {}
    function get_bloginfo($key) {return 'Test Parish';}
    function get_privacy_policy_url() {return 'https://example.test/privacy-policy/';}
    function home_url($path) {return 'https://example.test'.$path;}
    function apply_filters($key,$value) {return $value;}
}
namespace ParishRoster {
    function field($key,$required=true) {return trim($_POST[$key]??'');}
    function require_valid($value,$message='invalid') {if (!$value) throw new \InvalidArgumentException($message);}
    function version_actor($state) {return 'Test admin';}
    function read_state() {return [$GLOBALS['fresh']];}
    function send_text($to,$message,&$error=null,$kind='text') {
        $GLOBALS['sent'][]=[$to,$message,$kind];
        return $GLOBALS['delivery_ok']??true;
    }
    require dirname(__DIR__).'/communications.php';
    require dirname(__DIR__).'/sms-info.php';
    function verify($value,$label) {if (!$value) throw new \RuntimeException($label); echo "PASS $label\n";}
    $state=['parish_name'=>'Test Parish'];
    $_POST=[];
    try {sms_admin_details($state);throw new \RuntimeException('missing consent accepted');}
    catch (\InvalidArgumentException $ex) {verify(true,'missing consent blocked');}
    $_POST=['sms_consent_method'=>'verbal','sms_consent_staff'=>'Jane Admin'];
    try {sms_admin_details($state);throw new \RuntimeException('missing attestation accepted');}
    catch (\InvalidArgumentException $ex) {verify(true,'missing attestation blocked');}
    $_POST['sms_consent_attested']='1';
    $details=sms_admin_details($state);
    verify($details['method']==='verbal' && $details['staff']==='Jane Admin' && $details['actor']==='Test admin' && str_contains($details['disclosure'],'Reply STOP') && str_contains($details['disclosure'],'Do you consent'),'verbal script and audit details');
    $phone='+12125550123';
    $old=['active'=>true,'phone'=>$phone];
    $p=$old+['sms_opt_in'=>$phone];
    record_sms_choice($p,'','administrator',$details);
    verify(count($p['sms_history'])===1 && $p['sms_history'][0]['enabled'] && $p['sms_history'][0]['phone']===$phone && $p['sms_history'][0]['version']==='assignment-v2','new consent recorded');
    record_sms_choice($p,$phone,'administrator');
    verify(count($p['sms_history'])===1,'unchanged consent not duplicated');
    $before=$state+['people'=>[1=>$old]];
    $after=$state+['people'=>[1=>$p]];
    $GLOBALS['fresh']=$after;$GLOBALS['sent']=[];
    verify(str_contains(sms_enrollment_confirmation($before,$after,1),'accepted') && count($GLOBALS['sent'])===1,'new opt-in confirmation');
    verify(sms_enrollment_confirmation($after,$after,1)==='' && count($GLOBALS['sent'])===1,'ordinary edit sends nothing');
    $GLOBALS['fresh']=$before;
    verify(sms_enrollment_confirmation($before,$after,1)==='' && count($GLOBALS['sent'])===1,'concurrent withdrawal sends nothing');
    $GLOBALS['fresh']=$after;$GLOBALS['delivery_ok']=false;
    verify(str_contains(sms_enrollment_confirmation($before,$after,1),'could not be sent'),'failed confirmation is reported');
    $portal=$old+['notice_phone'=>$phone,'notice_modes'=>['cover'=>'sms']];
    verify(sms_new_enrollment($old,$portal),'portal category enrollment confirms');
    verify(!sms_new_enrollment($portal,$old),'withdrawal does not confirm');
}
