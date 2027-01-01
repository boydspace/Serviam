<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli') exit;
define('ABSPATH',__DIR__);
const ADMIN_MAIL_OPTION='admin', DAY_IN_SECONDS=86400,HOUR_IN_SECONDS=3600;
$opts=[];$mail=[];$paused=false;$admin=false;
$wpdb=new class {
    public $options='options';
    function esc_like($s){return $s;}
    function prepare($sql,$s){return rtrim($s,'%');}
    function get_col($prefix){return array_filter(array_keys($GLOBALS['opts']),fn($k)=>str_starts_with($k,$prefix));}
};
function get_option($k,$fallback=false){return $GLOBALS['opts'][$k]??$fallback;}
function add_option($k,$v,...$rest){if(get_option($k))return false;$GLOBALS['opts'][$k]=$v;return true;}
function delete_option($k){unset($GLOBALS['opts'][$k]);return true;}
function set_transient($k,$v,$ttl){$GLOBALS['opts'][$k]=$v;}
function get_transient($k){return get_option($k);}
function add_action($hook,$cb){$GLOBALS['handler']=$cb;}
function wp_generate_uuid4(){return bin2hex(random_bytes(16)).'1234';}
function wp_date($format,$t){return date($format,$t);}
function require_valid($v,$msg){if(!$v)throw new \InvalidArgumentException($msg);}
function communications_paused(){return $GLOBALS['paused'];}
function current_user_can($cap){return $GLOBALS['admin'];}
function administrator_address($a){return 'office@example.test';}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function send_email(...$args){$GLOBALS['mail'][]=$args;return true;}
function mobile_error($code,...$rest){return $code;}
function code_limit(...$args){return true;}
function sanitize_textarea_field($s){return strip_tags(trim($s));}
function sanitize_text_field($s){return trim($s);}
function volunteer_url(){return 'https://example.test';}
function add_query_arg($args,$url){return $url.'?'.http_build_query($args);}
function compare_ministers($a,$b){return strcmp($a['name'],$b['name']);}
function field($key){return $_POST[$key];}
function check_admin_referer($k){if($k!==$GLOBALS['expected'])throw new \Exception('Nonce mismatch');}
function wp_die($msg){throw new \RuntimeException($msg);}
function wp_get_referer(){return 'https://example.test';}
function wp_safe_redirect($url){throw new \LogicException('redirect');}
function check($ok,$msg){if(!$ok)throw new \Exception($msg);echo "PASS $msg\n";}
require dirname(__DIR__).'/roster-contact.php';
require dirname(__DIR__).'/mobile-roster.php';
$s=['roles'=>[1=>'Choir',2=>'Readers']];
foreach ([1,2,3,4] as $id) $s['people'][$id]=['name'=>"Person $id",'active'=>true,'email'=>"$id@example.test",'roles'=>$id===4?[3]:[1,2]];
$call=static function($id,$op,$target=2,$args=[])use(&$s){
    return mobile_roster($s,['holders'=>[$id]],[$id=>'Test'],$args+['profile'=>$id,'op'=>$op,'recipient'=>$target,'role'=>1,'note'=>'Hello there']);
};
check($call(1,'send')['sent'] && !str_contains(serialize($opts),'Hello there'),'send records metadata only');
$ref=$call(2,'list')['safety'][0]['recent'][0]['ref'];
check($call(3,'report',1,['reference'=>$ref,'details'=>'test'])==='roster_note','foreign receipt denied');
check($call(2,'block',4)==='roster_note','unrelated minister denied');
check(mobile_roster($s,['holders'=>[1],'people'=>[1,2]],[2=>'Two'],['profile'=>2,'op'=>'report'])==='roster','delegate denied');
check(mobile_roster($s,['holders'=>[2],'preview'=>true],[2=>'Two'],['profile'=>2,'op'=>'block'])==='roster','preview denied');
check(isset($call(2,'block',1)['notice']) && $call(1,'send',2,['role'=>2])==='roster_note' && $call(2,'send',1)==='roster_note','cross-ministry block in both directions');
try {relay_roster_note($s,['holders'=>[1]],1,1,2,'Old reply');throw new \Exception('reply allowed');} catch(\InvalidArgumentException $e){}
check(count($mail)===1 && !$call(1,'list')['members'][1]['contact'] && !$call(1,'list')['safety'][0]['blocked'],'old reply refused without exposing blocker');
check(isset($call(2,'report',1,['reference'=>$ref,'details'=>'Concern'])['notice']) && count($mail)===2 && !str_contains(serialize($mail),'Concern'),'report after block with generic admin alert');
$key=array_values(safety_keys('sv_incident_'))[0];
function moderate($key,$op) {
    $_POST=['record'=>$key,'decision'=>$op,'reviewed'=>'1'];
    $GLOBALS['expected']="sv_review_$key$op";
    try {($GLOBALS['handler'])();}catch(\LogicException $e){return true;}catch(\RuntimeException $e){return false;}
}
check(!moderate($key,'restrict'),'non-admin cannot restrict');
$admin=true;
check(moderate($key,'restrict') && $call(1,'send',3)==='roster_note','admin restriction enforced');
check(moderate($key,'close') && !get_option($key) && get_option('sv_muted_1'),'delete report preserves restriction');
check(moderate('sv_muted_1','restore') && $call(1,'send')==='roster_note','admin restore preserves personal block');
check(isset($call(2,'unblock',1)['notice']) && $call(1,'send')['sent'],'unblock restores contact');
check($call(1,'send',2,['note'=>'I will hurt you'])==='roster_note','threat rejected');
$paused=true;
$s['people'][2]['roles']=[];
check(isset($call(2,'report',1,['details'=>'Follow up','reference'=>$ref])['notice']) && count($mail)===3,'report survives role loss and paused email');

check(!roster_screen_text("s e n d   n u d e s") && !roster_screen_text("I will\nhurt you"),'obfuscated abuse blocked');
check(roster_screen_text('Can you cover Sunday at 10?'),'ordinary request accepted');
$opts['sv_moderation_phrases']=['forbidden example'];
check(!roster_screen_text('Forbidden EXAMPLE'),'parish list enforced');
$paused=false;
$key=array_values(safety_keys('sv_incident_'))[0];
$opts[$key]['time']-=2*DAY_IN_SECONDS;
roster_safety_reminders();
roster_safety_reminders();
check(count($mail)===4 && !str_contains(serialize($mail),'Follow up'),'overdue reminder limited and private');
