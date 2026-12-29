<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Accept familiar North American input and explicit international numbers.
function normalized_phone($value) {
    $value=trim($value);
    if ($value==='') return '';
    if (!preg_match('/^\+?[0-9(). -]+$/D',$value)) return null;
    $digits=preg_replace('/\D/','',$value);
    if ($value[0]!=='+') {
        if (strlen($digits)===10) $digits='1'.$digits;
        elseif (!str_starts_with($digits,'1')) return null;
    }
    if (!preg_match('/^(1[2-9]\d{2}[2-9]\d{6}|[2-9]\d{7,14})$/D',$digits)) return null;
    return '+'.$digits;
}
function display_phone($value) {
    return preg_replace('/^\+([17])(\d{3})(\d{3})(\d{4})$/D','+$1 ($2) $3-$4',$value);
}
function checked_phone($value,$context='') {
    $number=normalized_phone($value);
    require_valid($number!==null,$context.'Enter a 10-digit phone number with area code or an international number starting with +. Omit extensions.');
    return $number;
}
require_once __DIR__.'/settings.php';
function sms_enabled() {
    return preg_match('/^AC[a-fA-F0-9]{32}$/D',twilio_config('ACCOUNT_SID')) && twilio_config('AUTH_TOKEN')!==''
        && (normalized_phone(twilio_config('FROM')) || preg_match('/^MG[a-fA-F0-9]{32}$/D',twilio_config('MESSAGING_SERVICE_SID')));
}
function send_text($to,$message,&$error=null,$kind='text') {
    if (transmission_paused()) {
        $error='Serviam email and texts are paused.';
        log_delivery('Text',$to,$kind,'Paused');
        return false;
    }
    if (twilio_number_blocked($to)) {
        $error='This number is opted out at Twilio or the opt-out safeguard is unavailable.';
        log_delivery('Text',$to,$kind,'Failed',$error);
        return false;
    }
    $providerSid='';
    $providerStatus='accepted';
    try { $sent=twilio_delivery($to,$message,$error,$providerSid,$providerStatus); }
    catch (\Throwable $ex) { $sent=false; $error='Twilio request failed.'; }
    $row=log_delivery('Text',$to,$kind,$sent?'Accepted':'Failed',$sent?'':$error);
    if ($sent && $row && twilio_message_sid($providerSid) && !twilio_save_receipt($providerSid,$providerStatus,'',$row))
        update_option('serviam_log_error',time(),false);
    return $sent;
}
function twilio_delivery($to,$message,&$error,&$providerSid=null,&$providerStatus=null) {
    $error='Twilio is unavailable. Check Settings.';
    if (!sms_enabled()) return false;
    $sid=twilio_config('ACCOUNT_SID');
    $body=['To'=>$to,'Body'=>$message];
    $callback=twilio_webhook_url('status');
    if (stripos($callback,'https://')===0) $body['StatusCallback']=$callback;
    $from=normalized_phone(twilio_config('FROM'));
    if ($from) $body['From']=$from;
    else $body['MessagingServiceSid']=twilio_config('MESSAGING_SERVICE_SID');
    $result=wp_remote_post("https://api.twilio.com/2010-04-01/Accounts/$sid/Messages.json",[
        'headers'=>['Authorization'=>'Basic '.base64_encode($sid.':'.twilio_config('AUTH_TOKEN'))],
        'redirection'=>0,'timeout'=>10,'body'=>$body
    ]);
    if (is_wp_error($result)) {
        $error='Could not reach Twilio. Check the server connection and Twilio logs.';
        return false;
    }
    $status=wp_remote_retrieve_response_code($result);
    $response=json_decode(wp_remote_retrieve_body($result),true);
    if ($status===201) {
        $providerSid=$response['sid']??'';
        $providerStatus=isset(TWILIO_DELIVERY_STATES[$response['status']??''])?$response['status']:'accepted';
        return true;
    }
    $code=absint($response['code']??0);
    // Provider-side STOP may predate installation of the incoming webhook.
    if ($code===21610 && ($phone=normalized_phone($to))) twilio_process_keyword($phone,'STOP');
    $error=($status===401?'Check your Twilio Account SID and Auth Token.':'Twilio did not accept this text. Check the sender, destination and Twilio logs.').($code?' Error '.$code.'.':'');
    return false;
}
function code_key($secret) {
    return 'serviam_code_'.hash('sha256',$secret);
}
function code_limit($value,$max,$ttl) {
    $key='serviam_send_'.hash_hmac('sha256',$value,wp_salt('auth'));
    $count=(int)get_transient($key);
    return $count<$max && set_transient($key,$count+1,$ttl);
}
function request_code($state,$contact,$purpose='portal') {
    $secret=bin2hex(random_bytes(32));
    if (!code_limit('ip:'.($_SERVER['REMOTE_ADDR']??''),12,10*MINUTE_IN_SECONDS)) return $secret;
    $email=is_email($contact);
    $target=$email?strtolower($contact):normalized_phone($contact);
    if (!$target || (!$email && !sms_enabled())) return $secret;
    $field=$email?'code_email':'code_phone';
    $matches=array_filter($state['accounts']??[],fn($a)=>$a['active'] && ($a[$field]??'')===$target);
    if (count($matches)!==1 || !code_limit('wait:'.$target,1,60) || !code_limit('count:'.$target,5,HOUR_IN_SECONDS)) return $secret;
    $id=array_key_first($matches);
    $code=sprintf('%06d',random_int(0,999999));
    $record=['id'=>$id,'purpose'=>$purpose,'version'=>$matches[$id]['version'],'tries'=>5,'until'=>time()+600,
        'digest'=>hash_hmac('sha256',$secret.$code,wp_salt('auth'))];
    if (!set_transient(code_key($secret),$record,600)) return $secret;
    $sent=deliver_message($state,$email?'login_email':'login_sms',$target,['code'=>$code]);
    if (!$sent) delete_transient(code_key($secret));
    return $secret;
}
function redeem_code($state,$secret,$code,$reset=false) {
    $id=consume_login_code($state,$secret,$code,'portal');
    if (!$id) return false;
    $account=$state['accounts'][$id];
    return start_portal_session($id,$account,$reset || isset($account['temporary_until']));
}
function consume_login_code($state,$secret,$code,$purpose) {
    if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D',$secret)) return false;
    $key=code_key($secret);
    $record=get_transient($key);
    if (!$record || ($record['purpose']??'portal')!==$purpose || !delete_transient($key) || $record['until']<=time()) return false;
    $id=$record['id'];
    $account=$state['accounts'][$id]??[];
    if (empty($account['active']) || $account['version']!==$record['version']) return false;
    if (!hash_equals($record['digest'],hash_hmac('sha256',$secret.$code,wp_salt('auth')))) {
        if (--$record['tries']>0) set_transient($key,$record,max(1,$record['until']-time()));
        return false;
    }
    return $id;
}
function code_panel() {
    $pending=isset($_GET['code_sent']);
    if ($pending) {
        echo '<p>If this contact is registered, look for a six-digit code. Enter it here within 10 minutes. Wait at least one minute before requesting another code.</p>';
        hidden('code_action','check');
        if (isset($_GET['reset_password'])) hidden('reset_password',1);
        echo '<label>Sign-in code <input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label> <button>Verify code</button></form>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_auth');
        portal_auth_fields();
    }
    hidden('code_action','send');
    if (sms_enabled()) wp_enqueue_script('serviam-phone',plugins_url('phone.js',__FILE__),[],'1.31.0',true);
    input(sms_enabled()?'Email address or mobile number':'Email address','contact','',sms_enabled()?'text':'email',true);
    echo '<button>'.($pending?'Send a new code':'Send a sign-in code').'</button>';
    if ($pending && isset($_GET['reset_password'])) hidden('reset_password',1);
    echo '</form>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><h3>Sign in with a password</h3>';
    hidden('action','serviam_auth');
    portal_auth_fields();
}
