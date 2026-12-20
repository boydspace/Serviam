<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const RULE_PATTERNS=['all'=>'Every occurrence','rotation'=>'Minister rotation','ordinal'=>'Selected weeks of the month','fortnight'=>'Every other week'];

function rule_names($people,$rule) {
    if (isset($rule['teams'])) return implode(' → ',array_map(fn($group)=>rule_names($people,$group),$rule['teams']));
    if (isset($rule['team'])) return $rule['team'].' · '.implode(', ',array_map(fn($id)=>$people[$id]['name'],$rule['members']));
    $ids=$rule['pattern']==='rotation'?$rule['order']:[$rule['person']];
    return implode(' → ',array_map(fn($id)=>$people[$id]['name'],$ids));
}

function rule_roles($service) {
    $needs=$service['needs']+($service['alt_needs']??[]);
    foreach (service_years($service) as $year) $needs+=$year['needs'];
    return array_keys($needs);
}

function rule_available($state,$id,$service,$role) {
    $p=$state['people'][$id]??[];
    return !empty($p['active']) && in_array($role,$p['roles'],true)
        && preference($p,$service,$role,!empty($state['services'][$service]['once']),$state['annual_default']??0)>0;
}

function read_team($state,$role,$name,$ids) {
    $team=is_string($name)?sanitize_text_field(wp_unslash($name)):'';
    require_valid($team!=='' && strlen($team)<=150,'Enter a name for each team (up to 150 bytes).');
    $members=[];
    foreach ((array)$ids as $value) {
        require_valid(is_scalar($value) && ctype_digit((string)$value));
        $member=(int)$value;
        $m=$state['people'][$member]??[];
        require_valid(!empty($m['active']) && in_array($role,$m['roles'],true),'Every team member must be active and qualified for this ministry.');
        $members[$member]=$member;
    }
    $members=array_values($members);
    require_valid(count($members)>=2,'Select at least two members for each team.');
    return compact('team','members');
}

function change_rule(&$state,$op) {
    $rules=$state['rules']??[];
    $id=selection($rules);
    if ($op==='remove_rule') {
        require_valid($id);
        unset($state['rules'][$id]);
        return 'Pre-assignment removed. Existing schedules are unchanged.';
    }
    if ($op==='toggle_rule') {
        require_valid($id);
        $state['rules'][$id]['active']=!$rules[$id]['active'];
        return $rules[$id]['active']?'Pre-assignment paused.':'Pre-assignment resumed.';
    }
    $service=absint(field('service'));
    $role=absint(field('role'));
    $pattern=field('pattern');
    $order=[];
    if (field('unit',false)==='team') {
        if ($pattern==='rotation') {
            $teams=[];
            foreach ((array)($_POST['teams']??[]) as $group) {
                $entry=read_team($state,$role,$group['name']??'', $group['members']??[]);
                $key=strtolower($entry['team']);
                require_valid(!isset($teams[$key]),'Give each team a different name.');
                $teams[$key]=$entry;
            }
            require_valid(count($teams)>=2,'Choose at least two teams to rotate.');
            $teams=array_values($teams);
            $team=implode(' → ',array_column($teams,'team'));
            $members=array_values(array_unique(array_merge(...array_column($teams,'members'))));
        } else {
            ['team'=>$team,'members'=>$members]=read_team($state,$role,$_POST['team_name']??'',$_POST['team_members']??[]);
        }
        $person=$members[0];
    } elseif ($pattern==='rotation') {
        foreach ((array)($_POST['rotation']??[]) as $value) {
            require_valid(is_scalar($value) && ctype_digit((string)$value));
            require_valid((int)$value>0,'Choose a minister for every turn or remove the empty row.');
            $order[]=(int)$value;
        }
        require_valid(count($order)>=2 && count(array_unique($order))===count($order),'Choose at least two different ministers, each listed once.');
        foreach ($order as $member) {
            $m=$state['people'][$member]??null;
            require_valid(!empty($m['active']) && in_array($role,$m['roles'],true),'Everyone in the rotation must be active and qualified for this ministry.');
        }
        $person=$order[0];
    } else $person=absint(field('person'));
    $s=$state['services'][$service]??null;
    $p=$state['people'][$person]??null;
    require_valid($s && isset($state['roles'][$role]) && in_array($role,rule_roles($s),true),'Choose a ministry staffed at this service.');
    require_valid($p && $p['active'] && in_array($role,$p['roles'],true),'Choose an active minister qualified for this ministry.');
    require_valid(isset(RULE_PATTERNS[$pattern]));
    foreach ($members??($order?:[$person]) as $member) {
        require_valid(rule_available($state,$member,$service,$role),'A selected minister is unavailable for this service and ministry. Choose another minister.');
    }
    $start=field('rule_from',false);
    $end=field('rule_to',false);
    if ($start!=='') day($start);
    if ($end!=='') day($end);
    require_valid(!$end || !$start || $start<=$end,'The end date must be on or after the start date.');
    $weeks=[];
    if ($pattern==='ordinal' || ($pattern==='rotation' && isset($_POST['rotation_weeks']))) {
        $selected=$_POST[$pattern==='rotation'?'rotation_weeks':'weeks']??[];
        require_valid(is_array($selected) && count(array_filter($selected,'is_scalar'))===count($selected));
        $weeks=array_values(array_intersect(array_keys(ORDINALS),$selected));
        require_valid($weeks,'Select at least one week of the month.');
    }
    if ($pattern==='fortnight') {
        require_valid($start!=='','Choose the first service date for the two-week cycle.');
        require_valid(empty($s['once']) && matches_recurrence($s,day($start)),'Start the two-week cycle on a date when this service occurs.');
    }
    $rule=compact('service','role','person','pattern','weeks','start','end');
    if (isset($team)) {
        $capacity=max($s['needs'][$role]??0,$s['alt_needs'][$role]??0);
        foreach (service_years($s) as $year) $capacity=max($capacity,$year['needs'][$role]??0);
        $size=isset($teams)?max(array_map('count',array_column($teams,'members'))):count($members);
        require_valid($size<=$capacity,'This service has at most '.$capacity.' positions for this ministry. Increase the number in Services or choose fewer members.');
        $rule+=compact('team','members');
    }
    if ($pattern==='rotation') {
        require_valid($start!=='','Choose a start date for the rotation.');
        if (isset($teams)) $rule['teams']=$teams;
        else $rule['order']=$order;
    }
    foreach ($rules as $key=>$other) {
        require_valid($key===$id || isset($other['team'])!==isset($rule['team']) || array_intersect_key($other,$rule)!=$rule,'This pre-assignment already exists.');
    }
    $old=$rules[$id]??[];
    if (!empty($old['restarts']) && $pattern==='rotation' && $old['service']===$service && $old['role']===$role &&
        ($old['order']??array_column($old['teams'],'team'))===($rule['order']??array_column($rule['teams'],'team'))) {
        $rule['restarts']=$old['restarts'];
    }
    $state['rules'][$id?:$state['next']++]=$rule+['active'=>$rules[$id]['active']??true];
    return 'Pre-assignment saved for new schedules.';
}

function matches_rule($rule,$service,$date) {
    if (!$rule['active'] || ($rule['start'] && $date<$rule['start']) || ($rule['end'] && $date>$rule['end'])) return false;
    $kind=$rule['pattern'];
    if ($kind==='rotation') $kind=empty($rule['weeks'])?'all':'ordinal';
    if ($kind==='all') return true;
    $d=day($date);
    return matches_recurrence(['kind'=>$kind,'day'=>(int)$d->format('w'),
        'anchor'=>$rule['start'],'weeks'=>$rule['weeks'],'sunday_weekend'=>$service['sunday_weekend']??false],$d);
}

// Derive turns from scheduled dates so previews and repeated applications never advance a cursor.
function rotation_turns($state,$rule) {
    $dates=[];
    foreach ($state['events'] as $event) {
        if ($event['service']!==$rule['service'] || !empty($event['signup'])) continue;
        if (!matches_rule($rule,$state['services'][$rule['service']],$event['date'])) continue;
        if (in_array($rule['role'],array_column($event['slots'],'role'),true)) $dates[$event['date']]=true;
    }
    foreach ($state['cancellations']??[] as $record) {
        if ($record['service']===$rule['service'] && in_array($rule['role'],$record['rotation_roles'],true)
            && matches_rule($rule,$state['services'][$rule['service']],$record['date'])) $dates[$record['date']]=true;
    }
    ksort($dates);
    $index=0;
    $order=$rule['teams']??$rule['order'];
    foreach ($dates as $date=>$_) {
        $index=$rule['restarts'][$date]??$index;
        $dates[$date]=$order[$index++ % count($order)];
    }
    return $dates;
}

// Plan every placement before committing any of them, including draft replacements.
function place_team(&$state,$key,$event,$rule,&$busy,$reapply,&$applied,&$skipped) {
    $role=$rule['role'];
    $date=$event['date'];
    $label=event_title($state,$event).' · '.$state['roles'][$role].' · '.$rule['team'];
    $existing=$free=$replace=[];
    $matching=false;
    foreach ($state['events'][$key]['slots'] as $i=>$slot) {
        if ($slot['role']!==$role) continue;
        $matching=true;
        if (!empty($slot['arrival']) || !empty($slot['rotation_open'])) continue;
        if (!$slot['who']) $free[]=$i;
        elseif (in_array($slot['who'],$rule['members'],true)) $existing[$slot['who']]=$i;
        elseif ($reapply && !$slot['manual'] && empty($slot['recurring'])) $replace[]=$i;
    }
    if (!$matching) return;
    $targets=array_merge($free,$replace);
    $placements=[];
    foreach ($rule['members'] as $id) {
        if (isset($existing[$id])) continue;
        $p=$state['people'][$id];
        if (!eligible_for_service($state,$p,$event,$role,$busy[$id][$date]??[])) {
            $skipped[]=$label.' — Team skipped because '.$p['name'].' cannot serve.';
            return;
        }
        if (!$targets) {
            $skipped[]=$label.' — Not enough positions for the whole team.';
            return;
        }
        $placements[$id]=array_shift($targets);
    }
    foreach ($placements+$existing as $id=>$i) {
        $slot=&$state['events'][$key]['slots'][$i];
        $old=$slot['who'];
        $text=$label.' · '.$state['people'][$id]['name'];
        if ($old===$id) {
            if (!$slot['manual']) {
                $slot['manual']=$slot['recurring']=true;
                $applied[]=$text.' — Pin current assignment';
            }
        } else {
            if ($old) {
                $busy[$old][$date]=array_filter($busy[$old][$date]??[],fn($c)=>$c['key']!==$key || $c['index']!==$i);
                $text.=' — Replaces auto-filled '.$state['people'][$old]['name'];
            }
            $slot=['role'=>$role,'who'=>$id,'manual'=>true,'recurring'=>true];
            $busy[$id][$date][]=commitment($event,$role,$key,$i);
            $applied[]=$text;
        }
        unset($slot);
    }
}

function apply_rules(&$state,$keys,$reapply=false,$onlyRole=null) {
    $applied=$skipped=$byService=[];
    foreach ($state['rules']??[] as $ruleId=>$rule) {
        if (!$rule['active'] || ($onlyRole!==null && $rule['role']!==$onlyRole)) continue;
        if ($rule['pattern']==='rotation') {
            $rule['turns']=rotation_turns($state,$rule);
            $rule['rotationId']=$ruleId;
        }
        $byService[$rule['service']][]=$rule;
    }
    if (!$byService) return compact('applied','skipped');
    [$busy]=workload($state);
    foreach ($keys as $key) {
        $event=$state['events'][$key];
        $event['annual_default']=$state['annual_default']??0;
        if ($event['live'] || !empty($event['signup'])) continue;
        $date=$event['date'];
        $reserved=team_reservations($byService[$event['service']]??[],$date,$state['services'][$event['service']]);
        $turns=$offWeeks=[];
        foreach ($byService[$event['service']]??[] as $rule) {
            if (isset($rule['rotationId']) && !empty($rule['weeks']) && !isset($rule['turns'][$date])
                && (!$rule['start'] || $date>=$rule['start']) && (!$rule['end'] || $date<=$rule['end'])) {
                $offWeeks[$rule['role']]=$rule['rotationId'];
                continue;
            }
            if (!isset($rule['teams'])) {
                $turns[]=$rule;
                continue;
            }
            $group=$rule['turns'][$date]??null;
            if (!$group) continue;
            foreach ($group['members'] as $member) {
                $turns[]=['person'=>$member,'teamLabel'=>$group['team']]+array_diff_key($rule,array_flip(['team','teams','turns']));
            }
        }
        $claimed=[];
        foreach ($turns as $rule) {
            $role=$rule['role'];
            $id=$rule['turns'][$date]??$rule['person'];
            if (!matches_rule($rule,$state['services'][$event['service']],$date)) continue;
            if (isset($rule['team'])) {
                place_team($state,$key,$event,$rule,$busy,$reapply,$applied,$skipped);
                continue;
            }
            if (!isset($rule['teamLabel']) && isset($reserved[$role][$id])) {
                $skipped[]=event_title($state,$event).' · '.$state['people'][$id]['name'].' — Reserved for '.$reserved[$role][$id];
                continue;
            }
            $p=$state['people'][$id];
            $target=null;
            $automatic=null;
            $text=event_title($state,$event).' · '.$state['roles'][$role].' · '.(isset($rule['teamLabel'])?$rule['teamLabel'].' · ':'').$p['name'];
            $matching=false;
            // Keep a missed fixed turn on a rotation's off-week open for volunteers.
            $openingId=$rule['rotationId']??($rule['pattern']==='ordinal'?($offWeeks[$role]??null):null);
            foreach ($state['events'][$key]['slots'] as $i=>$slot) {
                if ($slot['role']!==$role) continue;
                $matching=true;
                if (!empty($slot['arrival'])) {
                    if ($slot['who']===$id) continue 2;
                    continue;
                }
                if ($slot['who']===$id) {
                    if (isset($rule['rotationId'])) $state['events'][$key]['slots'][$i]['rotation_open']=$rule['rotationId'];
                    if ($reapply && !$slot['manual']) {
                        $state['events'][$key]['slots'][$i]['recurring']=true;
                        $applied[]=$text.' — Pin current assignment';
                    }
                    $state['events'][$key]['slots'][$i]['manual']=true;
                    continue 2;
                }
                if (!empty($slot['rotation_open'])) {
                    if ($slot['rotation_open']===$openingId && !$slot['who'] && !isset($claimed[$i])) $target=$i;
                    continue;
                }
                if (!$slot['who']) $target??=$i;
                elseif ($reapply && !$slot['manual'] && empty($slot['recurring'])) $automatic??=$i;
            }
            if (!$matching) continue;
            $target??=$automatic;
            if ($target===null) {
                $skipped[]=$text.' — All positions filled';
            } elseif (!eligible_for_service($state,$p,$event,$role,$busy[$id][$date]??[])) {
                if ($openingId && !$state['events'][$key]['slots'][$target]['who']) {
                    $newOpening=empty($state['events'][$key]['slots'][$target]['rotation_open']);
                    $claimed[$target]=true;
                    $state['events'][$key]['slots'][$target]['rotation_open']=$openingId;
                    if ($reapply && $newOpening) $applied[]=$text.' — Cannot serve. Reserve opening for volunteers after publication';
                    else $skipped[]=$text.' — Cannot serve. Open for volunteers after publication';
                } else $skipped[]=$text.' — Unavailable, ineligible or already scheduled';
            } else {
                $old=$state['events'][$key]['slots'][$target]['who'];
                if ($old) {
                    $text.=' — Replaces auto-filled '.$state['people'][$old]['name'];
                    $busy[$old][$date]=array_filter($busy[$old][$date]??[],fn($c)=>$c['key']!==$key || $c['index']!==$target);
                }
                $state['events'][$key]['slots'][$target]=['role'=>$role,'who'=>$id,'manual'=>true,'recurring'=>true];
                if (isset($rule['rotationId'])) $state['events'][$key]['slots'][$target]['rotation_open']=$rule['rotationId'];
                $busy[$id][$date][]=commitment($event,$role,$key,$target);
                $applied[]=$text;
            }
        }
    }
    return compact('applied','skipped');
}

function rule_screen($state) {
    $rules=$state['rules']??[];
    $id=absint($_GET['edit']??0);
    $rule=$rules[$id]??[];
    echo '<div class="columns"><section><h2>'.($rule?'Edit':'Add').' recurring pre-assignment</h2>';
    echo '<p>New schedules reserve these positions before auto-fill. For an existing draft, open its editor and choose Apply pre-assignments.</p>';
    if (!$state['services'] || !$state['people']) {
        echo '<p>Add a service and a minister first.</p>';
    } else {
        form('save_rule');
        hidden('id',$rule?$id:0);
        echo '<label>Ministry';
        dropdown('role',[0=>'Choose a ministry']+$state['roles'],$rule['role']??0);
        echo '</label><label>Service';
        $choices=[0=>'Choose a service'];
        $map=['eligible'=>[]];
        foreach ($state['services'] as $key=>$service) {
            $choices[$key]=service_label($service);
            $map['services'][$key]=rule_roles($service);
            foreach ($map['services'][$key] as $role) {
                foreach ($state['people'] as $person=>$profile) {
                    if (rule_available($state,$person,$key,$role)) $map['eligible'][$key][$role][]=$person;
                }
            }
        }
        dropdown('service',$choices,$rule['service']??0);
        echo '</label><p data-rule-status role="status"></p><label>Schedule by';
        dropdown('unit',['individual'=>'Individual minister','team'=>'Team'],isset($rule['team'])?'team':'individual');
        echo '</label><label>Repeat';
        dropdown('pattern',RULE_PATTERNS,$rule['pattern']??'all');
        echo '</label><label data-single-person>Minister';
        $people=[];
        foreach ($state['people'] as $key=>$p) {
            if (!$p['active'] && !in_array($key,$rule['members']??$rule['order']??[$rule['person']??0],true)) continue;
            $people[$key]=$p['name'];
        }
        sort_minister_options($people,$state['people']);
        dropdown('person',[0=>'Choose a minister']+$people,$rule['person']??0);
        echo '</label><fieldset data-team hidden><legend>Teams</legend>
            <p data-fixed>Each member needs one position. If anyone cannot serve, the team is skipped for review.</p>
            <p data-cycle>Teams take turns in this order across schedules. An absent member’s place opens for volunteers after publication. The next team keeps its turn.</p><div data-groups>';
        foreach ($rule['teams']??[$rule] as $group) {
            echo '<fieldset data-group><legend>Team</legend>';
            input('Team name','team_name',$group['team']??'');
            echo '<p data-team-count aria-live="polite"></p><div style="max-height:220px;overflow:auto">';
            checks('Team members','team_members',$people,$group['members']??[]);
            echo '</div><div class="actions" data-cycle><button type="button" class="button" data-up>Move up</button><button type="button" class="button" data-down>Move down</button><button type="button" class="button" data-remove>Remove team</button></div></fieldset>';
        }
        echo '</div><button type="button" class="button" data-cycle data-add>Add team</button></fieldset><fieldset data-rotation hidden><legend>Serving order</legend>
            <p>One minister per visit. The first person starts on the first scheduled visit on or after the start date. After the last person, the order repeats across schedules.</p>
            <ol>';
        foreach ($rule['order']??[0,0] as $member) {
            echo '<li>';
            dropdown('rotation[]',[0=>'Choose a minister']+$people,$member);
            echo '<div class="actions"><button type="button" class="button" data-up>Move up</button><button type="button" class="button" data-down>Move down</button><button type="button" class="button" data-remove>Remove</button></div></li>';
        }
        echo '</ol><button type="button" class="button" data-add>Add minister</button>
            <p>Create schedules in date order. If a minister cannot serve, their empty position stays open for qualified volunteers after publication. Later turns stay in order.</p></fieldset>';
        echo '<div class="months" data-rotation-weeks hidden>';
        checks('Weeks included in the rotation','rotation_weeks',ORDINALS,($rule['pattern']??'')==='rotation'?$rule['weeks']:[]);
        echo '<p>Leave all unchecked to rotate every visit. To reserve the second Sunday for a separate pre-assignment, select First, Third, Fourth and Fifth. Skipped dates do not use a turn.</p></div>';
        echo '<div class="months" data-rule-weeks>';
        checks('Which occurrences of the weekday?','weeks',ORDINALS,($rule['pattern']??'')==='ordinal'?$rule['weeks']:[]);
        echo '<p>For first and third Sundays, choose a Sunday service and check First and Third.</p></div>';
        input('Start date · required for rotations and every other week','rule_from',$rule['start']??'','date');
        input('End date · optional','rule_to',$rule['end']??'','date');
        echo '<script type="application/json" id="rule-options">'.wp_json_encode($map).'</script>';
        finish('Save pre-assignment',true);
        if ($rule) echo '<a href="'.esc_url(url('rules')).'">Cancel edit</a>';
    }
    echo '</section><section><h2>Pre-assignments · '.count($rules).'</h2><p>Choose Team to schedule a group together. Team members are reserved for their team ahead of individual rules. Check the schedule review for conflicts.</p>';
    if ($rules) export_picker('rules');
    if ($rules) input('Search','filter','','search');
    foreach ($rules as $key=>$r) {
        $pattern=$r['pattern']==='ordinal'?implode(' + ',array_intersect_key(ORDINALS,array_flip($r['weeks']))).' each month':RULE_PATTERNS[$r['pattern']];
        if (isset($r['teams'])) $pattern='Team rotation';
        if ($r['pattern']==='rotation' && !empty($r['weeks'])) $pattern.=' · '.implode(' + ',array_intersect_key(ORDINALS,array_flip($r['weeks']))).' each month';
        $window=($r['start']?' · From '.$r['start']:'').($r['end']?' · Through '.$r['end']:'');
        echo '<article><a href="'.esc_url(add_query_arg('edit',$key,url('rules'))).'">'.esc_html(rule_names($state['people'],$r).' · '.$state['roles'][$r['role']]).'</a>'.($r['active']?'':' <strong>Paused</strong>');
        echo '<p>'.esc_html(service_label($state['services'][$r['service']])).'<br>'.esc_html($pattern.$window).'</p><div class="actions">';
        form('toggle_rule');
        hidden('id',$key);
        finish($r['active']?'Pause':'Resume');
        form('remove_rule','Remove this rule for future schedules?');
        hidden('id',$key);
        finish('Remove');
        echo '</div></article>';
    }
    echo '</section></div>';
}
