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
                'owners'=>privacy_holders($account),'binding'=>hash('sha256',(string)($account['version']??'')),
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

// Pin the request to the original holder set. Never delete an unrelated or shared login.
function privacy_holders($a) {
    return array_values(array_unique(array_map('intval',$a['holders']??$a['people']??[])));
}

function privacy_finish_deletion($row) {
    $id=(int)$row['account'];
    [$state,$raw]=read_state();
    $account=$state['accounts'][$id]??null;
    if ($account) {
        $owners=privacy_holders($account);
        if (count($owners)!==1 || !$owners[0] || isset($account['shared_family']) ||
            $owners!==($row['owners']??[]) || ($account['code_email']??'')!==$row['email'] ||
            empty($row['binding']) || !hash_equals($row['binding'],hash('sha256',(string)($account['version']??'')))) {
            wp_die('This login is shared, changed or predates verification. Review the family and remove the affected login separately before closing.');
        }
        if (($_POST['remove_login']??'')!=='1') wp_die('Confirm removal of this Serviam login.');
        // Keep parish scheduling history and other household accounts intact.
        $person=$owners[0];
        if (isset($state['people'][$person])) $state['people'][$person]['no_auto_login']=true;
        unset($state['accounts'][$id]);
        try { persist($state,$raw,false); }
        catch (\Throwable $e) { wp_die('Could not save deletion. Refresh and review the account.'); }
    }
    [$fresh]=read_state();
    if (isset($fresh['accounts'][$id])) wp_die('Login removal could not be verified.');
    delete_option('serviam_devices_'.$id);
    if (get_option('serviam_devices_'.$id,false)!==false) wp_die('Device cleanup failed. Review the device records.');
    // A retained minister profile keeps its protective blocks and outstanding cases.
    foreach ($row['owners']??[] as $pid) {
        if (!isset($fresh['people'][$pid])) {
            delete_transient('sv_recent_'.$pid);
            foreach (safety_keys('sv_block_'.$pid.'_') as $block) delete_option($block);
            delete_option('sv_muted_'.$pid);
        }
    }
    if (($_POST['manual_confirmation']??'')==='1') return;
    if (!$row['email'] || communications_paused() ||
        !send_email('privacy_complete',$row['email'],'Serviam account deletion completed',
            'Your parish removed your Serviam sign-in. Contact the parish about any retained scheduling records or if you did not request this change.')) {
        wp_die('Login removed. Confirmation could not be sent. The request remains open. Retry or confirm directly with the requester.');
    }
}

function privacy_queue_screen() {
    if (!current_user_can('manage_options')) return;
    echo '<h3 id="privacy-requests">Privacy requests</h3><p>Verify the requester and check for shared accounts before acting. Protect other family members. Review and remove eligible personal data separately, including reports, contact history and linked records. Document any required retention. Login deletion also revokes mobile access and calendar links.</p>';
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
        if ($row['type']==='deletion') {
            echo '<p><strong>Permanent action.</strong> The parish profile and scheduling history remain until separately removed. Shared or changed logins need manual review.</p>';
            echo '<label><input type="checkbox" name="remove_login" value="1"> Remove this individual login and stop automatic reprovisioning</label>';
            echo '<label><input type="checkbox" required name="handled" value="1"> I verified identity, reviewed family access and removed eligible personal data or documented retention.</label>';
            echo '<label><input type="checkbox" name="manual_confirmation" value="1"> I already confirmed completion directly with this requester. Skip email.</label>';
            finish('Verify deletion and confirm');
            continue;
        }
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
        if (($_POST['handled']??'')!=='1') wp_die('Request could not be closed.');
        if ($row['type']==='deletion') privacy_finish_deletion($row);
        if (!delete_option($key)) wp_die('Request could not be closed.');
    }
    wp_safe_redirect(url('settings').'#privacy-requests');
    exit;
});
