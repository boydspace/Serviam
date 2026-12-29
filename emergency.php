<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function active_cancellations($state) {
    $live=[];
    foreach ($state['events'] as $event) if ($event['live']) $live[headcount_id($event)]=true;
    $active=[];
    foreach ($state['cancellations']??[] as $id=>$record) {
        $key=headcount_id($record);
        if (upcoming($record) && !isset($live[$key])) $active[$key]=$id;
    }
    return array_intersect_key($state['cancellations']??[],array_flip($active));
}

function cancellation_record($state,$key,$plan,$reason) {
    $event=$state['events'][$key]??null;
    require_valid($event && ($event['plan']??0)===$plan && $event['live'] && upcoming($event),'Choose an upcoming published service.');
    require_valid(trim($reason)!=='' && strlen($reason)<=960,'Enter a short reason for the parish.');
    $record=array_intersect_key($event,array_flip(['date','start','service']));
    $record+=['title'=>event_title($state,$event),'reason'=>$reason,'people'=>[],'rotation_roles'=>[],'actor'=>version_actor($state),'at'=>time()];
    $keys=[];
    foreach ($state['events'] as $k=>$other) {
        if (headcount_id($other)!==headcount_id($event)) continue;
        require_valid($other['live'],'This service also has a draft. Resolve the draft before cancelling across ministries.');
        require_valid(!schedule_has_attendance($other) && !isset($state['headcounts'][headcount_id($other)]),'This service already has attendance.');
        $keys[]=$k;
        foreach ($other['slots'] as $slot) {
            if ($slot['who']) $record['people'][$slot['who']]='Pending';
            if (empty($other['signup'])) $record['rotation_roles'][]=$slot['role'];
        }
    }
    return [$record,$keys];
}

function emergency_audience($state,&$record,$paused) {
    $groups=[];
    foreach ($record['people'] as $id=>$status) {
        if ($status==='Accepted') continue;
        $person=$state['people'][$id]??[];
        $targets=notice_targets($state,$person,'changes');
        $status=match(true) {
            empty($person['active'])=>'Inactive',
            !wants_notice($person,'changes')=>'Opted out',
            !$targets=>'Missing email',
            $paused=>'Paused',
            default=>'Sending'
        };
        $record['people'][$id]=$status;
        if ($status==='Sending') {
            $record['people'][$id]='Accepted';
            foreach ($targets as $email) {
                if (!empty($record['accepted_targets'][$id][hash('sha256',$email)])) continue;
                $groups[$email][]=$id;
                $record['people'][$id]='Sending';
            }
        }
    }
    return $groups;
}

function emergency_people($state,$record) {
    $html='<ul>';
    foreach ($record['people'] as $id=>$status) {
        $html.='<li>'.esc_html(($state['people'][$id]['name']??'Former minister').' · '.$status).'</li>';
    }
    return $record['people']?$html.'</ul>':'<p>No assigned ministers.</p>';
}

function emergency_history($state) {
    if (empty($state['cancellations'])) return;
    $active=active_cancellations($state);
    echo '<details id="cancellations" class="plan-list" '.(isset($_GET['cancelled'])?'open':'').'><summary>Emergency cancellation history</summary><p>Accepted means the provider accepted the message. Check with anyone whose receipt is uncertain. Restored backup records are for reference only.</p>';
    foreach (array_reverse($state['cancellations'],true) as $id=>$record) {
        $pending=count(array_diff($record['people'],['Accepted']));
        echo '<details '.(($_GET['cancelled']??'')===$id?'open':'').'><summary>'.esc_html($record['title']." · $pending unconfirmed").'</summary>';
        echo '<p>'.esc_html($record['reason'].' · '.$record['actor'].' · '.wp_date('M j, Y g:i a',$record['at'])).'</p>';
        echo emergency_people($state,$record);
        if ($pending && isset($active[$id]) && empty($record['archived'])) {
            form('retry_emergency');
            hidden('cancellation',$id);
            finish('Review unsent messages');
        }
        echo '</details>';
    }
    echo '</details>';
}

function emergency_send($state,&$record,$groups,$values) {
    foreach ($groups as $email=>$ids) {
        try {
            $status=transmission_paused()?'Paused':(deliver_notice($state,'emergency_cancel',$email,$values)?'Accepted':'Failed');
        } catch (\Throwable $error) {
            $status='Unconfirmed';
        }
        foreach ($ids as $id) {
            if ($status==='Accepted') $record['accepted_targets'][$id][hash('sha256',$email)]=true;
            if ($status!=='Accepted' || in_array($record['people'][$id],['Sending','Accepted'],true)) $record['people'][$id]=$status;
        }
    }
}

function emergency_request($state,$raw,$op) {
    require_valid(isset($_POST['_parish_json']) && management_allowed($state,$op));
    $retry=$op==='retry_emergency';
    $keys=[];
    $id='';
    if ($retry) {
        $id=field('cancellation');
        $record=active_cancellations($state)[$id]??null;
        require_valid($record && empty($record['archived']),'This cancellation is no longer active.');
        require_valid(!in_array('Sending',$record['people'],true) || time()-$record['attempt']>600,'Emails are still being sent. Check again in ten minutes.');
    } else {
        [$record,$keys]=cancellation_record($state,field('event'),absint(field('plan',false)),field('cancel_reason'));
    }
    $groups=emergency_audience($state,$record,transmission_paused());
    require_valid(!$retry || $groups,'No unsent emails are ready. Check communication settings and minister contact details.');
    $values=['event'=>$record['title'],'cancel_reason'=>$record['reason']];
    [$subject,$body]=render_message($state,'emergency_cancel',$values);
    $offline=count(array_diff($record['people'],['Accepted','Sending']));
    $report=$retry?'<p>Previously accepted recipients are skipped. An interrupted attempt may already have reached someone.</p>':
        '<p>This cancels the entire service across all ministries ('.count($keys).' schedule entries), including open positions and substitute requests. Other dates stay scheduled.</p>';
    $report.='<h3>'.esc_html($subject).'</h3><p>'.nl2br(esc_html($body)).'</p><strong>'.count($groups).' messages · one per email or mobile number, plus any configured administrator copies</strong>'.emergency_people($state,$record);
    if ($offline) $report.='<label><input type="checkbox" name="accept_review[]" value="offline" required> I will contact the '.$offline.' ministers who cannot be reached separately.</label>';
    $action=management_nonce(hash('sha256',serialize([$op,field('revision'),$keys,$id,$values,$report])));
    $token=field('emergency_token',false);
    if (!$token) wp_send_json_success(['report'=>$report,'token'=>wp_create_nonce($action),'label'=>$retry?'Retry messages':($groups?'Cancel service and notify ministers':'Cancel service without notifications')]);
    require_valid(wp_verify_nonce($token,$action) && (!$offline || ($_POST['accept_review']??[])===['offline']),'Review this cancellation again before proceeding.');
    if (!$retry) $id=wp_generate_uuid4();
    foreach ($keys as $key) unset($state['events'][$key]);
    $record['attempt']=time();
    $state['cancellations'][$id]=$record;
    // Reserve this attempt atomically before handing any message to WordPress.
    persist($state,$raw);
    if (!$retry) foreach ($record['people'] as $person=>$status) push_event($state,$person,'emergency',$record);
    activity_record('schedule',$retry?'Retry cancellation emails':'Emergency cancellation',$record['title'],false,$state);
    if ($groups) {
        emergency_send($state,$record,$groups,$values);
        // Preserve unrelated edits made while the mail provider was working.
        for ($i=0;$i<3;$i++) {
            [$fresh,$raw]=read_state();
            if (($fresh['cancellations'][$id]??null)!==$state['cancellations'][$id]) break;
            $fresh['cancellations'][$id]=$record;
            try { persist($fresh,$raw,false); break; }
            catch (\InvalidArgumentException $e) {
                require_valid($i<2,'Service cancelled. Delivery status is uncertain. Check the email log before retrying.');
            }
        }
    }
    wp_send_json_success(['redirect'=>add_query_arg(['tab'=>'schedule','cancelled'=>$id],url('schedule')).'#cancellations']);
}
