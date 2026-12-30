<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const POSITIONS_TOKEN='[open_positions]';

function position_token($person,$key,$event,$role,$action) {
    return hash('sha256',serialize([$person,$key,$event['date'],$event['start'],$role,$action]));
}

function position_rows($state,$person,$busy,$onlyRole=0,$forEmail=false,$forDigest=false) {
    $outreach=$forEmail || $forDigest;
    $p=$state['people'][$person]??null;
    if (!$p || !$p['active']) return [];
    $rows=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || !upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if ($onlyRole && $slot['role']!==$onlyRole) continue;
            if (!empty($slot['arrival']) || $slot['who']===$person) continue;
            if ($outreach ? signup_promoted($state,$event,$slot) : signup_open($state,$event,$slot)) $action='signup';
            elseif ($slot['who'] && !empty($slot['request'])) $action='cover';
            else continue;
            $role=$slot['role'];
            if ($forEmail && !in_array(notice_choice($p,$action),['email','both'],true)) continue;
            if ($outreach ? !can_cover($state,$person,$key,$i,$busy) : !can_volunteer($state,$person,$key,$i,$busy)) continue;
            // Identify the opening, never authorize the click. Re-evaluate the
            // first remaining equivalent slot when one of several is filled.
            $token=position_token($person,$key,$event,$role,$action);
            if (isset($rows[$token])) {
                $rows[$token]['count']++;
                continue;
            }
            $time=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$event['date'].' '.$event['start'],wp_timezone());
            $rows[$token]=compact('key','role','action','i')+[
                'count'=>1,'sort'=>$event['date'].' '.$event['start'],
                'label'=>$time->format('l, M j, Y, g:i A').' ('.$state['services'][$event['service']]['name'].') — '.$state['roles'][$role].($action==='cover'?' · Substitute':'')
            ];
        }
    }
    uasort($rows,fn($a,$b)=>[$a['sort'],$a['label']]<=>[$b['sort'],$b['label']]);
    return $rows;
}

function position_label($row) {
    return $row['label'].($row['count']>1?' ('.$row['count'].' open)':'');
}

function position_list_html($state,$people,$busy,$onlyRole=0) {
    if (!$people) {
        $rows=['Thursday, Jan 7, 2027, 10:00 AM (QLS) — Nursing Home Visitation',
            'Wednesday, Feb 10, 2027, 6:00 PM (Ash Wednesday) — Lector'];
        return '<p><strong>Sample openings</strong></p>'.implode('',array_map(fn($label)=>'<p>'.$label.' <a href="'.esc_url(volunteer_url()).'">Volunteer now</a></p>',$rows));
    }
    if ($busy===null) [$busy]=workload($state);
    $html='';
    foreach ($people as $person) {
        if (count($people)>1) $html.='<p><strong>'.esc_html($state['people'][$person]['name']).'</strong></p>';
        $rows=position_rows($state,$person,$busy,$onlyRole,true);
        if (!$rows) {
            $html.='<p>No positions are currently open for you. <a href="'.esc_url(volunteer_url()).'">Check the volunteer portal</a></p>';
            continue;
        }
        foreach ($rows as $token=>$row) {
            $url=add_query_arg('opening',$token,volunteer_url());
            $html.='<p style="margin:0 0 10px">'.esc_html(position_label($row)).' <a href="'.esc_url($url).'">Volunteer now</a></p>';
        }
    }
    return $html;
}

function position_confirmation($state,$busy,$token) {
    foreach (portal_profile_ids() as $person) {
        if (!owned($state['people'][$person]??null,$person)) continue;
        $row=position_rows($state,$person,$busy)[$token]??null;
        if (!$row) continue;
        echo '<section><h2>Confirm your position</h2><p>'.esc_html(position_label($row)).'</p>';
        portal_form($row['action'],$person,$row['key'],$row['i']);
        finish(($row['action']==='cover'?'Confirm coverage for ':'Confirm sign-up for ').$state['people'][$person]['name'],true);
        echo '</section>';
        return;
    }
    echo '<p role="status">This position is no longer available to this account. Check your assignments and other openings below.</p>';
}
