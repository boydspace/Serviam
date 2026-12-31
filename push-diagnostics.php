<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const PUSH_EXAMPLES=['reminders'=>'Assignment reminder','cover'=>'Substitute needed',
    'changes'=>'Schedule change','emergency'=>'Emergency cancellation','announcement'=>'Parish announcement'];

function push_diagnostics_panel() {
    if (!current_user_can('manage_options')) return;
    echo '<details class="card" data-sv-push="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('serviam_push_diagnostics')).'">
        <summary><strong>Push notification diagnostics</strong></summary>
        <p>Review signed-in devices, test one device or check recent deliveries.</p>
        <button type="button" class="button" data-refresh>Refresh</button>
        <p role="status"></p><div data-results></div></details>';
}

function push_diagnostic_devices($state) {
    global $wpdb;
    $epoch=mobile_epoch();
    if (!$epoch) return [];
    $rows=[];
    $records=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM $wpdb->options WHERE option_name LIKE %s",
        $wpdb->esc_like('serviam_devices_').'%'));
    foreach ($records as $record) {
        $id=(int)substr($record->option_name,strlen('serviam_devices_'));
        $a=$state['accounts'][$id]??[];
        if (empty($a['active']) || empty($a['version']) || isset($a['temporary_until'])) continue;
        $stored=json_decode($record->option_value,true);
        if (($stored['binding']??null)!==push_binding($epoch,$id,$a)) continue;
        $holders=[];
        foreach ($a['holders']??$a['people']??[] as $pid)
            if (!empty($state['people'][$pid]['active'])) $holders[]=$state['people'][$pid];
        if (!$holders) continue;
        foreach ($stored['devices']??[] as $key=>$d) {
            if ($d['expires']<=time()) continue;
            $token=$d['push']??'';
            $eligible=[];
            foreach ($token!==''?($d['types']??[]):[] as $type) {
                $category=match($type){'emergency'=>'changes','announcement'=>'groups',default=>$type};
                foreach ($holders as $person) if (wants_notice($person,$category)) {
                    $eligible[$type]=true;
                    break;
                }
            }
            $target=hash_hmac('sha256',$id.'|'.$key.'|'.$token,wp_salt('nonce'));
            $rows[$target]=['id'=>$id,'key'=>$key,'device'=>$d,'name'=>implode(', ',array_column($holders,'name')),
                'login'=>$a['login']??'','label'=>$token!==''?'Device '.substr(hash('sha256',$token),0,8):'Unregistered',
                'choices'=>array_intersect_key(PUSH_EXAMPLES,$eligible)];
        }
    }
    uasort($rows,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    return $rows;
}

function push_diagnostic_test($rows,$target,$type) {
    $row=$rows[$target]??null;
    if (!current_user_can('manage_options') || !isset($row['choices'][$type]) || !mobile_epoch())
        return 'Device or alert unavailable. Refresh and check the minister’s preferences.';
    $result=mobile_test_push($row['id'],$row['key'],$row['device'],$row['choices'][$type]);
    return is_wp_error($result)?$result->get_error_message():(push_provider($row['device']['push'])==='Expo'?'Expo':'The push service').' accepted the test for '.$row['name'].'. Check the device for the banner.';
}

function push_diagnostic_html($rows) {
    global $wpdb;
    $paused=transmission_paused();
    $providers=native_push_config();
    echo '<p>MyServiam Apple relay · '.(isset($providers['relay'])?'Key configured':'Not configured').'</p>';
    echo '<p>Apple (APNs) · '.(isset($providers['apns'])?'Configured':'Not configured').' · Android (FCM) · '.(isset($providers['fcm'])?'Configured':'Not configured').'</p>';
    $labels=[];
    echo '<h3>Devices · '.count($rows).'</h3><p>'.(!mobile_epoch()?'Mobile access is off.':($paused?'Communications paused.':'One test per account per minute. Practice alerts never change schedules.')).'</p>';
    if ($rows) echo '<label>Find a minister or device <input type="search" data-find></label>';
    foreach ($rows as $target=>$row) {
        $d=$row['device'];
        $name=$row['name'].' · '.$d['name'].' · '.$row['label'];
        if (!empty($d['push'])) $labels[$row['label']][$name]=true;
        echo '<details data-device="'.esc_attr($target).'"><summary>'.esc_html($name.' · '.($row['choices']?'Alerts enabled':'Alerts off')).'</summary>';
        echo '<p>'.esc_html($row['login'].' · '.$d['platform'].' · '.strtoupper(push_provider($d['push']??'')).' · App '.($d['app_version']??'version unknown')).'</p>';
        echo '<p>Last push registration · '.esc_html(isset($d['registered_at'])?wp_date('M j, Y g:i a',$d['registered_at']):'Unknown').'</p>';
        echo '<p>Available alerts · '.esc_html(implode(', ',$row['choices'])?:'None').'</p>';
        if (!$paused && $row['choices']) {
            echo '<div class="line"><select aria-label="Practice alert">';
            foreach ($row['choices'] as $type=>$label) echo '<option value="'.esc_attr($type).'">'.esc_html($label).'</option>';
            echo '</select> <button type="button" class="button" data-send>Send test notification</button></div>';
        }
        echo '</details>';
    }
    echo '<h3>Recent push activity</h3><p>Last 50 entries. Accepted means the push provider accepted the alert. Forwarded means the device push service accepted it. Neither confirms it appeared on screen. Legacy Expo receipts are checked after about 15 minutes.</p>';
    $history=get_option('serviam_delivery_schema') && ($table=delivery_table())?
        $wpdb->get_results("SELECT stamp,recipient,kind,status,detail FROM $table WHERE channel='Push' ORDER BY id DESC LIMIT 50"):[];
    if (!$history) echo '<p>No push activity recorded.</p>';
    foreach ($history as $item) {
        $who=$labels[$item->recipient]??[];
        echo '<details><summary>'.esc_html(wp_date('M j, g:i a',$item->stamp).' · '.$item->status.' · '.$item->kind.' · '.(count($who)===1?array_key_first($who):$item->recipient)).'</summary><p>'.esc_html($item->detail).'</p></details>';
    }
}

add_action('wp_ajax_serviam_push_diagnostics',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_push_diagnostics','nonce',false)) wp_send_json_error(null,403);
    [$state]=read_state();
    $rows=push_diagnostic_devices($state);
    $message='';
    if (isset($_POST['target'])) {
        $message=push_diagnostic_test($rows,sanitize_key($_POST['target']),sanitize_key($_POST['type']??''));
        $rows=push_diagnostic_devices($state);
    }
    ob_start();
    push_diagnostic_html($rows);
    wp_send_json_success(['html'=>ob_get_clean(),'message'=>$message]);
});
