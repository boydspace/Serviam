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

function reminder_choice($p) {
    if (!wants_notice($p,'reminders')) return 'off';
    return !empty($p['phone']) && ($p['sms_opt_in']??'')===$p['phone']?'sms':'email';
}

function can_choose_sms($state,$p) {
    return !empty($state['reminders']) && !empty($state['sms_reminders']) && !empty($p['phone']) &&
        normalized_phone($p['phone']) && sms_enabled();
}

function save_notice_preferences(&$state,$id) {
    require_valid(in_array($id,notice_profiles($state),true),'Choose your own minister profile.');
    $channel=field('notice_channel');
    $p=&$state['people'][$id];
    $previous=$p['sms_opt_in']??'';
    require_valid($channel==='sms' || empty($_POST['sms_consent']),'Select Text me for assignment reminders or leave text consent unchecked.');
    require_valid(in_array($channel,['email','sms','off'],true),'Choose a reminder option.');
    $selected=$_POST['notice_types']??[];
    require_valid(is_array($selected) && !array_diff(array_keys($selected),array_keys(NOTICE_TYPES)));
    if ($channel==='sms') {
        require_valid(can_choose_sms($state,$p) || reminder_choice($p)==='sms','Text reminders are unavailable.');
        if (reminder_choice($p)!=='sms') {
            require_valid(($_POST['sms_consent']??'')==='1','Check the text consent box or select Email or Off.');
            require_valid(field('sms_number',false)===$p['phone'],'The mobile number changed. Refresh and confirm your choice.');
        }
        $p['sms_opt_in']=$p['phone'];
    } else unset($p['sms_opt_in']);
    record_sms_choice($p,$previous,'portal');
    $muted=array_diff(array_keys(NOTICE_TYPES),array_keys($selected));
    if ($channel==='off') $muted[]='reminders';
    $p['muted_notices']=array_values($muted);
}

function notice_preferences($state,$preview) {
    $ids=$preview?[$GLOBALS['serviam_account']['preview_person']??0]:notice_profiles($state);
    foreach ($ids as $id) {
        $p=$state['people'][$id]??null;
        if (!$p) continue;
        echo '<section class="uk-card uk-card-default uk-card-body"><h3>Notification preferences</h3><p><strong>'.esc_html($p['name']).'</strong> · These choices apply across all ministries.</p>';
        if (!$preview) portal_form('notice_preferences',$id);
        $channel=reminder_choice($p);
        $channels=['email'=>'Email','off'=>'Off'];
        if (can_choose_sms($state,$p) || $channel==='sms') $channels['sms']='Text me at '.display_phone($p['phone']).' (email fallback)';
        if ($preview) echo '<p>Assignment reminders · '.esc_html($channels[$channel]).'</p>';
        else {
            echo '<label>Assignment reminders';
            dropdown('notice_channel',$channels,$channel);
            echo '</label>';
        }
        if (empty($state['reminders'])) echo '<p>Assignment reminders are off parish-wide.</p>';
        elseif (isset($channels['sms'])) {
            if ($channel!=='sms' && !$preview) {
                hidden('sms_number',$p['phone']);
                echo '<small>To enroll, select Text me above and check the box below.</small>';
            }
            echo sms_disclosure($state,$preview?'example':($channel==='sms'?'active':'new'));
            echo '<p>Use Email or Off to stop text reminders. Email is used for email-only reminders or if texting fails.</p>';
        }
        else echo '<p>Text reminders require a mobile number and parish texting setup.</p>';
        if (empty($p['email'])) echo '<p>No email address on file. Add one to receive email.</p>';
        echo '<h4>Email notifications</h4>';
        foreach (NOTICE_TYPES as $key=>$label) {
            $on=wants_notice($p,$key);
            if ($preview) echo '<p>'.esc_html($label).' · '.($on?'On':'Off').'</p>';
            else echo '<label style="display:block;margin:12px 0"><input type="checkbox" name="notice_types['.$key.']" value="1" '.checked($on,true,false).'> '.esc_html($label).'</label>';
        }
        echo '<p>Opening and substitute choices include follow-ups and consolidated invitations. You can still volunteer in the portal. Sign-in, security, certification and other administrative notices are unaffected.</p>';
        if (!$preview) finish('Save notification preferences',true);
        echo '</section>';
    }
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
function send_email($kind,$to,$subject,$body,$headers=[],$retry=null) {
    if (transmission_paused()) {
        log_delivery('Email',$to,$kind,'Paused');
        return false;
    }
    try {
        $result=wp_mail($to,$subject,$body,$headers);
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
        require_valid(!empty($p['active']) && wants_notice($p,'groups') && !strcasecmp($p['email'],$row->recipient) && (!$role || in_array($role,$p['roles'],true)),'Recipient changed. Compose a new message.');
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
    echo '<section><h2>Delivery log</h2><p>Last 30 days, newest first. Accepted means WordPress or Twilio accepted the message. It does not confirm receipt. Times use the WordPress timezone.</p>';
    echo '<p>Failed group emails can be retried for 24 hours using an encrypted draft. For credentials, request a fresh code or resend a welcome from Portal accounts.</p>';
    echo '<form method="get" class="line">';
    parse_str((string)wp_parse_url($base,PHP_URL_QUERY),$params);
    foreach ($params as $key=>$value) hidden($key,$value);
    foreach (['channel'=>['Email','Text'],'status'=>['Accepted','Failed','Paused']] as $key=>$options) {
        $value=sanitize_text_field(wp_unslash($_GET[$key]??''));
        echo '<label>'.ucfirst($key);
        dropdown($key,[''=>'All']+array_combine($options,$options),$value);
        echo '</label>';
        if (in_array($value,$options,true)) {
            $filters[$key]=$value;
            $sql.=$wpdb->prepare(" AND $key=%s",$value);
        }
    }
    $term=sanitize_text_field(wp_unslash($_GET['recipient']??''));
    if ($term!=='') {
        $filters['recipient']=$term;
        $sql.=$wpdb->prepare(' AND recipient LIKE %s','%'.$wpdb->esc_like($term).'%');
    }
    input('Recipient','recipient',$term);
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
    $counts=['Accepted'=>0,'Failed'=>0,'Paused'=>0];
    foreach ($wpdb->get_results("SELECT status,COUNT(*) AS total FROM $table $sql GROUP BY status") as $group) $counts[$group->status]=(int)$group->total;
    if ($wpdb->last_error || !is_array($rows)) {
        echo '<p role="alert">Could not read the delivery log. Check database permissions.</p></section>';
        return;
    }
    echo '<p><strong>'.array_sum($counts).' matching messages</strong> · '.$counts['Accepted'].' accepted · '.$counts['Failed'].' failed · '.$counts['Paused'].' paused</p>';
    $catalog=message_catalog($state);
    echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr><th>When</th><th>Recipient</th><th>Message</th><th>Status</th><th>Details</th></tr></thead><tbody>';
    foreach (array_slice($rows,0,25) as $row) {
        $label=$catalog[$row->kind][1]??ucfirst(str_replace('_',' ',$row->kind));
        if (str_starts_with($row->kind,'reminder_')) $label='Reminder · '.$label;
        echo '<tr><td>'.esc_html(diagnostic_time($row->stamp)).'</td><td>'.esc_html($row->recipient).'</td><td>'.esc_html($row->channel.' · '.$label).'</td><td><strong>'.esc_html($row->status).'</strong></td><td>'.esc_html($row->detail);
        if ($row->kind==='announcement' && $row->status==='Failed' && !communications_paused() && get_transient('serviam_retry_'.$row->id)) {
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
