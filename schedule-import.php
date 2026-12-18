<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function legacy_screen() {
    if (!current_user_can('manage_options')) return;
    echo '<section><h2>Import a schedule from RTF</h2><p>For four-column exports with a service date, Lector, Eucharistic Minister and Nursing Home Visitation. Up to 2 MB. Nothing is saved until you create a draft.</p>';
    echo '<form method="post" enctype="multipart/form-data">';
    wp_nonce_field('sv_rtf','sv_rtf_nonce');
    echo '<label>Original RTF<input required type="file" name="schedule_file" accept=".rtf" data-rtf-file></label>';
    input('Starting year · check the filename','source_year',current_time('Y'),'number',true);
    finish('Preview schedule',true);
    if (isset($_POST['sv_rtf_nonce'])) {
        try {
            require_valid(wp_verify_nonce(field('sv_rtf_nonce'),'sv_rtf'),'Reload the page to start a fresh preview.');
            legacy_preview();
        } catch (\InvalidArgumentException $e) {
            echo '<p class="vacant" role="alert">'.esc_html($e->getMessage()).'</p>';
        }
    }
    echo '</section>';
}

function legacy_preview() {
    [$state,$raw]=read_state();
    $revision=hash('sha256',$raw);
    $choices=wp_unslash($_POST['links']??[]);
    $choices['annual_mode']=field('annual_mode',false)==='schedule'?'schedule':'signup';
    if (isset($_POST['source_data'])) {
        $data=field('source_data');
        require_valid(wp_verify_nonce(field('source_key'),'rtf-'.$revision.hash('sha256',$data)),'Roster or preview changed. Upload the RTF again.');
        $rows=json_decode(base64_decode($data),true);
        $name=field('draft_name',false);
    } else {
        $file=$_FILES['schedule_file']??[];
        require_valid(($file['error']??1)===0 && is_uploaded_file($file['tmp_name']) && $file['size']<=2097152,'Choose a valid RTF up to 2 MB.');
        $rows=read_schedule_rtf(file_get_contents($file['tmp_name']),absint(field('source_year')));
        $data=base64_encode(wp_json_encode($rows));
        $name='Schedule '.$rows[0]['date'].' – '.end($rows)['date'];
    }
    $index=legacy_index($rows);
    $slots=array_merge(...array_column($rows,'slots'));
    echo '<h3>'.esc_html($rows[0]['date'].' – '.end($rows)['date']).'</h3><p>'.count($rows).' services · '.count($slots).' positions · '.count($index['people']).' names · '.count(array_filter($slots,fn($s)=>$s['name']==='')).' open · '.count(array_filter(array_column($slots,'request'))).' substitute requests</p>';
    $review=null;
    $conflicts=[];
    $digest=hash('sha256',serialize([$data,$choices,$name,$revision]));
    if (isset($_POST['source_data'])) {
        try {
            $review=legacy_draft($state,$rows,$choices,$name,$conflicts);
            if (isset($_POST['commit_rtf'])) {
                require_valid(wp_verify_nonce(field('checked_mapping',false),'review-'.$digest),'Selections changed. Review the updated matches before saving.');
                persist($review['state'],$raw);
                audit_change($state,$review['state'],'legacy_import');
                echo '<p role="status">Draft saved. <a href="'.esc_url(add_query_arg(['plan'=>$review['plan'],'from'=>$rows[0]['date'],'to'=>end($rows)['date']],url('schedule'))).'">Open schedule</a></p>';
                return;
            }
        } catch (\InvalidArgumentException $e) {
            echo '<p class="vacant" role="alert">'.esc_html($e->getMessage()).'</p>';
        }
    }
    echo '<form method="post">';
    wp_nonce_field('sv_rtf','sv_rtf_nonce');
    hidden('source_data',$data);
    hidden('source_key',wp_create_nonce('rtf-'.$revision.hash('sha256',$data)));
    $replaceable=false;
    foreach ($conflicts as $owner=>$conflict) {
        $date=$conflict['date'];
        $link=add_query_arg(['focus_date'=>$date,'from'=>$date,'to'=>$date],plan_url($owner));
        echo '<p><a target="_blank" rel="noopener" href="'.esc_url($link).'">'.esc_html($state['plans'][$owner]['name']??'Existing dates outside schedules').'</a> · '.count($conflict['dates']).' overlapping service dates, starting '.esc_html($date).'</p>';
        if ($owner) echo '<p>Review this schedule. If it is obsolete, use Delete schedule, then upload the RTF again.</p>';
        elseif (!empty($conflict['replaceable'])) $replaceable=true;
        if (!empty($conflict['protected'])) echo '<p>Published services and attendance records are protected.</p>';
    }
    if ($replaceable || !empty($choices['replace_loose'])) {
        echo '<label><input type="checkbox" name="links[replace_loose]" value="1" '.checked(!empty($choices['replace_loose']),true,false).'> Replace overlapping unpublished positions in Existing dates with the RTF assignments. This removes their old assignments and requests when you create the draft. Other ministries and named schedules stay unchanged.</label>';
    }
    input('Draft name','draft_name',$name,'text',true);
    annual_mode_field($choices['annual_mode']);
    echo '<p>Confirm each match. New services use the listed time and duration. New ministers receive the listed qualifications without contact details or logins. Repeated names refer to one person. No email or text is sent by the import.</p>';
    foreach (['roles'=>'Ministries','services'=>'Services','people'=>'Ministers'] as $type=>$heading) {
        echo '<details'.($review?'':' open').'><summary>'.$heading.' · '.count($index[$type]).'</summary>';
        foreach (array_keys($index[$type]) as $i=>$label) {
            $items=$index[$type][$label];
            $options=$matches=[];
            foreach ($state[$type] as $id=>$record) {
                if ($type==='services') {
                    foreach ($items as $entry) if (!legacy_hours($record,$entry)) continue 2;
                    $matches[]=$id;
                    $options[$id]=service_label($record);
                } else {
                    if ($type==='people' && !$record['active']) continue;
                    $text=$type==='people'?$record['name']:$record;
                    $options[$id]=$text;
                    if (!strcasecmp($label,$text) || ($type==='roles' && $label==='Nursing Home Visitation' && !strcasecmp($text,'Nursing Home Ministry'))) $matches[]=$id;
                }
            }
            $new=$type==='services'?(count($items)>1?'weekly service':'annual service'):($type==='people'?'minister':'ministry');
            $value=$choices[$type][$i]??(count($matches)===1?$matches[0]:'');
            $extra=$type==='people'?' · '.implode(', ',array_keys($items)):($type==='services'?' · '.count($items).' dates':'');
            echo '<label>'.esc_html($label.$extra);
            asort($options,SORT_NATURAL|SORT_FLAG_CASE);
            dropdown("links[$type][$i]",[''=>'Choose a match','new'=>'Create new '.$new]+distinct_minister_labels($options),$value);
            echo '</label>';
            if ($type==='services') input('Minutes if creating a service',"links[minutes][$i]",$choices['minutes'][$i]??60,'number');
        }
        echo '</details>';
    }
    echo '<details><summary>Review all positions</summary>';
    foreach ($rows as $row) {
        echo '<p><b>'.esc_html($row['date'].' · '.$row['service']).'</b>';
        foreach ($row['slots'] as $slot) echo '<br>'.esc_html($slot['role'].' · '.($slot['name']?:'Open').($slot['request']?' (sub requested)':''));
        echo '</p>';
    }
    echo '</details><button class="button">Check matches and conflicts</button>';
    if ($review) {
        echo '<h3>Ready to import</h3><p>New records · '.esc_html(implode(', ',$review['created'])?:'None').'</p>';
        foreach ($review['warnings'] as $warning) echo '<p class="vacant">'.esc_html($warning).'</p>';
        hidden('checked_mapping',wp_create_nonce('review-'.$digest));
        echo '<p>Assignments will be pinned as listed, including any availability exceptions above. Existing schedules stay unchanged.</p><button class="button button-primary" name="commit_rtf" value="1">Create unpublished draft</button>';
    }
    echo '</form>';
}

function legacy_index($rows) {
    $index=['roles'=>[],'services'=>[],'people'=>[]];
    foreach ($rows as $row) {
        $index['services'][$row['service']][]=$row;
        foreach ($row['slots'] as $slot) {
            $index['roles'][$slot['role']]=true;
            if ($slot['name']!=='') $index['people'][$slot['name']][$slot['role']]=true;
        }
    }
    ksort($index['people'],SORT_NATURAL|SORT_FLAG_CASE);
    return $index;
}

function legacy_hours($s,$row) {
    $date=day($row['date']);
    if (!empty($s['once'])) {
        $s=annual_years($s,$row['date'],$row['date'])[$date->format('Y')]??[];
        if (($s['once']??'')!==$row['date']) return null;
    } elseif (!matches_recurrence($s,$date)) return null;
    $prefix=in_array((int)$date->format('n'),$s['months']??[],true)?'alt_':'';
    return $s[$prefix.'start']===$row['time']?$s[$prefix.'end']:null;
}

// Build on a copy. Only the reviewed, revision-checked submission can persist it.
function legacy_draft($state,$rows,$choices,$name,&$conflicts=[]) {
    $conflicts=[];
    $annualMode=($choices['annual_mode']??'signup')==='schedule'?'schedule':'signup';
    require_valid($name!=='' && strlen($name)<=150,'Enter a schedule name up to 150 bytes.');
    $from=$rows[0]['date'];
    $to=end($rows)['date'];
    dates($from,$to);
    $fingerprint=hash('sha256',serialize($rows));
    foreach ($state['plans']??[] as $owner=>$old) {
        if (($old['legacy_source']??'')!==$fingerprint) continue;
        $conflicts[$owner]=['date'=>$from,'dates'=>$rows];
        require_valid(false,'This schedule has already been imported.');
    }
    $plan=$state['next']++;
    $warnings=$created=$map=$annual=$services=[];
    foreach (legacy_index($rows) as $type=>$items) {
        foreach (array_keys($items) as $i=>$label) {
            $choice=$choices[$type][$i]??'';
            $create=$choice==='new';
            $id=$create?$state['next']++:(int)$choice;
            require_valid($create || isset($state[$type][$id]),'Choose a match for '.$label.'.');
            require_valid(!in_array($id,$map[$type]??[],true),'Two different entries map to the same record. Check '.$label.'.');
            $map[$type][$label]=$id;
            if ($create) $created[]=$label;
            if ($type==='roles') {
                if ($create) {
                    require_valid(!in_array(strtolower($label),array_map('strtolower',$state['roles']),true),'Select the existing '.$label.' ministry.');
                    $state['roles'][$id]=$label;
                }
            } elseif ($type==='people') {
                $roles=array_map(fn($r)=>$map['roles'][$r],array_keys($items[$label]));
                if ($create) {
                    $parts=explode(' ',$label);
                    $last=array_pop($parts);
                    $state['people'][$id]=['name'=>$label,'roles'=>$roles,'active'=>true,'phone'=>'','email'=>'','family'=>'','preferences'=>[],'services'=>[],'away'=>[]];
                    if ($parts) $state['people'][$id]+=['first_name'=>implode(' ',$parts),'last_name'=>$last];
                }
                $p=$state['people'][$id];
                require_valid($p['active'] && !array_diff($roles,$p['roles']),$label.' needs an active profile qualified for the selected ministries. Check the match or update the profile first.');
            } else {
                $group=$items[$label];
                $first=$group[0];
                if ($create) {
                    $duration=(int)($choices['minutes'][$i]??0);
                    $start=$first['time'];
                    $end=day($first['date'])->modify($start)->modify("+$duration minutes")->format('H:i');
                    require_valid($duration>0 && $duration<=720 && $end>$start,'Check the duration for '.$label.'.');
                    $once=count($group)===1?$first['date']:'';
                    $needs=[];
                    foreach ($group as $entry) foreach (array_count_values(array_column($entry['slots'],'role')) as $role=>$count) {
                        $rid=$map['roles'][$role];
                        $needs[$rid]=max($count,$needs[$rid]??0);
                    }
                    $state['services'][$id]=compact('once','start','end','needs')+['name'=>$label,'day'=>(int)day($first['date'])->format('w'),
                        'kind'=>$once?'once':'weekly','months'=>[],'alt_start'=>'','alt_end'=>'','alt_needs'=>$needs,'weeks'=>[],'anchor'=>'','monthday'=>1,'sunday_weekend'=>false];
                }
                if (!empty($state['services'][$id]['once'])) foreach ($group as $entry) $annual[]=$id.'@'.$entry['date'];
                $services[]=$id;
            }
        }
    }
    $existing=[];
    foreach ($state['events'] as $oldKey=>$e) $existing[$e['date']][$e['service']][]=$oldKey;
    $priorAssignments=[];
    // Resolve overlaps on the preview copy before computing minister conflicts.
    foreach ($rows as $row) {
        $date=$row['date'];
        $service=$map['services'][$row['service']];
        $incoming=array_map(fn($slot)=>$map['roles'][$slot['role']],$row['slots']);
        foreach ($existing[$date][$service]??[] as $oldKey) {
            if (!isset($state['events'][$oldKey])) continue;
            $old=$state['events'][$oldKey];
            $owner=$old['plan']??0;
            $keep=$removed=[];
            $protected=$old['live'] || schedule_has_attendance($old);
            foreach ($old['slots'] as $slot) {
                if (!in_array($slot['role'],$incoming,true)) {
                    $keep[]=$slot;
                    continue;
                }
                $occupied=$slot['who'] || $slot['manual'] || isset($old['invites'][$slot['role']]) ||
                    array_diff_key($slot,array_flip(['role','who','manual'])) || $old['start']!==$row['time'] ||
                    $old['end']!==legacy_hours($state['services'][$service],$row);
                if ($owner || $protected || ($occupied && empty($choices['replace_loose']))) {
                    $conflicts[$owner]['date']??=$date;
                    $conflicts[$owner]['dates'][$oldKey]=true;
                    $conflicts[$owner][$protected?'protected':'replaceable']=true;
                    continue;
                }
                if ($occupied) $removed[]=$state['roles'][$slot['role']].' · '.($state['people'][$slot['who']]['name']??'Open');
                unset($old['invites'][$slot['role']]);
            }
            if (count($keep)===count($old['slots'])) continue;
            if (isset($old['last_public'])) carry_public_roles($old,$priorAssignments[$date][$service],$incoming);
            if ($removed) $warnings[]=$date.' · '.$row['service'].' — replace '.implode(', ',$removed);
            elseif (!$owner && !$protected) $warnings[]=$date.' · '.$row['service'].' — reuse empty positions from Existing dates';
            if ($keep) {
                $old['slots']=$keep;
                $state['events'][$oldKey]=$old;
            } else unset($state['events'][$oldKey]);
        }
    }
    require_valid(!$conflicts,'Some positions already exist. Review the overlaps below. No changes saved.');
    [$busy]=workload($state);
    foreach ($rows as $row) {
        $date=$row['date'];
        $service=$map['services'][$row['service']];
        $s=$state['services'][$service];
        $start=$row['time'];
        $end=legacy_hours($s,$row);
        $title=$date.' · '.$row['service'];
        require_valid($end!==null,'Service time or date does not match '.$title.'.');
        $key=$date.'_'.$start.'_'.$service.'_p'.$plan;
        require_valid(!isset($state['events'][$key]),'Duplicate service on '.$title.'.');
        $event=compact('service','date','start','end','plan')+['live'=>false,'slots'=>[]];
        if (isset($priorAssignments[$date][$service])) $event['last_public']=$priorAssignments[$date][$service];
        if (!empty($s['once'])) $event+=['annual'=>true,'signup'=>$annualMode==='signup'];
        $incoming=array_map(fn($slot)=>$map['roles'][$slot['role']],$row['slots']);
        $prefix=in_array((int)day($date)->format('n'),$s['months']??[],true)?'alt_':'';
        $template=annual_years($s,$date,$date)[substr($date,0,4)]??$s;
        foreach (array_count_values($incoming) as $rid=>$count) {
            if (($template[$prefix.'needs'][$rid]??0)!==$count) $warnings[]=$title.' — using '.$count.' imported positions for '.$state['roles'][$rid].' instead of the service default';
        }
        $used=[];
        foreach ($row['slots'] as $slot) {
            $role=$map['roles'][$slot['role']];
            $who=$map['people'][$slot['name']]??0;
            $position=['role'=>$role,'who'=>$who,'manual'=>(bool)$who];
            if ($who) {
                require_valid(empty($used[$role][$who]),'Duplicate assignment on '.$title.' for '.$slot['name'].'.');
                $used[$role][$who]=true;
                $person=$state['people'][$who];
                foreach ($busy[$who][$date]??[] as $other) {
                    require_valid($other['key']===$key || $other['end']<=$start || $other['start']>=$end,'Conflicting assignment for '.$slot['name'].' on '.$title.'.');
                }
                $issue='';
                if (in_array($date,$person['away'],true)) $issue='date marked unavailable';
                elseif (empty($event['signup']) && !rule_available($state,$who,$service,$role)) $issue='service excluded from automatic scheduling for this ministry';
                if ($issue!=='') $warnings[]=$title.' · '.$slot['name'].' — '.$issue.($slot['request']?' · substitute already requested':'');
                $busy[$who][$date][]=commitment($event,$role,$key,count($event['slots']));
                if ($slot['request']) $position['request']=wp_generate_uuid4();
            }
            $event['slots'][]=$position;
        }
        $state['events'][$key]=$event;
    }
    ksort($state['events']);
    $roles=array_values($map['roles']);
    $state['plans'][$plan]=compact('name','from','to','roles','services','annual')+['annual_mode'=>$annualMode,'skip'=>[],'legacy_source'=>$fingerprint];
    return compact('state','plan','created','warnings');
}
