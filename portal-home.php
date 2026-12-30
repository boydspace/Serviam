<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function portal_home($state,$profiles,$busy,$admin) {
    if (!$profiles) {
        echo '<p>Ask your parish coordinator to link your minister profile.</p>';
        return;
    }
    ack_portal($state,$profiles,$admin,true);
    ac_portal($state,$profiles,true);
    $events=array_filter($state['events'],fn($e)=>$e['live'] && upcoming($e));

    $next=[];
    $counts=['openings'=>0,'substitutes'=>0];
    $first=[];
    foreach ($events as $key=>$event) {
        foreach ($event['slots'] as $i=>$slot) {
            if (!empty($slot['arrival'])) continue;
            if (isset($profiles[$slot['who']])) $next[]=[$key,$i];
            if (signup_open($state,$event,$slot)) $type='openings';
            elseif ($slot['who'] && !empty($slot['request'])) $type='substitutes';
            else continue;
            foreach ($profiles as $id=>$name) {
                if ($id===$slot['who'] || !can_volunteer($state,$id,$key,$i,$busy)) continue;
                $counts[$type]++;
                if (!isset($first[$type])) {
                    $summary=$state['roles'][$slot['role']].' · '.day($event['date'])->format('D, M j').' · '.clock_time($event['start']);
                    $first[$type]=$type==='substitutes'?portal_coverage_label($state,$slot,$summary):$summary;
                }
                break;
            }
        }
    }
    echo '<div class="sv-home"><section><h3>Coming up</h3>';
    if (!$next) echo '<p>No upcoming assignments. Check open positions to volunteer.</p>';
    foreach (array_slice($next,0,3) as [$key,$i]) {
        $event=$events[$key];
        $slot=$event['slots'][$i];
        $date=day($event['date']);
        echo '<article><time datetime="'.esc_attr($event['date']).'">'.$date->format('M').'<b>'.$date->format('j').'</b></time><div>';
        echo '<strong>'.esc_html($date->format('l').' · '.clock_time($event['start'])).'</strong><div>'.esc_html($state['services'][$event['service']]['name']).'</div>';
        echo '<div>'.esc_html($profiles[$slot['who']].' · '.$state['roles'][$slot['role']]).'</div>';
        $requested=!empty($slot['request']);
        if ($requested) echo '<small>Substitute requested. You remain assigned until covered.</small>';
        if (!$admin) {
            portal_form($requested?'withdraw':'request',$slot['who'],$key,$i);
            finish($requested?'Withdraw request':'Request a substitute');
        }
        echo '</div></article>';
    }
    echo '<div class="sv-home-links">';
    foreach (['calendar'=>'View calendar','list'=>'All assignments'] as $mode=>$title) {
        echo '<a href="'.sv_link(['sv_page'=>'assignments','sv_view'=>$mode,'sv_month'=>false,'sv_person'=>false]).'">'.$title.'</a>';
    }
    if (isset(portal_menu_pages($state)['leader'])) echo '<a href="'.sv_link(['sv_page'=>'leader']).'">Ministry leader dashboard</a>';
    if (!$admin) foreach ($profiles as $person=>$label) foreach ($state['requirements']??[] as $key=>$rule) {
        if (!can_submit_renewal($state,$person,$key)) continue;
        echo '<a href="'.sv_link(['sv_page'=>'login']).'">Certification renewals</a>';
        break 2;
    }
    echo '</div></section><aside><h3>Ways to help</h3>';
    foreach (['openings'=>'Open positions','substitutes'=>'Substitutes needed'] as $type=>$title) {
        echo '<a href="'.sv_link(['sv_page'=>$type]).'"><b>'.$counts[$type].'</b><span>'.$title.' →<small>'.esc_html($first[$type]??'No matches right now').'</small></span></a>';
    }
    echo '<a href="'.sv_link(['sv_page'=>'availability']).'"><span>Update availability →<small>Dates away and service preferences</small></span></a></aside></div>';
}
