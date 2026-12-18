<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function plan_events($state,$plan,$from,$to) {
    return array_filter($state['events'],fn($event)=>($event['plan']??0)===$plan &&
        $event['date'] >= $from && $event['date'] <= $to);
}

function plan_input($state) {
    $name=field('schedule_name',false);
    $from=field('starts',false);
    $to=field('ends',false);
    $roles=array_values(array_intersect(array_keys($state['roles']),(array)($_POST['ministries']??[])));
    $services=array_values(array_intersect(array_keys($state['services']),(array)($_POST['templates']??[])));
    $annual=array_values(array_filter((array)($_POST['annual']??[]),'is_string'));
    $skip=array_values(array_filter((array)($_POST['skip']??[]),'is_string'));
    $services=array_values(array_filter($services,fn($id)=>empty($state['services'][$id]['once'])));
    $annual_mode=field('annual_mode',false)==='schedule'?'schedule':'signup';
    return compact('name','from','to','roles','services','annual','skip','annual_mode');
}

// Build in memory for both preview and final save. Only draft positions without a schedule can move.
function build_plan(&$state,$input) {
    require_valid($input['name']!=='','Give this schedule a name.');
    $range=dates($input['from'],$input['to']);
    $skipped=[];
    if (isset($input['annual'])) {
        $days=[];
        wizard_choices($input,$state,$days);
        $allowed=[];
        foreach ($days as $date=>$day) {
            if (empty($day['annual'])) continue;
            $included=array_intersect_key($day['annual']??[],array_flip($input['annual']));
            foreach ($day['annual'] as $token=>$entry) {
                $input['confirmation'][$date][]=[isset($included[$token])?'Included':'Not selected',$entry['label']];
            }
            foreach ($day['weekly']??[] as $token=>$entry) {
                if (!in_array($entry['service'],$input['services'],true)) continue;
                $omit=$included && in_array($token,$input['skip'],true);
                $input['confirmation'][$date][]=[$omit?'Weekly skipped':'Weekly kept',$entry['label']];
                if ($omit) $skipped[$token]=$entry['label'].' · '.$date;
            }
            if (!$included) continue;
            foreach ($included as $token=>$entry) {
                $allowed[]=$token;
                $input['services'][]=$entry['service'];
            }
        }
        if (!empty($input['confirmation'])) ksort($input['confirmation']);
        require_valid(!array_diff($input['annual'],$allowed),'An annual service changed. Review the annual dates again.');
        $input['skip']=array_keys($skipped);
        $input['services']=array_values(array_unique($input['services']));
    }
    require_valid($input['roles'] && $input['services'],'Choose at least one ministry and one service.');
    $id=$state['next']++;
    $selected=array_flip($input['roles']);
    $templates=['services'=>$state['services'],'events'=>[]];
    $templates['cancellations']=$state['cancellations']??[];
    foreach ($input['services'] as $service) {
        $s=$state['services'][$service];
        if (!empty($s['once'])) {
            foreach (annual_years($s,$input['from'],$input['to']) as $occurrence) {
                $date=$occurrence['once'];
                if ($date<$input['from'] || $date>$input['to']) continue;
                if (isset($input['annual']) && !in_array($service.'@'.$date,$input['annual'],true)) continue;
                generate($templates,$service,dates($date,$date),false);
            }
        } else generate($templates,$service,$range,true);
    }
    $existing=[];
    foreach ($state['events'] as $key=>$e) $existing[$e['service']][$e['date']][]=$key;
    $keys=[];
    $carried=$total=0;
    $usedRoles=$usedServices=[];
    foreach ($templates['events'] as $base=>$e) {
        $slots=array_values(array_filter($e['slots'],fn($slot)=>isset($selected[$slot['role']])));
        if (!$slots) continue;
        if (isset($skipped[$e['service'].'@'.$e['date']])) {
            $usedServices[$e['service']]=true;
            foreach ($slots as $slot) $usedRoles[$slot['role']]=true;
            continue;
        }
        $roles=array_column($slots,'role');
        foreach ($existing[$e['service']][$e['date']]??[] as $oldKey) {
            $old=$state['events'][$oldKey];
            $matched=array_filter($old['slots'],fn($slot)=>in_array($slot['role'],$roles,true));
            if (!$matched) continue;
            $owner=$state['plans'][$old['plan']??0]['name']??'Existing dates';
            require_valid(empty($old['plan']) && !$old['live'],event_title($state,$old)." already has a selected ministry in “{$owner}”. Adjust the dates, ministries or services.");
            require_valid($old['start']===$e['start'] && $old['end']===$e['end'],
                'Existing draft hours differ on '.$e['date'].'. Review Existing dates before continuing.');
            // Keep pre-assignments and the original staffing counts for existing draft roles.
            $moving=array_column($matched,'role');
            $slots=array_merge(array_filter($slots,fn($slot)=>!in_array($slot['role'],$moving,true)),$matched);
            $carried+=count($matched);
            if (isset($old['last_public'])) carry_public_roles($state['events'][$oldKey],$e['last_public'],$moving);
            $remaining=array_diff_key($old['slots'],$matched);
            if ($remaining) $state['events'][$oldKey]['slots']=array_values($remaining);
            else unset($state['events'][$oldKey]);
        }
        $key=$base.'_p'.$id;
        $e['slots']=array_values($slots);
        $e['plan']=$id;
        if (!empty($e['annual'])) $e['signup']=($input['annual_mode']??'signup')==='signup';
        if (!empty($e['annual'])) {
            // Pin the date used by this draft so subsequent rule changes cannot move it.
            $template=$state['services'][$e['service']];
            $year=substr($e['date'],0,4);
            if (!isset(service_years($template)[$year])) {
                $saved=annual_years($template,$e['date'],$e['date']);
                $state['services'][$e['service']]=end($saved)+['years'=>$saved]+$template;
            }
        }
        $state['events'][$key]=$e;
        $keys[]=$key;
        $total+=count($slots);
        $usedServices[$e['service']]=true;
        foreach ($roles as $role) $usedRoles[$role]=true;
    }
    require_valid($keys,'No matching positions in this period. Check the selected weekdays, dates and ministry staffing.');
    foreach ($input['services'] as $service) require_valid(isset($usedServices[$service]),service_label($state['services'][$service]).' has no matching dates or positions. Adjust your selections.');
    foreach ($input['roles'] as $role) require_valid(isset($usedRoles[$role]),$state['roles'][$role].' has no positions in the selected services during this period.');
    ksort($state['events']);
    $state['plans'][$id]=$input;
    $rules=apply_rules($state,$keys);
    return compact('id','keys','total','carried','skipped','rules');
}

function plan_url($id) {
    return add_query_arg('plan',$id,url('schedule'));
}

function period_text($plan) {
    return day($plan['from'])->format('M j, Y').' – '.day($plan['to'])->format('M j, Y');
}

function schedule_has_attendance($event) {
    foreach ($event['slots'] as $slot) if (isset($slot['arrival']) || isset($slot['original'])) return true;
    return false;
}

function clearance_options($state,$events) {
    $options=[];
    foreach ($events as $e) {
        if ($e['live']) continue;
        foreach ($e['slots'] as $slot) {
            $role=$slot['role'];
            $key=$e['service'].'|'.$e['start'].'|'.$role;
            $options[$key]=$state['roles'][$role].' · '.$state['services'][$e['service']]['name'].' · '.clock_time($e['start']);
        }
    }
    natcasesort($options);
    return $options;
}

function rotation_labels($state,$rule) {
    if (isset($rule['teams'])) return array_column($rule['teams'],'team');
    $names=[];
    foreach ($rule['order'] as $id) $names[$id]=$state['people'][$id]['name'];
    return array_values(distinct_minister_labels($names));
}

function clearance_form($state,$events,$from,$to) {
    $options=clearance_options($state,$events);
    if (!$options) return;
    echo '<details class="screen-only" style="grid-column:1/-1"><summary>Clear by ministry and service time</summary>';
    form('clear_service');
    echo '<label>Ministry · service · start time';
    dropdown('target_service',[''=>'Choose a ministry and service']+$options);
    echo '</label><div class="line">';
    input('From','clear_from',$from,'date',true);
    input('Through','clear_to',$to,'date',true);
    echo '</div><label>What should happen?';
    dropdown('clear_mode',['empty'=>'Clear assignments and keep positions','rules'=>'Clear and reapply matching pre-assignments and rotations','remove'=>'Remove positions for a separate schedule']);
    echo '</label>';
    foreach ($state['rules']??[] as $id=>$rule) {
        if (!$rule['active'] || $rule['pattern']!=='rotation') continue;
        $turns=rotation_turns($state,$rule);
        $labels=rotation_labels($state,$rule);
        $choices=[];
        foreach ($labels as $index=>$label) $choices[$index+1]=$label;
        $targets=[];
        foreach ($events as $event) {
            $date=$event['date'];
            $target=$event['service'].'|'.$event['start'].'|'.$rule['role'];
            if ($event['service']!==$rule['service'] || $event['live'] || !isset($turns[$date],$options[$target]) ||
                !in_array($rule['role'],array_column($event['slots'],'role'),true)) continue;
            $turn=$turns[$date];
            $targets[$target][$date]=is_array($turn)?$turn['team']:$labels[array_search($turn,$rule['order'],true)];
        }
        if (!$targets) continue;
        echo '<div hidden data-turns="'.esc_attr(wp_json_encode($targets)).'"><label>'.(isset($rule['teams'])?'Starting team':'Starting minister');
        dropdown("restart[$id]",[0=>'Continue current rotation']+$choices);
        echo '</label><p data-turn-note></p></div>';
    }
    echo '<p>Includes imported and pinned assignments, substitute requests and rotation openings. Published dates and attendance are protected. Review the affected dates before confirming.</p>';
    finish('Review changes');
    echo '</details>';
}

function clear_service_positions(&$state,$keys,$from,$to) {
    $start=field('clear_from');
    $end=field('clear_to');
    dates($start,$end);
    require_valid($start>=$from && $end<=$to,'Choose dates within the open schedule.');
    $target=field('target_service',false);
    $mode=field('clear_mode');
    $options=clearance_options($state,array_intersect_key($state['events'],array_flip($keys)));
    require_valid(isset($options[$target]) && in_array($mode,['empty','rules','remove'],true),'Choose a ministry and service in this draft.');
    [$service,$time,$role]=explode('|',$target);
    $role=(int)$role;
    $matching=$lines=[];
    $count=$assigned=0;
    foreach ($keys as $key) {
        $e=$state['events'][$key];
        if ($e['date']<$start || $e['date']>$end || $e['service']!==(int)$service || $e['start']!==$time ||
            !in_array($role,array_column($e['slots'],'role'),true)) continue;
        require_valid(!$e['live'] && !schedule_has_attendance($e),'Protected service on '.$e['date'].'. Choose draft dates without attendance, or reopen published dates first.');
        require_valid($mode!=='rules' || empty($e['signup']),'Volunteer-only dates cannot use pre-assignments.');
        $matching[]=$key;
    }
    require_valid($matching,'No matching draft positions in this date range.');
    $starts=[];
    if ($mode==='rules') {
        $active=array_filter($state['rules']??[],fn($r)=>$r['active'] && $r['service']===(int)$service && $r['role']===$role);
        $found=false;
        foreach ($matching as $key) foreach ($active as $r) {
            if (matches_rule($r,$state['services'][$service],$state['events'][$key]['date'])) $found=true;
        }
        require_valid($found,'No active pre-assignment matches these dates. Set up the rotation in Pre-assignments first.');
        foreach ((array)($_POST['restart']??[]) as $id=>$value) {
            if ((string)$value==='0') continue;
            $rule=$active[$id]??[];
            require_valid(($rule['pattern']??'')==='rotation' && is_scalar($value) && ctype_digit((string)$value),'Choose a matching rotation.');
            $labels=rotation_labels($state,$rule);
            $index=(int)$value-1;
            $dates=array_intersect_key(rotation_turns($state,$rule),array_flip(array_map(fn($key)=>$state['events'][$key]['date'],$matching)));
            $first=array_key_first($dates);
            require_valid($first && isset($labels[$index]),'Choose a rotation member and matching date range.');
            $state['rules'][$id]['restarts'][$first]=$index;
            $starts[]=$first.' · Start with '.$labels[$index];
        }
    }
    foreach ($matching as $key) {
        $e=$state['events'][$key];
        $names=[];
        foreach ($e['slots'] as $i=>$slot) {
            if ($slot['role']!==$role) continue;
            $count++;
            if ($slot['who']) $assigned++;
            $names[]=($state['people'][$slot['who']]['name']??'Open').(!empty($slot['request'])?' (sub requested)':'');
            if ($mode==='remove') unset($e['slots'][$i]);
            else $e['slots'][$i]=['role'=>$role,'who'=>0,'manual'=>false];
        }
        $lines[]=$e['date'].' · '.implode(', ',$names);
        unset($e['invites'][$role]);
        $e['slots']=array_values($e['slots']);
        if ($e['slots']) $state['events'][$key]=$e;
        else unset($state['events'][$key]);
    }
    $summary=$options[$target]."\n".count($matching)." service dates · $count positions · $assigned assigned\n\n".implode("\n",$lines);
    $action=$mode==='remove'?'Remove positions':'Clear assignments';
    if ($mode==='rules') {
        $action='Clear and reapply';
        if ($starts) $summary.="\n\n".implode("\n",$starts)."\nFuture turns follow this order until the next saved restart. Existing assignments outside this range will not change.";
        $review=apply_rules($state,$matching,true,$role);
        $summary.="\n\nNew assignments and openings\n".implode("\n",array_merge($review['applied'],$review['skipped']));
        $summary.="\nDates without a matching rule will remain open.";
    }
    $summary.="\n\nOther ministries and service times will stay unchanged.";
    return compact('summary','action','count');
}

function delete_schedule(&$state,$id) {
    require_valid($id && isset($state['plans'][$id]) && field('confirm_delete',false)===(string)$id,'Review the schedule before deleting it.');
    $keys=[];
    foreach ($state['events'] as $key=>$event) {
        if (($event['plan']??0)!==$id) continue;
        require_valid(!$event['live'],'Reopen the schedule before deleting it.');
        require_valid(!schedule_has_attendance($event),'Schedules with attendance cannot be deleted.');
        $keys[]=$key;
    }
    foreach ($keys as $key) unset($state['events'][$key]);
    unset($state['plans'][$id],$state['acknowledgments'][$id]);
    return 'Schedule deleted, including '.count($keys).' service dates and their assignments.';
}

function deletion_link($id) {
    return '<a class="button sv-delete-schedule" href="'.esc_url(add_query_arg('delete_schedule',$id,url('schedule'))).'">Delete schedule</a>';
}

function review_schedule_deletion($state,$id) {
    $plan=$state['plans'][$id];
    $live=$attendance=$count=$filled=$total=0;
    foreach ($state['events'] as $event) {
        if (($event['plan']??0)!==$id) continue;
        $count++;
        $live+=(int)$event['live'];
        $attendance+=(int)schedule_has_attendance($event);
        $filled+=count(array_filter(array_column($event['slots'],'who')));
        $total+=count($event['slots']);
    }
    echo '<section><h2>Delete schedule?</h2><h3>'.esc_html($plan['name']).'</h3><p>'.esc_html(period_text($plan)).'</p>';
    echo '<p>'.$count.' service dates · '.$total.' positions · '.$filled.' assigned</p>';
    if ($attendance) echo '<p role="alert">This schedule has attendance records and cannot be deleted.</p>';
    elseif ($live) echo '<p>This schedule is published. Open it and select Reopen schedule before deleting. Reopening hides services and clears substitute requests.</p>';
    else {
        echo '<p>This removes these dates and assignments. Eligible future dates can be recovered as drafts from version history. Ministers previously published for upcoming dates will receive release emails unless sending is paused. Service templates, ministers, recurring rules and other schedules stay in place. Ungrouping instead keeps assignments and can still block an import.</p>';
        form('delete_schedule','Delete “'.$plan['name'].'” and all '.$count.' service dates?');
        hidden('plan',$id);
        echo '<label><input required type="checkbox" name="confirm_delete" value="'.(int)$id.'"> I want to delete this schedule and its assignments.</label>';
        finish('Delete schedule');
    }
    echo '<p><a href="'.esc_url(plan_url($id)).'">Open schedule</a> · <a href="'.esc_url(url('schedule')).'">Back to schedules</a></p></section>';
}

function schedule_home($state,$from,$to) {
    emergency_history($state);
    global $parish_context;
    if (isset($_GET['versions'])) {
        versions_screen($state,absint($_GET['versions']));
        return;
    }
    $delete=absint($_GET['delete_schedule']??0);
    if ($delete && isset($state['plans'][$delete])) {
        review_schedule_deletion($state,$delete);
        return;
    }
    if (isset($_GET['wizard'])) {
        plan_wizard($state,$from,$to);
        return;
    }
    if (isset($_GET['plan'])) {
        $id=absint($_GET['plan']);
        $plan=$state['plans'][$id]??null;
        if (!$id || $plan) {
            $parish_context['plan']=$id;
            if ($plan) {
                $from=$parish_context['from']=$plan['from'];
                $to=$parish_context['to']=$plan['to'];
            }
            echo '<div class="actions screen-only"><a href="'.esc_url(url('schedule')).'">← All schedules</a></div>';
            ack_report($state,null,$id);
            schedule($state,$from,$to,$id);
            return;
        }
    }
    echo '<section class="plan-list"><div class="plan-title"><h2>Schedules</h2><a class="button button-primary button-hero" href="'.esc_url(add_query_arg('wizard',1,url('schedule'))).'">+ Create schedule</a></div>';
    $plans=$state['plans']??[];
    uasort($plans,fn($a,$b)=>strcmp($b['from'],$a['from']));
    if (!$plans) echo '<h3>What are you scheduling?</h3><p>Create separate schedules for Mass, the Sharing Shed or nursing home visits. Each can have its own dates, staffing and publication status.</p>';
    $stats=[];
    foreach ($state['events'] as $e) {
        $id=$e['plan']??0;
        $stats[$id]??=[0,0,0,0];
        $stats[$id][0]++;
        $stats[$id][1]+=(int)$e['live'];
        foreach ($e['slots'] as $slot) {
            $stats[$id][2]++;
            if ($slot['who']) $stats[$id][3]++;
        }
    }
    foreach ($plans as $id=>$plan) {
        [$count,$live,$total,$filled]=$stats[$id]??[0,0,0,0];
        $status=!$live?'Draft':($count===$live?'Published':'Partially published');
        $labels=array_intersect_key($state['roles'],array_flip($plan['roles']));
        echo '<article class="plan-row"><div><a href="'.esc_url(plan_url($id)).'">'.esc_html($plan['name']).'</a> <small>'.esc_html($status).'</small><p>'.esc_html(period_text($plan)).'</p>'.esc_html(implode(' · ',$labels)).'</div>';
        echo '<div><b>'.$filled.' of '.$total.' filled</b><progress max="'.max(1,$total).'" value="'.$filled.'"></progress>'.$count.' services</div>';
        echo '<div><a class="button" href="'.esc_url(plan_url($id)).'">Open schedule</a> <a class="button" href="'.esc_url(add_query_arg(['wizard'=>1,'copy'=>$id],url('schedule'))).'">Reuse settings</a> '.deletion_link($id).'</div></article>';
    }
    $archives=array_diff_key($state['schedule_versions']??[],$plans);
    if ($archives) {
        echo '<details><summary>Removed schedules · Version history</summary>';
        foreach ($archives as $id=>$entries) {
            $last=reset($entries);
            if ($last) echo '<p><a href="'.esc_url(versions_url($id)).'">'.esc_html($last['plan']['name'].' · '.period_text($last['plan'])).'</a></p>';
        }
        echo '</details>';
    }
    echo '</section><div class="actions"><a href="'.esc_url(add_query_arg(compact('from','to'),plan_url(0))).'">Existing dates outside schedules ('.($stats[0][0]??0).')</a> · <a target="_blank" rel="noopener" href="'.esc_url(kiosk_url()).'">Open service sign-in ↗</a> · <a target="_blank" rel="noopener" href="'.esc_url(kiosk_url('',true)).'">Try sign-in demo ↗</a></div>';
}
