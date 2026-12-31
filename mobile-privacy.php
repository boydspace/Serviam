<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const PRIVACY_PREFIX='serviam_privacy_pending_';
const PRIVACY_TYPES=['copy'=>'Personal data copy','deletion'=>'Account deletion'];

function privacy_days() {
    return max(1,min(90,(int)get_option('serviam_privacy_days',30)));
}

// One site-local entry per account and request type. Never modify a roster or login here.
function mobile_privacy_request($id,$account,$profiles,$input) {
    if (!$profiles || !empty($account['preview'])) return mobile_error('profile',403,'Active account required.');
    $op=$input['op']??'';
    if (!is_string($op) || ($op!=='status' && (!isset(PRIVACY_TYPES[$op]) || ($input['confirm']??null)!==true)))
        return mobile_error('input',400,'Confirm your request.');
    $pending=[];
    $days=privacy_days();
    foreach (PRIVACY_TYPES as $type=>$label) {
        $key=PRIVACY_PREFIX.$id.'_'.$type;
        $row=get_option($key);
        if (!$row && $op===$type) {
            $row=['account'=>$id,'email'=>is_email($account['code_email']??'')?:'',
                'type'=>$type,'time'=>time(),'days'=>$days,'ref'=>wp_generate_uuid4()];
            if (add_option($key,$row,'',false)) {
                $to=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
                if ($to && !communications_paused()) {
                    send_email('privacy_request',$to,'Serviam · Privacy request',
                        "A minister submitted a privacy request. Review it in Serviam → Settings → Mobile → Privacy requests.\n\nNo account changes have been made.");
                }
            } else {
                $row=get_option($key);
                if (!$row) return mobile_error('privacy',503,'Unable to confirm this request.');
            }
        }
        if ($row) $pending[$type]=['time'=>$row['time'],'days'=>$row['days']];
    }
    return ['days'=>$days,'pending'=>(object)$pending,'policy'=>get_privacy_policy_url()?:''];
}

function privacy_queue_keys() {
    global $wpdb;
    return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id",
        $wpdb->esc_like(PRIVACY_PREFIX).'%'));
}

function privacy_queue_screen() {
    if (!current_user_can('manage_options')) return;
    echo '<h3 id="privacy-requests">Privacy requests</h3><p>Verify the requester and check for shared accounts before acting. Handle the request separately, protect other family members’ records and confirm the outcome directly with the requester. Closing a request removes its queue entry only.</p>';
    $start=static function($action) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_privacy');
        wp_nonce_field('serviam_privacy_'.$action);
    };
    $start('days');
    echo '<label>Target days for new requests <input type="number" min="1" max="90" required name="days" value="'.privacy_days().'"></label>';
    finish('Save target');
    $keys=privacy_queue_keys();
    if (!$keys) echo '<p>No pending requests.</p>';
    foreach ($keys as $key) {
        $row=get_option($key);
        if (!$row) continue;
        $start($row['ref']);
        hidden('request_key',$key);
        echo '<p><strong>'.esc_html(PRIVACY_TYPES[$row['type']]).'</strong> · Account '.(int)$row['account'].' · '.esc_html($row['email']?:'No sign-in email on file').'</p>';
        echo '<p>Received '.esc_html(wp_date('M j, Y H:i',$row['time'])).' · Target '.esc_html(wp_date('M j, Y',$row['time']+$row['days']*DAY_IN_SECONDS)).'</p>';
        echo '<label><input type="checkbox" required name="handled" value="1"> I verified and handled this request and notified the requester.</label> ';
        finish('Close request');
    }
}

add_action('admin_post_serviam_privacy',function(){
    if (!current_user_can('manage_options') || $_SERVER['REQUEST_METHOD']!=='POST') wp_die('Forbidden','',['response'=>403]);
    $key=$_POST['request_key']??null;
    if ($key===null) {
        check_admin_referer('serviam_privacy_days');
        $days=filter_var($_POST['days']??null,FILTER_VALIDATE_INT);
        if (!$days || $days<1 || $days>90) wp_die('Choose 1 to 90 days.');
        update_option('serviam_privacy_days',$days,false);
    } else {
        if (!is_string($key) || !preg_match('/^serviam_privacy_pending_[1-9][0-9]*_(copy|deletion)$/D',$key)
            || !($row=get_option($key))) wp_die('Request unavailable.');
        check_admin_referer('serviam_privacy_'.$row['ref']);
        if (($_POST['handled']??'')!=='1' || !delete_option($key)) wp_die('Request could not be closed.');
    }
    wp_safe_redirect(url('settings').'#privacy-requests');
    exit;
});
