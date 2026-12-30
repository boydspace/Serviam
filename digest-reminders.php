<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const DIGEST_INTERVALS=[0=>'Off',1=>'Daily',2=>'Every 2 days',3=>'Every 3 days',7=>'Weekly',14=>'Every 2 weeks'];

function digest_interval() {
    $days=field('digest_days',false);
    if ($days==='') return 0;
    require_valid(ctype_digit($days) && isset(DIGEST_INTERVALS[(int)$days]),'Choose a reminder frequency.');
    return (int)$days;
}

function digest_next($days,$now) {
    return (new \DateTimeImmutable('@'.$now))->setTimezone(wp_timezone())->modify("+$days days")->getTimestamp();
}

// A replacement request or a new invitation must not inherit an old mailing schedule.
function digest_slot_key($key,$event,$i) {
    $slot=$event['slots'][$i];
    return hash('sha256',serialize([$key,$event['service'],$event['date'],$event['start'],$i,$slot['role'],
        $slot['who'],$slot['request']??false,$slot['who']?'':($event['invites'][$slot['role']]['token']??'')]));
}

function schedule_digest_reminders(&$state,$digest) {
    $days=$digest['days'];
    if (!$days) return;
    $rule=['batch'=>wp_generate_uuid4(),'days'=>$days,'next'=>digest_next($days,time())];
    foreach ($digest['covered'] as $key=>$roles) {
        $event=$state['events'][$key];
        foreach ($event['slots'] as $i=>$slot) {
            if (empty($roles[$slot['role']][$slot['who']?'cover':'signup'])) continue;
            if (!signup_promoted($state,$event,$slot) && !($slot['who'] && coverage_open($event,$slot))) continue;
            $state['digest_reminders'][digest_slot_key($key,$event,$i)]=$rule;
        }
    }
}

function active_digest_slots($state) {
    $active=[];
    if (empty($state['digest_reminders'])) return $active;
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || !upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            $id=digest_slot_key($key,$event,$i);
            if (!isset($state['digest_reminders'][$id])) continue;
            if (signup_promoted($state,$event,$slot) || ($slot['who'] && coverage_open($event,$slot)))
                $active[$id]=[$key,$i];
        }
    }
    return $active;
}

function digest_reminder_screen($state) {
    if (!management_allowed($state,'volunteer_digest')) return;
    $groups=[];
    foreach (active_digest_slots($state) as $id=>[$key,$i]) {
        $rule=$state['digest_reminders'][$id];
        $event=$state['events'][$key];
        $groups[$rule['batch']]['rule']=$rule;
        $groups[$rule['batch']]['labels'][]=event_title($state,$event).' · '.$state['roles'][$event['slots'][$i]['role']];
    }
    if (!$groups) return;
    echo '<section><h2>Automatic volunteer reminders</h2><p>Choose Off to stop consolidated emails and return to the usual follow-up settings. Sign-ups stay open. Saving restarts the interval from now.</p>';
    foreach ($groups as $batch=>$group) {
        $rule=$group['rule'];
        echo '<details><summary>'.count($group['labels']).' positions · '.esc_html(DIGEST_INTERVALS[$rule['days']]).' · Next check '.esc_html(diagnostic_time($rule['next'])).'</summary><ul>';
        foreach ($group['labels'] as $label) echo '<li>'.esc_html($label).'</li>';
        echo '</ul>';
        form('digest_frequency');
        hidden('digest_batch',$batch);
        echo '<label>Repeat ';
        dropdown('digest_days',DIGEST_INTERVALS,$rule['days']);
        echo '</label>';
        finish('Save reminder frequency',true);
        echo '</details>';
    }
    echo '</section>';
}

function update_digest_frequency(&$state,$batch,$days) {
    require_valid(management_allowed($state,'volunteer_digest') && isset(DIGEST_INTERVALS[$days]));
    $changed=false;
    $next=digest_next($days,time());
    foreach ($state['digest_reminders']??[] as $id=>$rule) {
        if ($batch!==$rule['batch']) continue;
        if (!$days) unset($state['digest_reminders'][$id]);
        else $state['digest_reminders'][$id]=compact('batch','days','next');
        $changed=true;
    }
    require_valid($changed,'This reminder is no longer scheduled.');
    return $days?'Volunteer reminder frequency updated.':'Consolidated reminders stopped. Sign-ups remain open.';
}

function run_digest_reminders() {
    if (!tick_may_run('digest')) return;
    if (transmission_paused()) return;
    [$state,$raw]=read_state();
    if (empty($state['digest_reminders'])) return;
    $active=active_digest_slots($state);
    $now=time();
    $due=[];
    $before=$state['digest_reminders'];
    foreach ($before as $id=>$rule) {
        if (!isset($active[$id])) { unset($state['digest_reminders'][$id]); continue; }
        if ($rule['next']>$now) continue;
        [$key,$i]=$active[$id];
        $due[$key][$i]=true;
        $state['digest_reminders'][$id]['next']=digest_next($rule['days'],$now);
    }
    if ($before===$state['digest_reminders']) return;
    // Claim all due slots in one optimistic write before sending any email.
    try { persist($state,$raw); } catch (\InvalidArgumentException $e) { return; }
    if (!$due) return;
    $digest=volunteer_digest($state,message_template($state,'digest_reminder'),0,'','',false,true,$due);
    if ($digest['recipients']) dispatch_digest($digest,'digest_reminder');
}
add_action('parish_reminder_tick',__NAMESPACE__.'\run_digest_reminders',19);
