<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const GAP_TIMING='serviam_gap_timing';
const GAP_SENT='serviam_gap_sent';

const GAP_INTERVALS=[0=>'Off',1=>'Every hour',2=>'Every 2 hours',4=>'Every 4 hours',6=>'Every 6 hours',12=>'Every 12 hours',24=>'Every day'];
const GAP_HISTORY='serviam_gap_history';

function gap_position_key($key,$event,$role,$i) {
    return hash('sha256',serialize([$key,$event['service'],$event['date'],$event['start'],$role,$i]));
}

function record_gap_delivery($address,$batch,$ok,$automatic=false) {
    $history=get_option(GAP_HISTORY,[]);
    $at=time();
    foreach ($batch['ids'] as $id=>$_) {
        $old=$history[$id]??[];
        $repeat=$old && (isset($old['clear'])===!isset($batch['positions'][$id])) && !($old['cleared']??$old['ok']);
        if (isset($batch['positions'][$id])) {
            $history[$id]=$batch['positions'][$id]+compact('address','at','ok');
        } elseif (isset($history[$id])) {
            $history[$id]['clear']=$at;
            $history[$id]['cleared']=$ok;
        } else continue;
        unset($history[$id]['escalated']);
        $history[$id]['retries']=$repeat?(int)($old['retries']??0)+(int)$automatic:0;
        if ($repeat && !$ok && isset($old['escalated'])) $history[$id]['escalated']=$old['escalated'];
    }
    foreach ($batch['ids'] as $id=>$_) if (isset($history[$id])) $history[$id]['attempt']=wp_generate_uuid4();
    update_option(GAP_HISTORY,$history,false);
}

add_action('parish_reminder_tick',function(){
    $history=get_option(GAP_HISTORY,[]);
    $keep=array_filter($history,fn($row)=>$row['expires']>time()-30*DAY_IN_SECONDS);
    if ($keep!==$history) update_option(GAP_HISTORY,$keep,false);
},22);

function gap_settings_screen($state) {
    if (!management_allowed($state,'gap_settings')) return;
    $config=get_option(GAP_TIMING,[]);
    $choices=[0=>'Off',1=>'1 day before'];
    for ($n=2;$n<=30;$n++) $choices[$n]="$n days before";
    echo '<section><h2>Open position alerts</h2><p>Send a summary of unfilled positions in upcoming published services, including vacancies that are closed to volunteer sign-up. This does not open sign-ups or email volunteers.</p>';
    form('gap_settings');
    echo '<div class="line">';
    foreach (['leaders'=>'Ministry leaders','admin'=>'Administrator'] as $key=>$label) {
        echo '<label>'.$label;
        dropdown('gap_'.$key,$choices,$config[$key]??0);
        echo '</label>';
    }
    echo '</div><label><input type="checkbox" name="gap_subs" value="1" '.checked(!empty($config['subs']),true,false).'> Include unanswered substitute requests</label>';
    echo '<label><input type="checkbox" name="gap_filled" value="1" '.checked(!empty($config['filled']),true,false).'> Email previous alert recipients when coverage is complete</label>';
    echo '<p>On the next hourly check, leaders hear when their ministry is covered and the administrator hears when the entire service is covered. Unanswered substitute requests delay the all-clear.</p>';
    echo '<p>All active leaders with email addresses receive alerts for their ministries. The administrator receives a parish-wide summary at the address set in Administrator notifications, falling back to the WordPress administration email.</p>';
    $missing=[];
    foreach ($state['roles'] as $role=>$label) if (!gap_leaders($state,$role)) $missing[]=$label;
    if ($missing) echo '<p><strong>No reachable leader</strong> · '.esc_html(implode(', ',$missing)).'. Assign leaders in Ministries.</p>';
    echo '<p>Serviam checks hourly starting at the service time on the chosen day. Late openings are included until the service starts. Each opening is reported once per address. These settings stay on this site.</p>';
    echo '<h3>Automatic retries</h3><div class="line"><label>Retry failed coverage emails';
    dropdown('gap_hours',GAP_INTERVALS,$config['retry_hours']??1);
    echo '</label><label>Retries before notifying the administrator';
    dropdown('gap_limit',array_combine(range(1,10),range(1,10)),$config['retry_limit']??3);
    echo '</label></div><p>The initial email and manual retries do not count. After the last failed retry, Serviam sends one summary to the administrator. Off stops automatic retries and escalation. Manual retries remain available.</p>';
    finish('Save open position alerts',true);
    echo '</section>';
}

function save_gap_settings() {
    $config=['filled'=>!empty($_POST['gap_filled']),'subs'=>!empty($_POST['gap_subs'])];
    foreach (['leaders','admin'] as $key) {
        $value=field('gap_'.$key);
        require_valid(ctype_digit($value) && (int)$value<=30,'Choose Off or 1 to 30 days.');
        $config[$key]=(int)$value;
    }
    $hours=isset($_POST['gap_hours'])?field('gap_hours'):'1';
    $limit=isset($_POST['gap_limit'])?field('gap_limit'):'3';
    require_valid(ctype_digit($hours) && isset(GAP_INTERVALS[$hours]) && ctype_digit($limit) && $limit>=1 && $limit<=10,'Choose a retry interval and 1 to 10 retries.');
    $config['retry_hours']=(int)$hours;
    $config['retry_limit']=(int)$limit;
    update_option(GAP_TIMING,$config,false);
    require_valid(get_option(GAP_TIMING)===$config,'Could not save open position alerts.');
    return 'Open position alerts saved.';
}

function gap_leaders($state,$role) {
    $addresses=[];
    foreach ($state['leaders'][$role]??[] as $id) {
        $p=$state['people'][$id]??[];
        if (!empty($p['active']) && is_email($p['email'])) $addresses[]=strtolower($p['email']);
    }
    return array_unique($addresses);
}

function gap_scope($key,$event,$address,$role) {
    return hash('sha256',serialize([$key,$event['service'],$event['date'],$event['start'],$address,(string)$role]));
}

// Rebuild recipients from current permissions. The ledger contains hashes only.
function filled_batches($state,$config,$sent,$now) {
    $pending=[];
    foreach ($sent as $id=>$entry) if (is_array($entry)) $pending[$entry['scope']][]=$id;
    if (!$pending) return [];
    $admin=strtolower((string)(administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'))));
    $result=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || !$event['slots'] || new \DateTimeImmutable($event['date'].' '.$event['start'],wp_timezone())<=$now) continue;
        $roles=[];
        $open=[];
        foreach ($event['slots'] as $slot) {
            $roles[$slot['role']]=true;
            if (empty($slot['arrival']) && (empty($slot['who']) || !empty($slot['request']))) $open[$slot['role']]=true;
        }
        $targets=[];
        if (!empty($config['leaders'])) foreach (array_diff_key($roles,$open) as $role=>$_) {
            foreach (gap_leaders($state,$role) as $address) $targets[$address][$role]=$state['roles'][$role];
        }
        if (!$open && !empty($config['admin']) && $admin) $targets[$admin][0]='All ministries';
        foreach ($targets as $address=>$labels) {
            $covered=[];
            foreach ($labels as $role=>$label) {
                $scope=gap_scope($key,$event,$address,$role);
                if (empty($pending[$scope])) continue;
                $covered[$role]=$label;
                foreach ($pending[$scope] as $id) $result[$address]['ids'][$id]=true;
            }
            if ($covered) $result[$address]['lines'][]=event_title($state,$event).' · '.($covered[0]??implode(', ',$covered));
        }
    }
    return $result;
}

function gap_batches($state,$config,$sent,$now,$only=null) {
    $admin=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
    $events=$state['events'];
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $batches=[];
    foreach ($events as $key=>$event) {
        if (!$event['live']) continue;
        $start=new \DateTimeImmutable($event['date'].' '.$event['start'],wp_timezone());
        if ($start<=$now) continue;
        $due=[];
        foreach (['admin','leaders'] as $group) {
            $days=(int)($config[$group]??0);
            $due[$group]=$days>0 && $days<=30 && $now>=$start->modify("-$days days");
        }
        if (!$due['admin'] && !$due['leaders']) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if (!empty($slot['arrival'])) continue;
            $sub=!empty($slot['who']);
            if ($sub && (empty($config['subs']) || empty($slot['request']))) continue;
            $role=$slot['role'];
            $addresses=$due['leaders']?gap_leaders($state,$role):[];
            if ($due['admin'] && $admin) $addresses[]=strtolower($admin);
            $label=event_title($state,$event).' · '.$state['roles'][$role].($sub?' · Substitute needed':' · Open');
            foreach (array_unique($addresses) as $address) {
                $id=hash('sha256',serialize([$address,$key,$event['service'],$event['date'],$event['start'],$role,$i,$sub?$slot['request']:null]));
                if (($only!==null && !isset($only[$id])) || isset($sent[$id])) continue;
                $expires=$start->getTimestamp();
                $scope=gap_scope($key,$event,$address,($due['admin'] && $address===strtolower((string)$admin))?0:$role);
                $names=[];
                if ($due['leaders']) foreach ($state['leaders'][$role]??[] as $leader) {
                    $person=$state['people'][$leader]??[];
                    if (!empty($person['active']) && strtolower($person['email']??'')===$address) $names[]=$person['name'];
                }
                if ($due['admin'] && $address===strtolower((string)$admin)) $names[]='Administrator';
                $labelText=implode(', ',$names);
                $batches[$address]['positions'][$id]=['slot'=>gap_position_key($key,$event,$role,$i),'label'=>$labelText,'expires'=>$expires];
                $batches[$address]['ids'][$id]=!empty($config['filled'])?compact('expires','scope'):$expires;
                $batches[$address]['lines'][$label]=($batches[$address]['lines'][$label]??0)+1;
            }
        }
    }
    return $batches;
}

function can_resend_gap($state) {
    return isset(management_tabs($state)['schedule'],management_tabs($state,true)['messages'])
        && notification_scope($state)===null;
}

// Build a fresh retry list from failed attempts only, preserving per-address summaries.
function failed_gap_jobs($state,$now,$history=null) {
    $history??=get_option(GAP_HISTORY,[]);
    $config=get_option(GAP_TIMING,[]);
    $sent=get_option(GAP_SENT,[]);
    $open=$clear=$jobs=[];
    foreach ($history as $id=>$row) {
        if (isset($row['clear'])) {
            if (!$row['cleared'] && !empty($config['filled']) && isset($sent[$id]['scope'])) $clear[$id]=$sent[$id];
        } elseif (!$row['ok']) $open[$id]=true;
    }
    $groups=[
        'gap_alert'=>$open?gap_batches($state,$config,[],$now,$open):[],
        'gap_filled'=>$clear?filled_batches($state,$config,$clear,$now):[]
    ];
    foreach ($groups as $kind=>$batches) foreach ($batches as $address=>$batch) {
        $attempts=array_intersect_key($history,$batch['ids']);
        $jobs[]=compact('kind','address','batch')+['version'=>hash('sha256',serialize($attempts))];
    }
    return $jobs;
}

function gap_jobs_version($jobs) {
    return hash('sha256',serialize(array_column($jobs,'version')));
}

function deliver_gap_batch($state,$kind,$address,$batch,$sent) {
    if ($kind==='gap_filled') {
        $values=['filled_list'=>implode("\n",$batch['lines'])];
        $reserved=array_diff_key($sent,$batch['ids']);
    } else {
        $lines=[];
        foreach ($batch['lines'] as $label=>$count) $lines[]=$label.' × '.$count;
        $values=['coverage_list'=>implode("\n",$lines),'open_count'=>(string)count($batch['ids'])];
        $reserved=$sent+$batch['ids'];
    }
    [$subject,$body]=render_message($state,$kind,$values);
    if ($reserved!==$sent) require_valid(update_option(GAP_SENT,$reserved,false),'Could not reserve this alert. Refresh and try again.');
    $ok=send_email($kind,$address,$subject,$body);
    if (!$ok && $reserved!==$sent) update_option(GAP_SENT,$sent,false);
    record_gap_delivery($address,$batch,$ok);
    return $ok;
}

function resend_gap($id,$version,$clear) {
    global $wpdb;
    $lock='sv_gaps_'.md5(DB_NAME.$wpdb->prefix);
    require_valid($wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock)),'Coverage alerts are running. Refresh and try again.');
    try {
        foreach ([GAP_HISTORY,GAP_SENT,GAP_TIMING] as $option) wp_cache_delete($option,'options');
        [$state]=read_state();
        require_valid(can_resend_gap($state),'You need parish-wide schedule access and permission to send messages.');
        require_valid(!transmission_paused(),'Communications are paused.');
        if ($id==='bulk') {
            $jobs=failed_gap_jobs($state,current_datetime());
            require_valid($jobs && hash_equals(gap_jobs_version($jobs),$version),'The retry list changed. Refresh the dashboard and review the remaining failures.');
            $accepted=$failed=0;
            foreach ($jobs as $job) {
                if (transmission_paused()) break;
                if (deliver_gap_batch($state,$job['kind'],$job['address'],$job['batch'],get_option(GAP_SENT,[]))) $accepted++;
                else $failed++;
            }
            $skipped=count($jobs)-$accepted-$failed;
            return "Coverage retries · $accepted accepted by WordPress · $failed failed · $skipped skipped.";
        }
        $row=get_option(GAP_HISTORY,[])[$id]??null;
        require_valid($row && hash_equals(hash('sha256',serialize($row)),$version),'This alert has changed. Refresh the dashboard.');
        $address=$row['address'];
        $config=get_option(GAP_TIMING,[]);
        $sent=get_option(GAP_SENT,[]);
        $now=current_datetime();
        if ($clear) {
            require_valid(!empty($config['filled']) && isset($row['clear']) && !$row['cleared'] && isset($sent[$id]['scope']),'There is no pending all-clear retry.');
            $pending=array_filter($sent,fn($entry)=>($entry['scope']??null)===$sent[$id]['scope']);
            $batch=filled_batches($state,$config,$pending,$now)[$address]??[];
            require_valid(isset($batch['ids'][$id]),'Coverage or recipient changed. Refresh the dashboard.');
            $kind='gap_filled';

        } else {
            $batch=gap_batches($state,$config,[],$now,[$id=>true])[$address]??[];
            require_valid(isset($batch['ids'][$id]),'This opening or recipient is no longer eligible for an alert.');
            $kind='gap_alert';
        }
        $ok=deliver_gap_batch($state,$kind,$address,$batch,$sent);
        return $ok?'Email accepted by WordPress.':'Email failed. Check the delivery log and retry.';
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function escalate_gap_failures($state,$config,$now) {
    if (!($config['retry_hours']??1) || transmission_paused()) return;
    $history=get_option(GAP_HISTORY,[]);
    $failed=array_filter($history,fn($row)=>!($row['cleared']??$row['ok'])
        && !isset($row['escalated']) && ($row['retries']??0)>=($config['retry_limit']??3));
    if (!$failed) return;
    $lines=$ids=[];
    foreach (failed_gap_jobs($state,$now,$failed) as $job) {
        $batch=$job['batch'];
        $ids+=$batch['ids'];
        $lines[]=($job['kind']==='gap_alert'?'Open positions':'All-clear').' · '.$job['address'];
        foreach ($batch['lines'] as $label=>$count) $lines[]=$job['kind']==='gap_alert'?$label.' × '.$count:$count;
    }
    if (!$ids || transmission_paused()) return;
    $admin=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
    [$subject,$body]=render_message($state,'gap_exhausted',['failed_list'=>implode("\n",$lines)]);
    $ok=$admin && send_email('gap_exhausted',$admin,$subject,$body);
    foreach ($ids as $id=>$_) $history[$id]['escalated']=$ok;
    update_option(GAP_HISTORY,$history,false);
}

function send_gap_alerts() {
    global $wpdb;
    $config=get_option(GAP_TIMING,[]);
    if ((empty($config['admin']) && empty($config['leaders'])) || transmission_paused()) return;
    $lock='sv_gaps_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return;
    try {
        [$state]=read_state();
        $now=current_datetime();
        $previous=get_option(GAP_SENT,[]);
        $sent=array_filter($previous,fn($entry)=>($entry['expires']??$entry)>$now->getTimestamp());
        if ($sent!==$previous) update_option(GAP_SENT,$sent,false);
        $skip=$pending=$sent;
        $hours=$config['retry_hours']??1;
        foreach (get_option(GAP_HISTORY,[]) as $id=>$row) {
            if ($row['cleared']??$row['ok']) continue;
            $due=$hours && ($row['retries']??0)<($config['retry_limit']??3)
                && ($row['clear']??$row['at'])+$hours*HOUR_IN_SECONDS<=$now->getTimestamp();
            if (isset($row['clear'])) {
                if (!$due) unset($pending[$id]);
            } elseif ($due) unset($skip[$id]);
            else $skip[$id]=true;
        }
        foreach (gap_batches($state,$config,$skip,$now) as $address=>$batch) {
            if (transmission_paused()) break;
            $lines=[];
            foreach ($batch['lines'] as $label=>$count) $lines[]=$label.' × '.$count;
            [$subject,$body]=render_message($state,'gap_alert',['coverage_list'=>implode("\n",$lines),'open_count'=>(string)count($batch['ids'])]);
            // Reserve before handing off to mail. Only confirmed failures are eligible for retry.
            $reserved=$sent+$batch['ids'];
            if ($reserved!==$sent && !update_option(GAP_SENT,$reserved,false)) break;
            $ok=send_email('gap_alert',$address,$subject,$body);
            record_gap_delivery($address,$batch,$ok,true);
            if ($ok) $sent=$reserved;
            elseif ($reserved!==$sent && !update_option(GAP_SENT,$sent,false)) break;
        }
        if (!empty($config['filled'])) foreach (filled_batches($state,$config,$pending,$now) as $address=>$batch) {
            if (transmission_paused()) break;
            [$subject,$body]=render_message($state,'gap_filled',['filled_list'=>implode("\n",$batch['lines'])]);
            $remaining=array_diff_key($sent,$batch['ids']);
            if (!update_option(GAP_SENT,$remaining,false)) break;
            $ok=send_email('gap_filled',$address,$subject,$body);
            record_gap_delivery($address,$batch,$ok,true);
            if ($ok) $sent=$remaining;
            elseif (!update_option(GAP_SENT,$sent,false)) break;
        }
        escalate_gap_failures($state,$config,$now);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
add_action('parish_reminder_tick',__NAMESPACE__.'\send_gap_alerts',21);
