<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function attendance_rows($state,$from,$to,$role,$now) {
    $rows=[];
    $events=array_filter($state['events'],fn($event)=>$event['live'] && $event['date']>=$from && $event['date']<=$to);
    $arrivals=[];
    foreach ($events as $event) {
        foreach ($event['slots'] as $slot) {
            if (!empty($slot['arrival'])) $arrivals[$event['service']][$event['date']][$slot['who']]=true;
        }
    }
    foreach ($events as $event) {
        $ended=$event['date'].' '.$event['end'] <= $now;
        $present=$arrivals[$event['service']][$event['date']]??[];
        foreach ($event['slots'] as $slot) {
            if ($role && $slot['role']!==$role) continue;
            $scheduled=$slot['original']??$slot['who'];
            $served=!empty($slot['arrival'])?$slot['who']:0;
            $fill=$served && $served!==$scheduled;
            $absent=$ended && $scheduled && !isset($present[$scheduled]);
            if ($fill) $status='Fill-in';
            elseif ($served) $status='Served';
            elseif (!$scheduled) $status=$ended?'Unfilled':'Open';
            elseif ($absent) $status='No-show';
            else $status=$ended?'Unfilled':'Pending';
            $rows[]=[
                'date'=>$event['date'],'start'=>$event['start'],'service'=>$event['service'],
                'role'=>$slot['role'],'scheduled'=>$scheduled,'served'=>$served,
                'fill'=>$fill,'absent'=>$absent,'status'=>$status,'arrival'=>$slot['arrival']??0
            ];
        }
    }
    return $rows;
}

function attendance_report($state,$from,$to,$role,$minister,$now=null) {
    require_valid(!$role || isset($state['roles'][$role]));
    require_valid(!$minister || isset($state['people'][$minister]));
    $rows=[];
    $totals=['Scheduled'=>0,'Served'=>0,'Fill-ins'=>0,'No-shows'=>0];
    foreach (attendance_rows($state,$from,$to,$role,$now??current_time('Y-m-d H:i')) as $row) {
        $scheduled=$row['scheduled'] && (!$minister || $minister===$row['scheduled']);
        $served=$row['served'] && (!$minister || $minister===$row['served']);
        if ($minister && !$scheduled && !$served) continue;
        if ($scheduled) $totals['Scheduled']++;
        if ($served) $totals['Served']++;
        if ($served && $row['fill']) $totals['Fill-ins']++;
        if ($scheduled && $row['absent']) $totals['No-shows']++;
        if ($minister && !$served && $row['fill']) $row['status']='Covered by another minister';
        $rows[]=$row;
    }
    $label=($minister?$state['people'][$minister]['name']:'All ministers').' · '.($state['roles'][$role]??'All ministries');
    return compact('label','totals','rows');
}

function ministry_attendance_state($state,$role,$from,$to) {
    $people=[];
    foreach ($state['people'] as $id=>$p) if (in_array($role,$p['roles'],true)) $people[$id]=true;
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || $event['date']<$from || $event['date']>$to) {
            unset($state['events'][$key]);
            continue;
        }
        $slots=array_filter($event['slots'],fn($slot)=>$slot['role']===$role);
        if (!$slots) { unset($state['events'][$key]); continue; }
        $state['events'][$key]['slots']=$slots;
        foreach ($slots as $slot) {
            $people[$slot['who']]=true;
            $people[$slot['original']??0]=true;
        }
    }
    $state['roles']=[$role=>$state['roles'][$role]];
    $state['people']=array_intersect_key($state['people'],$people);
    return $state;
}

function scoped_attendance($state,$scope,$from,$to) {
    $options=array_intersect_key($state['roles'],$scope);
    if (!$options) { echo '<p>No ministries are available for this report.</p>'; return; }
    $role=absint($_GET['ministry']??0);
    if (!isset($options[$role])) $role=array_key_first($options);
    attendance_screen(ministry_attendance_state($state,$role,$from,$to),$from,$to,$scope[$role]!=='edit',$options);
}

function scoped_attendance_export($state) {
    $role=absint(field('ministry'));
    $scope=ministry_section_access($state,'attendance');
    require_valid(($scope[$role]??'')==='edit' && field('dataset')==='attendance','You cannot export this report.');
    $from=field('from');
    $to=field('to');
    dates($from,$to);
    $filtered=ministry_attendance_state($state,$role,$from,$to);
    update_roster($filtered,'export',$from,$to);
    exit;
}

function workload_report($state,$from,$to,$role,$minister) {
    require_valid(!$role || isset($state['roles'][$role]));
    require_valid(!$minister || isset($state['people'][$minister]));
    $groups=[];
    $empty=['scheduled'=>0,'served'=>0,'fills'=>0,'opportunities'=>0,'share'=>0.0];
    foreach ($state['people'] as $id=>$person) {
        if (!$person['active']) continue;
        foreach ($person['roles'] as $r) {
            if ((!$role || $role===$r) && isset($state['roles'][$r])) $groups[$r][$id]=$empty;
        }
    }
    $roster=$groups;
    foreach ($state['events'] as $event) {
        if (!$event['live'] || $event['date']<$from || $event['date']>$to) continue;
        $assigned=[];
        foreach ($event['slots'] as $slot) {
            $r=$slot['role'];
            if ($role && $role!==$r) continue;
            $assigned[$r]??=[];
            $id=$slot['original']??$slot['who'];
            if ($id) {
                $groups[$r][$id]??=$empty;
                $groups[$r][$id]['scheduled']++;
                $assigned[$r][$id]=true;
            }
            if (!empty($slot['arrival']) && $slot['who']) {
                $groups[$r][$slot['who']]??=$empty;
                $groups[$r][$slot['who']]['served']++;
                if ($slot['who']!==$id) $groups[$r][$slot['who']]['fills']++;
            }
        }
        foreach ($assigned as $r=>$pool) {
            $filled=count($pool);
            foreach ($roster[$r]??[] as $id=>$_) {
                if (eligible_for_service($state,$state['people'][$id],$event,$r,[])) $pool[$id]=true;
            }
            foreach ($pool as $id=>$_) {
                $groups[$r][$id]['opportunities']++;
                $groups[$r][$id]['share']+=$filled/count($pool);
            }
        }
    }
    $rows=[];
    $totals=['Scheduled'=>0,'Served'=>0,'Fill-ins'=>0,'Above share'=>0];
    foreach ($groups as $r=>$members) {
        foreach ($members as $id=>$counts) {
            if ($minister && $id!==$minister) continue;
            $gap=round($counts['scheduled']-$counts['share'],2);
            $status=!$counts['opportunities']?'No opportunities':($gap>=1?'Above share':($gap<=-1?'Below share':($counts['scheduled']?'Near share':'Unscheduled')));
            $totals['Scheduled']+=$counts['scheduled'];
            $totals['Served']+=$counts['served'];
            $totals['Fill-ins']+=$counts['fills'];
            if ($status==='Above share') $totals['Above share']++;
            $rows[]=['ministry'=>$state['roles'][$r],'name'=>$state['people'][$id]['name']??'Former minister',
                'opportunities'=>$counts['opportunities'],'scheduled'=>$counts['scheduled'],'share'=>round($counts['share'],2),
                'gap'=>$gap,'served'=>$counts['served'],'fills'=>$counts['fills'],'status'=>$status];
        }
    }
    usort($rows,static fn($a,$b)=>strnatcasecmp($a['ministry'],$b['ministry']) ?: $b['gap']<=>$a['gap'] ?: strnatcasecmp($a['name'],$b['name']));
    $label=($minister?$state['people'][$minister]['name']:'All ministers').' · '.($state['roles'][$role]??'All ministries');
    return compact('rows','totals','label','from','to')+['workload'=>true];
}

const WORKLOAD_HEADERS=['Ministry','Minister','Opportunities','Scheduled','Equal share','Difference','Served','Fill-ins','Workload'];

function selected_attendance_report($state,$from,$to) {
    $role=absint(field('ministry'));
    $minister=absint(field('minister'));
    return field('report_view',false)==='workload'?workload_report($state,$from,$to,$role,$minister):attendance_report($state,$from,$to,$role,$minister);
}

function workload_table($rows) {
    echo '</div><p>Each published service counts once per ministry. Equal share divides scheduled positions among assigned ministers and other active members who match current preferences, available dates and certification rules. Opportunities include services with open positions.</p>';
    echo '<p>Above or below share means a difference of at least one assignment. Use this as a guide. Past availability may have changed, and the estimate ignores competing assignments, rotations and team arrangements. Served includes recorded fill-ins.</p>';
    if (!$rows) { echo '<p>No ministers match these filters.</p></section>'; return; }
    echo '<div class="report-scroll" tabindex="0" role="region" aria-label="Attendance results"><table class="widefat striped"><thead><tr>';
    foreach (WORKLOAD_HEADERS as $heading) echo '<th scope="col">'.esc_html($heading).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $key=>$value) {
            $text=esc_html((string)$value);
            echo '<td>'.($key==='status'?'<b>'.$text.'</b>':$text).'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></section>';
}

function attendance_screen($state,$from,$to,$readonly=false,$ministries=null) {
    if ($ministries===null) {
        $view=$_GET['report_view']??'attendance';
        echo '<p>';
        foreach (['attendance'=>'Minister attendance','headcounts'=>'Service headcounts','trends'=>'Multi-year trends'] as $key=>$label) {
            if ($view===$key || ($key==='attendance' && $view==='workload')) continue;
            $target=add_query_arg(['report_view'=>$key,'from'=>$from,'to'=>$to],url('attendance'));
            echo '<a class="button" href="'.esc_url($target).'">'.$label.'</a> ';
        }
        echo '</p>';
        if ($view==='trends') return headcount_trends($state);
        if ($view==='headcounts') return headcount_report($state,$from,$to,$readonly);
        if (!$readonly) sign_in_sheet_form($state);
    }
    $role=$ministries?array_key_first($state['roles']):absint($_GET['ministry']??0);
    if (!isset($state['roles'][$role])) $role=0;
    $minister=absint($_GET['minister']??0);
    if (!isset($state['people'][$minister])) $minister=0;
    $options=[];
    foreach ($state['people'] as $id=>$person) $options[$id]=$person['name'];
    sort_minister_options($options,$state['people']);
    $workload=($_GET['report_view']??'')==='workload';
    $report=$workload?workload_report($state,$from,$to,$role,$minister):attendance_report($state,$from,$to,$role,$minister);
    $rows=$report['rows'];
    echo '<section class="attendance"><h2>'.($workload?'Scheduling fairness &amp; workload':'Attendance report').'</h2><form method="get" class="line">';
    if (!empty($GLOBALS['sv_schedule_front'])) manager_query_fields();
    else hidden('page','parish-roster');
    hidden('tab','attendance');
    echo '<label>Report';
    dropdown('report_view',['attendance'=>'Attendance report','workload'=>'Fairness & workload'],$workload?'workload':'attendance');
    echo '</label>';
    input('From','from',$from,'date',true);
    input('Through','to',$to,'date',true);
    echo '<label>Ministry';
    dropdown('ministry',$ministries??([0=>'All ministries']+$state['roles']),$role);
    echo '</label><label>Minister';
    dropdown('minister',[0=>'All ministers']+$options,$minister);
    echo '</label>';
    finish('Apply filters',true);
    echo '<p>'.esc_html($report['label'].' · '.day($from)->format('M j, Y').' – '.day($to)->format('M j, Y')).'</p>';
    if (!$readonly) export_picker('attendance',['minister'=>$minister,'ministry'=>$role,'report_view'=>$workload?'workload':'attendance'],(bool)$ministries);
    echo '<div class="metrics">';
    foreach ($report['totals'] as $label=>$total) {
        echo '<div><b>'.$total.'</b>'.esc_html($label).'</div>';
    }
    if ($workload) return workload_table($rows);
    if (!$rows) {
        echo '</div><p>No published positions match these filters.</p></section>';
        return;
    }
    echo '</div><p>Counts are per position. Served includes fill-ins. A no-show means the scheduled minister had no recorded sign-in at that service when it ended. Check for missed sign-ins before following up.</p>';
    echo '<div class="report-scroll" tabindex="0" role="region" aria-label="Attendance results"><table class="widefat striped"><thead><tr><th>Service</th><th>Ministry</th><th>Scheduled</th><th>Actually served</th><th>Outcome</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $date=day($row['date'])->format('D, M j, Y').' · '.clock_time($row['start']);
        echo '<tr><td>'.esc_html($state['services'][$row['service']]['name']).'<small>'.esc_html($date).'</small></td>';
        echo '<td>'.esc_html($state['roles'][$row['role']]).'</td><td>'.esc_html($state['people'][$row['scheduled']]['name']??'Open position');
        if ($row['absent']) echo '<strong>No-show</strong>';
        echo '</td><td>'.esc_html($state['people'][$row['served']]['name']??'—');
        if ($row['arrival']) echo '<small>Signed in '.esc_html(wp_date('g:i a',$row['arrival'])).'</small>';
        echo '</td><td>'.esc_html($row['status']).'</td></tr>';
    }
    echo '</tbody></table></div></section>';
}
