<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const AUTO_CONFIG='serviam_auto_config';
const AUTO_STATUS='serviam_auto_status';

function history_table($kind) {
    global $wpdb;
    $backup=$kind==='backups';
    $table=$wpdb->prefix.($backup?'serviam_backups':'serviam_activity');
    $option='serviam_history_schema_'.$kind;
    if (!get_option($option)) {
        $fields=$backup?'archive longblob NOT NULL, automatic tinyint NOT NULL':
            'actor varchar(200) NOT NULL, source varchar(40) NOT NULL, category varchar(40) NOT NULL, operation varchar(100) NOT NULL, detail text NOT NULL';
        $previous=$wpdb->suppress_errors();
        $ok=$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
            stamp bigint unsigned NOT NULL, $fields, KEY stamp (stamp)
        ) ".$wpdb->get_charset_collate());
        $wpdb->suppress_errors($previous);
        if ($ok===false) return false;
        update_option($option,1,false);
    }
    return $table;
}

function seal_backup_secret($text,$decode=false) {
    require_valid(function_exists('openssl_encrypt') && function_exists('openssl_decrypt'),'PHP OpenSSL is required.');
    $key=hash_hmac('sha256','serviam-backup-'.get_current_blog_id(),wp_salt('auth'),true);
    if ($decode) {
        $bytes=base64_decode($text,true);
        $password=strlen($bytes)>28?openssl_decrypt(substr($bytes,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16)):false;
        require_valid(is_string($password) && strlen($password)>=12,'Re-enter your backup password in Settings.');
        return $password;
    }
    $iv=random_bytes(12);
    $cipher=openssl_encrypt($text,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
    require_valid($cipher!==false,'Cannot protect the backup password.');
    return base64_encode($iv.$tag.$cipher);
}

function configure_backups() {
    require_valid(current_user_can('manage_options'));
    $config=get_option(AUTO_CONFIG,[]);
    $frequency=field('frequency');
    require_valid(in_array($frequency,['off','daily','weekly'],true));
    if ($frequency==='off') {
        $config['frequency']='off';
        unset($config['secret']);
        delete_option('serviam_backup_warning_local');
        clear_cloud_warning();
    } else {
        $keep=(int)field('keep');
        $hour=(int)field('hour');
        require_valid($keep>=1 && $keep<=30 && $hour>=0 && $hour<=23,'Choose a valid time and keep 1–30 copies.');
        $secret=$config['secret']??'';
        if (($_POST['backup_password']??'')!=='' || ($_POST['repeat_password']??'')!=='') {
            $password=backup_password();
            require_valid(is_string($_POST['repeat_password']??null) && $password===wp_unslash($_POST['repeat_password']),'Passwords must match.');
            $secret=seal_backup_secret($password);
        }
        require_valid($secret!=='','Choose a backup password of at least 12 characters.');
        seal_backup_secret($secret,true);
        require_valid(history_table('backups'),'Cannot create backup storage. Check database permissions.');
        $config=compact('frequency','keep','hour','secret');
    }
    foreach (['cloud_keep','safety_keep'] as $kind) {
        $limit=$_POST[$kind]??(get_option(AUTO_CONFIG,[])[$kind]??0);
        require_valid(is_scalar($limit) && preg_match('/^(?:0|[1-9]|[12][0-9]|30)$/D',(string)$limit),'Cloud limits must be whole numbers from 0 to 30.');
        $config[$kind]=(int)$limit;
    }
    update_option(AUTO_CONFIG,$config,false);
    require_valid(get_option(AUTO_CONFIG)===$config,'Could not save the backup settings.');
    return $frequency==='off'?'Automatic backups off. Existing copies retained.':'Backup schedule saved. Use Back up now to check your first copy.';
}

function backup_due_at($config,$now) {
    $day=$config['frequency']==='weekly'?$now->modify('monday this week'):$now;
    return $day->setTime($config['hour'],0)->getTimestamp();
}

// The existing automatic column stores 0 for manual, 1 for scheduled and 2 for pre-restore.
function backup_kind($kind) {
    return ['Manual','Scheduled','Pre-restore safety copy'][(int)$kind]??'Backup';
}

function save_verified_archive($table,$bytes,$password,$kind,&$reason) {
    global $wpdb;
    $reason='Database write failed. Check available space, packet limits and permissions.';
    $previous=$wpdb->suppress_errors();
    try {
        require_valid($wpdb->insert($table,['stamp'=>time(),'archive'=>base64_encode($bytes),'automatic'=>$kind])===1,'Backup write failed.');
    } finally {
        $wpdb->suppress_errors($previous);
    }
    $reason='The saved archive failed read-back or decryption verification.';
    $id=(int)$wpdb->insert_id;
    try {
        $saved=stored_archive($id);
        require_valid(hash_equals($bytes,$saved),'Backup verification failed.');
        unpack_backup($saved,$password);
    } catch (\Throwable $error) {
        $wpdb->delete($table,['id'=>$id]);
        throw $error;
    }
    return $id;
}

function persist_restore(&$restored,$raw,$current,$destinationKey) {
    global $wpdb;
    require_valid(current_user_can('manage_options'));
    $reason='Check database permissions, scheduler data and PHP OpenSSL.';
    try {
        $table=history_table('backups');
        require_valid($table);
        validate_backup($current);
        $password=backup_password();
        $bytes=backup_bytes($current,$password);
        $id=save_verified_archive($table,$bytes,$password,2,$reason);
    } catch (\Throwable $error) {
        activity_record('backups','Backup failed','Pre-restore safety copy · '.$reason);
        throw new \InvalidArgumentException('Restore stopped. Serviam could not verify a safety copy. No records were replaced. '.$reason);
    }
    activity_record('backups','Backup verified','Pre-restore safety copy '.$id.' · '.size_format(strlen($bytes)));
    $destination=safety_destination();
    require_valid(hash_equals($destinationKey,hash_hmac('sha256',serialize($destination),wp_salt('nonce'))),'Cloud settings changed. Preview again.');
    $cloud='';
    if ($destination) {
        $provider=CLOUD_NAMES[$destination['provider']];
        require_valid(cloud_copy($id,$bytes,false,$destination) && safety_destination()===$destination,
            'Restore stopped. Could not verify the safety copy with '.$provider.' on the current connection. No records were replaced. Local copy '.$id.' is in Backup history. Check the upload details there and preview again.');
        $cloud=' Upload verified by '.$provider.'.';
    }
    unset($bytes);
    twilio_restore_safeguard($restored);
    persist($restored,$raw,false);
    delete_option(CERT_LAST_MAIL);
    delete_option(TEXT_INVITE_HISTORY);
    foreach ($current['renewals']??[] as $requests) foreach ($requests as $request) delete_option('serviam_proof_'.$request['document']);

    // Rotate only after the replacement succeeded. Never prune a concurrent newer copy.
    $cutoff=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE automatic=2 AND id<=%d ORDER BY id DESC LIMIT 1 OFFSET 2",$id));
    if ($cutoff && $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE automatic=2 AND id<%d",$cutoff))===false)
        activity_record('backups','Backup failed','Could not remove older pre-restore safety copies.');
    return ' Safety copy '.$id.' is in Backup history. Use the same password to restore it.'.$cloud;
}

function create_snapshot($automatic=false) {
    global $wpdb;
    $config=get_option(AUTO_CONFIG,[]);
    if (empty($config['secret']) || ($config['frequency']??'off')==='off') return false;
    $now=current_datetime();
    $due=backup_due_at($config,$now);
    $lock='sv_backup_'.md5(DB_NAME.$wpdb->prefix);
    $locked=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock));
    if (!$locked) {
        if ($locked===null && (!$automatic || time()>=$due)) activity_record('backups','Backup failed','Database lock unavailable. Check database permissions.',$automatic);
        if ($automatic && $locked===null && time()>=$due) backup_warning('local','Could not acquire the database backup lock. Check database availability and permissions.');
        return false;
    }
    $reason='Backup storage unavailable. Check database permissions.';
    try {
        $table=history_table('backups');
        require_valid($table,'Storage unavailable.');
        if ($automatic && (time()<$due || $wpdb->get_var("SELECT MAX(stamp) FROM $table WHERE automatic<>2")>=$due)) {
            $result=get_option(CLOUD_RESULT);
            if ($result && !$result['ok'] && get_option(CLOUD_ACCOUNT) && $result['id']==$wpdb->get_var("SELECT MAX(id) FROM $table WHERE automatic<>2")) {
                $reason='Could not read the saved copy for a cloud retry.';
                cloud_copy($result['id'],stored_archive($result['id']),true);
            }
            return false;
        }
        $reason='Cannot unlock the saved password. Check OpenSSL and re-enter the backup password.';
        $password=seal_backup_secret($config['secret'],true);
        $reason='Could not read or validate scheduler records. Review diagnostics.';
        [$state]=read_state();
        validate_backup($state);
        $reason='Could not create the encrypted archive. Check OpenSSL and archive size.';
        $bytes=backup_bytes($state,$password);
        $id=save_verified_archive($table,$bytes,$password,(int)$automatic,$reason);
        $reason='The new copy passed verification but old copies could not be removed.';
        $cutoff=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE automatic<>2 ORDER BY id DESC LIMIT 1 OFFSET %d",$config['keep']-1));
        if ($cutoff) require_valid($wpdb->query($wpdb->prepare("DELETE FROM $table WHERE automatic<>2 AND id < %d",$cutoff))!==false,'Could not rotate old backups.');
        update_option(AUTO_STATUS,['ok'=>true,'at'=>time()],false);
        activity_record('backups','Backup verified','Copy '.$id.' · '.size_format(strlen($bytes)),$automatic);
        backup_recovered('local','Local backups restored','Serviam created and verified a new encrypted local backup. Cloud uploads are checked separately.');
        cloud_copy($id,$bytes,$automatic);
        return true;
    } catch (\Throwable $error) {
        $previousStatus=get_option(AUTO_STATUS,[]);
        $lastSuccess=!empty($previousStatus['ok'])?$previousStatus['at']:($previousStatus['last_success']??0);
        update_option(AUTO_STATUS,['ok'=>false,'at'=>time(),'last_success'=>$lastSuccess],false);
        if ($automatic) backup_warning('local','Serviam could not complete the automatic backup. Check the saved password, OpenSSL and database capacity. Run Back up now after correcting the issue.');
        activity_record('backups','Backup failed',$reason,$automatic);
        return false;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function stored_archive($id) {
    global $wpdb;
    $table=history_table('backups');
    require_valid($table && $id,'Choose an available backup.');
    $data=$wpdb->get_var($wpdb->prepare("SELECT archive FROM $table WHERE id=%d",$id));
    $bytes=base64_decode((string)$data,true);
    require_valid($bytes && str_starts_with($bytes,BACKUP_HEADER),'This backup is no longer available.');
    return $bytes;
}

function download_snapshot($id) {
    require_valid(current_user_can('manage_options'));
    $bytes=stored_archive($id);
    activity_record('backups','Downloaded saved backup','Copy '.(int)$id);
    nocache_headers();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="serviam-copy-'.(int)$id.'.parish"');
    echo $bytes;
    exit;
}

add_action('parish_reminder_tick',function(){
    global $wpdb;
    if (get_option('serviam_history_schema_activity') && ($table=history_table('activity'))) {
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE stamp < %d",time()-90*DAY_IN_SECONDS));
    }
    create_snapshot(true);
    check_cloud_authorization();
},50);

function backup_health() {
    $config=get_option(AUTO_CONFIG,[]);
    if (empty($config['secret'])) return ['Info','Automatic backups are off.'];
    $status=get_option(AUTO_STATUS,[]);
    if (!$status) return ['Review','Waiting for the first backup.'];
    if (!$status['ok']) return ['Review','Backup failed · '.diagnostic_time($status['at']).'. Check OpenSSL, the password and database capacity.'];
    if (get_option(CLOUD_ACCOUNT)) {
        if (get_option('serviam_cloud_auth_failed')) return ['Review','Cloud authorization failed. Check Off-site backups.'];
        $result=get_option(CLOUD_RESULT);
        if (!$result || !$result['ok'] || $result['at']<$status['at']) return ['Review','Local backup verified. Check Off-site backups for cloud status.'];
    }
    $late=time()-$status['at']>($config['frequency']==='daily'?26:170)*HOUR_IN_SECONDS;
    return [$late?'Review':'OK',($late?'Overdue. ':'').'Last verified backup · '.diagnostic_time($status['at'])];
}

function automatic_backup_screen() {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $config=get_option(AUTO_CONFIG,[]);
    echo '<section id="automatic-backups"><h2>Automatic backups</h2><p>'.esc_html(backup_health()[1]).'</p>';
    echo '<p>Encrypted scheduler copies are stored in this WordPress database. Download a copy elsewhere to protect against loss of the site. Restore uses the same rules as a manual transfer, including disabled logins and tablet re-pairing.</p>';
    echo '<p>Automatic backup and cloud failure alerts go to <strong>'.esc_html(backup_recipient()?:'no valid administrator email').'</strong>. Change the recipient in Messages → Administrator notifications. Each issue sends one warning and a follow-up email when the affected check succeeds. Pausing communications also pauses alerts.</p>';
    form('auto_config');
    echo '<div class="line"><label>Frequency';
    dropdown('frequency',['off'=>'Off','daily'=>'Daily','weekly'=>'Weekly on Monday'],$config['frequency']??'off');
    echo '</label><label>Run after ('.esc_html(wp_timezone_string()).')';
    dropdown('hour',array_map(fn($n)=>sprintf('%02d:00',$n),range(0,23)),$config['hour']??3);
    echo '</label><label>Local copies to keep<input name="keep" type="number" min="1" max="30" required value="'.(int)($config['keep']??7).'"></label></div>';
    echo '<h3>Cloud retention</h3><div class="line">';
    foreach (['cloud_keep'=>'Regular cloud backups to keep','safety_keep'=>'Pre-restore cloud copies to keep'] as $kind=>$label)
        echo '<label>'.$label.'<input type="number" required min="0" max="30" name="'.$kind.'" value="'.(int)($config[$kind]??0).'"></label>';
    echo '</div><p>Use 0 to keep all copies or 1–30 to automatically remove older copies. Each limit is separate. With automatic backups on, cleanup runs through WordPress cron after uploads and hourly, including after you lower a limit. Only verified uploads tracked since version 1.89 on this site and connection are eligible. Reconnecting starts a new inventory.</p>';
    echo '<p>The first hourly WordPress check after this time runs the backup. Oldest copies are removed only after a new copy passes verification. Manual runs here count toward this limit.</p>';
    echo '<div class="line"><label>Backup password<input type="password" name="backup_password" autocomplete="new-password" minlength="12"></label><label>Repeat password<input type="password" name="repeat_password" autocomplete="new-password" minlength="12"></label></div>';
    echo '<p>Use at least 12 characters and keep the password separately. Serviam encrypts it using this site’s keys for scheduled runs. Leave both blank to keep the saved password. Older copies still need their original password. Turning backups off removes the saved password.</p>';
    finish('Save backup settings',true);
    if (!empty($config['secret'])) {
        form('auto_run','Create a verified backup now and apply the saved retention limit?');
        finish('Back up now');
    }
    echo '</section>';
    cloud_screen();
    echo '<section><h2>Saved copies</h2>';
    $rows=[];
    if (get_option('serviam_history_schema_backups') && ($table=history_table('backups'))) {
        $rows=$wpdb->get_results("SELECT id,stamp,automatic,OCTET_LENGTH(archive) AS bytes FROM $table ORDER BY id DESC LIMIT 33");
    }
    if (!$rows) echo '<p>No saved copies yet.</p>';
    foreach ($rows as $row) {
        echo '<div class="line"><strong>'.esc_html(diagnostic_time($row->stamp)).'</strong> · '.backup_kind($row->automatic).' · Copy '.(int)$row->id;
        form('auto_download');
        hidden('copy_id',$row->id);
        finish('Download .parish');
        echo '</div>';
    }
    echo '<p>Download the copy, then use <a href="'.esc_url(url('settings').'#setup').'">Import all data</a> to preview it before replacing records.</p></section>';
}
