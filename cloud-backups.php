<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const CLOUD_ACCOUNT='serviam_cloud_account';
const CLOUD_RESULT='serviam_cloud_result';
const CLOUD_NAMES=['drive'=>'Google Drive','dropbox'=>'Dropbox'];

function cloud_callback() {
    return admin_url('admin-post.php?action=serviam_cloud_return','https');
}

function cloud_token($app,$grant) {
    $url=$app['provider']==='drive'?'https://oauth2.googleapis.com/token':'https://api.dropboxapi.com/oauth2/token';
    $response=wp_remote_post($url,['redirection'=>0,'timeout'=>20,'body'=>$grant+[
        'client_id'=>$app['client_id'],'client_secret'=>$app['client_secret']
    ]]);
    $data=json_decode(wp_remote_retrieve_body($response),true);
    require_valid(wp_remote_retrieve_response_code($response)===200 && !empty($data['access_token']),'Authorization failed.');
    return $data;
}

function cloud_return_to_settings($result) {
    wp_safe_redirect(add_query_arg(['history'=>'backups','cloud_notice'=>$result],url('settings')).'#serviam-cloud');
    exit;
}

add_action('admin_post_serviam_cloud',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.');
    check_admin_referer('serviam_cloud');
    if (isset($_POST['disconnect'])) {
        delete_option(CLOUD_ACCOUNT);
        delete_option(CLOUD_RESULT);
        delete_option('serviam_cloud_check');
        clear_cloud_warning();
        activity_record('backups','Disconnected cloud backups');
        cloud_return_to_settings('removed');
    }
    $provider=field('provider');
    $client_id=field('client_id');
    $client_secret=field('client_secret');
    if (!is_ssl() || !isset(CLOUD_NAMES[$provider]) || !$client_id || !$client_secret) cloud_return_to_settings('failed');
    $state=bin2hex(random_bytes(32));
    $app=compact('provider','client_id','client_secret')+['session'=>wp_create_nonce('sv_cloud_'.$state)];
    set_transient('sv_cloud_'.$state,seal_backup_secret(wp_json_encode($app)),10*MINUTE_IN_SECONDS);
    $drive=$provider==='drive';
    $url=$drive?'https://accounts.google.com/o/oauth2/v2/auth':'https://www.dropbox.com/oauth2/authorize';
    $query=['response_type'=>'code','state'=>$state,'client_id'=>$client_id,'redirect_uri'=>cloud_callback()]+
        ($drive?['scope'=>'https://www.googleapis.com/auth/drive.file','access_type'=>'offline','prompt'=>'consent']:
        ['scope'=>'files.content.write files.content.read files.metadata.read','token_access_type'=>'offline']);
    wp_redirect($url.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
    exit;
});

add_action('admin_post_serviam_cloud_return',function(){
    if (!current_user_can('manage_options') || !is_ssl()) wp_die('Access denied.');
    try {
        $state=sanitize_key($_GET['state']??'');
        require_valid(strlen($state)===64);
        $app=json_decode(seal_backup_secret((string)get_transient('sv_cloud_'.$state),true),true);
        require_valid(wp_verify_nonce($app['session'],'sv_cloud_'.$state) && delete_transient('sv_cloud_'.$state));
        require_valid(!empty($_GET['code']));
        $tokens=cloud_token($app,['grant_type'=>'authorization_code','redirect_uri'=>cloud_callback(),'code'=>sanitize_text_field(wp_unslash($_GET['code']))]);
        require_valid(!empty($tokens['refresh_token']));
        unset($app['session']);
        $app['refresh_token']=$tokens['refresh_token'];
        $account=['provider'=>$app['provider'],'secret'=>seal_backup_secret(wp_json_encode($app))];
        require_valid(update_option(CLOUD_ACCOUNT,$account,false));
        delete_option(CLOUD_RESULT);
        record_cloud_check(true);
        delete_option('serviam_cloud_auth_failed');
        if (get_option('serviam_backup_warning_cloud')) update_option('serviam_cloud_upload_pending',1,false);
        activity_record('backups','Connected cloud backups',CLOUD_NAMES[$app['provider']]);
    } catch (\Throwable $e) {
        cloud_return_to_settings('failed');
    }
    cloud_return_to_settings('connected');
});

function record_cloud_check($ok) {
    update_option('serviam_cloud_check',['at'=>time(),'ok'=>$ok],false);
}

function dropbox_backup_hash($bytes) {
    $blocks='';
    for ($i=0;$i<strlen($bytes);$i+=4194304) $blocks.=hash('sha256',substr($bytes,$i,4194304),true);
    return hash('sha256',$blocks);
}

function cloud_upload($app,$name,$bytes,&$authorized=null) {
    $token=cloud_token($app,['grant_type'=>'refresh_token','refresh_token'=>$app['refresh_token']]);
    $authorized=true;
    $headers=['Authorization'=>'Bearer '.$token['access_token']];
    if ($app['provider']==='drive') {
        require_valid(strlen($bytes)<=5000000,'size');
        $url='https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,md5Checksum';
        $boundary=bin2hex(random_bytes(24));
        $headers['Content-Type']='multipart/related; boundary='.$boundary;
        $body="--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".wp_json_encode(['name'=>$name]).
            "\r\n--$boundary\r\nContent-Type: application/octet-stream\r\n\r\n".$bytes."\r\n--$boundary--\r\n";
        $field='md5Checksum';
        $expected=md5($bytes);
    } else {
        require_valid($app['provider']==='dropbox' && strlen($bytes)<=150000000,'size');
        $url='https://content.dropboxapi.com/2/files/upload';
        $headers['Content-Type']='application/octet-stream';
        $headers['Dropbox-API-Arg']=wp_json_encode(['path'=>'/'.$name,'mode'=>'add','autorename'=>true]);
        $body=$bytes;
        $field='content_hash';
        $expected=dropbox_backup_hash($bytes);
    }
    $response=wp_remote_post($url,compact('headers','body')+['redirection'=>0,'timeout'=>60,'data_format'=>'body']);
    $data=json_decode(wp_remote_retrieve_body($response),true);
    if (wp_remote_retrieve_response_code($response)===401) $authorized=false;
    $code=(int)wp_remote_retrieve_response_code($response);
    require_valid($code===200,'http_'.$code);
    require_valid(!empty($data['id']) && hash_equals($expected,$data[$field]??''),'checksum');
    return ['id'=>$data['id'],'name'=>$name,'hash'=>$expected,'rev'=>$data['rev']??''];
}

function safety_destination() {
    $config=get_option(AUTO_CONFIG,[]);
    if (empty($config['secret']) || ($config['frequency']??'off')==='off') return false;
    return get_option(CLOUD_ACCOUNT);
}

function cloud_copy($id,$bytes,$automatic,$safetyAccount=null) {
    $account=$safetyAccount??get_option(CLOUD_ACCOUNT);
    if (!$account) return;
    $name=($safetyAccount?'Serviam-Pre-restore-':'Serviam-').gmdate('Ymd-His').'-'.$id.'-'.substr(hash('sha256',$bytes),0,10).'.parish';
    $provider=CLOUD_NAMES[$account['provider']];
    $at=time();
    $ok=false;
    try {
        $app=json_decode(seal_backup_secret($account['secret'],true),true);
        $file=cloud_upload($app,$name,$bytes,$authorized);
        $ok=true;
        $detail=$provider.' · '.$name;
    } catch (\Throwable $e) {
        $reason=match($e->getMessage()) {
            'size'=>'File exceeds the upload limit. Download it manually.',
            'checksum'=>'Upload response missing a file ID or matching checksum.',
            'http_0'=>'No response from cloud storage. Check connectivity.',
            'http_401','Authorization failed.'=>'Authorization failed. Test the connection or reconnect.',
            'http_403'=>'Provider refused the upload. Check permissions and storage quota.',
            'http_429'=>'Provider rate limit reached.',
            'http_507'=>'Cloud storage is full.',
            default=>preg_match('/^http_([0-9]{3})$/',$e->getMessage(),$matches)?
                'Upload rejected (HTTP '.$matches[1].'). Check provider settings.':'Unable to prepare upload. Check saved credentials and reconnect.'
        };
        $detail=$provider.' · Copy '.$id.' · '.$reason;
    }
    if (get_option(CLOUD_ACCOUNT)!==$account) return;
    if ($ok) track_cloud_copy($account,$safetyAccount?'safety_keep':'cloud_keep',$file);
    record_cloud_check($authorized??false);
    if (!empty($authorized)) delete_option('serviam_cloud_auth_failed');
    // Safety uploads must never replace the scheduled backup's retry target.
    if ($safetyAccount) {
        $detail='Pre-restore safety copy '.$id.' · '.$detail;
        activity_record('backups',$ok?'Cloud backup verified':'Cloud backup failed',$detail,$automatic);
        if ($ok) backup_recovered('safety',$provider.' safety uploads restored',$detail);
        else backup_warning('safety',$detail.' Restore stopped. The local safety copy is in Backup history. Fix the connection and preview the restore again.');
        return $ok;
    }
    $previous=get_option(CLOUD_RESULT,[]);
    $at=time();
    $last_success=$ok?$at:(!empty($previous['ok'])?$previous['at']:($previous['last_success']??0));
    update_option(CLOUD_RESULT,compact('id','at','ok','detail','last_success'),false);
    if ($ok) {
        delete_option('serviam_cloud_auth_failed');
        backup_recovered('cloud',$provider.' backups restored','Serviam uploaded a new encrypted copy and verified its checksum. '.$detail);
        if (!get_option('serviam_backup_warning_cloud')) delete_option('serviam_cloud_upload_pending');
    } else {
        update_option('serviam_cloud_upload_pending',1,false);
        backup_warning('cloud',$detail.' The local copy was verified. Download it for safekeeping.');
    }
    activity_record('backups',$ok?'Cloud backup verified':'Cloud backup failed',$detail,$automatic);
}

function cloud_screen() {
    if (!current_user_can('manage_options')) return;
    $account=get_option(CLOUD_ACCOUNT);
    $result=get_option(CLOUD_RESULT);
    echo '<section id="serviam-cloud"><h2>Off-site backups</h2>';
    if (($_GET['cloud_notice']??'')==='failed') echo '<p role="alert">Connection failed. Check the app credentials, permissions and redirect URI, then try again.</p>';
    echo '<p>With automatic backups on, Serviam also uploads each pre-restore safety copy. Restores wait for cloud verification. Keep your backup password outside WordPress. Cloud retention limits are set above.</p>';
    if ($account) {
        if (get_option('serviam_cloud_auth_failed')) echo '<p role="alert">Authorization check failed. Check connectivity or reconnect below.</p>';
        echo '<p><strong>'.esc_html(CLOUD_NAMES[$account['provider']]).' connected</strong> · '.esc_html($result?
            ($result['ok']?'Verified ':'Failed ').diagnostic_time($result['at']).' · '.$result['detail']:'Waiting for a new backup. Enable a schedule and select Back up now.').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('serviam_cloud');
        hidden('action','serviam_cloud');
        echo '<button name="disconnect" value="1">Disconnect</button></form><p>Disconnect removes saved credentials. Revoke access in your provider account as well.</p>';
    }
    if (!is_ssl()) { echo '<p>Open this site over HTTPS to connect.</p></section>'; return; }
    echo '<details'.($account?'':' open').'><summary>'.($account?'Replace connection':'Connect cloud storage').'</summary>
    <p>Register a web app in <a href="https://console.cloud.google.com/apis/credentials">Google Cloud</a> with Drive API enabled and production access (5 MB per backup), or a scoped <a href="https://www.dropbox.com/developers/apps">Dropbox app</a> with App folder and files.content.write, files.content.read and files.metadata.read (150 MB). Reconnect existing Dropbox accounts after enabling these permissions. Files go to My Drive or the Dropbox app folder.</p>
    <p>Register this exact redirect URI</p><code style="overflow-wrap:anywhere">'.esc_html(cloud_callback()).'</code>
    <form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('serviam_cloud');
    hidden('action','serviam_cloud');
    echo '<label>Destination';
    dropdown('provider',CLOUD_NAMES,'drive');
    echo '</label><label>Client ID or app key<input name="client_id" required></label><label>Client secret or app secret<input type="password" autocomplete="new-password" name="client_secret" required></label>
    <button type="submit">Connect and authorize</button></form></details></section>';
}
