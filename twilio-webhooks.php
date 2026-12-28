<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Separate from roster backups so restoring an older schedule cannot undo a STOP.
function twilio_webhook_table() {
    global $wpdb;
    $table=$wpdb->prefix.'serviam_twilio_events';
    if (!get_option('serviam_twilio_events_schema')) {
        $previous=$wpdb->suppress_errors();
        $ok=$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
            event_key varchar(70) NOT NULL PRIMARY KEY,
            stamp bigint unsigned NOT NULL,
            kind varchar(8) NOT NULL,
            status varchar(16) NOT NULL,
            priority tinyint unsigned NOT NULL DEFAULT 0,
            delivery_id bigint unsigned NOT NULL DEFAULT 0,
            error_code varchar(12) NOT NULL DEFAULT '',
            KEY stamp (stamp)
        ) ".$wpdb->get_charset_collate());
        $wpdb->suppress_errors($previous);
        if ($ok===false) return false;
        update_option('serviam_twilio_events_schema',1,false);
    }
    return $table;
}

function twilio_webhook_url($kind) {
    return rest_url('serviam/v1/twilio/'.$kind);
}

function twilio_sender_scope() {
    $from=normalized_phone(twilio_config('FROM'));
    $sender=$from?:twilio_config('MESSAGING_SERVICE_SID');
    return twilio_config('ACCOUNT_SID').'|'.$sender;
}
function twilio_block_key($phone) {
    return 'block:'.hash('sha256',twilio_sender_scope().'|'.$phone);
}
function twilio_number_blocked($phone) {
    global $wpdb;
    $phone=normalized_phone($phone);
    if (!$phone || !sms_enabled()) return false;
    $table=twilio_webhook_table();
    // Fail closed on database errors: never bypass a recorded stop.
    if (!$table) return true;
    $status=$wpdb->get_var($wpdb->prepare("SELECT status FROM $table WHERE event_key=%s",twilio_block_key($phone)));
    return $wpdb->last_error!=='' || $status==='STOP';
}
function twilio_message_sid($sid) {
    return is_string($sid) && preg_match('/^(?:SM|MM)[a-fA-F0-9]{32}$/D',$sid);
}

// Twilio signs the exact configured HTTPS URL and all form fields, including
// new fields it may introduce. Fail closed rather than guessing proxy hosts.
function twilio_signature($url,$params,$token) {
    ksort($params,SORT_STRING);
    foreach ($params as $key=>$value) {
        if (!is_string($key) || !is_string($value)) return '';
        $url.=$key.$value;
    }
    return base64_encode(hash_hmac('sha1',$url,$token,true));
}
function twilio_webhook_authorize($request,$kind) {
    $reject=static fn()=>new \WP_Error('serviam_twilio_auth','Webhook authentication failed.',['status'=>403]);
    $url=twilio_webhook_url($kind);
    if (!sms_enabled() || stripos($url,'https://')!==0 || $request->get_method()!=='POST'
        || stripos((string)$request->get_header('content-type'),'application/x-www-form-urlencoded')!==0) return $reject();
    $params=$request->get_body_params();
    $signature=twilio_signature($url,$params,twilio_config('AUTH_TOKEN'));
    $provided=$request->get_header('x-twilio-signature');
    if (!$signature || !is_string($provided) || !hash_equals($signature,$provided)
        || ($params['AccountSid']??'')!==twilio_config('ACCOUNT_SID')) return $reject();
    $from=normalized_phone(twilio_config('FROM'));
    $service=twilio_config('MESSAGING_SERVICE_SID');
    // Inbound messages must target this sender/service, not another parish plugin.
    if ($kind==='inbound') {
        if ($from ? normalized_phone($params['To']??'')!==$from : ($params['MessagingServiceSid']??'')!==$service) return $reject();
    } elseif (!$from && !empty($params['MessagingServiceSid']) && $params['MessagingServiceSid']!==$service) return $reject();
    return true;
}

// Preserve non-text preferences; a STOP applies to every profile sharing the number.
function twilio_withdraw_consent(&$state,$phone,$source) {
    foreach ($state['people'] as &$person) {
        if (($person['phone']??'')!==$phone) continue;
        if (($person['sms_opt_in']??'')===$phone) {
            unset($person['sms_opt_in'],$person['notice_modes']['reminders']);
            record_sms_choice($person,$phone,$source);
        }
        if (($person['notice_phone']??'')===$phone) clear_notice_number($person,$source);
    }
    unset($person);
}

// An older backup must not resurrect consent revoked via STOP, even after START.
// For any number with recorded Twilio opt-out history, require fresh consent
// after restoring a roster rather than trusting historical enrollment.
function twilio_restore_safeguard(&$restored) {
    global $wpdb;
    if (!get_option('serviam_twilio_events_schema') || !sms_enabled()) return;
    $table=twilio_webhook_table();
    require_valid($table,'Cannot verify Twilio opt-out history. Restore stopped.');
    $phones=array_unique(array_filter(array_column($restored['people'],'phone')));
    foreach ($phones as $phone) {
        $phone=normalized_phone($phone);
        if (!$phone) continue;
        $status=$wpdb->get_var($wpdb->prepare("SELECT status FROM $table WHERE event_key=%s",twilio_block_key($phone)));
        require_valid($wpdb->last_error==='','Cannot verify Twilio opt-out history. Restore stopped.');
        if (in_array($status,['STOP','START'],true)) twilio_withdraw_consent($restored,$phone,'twilio_restore');
    }
}

// Serialize deliveries for this number. A retry can finish a partially applied
// STOP; the durable block is written before consent is withdrawn.
function twilio_process_keyword($phone,$type,$sid='') {
    global $wpdb;
    if (!in_array($type,['STOP','START','HELP'],true) || normalized_phone($phone)!==$phone || !$phone
        || ($sid!=='' && !twilio_message_sid($sid))) return false;
    $table=twilio_webhook_table();
    if (!$table) return false;
    $key=twilio_block_key($phone);
    $lock='svtw_'.substr(hash('sha256',$table.'|'.$key),0,55);
    if ((string)$wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s,3)",$lock))!=='1') return false;
    try {
        $event=$sid?'in:'.$sid:'';
        if ($event) {
            $seen=$wpdb->get_var($wpdb->prepare("SELECT event_key FROM $table WHERE event_key=%s",$event));
            if ($wpdb->last_error!=='') return false;
            if ($seen) return true;
        }
        if ($type!=='HELP') {
            if ($type==='STOP') {
                $ok=$wpdb->query($wpdb->prepare("INSERT INTO $table (event_key,stamp,kind,status) VALUES (%s,%d,'block','STOP')
                    ON DUPLICATE KEY UPDATE stamp=VALUES(stamp),status='STOP'",$key,time()));
                if ($ok===false) return false;
            }
            // START never grants consent. Clear any stale enrollment before lifting a block.
            $saved=false;
            for ($i=0;$i<4;$i++) {
                [$state,$raw]=read_state();
                twilio_withdraw_consent($state,$phone,$type==='STOP'?'twilio_stop':'twilio_start');
                try { persist($state,$raw,false); $saved=true; break; }
                catch (\InvalidArgumentException $ex) { /* another roster save won; retry */ }
            }
            if (!$saved) return false;
            if ($type==='START' && $wpdb->query($wpdb->prepare("INSERT INTO $table (event_key,stamp,kind,status) VALUES (%s,%d,'block','START')
                ON DUPLICATE KEY UPDATE stamp=VALUES(stamp),status='START'",$key,time()))===false) return false;
        }
        if ($event && $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_key,stamp,kind,status) VALUES (%s,%d,'inbound',%s)",$event,time(),$type))===false) return false;
        return true;
    } finally {
        $wpdb->get_var($wpdb->prepare("SELECT RELEASE_LOCK(%s)",$lock));
    }
}

function twilio_inbound_webhook($request) {
    $p=$request->get_body_params();
    if (!twilio_message_sid($p['MessageSid']??null)) return new \WP_Error('serviam_twilio_sid','Invalid message identifier.',['status'=>400]);
    $phone=normalized_phone($p['From']??'');
    // Only trust recognized Advanced Opt-Out keyword events. Twilio sends the response;
    // an empty TwiML response prevents duplicate acknowledgments.
    $type=$p['OptOutType']??'';
    if ($phone && in_array($type,['STOP','START','HELP'],true) && !twilio_process_keyword($phone,$type,$p['MessageSid']))
        return new \WP_Error('serviam_twilio_retry','Consent update unavailable.',['status'=>503]);
    update_option('serviam_twilio_last_inbound',time(),false);
    if ($type==='' && $phone && $phone===($p['From']??'') && preg_match('/^\s*(SCHEDULE|OPEN|YES|SUB|KEEP|CONFIRM)\b/i',$p['Body']??'') && replies_enabled()) {
        return scheduling_response($p);
    }
    return new \WP_REST_Response('<Response/>',200);
}

// Status callbacks can arrive before the outbound API returns. Keep a receipt
// independently from the delivery log, then link it when the log row exists.
const TWILIO_DELIVERY_STATES=['accepted'=>['Accepted',0],'scheduled'=>['Scheduled',1],'queued'=>['Queued',2],
    'sending'=>['Sending',3],'sent'=>['Sent',4],'delivered'=>['Delivered',5],
    'failed'=>['Failed',5],'undelivered'=>['Undelivered',5],'canceled'=>['Canceled',5]];
function twilio_save_receipt($sid,$status,$error='',$deliveryId=0) {
    global $wpdb;
    if (!twilio_message_sid($sid) || !isset(TWILIO_DELIVERY_STATES[$status])) return false;
    $table=twilio_webhook_table();
    if (!$table) return false;
    [$label,$priority]=TWILIO_DELIVERY_STATES[$status];
    $error=preg_match('/^\d{1,10}$/D',$error)?$error:'';
    $key='out:'.$sid;
    // Newer states replace older ones. A repeated or late callback cannot regress
    // a terminal state. Link the row even if the earlier callback was newer.
    $ok=$wpdb->query($wpdb->prepare("INSERT INTO $table (event_key,stamp,kind,status,priority,delivery_id,error_code)
        VALUES (%s,%d,'outbound',%s,%d,%d,%s) ON DUPLICATE KEY UPDATE
        status=IF(priority<VALUES(priority),VALUES(status),status),
        error_code=IF(priority<VALUES(priority),VALUES(error_code),error_code),
        priority=GREATEST(priority,VALUES(priority)),delivery_id=IF(delivery_id=0,VALUES(delivery_id),delivery_id)",
        $key,time(),$label,$priority,$deliveryId,$error));
    if ($ok===false) return false;
    $log=delivery_table();
    if (!$log) return false;
    // Never update an unrelated or email entry. Scope by the row saved by send_text.
    $ok=$wpdb->query($wpdb->prepare("UPDATE $log d JOIN $table r ON d.id=r.delivery_id
        SET d.status=r.status,d.detail=CONCAT('Twilio SID: ',%s,IF(r.error_code='','',CONCAT(' | Error ',r.error_code)))
        WHERE r.event_key=%s AND d.channel='Text'",$sid,$key));
    return $ok!==false;
}
function twilio_status_webhook($request) {
    $p=$request->get_body_params();
    if (!twilio_message_sid($p['MessageSid']??null)) return new \WP_Error('serviam_twilio_sid','Invalid message identifier.',['status'=>400]);
    $status=$p['MessageStatus']??'';
    // Unknown future provider states are acknowledged without changing the log.
    if (isset(TWILIO_DELIVERY_STATES[$status]) && !twilio_save_receipt($p['MessageSid'],$status,$p['ErrorCode']??''))
        return new \WP_Error('serviam_twilio_retry','Delivery log unavailable.',['status'=>503]);
    update_option('serviam_twilio_last_status',time(),false);
    return new \WP_REST_Response(null,204);
}
add_action('rest_api_init',function(){
    register_rest_route('serviam/v1','/twilio/inbound',['methods'=>'POST',
        'permission_callback'=>function($request){ load_serviam(); return twilio_webhook_authorize($request,'inbound'); },
        'callback'=>__NAMESPACE__.'\\twilio_inbound_webhook']);
    register_rest_route('serviam/v1','/twilio/status',['methods'=>'POST',
        'permission_callback'=>function($request){ load_serviam(); return twilio_webhook_authorize($request,'status'); },
        'callback'=>__NAMESPACE__.'\\twilio_status_webhook']);
});
add_filter('rest_pre_serve_request',function($served,$result,$request){
    if ($served || $request->get_route()!=='/serviam/v1/twilio/inbound' || $result->get_status()!==200
        || !is_string($result->get_data()) || !preg_match('~^<Response(?:/>|><Message>[^<]*</Message></Response>)$~D',$result->get_data())) return $served;
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>'.$result->get_data();
    return true;
},10,3);
add_action('parish_reminder_tick',function(){
    global $wpdb;
    if (get_option('serviam_twilio_events_schema') && ($table=twilio_webhook_table())) {
        // Keep number blocks indefinitely, status receipts for 30 days and retry IDs for 90 days.
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE (kind='outbound' AND stamp<%d) OR (kind='inbound' AND stamp<%d)",
            time()-30*DAY_IN_SECONDS,time()-90*DAY_IN_SECONDS));
    }
},41);
