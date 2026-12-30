<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function volunteer_digest_screen($state) {
    if (!management_allowed($state,'volunteer_digest')) return;
    $entry=message_catalog($state)['volunteer_digest'];
    $data=['values'=>example_values($state,'volunteer_digest'),'subject'=>$entry[2],'body'=>$entry[3],'sms'=>false];
    echo '<section class="msg-edit" data-message="'.esc_attr(wp_json_encode($data)).'"><h2>Consolidated volunteer invitations</h2>
        <p>Send one email per address with a sign-up link for each eligible opening. Shared addresses receive separate lists in the same email. Text subscribers receive portal links for their selected categories. Leave dates blank for all upcoming published services.</p>';
    form('volunteer_digest');
    hidden('template','volunteer_digest');
    echo '<div class="line"><label>Ministry';
    dropdown('digest_role',[0=>'All ministries']+$state['roles']);
    echo '</label>';
    input('From','digest_start','','date');
    input('Through','digest_end','','date');
    echo '</div><label><input type="checkbox" name="digest_open" value="1" checked> Open closed vacancies for sign-up when sending</label>
        <label><input type="checkbox" name="digest_subs" value="1" checked> Include substitute requests</label>
        <label>Automatic reminders for these positions ';
    dropdown('digest_days',DIGEST_INTERVALS);
    echo '</label><p>Choose a frequency to replace individual follow-ups for the positions in this invitation. Off leaves existing reminders unchanged. Serviam checks hourly and contacts only eligible volunteers while places remain open.</p>
        <p>Keep [open_positions] in the message. Edits apply to this send only. The next step shows the actual recipients and openings before you confirm.</p>';
    message_editor_fields(message_template($state,'volunteer_digest'),$entry[4],false,'Review invitations',false);
    echo '</section>';
}

// Build a prospective schedule for preview. Only commit openings with recipients on confirmation.
function volunteer_digest($state,$draft,$role,$from,$to,$open,$subs,$due=null,$days=0) {
    require_valid(isset(DIGEST_INTERVALS[$days]));
    $kind=$due===null?'volunteer_digest':'digest_reminder';
    validate_message($state,$kind,$draft);
    require_valid(!$role || isset($state['roles'][$role]),'Choose a valid ministry.');
    if ($from!=='') day($from);
    if ($to!=='') day($to);
    require_valid(!$to || $to>=($from?:current_time('Y-m-d')),'Choose an end date on or after the start date.');
    [$busy]=workload($state);
    $scope=$state;
    $closed=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || !upcoming($event) || $event['date']<$from || ($to && $event['date']>$to)) {
            unset($scope['events'][$key]);
            continue;
        }
        foreach ($event['slots'] as $i=>$slot) {
            $r=$slot['role'];
            if (($due!==null && empty($due[$key][$i])) || ($role && $r!==$role) || !empty($slot['arrival']) || ($slot['who'] && (!$subs || empty($slot['request'])))) {
                unset($scope['events'][$key]['slots'][$i]);
                continue;
            }
            if (!$slot['who'] && !signup_promoted($state,$event,$slot)) {
                if (!$open) continue;
                $scope['events'][$key]['invites'][$r]=['started'=>1];
                $closed[$key][$r]=true;
            }
        }
    }
    $recipients=$activate=$covered=[];
    foreach ($state['people'] as $person=>$p) {
        if (!$p['active']) continue;
        foreach (position_rows($scope,$person,$busy,$role,false,true) as $row) {
            $targets=notice_targets($state,$p,$row['action']);
            if (!$targets) continue;
            $key=$row['key'];
            $r=$row['role'];
            foreach ($targets as $email) {
                $recipients[$email]['people'][$person]=$person;
                $recipients[$email]['roles'][$r][$person]=$person;
                $recipients[$email]['actions'][$row['action']]=true;
            }
            $covered[$key][$r][$row['action']]=$row['count'];
            if ($row['action']==='signup' && isset($closed[$key][$r]))
                $activate[$key][$r]=event_title($state,$state['events'][$key]).' · '.$state['roles'][$r];
        }
    }
    require_valid($due!==null || $recipients,'No eligible recipients for these openings. Check the dates, ministry and sign-up options.');
    ksort($recipients);
    $total=0;
    foreach ($covered as $roles) foreach ($roles as $counts) $total+=array_sum($counts);
    foreach ($recipients as $email=>&$item) {
        $item['people']=array_values($item['people']);
        $values=recipient_values($state,$item['people'],$draft['subject']."\n".$draft['body'],$role);
        if (!str_contains($email,'@')) {
            $item['name']=$values['name'];
            $item['subject']=null;
            $item['body']=(($state['parish_name']??'')?:'Serviam').':';
            if (isset($item['actions']['signup'])) $item['body'].=' Volunteer openings: '.add_query_arg('sv_page','openings',volunteer_url());
            if (isset($item['actions']['cover'])) $item['body'].=' Substitute requests: '.substitutes_url();
            if (replies_enabled() && reply_person($state,$email)) $item['body'].=' Text OPEN for choices.';
            $item['body'].=' Reply STOP to opt out.';
            continue;
        }
        $positions=position_list_html($scope,$item['people'],$busy,$role);
        [$item['subject'],$item['body']]=render_message($state,$kind,$values,$draft,$positions);
        $item['name']=$values['name'];
    }
    unset($item);
    return compact('recipients','activate','total','scope','busy','draft','covered','days');
}

function digest_report($digest) {
    $report='<p><strong>'.count($digest['recipients']).' messages · '.$digest['total'].' positions with eligible recipients</strong></p>';
    if ($digest['activate']) {
        $report.='<details open><summary>Sending will open sign-ups for these services</summary><ul>';
        foreach ($digest['activate'] as $roles) foreach ($roles as $label) $report.='<li>'.esc_html($label).'</li>';
        $report.='</ul></details>';
    }
    $report.=$digest['days']?'<p>Consolidated reminders · '.esc_html(DIGEST_INTERVALS[$digest['days']]).'. Each reminder replaces individual follow-ups for these positions and checks availability again.</p>':'<p>No new reminders. Existing reminders continue.</p>';
    $report.='<p>Expand a recipient to review the message.</p>';
    foreach ($digest['recipients'] as $address=>$item)
        $report.='<details><summary>'.esc_html($item['name'].' · '.$address).'</summary><p><strong>'.esc_html($item['subject']??'Text').'</strong></p>'.($item['subject']===null?esc_html($item['body']):$item['body']).'</details>';
    return $report;
}

function digest_request($state,$raw,$digest,$token='') {
    require_valid(management_allowed($state,'volunteer_digest'),'Access denied.');
    $binding=hash_hmac('sha256',serialize([management_nonce(),get_current_user_id(),wp_get_session_token(),$raw,
        $digest['recipients'],$digest['activate'],$digest['draft'],$digest['days']]),wp_salt('nonce'));
    if ($token==='') {
        $token=bin2hex(random_bytes(24));
        require_valid(set_transient('sv_digest_'.$token,$binding,10*MINUTE_IN_SECONDS),'Preview unavailable. Try again.');
        return ['report'=>digest_report($digest),'token'=>$token,'count'=>count($digest['recipients']),'paused'=>transmission_paused()];
    }
    require_valid(!transmission_paused(),'Sending is paused. No invitations sent.');
    $key='sv_digest_'.$token;
    require_valid(preg_match('/^[a-f0-9]{48}$/D',$token) && hash_equals($binding,(string)get_transient($key)) && delete_transient($key),
        'Preview expired or recipients changed. Review the invitations again.');
    foreach ($digest['activate'] as $event=>$roles) foreach ($roles as $role=>$label) {
        // No pending individual dispatch. Only the normal near-service follow-up may run.
        $state['events'][$event]['invites'][$role]=['started'=>time(),'token'=>wp_generate_uuid4()];
    }
    schedule_digest_reminders($state,$digest);
    persist($state,$raw);
    $message=dispatch_digest($digest,'volunteer_digest');
    return ['message'=>$message,'redirect'=>add_query_arg(['template'=>'outreach','notice'=>rawurlencode($message)],url('messages'))];
}

function dispatch_digest($digest,$kind) {
    $sent=$failed=0;
    foreach ($digest['recipients'] as $address=>$item) {
        if (transmission_paused()) break;
        $sms=$item['subject']===null;
        if (!($sms?send_text($address,$item['body'],$error,$kind):send_email($kind,$address,$item['subject'],$item['body'],['Content-Type: text/html; charset=UTF-8']))) {
            $failed++;
            continue;
        }
        $sent++;
        administrator_copy($kind,$address,$item['subject'],$item['body'],!$sms);
        foreach ($item['roles'] as $role=>$people)
            leader_copy($digest['scope'],$role,$kind,$address,[],$digest['draft'],array_values($people),$digest['busy']);
    }
    $remaining=count($digest['recipients'])-$sent-$failed;
    $title=$kind==='digest_reminder'?'Consolidated volunteer reminders':'Consolidated volunteer invitations';
    $message="$title · $sent accepted by WordPress · $failed failed · $remaining unsent. Check the delivery log.";
    activity_record('messages',$title,$message,$kind==='digest_reminder');
    return $message;
}
