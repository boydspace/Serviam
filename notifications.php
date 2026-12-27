<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Derive the audience from the live session, including on asynchronous refresh.
function notification_scope($state) {
    if (current_user_can('manage_options')) return null;
    $session=get_transient(session_key());
    $scope=$state['accounts'][$session['id']??0]['schedule_access']??null;
    return $scope===null?null:array_intersect_key($scope,$state['roles']);
}

function admin_notifications($state) {
    global $wpdb;
    $tabs=management_tabs($state);
    if (!$tabs) return [];
    $edit=management_tabs($state,true);
    $wp=current_user_can('manage_options');
    $today=current_datetime();
    $items=[];
    $add=function($group,$priority,$title,$count,$detail,$link,$action)use(&$items){
        $items[]=compact('group','priority','title','count','detail','link','action');
    };
    if (isset($tabs['schedule'])) {
        $coverage=dashboard_coverage($state,notification_scope($state));
        foreach ($coverage['services'] as $service) {
            foreach (['sub'=>'Substitute requests','open'=>'Open positions'] as $kind=>$title) {
                $roles=[];
                $count=0;
                foreach ($service['needs'] as $role=>$needs) {
                    $n=$needs[$kind]??0;
                    if (!$n) continue;
                    $roles[]=($state['roles'][$role]??'Ministry').($n>1?' × '.$n:'');
                    $count+=$n;
                }
                if (!$count) continue;
                $date=$service['date'];
                $link=isset($edit['schedule'])?add_query_arg(['focus_date'=>$date,'from'=>$date,'to'=>$date],plan_url($service['plan'])):
                    add_query_arg(['from'=>$date,'to'=>$date],url('schedule'));
                $urgent=$date<=$today->modify('+1 day')->format('Y-m-d');
                $add('Coverage',$urgent?0:1,$title,$count,day($date)->format('D, M j').' · '.clock_time($service['start']).' · '.$service['title'].' · '.implode(', ',$roles),$link,'View service');
            }
        }
    }
    if (isset($edit['people'])) {
        $queue=$state['member_requests']??[];
        $add('People',1,'Pending minister requests',count($queue),'Review new profiles and possible duplicates.',url('people').'#member-requests','Review requests');
    }
    if (isset($edit['accounts'])) {
        $disabled=count(array_filter($state['accounts']??[],fn($a)=>empty($a['active']) && ($wp || empty($a['admin_tabs']))));
        $add('People',2,'Disabled accounts',$disabled,'Some logins may be intentionally disabled. Review access before enabling.',add_query_arg('activity','disabled',url('accounts')).'#sv-account-activity','Review access');
        $add('People',2,'Never logged in',dashboard_accounts($state),'Tracked active logins only. Shared logins count once.',add_query_arg('activity','never',url('accounts')).'#sv-account-activity','Review logins');
    }
    if ($wp) {
        $since=$today->modify('-6 days')->setTime(0,0);
        $link=add_query_arg(['template'=>'delivery','status'=>'Failures','log_start'=>$since->format('Y-m-d')],url('messages'));
        $failed=0;
        if (get_option('serviam_delivery_schema')) {
            $table=delivery_table();
            $failed=$table?$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status IN ('Failed','Undelivered','Canceled') AND stamp >= %d",$since->getTimestamp())):null;
        }
        if ($failed===null) $add('Messages',0,'Delivery log unavailable',1,'Check database access before relying on delivery counts.',$link,'View log');
        else $add('Messages',1,'Failed emails & texts',(int)$failed,'Failed attempts in the last 7 days, including attempts later retried.',$link,'View failures');
        if (communications_paused()) $add('Messages',1,'Sending paused',1,'Reminders, invitations and sign-in codes are paused.',url('settings').'#communications','Review sending');
        $diag=add_query_arg('diagnostics',1,url('settings'));
        $checks=diagnostic_checks($state);
        foreach ($checks['Scheduled tasks'] as [$label,$status,$detail]) {
            if ($label==='Hourly check' && $status==='Review') $add('System',0,'Hourly task missing or overdue',1,$detail,$diag,'Diagnostics');
            if ($label==='Last completed check' && $status!=='OK') $add('System',$status==='Review'?0:2,$status==='Review'?'Scheduled tasks delayed':'Waiting for first hourly run',1,$detail,$diag,'Diagnostics');
        }
        $backups=add_query_arg('history','backups',url('settings'));
        $enabled=!empty(get_option(AUTO_CONFIG)['secret']);
        $local=get_option(AUTO_STATUS,[]);
        $overdue=$enabled && $local && time()-$local['at']>(get_option(AUTO_CONFIG)['frequency']==='daily'?26:170)*HOUR_IN_SECONDS;
        $detail=!$local?'Waiting for the first verified backup.':(!$local['ok']?'Last attempt failed · '.diagnostic_time($local['at']):'Last successful backup · '.diagnostic_time($local['at']));
        if (!$enabled) $add('System',2,'Automatic backups off',1,'No scheduled backups are running.',$backups,'Configure backups');
        elseif (!$local || !$local['ok'] || $overdue)
            $add('System',$local?0:1,'Local backup needs attention',1,$detail,$backups,'Review backups');
        if ($enabled && ($account=get_option(CLOUD_ACCOUNT))) {
            $cloud=get_option(CLOUD_RESULT,[]);
            $check=get_option('serviam_cloud_check',[]);
            $provider=CLOUD_NAMES[$account['provider']];
            $problem='';
            if (get_option('serviam_cloud_auth_failed') || ($check && !$check['ok'])) $problem='Authorization check failed. Test the connection.';
            elseif ($cloud && !$cloud['ok']) $problem=$cloud['detail'];
            elseif (!$cloud || ($local && $local['ok'] && $cloud['at']<$local['at'])) $problem='Waiting for a verified upload of the latest copy.';
            elseif (($check['at']??$cloud['at'])<time()-2*HOUR_IN_SECONDS) $problem='The last authorization check is over two hours old.';
            if ($problem) $add('System',1,$provider.' backup needs attention',1,$problem,$backups.'#serviam-cloud','Review cloud storage');
        }
    }
    usort($items,fn($a,$b)=>$a['priority']<=>$b['priority']);
    return $items;
}

function notification_center($state) {
    if (!management_tabs($state)) return;
    $items=admin_notifications($state);
    $clear=array_column(array_filter($items,fn($item)=>!$item['count']),'title');
    $items=array_values(array_filter($items,fn($item)=>$item['count']));
    $urgent=count(array_filter($items,fn($item)=>!$item['priority']));
    $categories=array_count_values(array_column($items,'group'));
    echo '<div id="sv-notifications" class="sv-notifications" data-front="'.(int)!empty($GLOBALS['sv_schedule_front']).'" data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce(management_nonce('serviam_notifications'))).'">';
    echo '<div class="sv-dash-head"><div><h3>Administrator Notification Center</h3><p role="status">'.($items?count($items).' alerts · '.$urgent.' urgent':'No current alerts').' · Checked '.esc_html(wp_date('g:i a T')).'</p></div><button type="button" class="button" data-notice-refresh>Refresh alerts</button></div>';
    if ($items) {
        echo '<div class="line"><label>Category <select data-notice-filter><option value="">All categories</option>';
        foreach ($categories as $group=>$n) echo '<option value="'.esc_attr($group).'">'.esc_html($group).' ('.$n.')</option>';
        echo '</select></label><label><input type="checkbox" data-notice-urgent> Urgent only</label></div>';
        if (isset($categories['Coverage'])) echo '<p>Coverage includes published services in the next 14 days. Today and tomorrow are urgent.</p>';
        foreach ($items as $item) {
            $level=['Urgent','Review','Follow-up'][$item['priority']];
            echo '<a class="sv-alert" data-category="'.esc_attr($item['group']).'" data-level="'.$item['priority'].'" href="'.esc_url($item['link']).'"><span>'.$level.'</span><span><strong>'.esc_html($item['title']).($item['group']!=='System' && $item['title']!=='Sending paused'?' · '.(int)$item['count']:'').'</strong><br>'.esc_html($item['detail']).'</span><b>'.esc_html($item['action']).' →</b></a>';
        }
        echo '<div class="line" data-notice-pages hidden><button class="button" type="button" data-shift="-1">Previous</button><span aria-live="polite"></span><button class="button" type="button" data-shift="1">Next</button></div>';
    }
    if ($clear) echo '<small>None recorded · '.esc_html(implode(' · ',$clear)).'</small>';
    echo '</div>';
}

function refresh_notifications() {
    if (!check_ajax_referer(management_nonce('serviam_notifications'),'nonce',false)) wp_send_json_error(null,403);
    [$state]=read_state();
    if (!management_tabs($state)) wp_send_json_error(null,403);
    $GLOBALS['sv_schedule_front']=!current_user_can('manage_options') || !empty($_POST['front']);
    ob_start();
    notification_center($state);
    wp_send_json_success(ob_get_clean());
}
add_action('wp_ajax_serviam_notifications',__NAMESPACE__.'\refresh_notifications');
add_action('wp_ajax_nopriv_serviam_notifications',__NAMESPACE__.'\refresh_notifications');
