<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__);
const ADMIN_MAIL_OPTION='test_admin';
function add_action($name,$action) { $GLOBALS['handler']=$action; }
function current_user_can($permission) { return $GLOBALS['allowed'] && $permission==='manage_options'; }
function wp_die($message) { throw new \RuntimeException($message); }
function check_admin_referer($key) { if (($GLOBALS['nonce']??null)!==$key) wp_die('Bad nonce'); }
function wp_safe_redirect($url) { wp_die('Redirect'); }
function url($tab) { return $tab; }
function get_option($key,$default=false) { return $GLOBALS['options'][$key]??$default; }
function add_option($key,$value,$unused,$autoload) {
    if ($autoload || isset($GLOBALS['options'][$key])) return false;
    $GLOBALS['options'][$key]=$value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function wp_generate_uuid4() { return 'test-ref'; }
function is_email($value) { return filter_var($value,FILTER_VALIDATE_EMAIL); }
function administrator_address($config) { return 'office@example.test'; }
function communications_paused() { return $GLOBALS['paused']; }
function send_email(...$args) { $GLOBALS['mail'][]=$args; return false; }
function get_privacy_policy_url() { return 'https://example.test/privacy/'; }
function mobile_error($code,$status,$message) { return $code; }
function check_privacy($ok) { if (!$ok) throw new \LogicException('Privacy check failed'); }
require dirname(__DIR__).'/mobile-privacy.php';
$options=$mail=[];
$paused=$allowed=false;
function read_state(){ return [$GLOBALS['state'],'revision']; }
function persist(&$s,$raw,$track){$GLOBALS['state']=$s;}
$a=['code_email'=>'account@example.test','people'=>[3],'version'=>'original'];
$state=['accounts'=>[7=>$a,8=>['people'=>[4]]],'people'=>[3=>['active'=>true],4=>['active'=>true]]];
$request=static fn($op,$id=7)=>mobile_privacy_request($id,$a,[3=>'Child'],['op'=>$op,'confirm'=>true,'account'=>3]);
check_privacy($request('status')['days']===30 && !$options);
check_privacy(mobile_privacy_request(7,$a,[3=>'Child'],['op'=>'deletion'])==='input');
check_privacy(mobile_privacy_request(7,$a,[],['op'=>'status'])==='profile');
check_privacy(mobile_privacy_request(7,['preview'=>true],[3=>'Child'],['op'=>'status'])==='profile');
$receipt=$request('deletion');
$key=PRIVACY_PREFIX.'7_deletion';
check_privacy($options[$key]['email']===$a['code_email'] && isset($receipt['pending']->deletion));
check_privacy($request('deletion')==$receipt && count($mail)===1 && count($options)===1);
check_privacy(!str_contains(json_encode([$receipt,$mail]),'account@example.test'));
check_privacy(!(array)$request('status',3)['pending']);
$paused=true;
$options['serviam_privacy_days']=14;
$both=$request('copy')['pending'];
check_privacy($both->deletion['days']===30 && $both->copy['days']===14 && count($mail)===1);
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['request_key'=>$key,'handled'=>'1'];
function submit_privacy() {
    try { $GLOBALS['handler'](); } catch (\RuntimeException $e) { return $e->getMessage(); }
}
check_privacy(submit_privacy()==='Forbidden');
$allowed=true;
check_privacy(submit_privacy()==='Bad nonce');
$nonce='serviam_privacy_test-ref';
unset($_POST['handled']);
check_privacy(submit_privacy()==='Request could not be closed.' && isset($options[$key]));
$_POST['handled']='1';
check_privacy(submit_privacy()==='Confirm removal of this Serviam login.');
$_POST['remove_login']='1';
$state['accounts'][7]['holders']=[3,4];
check_privacy(str_contains(submit_privacy(),'shared') && isset($state['accounts'][7]));
$state['accounts'][7]=$a;
$state['accounts'][7]['version']='changed';
check_privacy(str_contains(submit_privacy(),'changed') && isset($state['accounts'][7]));
$state['accounts'][7]=$a;
$options['serviam_devices_7']='old session';
check_privacy(str_contains(submit_privacy(),'remains open') && isset($options[$key]));
check_privacy(!isset($state['accounts'][7],$options['serviam_devices_7']) && !isset($options['serviam_devices_7']) && !isset($state['accounts'][7]) && $state['people'][3]['no_auto_login'] && isset($state['accounts'][8]));
$paused=false;
check_privacy(str_contains(submit_privacy(),'remains open') && count($mail)===2);
$_POST['manual_confirmation']='1';
check_privacy(submit_privacy()==='Redirect' && !isset($options[$key]) && isset($options[PRIVACY_PREFIX.'7_copy']));
echo "Privacy request and administrator checks passed with simulated storage and mail.\n";
