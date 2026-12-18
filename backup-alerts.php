<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function backup_recipient() {
    return administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
}

// Keep the warning independent of the scheduler data that may have failed validation.
function backup_warning($type,$detail) {
    $key='serviam_backup_warning_'.$type;
    try {
        if (get_option($key)) return;
        $address=backup_recipient();
        if (!$address) return;
        $subject='Serviam backup warning';
        $body='Please review your Serviam backup settings.';
        try {
            [$subject,$body]=render_message(read_state()[0],'backup_warning');
        } catch (\Throwable $ignored) {}
        $title=$type==='local'?'Automatic backup failed':'Off-site backup problem';
        $body.="\n\n".$detail."\n".home_url('/')."\n".wp_date('M j, Y g:i a T')."\n\n".
            admin_url('admin.php?page=parish-roster&tab=settings&history=backups');
        if (send_email('backup_warning',$address,$subject.' · '.$title,$body)) {
            update_option($key,time(),false);
        }
    } catch (\Throwable $ignored) {
        // A mail or logging failure must never change the backup result.
    }
}

function backup_recovered($type,$title,$detail) {
    $key='serviam_backup_warning_'.$type;
    try {
        $since=get_option($key);
        if (!$since) return;
        $address=backup_recipient();
        if (!$address) return;
        $subject='Serviam backup recovery';
        $body='The previously reported issue has been resolved.';
        try {
            [$subject,$body]=render_message(read_state()[0],'backup_recovery');
        } catch (\Throwable $ignored) {}
        $body.="\n\n".$detail."\n".home_url('/')."\nWarning sent: ".wp_date('M j, Y g:i a T',(int)$since).
            "\nVerified: ".wp_date('M j, Y g:i a T')."\n\n".
            admin_url('admin.php?page=parish-roster&tab=settings&history=backups');
        if (send_email('backup_recovery',$address,$subject.' · '.$title,$body)) delete_option($key);
    } catch (\Throwable $ignored) {
        // Retry on the next successful verification without changing the backup result.
    }
}

function clear_cloud_warning() {
    delete_option('serviam_cloud_upload_pending');
    delete_option('serviam_backup_warning_cloud');
    delete_option('serviam_cloud_auth_failed');
}

function check_cloud_authorization($manual=false) {
    $account=get_option(CLOUD_ACCOUNT);
    if (!$account || (!$manual && empty(get_option(AUTO_CONFIG)['secret']))) return;
    $result=get_option(CLOUD_RESULT);
    // An upload already checks authorization and reports its own failures.
    if (!$manual && $result && $result['at']>time()-3000) return;
    try {
        $app=json_decode(seal_backup_secret($account['secret'],true),true);
        cloud_token($app,['grant_type'=>'refresh_token','refresh_token'=>$app['refresh_token']]);
    } catch (\Throwable $error) {
        if (get_option(CLOUD_ACCOUNT)!==$account) return;
        record_cloud_check(false);
        $detail=CLOUD_NAMES[$account['provider']].' authorization could not be refreshed. Check connectivity and reconnect under Off-site backups. Run Back up now to verify the connection.';
        if (add_option('serviam_cloud_auth_failed',time(),'','no')) activity_record('backups','Cloud connection failed',$detail,!$manual);
        backup_warning('cloud',$detail);
        return false;
    }
    if (get_option(CLOUD_ACCOUNT)!==$account) return;
    record_cloud_check(true);
    delete_option('serviam_cloud_auth_failed');
    if ((!$result || $result['ok']) && !get_option('serviam_cloud_upload_pending')) {
        $provider=CLOUD_NAMES[$account['provider']];
        backup_recovered('cloud',$provider.' connection restored',$provider.' authorization is working again. This check verified the connection only. The next upload will verify file storage.');
    }
    return true;
}
