<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Keep only the last public assignments. Draft edits never replace this baseline.
function published_snapshot($event) {
    $snapshot=array_intersect_key($event,array_flip(['service','date','start','end','plan']));
    $snapshot['slots']=[];
    $snapshot['vacancies']=[];
    $snapshot['signup']=!empty($event['signup']);
    foreach ($event['slots'] as $slot) {
        if (!empty($slot['arrival'])) continue;
        $snapshot['vacancies'][$slot['role']]??=0;
        if (!$slot['who']) $snapshot['vacancies'][$slot['role']]++;
        if ($slot['who']) $snapshot['slots'][]=['role'=>$slot['role'],'who'=>$slot['who']];
    }
    return $snapshot;
}

function carry_public_roles(&$old,&$destination,$roles) {
    if (!isset($old['last_public'])) return;
    $prior=$old['last_public'];
    $destination??=['slots'=>[]]+array_diff_key($prior,['vacancies'=>true]);
    if (isset($prior['vacancies'])) {
        $moving=array_flip($roles);
        $destination['vacancies']=array_intersect_key($prior['vacancies'],$moving)+($destination['vacancies']??[]);
        $old['last_public']['vacancies']=array_diff_key($prior['vacancies'],$moving);
    }
    $old['last_public']['slots']=[];
    foreach ($prior['slots'] as $slot) {
        if (in_array($slot['role'],$roles,true)) $destination['slots'][]=$slot;
        else $old['last_public']['slots'][]=$slot;
    }
    $destination['published_roles']=array_values(array_unique(array_merge($destination['published_roles']??[],$roles)));
}

function assignment_map($event) {
    $map=[];
    foreach ($event['slots'] as $slot) {
        if (!$slot['who'] || !empty($slot['arrival'])) continue;
        $key=implode('|',[$event['service'],$event['date'],$event['start'],$event['end'],$slot['role'],$slot['who']]);
        $map[$key]=$slot;
    }
    return $map;
}

function schedule_changes($drafts,$first=false,$removed=false) {
    $changes=[];
    foreach ($drafts as $event) {
        if ($event['live'] || (!isset($event['last_public']) && !$first)) continue;
        $old=$event['last_public']??['slots'=>[]];
        $previous=assignment_map($old);
        $next=$removed?[]:assignment_map($event);
        if (!$first && isset($old['published_roles'])) $next=array_filter($next,fn($slot)=>in_array($slot['role'],$old['published_roles'],true));
        if ($previous && $next && upcoming($old) && upcoming($event) &&
            [$old['date'],$old['start'],$old['end']]!==[$event['date'],$event['start'],$event['end']]) {
            foreach ($previous as $oldKey=>$prior) foreach ($next as $newKey=>$current) {
                if ($prior['role']!==$current['role'] || $prior['who']!==$current['who']) continue;
                $changes[]=['rescheduled',$event,$prior['role'],$prior['who'],$old];
                unset($previous[$oldKey],$next[$newKey]);
                break;
            }
        }
        if ($previous && upcoming($old)) foreach (array_diff_key($previous,$next) as $slot) {
            $changes[]=['released',$old,$slot['role'],$slot['who']];
        }
        if ($next && upcoming($event)) foreach (array_diff_key($next,$previous) as $slot) {
            $changes[]=['assigned',$event,$slot['role'],$slot['who']];
        }
    }
    return $changes;
}

function email_schedule_changes($state,$changes) {
    if (!$changes) return '';
    $sent=$missing=$muted=$failed=0;
    foreach ($changes as $change) {
        [$kind,$event,$role,$who]=$change;
        $person=$state['people'][$who]??null;
        if ($person && !wants_notice($person,'changes')) { $muted++; continue; }
        push_event($state,$who,$kind,$event,$role);
        $targets=$person?notice_targets($state,$person,'changes'):[];
        if (!$targets) { $missing++; continue; }
        $values=message_values($state,$person,$event,$role);
        if ($kind==='rescheduled') $values['previous_event']=event_title($state,$change[4]);
        foreach ($targets as $target) {
            if (deliver_notice($state,$kind,$target,$values,people:[$who],role:$role)) $sent++;
            else $failed++;
        }
    }

    return " Assignment notifications accepted: $sent.".($muted?" Opted out: $muted.":'').($missing?" Missing email: $missing.":'').($failed?" Failed or paused: $failed.":'');
}

// Compare the draft to the same dated turns used by the pre-assignment engine.
// No cursor moves, assignments or notification state are changed during review.
function publication_exceptions($state,$events,$busy,$limited) {
    $rotations=$families=$contacts=$groups=$turns=[];
    if (!$limited) foreach ($state['people'] as $id=>$p) {
        $family=$p['family']??'';
        $selection=$state['together'][$family]??[];
        if ($family!=='' && !empty($p['active']) && ($selection===true || in_array($id,(array)$selection,true)))
            $groups[$family][$id]=$p;
    }
    $services=array_fill_keys(array_column($events,'service'),true);
    foreach ($state['rules']??[] as $rule) {
        if (empty($rule['active']) || $rule['pattern']!=='rotation' || !isset($services[$rule['service']])) continue;
        $turns[$rule['service']][$rule['role']][]=rotation_turns($state,$rule);
    }
    foreach ($events as $key=>$event) {
        if (!upcoming($event)) continue;
        $title=event_title($state,$event);
        $date=$event['date'];
        $assigned=$roles=$anchors=[];
        foreach ($event['slots'] as $slot) {
            if (!empty($slot['arrival'])) continue;
            $role=$slot['role'];
            $roles[$role]=true;
            $id=$slot['who'];
            if (!$id || empty($state['people'][$id])) continue;
            $assigned[$role][$id]=true;
            $p=$state['people'][$id];
            if (!is_email($p['email']??'')) {
                $contacts[$id]=$p['name'].' — '.(empty($p['phone'])?'missing email and phone':'missing email').' · '.$title;
            }
            $family=$p['family']??'';
            if (isset($groups[$family][$id])) $anchors[$family][$id]=$p['name'];
        }
        if (!empty($event['signup'])) continue;
        foreach ($roles as $role=>$_) foreach ($turns[$event['service']][$role]??[] as $dates) {
            $turn=$dates[$date]??null;
            if (!$turn) continue;
            $expected=is_array($turn)?$turn['members']:[$turn];
            $missing=[];
            foreach ($expected as $id) if (!isset($assigned[$role][$id])) {
                $missing[]=$limited?'a rotation member':($state['people'][$id]['name']??'Missing minister');
            }
            if ($missing) $rotations[]=$title.' · '.$state['roles'][$role].' — expected '.(!$limited && is_array($turn)?$turn['team'].' · ':'').implode(', ',$missing).'. Confirm coverage or an intentional change.';
        }
        $event['annual_default']=$state['annual_default']??0;
        foreach ($anchors as $family=>$present) foreach (array_diff_key($groups[$family],$present) as $id=>$relative) {
            $other=$busy[$id][$date]??[];
            $split=false;
            foreach ($other as $job) {
                if ($job['key']!==$key && ($state['events'][$job['key']]['live'] || isset($events[$job['key']]))) $split=true;
            }
            $possible=false;
            foreach ($roles as $role=>$_) if (eligible_for_service($state,$relative,$event,$role,$other)) { $possible=true; break; }
            if ($possible || $split) $families[]=$title.' · '.implode(', ',$present).' — '.$relative['name'].($split?' scheduled separately that day':' eligible but not scheduled together');
        }
    }
    return ['Rotation exceptions'=>$rotations,'Family scheduling preferences'=>$families,'Missing contact information'=>array_values($contacts)];
}

// Compare ministry rosters as sets. Rearranging identical positions is not a change.
function comparison_roster($snapshot) {
    $roles=[];
    foreach ($snapshot['vacancies']??[] as $role=>$count) $roles[$role]=['open'=>$count,'members'=>[]];
    foreach ($snapshot['slots'] as $slot) {
        $role=$slot['role'];
        $roles[$role]??=['open'=>null,'members'=>[]];
        $roles[$role]['members'][]=$slot['who'];
    }
    foreach ($roles as $role=>$row) sort($roles[$role]['members']);
    return $roles;
}

function publication_comparison($events,$limited=false) {
    $groups=['Changed'=>[],'First publication'=>[],'Unchanged'=>[]];
    foreach ($events as $event) {
        if ($event['live']) continue;
        $old=$event['last_public']??null;
        $now=published_snapshot($event);
        $before=$old?comparison_roster($old):[];
        $after=comparison_roster($now);
        $moved=$old && [$old['date'],$old['start'],$old['end']]!==[$now['date'],$now['start'],$now['end']];
        $mode=$old && isset($old['signup']) && $old['signup']!==$now['signup'];
        $diff=[];
        foreach ($after+($limited?[]:$before) as $role=>$_) {
            $a=$before[$role]??null;
            $b=$after[$role]??null;
            if ($old && !isset($old['vacancies']) && !$a) $a=['open'=>null,'members'=>[]];
            if ($old && !$moved && !$mode && $a && $b && $a['members']===$b['members'] &&
                ($a['open']===null || $a['open']===$b['open'])) continue;
            $diff[$role]=[$a,$b];
        }
        $type=!$old?'First publication':($diff || $moved || $mode?'Changed':'Unchanged');
        $groups[$type][]=['service'=>$event['service'],'date'=>$event['date'],'start'=>$event['start'],'end'=>$event['end'],
            'prior'=>$moved?array_intersect_key($old,array_flip(['service','date','start','end'])):null,
            'mode'=>$mode?($now['signup']?'Volunteer signup':'Scheduled assignments'):'','roles'=>$diff];
    }
    return array_filter($groups);
}

function comparison_cell($state,$row,$other,$before) {
    if (!$row) return $before?'No prior roster':'Removed';
    $items=[];
    foreach ($row['members'] as $who) {
        $name=esc_html($state['people'][$who]['name']??'Former minister');
        if (!in_array($who,$other['members']??[],true)) $name=$before?'<del>'.$name.'</del>':'<strong>'.$name.'</strong>';
        $items[]=$name;
    }
    if ($row['open']===null) $items[]='<small>Prior openings unknown</small>';
    elseif ($row['open']) $items[]='<b>'.$row['open'].' open</b>';
    return implode('<br>',$items) ?: 'No positions';
}

function comparison_html($state,$events,$limited) {
    $groups=publication_comparison($events,$limited);
    if (!$groups) return '';
    $html='<section><h3>Schedule comparison</h3><p>Last published vs. draft · Services by status</p>';
    if (array_filter($events,fn($e)=>isset($e['last_public']) && !isset($e['last_public']['vacancies']))) {
        $html.='<p>Older drafts lack previous opening counts and staffing modes. Only recorded changes are shown.</p>';
    }
    foreach ($groups as $type=>$items) {
        $html.='<details style="margin:10px 0"'.($type==='Changed'?' open':'').'><summary style="cursor:pointer"><strong>'.$type.' ('.count($items).')</strong></summary>';
        foreach ($items as $item) {
            $html.='<div style="padding:12px 0;border-bottom:1px solid #dce1f6"><strong>'.esc_html(event_title($state,$item)).'</strong>';
            if ($item['prior']) $html.='<p>Moved from '.esc_html(event_title($state,$item['prior'])).'</p>';
            if ($item['mode']) $html.='<p>Staffing changed to '.$item['mode'].'</p>';
            if ($item['roles']) {
                $html.='<table style="width:100%;table-layout:fixed;overflow-wrap:anywhere;text-align:left"><thead><tr><th>Ministry</th><th>Last published</th><th>Draft</th></tr></thead><tbody>';
                foreach ($item['roles'] as $role=>[$a,$b]) {
                    $html.='<tr style="vertical-align:top"><th scope="row">'.esc_html($state['roles'][$role]??'Former ministry').'</th><td>'.comparison_cell($state,$a,$b,true).'</td><td>'.comparison_cell($state,$b,$a,false).'</td></tr>';
                }
                $html.='</tbody></table>';
            }
            $html.='</div>';
        }
        $html.='</details>';
    }
    return $html.'</section>';
}

function readiness_sections($review,$publish) {
    $html='<p><strong>'.esc_html($review['overview']).'</strong></p>';
    $html.='<p>'.($review['blocked']?'Correct blocking conflicts before publishing.':($review['exceptions']?'Review exceptions before publishing.':'No conflicts or exceptions found.')).'</p>';
    $html.=$review['comparison']??'';
    foreach ($review['groups'] as $heading=>$items) {
        $html.='<details style="margin:10px 0;border:1px solid #dce1f6;border-radius:10px;padding:12px"'.($heading==='Blocking conflicts'?' open':'').'><summary style="cursor:pointer;font-weight:600">'.esc_html($heading).' ('.count($items).')</summary><ul>';
        foreach ($items as $item) $html.='<li style="margin:7px 0">'.esc_html($item).'</li>';
        $html.='</ul></details>';
    }
    if ($review['notices']) {
        $notices=$review['notices'];
        if (count($notices)>1) {
            $html.='<details><summary>Assignment email preview</summary><p style="white-space:pre-line">'.esc_html(array_shift($notices)).'</p></details>';
        }
        $html.='<p style="white-space:pre-line">'.esc_html(implode("\n\n",$notices)).'</p>';
    }
    if ($publish && !$review['blocked'] && $review['exceptions']) {
        $html.='<fieldset><legend>Confirm intentional exceptions</legend>';
        foreach ($review['exceptions'] as $heading=>$code) {
            $html.='<label style="display:block;margin:8px 0"><input type="checkbox" required name="accept_review[]" value="'.esc_attr($code).'"> I accept '.esc_html($heading).' ('.count($review['groups'][$heading]).')</label>';
        }
        $html.='</fieldset>';
    }
    return $html;
}

function require_review_acceptance($review) {
    $given=$_POST['accept_review']??[];
    foreach ($review['exceptions'] as $code) require_valid(is_array($given) && in_array($code,$given,true),'Review and acknowledge each exception category before publishing.');
}

function schedule_review($state,$events,$first=false,$limited=false) {
    $busy=[];
    foreach ($state['events'] as $key=>$event) foreach ($event['slots'] as $i=>$slot) {
        if ($slot['who']) $busy[$slot['who']][$event['date']][]=commitment($event,$slot['role'],$key,$i);
    }
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $errors=$warnings=$gaps=$requests=[];
    $open=$subs=$count=0;
    foreach ($events as $key=>$event) {
        if (!upcoming($event)) continue;
        $count++;
        $title=event_title($state,$event);
        $vacancies=[];
        foreach ($event['slots'] as $i=>$slot) {
            if (!empty($slot['arrival'])) continue;
            $role=$slot['role'];
            $label=$state['roles'][$role];
            $who=$slot['who'];
            if (!$who) {
                $open++;
                $vacancies[$label]=($vacancies[$label]??0)+1;
                continue;
            }
            $p=$state['people'][$who]??[];
            $line=$title.' · '.$label.' · '.($p['name']??'Missing minister');
            if (empty($p['active'])) $errors[]=$line.' — inactive or missing minister';
            elseif (!in_array($role,$p['roles'],true)) $errors[]=$line.' — no longer qualified';
            elseif ($missingCredentials=certification_gaps($state,$p,$role,$event['date'])) $errors[]=$line.' — ministry requirements not met'.($limited || !isset(management_tabs($state,true)['people'])?'':' · '.implode(', ',$missingCredentials));
            elseif (unavailable_on($p,$event['date'])) $warnings[]=$line.' — marked unavailable on this date';
            elseif (empty($state['services'][$event['service']]['once']) && empty($event['annual']) && event_preference($p,$event,$role)===0) $warnings[]=$line.' — service marked unavailable';
            if (!empty($slot['request'])) { $subs++; $requests[]=$line.' — substitute requested'; }
            foreach ($busy[$who][$event['date']] as $other) {
                if ($other['key']===$key && $other['index']===$i) continue;
                if ($other['service']===$event['service'] && $other['start']===$event['start']) {
                    if ($other['role']===$role) $errors[]=$line.' — duplicate assignment';
                    continue;
                }
                if ($other['start']>=$event['end'] || $event['start']>=$other['end']) continue;
                $conflict=$state['events'][$other['key']];
                $text=$line.' — overlaps '.($limited?'another service':event_title($state,$conflict));
                if ($conflict['live'] || isset($events[$other['key']])) $errors[]=$text;
                else $warnings[]=$text.' (other draft)';
            }
        }
        foreach ($vacancies as $label=>$n) $gaps[]=$title.' · '.$label.' × '.$n.(!empty($event['signup'])?' · Volunteer signup':'');
    }
    $errors=array_unique($errors);
    $warnings=array_unique($warnings);
    $changes=schedule_changes($events,$first);
    $lines=["$count upcoming services · $open open positions · $subs substitute requests"];
    $overview=$lines[0];
    $groups=array_filter(['Blocking conflicts'=>$errors,'Availability and draft overlaps'=>$warnings,'Open positions'=>$gaps,'Substitute requests'=>$requests]+publication_exceptions($state,$events,$busy,$limited));
    $exceptions=[];
    foreach ($groups as $heading=>$items) {
        $lines[]=$heading."\n".implode("\n",$items);
        if ($heading!=='Blocking conflicts') $exceptions[$heading]=hash('sha256',serialize([$heading,$items]));
    }
    if (!$groups) $lines[]='No assignment conflicts found.';
    $start=count($lines);
    if ($changes) {
        $added=$moved=$missing=0;
        $names=[];
        foreach ($changes as $change) {
            [$kind,$event,$role,$who]=$change;
            $moved+=(int)($kind==='rescheduled');
            $p=$state['people'][$who]??[];
            $added+=(int)($kind==='assigned');
            if (!wants_notice($p,'changes')) continue;
            $email=notice_targets($state,$p,'changes');
            if (!$email) $missing++;
            $names[]=($kind==='rescheduled'?'Move from '.event_title($state,$change[4]):($kind==='assigned'?'Add':'Release')).' · '.($p['name']??'Unknown').' · '.$state['roles'][$role].' · '.event_title($state,$event).($email?'':' · No delivery method');
        }
        $lines[]='Assignment changes · '.$added.' added · '.(count($names)-$added-$moved).' released · '.$moved.' moved · '.$missing." missing delivery method\n".implode("\n",$names);
    }
    if (array_filter($events,fn($e)=>!$e['live'])) {
        $lines[]=communications_paused()?'Sending is paused. Assignment emails will be skipped.':
            'Publishing emails the listed changes and invites eligible volunteers for new rotation openings.';
    }
    $notices=array_slice($lines,$start);
    $comparison=comparison_html($state,$events,$limited);
    return compact('overview','groups','exceptions','notices','comparison')+['summary'=>implode("\n\n",$lines),'blocked'=>(bool)$errors,'changes'=>$changes];
}
