<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Site-specific. A restored roster must not enable a webhook on another installation.
const REPLY_SETTING='serviam_text_replies';
function reply_url() {
    return twilio_webhook_url('inbound');
}
function reply_binding() {
    return hash('sha256',implode('|',[reply_url(),twilio_config('ACCOUNT_SID'),twilio_config('FROM'),twilio_config('MESSAGING_SERVICE_SID')]));
}
function replies_enabled() {
    $binding=get_option(REPLY_SETTING,'');
    return $binding && $binding===reply_binding() && sms_enabled();
}
function save_replies() {
    require_valid(current_user_can('manage_options'),'Only WordPress administrators can configure replies.');
    if (empty($_POST['enable_replies'])) {
        delete_option(REPLY_SETTING);
        return 'Text replies disabled.';
    }
    require_valid(sms_enabled(),'Save your Twilio credentials first.');
    require_valid(replies_enabled() || update_option(REPLY_SETTING,reply_binding(),false),'Could not enable replies.');
    return 'Text replies enabled. Configure the incoming message webhook in Twilio.';
}
function reply_instructions() {
    return '<p>Text <strong>SCHEDULE</strong> for assignments or <strong>OPEN</strong> for positions you can cover. Reply with the command and number shown, for example <strong>SUB 123456</strong> to request coverage, <strong>KEEP 123456</strong> to withdraw, <strong>YES 123456</strong> to serve or <strong>CONFIRM 123456</strong> to acknowledge one assignment. Codes expire after 24 hours or when the position changes.</p>';
}
function reply_settings() {
    echo '<section><h2>Two-way text messaging</h2><p>Use a dedicated Serviam number or Messaging Service. Set the incoming message webhook in Twilio to HTTP POST at this public HTTPS address. Do not replace another plugin’s webhook.</p><code>'.esc_html(reply_url()).'</code>';
    echo '<p>Use Twilio’s default Auth Token signature. Confirm your messaging program covers replies. Safe Mode and the communication pause suspend commands. Standard messaging charges may apply.</p>';
    form('save_replies');
    echo '<label><input type="checkbox" name="enable_replies" '.checked(replies_enabled(),true,false).'> Enable scheduling by text</label>';
    finish('Save text replies',true);
    echo '<p>Ministers need a unique mobile number matching an active personal login. Enable texts for reminders or changes to manage assignments, openings to volunteer, and substitutes to accept coverage.</p>'.reply_instructions().'</section>';
}

// Never choose between household members or infer identity from delegated access.
function reply_person($state,$phone) {
    if (!$phone || normalized_phone($phone)!==$phone || twilio_number_blocked($phone)) return 0;
    $id=0;
    foreach ($state['people'] as $key=>$p) {
        if (normalized_phone($p['phone']??'')!==$phone) continue;
        if ($id || empty($p['active'])) return 0;
        $id=$key;
    }
    if (!$id) return 0;
    $found=false;
    foreach ($state['accounts']??[] as $a) {
        if (normalized_phone($a['code_phone']??'')!==$phone) continue;
        if ($found || empty($a['active']) || isset($a['shared_family']) ||
            array_values($a['holders']??$a['people']??[])!==[$id]) return 0;
        $found=true;
    }
    return $found?$id:0;
}
function reply_allowed($state,$id,$kind) {
    $p=$state['people'][$id];
    foreach ($kind==='own'?['reminders','changes']:[$kind] as $type) {
        if (can_choose_sms($state,$p,$type) && in_array(notice_choice($p,$type),['sms','both'],true)) return true;
    }
    return false;
}
function reply_kind($slot,$id) {
    return !$slot['who']?'signup':($slot['who']===$id?'own':'cover');
}
function reply_stamp($state,$id,$key,$i) {
    $e=$state['events'][$key];
    $s=$e['slots'][$i];
    return hash('sha256',serialize([$id,$key,$i,$e['plan']??0,ack_item($state,$e,$s['role']),
        $s['who'],$s['request']??false,$s['rotation_notice']['token']??'', $e['invites'][$s['role']]['token']??'']));
}
function reply_key($phone,$code) {
    return 'sv_cmd_'.hash_hmac('sha256',$phone.'|'.$code,wp_salt('auth'));
}
function reply_hint($state,$phone,$key,$i,$id=null) {
    if (!replies_enabled()) return '';
    $id??=reply_person($state,$phone);
    $e=$state['events'][$key]??[];
    $s=$e['slots'][$i]??[];
    if (!$id || !$s || empty($e['live']) || !upcoming($e) || !empty($s['arrival'])) return '';
    $kind=reply_kind($s,$id);
    if (!reply_allowed($state,$id,$kind) || ($kind==='cover' && !coverage_open($e,$s)) ||
        ($kind==='signup' && !signup_promoted($state,$e,$s))) return '';
    $stamp=reply_stamp($state,$id,$key,$i);
    for ($n=0;$n<4;$n++) {
        $code=wp_rand(100000,999999);
        $index=reply_key($phone,$code);
        if (get_transient($index)!==false || !set_transient($index,[$key,$i,$stamp],DAY_IN_SECONDS)) continue;
        if ($kind!=='own') return " Reply YES $code to serve.";
        return !empty($s['request'])?" Reply KEEP $code to withdraw.":" Reply CONFIRM $code or SUB $code.";
    }
    return '';
}
function reply_label($state,$e,$s) {
    $text=day($e['date'])->format('D M j').' '.clock_time($e['start']).' - '.$state['services'][$e['service']]['name'].' - '.$state['roles'][$s['role']];
    return wp_html_excerpt(wp_strip_all_tags($text,true),125,'...');
}
function reply_list($state,$id,$cmd,$page) {
    $own=$cmd==='SCHEDULE';
    $items=[];
    [$busy]=workload($state);
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || !upcoming($e)) continue;
        foreach ($e['slots'] as $i=>$s) {
            $kind=reply_kind($s,$id);
            if (!empty($s['arrival']) || $own!==($kind==='own') || !reply_allowed($state,$id,$kind)) continue;
            if (!$own && (!($kind==='signup'?signup_promoted($state,$e,$s):coverage_open($e,$s)) || !can_cover($state,$id,$key,$i,$busy))) continue;
            $items[]=[$e['date'].' '.$e['start'],$key,$i];
        }
    }
    sort($items);
    $lines=[];
    foreach (array_slice($items,($page-1)*3,3) as [, $key,$i]) {
        $e=$state['events'][$key];
        $s=$e['slots'][$i];
        $hint=reply_hint($state,$state['people'][$id]['phone'],$key,$i,$id);
        if ($hint) $lines[]=(!empty($s['request'])?'Sub requested: ':'').reply_label($state,$e,$s).$hint;
    }
    if (!$lines) return 'No matching positions. Check your text preferences or use the portal.';
    if (count($items)>3*$page) $lines[]='More: '.$cmd.' '.($page+1);
    return implode("\n",$lines);
}

function reply_confirm(&$state,$id,$event,$slot) {
    $plan=$event['plan']??0;
    $group=ack_groups($state,[$id=>true],null,$plan)[$plan][$id]??null;
    require_valid($group && empty($slot['request']));
    $item=ack_item($state,$event,$slot['role']);
    require_valid(count(array_keys($group['items'],$item,true))===1);
    $items=array_values(array_intersect($state['acknowledgments'][$plan][$id]['items']??[],$group['items']));
    if (in_array($item,$items,true)) return;
    $items[]=$item;
    sort($items,SORT_STRING);
    $state['acknowledgments'][$plan][$id]=['items'=>$items,'at'=>time(),'partial'=>$items!==$group['items']];
}

// Return a separate post-commit notification job so Twilio need not wait for a mailing list.
function reply_command($phone,$body,&$notify) {
    $notify=null;
    if (!replies_enabled() || transmission_paused()) return '';
    [$state,$raw]=read_state();
    $id=reply_person($state,$phone);
    if (!$id || !(reply_allowed($state,$id,'own') || reply_allowed($state,$id,'signup') || reply_allowed($state,$id,'cover'))) {
        return 'Use the minister portal. Text commands require a unique sign-in mobile number and scheduling text preferences.';
    }
    $body=strtoupper(trim($body));
    if (preg_match('/^(OPEN|SCHEDULE)(?:\s+([1-9]\d{0,3}))?$/D',$body,$match))
        return reply_list($state,$id,$match[1],(int)($match[2]??1));
    if (!preg_match('/^(YES|SUB|KEEP|CONFIRM)\s+([1-9]\d{5})$/D',$body,$match))
        return 'Text SCHEDULE or OPEN, then reply YES, SUB, KEEP or CONFIRM with the code shown. STOP to unsubscribe.';
    $index=reply_key($phone,$match[2]);
    $ticket=get_transient($index);
    $expired='That code is unavailable or the position changed. Text SCHEDULE or OPEN for new codes.';
    if (!$ticket) return $expired;
    [$key,$i,$stamp]=$ticket;
    $event=$state['events'][$key]??[];
    $slot=$event['slots'][$i]??[];
    if (!$slot || empty($event['live']) || !upcoming($event) || !empty($slot['arrival']) ||
        !hash_equals($stamp,reply_stamp($state,$id,$key,$i))) return $expired;
    $kind=reply_kind($slot,$id);
    if (!reply_allowed($state,$id,$kind) || ($match[1]==='YES')!==($kind!=='own')) return $expired;
    $op=match ($match[1]) {'YES'=>$kind,'SUB'=>'request','KEEP'=>'withdraw','CONFIRM'=>'confirm'};
    $before=$state;
    try {
        if ($op==='confirm') reply_confirm($state,$id,$event,$slot);
        else {
            [$busy]=workload($state);
            change_position($state,$op,$id,$key,$i,$busy);
        }
        persist($state,$raw);
    } catch (\InvalidArgumentException $ex) { return $expired; }
    if ($op!=='confirm') {
        delete_transient($index);
        $notify=static function() use ($before,$state,$op,$key,$i) {
            position_notifications($before,$state,$op,$key,$i);
        };
    }
    $label=reply_label($state,$event,$slot);
    return match ($op) {
        'confirm'=>"Confirmed: $label.",
        'request'=>"Sub requested: $label. You remain scheduled until covered.".reply_hint($state,$phone,$key,$i,$id),
        'withdraw'=>"Request withdrawn. You are scheduled: $label.",
        default=>"You are scheduled: $label.".reply_hint($state,$phone,$key,$i,$id),
    };
}

function claim_reply($sid) {
    global $wpdb;
    $table=twilio_webhook_table();
    if (!$table || !twilio_message_sid($sid)) return false;
    return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_key,stamp,kind,status) VALUES (%s,%d,'inbound','command')",'in:'.$sid,time()));
}
function receive_reply($fields,&$notify) {
    $notify=null;
    $claimed=claim_reply($fields['MessageSid']);
    if ($claimed===false) throw new \RuntimeException('Receipt storage unavailable.');
    if (!$claimed || transmission_paused()) return '';
    $phone=$fields['From'];
    $body=trim($fields['Body']);
    // Leave provider-managed keywords and Advanced Opt-Out replies to Twilio.
    if (!empty($fields['OptOutType']) || preg_match('/^(STOP|STOPALL|CANCEL|END|QUIT|UNSUBSCRIBE|REVOKE|OPTOUT|START|UNSTOP|HELP|INFO)$/iD',$body)) return '';
    if (!code_limit('replies:'.$phone,30,10*MINUTE_IN_SECONDS)) return '';
    $text=reply_command($phone,$body,$notify);
    $verb=strtoupper(strtok($body," \r\n\t")?:'');
    if (!in_array($verb,['SUB','KEEP','YES','CONFIRM','SCHEDULE','OPEN'],true)) $verb='OTHER';
    log_delivery('Inbound',$phone,'reply_'.$verb,'Received');
    return $text?'Serviam: '.$text:'';
}

function scheduling_response($fields) {
    try { $text=receive_reply($fields,$notify); }
    catch (\Throwable $e) { return new \WP_Error('serviam_sms_retry','Reply processing unavailable.',['status'=>503]); }
    if ($notify) {
        add_action('shutdown',static function() use ($notify,$fields) {
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { $notify(); }
            catch (\Throwable $e) { log_delivery('Inbound',$fields['From'],'reply_notifications','Failed','Check the schedule and outreach log.'); }
        },1);
    }
    $xml=$text===''?'<Response/>':'<Response><Message>'.htmlspecialchars($text,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</Message></Response>';
    return new \WP_REST_Response($xml,200);
}
