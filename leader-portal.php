<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function leader_allowed($state,$role,$permission) {
    $tab=['schedule'=>'schedule','members'=>'people','email'=>'messages'][$permission]??'';
    if (($scope=ministry_section_access($state,$tab))!==null) {
        return ($scope[$role]??'none')==='edit';
    }
    $a=$GLOBALS['serviam_account']??[];
    $person=$a['people'][0]??0;
    return $role && !empty($a['active']) && count($a['people'])===1 &&
        !empty($a['leader_access'][$role][$permission]) && isset($state['roles'][$role]) &&
        !empty($state['people'][$person]['active']) && in_array($person,$state['leaders'][$role]??[],true);
}

function leader_services($state,$role) {
    $options=[];
    foreach ($state['services'] as $id=>$service) {
        if (in_array($role,rule_roles($service),true)) $options[$id]=service_label($service);
    }
    return $options;
}

function leader_recipients($state,$role) {
    $groups=[];
    foreach ($state['people'] as $id=>$p) {
        if ($p['active'] && in_array($role,$p['roles'],true))
            foreach (notice_targets($state,$p,'groups') as $address) $groups[$address][]=$id;
    }
    return $groups;
}

function leader_publishable($state,$role,$plan) {
    if (($state['plans'][$plan]['roles']??[])!==[$role]) return [];
    $keys=[];
    foreach ($state['events'] as $key=>$e) {
        if (($e['plan']??0)!==$plan) continue;
        foreach ($e['slots'] as $slot) if ($slot['role']!==$role) return [];
        if (!$e['live'] && upcoming($e)) $keys[]=$key;
    }
    return $keys;
}

function leader_action(&$state,$raw,$op) {
    $role=absint(field('role'));
    if ($op==='leader_request_member') return request_new_member($state,$raw,$role);
    if (in_array($op,['leader_add_member','leader_remove_member'],true)) {
        $notice=change_leader_membership($state,$role,$op==='leader_add_member');
        persist($state,$raw);
        set_transient(session_key().'_members',$role,120);
        return $notice;
    }
    require_valid(leader_allowed($state,$role,$op==='leader_email'?'email':'schedule'),'You do not have access to this ministry.');
    $before=$state;
    if ($op==='leader_email') {
        $draft=posted_message($state,'announcement');
        $groups=leader_recipients($state,$role);
        require_valid($groups && !empty($_POST['confirm_send']),'Confirm the ministry email before sending.');
        $sent=0;
        [$busy]=workload($state);
        foreach ($groups as $address=>$ids) {
            if (deliver_notice($state,'announcement',$address,[],$draft,people:$ids,busy:$busy,role:$role,scope:$role)) $sent++;
        }
        return $state['roles'][$role].' · '.$sent.' of '.count($groups).' emails accepted for delivery.';
    }
    if ($op==='leader_create') {
        $from=field('from');
        $to=field('to');
        dates($from,$to);
        require_valid($from>=current_time('Y-m-d'),'Choose today or a future start date.');
        $services=array_values(array_intersect(array_keys(leader_services($state,$role)),(array)($_POST['services']??[])));
        require_valid($services,'Select at least one service for this ministry.');
        foreach ($state['events'] as $e) {
            if ($e['date']<$from || $e['date']>$to || !in_array($e['service'],$services,true)) continue;
            require_valid(!in_array($role,array_column($e['slots'],'role'),true),'This ministry already has a schedule for '.$e['date'].'. Choose a different period.');
        }
        $plan=build_plan($state,['name'=>field('name'),'roles'=>[$role],'services'=>$services,'from'=>$from,'to'=>$to,'annual_mode'=>'signup']);
        if (!empty($_POST['auto_fill'])) fill($state,$plan['keys']);
        persist($state,$raw);
        $action='create_plan';
        $notice='Draft created. Review the assignments before publishing.';
    } else {
        require_valid($op==='leader_publish' && !empty($_POST['confirm_publish']));
        $keys=leader_publishable($state,$role,absint(field('plan')));
        require_valid($keys,'Only upcoming drafts dedicated to this ministry can be published here.');
        $review=schedule_review($state,array_intersect_key($state['events'],array_flip($keys)),false,true);
        require_valid(!$review['blocked'],'Resolve the assignment conflicts shown in the schedule review first.');
        require_review_acceptance($review);
        foreach ($keys as $key) {
            $state['events'][$key]['live']=true;
            unset($state['events'][$key]['last_public']);
        }
        save_with_rotation_notices($state,$raw,$keys);
        $action='publish';
        $notice='Published '.count($keys).' upcoming services.'.email_schedule_changes($state,$review['changes']);
    }
    administrator_activity($before,$state,$action);
    leader_activity($before,$state,$action);
    return $notice;
}

function leader_overview($state,$role,$schedule,$members,$email) {
    $stats=$attention=$drafts=[];
    $next=null;
    if ($schedule) {
        $published=$positions=$open=$subs=0;
        $events=array_filter($state['events'],'ParishRoster\\upcoming');
        uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
        foreach ($events as $key=>$event) {
            $slots=array_filter($event['slots'],fn($slot)=>$slot['role']===$role);
            if (!$slots) continue;
            $target=leader_service_target($role,$key);
            $title=event_title($state,$event);
            if (!$event['live']) {
                $plan=$event['plan']??0;
                $drafts[$plan]??=['target'=>$target,'name'=>$state['plans'][$plan]['name']??'Existing dates','count'=>0,'open'=>0];
                $drafts[$plan]['count']++;
                foreach ($slots as $slot) if (!$slot['who']) $drafts[$plan]['open']++;
                continue;
            }
            $published++;
            $positions+=count($slots);
            $gaps=$requests=0;
            foreach ($slots as $slot) {
                if (!empty($slot['arrival'])) continue;
                if (!$slot['who']) $gaps++;
                elseif (!empty($slot['request'])) $requests++;
            }
            $open+=$gaps;
            $subs+=$requests;
            $line=compact('title','target','gaps','requests');
            $next??=$line;
            if ($gaps || $requests) $attention[]=$line;
        }
        $stats=['Published services'=>$published,'Positions filled'=>($positions-$open).' / '.$positions,'Open positions'=>$open,'Sub requests'=>$subs];
    }
    if ($members) {
        $leader=$GLOBALS['serviam_account']['people'][0]??0;
        $stats['Active ministers']=count(array_filter($state['people'],fn($p)=>$p['active'] && in_array($role,$p['roles'],true)));
        $stats['My pending requests']=count(array_filter($state['member_requests']??[],fn($r)=>$r['role']===$role && $r['leader']===$leader));
    }
    if ($email) $stats['Message destinations']=count(leader_recipients($state,$role));
    return compact('stats','next','attention','drafts');
}

function leader_service_target($role,$key) {
    return 'sv-duty-'.(int)$role.'-'.md5((string)$key);
}

function leader_dashboard($state,$role,$schedule,$members,$email) {
    $data=leader_overview($state,$role,$schedule,$members,$email);
    echo '<div class="sv-lead-board"><dl>';
    foreach ($data['stats'] as $label=>$value) echo '<div><dt>'.esc_html($label).'</dt><dd>'.esc_html($value).'</dd></div>';
    echo '</dl>';
    if ($email && communications_paused()) echo '<p role="status">Parish messaging is paused.</p>';
    if ($schedule) {
        $next=$data['next'];
        echo '<h3>Next published service</h3>';
        if ($next) echo '<a href="#'.$next['target'].'">'.esc_html($next['title']).'</a>';
        else echo '<p>No upcoming published services.</p>';
        echo '<h3>Needs coverage</h3>';
        if (!$data['attention']) echo '<p>No open positions or substitute requests on upcoming published services.</p>';
        foreach ($data['attention'] as $i=>$line) {
            if ($i===4) echo '<details><summary>Show '.(count($data['attention'])-4).' more services</summary>';
            $badges=[];
            if ($line['gaps']) $badges[]=$line['gaps'].' open';
            if ($line['requests']) $badges[]=$line['requests'].($line['requests']===1?' sub request':' sub requests');
            echo '<a class="sv-lead-item" href="#'.$line['target'].'"><span>'.esc_html($line['title']).'</span><b>'.implode(' · ',$badges).' →</b></a>';
        }
        if (count($data['attention'])>4) echo '</details>';
        if ($data['drafts']) {
            echo '<h3>Upcoming drafts</h3>';
            foreach ($data['drafts'] as $draft) {
                echo '<a class="sv-lead-item" href="#'.$draft['target'].'"><span>'.esc_html($draft['name']).'</span><b>'.$draft['count'].($draft['count']===1?' service':' services').' · '.$draft['open'].' open →</b></a>';
            }
        }
    }
    echo '</div>';
}

function leader_workspace($state,$busy) {
    $notice=session_key().'_notice';
    if ($message=get_transient($notice)) {
        delete_transient($notice);
        echo '<p role="status">'.esc_html($message).'</p>';
    }
    $boards=[];
    foreach ($state['roles'] as $role=>$label) {
        $schedule=ministry_schedule_access($state)===null && leader_allowed($state,$role,'schedule');
        $email=ministry_section_access($state,'messages')===null && leader_allowed($state,$role,'email');
        $members=ministry_section_access($state,'people')===null && leader_allowed($state,$role,'members');
        if (!$schedule && !$email && !$members) continue;
        $boards[$role]=[$schedule,$members,$email];
    }
    if (!$boards) {
        if (empty($GLOBALS['serviam_account']['roles'])) echo '<p>No leader tools available here. Check Parish Administration or contact your coordinator.</p>';
        return;
    }
    echo '<h2>Ministry leader dashboard</h2>';
    if (count($boards)>1) {
        echo '<nav class="sv-home-links" aria-label="Jump to ministry">';
        foreach ($boards as $role=>$_) echo '<a href="#sv-lead-'.(int)$role.'">'.esc_html($state['roles'][$role]).'</a>';
        echo '</nav>';
    }
    foreach ($boards as $role=>[$schedule,$members,$email]) {
        echo '<section class="sv-lead-panel" id="sv-lead-'.(int)$role.'"><h2>'.esc_html($state['roles'][$role]).'</h2>';
        leader_dashboard($state,$role,$schedule,$members,$email);
        echo '<h3>Ministry tools</h3>';
        if ($members) {
            leader_members_panel($state,$role);
            member_request_history($state,$role);
        }
        if ($email) leader_email_panel($state,$role);
        if ($schedule) leader_schedule_panel($state,$role,$busy);
        echo '</section>';
    }
}

function leader_email_panel($state,$role) {
            $label=$state['roles'][$role];
            $count=count(leader_recipients($state,$role));
            echo '<details><summary>'.(!empty($state['sms_notifications'])?'Message':'Email').' ministers · '.$count.($count===1?' address':' addresses').'</summary>';
            if ($count) {
                portal_form('leader_email',0);
                hidden('role',$role);
                input('Subject','subject','','text',true);
                echo '<label>Message<textarea name="body" rows="7" style="display:block;width:100%" required></textarea></label>
                    <p>Use [first_name], [upcoming_assignments] or [open_positions] to personalize each message. Lists show only this ministry.</p>
                    <label><input type="checkbox" name="confirm_send" required> Send to all active ministers with '.(!empty($state['sms_notifications'])?'email or text enabled':'email').' in '.esc_html($label).'</label>';
                finish('Send ministry message');
            } else echo '<p>No reachable subscribers.</p>';
            echo '</details>';
}

function leader_schedule_panel($state,$role,$busy) {
    $services=leader_services($state,$role);
    if ($services) {
        echo '<details><summary>Create a schedule</summary>';
        portal_form('leader_create',0);
        hidden('role',$role);
        input('Schedule name','name','','text',true);
        input('Start date','from',current_time('Y-m-d'),'date',true);
        input('End date','to','','date',true);
        checks('Services','services',$services,[]);
        echo '<p>Recurring assignments and rotations apply automatically. Annual services use volunteer sign-up. Select only the services you want.</p>
            <label><input type="checkbox" name="auto_fill"> Auto-fill remaining eligible positions</label>';
        finish('Create draft');
        echo '</details>';
    }
    $plans=[];
    foreach ($state['events'] as $key=>$event) {
        if (!upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if ($slot['role']===$role) $plans[$event['plan']??0][$key][$i]=$slot;
        }
    }
    if (!$plans) echo '<p>No upcoming assignments to manage.</p>';
    foreach ($plans as $plan=>$events) {
        $title=$state['plans'][$plan]['name']??'Existing dates';
        $open='';
        echo '<details'.$open.'><summary>'.esc_html($title).' · '.count($events).(count($events)===1?' service':' services').'</summary>';
        foreach ($events as $key=>$slots) {
            $event=$state['events'][$key];
            echo '<h4 tabindex="-1" id="'.leader_service_target($role,$key).'">'.esc_html(event_title($state,$event)).' · '.($event['live']?'Published':'Draft').'</h4>';
            foreach ($slots as $i=>$slot) {
                if (!empty($slot['arrival'])) { echo '<p>Attendance recorded</p>'; continue; }
                $choices=[];
                foreach ($state['people'] as $id=>$person) {
                    if ($slot['who']===$id || can_cover($state,$id,$key,$i,$busy)) $choices[$id]=$person['name'];
                }
                sort_minister_options($choices,$state['people']);
                if (!empty($slot['request']) && $slot['who']) echo '<strong>Substitute requested · '.esc_html($state['people'][$slot['who']]['name']??'Minister').'</strong>';
                portal_form('staff',0,$key,$i);
                dropdown('staff_id',[0=>!empty($slot['rotation_open'])?'Open for volunteers':'Open']+$choices,$slot['who']);
                finish($event['live']?'Update & notify':'Save assignment');
            }
        }
        if ($draftKeys=leader_publishable($state,$role,$plan)) {
            $review=schedule_review($state,array_intersect_key($state['events'],array_flip($draftKeys)),false,true);
            echo '<h4>Schedule publication readiness</h4>';
            if ($review['blocked']) { echo readiness_sections($review,false).'</details>'; continue; }
            portal_form('leader_publish',0);
            echo readiness_sections($review,true);
            hidden('plan',$plan);
            hidden('role',$role);
            echo '<label><input type="checkbox" name="confirm_publish" required> Publish upcoming drafts and email volunteers for rotation openings</label>';
            finish('Publish schedule');
        } elseif (array_filter(array_keys($events),fn($key)=>!$state['events'][$key]['live'])) {
            echo '<p>Ask a parish administrator to publish shared schedules or ungrouped dates.</p>';
        }
        echo '</details>';
    }
}
