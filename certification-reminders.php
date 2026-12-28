<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const CERT_SENT='serviam_cert_sent';

function certification_reminder_fields($state) {
    $config=$state['cert_reminders']??['days'=>[30,7]];
    echo '<section><h2>Certification expiration reminders</h2>';
    form('cert_reminders');
    echo '<label><input type="checkbox" name="enabled" '.checked(!empty($config['enabled']),true,false).'> Email ministers, their ministry leaders and the administrator</label>';
    echo '<p>Choose up to three days before expiration (1–365). Leave unused boxes blank. Includes tracked and required certifications. Serviam checks hourly and sends only the most recent due reminder if a check was missed.</p><div class="line">';
    for ($i=0;$i<3;$i++) echo '<label>Days before expiration<input type="number" min="1" max="365" name="lead_'.$i.'" value="'.esc_attr($config['days'][$i]??'').'"></label>';
    echo '</div><p>Edit the emails in Messages → Certifications. The selected notification administrator receives alerts, or the site administration address if none is selected.</p>';
    finish('Save certification reminders',true);
    echo '</section>';
}

function save_cert_reminders(&$state) {
    $enabled=isset($_POST['enabled']);
    $days=[];
    for ($i=0;$i<3;$i++) {
        $value=field('lead_'.$i,false);
        if ($value==='') continue;
        require_valid(ctype_digit($value) && (int)$value>=1 && (int)$value<=365 && !in_array((int)$value,$days,true),'Enter distinct reminder days from 1 to 365.');
        $days[]=(int)$value;
    }
    require_valid(!$enabled || $days,'Choose at least one reminder day.');
    rsort($days);
    $state['cert_reminders']=compact('enabled','days');
    return 'Certification reminder settings saved.';
}

function certification_notices($state,$today) {
    $admin=strtolower((string)(administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'))));
    $start=day($today);
    foreach ($state['people'] as $id=>$p) {
        if (!$p['active']) continue;
        foreach ($p['certifications']??[] as $key=>$record) {
            $rule=$state['requirements'][$key]??null;
            if (!$rule || $rule['mode']==='archived' || !$record['until'] || credential_status($rule,$record,$today)!=='Current') continue;
            $roles=array_intersect($rule['roles'],$p['roles']);
            if (!$roles) continue;
            $end=day($record['until']);
            $remaining=$start->diff($end)->days;
            $due=array_filter($state['cert_reminders']['days'],fn($n)=>$n>=$remaining);
            if (!$due) continue;
            $lead=min($due);
            $targets=[];
            foreach ($roles as $role) foreach (gap_leaders($state,$role) as $address) $targets[$address][$role]=$state['roles'][$role];
            $all=array_intersect_key($state['roles'],array_flip($roles));
            if ($admin) $targets[$admin]=$all;
            $minister=strtolower((string)is_email($p['email']));
            if ($minister) $targets[$minister]=$all;
            foreach ($targets as $address=>$names) {
                $hash=hash('sha256',serialize([$id,$key,$record['until'],$lead,$address]));
                $values=['name'=>$p['name'],'certification'=>$rule['name'],'expiration'=>$end->format('F j, Y'),
                    'days_left'=>(string)$remaining,'ministry'=>implode(', ',$names)];
                if ($minister===$address) $values['renewal_link']=renewal_link(renewal_target($id,$key));
                yield $hash=>[$address,$minister===$address?'cert_minister':'cert_staff',$values,$record['until'],$id,$roles];
            }
        }
    }
}

const CERT_LAST_MAIL='serviam_cert_last_mail';

function certification_mail_label($entry) {
    return $entry?'Last emailed · '.wp_date('M j, Y · g:i a T',$entry['time']).' · '.$entry['source']:'No email recorded';
}

// Keep the latest accepted reminder per ministry and profile, including shared inboxes.
function record_certification_mail($id,$roles,$source) {
    global $wpdb;
    $lock='sv_cert_history_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))) return 'Email accepted · History unavailable';
    try {
        wp_cache_delete(CERT_LAST_MAIL,'options');
        $history=get_option(CERT_LAST_MAIL,[]);
        $entry=['time'=>time(),'source'=>$source];
        foreach ($roles as $role) $history[$role][$id]=$entry;
        if (!update_option(CERT_LAST_MAIL,$history,false) && get_option(CERT_LAST_MAIL)!==$history) return 'Email accepted · History unavailable';
        return certification_mail_label($entry);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function certification_batch($state,$role,$token='',$only=null) {
    require_valid(management_allowed($state,'cert_batch') && isset($state['roles'][$role]),'You need parish-wide ministry, minister and messaging access.');
    $today=current_time('Y-m-d');
    $soon=day($today)->modify('+30 days')->format('Y-m-d');
    $rules=array_filter($state['requirements']??[],fn($rule)=>$rule['mode']==='required' && in_array($role,$rule['roles'],true));
    $people=$state['people'];
    uasort($people,__NAMESPACE__.'\compare_ministers');
    if ($only!==null) require_valid(is_int($only) && $only>0 && !empty($people[$only]['active']) && in_array($role,$people[$only]['roles'],true),'This minister is no longer in this ministry.');
    $queue=$missing=[];
    $pending=0;
    $template=message_template($state,'cert_batch');
    validate_message($state,'cert_batch',$template);
    foreach ($people as $id=>$person) {
        if (($only!==null && $id!==$only) || !$person['active'] || !in_array($role,$person['roles'],true)) continue;
        $lines=[];
        foreach ($rules as $key=>$rule) {
            $record=$person['certifications'][$key]??[];
            $status=credential_status($rule,$record,$today);
            $date=$record['until']??'';
            if ($status==='Current' && $date && $date<=$soon) $status='Expiring soon';
            if (!in_array($status,['Missing','Expiration needed','Expired','Expiring soon'],true)) continue;
            if (isset($state['renewals'][$id][$key])) { $pending++; continue; }
            $url=renewal_link(renewal_target($id,$key));
            $lines[]='<li>'.esc_html($rule['name'].' · '.$status.($date?' · '.$date:'')).' — <a href="'.esc_url($url).'">Upload certificate</a></li>';
        }
        if (!$lines) continue;
        $address=$person['email']??'';
        $name=$person['name'];
        if (!is_email($address)) { $missing[]=$name; continue; }
        $values=['name'=>$name,'ministry'=>$state['roles'][$role]];
        [$subject,$text]=render_message($state,'cert_batch',$values,$template);
        $body=str_replace('[certification_list]','<ul>'.implode('',$lines).'</ul>',nl2br(esc_html($text)));
        $queue[]=compact('id','name','address','subject','body');
    }
    $count=count($queue);
    $binding=hash_hmac('sha256',serialize([management_nonce(),get_current_user_id(),wp_get_session_token(),$role,$only,$queue]),wp_salt('nonce'));
    if ($token==='') {
        $paused=transmission_paused();
        $report='<p>'.esc_html($state['roles'][$role]).' · '.$count.' individual emails · '.$pending.' pending certificates skipped</p>';
        if ($paused) $report.='<p>Outgoing messages are paused.</p>';
        if ($missing) $report.='<p>Skipped without a valid email · '.esc_html(implode(', ',$missing)).'</p>';
        if (!$count) $report.='<p>No ministers to email.</p>';
        $report.='<div style="max-height:48vh;overflow:auto">';
        foreach ($queue as $item) {
            $report.='<details'.($only!==null?' open':'').'><summary>'.esc_html($item['name'].' · '.$item['address']).'</summary><p><strong>'.esc_html($item['subject']).'</strong></p>'.$item['body'].'</details>';
        }
        $report.='</div>';
        if ($count && !$paused) {
            $token=bin2hex(random_bytes(24));
            require_valid(set_transient('sv_cert_batch_'.$token,$binding,10*MINUTE_IN_SECONDS),'Preview unavailable. Please retry.');
        }
        return compact('report','count','token');
    }
    require_valid(!transmission_paused(),'Outgoing messages are paused.');
    $key='sv_cert_batch_'.$token;
    require_valid($count && preg_match('/^[a-f0-9]{48}$/D',$token) && hash_equals($binding,(string)get_transient($key)) && delete_transient($key),
        'Preview expired, already sent or recipients changed. Preview again.');
    $updates=[];
    $sent=$failed=0;
    foreach ($queue as $item) {
        if (transmission_paused()) break;
        if (send_email('cert_batch',$item['address'],$item['subject'],$item['body'],['Content-Type: text/html; charset=UTF-8'])) {
            $sent++;
            $updates[$item['id']]=record_certification_mail($item['id'],[$role],$only===null?'Bulk follow-up':'Individual follow-up');
            administrator_copy('cert_batch',$item['address'],$item['subject'],$item['body'],true);
        } else $failed++;
    }
    $remaining=$count-$sent-$failed;
    $message="$sent accepted by WordPress · $failed failed · $remaining unsent. See the email delivery log.";
    activity_record('messages','Certification follow-up',$state['roles'][$role].' · '.$message);
    return compact('message','updates');
}

function send_certification_reminders() {
    global $wpdb;
    if (communications_paused()) return;
    $lock='sv_certs_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return;
    try {
        $today=current_time('Y-m-d');
        $history=get_option(CERT_SENT,[]);
        $sent=array_filter($history,fn($until)=>$until>=$today);
        if ($sent!==$history) update_option(CERT_SENT,$sent,false);
        if (!tick_may_run('certifications')) return;
        [$state]=read_state();
        if (empty($state['cert_reminders']['enabled'])) return;
        foreach (certification_notices($state,$today) as $hash=>[$address,$template,$values,$until,$personId,$roles]) {
            if (isset($sent[$hash])) continue;
            if (transmission_paused()) break;
            [$subject,$body]=render_message($state,$template,$values);
            $sent[$hash]=$until;
            if (!update_option(CERT_SENT,$sent,false)) break;
            // The administrator has a dedicated notice. Avoid extra automatic copies.
            $headers=[];
            if ($template==='cert_minister') {
                $body=renewal_email_html($body,$values['renewal_link'],'Upload renewed certificate');
                $headers=['Content-Type: text/html; charset=UTF-8'];
            }
            if (!send_email($template,$address,$subject,$body,$headers)) {
                unset($sent[$hash]);
                update_option(CERT_SENT,$sent,false);
            } elseif ($template==='cert_minister') {
                record_certification_mail($personId,$roles,'Automatic reminder');
            }
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
add_action('parish_reminder_tick',__NAMESPACE__.'\send_certification_reminders',24);
