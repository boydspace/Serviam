<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function credential_status($rule,$record,$date) {
    if (!$record) return 'Missing';
    if ($record['from']>$date) return 'Not yet valid';
    if ($record['until']==='') return $rule['expiry']?'Expiration needed':'Current';
    return $record['until']<$date?'Expired':'Current';
}

function certification_gaps($state,$person,$role,$date) {
    $gaps=[];
    foreach ($state['requirements']??[] as $key=>$rule) {
        if ($rule['mode']!=='required' || !in_array($role,$rule['roles'],true)) continue;
        $status=credential_status($rule,$person['certifications'][$key]??null,$date);
        if ($status!=='Current') $gaps[]=$rule['name'].' ('.$status.')';
    }
    return $gaps;
}

function eligible_for_service($state,$person,$event,$role,$busy,$voluntary=false) {
    return eligible($person,$event,$role,$busy,$voluntary) && !certification_gaps($state,$person,$role,$event['date']);
}

const REQUIREMENT_MODES=['track'=>'Track only','required'=>'Required to serve','archived'=>'Archived'];

function save_requirement(&$state) {
    $key=field('req_id',false);
    require_valid(!$key || isset($state['requirements'][$key]),'Reload the ministry list.');
    $name=field('req_name');
    $mode=field('req_mode');
    $expiry=isset($_POST['req_expiry']);
    $roles=array_values(array_intersect(array_keys($state['roles']),array_filter((array)($_POST['req_roles']??[]),'is_scalar')));
    require_valid(isset(REQUIREMENT_MODES[$mode]) && ($roles || $mode==='archived'),'Select at least one ministry.');
    foreach ($state['requirements']??[] as $id=>$rule) {
        require_valid($key===$id || strcasecmp($name,$rule['name'])!==0,'That requirement already exists. Edit it to add ministries.');
    }
    $state['requirements'][$key?:wp_generate_uuid4()]=compact('name','roles','mode','expiry');
    return 'Requirement saved. Review existing assignments on the dashboard.';
}

function ministry_requirements(&$state,$id) {
    if (!isset($_POST['manage_requirements'])) return;
    require_valid(isset($_POST['ministry_complete']),'The ministry form is incomplete. Reload and try again.');
    $selected=(array)($_POST['cert_keys']??[]);
    foreach ($state['requirements']??[] as $key=>$rule) {
        if ($rule['mode']==='archived') continue;
        $linked=in_array($id,$rule['roles'],true);
        $wanted=in_array($key,$selected,true);
        if ($wanted===$linked) continue;
        if ($wanted) $rule['roles'][]=$id;
        else {
            require_valid(!array_filter($state['renewals']??[],fn($rows)=>isset($rows[$key])),'Review pending submissions for '.$rule['name'].' before unlinking it.');
            $rule['roles']=array_values(array_diff($rule['roles'],[$id]));
            if (!$rule['roles']) $rule['mode']='archived';
        }
        $state['requirements'][$key]=$rule;
    }
    $name=field('new_cert',false);
    if ($name==='') return;
    foreach ($state['requirements']??[] as $rule) require_valid(strcasecmp($name,$rule['name'])!==0,'This certification already exists. Select it above or restore it in the certification library.');
    $mode=field('new_policy');
    require_valid(in_array($mode,['track','required'],true));
    $state['requirements'][wp_generate_uuid4()]=['name'=>$name,'roles'=>[$id],'mode'=>$mode,'expiry'=>isset($_POST['new_expiry'])];
}

function ministry_cert_rosters($state) {
    if (!isset(management_tabs($state,true)['people'])) return;
    $today=current_time('Y-m-d');
    $soon=day($today)->modify('+30 days')->format('Y-m-d');
    $canEmail=management_allowed($state,'cert_batch');
    $lastMail=get_option(CERT_LAST_MAIL,[]);
    $people=$state['people'];
    uasort($people,__NAMESPACE__.'\compare_ministers');
    foreach ($state['roles'] as $role=>$name) {
        $rules=array_filter($state['requirements']??[],fn($r)=>$r['mode']==='required' && in_array($role,$r['roles'],true));
        $groups=[[],[],[]];
        foreach ($people as $id=>$person) {
            if (!$person['active'] || !in_array($role,$person['roles'],true)) continue;
            $followUp=false;
            $rank=2;
            $lines=[];
            foreach ($rules as $key=>$rule) {
                $record=$person['certifications'][$key]??[];
                $status=credential_status($rule,$record,$today);
                $date=$record['until']??'';
                $level=2;
                if ($status!=='Current') {
                    $level=0;
                    if ($status==='Not yet valid') $date=$record['from'];
                } elseif ($date && $date<=$soon) {
                    $level=1;
                    $status='Expiring soon';
                }
                $rank=min($rank,$level);
                $text=$status.($date?' · '.($status==='Current'?'Expires ':'').$date:'');
                if (isset($state['renewals'][$id][$key])) $text.=' · Renewal pending';
                elseif ($level<2 && $status!=='Not yet valid') $followUp=true;
                $lines[]='<div class="sv-cert-line"><span>'.esc_html($rule['name']).'</span><strong class="sv-cert-level-'.$level.'">'.esc_html($text).'</strong></div>';
            }
            $last=$lastMail[$role][$id]??null;
            $footer='<small data-cert-last>'.esc_html(certification_mail_label($last)).'</small>';
            if ($followUp && $canEmail) {
                $footer.=is_email($person['email']??'')?'<button type="button" class="button" data-cert-email="'.(int)$id.'">'.($last?'Resend email':'Send email').'</button>':'<small>No valid email address</small>';
            }
            $groups[$rank][]='<div data-cert-rank="'.$rank.'" data-cert-person="'.(int)$id.'"><b>'.esc_html($person['name']).'</b>'.implode('',$lines).'<div class="sv-cert-line">'.$footer.'</div></div>';
        }
        $rows=array_merge(...$groups);
        echo '<details hidden data-cert-roster="'.(int)$role.'"><summary>Ministers ('.count($rows).') · '.count($groups[0]).' need attention · '.count($groups[1]).' expiring soon</summary>';
        if (!$rows) echo '<p>No active ministers belong to this ministry.</p>';
        else {
            echo '<p>'.($rules?'Required certifications as of '.esc_html($today).'. Expiring soon means within 30 days. Save changes to refresh this list.':'No required certifications saved for this ministry.').'</p>';
            if ($rules && $canEmail) echo '<button type="button" class="button button-primary" data-cert-email>Preview certification emails</button><p>Includes all active ministers with missing, expired or soon-to-expire certificates, regardless of filters. Pending renewals are skipped.</p>';
            echo '<label>Find a minister<input type="search" data-cert-search></label>';
            if ($rules) echo '<label><input type="checkbox" data-cert-issues> Only show ministers needing attention or expiring soon</label>';
            echo '<div class="sv-cert-list">'.implode('',$rows).'</div><p hidden data-cert-empty>No matching ministers.</p>';
        }
        echo '</details>';
    }
}

function ministry_cert_fields($state) {
    hidden('manage_requirements',1);
    echo '<h3>Certifications</h3><p>Select the training or clearances that apply to this ministry. Unchecking the last ministry archives the certification and keeps its records.</p>';
    foreach ($state['requirements']??[] as $key=>$rule) {
        if ($rule['mode']==='archived') continue;
        echo '<label><input type="checkbox" name="cert_keys[]" value="'.esc_attr($key).'"> '.esc_html($rule['name'].' · '.REQUIREMENT_MODES[$rule['mode']].($rule['expiry']?' · Expiration required':'')).'</label>';
    }
    echo '<details><summary>+ New certification for this ministry</summary>';
    input('Training or clearance','new_cert');
    echo '<label><input type="checkbox" name="new_expiry"> Require an expiration date</label><label>Scheduling policy';
    dropdown('new_policy',['track'=>'Track only','required'=>'Required to serve'],'track');
    echo '</label><p>Track only lets you collect records first. Required to serve checks eligibility on the service date.</p></details>';
    hidden('ministry_complete',1);
}

function requirement_panel($state) {
    echo '<dialog class="parish-dialog sv-ministry-modal" id="sv-library" aria-label="Certification library"><button type="button" class="button" data-close-role>Close</button><h2>Certification library</h2><p>Changes here affect all linked ministries. To assign a certification to just one ministry, edit that ministry.</p><details open><summary><strong>Requirements and certifications ('.count($state['requirements']??[]).')</strong></summary>
    <p>Share one training or clearance across ministries. Track only lets you enter records in Ministers before enforcing a requirement. Required checks the service date. Existing assignments stay in place for review.</p>';
    foreach ([''=>[]]+($state['requirements']??[]) as $key=>$rule) {
        echo '<details><summary>'.esc_html($key?$rule['name'].' · '.REQUIREMENT_MODES[$rule['mode']].' · '.implode(', ',array_intersect_key($state['roles'],array_flip($rule['roles']))):'Add requirement').'</summary>';
        form('save_requirement');
        hidden('req_id',$key);
        input('Training or clearance','req_name',$rule['name']??'','text',true);
        checks('Ministries','req_roles',$state['roles'],$rule['roles']??[]);
        echo '<label><input type="checkbox" name="req_expiry" '.checked(!empty($rule['expiry']),true,false).'> Require an expiration date</label><label>Scheduling policy';
        dropdown('req_mode',REQUIREMENT_MODES,$rule['mode']??'track');
        echo '</label>';
        finish('Save requirement',true);
        echo '</details>';
    }
    echo '</details></dialog>';
}

function certification_fields($state,$person) {
    $open=false;
    foreach ($state['requirements']??[] as $key=>$rule) {
        if ($rule['mode']==='archived') continue;
        if (!$open) echo '<details><summary>Training and certifications</summary><p>Enter verified dates only. Leave both dates blank for missing records. The expiration day is included.</p>';
        $open=true;
        $record=$person['certifications'][$key]??[];
        echo '<fieldset><legend>'.esc_html($rule['name'].' · '.credential_status($rule,$record,current_time('Y-m-d'))).'</legend><small>'.esc_html(REQUIREMENT_MODES[$rule['mode']].' · '.implode(', ',array_intersect_key($state['roles'],array_flip($rule['roles'])))).'</small>';
        input('Valid from','cert_from_'.$key,$record['from']??'','date');
        input($rule['expiry']?'Expires on':'Expires on (optional)','cert_until_'.$key,$record['until']??'','date');
        if ($record) echo '<label><input type="checkbox" name="cert_remove_'.$key.'"> Remove this record</label>';
        echo '</fieldset>';
    }
    if ($open) echo '</details>';
}

function save_certifications($state,$previous,&$person) {
    $records=$previous['certifications']??[];
    foreach ($state['requirements']??[] as $key=>$rule) {
        if ($rule['mode']==='archived' || !isset($_POST['cert_from_'.$key])) continue;
        if (isset($_POST['cert_remove_'.$key])) { unset($records[$key]); continue; }
        $from=field('cert_from_'.$key,false);
        $until=field('cert_until_'.$key,false);
        if (!$from && !$until && !isset($records[$key])) continue;
        if (($records[$key]??null)===compact('from','until')) continue;
        require_valid($from!=='' && (!$rule['expiry'] || $until!=='') && ($until==='' || day($until)>=day($from)), $rule['name'].' — enter a start date and a valid expiration date, or remove the record.');
        day($from);
        $records[$key]=compact('from','until');
    }
    if ($records) $person['certifications']=$records;
}

function validate_requirements($state,$check) {
    $check(is_array($state['requirements']??[]));
    foreach ($state['requirements']??[] as $key=>$r) {
        $check(wp_is_uuid($key) && is_string($r['name']??null) && trim($r['name'])!=='' && is_bool($r['expiry']??null)
            && isset(REQUIREMENT_MODES[$r['mode']??'']) && is_array($r['roles']??null) && ($r['roles'] || $r['mode']==='archived'));
        foreach ($r['roles'] as $role) $check(is_int($role) && isset($state['roles'][$role]));
    }
    foreach ($state['people'] as $p) {
        validate_renewal_history($p,$check);
        $check(is_array($p['certifications']??[]));
        foreach ($p['certifications']??[] as $key=>$c) {
            $check(isset($state['requirements'][$key]) && is_string($c['from']??null) && is_string($c['until']??null));
            day($c['from']);
            if ($c['until']!=='') $check(day($c['until'])>=day($c['from']));
        }
    }
}

function certification_report($state,$showAssignments=true) {
    if (empty($state['requirements'])) return;
    $today=current_time('Y-m-d');
    $soon=day($today)->modify('+30 days')->format('Y-m-d');
    $issues=$conflicts=[];
    foreach ($state['people'] as $p) {
        if (!$p['active']) continue;
        foreach ($state['requirements'] as $key=>$rule) {
            if ($rule['mode']==='archived' || !array_intersect($rule['roles'],$p['roles'])) continue;
            $record=$p['certifications'][$key]??[];
            $status=credential_status($rule,$record,$today);
            if ($status==='Current') {
                if (!$record['until'] || $record['until']>$soon) continue;
                $status='Expires soon';
            }
            $issues[]=$p['name'].' · '.$rule['name'].' · '.REQUIREMENT_MODES[$rule['mode']].' · '.$status.' '.($status==='Not yet valid'?$record['from']:($record['until']??''));
        }
    }
    foreach (($showAssignments?$state['events']:[]) as $event) {
        if ($event['date']<$today) continue;
        foreach ($event['slots'] as $slot) {
            $p=$state['people'][$slot['who']]??null;
            if (!$p || !empty($slot['arrival'])) continue;
            $gaps=certification_gaps($state,$p,$slot['role'],$event['date']);
            if ($gaps) $conflicts[]=$event['date'].' '.$event['start'].' · '.($event['live']?'Published':'Draft').' · '.$state['services'][$event['service']]['name'].' · '.$state['roles'][$slot['role']].' · '.$p['name'].' · '.implode(', ',$gaps);
        }
    }
    sort($conflicts);
    sort($issues);
    echo '<section class="pr-card"><h3>Training and certifications</h3>';
    $groups=['Missing, invalid or expiring within 30 days'=>$issues];
    if ($showAssignments) $groups=['Assignments to review'=>$conflicts]+$groups;
    foreach ($groups as $title=>$rows) {
        echo '<details><summary>'.esc_html($title).' ('.count($rows).')</summary><ul>';
        foreach ($rows as $row) echo '<li>'.esc_html($row).'</li>';
        echo '</ul></details>';
    }
    echo '</section>';
}
