<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const BROADCAST_GROUPS=['all'=>'All eligible phones and tablets','people'=>'Individual ministers',
    'roles'=>'Ministries','families'=>'Families','services'=>'Scheduled for a service','leaders'=>'All ministry captains and managers'];
const BROADCAST_LEVELS=['general'=>'General','important'=>'Important','emergency'=>'Emergency'];

function broadcast_choices($s) {
    $lists=['people'=>[],'roles'=>$s['roles'],'families'=>[],'services'=>[]];
    foreach ($s['people'] as $id=>$p) if ($p['active']) $lists['people'][$id]=$p['name'];
    foreach (family_groups($s['people']) as $id=>$members)
        $lists['families'][$id]=household_title($s,$id,$members).' · '.implode(', ',$members);
    foreach ($s['events'] as $id=>$e) if (!empty($e['live']) && empty($e['cancelled']) && $e['date']>=current_time('Y-m-d'))
        $lists['services'][$id]=$e['date'].' · '.$e['start'].' · '.($s['services'][$e['service']]['name']??'Service');
    foreach ($lists as &$list) natcasesort($list);
    return $lists;
}

function broadcast_targets($s,$group,$ids,$level,$test=false) {
    $category=$level==='emergency'?'emergency':'announcement';
    $selected=[];
    if ($group==='leaders') foreach ($s['leaders']??[] as $members) foreach ($members as $pid) $selected[$pid]=true;
    if ($group==='services') foreach ($ids as $id) foreach ($s['events'][$id]['slots'] as $slot) $selected[$slot['who']??0]=true;
    $email=strtolower(wp_get_current_user()->user_email);
    $targets=[];
    foreach (push_diagnostic_devices($s) as $key=>$row) {
        if (!isset($row['choices'][$category])) continue;
        $a=$s['accounts'][$row['id']];
        foreach ($a['holders']??$a['people']??[] as $pid) {
            $p=$s['people'][$pid]??[];
            if (empty($p['active']) || !wants_notice($p,$category==='emergency'?'changes':'groups')) continue;
            if ($test) {
                if (!$email || strtolower($a['code_email']??$a['login']??'')!==$email ||
                    strtolower($p['email']??'')!==$email || !personal_contact_key($s,$row['id'])) continue;
            } elseif (!match($group) {
                'all'=>true,'people'=>in_array((string)$pid,$ids,true),
                'roles'=>(bool)array_intersect($p['roles'],$ids),
                'families'=>in_array((string)($p['family']??''),$ids,true),
                'services','leaders'=>isset($selected[$pid]),default=>false
            }) continue;
            $digest=hash('sha256',$row['device']['push']);
            $targets[$digest]??=['key'=>$key,'account'=>$row['id'],'device'=>$row['key'],'token'=>$row['device']['push'],'profiles'=>[]];
            if (!empty($row['device']['privatePreview'])) $targets[$digest]['privatePreview']=true;
            $targets[$digest]['profiles'][$pid]=$p['name'];
        }
    }
    ksort($targets);
    return $targets;
}

function broadcast_reader($s,$id,$pid) {
    return hash('sha256',push_binding(mobile_epoch(),$id,$s['accounts'][$id]).'|'.$pid);
}

// Keep messages local to the origin and login that received them.
function broadcast_news($s,$id,$pid) {
    $a=$s['accounts'][$id];
    if (!in_array($pid,$a['holders']??$a['people']??[],true)) return [];
    return get_option('sv_bfeed_'.broadcast_reader($s,$id,$pid),[]);
}

function broadcast_recent() {
    global $wpdb;
    $keys=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 50",$wpdb->esc_like('sv_bcast_').'%'));
    if ($keys && function_exists('wp_prime_option_caches')) wp_prime_option_caches($keys);
    $rows=[];
    foreach ($keys as $key) if ($row=get_option($key)) $rows[]=$row;
    return $rows;
}

function broadcast_receipt($id,$ticket,$status) {
    if (!wp_is_uuid($id) || !get_option('sv_bcast_'.$id)) return;
    add_option('sv_bresult_'.$id.'_'.hash('sha256',$ticket),$status,'',false);
}

function broadcast_history() {
    global $wpdb;
    echo '<h3>Recent broadcasts</h3><p>Latest 50 sends. Forwarded means the push service accepted the alert. It does not confirm anyone saw it. Legacy Expo receipts are checked after about 15 minutes.</p>';
    $rows=broadcast_recent();
    if (!$rows) echo '<p>No broadcasts yet.</p>';
    $totals=[];
    if ($rows) {
        $where=implode(' OR ',array_fill(0,count($rows),'option_name LIKE %s'));
        $patterns=array_map(fn($r)=>$wpdb->esc_like('sv_bresult_'.$r['id'].'_').'%',$rows);
        foreach ($wpdb->get_results($wpdb->prepare("SELECT SUBSTRING(option_name,12,36) AS batch_id,option_value,COUNT(*) AS n FROM $wpdb->options WHERE $where GROUP BY batch_id,option_value",$patterns)) as $v)
            $totals[$v->batch_id][$v->option_value]=(int)$v->n;
    }
    foreach ($rows as $r) {
        $counts=$totals[$r['id']]??[];
        echo '<details><summary>'.esc_html(wp_date('M j, Y g:i a',$r['time']).' · '.$r['headline'].' · '.$r['audience']).'</summary><p>'.esc_html($r['body']).'</p>';
        echo '<p>'.esc_html($r['sender'].' · '.$r['total'].' devices · '.$r['accepted'].' accepted · '.($counts['ok']??0).' forwarded · '.($r['failed']+($counts['error']??0)).' failed · '.($counts['unknown']??0).' unknown').'</p>';
        if (!$r['complete']) echo '<p>Send in progress or interrupted. Check diagnostics before sending again.</p>';
        echo '</details>';
    }
}

function broadcast_send($s,$targets,$message,$id) {
    global $wpdb;
    require_valid(current_user_can('manage_options') && !transmission_paused() && mobile_epoch() && $targets && wp_is_uuid($id));
    $key='sv_bcast_'.$id;
    $record=$message+['id'=>$id,'sender'=>wp_get_current_user()->display_name,'time'=>time(),'total'=>count($targets),'accepted'=>0,'failed'=>0,'complete'=>false];
    // Claim the reviewed ID atomically, even for simultaneous double submissions.
    require_valid($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,%s,'no')",$key,maybe_serialize($record)))===1,'This send has already started. Check history.');
    $date=current_time('Y-m-d');
    $item=['id'=>$id,'type'=>'announcement','kind'=>$message['test']?'test':'broadcast','priority'=>$message['level'],'time'=>$record['time'],
        'date'=>$date,'title'=>$message['headline'],'body'=>$message['body']];
    $badges=[]; $saved=[];
    foreach (array_chunk($targets,100,true) as $batch) {
        if (transmission_paused() || !mobile_epoch()) break;
        $packets=$refs=[];
        foreach ($batch as $digest=>$t) {
            foreach ($t['profiles'] as $pid=>$name) {
                $feed='sv_bfeed_'.broadcast_reader($s,$t['account'],$pid);
                if (!isset($saved[$feed])) {
                    $entries=get_option($feed,[]);
                    array_unshift($entries,$item);
                    update_option($feed,array_slice($entries,0,50),false);
                    $saved[$feed]=true;
                }
            }
            $packets[]=push_badge($s,mobile_epoch(),$t['account'],$badges)+push_preview($t,$message['headline'],$message['body'],$message['level']==='emergency')+
                ['to'=>$t['token'],'sound'=>'default',
                'priority'=>$message['level']==='general'?'default':'high','channelId'=>'serviam','ttl'=>$message['level']==='emergency'?3600:86400,
                'data'=>['type'=>'announcement','priority'=>$message['level'],'month'=>substr($date,0,7),'profile'=>(int)array_key_first($t['profiles']),'site'=>home_url('/'),'notification'=>$id]];
            $refs[]=[$t['account'],$t['device'],$digest,'Broadcast · '.$message['level'],$id];
        }
        $response=push_http('send',$packets);
        $tickets=[];
        foreach ($refs as $i=>$ref) {
            $ticket=$response[$i]??[];
            $ok=($ticket['status']??'')==='ok' && !empty($ticket['id']);
            $record[$ok?'accepted':'failed']++;
            log_delivery('Push','Device '.substr($ref[2],0,8),$ref[3],$ok?'Accepted':'Failed',$ok?push_accepted_message($ticket):push_failure_reason($ticket));
            if ($ok && isset($ticket['provider'])) broadcast_receipt($id,$ticket['id'],'ok');
            elseif ($ok) $tickets[$ticket['id']]=$ref;
            elseif (($ticket['details']['error']??'')==='DeviceNotRegistered') push_invalid($ref);
        }
        if ($tickets) wp_schedule_single_event(time()+900,'serviam_push_receipts',[$tickets]);
        update_option($key,$record,false);
    }
    $record['complete']=$record['accepted']+$record['failed']===$record['total'];
    update_option($key,$record,false);
    return $record;
}

function broadcast_review($s,$input) {
    require_valid(current_user_can('manage_options'));
    require_valid(!transmission_paused() && mobile_epoch(),'Sending is paused or mobile access is off.');
    $level=$input['level']??'';
    $group=$input['group']??'';
    $action=$input['mode']??'';
    require_valid(isset(BROADCAST_LEVELS[$level],BROADCAST_GROUPS[$group]) && in_array($action,['preview','send','test'],true));
    $title=trim(sanitize_text_field($input['title']??''));
    $body=trim(sanitize_textarea_field($input['body']??''));
    require_valid($title!=='' && $body!=='' && preg_match('/^.{1,60}$/usD',$title) && preg_match('/^.{1,250}$/usD',$body),'Enter a title of up to 60 characters and a message of up to 250.');
    $test=$action==='test';
    $options=broadcast_choices($s)[$group]??[];
    $ids=[];
    $audience=$test?'Test to myself':BROADCAST_GROUPS[$group];
    if (!$test && !in_array($group,['all','leaders'],true)) {
        $ids=array_unique($input['ids']??[]);
        require_valid($ids && !array_diff($ids,array_keys($options)),'Select at least one valid recipient group.');
        $audience.=' · '.implode(', ',array_intersect_key($options,array_flip($ids)));
    }
    $targets=broadcast_targets($s,$group,$ids,$level,$test);
    require_valid($targets,$test?'No eligible personal device matches your WordPress email and minister login.':'No registered devices have this alert enabled for that audience.');
    $names=[];
    $signature=[];
    foreach ($targets as $target) {
        $names+=$target['profiles'];
        $signature[$target['key']]=$target['profiles'];
    }
    $headline=($test?'TEST · ':'').BROADCAST_LEVELS[$level].' · '.$title;
    $message=compact('level','audience','headline','body','test');
    $id=$action==='send'?($input['id']??''):wp_generate_uuid4();
    $stamp=$action==='send'?(int)($input['stamp']??0):time();
    $proof=hash_hmac('sha256',serialize([get_current_user_id(),$message,$group,$ids,$signature,$id,$stamp]),wp_salt('nonce'));
    $summary=count($targets).' devices · '.count($names).' ministers · '.$audience;
    if ($action==='preview') return compact('id','stamp','proof','summary','headline','body','level')+['names'=>array_values($names)];
    if (!$test) {
        require_valid(time()-$stamp<300 && hash_equals($proof,$input['proof']??''),'The message, recipients or review window changed. Review again.');
        require_valid(($input['confirm']??'')==='yes' && ($level!=='emergency' || ($input['emergency']??'')==='SEND'),'Confirm the reviewed alert before sending.');
    } else {
        $limit='sv_btest_'.get_current_user_id();
        require_valid(!get_transient($limit),'Wait one minute between tests.');
        set_transient($limit,1,60);
    }
    $record=broadcast_send($s,$targets,$message,$id);
    return ['summary'=>($test?'Test · ':'').$record['accepted'].' of '.$record['total'].' accepted by push services · '.$record['failed'].' failed.'.($record['complete']?'':' Dispatch interrupted.')];
}

add_action('wp_ajax_serviam_broadcast',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_broadcast','nonce',false)) wp_send_json_error(null,403);
    try {
        $result=broadcast_review(read_state()[0],wp_unslash($_POST));
        if (!isset($result['proof'])) {
            ob_start();
            broadcast_history();
            $result['history']=ob_get_clean();
        }
        wp_send_json_success($result);
    } catch (\InvalidArgumentException $e) { wp_send_json_error($e->getMessage(),400); }
});

function broadcast_screen($s) {
    if (!current_user_can('manage_options')) return;
    $emergency=($_GET['priority']??'')==='emergency';
    echo '<section data-broadcast="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('serviam_broadcast')).'">
    <h2>Push Notification Broadcast Center</h2>
    <p>General and important messages use parish announcement preferences. Emergency alerts use emergency and schedule change preferences. Delivery can be delayed or silenced. Use other channels for urgent safety instructions.</p>';
    if (transmission_paused() || !mobile_epoch()) echo '<p role="alert">Sending is paused or mobile access is off.</p>';
    echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:24px">
    <div style="display:grid;gap:14px"><label>Priority<select data-field="level">';
    foreach (BROADCAST_LEVELS as $id=>$label) echo '<option value="'.$id.'" '.selected($emergency?'emergency':'general',$id,false).'>'.$label.'</option>';
    echo '</select></label><label>Title<input data-field="title" maxlength="60" required></label>
    <label>Message<textarea data-field="body" rows="4" maxlength="250" required></textarea></label>
    <label>Recipients<select data-field="group">';
    foreach (BROADCAST_GROUPS as $id=>$label) echo '<option value="'.$id.'">'.$label.'</option>';
    echo '</select></label>';
    foreach (broadcast_choices($s) as $group=>$items) {
        echo '<div hidden data-list="'.$group.'"><fieldset style="max-height:230px;overflow:auto"><legend>Select '.esc_html(strtolower(BROADCAST_GROUPS[$group])).'</legend>';
        if (!$items) echo 'None available.';
        foreach ($items as $id=>$name) echo '<label style="display:block"><input type="checkbox" value="'.esc_attr($id).'"> '.esc_html($name).'</label>';
        echo '</fieldset></div>';
    }
    echo '<div class="line"><button type="button" class="button" data-mode="test">Send a test to myself</button>
    <button type="button" class="button button-primary" data-mode="preview">Review recipients</button></div></div>
    <div><h3>Phone preview</h3><div style="background:#eff1fb;padding:20px;border-radius:20px;overflow-wrap:anywhere">
    <small>Serviam · now</small><h3 data-title></h3><p data-body style="white-space:pre-wrap"></p></div><p data-count></p>
    <p>A test goes only to matching personal devices for your WordPress email. Tests include your draft text.</p></div></div>
    <p role="status" aria-live="polite"></p><div data-review hidden>
    <h3 data-summary></h3><details><summary>Eligible ministers</summary><p data-names></p></details>
    <label><input type="checkbox" data-confirm> I reviewed the message and recipients.</label>
    <div data-extra hidden><label>Type SEND to confirm this emergency alert<input autocomplete="off" data-emergency></label></div>
    <button type="button" class="button button-primary" data-mode="send">Send now</button></div>
    <div data-history>';
    broadcast_history();
    echo '</div></section>';
}
