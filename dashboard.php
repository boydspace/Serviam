<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/push-diagnostics.php';
require_once __DIR__.'/broadcasts.php';

// Dashboard is a view of existing permissions, never a new grant.
function dashboard_coverage($state,$scope=null) {
    $now=current_datetime();
    $until=$now->modify('+13 days')->format('Y-m-d');
    $start=$now->format('Y-m-d H:i');
    $open=$subs=$total=0;
    $services=[];
    foreach ($state['events'] as $event) {
        if (empty($event['live']) || $event['date']>$until || $event['date'].' '.$event['start']<=$start) continue;
        $needs=[];
        $count=0;
        foreach ($event['slots'] as $slot) {
            $role=$slot['role'];
            if ($scope!==null && !isset($scope[$role])) continue;
            $count++;
            if (!empty($slot['arrival'])) continue;
            if (empty($slot['who'])) { $open++; $type='open'; }
            elseif (!empty($slot['request'])) { $subs++; $type='sub'; }
            else continue;
            $needs[$role][$type]=($needs[$role][$type]??0)+1;
        }
        if (!$count) continue;
        $total+=$count;
        $services[]=['date'=>$event['date'],'start'=>$event['start'],'plan'=>$event['plan']??0,
            'title'=>$state['services'][$event['service']]['name']??'Service','needs'=>$needs];
    }
    usort($services,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    return compact('open','subs','total','services','until');
}

function dashboard_gap_history($state,$scope,$wp) {
    $now=current_datetime();
    $cutoff=$now->modify('-30 days')->format('Y-m-d');
    $records=[];
    foreach (get_option(GAP_HISTORY,[]) as $id=>$row) $records[$row['slot']][$id]=$row;
    $actions=$jobs=[];
    if ($records && $scope===null && can_resend_gap($state) && !communications_paused()) {
        $jobs=failed_gap_jobs($state,$now);
        $config=get_option(GAP_TIMING,[]);
        foreach (gap_batches($state,$config,[],$now) as $batch) {
            foreach ($batch['ids'] as $id=>$_) $actions[$id]='open';
        }
        if (!empty($config['filled'])) foreach (filled_batches($state,$config,get_option(GAP_SENT,[]),$now) as $batch) {
            foreach ($batch['ids'] as $id=>$_) $actions[$id]='clear';
        }
    }
    $events=$state['events'];
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $groups=['Needs coverage'=>[],'Filled after an alert attempt'=>[],'Past services'=>[]];
    foreach ($events as $key=>$event) {
        if (empty($event['live']) || $event['date']<$cutoff) continue;
        $past=$event['date'].' '.$event['start']<=$now->format('Y-m-d H:i');
        $numbers=[];
        foreach ($event['slots'] as $i=>$slot) {
            $role=$slot['role'];
            if ($scope!==null && !isset($scope[$role])) continue;
            $numbers[$role]=($numbers[$role]??0)+1;
            $history=$records[gap_position_key($key,$event,$role,$i)]??[];
            $open=empty($slot['arrival']) && (empty($slot['who']) || !empty($slot['request']));
            if (!$history && (!$open || $past)) continue;
            $status=$open?(empty($slot['who'])?'Open':'Substitute needed'):'Filled';
            $group=$past?'Past services':($open?'Needs coverage':'Filled after an alert attempt');
            $lines=[];
            foreach ($history as $id=>$row) {
                $recipient=$row['label'].($wp?' · '.$row['address']:'');
                $line=esc_html($recipient.' — '.($row['ok']?'Sent':'Failed').' · '.wp_date('M j, Y g:i a',$row['at']));
                if (isset($row['clear'])) $line.='<br>'.esc_html(($row['cleared']?'All-clear sent':'All-clear failed').' · '.wp_date('M j, Y g:i a',$row['clear']));
                if (!($row['cleared']??$row['ok'])) {
                    $line.='<br>Automatic retries · '.(int)($row['retries']??0);
                    if (isset($row['escalated'])) $line.=$row['escalated']?' · Administrator alert sent':' · Administrator alert failed';
                }
                $action=$actions[$id]??'';
                if (($action==='open' && $open) || ($action==='clear' && isset($row['clear']) && !$row['cleared'])) {
                    $button=$action==='clear'?'Retry all-clear':($row['ok']?'Resend notification':'Retry email');
                    ob_start();
                    form('resend_gap',$button.' to '.$recipient.' for '.event_title($state,$event).'?', 'messages');
                    hidden('gap_id',$id);
                    hidden('gap_version',hash('sha256',serialize($row)));
                    hidden('gap_kind',$action);
                    finish($button);
                    $line.=ob_get_clean();
                }
                $lines[]=$line;
            }
            $position=($state['roles'][$role]??'Ministry').' · '.$numbers[$role];
            $groups[$group][]=[$key,$position,$status,$lines];
        }
    }
    echo '<h3 id="sv-gap-history">Service coverage &amp; notification history</h3><p>Published services · Latest leader and administrator alerts per position in '.esc_html(wp_timezone_string()).'. Sent means accepted by WordPress. Earlier versions did not record recipients by position.</p>';
    if ($jobs) {
        $count=count($jobs);
        $label=$count===1?'1 email':$count.' emails';
        form('resend_gap','Retry '.$label.' for failed open position alerts and all-clear messages?', 'messages');
        hidden('gap_id','bulk');
        hidden('gap_kind','bulk');
        hidden('gap_version',gap_jobs_version($jobs));
        finish('Retry all failed notifications ('.$count.')',true);
    }
    foreach ($groups as $group=>$rows) {
        echo '<details'.($group==='Needs coverage'?' open':'').'><summary><strong>'.esc_html($group).' ('.count($rows).')</strong></summary>';
        if (!$rows) { echo '<p>No matching positions.</p></details>'; continue; }
        echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr><th>Service</th><th>Position</th><th>Status</th><th>Notifications</th></tr></thead><tbody>';
        foreach ($rows as [$key,$position,$status,$lines]) {
            $event=$events[$key];
            $url=add_query_arg(['from'=>$event['date'],'to'=>$event['date']],url('schedule'));
            echo '<tr><td><a href="'.esc_url($url).'">'.esc_html(event_title($state,$event)).'</a></td><td>'.esc_html($position).'</td><td><strong>'.esc_html($status).'</strong></td><td>'.($lines?implode('<br>',$lines):'No alert recorded').'</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
}

function dashboard_accounts($state) {
    $accounts=$state['accounts']??[];
    if (!current_user_can('manage_options')) $accounts=array_filter($accounts,fn($a)=>empty($a['admin_tabs']));
    if ($accounts && function_exists('wp_prime_option_caches')) {
        $keys=[];
        foreach ($accounts as $key=>$a) $keys[]=login_activity_key($key,$a);
        wp_prime_option_caches($keys);
    }
    $never=0;
    foreach ($accounts as $key=>$a) {
        if (!empty($a['active']) && isset($a['tracking_id']) && empty($a['restore_invite']) && !login_activity($key,$a)) $never++;
    }
    return $never;
}

function dashboard_card($number,$label,$hint,$url) {
    echo '<a class="sv-metric" href="'.esc_url($url).'"><span>'.esc_html($label).'</span><strong>'.esc_html((string)$number).'</strong><small>'.esc_html($hint).' →</small></a>';
}

function dashboard_restore($id,$confirm=false,$ticket='') {
    require_valid(current_user_can('manage_options') && ($ticket!==''?$id===0:$id>0),'Choose an available backup.');
    if ($ticket!=='') [$bytes,$label]=cloud_archive($ticket);
    else { $bytes=stored_archive($id); $label='Copy '.$id; }
    [$current,$raw]=read_state();
    $backup=unpack_backup($bytes,backup_password());
    $preview=prepare_restore($backup,$current);
    $binding=hash_hmac('sha256',serialize([$id,$ticket,hash('sha256',$bytes),hash('sha256',$raw),
        get_current_user_id(),wp_get_session_token(),$preview]),wp_salt('nonce'));
    if (!$confirm) {
        $token=bin2hex(random_bytes(24));
        require_valid(set_transient('sv_restore_'.$token,$binding,10*MINUTE_IN_SECONDS),'Unable to save the preview. Try again.');
        return ['summary'=>$label."\n".$preview['summary']."\n\nThis replaces all Serviam scheduler records, including assignments and attendance. Changes since the copy was made will be lost. WordPress content, backup history and cloud settings stay in place.",
            'token'=>$token];
    }
    $token=field('restore_token');
    require_valid(preg_match('/^[a-f0-9]{48}$/D',$token) && field('acknowledge',false)==='yes','Review and confirm this restore first.');
    $key='sv_restore_'.$token;
    require_valid(hash_equals($binding,(string)get_transient($key)) && delete_transient($key),
        'The preview expired or data changed. Preview this copy again.');
    $restored=$preview['state'];
    $safety=persist_restore($restored,$raw,$current,$preview['destinationKey']);
    update_option('parish_tablet_version',wp_generate_uuid4(),false);
    activity_record('backups',$ticket!==''?'Restored cloud backup':'Restored saved backup',$label.' · '.backup_counts($restored));
    return ['message'=>$label.' restored. Review and re-enable portal accounts, then pair tablets again.'.$safety];
}

add_action('wp_ajax_serviam_dashboard_restore',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_dashboard_restore','nonce',false)) wp_send_json_error('Access expired. Refresh the dashboard.',403);
    $GLOBALS['sv_schedule_front']=!empty($_POST['front']);
    try {
        $step=field('step');
        require_valid(in_array($step,['preview','confirm'],true));
        $result=dashboard_restore(absint(field('copy_id')),$step==='confirm',field('cloud_ticket',false));
    } catch (\InvalidArgumentException $error) {
        wp_send_json_error($error->getMessage(),400);
    } catch (\Throwable $error) {
        wp_send_json_error('Cannot verify the result. Refresh the dashboard before retrying.',500);
    }
    wp_send_json_success($result);
});

function dashboard_history($page=1) {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $copies=[];
    if (get_option('serviam_history_schema_backups') && ($table=history_table('backups'))) {
        foreach ((array)$wpdb->get_results("SELECT id,stamp,automatic FROM $table ORDER BY id DESC LIMIT 33") as $row) {
            $copies[$row->id]='Copy '.$row->id.' · '.diagnostic_time($row->stamp).' · '.backup_kind($row->automatic);
        }
    }
    echo '<div data-sv-history><h3 tabindex="-1">Backup history</h3>';
    echo '<p>Pre-restore safety copies use the password entered for that restore. The latest three are kept separately from scheduled backups.</p>';
    if ($copies) {
        echo '<form method="post" class="line" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_copy_download');
        wp_nonce_field('serviam_copy_download','copy_nonce',false);
        echo '<label>Saved local copies<select name="copy_id" style="max-width:100%">';
        foreach ($copies as $id=>$label) echo '<option value="'.(int)$id.'">'.esc_html($label).'</option>';
        echo '</select></label><button class="button">Download .parish</button> <button type="button" class="button" data-sv-restore="'.esc_attr(wp_create_nonce('serviam_dashboard_restore')).'">Preview restore</button></form>';
    } else echo '<p>No local copies available to download.</p>';
    cloud_restore_controls();
    echo '<p>Last 90 days · Local retention limits apply.</p>';
    $rows=[];
    $page=max(1,min(100000,(int)$page));
    if (get_option('serviam_history_schema_activity') && ($table=history_table('activity'))) {
        $rows=$wpdb->get_results($wpdb->prepare("SELECT stamp,source,operation,detail FROM $table
            WHERE category='backups' AND operation IN ('Backup verified','Backup failed','Cloud backup verified','Cloud backup failed','Cloud connection failed','Restored saved backup','Restored cloud backup','Cloud copy removed','Cloud cleanup failed')
            AND stamp >= %d ORDER BY id DESC LIMIT 7 OFFSET %d",time()-90*DAY_IN_SECONDS,6*($page-1)));
    }
    if (!$rows) echo '<p>'.($rows===null?'History unavailable. Check database permissions.':'No backup activity recorded on this page.').'</p>';
    foreach (array_slice((array)$rows,0,6) as $row) {
        $failed=str_ends_with($row->operation,'failed');
        $kind=str_starts_with($row->operation,'Cloud')?'Cloud':'Local';
        if ($row->operation==='Cloud connection failed') $kind='Connection';
        $restored=in_array($row->operation,['Restored saved backup','Restored cloud backup'],true);
        if ($row->operation==='Restored cloud backup') $kind='Cloud';
        echo '<div style="border-top:1px solid #dce1f6;padding:10px 0;overflow-wrap:anywhere"><strong style="color:'.($failed?'#a42938':'#443ca4').'">'.
            $kind.' · '.($restored?'Restored':($failed?'Failed':($row->operation==='Cloud copy removed'?'Removed':'Verified'))).'</strong> · '.esc_html(diagnostic_time($row->stamp)).' · '.
            ($row->source==='WordPress cron'?'Scheduled':'Manual').'<br>'.esc_html($row->detail).'</div>';
    }
    if ($page>1) echo '<button type="button" class="button" data-sv-backup-task="history" data-page="'.($page-1).'">Newer</button> ';
    if (count((array)$rows)>6) echo '<button type="button" class="button" data-sv-backup-task="history" data-page="'.($page+1).'">Older</button>';
    echo '</div>';
}

add_action('admin_post_serviam_copy_download',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.');
    check_admin_referer('serviam_copy_download','copy_nonce');
    try {
        download_snapshot(absint($_POST['copy_id']??0));
    } catch (\Throwable $error) {
        wp_die('Copy unavailable. Refresh the dashboard and choose a saved copy.','Backup unavailable',['back_link'=>true]);
    }
});

function backup_dashboard_assets() {
    if (current_user_can('manage_options')) wp_enqueue_script('serviam-broadcasts',plugins_url('broadcasts.js',__FILE__),[],'1.166.0',true);
    if (current_user_can('manage_options')) wp_enqueue_script('serviam-push-diagnostics',plugins_url('push-diagnostics.js',__FILE__),[],'1.165.0',true);
    if (current_user_can('manage_options')) wp_enqueue_script('serviam-campaign',plugins_url('welcome-campaign.js',__FILE__),[],'1.83.0',true);
    if (current_user_can('manage_options')) wp_enqueue_script('serviam-launch',plugins_url('launch.js',__FILE__),[],'1.81.0',true);
    if (current_user_can('manage_options')) wp_enqueue_script('serviam-backup-actions',plugins_url('backup-actions.js',__FILE__),[],'1.86.0',true);
}
add_action('wp_dashboard_setup',__NAMESPACE__.'\backup_dashboard_assets');

function dashboard_backup_action($task) {
    require_valid(current_user_can('manage_options'));
    $cloud=get_option(CLOUD_ACCOUNT);
    if ($task==='test') {
        if (!$cloud) return 'Connect Google Drive or Dropbox first.';
        $provider=CLOUD_NAMES[$cloud['provider']];
        $ok=check_cloud_authorization(true);
        if ($ok===null) return 'Connection changed. Please test again.';
        activity_record('backups','Tested cloud connection',$provider.($ok?' · Authorized':' · Failed'));
        return $ok?$provider.' authorization verified. No file was uploaded.':$provider.' connection failed. Check connectivity or reconnect in Off-site backups.';
    }
    require_valid($task==='run');
    if (empty(get_option(AUTO_CONFIG)['secret'])) return 'Enable automatic backups and set a backup password first.';
    if (!create_snapshot()) return 'Backup unavailable. Check backup settings or wait for the current run to finish.';
    if (!$cloud) return 'Local backup verified.';
    if ($cloud!==get_option(CLOUD_ACCOUNT)) return 'Local backup verified. Cloud settings changed during the run.';
    return !empty(get_option(CLOUD_RESULT)['ok'])?'Local and cloud backups verified.':'Local backup verified. Cloud upload unverified. Check Off-site backups.';
}

add_action('wp_ajax_serviam_dashboard_backup',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_dashboard_backup','nonce',false)) wp_send_json_error(null,403);
    $task=$_POST['task']??'';
    if ($task==='history') {
        ob_start();
        dashboard_history(absint($_POST['page']??1));
        wp_send_json_success(['html'=>ob_get_clean()]);
    }
    if (!in_array($task,['test','run'],true)) wp_send_json_error(null,400);
    $GLOBALS['sv_schedule_front']=!empty($_POST['front']);
    $message=dashboard_backup_action($task);
    ob_start();
    dashboard_backups(!empty($_POST['compact']));
    wp_send_json_success(['message'=>$message,'html'=>ob_get_clean()]);
});

function dashboard_backups($compact=false) {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $settings=add_query_arg('history','backups',url('settings'));
    $config=get_option(AUTO_CONFIG,[]);
    $enabled=!empty($config['secret']);
    $local=get_option(AUTO_STATUS,[]);
    $lastLocal=!empty($local['ok'])?$local['at']:($local['last_success']??0);
    if (!$lastLocal && get_option('serviam_history_schema_backups') && ($table=history_table('backups'))) {
        $lastLocal=(int)$wpdb->get_var("SELECT MAX(stamp) FROM $table WHERE automatic<>2");
    }
    $localHint='Waiting for first backup';
    if (!$enabled) $localHint='Automatic backups off';
    elseif ($local && !$local['ok']) $localHint='Last attempt failed';
    elseif ($lastLocal) $localHint=time()-$lastLocal>($config['frequency']==='daily'?26:170)*HOUR_IN_SECONDS?'Backup overdue':'Verified';
    $account=get_option(CLOUD_ACCOUNT);
    $provider=CLOUD_NAMES[$account['provider']??'']??'';
    $cloud=$provider?get_option(CLOUD_RESULT,[]):[];
    $lastCloud=!empty($cloud['ok'])?$cloud['at']:($cloud['last_success']??0);
    $cloudHint=$provider?'Waiting for first upload':'Set up off-site backups';
    if ($cloud) $cloudHint=!$cloud['ok']?'Last upload failed':($lastLocal>$lastCloud?'Latest local copy pending':'Verified');
    $check=$provider?get_option('serviam_cloud_check',[]):[];
    if (!$check && $provider) {
        $failure=get_option('serviam_cloud_auth_failed');
        if ($failure || $lastCloud) $check=['at'=>$failure?:$lastCloud,'ok'=>!$failure];
    }
    $connection=$provider?'Awaiting check':'Not connected';
    $hint=$enabled?'Hourly authorization checks':'Monitoring off';
    if ($check) {
        $connection=!$check['ok']?'Check failed':(!$enabled?'Monitoring off':(time()-$check['at']>2*HOUR_IN_SECONDS?'Check overdue':'Connected'));
        $hint='Checked '.diagnostic_time($check['at']);
    }
    $cards=[
        ['Last successful local backup',$lastLocal?diagnostic_time($lastLocal):'None recorded',$localHint,$settings],
        ['Last successful cloud backup',$lastCloud?diagnostic_time($lastCloud):'None recorded',$cloudHint,$settings.'#serviam-cloud'],
        [($provider?:'Cloud').' connection',$connection,$provider?$hint:'Choose Google Drive or Dropbox',$settings.'#serviam-cloud']
    ];
    echo '<div data-sv-backups="'.esc_url(admin_url('admin-ajax.php')).'" data-compact="'.(int)$compact.'" data-front="'.(int)!empty($GLOBALS['sv_schedule_front']).'" data-nonce="'.esc_attr(wp_create_nonce('serviam_dashboard_backup')).'">';
    echo '<h3>Backup status · '.esc_html(wp_timezone_string()).'</h3><div class="sv-metrics sv-backup-status">';
    foreach ($cards as [$label,$value,$hint,$link]) {
        if ($compact) echo '<p><a href="'.esc_url($link).'">'.esc_html($label).'</a><br><strong>'.esc_html($value).'</strong> · '.esc_html($hint).'</p>';
        else dashboard_card($value,$label,$hint,$link);
    }
    echo '</div><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">';
    echo '<button type="button" class="button button-primary" data-sv-backup-task="run" '.disabled(!$enabled,true,false).'>Back up now</button>';
    echo '<button type="button" class="button" data-sv-backup-task="test" '.disabled(!$provider,true,false).'>Test connection</button></div>';
    echo '<p role="status" aria-live="polite">'.(!$enabled?'Enable automatic backups to run a backup. ':'').(!$provider?'Connect a provider to test authorization.':'').'</p>';
    dashboard_history();
    echo '</div>';
}

function dashboard_release_info() {
    $meta=get_file_data(__DIR__.'/catholic-scheduler.php',['version'=>'Version','author'=>'Author','website'=>'Author URI']);
    $notes=Updates\HOME.'/releases/tag/v'.rawurlencode($meta['version']);
    echo '<p>Serviam version '.esc_html($meta['version']).' · <a href="'.esc_url($notes).'">Release notes</a> · By <a href="'.esc_url($meta['website']).'">'.esc_html($meta['author']).'</a></p>';
}

function administrator_dashboard($state) {
    global $wpdb;
    $tabs=management_tabs($state);
    if (!$tabs) return;
    $edit=management_tabs($state,true);
    $wp=current_user_can('manage_options');
    $today=current_datetime();
    $day=$today->format('Y-m-d');
    $coverage=null;
    $scope=null;
    if (isset($tabs['schedule'])) {
        $scope=notification_scope($state);
        $coverage=dashboard_coverage($state,$scope);
    }
    echo '<section class="sv-overview"><div class="sv-dash-head"><div><h2>Administrator dashboard</h2><p>'.esc_html($today->format('l, F j, Y')).'</p>';
    dashboard_release_info();
    echo '</div><div class="line">';
    if (isset($edit['schedule'])) echo '<a class="button button-primary" href="'.esc_url(add_query_arg('wizard',1,url('schedule'))).'">Create schedule</a>';
    if ($wp) echo '<a class="button" href="'.esc_url(campaign_url()).'">Welcome campaigns</a>';
    if ($wp) echo '<a class="button" style="background:#942e22;color:white;border-color:#942e22" href="'.esc_url(add_query_arg(['template'=>'broadcasts','priority'=>'emergency'],url('messages'))).'">Send Emergency Alert</a>';
    if (isset($edit['messages'])) echo '<a class="button" href="'.esc_url(add_query_arg('template','compose',url('messages'))).'">Write group email</a>';
    echo '</div></div>';
    if ($wp) roster_safety_dashboard($state);
    notification_center($state);
    if ($wp) launch_entry();
    if ($wp && ($waiting=count(privacy_queue_keys()))) {
        echo '<p><a class="button" href="'.esc_url(url('settings').'#privacy-requests').'">Pending privacy requests ('.$waiting.')</a></p>';
    }
    if ($coverage) {
        $schedule=add_query_arg(['from'=>$day,'to'=>$coverage['until']],url('schedule'));
        echo '<h3>Coverage · next 14 days</h3><p>Upcoming published services through '.esc_html(day($coverage['until'])->format('F j')).($scope!==null?' · Your ministries only':'').'</p><div class="sv-metrics">';
        dashboard_card(count($coverage['services']),'Services','View schedule',$schedule);
        dashboard_card($coverage['open'],'Open positions','Review vacancies','#sv-vacancies');
        dashboard_card($coverage['subs'],'Substitute requests','Review requests','#sv-subs');
        echo '</div>';
    }
    if (isset($edit['people']) && !empty($state['renewals'])) echo '<p><a class="button" href="'.esc_url(url('people').'#sv-renewals').'">Review certification renewals ('.array_sum(array_map('count',$state['renewals'])).')</a></p>';
    if (isset($edit['people'])) certification_report($state,isset($edit['schedule']));
    if ($coverage) ack_report($state,$scope);
    if ($coverage) dashboard_gap_history($state,$scope,$wp);
    if ($wp) push_diagnostics_panel();
    if ($wp) { echo '<div id="sv-backups"></div>'; dashboard_backups(); }
    if ($coverage) {
        foreach (['open'=>['sv-vacancies','Open positions'],'sub'=>['sv-subs','Substitute requests']] as $type=>[$anchor,$title]) {
            echo '<h3 id="'.$anchor.'">'.$title.'</h3>';
            $found=false;
            foreach ($coverage['services'] as $service) {
                $labels=[];
                foreach ($service['needs'] as $role=>$needs) if (!empty($needs[$type])) {
                    $labels[]=($state['roles'][$role]??'Ministry').($needs[$type]>1?' × '.$needs[$type]:'');
                }
                if (!$labels) continue;
                $found=true;
                $date=$service['date'];
                $link=isset($edit['schedule'])?add_query_arg(['focus_date'=>$date,'from'=>$date,'to'=>$date],plan_url($service['plan'])):
                    add_query_arg(['from'=>$date,'to'=>$date],url('schedule'));
                echo '<a class="sv-need" href="'.esc_url($link).'"><span>'.esc_html(day($date)->format('D, M j').' · '.clock_time($service['start'])).'</span><b>'.esc_html($service['title']).'</b><span>'.esc_html(implode(' · ',$labels)).' →</span></a>';
            }
            if (!$found) echo '<p>None in the next 14 days.</p>';
        }
    }
    $shortcuts=[];
    foreach ($tabs as $key=>$label) $shortcuts[$label]=url($key);
    if ($wp) {
        $shortcuts['Backup & Migration']=add_query_arg('history','backups',url('settings'));
        $shortcuts['Administrator activity']=add_query_arg('history','activity',url('settings'));
        $shortcuts['Diagnostics']=add_query_arg('diagnostics',1,url('settings'));
    }
    page_shortcuts('Quick links',$shortcuts);
    if ($wp) echo '<p>Serviam email and texts · <a href="'.esc_url(url('settings').'#communications').'">'.(communications_paused()?'Paused':'Sending enabled').'</a></p>';
    echo '</section>';
}

add_action('wp_dashboard_setup',function(){
    if (!current_user_can('manage_options')) return;
    wp_add_dashboard_widget('serviam_summary','Serviam · Parish administration',function(){
        dashboard_release_info();
        if (!current_user_can('manage_options')) return;
        [$state]=read_state();
        $coverage=dashboard_coverage($state);
        echo '<p>Next 14 days · '.count($coverage['services']).' published services</p><p><strong>'.$coverage['open'].'</strong> open positions · <strong>'.$coverage['subs'].'</strong> substitute requests · <strong>'.count($state['member_requests']??[]).'</strong> pending minister requests</p>';
        $alerts=array_filter(admin_notifications($state),fn($item)=>$item['count']);
        $urgent=count(array_filter($alerts,fn($item)=>!$item['priority']));
        echo '<p><a href="'.esc_url(url('dashboard').'#sv-notifications').'">Notification Center · '.count($alerts).' alerts · '.$urgent.' urgent</a></p>';
        echo '<p><a href="'.esc_url(url('dashboard').'#sv-gap-history').'">Service coverage &amp; notification history</a></p>';
        dashboard_backups(true);
        if (communications_paused()) echo '<p>Serviam email and texts are paused.</p>';
        echo '<a class="button button-primary" href="'.esc_url(url('dashboard')).'">Open Serviam dashboard</a>';
    });
});
