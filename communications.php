<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const PAUSE_OPTION='serviam_pause_outgoing';

const NOTICE_TYPES=[
    'changes'=>'Assignment changes, releases and new assignments',
    'signup'=>'Volunteer openings and rotation invitations',
    'cover'=>'Requests for substitutes',
    'groups'=>'Parish and ministry group messages'
];

function wants_notice($person,$type) {
    return !in_array($type,$person['muted_notices']??[],true);
}

function notice_profiles($state) {
    $account=$GLOBALS['serviam_account']??[];
    if (empty($account['active']) || !empty($account['preview'])) return [];
    // Managing another adult's calendar does not grant control over their messages.
    $ids=array_intersect(portal_profile_ids(),$account['holders']??$account['people']??[]);
    return array_filter($ids,fn($id)=>!empty($state['people'][$id]['active']));
}

const NOTICE_CHANNELS=['email'=>'Email','sms'=>'Text','both'=>'Email and text','off'=>'Off'];

function reminder_choice($p) {
    if (!wants_notice($p,'reminders')) return 'off';
    if (empty($p['phone']) || ($p['sms_opt_in']??'')!==$p['phone']) return 'email';
    return ($p['notice_modes']['reminders']??'')==='both'?'both':'sms';
}

function notice_choice($p,$type) {
    if ($type==='reminders') return reminder_choice($p);
    if (!wants_notice($p,$type)) return 'off';
    $mode=$p['notice_modes'][$type]??'email';
    if (in_array($mode,['sms','both'],true) && (empty($p['phone']) || ($p['notice_phone']??'')!==$p['phone'])) return $mode==='both'?'email':'off';
    return $mode;
}

function notice_targets($state,$p,$type) {
    $mode=notice_choice($p,$type);
    $targets=[];
    $email=strtolower(trim($p['email']??''));
    if (in_array($mode,['email','both'],true) && is_email($email)) $targets[]=$email;
    if (in_array($mode,['sms','both'],true) && !empty($state['sms_notifications']) && sms_enabled()
        && !empty($p['phone']) && normalized_phone($p['phone'])===$p['phone']) $targets[]=$p['phone'];
    return $targets;
}

function can_choose_sms($state,$p,$type='reminders') {
    $allowed=$type==='reminders'?(!empty($state['reminders']) && !empty($state['sms_reminders'])):!empty($state['sms_notifications']);
    return $allowed && !empty($p['phone']) && normalized_phone($p['phone'])===$p['phone'] && sms_enabled() && !twilio_number_blocked($p['phone']);
}

function clear_notice_number(&$p,$source) {
    foreach (NOTICE_TYPES as $type=>$_) {
        $mode=$p['notice_modes'][$type]??'email';
        if (!in_array($mode,['sms','both'],true)) continue;
        $p['sms_history'][]=['at'=>time(),'phone'=>$p['notice_phone']??'','enabled'=>false,'source'=>$source,'version'=>'notifications-v1-'.$type];
        $p['notice_modes'][$type]=$mode==='both'?'email':'off';
        if ($mode==='sms') $p['muted_notices'][]=$type;
    }
    unset($p['notice_phone'],$p['notice_modes']['reminders']);
}

function save_notice_preferences(&$state,$id) {
    require_valid(in_array($id,notice_profiles($state),true),'Choose your own minister profile.');
    $p=$state['people'][$id];
    $modes=$_POST['notice_modes']??null;
    if ($modes===null) {
        // Forms opened before the upgrade used email checkboxes.
        require_valid(empty($p['notice_modes']),'Refresh the page to change notification preferences.');
        $selected=$_POST['notice_types']??[];
        require_valid(is_array($selected) && !array_diff(array_keys($selected),array_keys(NOTICE_TYPES)));
        $modes=['reminders'=>field('notice_channel')];
        foreach (NOTICE_TYPES as $type=>$_) $modes[$type]=isset($selected[$type])?'email':'off';
    }
    apply_notice_modes($state,$id,$modes,field('sms_number',false),($_POST['sms_consent']??'')==='1',($_POST['notice_consent']??'')==='1','portal');
}

function apply_notice_modes(&$state,$id,$modes,$number,$reminders,$notifications,$source) {
    $p=$state['people'][$id];
    $types=['reminders'=>'Assignment reminders']+NOTICE_TYPES;
    require_valid(is_array($modes) && count($modes)===count($types));
    $p['muted_notices']=[];
    $previous=$p['sms_opt_in']??'';
    $extra=false;
    foreach ($types as $type=>$label) {
        $mode=$modes[$type]??null;
        require_valid(is_string($mode) && isset(NOTICE_CHANNELS[$mode]),'Choose a delivery option for each notification.');
        $text=in_array($mode,['sms','both'],true);
        $had=in_array(notice_choice($state['people'][$id],$type),['sms','both'],true);
        if ($text && !$had) {
            require_valid(can_choose_sms($state,$p,$type),'Text messaging is unavailable for this selection.');
            require_valid($number===$p['phone'],'Your mobile number changed. Refresh and confirm again.');
            require_valid($type==='reminders'?$reminders:$notifications,'Confirm text consent for '.$label.' or choose Email or Off.');
        }
        if ($mode==='off') $p['muted_notices'][]=$type;
        if ($type==='reminders') {
            if ($text) $p['sms_opt_in']=$p['phone'];
            else unset($p['sms_opt_in']);
            record_sms_choice($p,$previous,$source);
        } else {
            $extra=$extra || $text;
            if ($had!==$text) $p['sms_history'][]=['at'=>time(),'phone'=>$p['phone'],'enabled'=>$text,'source'=>$source,'version'=>'notifications-v1-'.$type];
        }
    }
    if ($extra) $p['notice_phone']=$p['phone'];
    else unset($p['notice_phone']);
    $p['notice_modes']=$modes;
    $state['people'][$id]=$p;
}

function notice_preferences($state,$preview) {
    $ids=$preview?[$GLOBALS['serviam_account']['preview_person']??0]:notice_profiles($state);
    foreach ($ids as $id) {
        $p=$state['people'][$id]??null;
        if (!$p) continue;
        echo '<section class="uk-card uk-card-default uk-card-body"><h3>Notification preferences</h3><p><strong>'.esc_html($p['name']).'</strong> · These choices apply across all ministries.</p>';
        if (!$preview) {
            portal_form('notice_preferences',$id);
            hidden('sms_number',$p['phone']??'');
        }
        $newConsent=false;
        foreach (['reminders'=>'Assignment reminders']+NOTICE_TYPES as $type=>$label) {
            $mode=notice_choice($p,$type);
            $available=can_choose_sms($state,$p,$type);
            $enrolled=in_array($mode,['sms','both'],true);
            if ($type!=='reminders' && $available && !$enrolled) $newConsent=true;
            if ($preview) echo '<p>'.esc_html($label).' · '.esc_html(NOTICE_CHANNELS[$mode]).'</p>';
            else {
                echo '<label>'.esc_html($label).'<select name="notice_modes['.$type.']">';
                foreach (NOTICE_CHANNELS as $key=>$title) {
                    $disabled=!$available && $key!==$mode && in_array($key,['sms','both'],true);
                    echo '<option value="'.$key.'" '.selected($mode,$key,false).($disabled?' disabled':'').'>'.esc_html($title).'</option>';
                }
                echo '</select></label>';
            }
        }
        if (empty($p['email'])) echo '<p>Add an email address to receive email.</p>';
        if (empty($state['reminders'])) echo '<p>Assignment reminders are off parish-wide.</p>';
        echo '<p>Text options require a mobile number, parish texting setup and no active Twilio opt-out. After STOP, text START to the parish texting number before giving fresh consent here. Email-only reminders skip Text-only recipients. Sign-in codes, security, certification and administrative notices are separate.</p>';
        if (!empty($p['phone'])) echo '<p>Mobile number · '.esc_html(display_phone($p['phone'])).'</p>';
        if (can_choose_sms($state,$p) && !in_array(reminder_choice($p),['sms','both'],true)) echo sms_disclosure($state,$preview?'example':'new');
        if ($newConsent) echo sms_disclosure($state,$preview?'example':'new',true);
        if (replies_enabled()) {
            echo '<h4>Scheduling by text</h4>';
            if (reply_person($state,$p['phone']??'')!==$id) echo '<p>Use the portal for scheduling. Text commands need a unique mobile number matching a personal sign-in.</p>';
            else echo '<p>Choose texts for reminders or changes to manage assignments, openings to volunteer, or substitute requests to cover. Only your own profile is available by text.</p>'.reply_instructions();
        }
        if (!$preview) finish('Save notification preferences',true);
        echo '</section>';
    }
}

function preferences_url() {
    return add_query_arg(['sv_page'=>'login','sv_preferences'=>'1'],volunteer_url()).'#sv-notification-preferences';
}

const TEXT_INVITE_HISTORY='serviam_text_invite_history';

function previous_invitation_addresses() {
    global $wpdb;
    $table=delivery_table();
    $dates=[];
    if ($table) foreach ($wpdb->get_results("SELECT recipient, MAX(stamp) AS stamp FROM $table WHERE kind='text_opt_in_invitation' AND status='Accepted' AND channel='Email' GROUP BY recipient") as $row) {
        $dates[strtolower($row->recipient)]=(int)$row->stamp;
    }
    return $dates;
}

function record_text_invitations($updates) {
    global $wpdb;
    if (!$updates) return true;
    $lock='sv_invites_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))) return false;
    try {
        wp_cache_delete(TEXT_INVITE_HISTORY,'options');
        $history=get_option(TEXT_INVITE_HISTORY,[]);
        foreach ($updates as $id=>$stamp) $history[$id]=max($stamp,$history[$id]??0);
        return update_option(TEXT_INVITE_HISTORY,$history,false) || get_option(TEXT_INVITE_HISTORY)===$history;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function text_invitation_audience($state,$only=null) {
    $holders=$addresses=[];
    foreach ($state['accounts']??[] as $account) {
        if (empty($account['active'])) continue;
        foreach ($account['holders']??$account['people']??[] as $id) $holders[$id]=true;
    }
    foreach ($state['people'] as $id=>$p) {
        if (($only!==null && $only!==$id) || empty($p['active']) || !isset($holders[$id])) continue;
        $email=strtolower(trim($p['email']??''));
        if (!is_email($email) || !in_array(notice_choice($p,'groups'),['email','both'],true)) continue;
        foreach (DIRECTORY_NOTICES as $type=>$_) {
            if (in_array(notice_choice($p,$type),['sms','both'],true)) continue 2;
        }
        $addresses[$email][$id]=$p['name'];
    }
    ksort($addresses);
    return $addresses;
}

function text_invitation_request($state) {
    require_valid(management_allowed($state,'invite_texts'),'Access denied.');
    require_valid(!transmission_paused(),'Sending is paused. Check Safe Mode and communication settings.');
    require_valid(sms_enabled() && (!empty($state['sms_notifications']) || (!empty($state['reminders']) && !empty($state['sms_reminders']))),
        'Configure Twilio and enable text notifications or reminders in Settings before inviting ministers.');
    $only=null;
    if (isset($_POST['invite_person'])) {
        $id=field('invite_person');
        require_valid(ctype_digit($id) && (int)$id>0,'Choose a minister.');
        $only=(int)$id;
    }
    $addresses=text_invitation_audience($state,$only);
    require_valid($addresses,'No eligible ministers. Invitations require an active portal login, group email permission, a valid email address and no current text opt-ins.');
    $count=count($addresses);
    $parish=($state['parish_name']??'')?:'Serviam';
    $subject=$parish.' · Would you like ministry text notifications?';
    $body="You can choose which ministry notifications you receive by text from $parish.\n\nOpen your notification preferences and sign in if prompted:\n".preferences_url().
        "\n\nFind your name, choose Text or Email and text for the categories you want, check the applicable consent boxes and select Save notification preferences. If needed, add your mobile number under Account first.\n\nSigning up is optional. Opening the link does not enroll you. If you prefer your current settings, no action is needed.\n\nThank you for serving!\n$parish";
    $action=management_nonce('invite_texts_'.hash('sha256',serialize([$only,$addresses,$subject,$body])));
    $token=field('confirmation',false);
    if (!$token) {
        $report=$only!==null?'<p>Send one invitation to <strong>'.esc_html($state['people'][$only]['name']).'</strong> at '.esc_html(array_key_first($addresses)).'. Anyone sharing this inbox can read it.</p>':'<p>Parish-wide, regardless of directory filters. Only active ministers with portal access, group email enabled and no text opt-ins are included. Shared addresses receive one email.</p><details><summary>Review recipients · '.$count.' addresses</summary>';
        if ($only===null) {
            foreach ($addresses as $address=>$names) $report.='<p>'.esc_html(implode(', ',$names).' · '.$address).'</p>';
            $report.='</details>';
        }
        $report.='<h3>'.esc_html($subject).'</h3><p>'.nl2br(esc_html($body)).'</p>';
        $token=wp_generate_password(32,false);
        set_transient('sv_text_invite_'.$token,wp_create_nonce($action),10*MINUTE_IN_SECONDS);
        return compact('count','report','token');
    }
    $key='sv_text_invite_'.$token;
    require_valid(preg_match('/^[a-zA-Z0-9]{32}$/D',$token) && wp_verify_nonce(get_transient($key),$action) && delete_transient($key),
        'Preview expired, already used or recipients changed. Review the list again.');
    $sent=$failed=0;
    $updates=[];
    foreach ($addresses as $email=>$names) {
        if (transmission_paused()) break;
        if (send_email($only===null?'text_opt_in_batch':'text_opt_in_individual',$email,$subject,$body)) {
            $sent++;
            foreach ($names as $person=>$name) $updates[$person]=time();
        }
        else $failed++;
    }
    $message="$sent of $count emails accepted by WordPress. $failed failed. ".($count-$sent-$failed).' unsent. See the delivery log for details.';
    if (!record_text_invitations($updates)) $message.=' Invitation history could not be saved.';
    activity_record('messages','Text opt-in invitations',$message,false,$state);
    return compact('message');
}

function communications_paused() {
    return safe_mode() || (bool)get_option(PAUSE_OPTION,false);
}

// Long-running batches must see a pause saved by another request, even with a local option cache.
function transmission_paused() {
    if (safe_mode()) return true;
    global $wpdb;
    $value=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s",PAUSE_OPTION));
    return $wpdb->last_error!=='' || (bool)$value;
}

function delivery_table() {
    global $wpdb;
    $table=$wpdb->prefix.'serviam_deliveries';
    if (!get_option('serviam_delivery_schema')) {
        $previous=$wpdb->suppress_errors();
        $created=$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            stamp bigint unsigned NOT NULL, channel varchar(8) NOT NULL,
            recipient varchar(320) NOT NULL, kind varchar(100) NOT NULL,
            status varchar(16) NOT NULL, detail varchar(250) NOT NULL,
            KEY stamp (stamp), KEY status (status)
        ) ".$wpdb->get_charset_collate());
        $wpdb->suppress_errors($previous);
        if ($created===false) return false;
        update_option('serviam_delivery_schema',1,false);
    }
    return $table;
}

add_action('parish_reminder_tick',function(){
    global $wpdb;
    if (get_option('serviam_delivery_schema') && ($table=delivery_table())) {
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE stamp < %d",time()-30*DAY_IN_SECONDS));
    }
},40);

function log_delivery($channel,$recipient,$kind,$status,$detail='') {
    global $wpdb;
    $table=delivery_table();
    if (!$table) return 0;
    $stamp=time();
    $previous=$wpdb->suppress_errors();
    $ok=$wpdb->insert($table,compact('stamp','channel','recipient','kind','status','detail'));
    $wpdb->suppress_errors($previous);
    if (!$ok) update_option('serviam_log_error',time(),false);
    return $ok?(int)$wpdb->insert_id:0;
}

// Never capture message bodies, subjects, credentials or provider exception text in the log.
function send_email($kind,$to,$subject,$body,$headers=[],$retry=null,$design=null) {
    if (transmission_paused()) {
        log_delivery('Email',$to,$kind,'Paused');
        return false;
    }
    try {
        $result=email_dispatch($to,$subject,$body,$headers,$design);
        $sent=!is_wp_error($result) && (bool)$result;
    }
    catch (\Throwable $error) { $sent=false; }
    $row=log_delivery('Email',$to,$kind,$sent?'Accepted':'Failed',$sent?'':'WordPress did not accept this email. Check mail settings.');
    if (!$sent && $row && $retry && function_exists('openssl_encrypt')) {
        // Only retain failed group drafts, without rendered personal details or sign-up links.
        $iv=random_bytes(12);
        $cipher=openssl_encrypt(wp_json_encode($retry),'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$iv,$tag,$row.'|'.$to);
        if ($cipher!==false) set_transient('serviam_retry_'.$row,base64_encode($iv.$tag.$cipher),DAY_IN_SECONDS);
    }
    return (bool)$sent;
}

function retry_announcement($state,$id) {
    global $wpdb;
    require_valid(current_user_can('manage_options') && !communications_paused(),'Resume sending before retrying.');
    $table=delivery_table();
    require_valid($table,'Delivery log unavailable.');
    $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d AND status='Failed' AND kind='announcement'",$id));
    $key='serviam_retry_'.$id;
    $raw=base64_decode((string)get_transient($key),true);
    require_valid($row && strlen($raw)>28 && $row->stamp>time()-DAY_IN_SECONDS && function_exists('openssl_decrypt'),'This retry has expired.');
    $json=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$id.'|'.$row->recipient);
    $data=json_decode((string)$json,true);
    require_valid(!empty($data['people']) && !empty($data['draft']),'Draft unavailable.');
    ['people'=>$people,'draft'=>$draft,'role'=>$role,'scope'=>$scope]=$data;
    foreach ($people as $person) {
        $p=$state['people'][$person]??[];
        require_valid(!empty($p['active']) && in_array(strtolower($row->recipient),notice_targets($state,$p,'groups'),true) && (!$role || in_array($role,$p['roles'],true)),'Recipient changed. Compose a new message.');
    }
    require_valid($wpdb->query($wpdb->prepare("UPDATE $table SET detail='Retry requested' WHERE id=%d AND detail!='Retry requested'",$id))===1,'Already retried.');
    delete_transient($key);
    $ok=deliver_message($state,'announcement',$row->recipient,[],$draft,people:$people,busy:workload($state)[0],role:$role,scope:$scope);
    return $ok?'Retry accepted by WordPress.':'Retry unsuccessful. See the latest entry.';
}

function communication_control() {
    if (!current_user_can('manage_options')) return;
    $paused=(bool)get_option(PAUSE_OPTION,false);
    if (safe_mode()) echo '<p>Safe Mode blocks delivery. The switch below applies after launch.</p>';
    echo '<section id="communications"><h2>Serviam email &amp; texts · '.(safe_mode()?($paused?'Paused after launch':'Enabled after launch'):($paused?'Paused':'Sending enabled')).'</h2>';
    [$level,$routing]=mail_route_check(mail_route());
    echo '<p><strong>Email routing</strong> · '.esc_html($routing).' <a href="'.esc_url(add_query_arg('template','login_email',url('messages'))).'">Prepare test email</a></p>';
    echo '<p>Review email content logging in your mail plugin. Welcome emails and sign-in codes are private.</p>';
    echo '<p>Pausing stops all Serviam email and texts on this site, including tests, welcome messages, password resets and sign-in codes. Password sign-in still works. Other plugins are unaffected.</p>';
    echo '<p>Ordinary messages skipped during a pause are not replayed. After resuming, scheduled checks can send due reminders and pending coverage requests. Review those before resuming.</p>';
    form('communications',$paused?'Resume all Serviam email and text messages, including scheduled outreach?':'Pause all Serviam email and texts, including sign-in codes?');
    hidden('pause',$paused?'0':'1');
    finish($paused?'Resume sending':'Pause email & texts',true);
    echo '<p><a class="button" href="'.esc_url(add_query_arg('template','delivery',url('messages'))).'">Delivery log</a></p></section>';
}

function delivery_screen($state) {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $table=delivery_table();
    if (!$table) { echo '<p role="alert">Cannot create the delivery log. Check database permissions.</p>'; return; }
    if ($stamp=get_option('serviam_log_error')) echo '<p role="alert">Last log write failure · '.esc_html(diagnostic_time($stamp)).'</p>';
    $base=add_query_arg('template','delivery',url('messages'));
    $filters=[];
    $sql=' WHERE stamp >= '.(time()-30*DAY_IN_SECONDS);
    echo '<section><h2>Delivery log</h2><p>Last 30 days, newest first. Accepted means WordPress or Twilio accepted the message. It does not confirm receipt. Text status updates are shown when Twilio callbacks arrive. Times use the WordPress timezone.</p>';
    echo '<p>Failed group emails can be retried for 24 hours using an encrypted draft. For credentials, request a fresh code or resend a welcome from Portal accounts.</p>';
    echo '<form method="get" class="line">';
    parse_str((string)wp_parse_url($base,PHP_URL_QUERY),$params);
    foreach ($params as $key=>$value) hidden($key,$value);
    foreach (['channel'=>['Email','Text','Inbound','Push'],'status'=>['Accepted','Scheduled','Queued','Sending','Sent','Delivered','Failures','Failed','Undelivered','Canceled','Paused','Received']] as $key=>$options) {
        $value=sanitize_text_field(wp_unslash($_GET[$key]??''));
        echo '<label>'.ucfirst($key);
        dropdown($key,[''=>'All']+array_combine($options,$options),$value);
        echo '</label>';
        if (in_array($value,$options,true)) {
            $filters[$key]=$value;
            $sql.=$key==='status' && $value==='Failures'?" AND status IN ('Failed','Undelivered','Canceled')":$wpdb->prepare(" AND $key=%s",$value);
        }
    }
    $term=sanitize_text_field(wp_unslash($_GET['recipient']??''));
    if ($term!=='') {
        $filters['recipient']=$term;
        $sql.=$wpdb->prepare(' AND recipient LIKE %s','%'.$wpdb->esc_like($term).'%');
    }
    input('Recipient or sender','recipient',$term);
    foreach (['log_start'=>'From','log_end'=>'Through'] as $key=>$label) {
        $date=sanitize_text_field(wp_unslash($_GET[$key]??''));
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,wp_timezone());
        if ($day && $day->format('Y-m-d')===$date) {
            $filters[$key]=$date;
            $sql.=$key==='log_start'?' AND stamp >= '.$day->getTimestamp():' AND stamp < '.$day->modify('+1 day')->getTimestamp();
        }
        input($label,$key,$filters[$key]??'','date');
    }
    echo '<button class="button">Filter</button><a href="'.esc_url($base).'">Clear</a></form>';
    $page=max(1,min(100000,absint($_GET['log_page']??1)));
    $rows=$wpdb->get_results("SELECT * FROM $table $sql ORDER BY id DESC LIMIT 26 OFFSET ".(($page-1)*25));
    $counts=array_fill_keys(['Accepted','Scheduled','Queued','Sending','Sent','Delivered','Failed','Undelivered','Canceled','Paused','Received'],0);
    foreach ($wpdb->get_results("SELECT status,COUNT(*) AS total FROM $table $sql GROUP BY status") as $group) $counts[$group->status]=(int)$group->total;
    if ($wpdb->last_error || !is_array($rows)) {
        echo '<p role="alert">Could not read the delivery log. Check database permissions.</p></section>';
        return;
    }
    echo '<p><strong>'.array_sum($counts).' matching messages</strong> · '.$counts['Accepted'].' accepted · '.$counts['Delivered'].' delivered · '.($counts['Failed']+$counts['Undelivered']+$counts['Canceled']).' failed / undelivered / canceled · '.$counts['Paused'].' paused</p>';
    $catalog=message_catalog($state);
    echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr><th>When</th><th>Recipient</th><th>Message</th><th>Status</th><th>Details</th></tr></thead><tbody>';
    foreach (array_slice($rows,0,25) as $row) {
        $label=$catalog[$row->kind][1]??ucfirst(str_replace('_',' ',$row->kind));
        if (str_starts_with($row->kind,'reminder_')) $label='Reminder · '.$label;
        echo '<tr><td>'.esc_html(diagnostic_time($row->stamp)).'</td><td>'.esc_html($row->recipient).'</td><td>'.esc_html($row->channel.' · '.$label).'</td><td><strong>'.esc_html($row->status).'</strong></td><td>'.esc_html($row->detail);
        if ($row->channel==='Email' && $row->kind==='announcement' && $row->status==='Failed' && !communications_paused() && get_transient('serviam_retry_'.$row->id)) {
            form('retry_delivery','Retry this group email for '.$row->recipient.' only?');
            hidden('delivery_id',$row->id);
            finish('Retry email');
        }
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="5">No matching messages.</td></tr>';
    echo '</tbody></table></div>';
    foreach (['Newer'=>$page-1,'Older'=>$page+1] as $label=>$number) {
        if ($number && ($number<$page || count($rows)>25)) echo ' <a class="button" href="'.esc_url(add_query_arg($filters+['log_page'=>$number],$base)).'">'.$label.'</a>';
    }
    echo '</section>';
}
