<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Separate ministry schedules can refer to the same service occurrence.
function headcount_id($event) {
    return $event['date'].'_'.$event['start'].'_'.$event['service'];
}

function headcount_revision($id,$record) {
    return hash('sha256',$id.'|'.serialize($record));
}

function save_headcount($key,$revision,$value,$clear=false) {
    require_valid(checkin_access(),'Use a paired tablet to record attendance.');
    [$state,$raw]=read_state();
    $event=checkin_events($state)[$key]??null;
    require_valid($event && !empty($state['services'][$event['service']]['track_headcount']),'This service is unavailable for counting.');
    $id=headcount_id($event);
    $previous=$state['headcounts'][$id]??null;
    require_valid(hash_equals(headcount_revision($id,$previous),$revision),'Attendance changed. Refresh the page before correcting it.');
    if ($clear) {
        unset($state['headcounts'][$id]);
    } else {
        require_valid(preg_match('/^[0-9]{1,6}$/D',$value),'Enter a whole number from 0 to 999,999.');
        $state['headcounts'][$id]=[
            'date'=>$event['date'],'start'=>$event['start'],'service'=>$event['service'],
            'name'=>$state['services'][$event['service']]['name'],'count'=>(int)$value
        ];
    }
    persist($state,$raw,false);
    return ['count'=>$clear?null:(int)$value,'revision'=>headcount_revision($id,$state['headcounts'][$id]??null)];
}

function headcount_button($state,$events,$selected,$demo) {
    $choices=[];
    foreach ($events as $key=>$event) {
        if (isset($events[$selected]) && $selected!==$key) continue;
        if (empty($state['services'][$event['service']]['track_headcount'])) continue;
        $choices[headcount_id($event)]=$key;
    }
    if (!$choices) return;
    ksort($choices);
    echo '<button type="button" id="count-open" aria-haspopup="dialog">Record attendance</button>
        <dialog id="count-dialog" aria-labelledby="count-heading"><h2 id="count-heading">Service attendance</h2>
        <form method="post" action="'.esc_url(kiosk_url($selected,$demo)).'"><label>Service<select name="headcount_event" required>';
    if (count($choices)>1) echo '<option value="">Choose a service</option>';
    foreach ($choices as $id=>$key) {
        $event=$events[$key];
        $record=$state['headcounts'][$id]??null;
        $label=clock_time($event['start']).' · '.$state['services'][$event['service']]['name'];
        echo '<option value="'.esc_attr($key).'" data-count="'.esc_attr($record['count']??'').'" data-revision="'.esc_attr(headcount_revision($id,$record)).'" data-nonce="'.esc_attr($demo?'':wp_create_nonce('count_'.arrival_action($key))).'">'.esc_html($label).'</option>';
    }
    echo '</select></label>
        <label>People attending<input name="headcount" type="number" min="0" max="999999" step="1" inputmode="numeric" required></label>
        <small>Enter the total number present. If nobody counted, leave it unrecorded.</small>
        <div role="status"></div>
        <button type="button" data-close>Cancel</button><button type="submit">Save count</button>
        <button type="button" data-clear hidden>Clear count</button></form></dialog>';
}

function headcount_rows($state,$from,$to,$service) {
    $rows=$state['headcounts']??[];
    $now=current_time('Y-m-d H:i');
    foreach ($state['events'] as $event) {
        if (empty($event['live']) || empty($state['services'][$event['service']]['track_headcount'])) continue;
        if ($event['date'].' '.$event['start']>$now) continue;
        $rows[headcount_id($event)]??=['service'=>$event['service'],'date'=>$event['date'],'start'=>$event['start'],
            'name'=>$state['services'][$event['service']]['name'],'count'=>null];
    }
    ksort($rows);
    return array_filter($rows,fn($row)=>$row['date']>=$from && $row['date']<=$to && (!$service || $service==$row['service']));
}

function headcount_chart($title,$values) {
    if (!$values) return;
    $peak=max(1,max(array_column($values,1)));
    echo '<h3>'.esc_html($title).'</h3><dl>';
    foreach ($values as [$label,$value]) {
        echo '<dt>'.esc_html($label).'</dt><dd style="margin:4px 0 16px;display:flex;align-items:center;gap:12px">';
        if ($value===null) echo 'Not recorded';
        else {
            $width=round(100*$value/$peak,2);
            $decimals=floor($value)==$value?0:1;
            echo '<span aria-hidden="true" style="flex:1;background:#eef0fc;border-radius:6px"><span style="display:block;height:14px;border-radius:6px;background:#4842aa;width:'.$width.'%"></span></span><strong>'.esc_html(number_format_i18n($value,$decimals)).'</strong>';
        }
        echo '</dd>';
    }
    echo '</dl>';
}

function headcount_report($state,$from,$to) {
    $options=[];
    foreach ($state['services'] as $id=>$service) {
        if (!empty($service['track_headcount'])) $options[$id]=$service['name'];
    }
    foreach ($state['headcounts']??[] as $record) $options[$record['service']]??=$record['name'];
    $filter=absint($_GET['count_service']??0);
    if (!isset($options[$filter])) $filter=0;
    echo '<section><h2>Service headcounts</h2><form class="line" method="get">';
    if (!empty($GLOBALS['sv_schedule_front'])) manager_query_fields();
    else hidden('page','parish-roster');
    hidden('tab','attendance');
    hidden('report_view','headcounts');
    input('From','from',$from,'date',true);
    input('Through','to',$to,'date',true);
    echo '<label>Service';
    dropdown('count_service',[0=>'All tracked services']+$options,$filter);
    echo '</label>';
    finish('Apply filters',true);
    $rows=headcount_rows($state,$from,$to,$filter);
    if (!$rows) {
        echo '<p>No tracked services in this period. In Services, edit each Mass and enable attendance on the tablet.</p></section>';
        return;
    }
    $groups=$timeline=[];
    $total=$recorded=0;
    foreach ($rows as $row) {
        $label=wp_date('D, M j, Y',strtotime($row['date'].' UTC'),new \DateTimeZone('UTC')).' · '.clock_time($row['start']).' · '.$row['name'];
        $timeline[]=[$label,$row['count']];
        if ($row['count']===null) continue;
        $groups[$row['service']][]=$row['count'];
        $total+=$row['count'];
        $recorded++;
    }
    echo '<p><strong>'.$recorded.' of '.count($rows).' services counted</strong> · '.number_format_i18n($total).' total attendance';
    if ($recorded) echo ' · '.number_format_i18n($total/$recorded,1).' average per counted service';
    echo '</p><p>Unrecorded services are excluded from averages. A recorded zero counts.</p>';
    $averages=[];
    foreach ($groups as $id=>$counts) {
        $averages[]=[$options[$id].' · '.count($counts).' counted',round(array_sum($counts)/count($counts),1)];
    }
    headcount_chart('Average attendance by service',$averages);
    headcount_chart('Attendance by date',$timeline);
    echo '</section>';
}
