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
    $result=write_headcount($state,$event,$revision,$value,$clear);
    persist($state,$raw,false);
    return $result;
}

function write_headcount(&$state,$event,$revision,$value,$clear) {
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
    return ['count'=>$clear?null:(int)$value,'revision'=>headcount_revision($id,$state['headcounts'][$id]??null)];
}

function headcount_button($state,$events,$selected,$demo) {
    $allowed=$demo || checkin_access();
    $choices=[];
    foreach ($allowed?$events:[] as $key=>$event) {
        if (empty($state['services'][$event['service']]['track_headcount'])) continue;
        $choices[headcount_id($event)]=$key;
    }
    ksort($choices);
    echo '<button type="button" id="count-open" aria-haspopup="dialog">Record attendance</button>
        <dialog id="count-dialog" aria-labelledby="count-heading"><h2 id="count-heading">Service attendance</h2>';
    if (!$choices) {
        echo '<p>'.($allowed?'No published services have attendance tracking enabled today.':'Use a paired sacristy tablet to record attendance.').'</p>
            <form method="dialog"><button>Done</button></form></dialog>';
        return;
    }
    echo '<form method="post" action="'.esc_url(kiosk_url($selected,$demo)).'"><label>Service<select name="headcount_event" required>';
    if (count($choices)>1 || (isset($events[$selected]) && !in_array($selected,$choices,true))) echo '<option value="">Choose a service</option>';
    foreach ($choices as $id=>$key) {
        $event=$events[$key];
        $record=$state['headcounts'][$id]??null;
        $label=clock_time($event['start']).' · '.$state['services'][$event['service']]['name'];
        echo '<option value="'.esc_attr($key).'" '.((string)$key===(string)$selected?'selected ':'').'data-count="'.esc_attr($record['count']??'').'" data-revision="'.esc_attr(headcount_revision($id,$record)).'" data-nonce="'.esc_attr($demo?'':wp_create_nonce('count_'.arrival_action($key))).'">'.esc_html($label).'</option>';
    }
    echo '</select></label>
        <label>People attending<input name="headcount" type="number" min="0" max="999999" step="1" inputmode="numeric" required></label>
        <small>Enter the total number present. If nobody counted, leave it unrecorded.</small>
        <div role="status"></div>
        <button type="button" data-close>Cancel</button><button type="submit">Save count</button>
        <button type="button" data-clear hidden>Clear count</button></form></dialog>';
}

function countable_services($state) {
    $events=[];
    $now=current_time('Y-m-d H:i');
    foreach ($state['events'] as $event) {
        if (empty($event['live']) || empty($state['services'][$event['service']]['track_headcount'])) continue;
        if ($event['date'].' '.$event['start']>$now) continue;
        $events[headcount_id($event)]=$event;
    }
    // Historical counts can predate the first published schedule.
    foreach ($state['headcounts']??[] as $id=>$record) {
        if (!empty($state['services'][$record['service']]['track_headcount']) &&
            $record['date'].' '.$record['start']<=$now && $id===headcount_id($record)) $events[$id]??=$record;
    }
    return $events;
}

function edit_headcount(&$state,$from,$to) {
    $event=countable_services($state)[field('count_id')]??null;
    require_valid($event && $event['date']>=$from && $event['date']<=$to,'Choose a past tracked service or a historical count.');
    $clear=field('clear_count',false)==='1';
    write_headcount($state,$event,field('count_revision'),field('headcount',false),$clear);
    return $clear?'Attendance count cleared.':'Attendance count saved.';
}

function headcount_rows($state,$from,$to,$service,$events=null) {
    $rows=$state['headcounts']??[];
    foreach ($events??countable_services($state) as $id=>$event) {
        $rows[$id]??=['service'=>$event['service'],'date'=>$event['date'],'start'=>$event['start'],
            'name'=>$state['services'][$event['service']]['name'],'count'=>null];
    }
    ksort($rows);
    return array_filter($rows,fn($row)=>$row['date']>=$from && $row['date']<=$to && (!$service || $service==$row['service']));
}

function headcount_chart($title,$values,$editor=null) {
    if (!$values) return;
    $peak=max(1,max(array_column($values,1)));
    echo '<h3>'.esc_html($title).'</h3><dl>';
    foreach ($values as $id=>[$label,$value]) {
        echo '<dt>'.esc_html($label).'</dt><dd style="margin:4px 0 16px;display:flex;align-items:center;gap:12px">';
        if ($value===null) echo 'Not recorded';
        else {
            $width=round(100*$value/$peak,2);
            $decimals=floor($value)==$value?0:1;
            echo '<span aria-hidden="true" style="flex:1;background:#eef0fc;border-radius:6px"><span style="display:block;height:14px;border-radius:6px;background:#4842aa;width:'.$width.'%"></span></span><strong>'.esc_html(number_format_i18n($value,$decimals)).'</strong>';
        }
        if ($editor) $editor($id,$label,$value);
        echo '</dd>';
    }
    echo '</dl>';
}

function headcount_options($state) {
    $options=[];
    foreach ($state['services'] as $id=>$service) {
        if (!empty($service['track_headcount'])) $options[$id]=$service['name'];
    }
    foreach ($state['headcounts']??[] as $record) $options[$record['service']]??=$record['name'];
    return $options;
}

function annual_headcounts($state,$years,$cutoff,$filter) {
    $options=headcount_options($state);
    $groups=[];
    foreach ($state['headcounts']??[] as $row) {
        $id=$row['service'];
        $year=(int)substr($row['date'],0,4);
        if (($filter && $filter!=$id) || !in_array($year,$years,true) || substr($row['date'],5)>$cutoff) continue;
        if (!isset($groups[$id][$year])) $groups[$id][$year]=['sum'=>0,'n'=>0];
        $groups[$id][$year]['sum']+=$row['count'];
        $groups[$id][$year]['n']++;
    }
    $series=[];
    foreach ($options as $id=>$name) {
        if (!isset($groups[$id])) continue;
        $points=[];
        foreach ($groups[$id] as $year=>$group) {
            $points[$year]=['average'=>round($group['sum']/$group['n'],1),'n'=>$group['n']];
        }
        $series[]=compact('name','points');
    }
    return $series;
}

function headcount_trends($state) {
    $today=current_time('Y-m-d');
    $current=(int)substr($today,0,4);
    $last=absint($_GET['trend_end']??$current);
    if ($last<1900 || $last>$current) $last=$current;
    $span=absint($_GET['trend_span']??5);
    if ($span<2 || $span>10) $span=5;
    $years=range($last-$span+1,$last);
    $options=headcount_options($state);
    $filter=absint($_GET['count_service']??0);
    if (!isset($options[$filter])) $filter=0;
    $ytd=($_GET['trend_range']??'')==='ytd';
    $cutoff=$ytd?substr($today,5):'12-31';
    $series=annual_headcounts($state,$years,$cutoff,$filter);
    echo '<section data-count-trends><h2>Multi-year attendance trends</h2><form class="line" method="get">';
    if (!empty($GLOBALS['sv_schedule_front'])) manager_query_fields();
    else hidden('page','parish-roster');
    hidden('tab','attendance');
    hidden('report_view','trends');
    echo '<label>Service';
    dropdown('count_service',[0=>'All tracked services']+$options,$filter);
    echo '</label><label>Years';
    $spans=range(2,10);
    dropdown('trend_span',array_combine($spans,$spans),$span);
    echo '</label><label>Ending year<input type="number" name="trend_end" min="1900" max="'.$current.'" value="'.$last.'" required></label><label>Period';
    dropdown('trend_range',['full'=>'Calendar years','ytd'=>'Through '.day($today)->format('M j').' each year'],$ytd?'ytd':'full');
    echo '</label>';
    finish('Apply filters',true);
    if (!$series) {
        echo '<p>No counts for these years. Choose a different period or import past counts in Service headcounts.</p></section>';
        return;
    }
    echo '<h3>Average attendance per Mass · '.$years[0].'–'.$last.'</h3><p>Each point averages the recorded counts for one service. Missing years leave gaps. Recorded zeros are included.';
    if (!$ytd && $last===$current && substr($today,5)!=='12-31') echo ' '.$current.' is still in progress. Choose the same cutoff each year for a fairer comparison.';
    echo '</p>';
    $peak=1;
    foreach ($series as $line) $peak=max($peak,max(array_column($line['points'],'average')));
    $unit=10**floor(log10($peak));
    $step=max(1,ceil($peak/$unit*2)*$unit/10);
    $colors=['#4338ca','#b45309','#0369a1','#be185d','#6d28d9','#9f1239','#334155','#a33d00'];
    $width=max(520,90*$span);
    $x=fn($i)=>round(72+$i*($width-110)/($span-1),1);
    echo '<div style="display:flex;flex-wrap:wrap;gap:10px 20px">';
    foreach ($series as $i=>$line) {
        $color=$colors[$i%count($colors)];
        echo '<label style="display:flex;align-items:center;gap:6px"><input type="checkbox" checked data-count-line="'.$i.'" style="accent-color:'.$color.'"><span style="color:'.$color.';font-weight:600">'.esc_html($line['name']).'</span></label>';
    }
    echo '</div><div class="report-scroll" tabindex="0" role="region" aria-label="Attendance trend graph"><svg role="img" aria-label="Average attendance by service and year. Exact values follow in the table." viewBox="0 0 '.$width.' 335" style="display:block;width:100%;min-width:'.$width.'px;max-width:960px;background:white;margin:12px auto;font-size:13px;fill:#334155">';
    for ($i=0;$i<=5;$i++) {
        $y=282-50*$i;
        echo '<path stroke="#d9dfec" d="M64 '.$y.' H'.($width-20).'"/><text x="56" y="'.($y+4).'" text-anchor="end">'.esc_html(number_format_i18n($i*$step,1)).'</text>';
    }
    foreach ($years as $j=>$year) echo '<text x="'.$x($j).'" y="312" text-anchor="middle">'.$year.'</text>';
    foreach ($series as $i=>$line) {
        $color=$colors[$i%count($colors)];
        $previous=null;
        echo '<g data-count-series="'.$i.'" stroke="'.$color.'" stroke-width="3">';
        foreach ($years as $j=>$year) {
            $point=$line['points'][$year]??null;
            if (!$point) { $previous=null; continue; }
            $px=$x($j);
            $py=round(282-50*$point['average']/$step,2);
            if ($previous!==null) echo '<path d="M'.$previous.' L'.$px.' '.$py.'" fill="none"'.($i%2?' stroke-dasharray="8 4"':'').'/>';
            $previous=$px.' '.$py;
            echo '<circle cx="'.$px.'" cy="'.$py.'" r="5" fill="white"><title>'.esc_html($line['name'].' · '.$year.' · '.$point['average'].' average · '.$point['n'].' counted').'</title></circle>';
        }
        echo '</g>';
    }
    echo '</svg></div><div class="report-scroll" tabindex="0" role="region" aria-label="Annual averages and number of counts"><table class="widefat striped"><thead><tr><th scope="col">Service</th>';
    foreach ($years as $year) echo '<th scope="col">'.$year.'</th>';
    echo '</tr></thead><tbody>';
    foreach ($series as $line) {
        echo '<tr><th scope="row">'.esc_html($line['name']).'</th>';
        foreach ($years as $year) {
            $point=$line['points'][$year]??null;
            echo '<td>'.($point?esc_html(number_format_i18n($point['average'],1)).'<small>'.$point['n'].' counted</small>':'No counts').'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';
}

const COUNT_PERIODS=['none'=>'No comparison','year'=>'Same dates last year','weeks'=>'Same weekdays, 52 weeks earlier'];

function count_period($value) {
    return is_string($value) && isset(COUNT_PERIODS[$value])?$value:'none';
}

function headcount_comparison($state,$from,$to,$filter,$mode,$rows,$options,$events) {
    if ($mode==='none') return null;
    $prior=static function($date) use ($mode) {
        $d=day($date);
        if ($mode==='weeks') return $d->modify('-52 weeks')->format('Y-m-d');
        // Clamp leap day instead of rolling into March.
        return $d->modify($d->format('m-d')==='02-29'?'-1 day -1 year':'-1 year')->format('Y-m-d');
    };
    $start=$prior($from);
    $end=$prior($to);
    $previous=headcount_rows($state,$start,$end,$filter,$events);
    $groups=[];
    foreach ([$rows,$previous] as $period=>$entries) {
        foreach ($entries as $entry) {
            $id=$entry['service'];
            $groups[$id]??=[[],[]];
            if ($entry['count']!==null) $groups[$id][$period][]=$entry['count'];
        }
    }
    $lines=[];
    foreach ($groups as $id=>[$now,$then]) {
        $a=$now?array_sum($now)/count($now):null;
        $b=$then?array_sum($then)/count($then):null;
        $delta=$a!==null && $b!==null?$a-$b:null;
        $lines[]=[$options[$id],$a===null?null:round($a,1),count($now),$b===null?null:round($b,1),count($then),
            $delta===null?null:round($delta,1),$delta!==null && $b>0?round(100*$delta/$b,1):null];
    }
    return compact('start','end','lines');
}

function comparison_text($line) {
    foreach ($line as $i=>$value) {
        if (!$i) continue;
        if ($value===null) $line[$i]='N/A';
        else $line[$i]=($i>=5 && $value>0?'+':'').number_format_i18n($value,in_array($i,[2,4],true)?0:1).($i===6?'%':'');
    }
    return $line;
}

function show_headcount_comparison($comparison,$from,$to) {
    echo '<h3>Year-over-year attendance</h3><p>Average attendance per counted service. Change compares the selected period with last year. A percentage needs a positive average last year.</p>';
    echo '<div class="report-scroll" tabindex="0" role="region" aria-label="Year-over-year attendance"><table class="widefat striped"><thead><tr><th>Service</th>';
    foreach ([['Selected',$from,$to],['Last year',$comparison['start'],$comparison['end']]] as [$label,$start,$end]) {
        echo '<th>'.esc_html($label).'<br><small>'.esc_html(day($start)->format('M j, Y').' – '.day($end)->format('M j, Y')).'</small></th>';
    }
    echo '<th>Change</th></tr></thead><tbody>';
    foreach ($comparison['lines'] as $line) {
        [$name,$current,$n,$past,$m,$change,$percent]=comparison_text($line);
        echo '<tr><th scope="row">'.esc_html($name).'</th>';
        foreach ([[$current,$n],[$past,$m]] as [$avg,$count]) {
            echo '<td>'.($avg==='N/A'?'No counts':'<strong>'.esc_html($avg).'</strong><br><small>'.esc_html($count).' counted</small>').'</td>';
        }
        echo '<td>'.esc_html($change==='N/A'?'N/A':$change.' ('.$percent.')').'</td></tr>';
    }
    echo '</tbody></table></div>';
}

function headcount_report($state,$from,$to,$readonly=true) {
    $options=headcount_options($state);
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
    $mode=count_period($_GET['count_period']??'none');
    echo '</label><label>Compare with';
    dropdown('count_period',COUNT_PERIODS,$mode);
    echo '</label>';
    finish('Apply filters',true);
    if (!$readonly) headcount_import_form($state);
    $events=countable_services($state);
    $rows=headcount_rows($state,$from,$to,$filter,$events);
    $comparison=headcount_comparison($state,$from,$to,$filter,$mode,$rows,$options,$events);
    if (!$rows && empty($comparison['lines'])) {
        echo '<p>No tracked services in this period. In Services, edit each Mass and enable attendance on the tablet.</p></section>';
        return;
    }
    if (!$readonly) export_picker('attendance',['report_view'=>'headcounts','count_service'=>$filter,'count_period'=>$mode]);
    $summary=headcount_summary($rows,$options);
    $recorded=$summary['recorded'];
    $total=$summary['total'];
    echo '<p><strong>'.$recorded.' of '.count($rows).' services counted</strong> · '.number_format_i18n($total).' total attendance';
    if ($recorded) echo ' · '.number_format_i18n($total/$recorded,1).' average per counted service';
    echo '</p><p>Unrecorded services are excluded from averages. A recorded zero counts.</p>';
    if ($comparison) show_headcount_comparison($comparison,$from,$to);
    headcount_chart('Average attendance by service',$summary['averages']);
    headcount_chart('Attendance by date',$summary['timeline'],$readonly?null:function($id,$label,$value) use ($events,$state,$filter,$mode) {
        headcount_editor($id,$label,$value,$events,$state,$filter,$mode);
    });
    echo '</section>';
}

function headcount_summary($rows,$options) {
    $groups=$timeline=[];
    $total=$recorded=0;
    foreach ($rows as $id=>$row) {
        $label=wp_date('D, M j, Y',strtotime($row['date'].' UTC'),new \DateTimeZone('UTC')).' · '.clock_time($row['start']).' · '.$row['name'];
        $timeline[$id]=[$label,$row['count']];
        if ($row['count']===null) continue;
        $groups[$row['service']][]=$row['count'];
        $total+=$row['count'];
        $recorded++;
    }
    $averages=[];
    foreach ($groups as $id=>$counts) {
        $averages[]=[$options[$id].' · '.count($counts).' counted',round(array_sum($counts)/count($counts),1),$options[$id],count($counts)];
    }
    return compact('averages','timeline','recorded','total');
}

function headcount_export($state,$from,$to,$filter,$format,$mode='none') {
    $options=headcount_options($state);
    require_valid(!$filter || isset($options[$filter]),'Choose a tracked service.');
    require_valid(in_array($format,['pdf','xlsx'],true),'Choose PDF or Excel.');
    $events=countable_services($state);
    $rows=headcount_rows($state,$from,$to,$filter,$events);
    $comparison=headcount_comparison($state,$from,$to,$filter,$mode,$rows,$options,$events);
    require_valid($rows || !empty($comparison['lines']),'No tracked services in this period.');
    $report=headcount_summary($rows,$options);
    $report['comparison']=$comparison;
    $report['label']='Service headcounts · '.($options[$filter]??'All tracked services');
    $n=$report['recorded'];
    $report['totals']=['Counted'=>$n.' of '.count($rows),'Total'=>$report['total'],'Average'=>$n?round($report['total']/$n,1):'N/A'];
    if ($format==='pdf') return attendance_pdf($state,$report,$from,$to);

    $sheet=[
        ['Service headcounts',$from,$to],
        ['Service filter',$options[$filter]??'All tracked services'],
        array_keys($report['totals']),array_values($report['totals']),
        ['Missing counts excluded from averages. Recorded zeros included.']
    ];
    $bars=[];
    if ($comparison) {
        $sheet[]=['Last year',$comparison['start'],$comparison['end']];
        $sheet[]=['Service','Selected average','Selected counts','Last year average','Last year counts','Average change','Change (%)'];
        foreach ($comparison['lines'] as $line) $sheet[]=array_map(fn($v)=>$v??'N/A',$line);
    }
    if ($report['averages']) {
        $sheet[]=['Service','Counted services','Average attendance'];
        $first=count($sheet)+1;
        foreach ($report['averages'] as [$label,$average,$name,$count]) $sheet[]=[$name,$count,$average];
        $bars[]='C'.$first.':C'.count($sheet);
    }
    $sheet[]=['Date','Time','Service','Attendance'];
    $first=count($sheet)+1;
    foreach ($rows as $row) $sheet[]=[$row['date'],clock_time($row['start']),$row['name'],$row['count']??'Not recorded'];
    if ($n) $bars[]='D'.$first.':D'.count($sheet);
    return workbook_export($sheet,$bars);
}

function download_headcounts($state,$from,$to,$filter,$format,$mode) {
    $data=headcount_export($state,$from,$to,$filter,$format,$mode);
    nocache_headers();
    header('Content-Type: '.($format==='pdf'?'application/pdf':EXPORT_TYPES['xlsx']));
    header('Content-Disposition: attachment; filename="headcounts-'.$from.'-to-'.$to.'.'.$format.'"');
    echo $data;
    exit;
}

function headcount_editor($id,$label,$value,$events,$state,$filter,$mode) {
        if (!isset($events[$id])) return;
        echo '<details style="max-width:100%;min-width:0"><summary class="button" aria-label="'.esc_attr(($value===null?'Enter count for ':'Edit count for ').$label).'">'.($value===null?'Enter count':'Edit count').'</summary>';
        $fields=function() use ($id,$state,$filter,$mode) {
            hidden('count_period',$mode);
            hidden('count_id',$id);
            hidden('count_revision',headcount_revision($id,$state['headcounts'][$id]??null));
            hidden('count_service',$filter);
        };
        form('headcount');
        $fields();
        echo '<label>People attending<input style="width:9em;max-width:100%" type="number" name="headcount" min="0" max="999999" step="1" inputmode="numeric" required value="'.esc_attr($value??'').'"></label>';
        finish('Save count',true);
        if ($value!==null) {
            form('headcount','Clear this count and mark the service as unrecorded?');
            $fields();
            hidden('clear_count','1');
            finish('Clear count');
        }
        echo '</details>';
}
