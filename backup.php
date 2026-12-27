<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const BACKUP_HEADER="ParishRoster/1\n";

function backup_screen() {
    echo '<section id="transfer"><h2>Full scheduler backup &amp; transfer</h2><p>Move the complete scheduler to another WordPress site or save a private recovery copy. Includes all ministers, families, preferences, ministries, services, schedules, assignments, attendance and scheduler settings.</p>';
    if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
        echo '<p>Enable PHP OpenSSL to use encrypted backups.</p></section>';
        return;
    }
    echo '<h3>Export all data</h3><p>Choose a unique password of at least 12 characters. Keep it separately from the file. Lost passwords cannot be recovered.</p>';
    form('backup');
    echo '<div class="line"><label>Backup password<input type="password" name="backup_password" autocomplete="new-password" minlength="12" required></label><label>Repeat password<input type="password" name="repeat_password" autocomplete="new-password" required></label></div>';
    finish('Export all data',true);
    echo '<hr><h3>Import all data</h3><p>Restoring replaces all scheduler records. Pending certification uploads are excluded from backups and removed on restore. Export a copy first. Review the preview before saving. Serviam accounts are restored disabled. Review sign-in contacts and re-enable access in Accounts and pair tablets again.</p>';
    form('restore');
    echo '<div class="line"><label>Backup file (up to '.esc_html(size_format(wp_max_upload_size())).')<input type="file" name="backup_file" accept=".parish" required></label><label>Backup password<input type="password" name="backup_password" autocomplete="off" required></label></div>';
    finish('Preview import');
    echo '</section>';
}

function backup_password() {
    $password=$_POST['backup_password']??null;
    require_valid(is_string($password) && function_exists('openssl_encrypt') && function_exists('openssl_decrypt'),'Enter the backup password and check that PHP OpenSSL is enabled.');
    $password=wp_unslash($password);
    require_valid(strlen($password)>=12,'Use a backup password of at least 12 characters.');
    return $password;
}

function strip_access(&$state) {
    unset($state['renewals']);
    foreach ($state['availability_campaigns']??[] as $key=>$campaign) {
        if ($campaign['status']==='active') $state['availability_campaigns'][$key]['status']='closed';
    }
    unset($state['registration_roles'],$state['digest_reminders'],$state['coordinators'],$state['leader_mail'],$state['family_types'],$state['wp_profiles']);
    foreach ($state['people'] as $id=>$p) unset($state['people'][$id]['user']);
    foreach ($state['accounts']??[] as $id=>$a) {
        if (isset($a['shared_family'])) {
            unset($state['accounts'][$id]);
            continue;
        }
        $state['accounts'][$id]=array_intersect_key($a,array_flip(['login','people','roles','code_email','code_phone']))+['active'=>false,'hash'=>'','version'=>'',
            'restore_invite'=>!empty($a['active']) || !empty($a['restore_invite'])];
    }
}

function backup_bytes($state,$password) {
    $accounts=[];
    strip_access($state);

    $json=json_encode(['source'=>home_url(),'created'=>gmdate('Y-m-d H:i').' UTC','timezone'=>wp_timezone_string(),
        'accounts'=>$accounts,'state'=>$state],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    require_valid($json!==false,'Could not encode the scheduler data.');
    $salt=random_bytes(16);
    $iv=random_bytes(12);
    $key=hash_pbkdf2('sha256',$password,$salt,600000,32,true);
    $cipher=openssl_encrypt($json,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,BACKUP_HEADER);
    require_valid($cipher!==false,'Could not encrypt the backup.');
    return BACKUP_HEADER.$salt.$iv.$tag.$cipher;
}

function download_backup($state) {
    $password=backup_password();
    require_valid(is_string($_POST['repeat_password']??null) && $password===wp_unslash($_POST['repeat_password']),'The backup passwords do not match.');
    validate_backup($state);
    $bytes=backup_bytes($state,$password);
    activity_record('backups','Exported encrypted backup');
    nocache_headers();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="scheduler-'.current_time('Y-m-d-His').'.parish"');
    echo $bytes;
    exit;
}

function unpack_backup($bytes,$password) {
    require_valid(str_starts_with($bytes,BACKUP_HEADER) && strlen($bytes)>strlen(BACKUP_HEADER)+44,'Choose a supported .parish scheduler backup.');
    $offset=strlen(BACKUP_HEADER);
    $key=hash_pbkdf2('sha256',$password,substr($bytes,$offset,16),600000,32,true);
    $json=openssl_decrypt(substr($bytes,$offset+44),'aes-256-gcm',$key,OPENSSL_RAW_DATA,
        substr($bytes,$offset+16,12),substr($bytes,$offset+28,16),BACKUP_HEADER);
    require_valid($json!==false,'Incorrect password or damaged backup. No changes were made.');
    $backup=json_decode($json,true,32);
    require_valid(is_array($backup['state']??null) && is_array($backup['accounts']??null)
        && is_string($backup['source']??null) && is_string($backup['created']??null) && is_string($backup['timezone']??null),'Incomplete backup.');
    unset($backup['state']['renewals']);
    validate_backup($backup['state']);
    return $backup;
}

function backup_counts($state) {
    return sprintf('%d ministers, %d ministries, %d services, %d pre-assignments, %d schedules, %d service dates',
        count($state['people']),count($state['roles']),count($state['services']),count($state['rules']??[]),count($state['plans']??[]),count($state['events']));
}

function prepare_restore($backup,$current) {
    $state=$backup['state'];
    foreach (array_keys($state['cancellations']??[]) as $id) $state['cancellations'][$id]['archived']=true;
    $missing=[];
    strip_access($state);

    $summary="From ".$backup['source']." · ".$backup['created']."\n".backup_counts($state);
    $summary.="\n\nThis will replace data on ".home_url()."\n".backup_counts($current);
    $summary.="\n\n".count($state['accounts']??[])." Serviam accounts will be disabled until you review sign-in methods and re-enable them. Legacy WordPress links are ignored.";

    if (!empty($current['renewals'])) $summary.="\n\nPending certification submissions will be deleted. Safety copies exclude uploads. Review pending submissions before proceeding.";
    if (!empty($state['availability_campaigns'])) $summary.="\n\nAvailability responses are retained. Active campaigns restore as closed to prevent duplicate invitations.";
    if ($backup['timezone']!==wp_timezone_string()) $summary.="\n\nTime zone differs. Service times stay local. Source ".$backup['timezone'].", destination ".wp_timezone_string().'.';
    if (!empty($state['reminders'])) $summary.="\n\nAssignment reminders are enabled in this backup. Disable reminders on the old site to prevent duplicates.";
    $summary.="\n\nExisting tablet pairings will expire. Before replacing records, Serviam will save and verify a local safety copy using the password you just entered. Keep this password. The latest three safety copies are available in Backup history.";
    $destination=safety_destination();
    if ($destination) $summary.="\n\nServiam will also upload the encrypted safety copy to ".CLOUD_NAMES[$destination['provider']].". If cloud verification fails, the restore will stop. Cloud safety copies follow your cloud retention setting.";
    else $summary.="\n\nThis safety copy will be stored locally only.";
    // Include the exact connection in both confirmation tokens without exposing credentials.
    $destinationKey=hash_hmac('sha256',serialize($destination),wp_salt('nonce'));
    return compact('state','summary','missing','destinationKey');
}

function restore_backup(&$state,&$destinationKey) {
    $file=$_FILES['backup_file']??[];
    require_valid(($file['error']??1)===UPLOAD_ERR_OK && $file['size']<=wp_max_upload_size() && is_uploaded_file($file['tmp_name']),'Choose a backup within this site’s upload limit.');
    $bytes=file_get_contents($file['tmp_name']);
    require_valid($bytes!==false,'Could not read the backup.');
    $preview=prepare_restore(unpack_backup($bytes,backup_password()),$state);
    // Bind approval to this exact file, destination revision and resolved account IDs.
    $token=hash_hmac('sha256',hash('sha256',$bytes).field('revision').get_current_user_id().serialize($preview),wp_salt('nonce'));
    if (empty($_POST['restore_token'])) {
        require_valid(isset($_POST['_parish_json']),'Enable JavaScript to review this backup before importing.');
        wp_send_json_success(['summary'=>$preview['summary'],'token'=>$token]);
    }
    require_valid(hash_equals($token,field('restore_token')),'The backup or account links changed. Preview the import again.');
    $destinationKey=$preview['destinationKey'];
    $state=$preview['state'];
    return 'Scheduler restored. Review contacts in Ministers & accounts → Portal accounts → Welcome emails to enable and invite restored ministers. Pair tablets again.';
}

function validate_backup($state) {
    $check=static fn($ok)=>require_valid($ok,'Invalid scheduler records or broken references. No changes were made.');
    $check(is_array($state['cancellations']??[]));
    foreach ($state['cancellations']??[] as $id=>$record) {
        $check(is_string($id) && wp_is_uuid($id) && is_array($record));
        foreach (['title','date','start','reason','actor'] as $key) $check(is_string($record[$key]??null));
        foreach (['service','at','attempt'] as $key) $check(is_int($record[$key]??null));
        $check(is_array($record['people']??null) && is_array($record['rotation_roles']??null));
        foreach ($record['rotation_roles'] as $role) $check(is_int($role));
        foreach ($record['people'] as $person=>$status) $check(is_int($person) && in_array($status,['Sending','Accepted','Paused','Failed','Inactive','Missing email','Opted out','Unconfirmed'],true));
    }
    $check(is_int($state['next']??null) && $state['next']>0);
    $check(is_int($state['coverage_hours']??24) && ($state['coverage_hours']??24)>=0 && ($state['coverage_hours']??24)<=168);
    if (isset($state['cert_reminders'])) {
        $config=$state['cert_reminders'];
        $days=$config['days']??null;
        $check(is_bool($config['enabled']??null) && is_array($days) && count($days)<=3 && (!$config['enabled'] || $days));
        foreach ($days as $n) $check(is_int($n) && $n>=1 && $n<=365);
        $check(count(array_unique($days))===count($days));
    }
    validate_requirements($state,$check);
    validate_versions($state,$check);
    $check(is_array($state['acknowledgments']??[]));
    foreach ($state['acknowledgments']??[] as $plan=>$records) {
        $check(is_int($plan) && is_array($records));
        foreach ($records as $id=>$record) {
            $check(is_int($id) && is_int($record['at']??null) && is_array($record['items']??null));
            foreach ($record['items'] as $item) $check(is_string($item) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d \d+ [a-f0-9]{64}$/D',$item));
        }
    }
    $check(is_array($state['availability_campaigns']??[]));
    foreach ($state['availability_campaigns']??[] as $key=>$campaign) {
        $check(is_string($key) && wp_is_uuid($key) && is_array($campaign));
        $check(is_string($campaign['name']??null) && in_array($campaign['status']??'',['draft','active','closed'],true));
        $check(is_int($campaign['interval']??null) && isset(AC_INTERVALS[$campaign['interval']]));
        foreach (['deadline','from','to'] as $date) $check(is_string($campaign[$date]??null));
        day($campaign['deadline']);
        dates($campaign['from'],$campaign['to']);
        $check(is_array($campaign['roles']??null) && is_array($campaign['responses']??null) && is_array($campaign['audience']??[]));
        foreach ($campaign['roles'] as $role) $check(is_int($role));
        foreach ($campaign['responses'] as $id=>$stamp) $check(is_int($id) && is_int($stamp));
    }
    $check(is_array($state['messages']??[]));
    foreach ($state['messages']??[] as $key=>$template) {
        $check(is_string($key));
        validate_message($state,$key,$template);
    }
    $check(is_string($state['parish_name']??'') && is_int($state['parish_logo']??0) && is_string($state['logo_site']??''));
    if (isset($state['reminder_schedule'])) {
        $check(is_array($state['reminder_schedule']) && count($state['reminder_schedule'])<=3);
        foreach ($state['reminder_schedule'] as $days=>$row) {
            $check(is_int($days) && $days>=1 && $days<=30 && is_array($row) && is_bool($row['email_only']??null));
            $check(is_string($row['time']??null) && ($row['time']==='' || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$row['time'])));
        }
    }
    foreach (['roles','people','services','events'] as $group) $check(is_array($state[$group]??null));
    foreach (['plans','rules','coordinators','family_names','together','accounts'] as $group) $check(!array_key_exists($group,$state) || is_array($state[$group]));
    foreach ($state['together']??[] as $family=>$flag) {
        $check($family!=='' && ($flag===true || is_array($flag)));
        if (is_array($flag)) foreach ($flag as $member) $check(is_int($member) && $member>0);
    }
    foreach ($state['family_names']??[] as $key=>$name) $check($key!=='' && is_string($name) && $name!=='');
    foreach (['roles','people','services','plans','rules','accounts'] as $group) {
        foreach ($state[$group]??[] as $id=>$row) {
            $check(is_int($id) && $id>0 && $id<$state['next']);
            $check($group==='roles'?is_string($row):is_array($row));
        }
    }
    $date=static function($v) use ($check) {
        $check(is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/D',$v));
        day($v);
    };
    $check(is_array($state['bulletins']??[]));
    foreach ($state['bulletins']??[] as $id=>$item) {
        $check(is_int($id) && $id>0 && $id<$state['next'] && is_array($item));
        $check(is_string($item['title']??null) && is_string($item['body']??null) && is_bool($item['pinned']??null));
        $check(in_array($item['status']??null,['draft','published','archived'],true) && is_int($item['updated']??null) && is_int($item['emailed']??0));
        $date($item['start']??null);
        if (($item['end']??null)!=='') { $date($item['end']??null); $check($item['end']>=$item['start']); }
    }
    $hours=static function($row,$prefix='') use ($check) {
        foreach (['start','end'] as $field) {
            $v=$row[$prefix.$field]??null;
            $check(is_string($v) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$v));
        }
        $check($row[$prefix.'start']<$row[$prefix.'end']);
    };
    $ref=static fn($group,$id)=>is_int($id) && isset($state[$group][$id]);
    $check(is_array($state['member_requests']??[]));
    $check(is_array($state['member_decisions']??[]));
    foreach ($state['member_decisions']??[] as $id=>$record) {
        $check(is_int($id) && $id>0 && $id<$state['next'] && is_array($record) && !isset($state['member_requests'][$id]));
        foreach (['role','leader'] as $key) $check(is_int($record[$key]??null) && ($record[$key]>0 || ($key==='leader' && !empty($record['registration']) && $record[$key]===0)) && $record[$key]<$state['next']);
        foreach (['submitted','decided'] as $key) $check(is_int($record[$key]??null));
        $check(is_string($record['name']??null) && is_string($record['reason']??null));
        $check(in_array($record['decision']??null,['new','link','decline'],true));
    }
    foreach ($state['member_requests']??[] as $id=>$request) {
        $check(is_int($id) && $id>0 && $id<$state['next'] && is_array($request));
        $check($ref('roles',$request['role']??null));
        if (!empty($request['registration'])) {
            $check(($request['leader']??null)===0 && !empty($request['email']) && is_array($request['roles']??null) && in_array($request['role'],$request['roles'],true));
            foreach ($request['roles'] as $role) $check($ref('roles',$role));
        } else $check($ref('people',$request['leader']??null));
        foreach (['first_name','last_name','name','email','phone'] as $field) $check(is_string($request[$field]??null));
        $check(is_int($request['submitted']??null) && $request['name']===$request['first_name'].' '.$request['last_name']);
        $check(($request['email']==='' || is_email($request['email'])) && normalized_phone($request['phone'])===$request['phone']);
    }
    $check(is_array($state['leaders']??[]) && in_array($state['annual_default']??0,[0,1,2,3],true));
    $check(is_bool($state['show_preferred_times']??false));
    foreach ($state['leaders']??[] as $role=>$ids) {
        $check($ref('roles',$role) && is_array($ids));
        foreach ($ids as $person) $check($ref('people',$person));
    }
    $logins=[];
    foreach ($state['accounts']??[] as $a) {
        $check(is_string($a['login']??null) && preg_match('/^[a-z0-9._@+-]{3,80}$/D',$a['login']) && !isset($logins[$a['login']]));
        $logins[$a['login']]=true;
        $check(is_string($a['code_email']??'') && (empty($a['code_email']) || is_email($a['code_email'])));
        $check(is_string($a['code_phone']??'') && normalized_phone($a['code_phone']??'')===($a['code_phone']??''));
        foreach (['roles','people'] as $group) {
            $check(is_array($a[$group]??null));
            foreach ($a[$group] as $id) $check($ref($group,$id));
        }
    }
    foreach ($state['people'] as $p) {
        foreach (['name','email','family','phone'] as $field) $check(is_string($p[$field]??null));
        if (isset($p['contact_history'])) {
            $check(is_array($p['contact_history']));
            foreach ($p['contact_history'] as $entry) {
                $check(is_array($entry) && is_int($entry['time']??null) && $entry['time']>0);
                $check(in_array($entry['field']??null,['phone','email'],true) && in_array($entry['source']??null,['minister','administrator','restore'],true));
                $check(is_string($entry['before']??null) && is_string($entry['after']??null) && is_string($entry['login']??''));
            }
        }
        if (isset($p['first_name']) || isset($p['last_name'])) {
            $check(is_string($p['first_name']??null) && is_string($p['last_name']??null));
            $check($p['name']===$p['first_name'].' '.$p['last_name']);
        }
        $check(is_bool($p['active']??null));
        foreach (['roles','services','away'] as $field) $check(is_array($p[$field]??null));
        foreach ($p['roles'] as $id) $check($ref('roles',$id));
        foreach ($p['services'] as $id) $check($ref('services',$id));
        foreach ($p['away'] as $v) $date($v);
        if (isset($p['away_rules'])) $check(validate_away_rules($p['away_rules'])===$p['away_rules']);
        $check(is_array($p['preferences']??[]));
        $check(is_array($p['muted_notices']??[]));
        $check(is_array($p['notice_modes']??[]) && is_string($p['notice_phone']??''));
        foreach ($p['notice_modes']??[] as $type=>$mode) {
            $check(($type==='reminders' || isset(NOTICE_TYPES[$type])) && is_string($mode) && isset(NOTICE_CHANNELS[$mode]));
            if ($type!=='reminders' && in_array($mode,['sms','both'],true)) $check(!empty($p['phone']) && ($p['notice_phone']??'')===$p['phone']);
        }
        $check(is_array($p['sms_history']??[]));
        foreach ($p['sms_history']??[] as $consent) {
            $check(is_array($consent) && is_int($consent['at']??null) && is_bool($consent['enabled']??null)
                && is_string($consent['phone']??null) && is_string($consent['version']??null)
                && in_array($consent['source']??null,['portal','administrator','phone_change','twilio_stop','twilio_start','twilio_restore'],true));
            if (isset($consent['method'])) $check(in_array($consent['method'],['verbal','written'],true)
                && is_string($consent['staff']??null) && is_string($consent['actor']??null)
                && is_string($consent['disclosure']??null));
        }
        foreach ($p['muted_notices']??[] as $type) $check(is_string($type) && ($type==='reminders' || isset(NOTICE_TYPES[$type])));
    }
    $checkCount=static function($key,$entry) use ($check) {
        $check(is_array($entry) && is_int($entry['count']??null) && $entry['count']>=0 && $entry['count']<=999999
            && is_string($entry['name']??null) && is_numeric($entry['service']??null)
            && is_string($entry['date']??null) && preg_match('/^\d{4}-\d\d-\d\d$/D',$entry['date'])
            && checkdate((int)substr($entry['date'],5,2),(int)substr($entry['date'],8,2),(int)substr($entry['date'],0,4))
            && is_string($entry['start']??null) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$entry['start'])
            && (!isset($entry['batch']) || (is_string($entry['batch']) && wp_is_uuid($entry['batch'])))
            && $key===headcount_id($entry));
    };
    $check(is_array($state['headcounts']??[]));
    foreach ($state['headcounts']??[] as $key=>$entry) $checkCount($key,$entry);
    $batches=$state['count_batches']??[];
    $check(is_array($batches) && count($batches)<=COUNT_BATCH_LIMIT);
    foreach ($batches as $id=>$batch) {
        $check(is_string($id) && wp_is_uuid($id) && is_array($batch) && is_int($batch['at']??null)
            && is_array($batch['values']??null) && $batch['values'] && count($batch['values'])<=5000
            && is_array($batch['previous']??null) && !array_diff_key($batch['previous'],$batch['values']));
        foreach ($batch['values'] as $key=>$value) {
            $check(is_string($key) && preg_match('/^(\d{4}-\d\d-\d\d)_(\d\d:\d\d)_(\d+)$/D',$key,$parts));
            $checkCount($key,['date'=>$parts[1],'start'=>$parts[2],'service'=>$parts[3],'name'=>'','count'=>$value]);
        }
        foreach ($batch['previous'] as $key=>$entry) $checkCount($key,$entry);
    }
    foreach ($state['services'] as $s) {
        $check(is_bool($s['track_headcount']??false));
        $check(is_string($s['name']??null) && is_int($s['day']??null) && isset(DAYS[$s['day']]));
        $check(is_array($s['months']??[]) && is_array($s['years']??[]));
        $kind=service_kind($s);
        if (isset($s['annual_rule'])) {
            $check(is_string($s['annual_rule']) && isset(annual_rules()[$s['annual_rule']]));
            if ($s['annual_rule']==='fixed') {
                $check(is_string($s['annual_md']??null));
                $date('2000-'.$s['annual_md']);
            }
        }
        $check(is_string($kind) && isset(SERVICE_KINDS[$kind]));
        if ($kind==='fortnight') $date($s['anchor']??null);
        if ($kind==='ordinal') $check(is_array($s['weeks']??null));
        if ($kind==='monthday') $check(is_int($s['monthday']??null));
        if (!empty($s['months'])) $hours($s,'alt_');
        foreach (array_merge([$s],$s['years']??[]) as $period) {
            $hours($period);
            if ($kind==='once') $date($period['once']??null);
            $check(is_array($period['needs']??null) && is_array($period['alt_needs']??[]));
            foreach ([$period['needs'],$period['alt_needs']??[]] as $needs) {
                foreach ($needs as $role=>$n) $check($ref('roles',$role) && is_int($n) && $n>0 && $n<=50);
            }
        }
    }
    foreach ($state['rules']??[] as $r) {
        $check($ref('people',$r['person']??null) && $ref('roles',$r['role']??null) && $ref('services',$r['service']??null));
        $check(is_string($r['pattern']??null) && isset(RULE_PATTERNS[$r['pattern']]) && is_array($r['weeks']??null) && is_bool($r['active']??null));
        if (array_key_exists('team',$r) || array_key_exists('members',$r) || array_key_exists('teams',$r)) {
            $members=$r['members']??null;
            $check(is_string($r['team']??null) && trim($r['team'])!=='');
            if ($r['pattern']==='rotation') {
                $teams=$r['teams']??null;
                $check(!empty($r['start']) && is_array($teams) && array_values($teams)===$teams && count($teams)>=2);
                $names=[];
                foreach ($teams as $group) {
                    $check(is_array($group) && is_string($group['team']??null) && trim($group['team'])!=='' && strlen($group['team'])<=150 && !isset($group['teams']));
                    $name=strtolower($group['team']);
                    $check(!isset($names[$name]));
                    $names[$name]=true;
                    $ids=$group['members']??null;
                    $check(is_array($ids) && array_values($ids)===$ids && count($ids)>=2);
                    foreach ($ids as $member) $check($ref('people',$member));
                    $check(count(array_unique($ids))===count($ids));
                }
                $check($members===array_values(array_unique(array_merge(...array_column($teams,'members')))));
                $check($r['team']===implode(' → ',array_column($teams,'team')));
            } else $check(strlen($r['team'])<=150 && !isset($r['teams']));
            $check(is_array($members) && array_values($members)===$members && count($members)>=2 && $members[0]===$r['person']);
            foreach ($members as $member) $check($ref('people',$member));
            $check(count(array_unique($members))===count($members));
        }
        if ($r['pattern']==='rotation' && !isset($r['teams'])) {
            $order=$r['order']??null;
            $check(!empty($r['start']) && is_array($order) && array_values($order)===$order && count($order)>=2 && $order[0]===$r['person']);
            foreach ($order as $member) $check($ref('people',$member));
            $check(count(array_unique($order))===count($order));
        }
        if (isset($r['restarts'])) {
            $check($r['pattern']==='rotation' && is_array($r['restarts']));
            foreach ($r['restarts'] as $when=>$index) {
                $date($when);
                $check(is_int($index) && $index>=0 && $index<count($r['teams']??$r['order']));
            }
        }
        foreach (['start','end'] as $field) if (($r[$field]??null)!=='') $date($r[$field]??null);
    }
    foreach ($state['plans']??[] as $plan) {
        $check(is_string($plan['name']??null) && is_array($plan['roles']??null) && is_array($plan['services']??null));
        $date($plan['from']??null);
        $date($plan['to']??null);
        dates($plan['from'],$plan['to']);
    }
    foreach ($state['events'] as $event) {
        $date($event['date']??null);
        $hours($event);
        $check($ref('services',$event['service']??null) && (empty($event['plan']) || $ref('plans',$event['plan'])));
        $check(is_bool($event['live']??null) && is_array($event['slots']??null));
        if (isset($event['last_public'])) {
            $prior=$event['last_public'];
            $check(!$event['live'] && is_array($prior['slots']??null) && ($prior['service']??null)===$event['service']);
            $date($prior['date']??null);
            $hours($prior);
            $check(is_array($prior['published_roles']??[]));
            $check(is_array($prior['vacancies']??[]) && is_bool($prior['signup']??false));
            foreach ($prior['vacancies']??[] as $role=>$count) $check($ref('roles',$role) && is_int($count) && $count>=0);
            foreach ($prior['slots'] as $slot) $check($ref('roles',$slot['role']??null) && $ref('people',$slot['who']??null));
        }
        $check(is_array($event['invites']??[]));
        foreach ($event['invites']??[] as $role=>$notice) $check($ref('roles',$role) && is_int($notice['started']??null));
        foreach ($event['slots'] as $slot) {
            $check($ref('roles',$slot['role']??null) && is_int($slot['who']??null) && is_bool($slot['manual']??null));
            foreach (['who','original'] as $field) if (!empty($slot[$field])) $check($ref('people',$slot[$field]));
            if (isset($slot['arrival'])) $check(is_int($slot['arrival']));
            if (isset($slot['outreach'])) $check(is_int($slot['outreach']['started']??null));
        }
    }
}
