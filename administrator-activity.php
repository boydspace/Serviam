<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const ACTIVITY_GROUPS=['schedule'=>'Schedules','people'=>'Ministers & families','access'=>'Accounts & permissions','setup'=>'Settings','messages'=>'Communications','backups'=>'Backups & transfers'];

function activity_record($category,$operation,$detail='',$automatic=false,$state=null) {
    global $wpdb;
    $previous=$wpdb->suppress_errors();
    try {
        $stamp=time();
        if ($automatic) {
            $actor='Scheduled task';
            $source='WordPress cron';
        } elseif (current_user_can('manage_options')) {
            $user=wp_get_current_user();
            $actor=$user->display_name.' (WP '.$user->ID.')';
            $source=empty($GLOBALS['sv_schedule_front'])?'WordPress':'Parish portal';
        } else {
            $session=get_transient(session_key());
            $key=$session['id']??0;
            if (!$key || !empty($session['reset_only'])) return;
            $state??=read_state()[0];
            $a=$state['accounts'][$key]??[];
            if (empty($a['active']) || ($a['version']??null)!==$session['version']) return;
            $name=count($a['people']??[])===1?($state['people'][$a['people'][0]]['name']??''):'';
            $actor=trim($name.' (Serviam account '.$key.')');
            $source='Parish portal';
        }
        $actor=wp_html_excerpt($actor,180);
        $detail=wp_html_excerpt($detail,800,'…');
        $table=history_table('activity');
        if (!$table || !$wpdb->insert($table,compact('stamp','actor','source','category','operation','detail'))) {
            update_option('serviam_activity_failure',$stamp,false);
        }
    } catch (\Throwable $error) {
        update_option('serviam_activity_failure',time(),false);
    } finally { $wpdb->suppress_errors($previous); }
}

// Record only approved labels and summaries from scheduler records, never raw form values.
function audit_change($before,$state,$op) {
    $category=match($op) {
        'headcount','admin_withdraw_sub','admin_replace'=>'schedule',
        'count_import','undo_count_import'=>'schedule',
        'restore_version','draft','publish','assign','staff','cancel','clear_service','clear','fill','annual_mode','generate','create_plan','delete_schedule','ungroup','apply_rules','save_rule','remove_rule','undo_arrival','admin_request_sub','leader_create','leader_publish'=>'schedule',
        'reverse_renewal','approve_renewal','deny_renewal','people','save_family','delete_family','save_family_dates','leader_add_member','leader_remove_member','leader_request_member','review_member','restore_contact','import'=>'people',
        'account','provision_accounts','link_my_profile','family_access','resend_welcome','reset_tablets'=>'access',
        'bulletin','email','admin_mail','leader_mail','leader_email','save_message','coverage_settings','ack_reminder','availability_campaign','resend_gap','gap_settings','digest_frequency','invite_ministry','close_signup','start_sub','retry_delivery','communications','test_message','test_twilio'=>'messages',
        'auto_config','restore','legacy_import'=>'backups',
        'remove'=>field('type',false)==='people'?'people':'setup',
        default=>'setup'
    };
    $operation=match($op) {
        'admin_withdraw_sub'=>'Withdrew substitute request',
        'admin_replace'=>'Replaced scheduled minister',
        'headcount'=>'Updated service headcount',
        'count_import'=>'Imported historical attendance',
        'undo_count_import'=>'Undid attendance import',
        'reverse_renewal'=>'Reversed certification decision','approve_renewal'=>'Approved certification renewal','deny_renewal'=>'Declined certification renewal','publish','leader_publish'=>'Published schedule','draft'=>'Reopened schedule','assign','staff'=>'Changed assignment',
        'clear'=>'Cleared automatic assignments','fill'=>'Auto-filled schedule','cancel'=>'Removed service date',
        'restore_version'=>'Restored schedule version','create_plan','leader_create'=>'Created schedule','delete_schedule'=>'Deleted schedule','apply_rules'=>'Applied pre-assignments',
        'clear_service'=>'Cleared ministry positions','save_rule'=>'Saved pre-assignment','remove_rule'=>'Removed pre-assignment',
        'restore'=>'Restored scheduler backup','legacy_import'=>'Imported RTF schedule','import'=>'Imported ministers',
        'bulletin'=>match(field('bulletin_action',false)){'email'=>'Emailed parish announcement','archive'=>'Archived parish announcement',default=>'Saved parish announcement'},
        'ack_reminder'=>'Sent schedule review reminder','availability_campaign'=>'Updated availability campaign','resend_gap'=>'Attempted dashboard coverage email','gap_settings'=>'Changed open position alerts','auto_config'=>'Changed automatic backup settings','account'=>'Saved account','resend_welcome'=>'Reissued welcome email',
        'people'=>'Saved minister','remove'=>'Removed record','restore_contact'=>'Restored contact',
        'save_family'=>'Saved family','delete_family'=>'Deleted family','save_family_dates'=>'Changed family availability',
        'cert_reminders'=>'Updated certification reminders','save_requirement'=>'Saved ministry requirement','roles'=>'Saved ministry','services'=>'Saved service','registration_settings'=>'Updated self-registration ministries','settings'=>'Changed reminder settings',
        'communications'=>communications_paused()?'Paused sending':'Resumed sending',
        'email','leader_email'=>'Processed group email','review_member'=>'Reviewed minister request',
        default=>ucfirst(str_replace('_',' ',$op))
    };
    $details=[];
    if ($op==='undo_count_import') {
        $batch=$before['count_batches'][field('batch_id')];
        $details[]='Imported '.wp_date('Y-m-d H:i:s',$batch['at']).' · '.count(array_diff_key($before['headcounts'],$state['headcounts'])).' removed';
        $restored=0;
        foreach ($batch['previous'] as $key=>$old) if (($before['headcounts'][$key]??null)!==($state['headcounts'][$key]??null)) $restored++;
        $details[]=$restored.' restored';
    } elseif ($op==='count_import') {
        $old=$before['headcounts']??[];
        $added=count(array_diff_key($state['headcounts'],$old));
        $changed=0;
        foreach ($old as $id=>$entry) if ($state['headcounts'][$id]!==$entry) $changed++;
        $details[]=$added.' new counts · '.$changed.' corrections';
    } elseif ($op==='headcount') {
        $id=field('count_id');
        $old=$before['headcounts'][$id]??null;
        $new=$state['headcounts'][$id]??null;
        if ($old===$new) return;
        $row=$new??$old;
        $details[]=$row['date'].' '.$row['start'].' · '.$row['name'].' · '.($old['count']??'Not recorded').' → '.($new['count']??'Not recorded');
    } elseif ($category==='schedule' || $op==='legacy_import') {
        $changed=0;
        $assignments=0;
        $plan=absint($_POST['plan']??0);
        foreach ($state['events']+$before['events'] as $key=>$event) {
            $old=$before['events'][$key]??null;
            $new=$state['events'][$key]??null;
            if ($old===$new) continue;
            $changed++;
            $plan=$plan?:($event['plan']??0);
            if (in_array($op,['publish','leader_publish','draft','ungroup'],true)) continue;
            foreach (($new['slots']??[])+($old['slots']??[]) as $i=>$slot) {
                $was=$old['slots'][$i]['who']??0;
                $now=$new['slots'][$i]['who']??0;
                if ($was===$now) continue;
                $assignments++;
                if ($assignments<=4) $details[]=$event['date'].' '.$event['start'].' · '.($state['services'][$event['service']]['name']??'Service').' · '.($state['roles'][$slot['role']]??'Ministry').' · '.($before['people'][$was]['name']??'Open').' → '.($state['people'][$now]['name']??'Open');
            }
        }
        if ($changed) array_unshift($details,$changed.' service date(s)'.($assignments?' · '.$assignments.' assignment change(s)':''));
        if ($plan) array_unshift($details,$state['plans'][$plan]['name']??$before['plans'][$plan]['name']??'Schedule');
    } elseif (in_array($op,['people','roles','services','remove','restore_contact','leader_add_member','leader_remove_member'],true)) {
        $group=$op==='remove'?field('type'):(in_array($op,['roles','services'],true)?$op:'people');
        $id=absint($_POST['member']??$_POST['id']??0)?:$before['next'];
        $row=$state[$group][$id]??$before[$group][$id]??null;
        if ($row) $details[]=is_array($row)?$row['name']:$row;
        if ($group==='people' && isset($before['people'][$id],$state['people'][$id])) {
            foreach (['email','phone','roles','active','family','preferences','away','away_rules'] as $field) {
                if (($before['people'][$id][$field]??null)!==($state['people'][$id][$field]??null)) $details[]=$field==='roles'?'ministries':$field;
            }
        }
    } elseif (in_array($op,['account','resend_welcome'],true)) {
        $id=absint($_POST['recipient']??$_POST['id']??0)?:$before['next'];
        $account=$state['accounts'][$id]??[];
        $details[]='Serviam account '.$id;
        foreach ($account['people']??[] as $person) $details[]=$state['people'][$person]['name']??'';
        if ($op==='account') {
            $old=$before['accounts'][$id]??[];
            foreach (['admin_tabs','view_tabs','people_access','schedule_access','attendance_access','messages_access','leader_access','roles','people','active'] as $key) {
                if (($old[$key]??null)!==($account[$key]??null)) $details[]=str_replace('_',' ',$key);
            }
        }
    } elseif ($op==='auto_config') {
        $config=get_option(AUTO_CONFIG,[]);
        $details[]=$config['frequency']??'off';
        if (!empty($config['secret'])) $details[]='Keep '.$config['keep'].' copies';
        $details[]='Cloud regular '.(($config['cloud_keep']??0)?:'unlimited').' · Safety '.(($config['safety_keep']??0)?:'unlimited');
    } elseif (in_array($op,['save_family','delete_family','save_family_dates'],true)) {
        $names=[];
        foreach ($state['people'] as $id=>$p) if ($p!==($before['people'][$id]??null)) $names[]=$p['name'];
        $details=array_slice($names,0,8);
    } elseif ($op==='review_member') {
        $details[]=$before['member_requests'][absint($_POST['request_id']??0)]['name']??'';
        $details[]=field('decision',false)==='decline'?'Denied':'Approved';
    } elseif ($op==='save_message') {
        $details[]=message_catalog($state)[field('template',false)][1]??'';
    }
    $role=absint($_POST['role']??0);
    if ($role && isset($state['roles'][$role])) $details[]=$state['roles'][$role];
    activity_record($category,$operation,implode(' · ',$details),false,$before);
}

function activity_screen() {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $table=history_table('activity');
    if (!$table) { echo '<p role="alert">Activity storage unavailable. Check database permissions.</p>'; return; }
    $base=add_query_arg('history','activity',url('settings'));
    $filters=[];
    $sql=' WHERE stamp >= '.(time()-90*DAY_IN_SECONDS);
    echo '<section><h2>Administrator activity</h2><p>Last 90 days · '.esc_html(wp_timezone_string()).' · Newest first. Large schedule changes show totals and up to four examples.</p>';
    if ($failure=get_option('serviam_activity_failure')) echo '<p role="alert">Last recording failure · '.esc_html(diagnostic_time($failure)).'</p>';
    echo '<form class="line" method="get">';
    parse_str((string)wp_parse_url($base,PHP_URL_QUERY),$args);
    foreach ($args as $key=>$value) hidden($key,$value);
    $category=sanitize_key($_GET['category']??'');
    echo '<label>Section';
    dropdown('category',[''=>'All sections']+ACTIVITY_GROUPS,$category);
    echo '</label>';
    if (isset(ACTIVITY_GROUPS[$category])) {
        $filters['category']=$category;
        $sql.=$wpdb->prepare(' AND category=%s',$category);
    }
    $term=sanitize_text_field(wp_unslash($_GET['find_activity']??''));
    input('Administrator, action or record','find_activity',$term);
    if ($term!=='') {
        $filters['find_activity']=$term;
        $like='%'.$wpdb->esc_like($term).'%';
        $sql.=$wpdb->prepare(' AND (actor LIKE %s OR operation LIKE %s OR detail LIKE %s)',$like,$like,$like);
    }
    foreach (['after_day'=>'From','before_day'=>'Through'] as $key=>$label) {
        $date=sanitize_text_field($_GET[$key]??'');
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,wp_timezone());
        if ($day && $day->format('Y-m-d')===$date) {
            $filters[$key]=$date;
            $sql.=$key==='after_day'?' AND stamp >= '.$day->getTimestamp():' AND stamp < '.$day->modify('+1 day')->getTimestamp();
        }
        input($label,$key,$filters[$key]??'','date');
    }
    echo '<button class="button">Filter</button><a href="'.esc_url($base).'">Clear</a></form>';
    $page=max(1,min(100000,absint($_GET['activity_page']??1)));
    $rows=$wpdb->get_results("SELECT * FROM $table $sql ORDER BY id DESC LIMIT 26 OFFSET ".(($page-1)*25));
    echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr><th>When</th><th>Administrator</th><th>Action</th><th>Details</th></tr></thead><tbody>';
    foreach (array_slice($rows,0,25) as $row) {
        echo '<tr><td>'.esc_html(diagnostic_time($row->stamp)).'</td><td>'.esc_html($row->actor).'<br><small>'.esc_html($row->source).'</small></td><td><strong>'.esc_html($row->operation).'</strong><br>'.esc_html(ACTIVITY_GROUPS[$row->category]??'').'</td><td>'.esc_html($row->detail).'</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="4">No matching activity.</td></tr>';
    echo '</tbody></table></div>';
    foreach (['Newer'=>$page-1,'Older'=>$page+1] as $label=>$number) {
        if ($number && ($number<$page || count($rows)>25)) echo ' <a class="button" href="'.esc_url(add_query_arg($filters+['activity_page'=>$number],$base)).'">'.$label.'</a>';
    }
    echo '</section>';
}
