<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function review_updated_welcome($state,$key) {
    require_valid(!communications_paused(),'Sending is paused. Choose Save without email instead.');
    require_valid($key && isset(welcome_candidates($state)[$key]),'This login cannot receive a welcome email. Check portal access and shared contacts, or save without email.');
    return $key;
}

function prepare_profile_logins(&$state,$before,$id,&$resend) {
    if (!$id || !isset($before['people'][$id]) || !strcasecmp($before['people'][$id]['email'],$state['people'][$id]['email'])) {
        return sync_minister_accounts($state,$before);
    }
    require_valid(management_allowed($state,'account'),'An administrator with account access must change a minister’s sign-in email.');
    $email=$state['people'][$id]['email'];
    $key=restore_login_key($before,$id);
    foreach ($before['accounts']??[] as $account) {
        if (!in_array($id,$account['holders']??$account['people'],true)) continue;
        require_valid($key,'Review shared or protected logins in Families or Portal accounts before changing this email.');
    }
    if ($key) {
        validated_contact($before,$key,$id,'email',$email);
        $a=&$state['accounts'][$key];
        if (is_email($a['login']) || isset($a['automatic'])) $a['login']=$email;
        $a['code_email']=$email;
        $a['version']=wp_generate_uuid4();
        if (isset($a['temporary_until'])) $a['temporary_until']=time();
        unset($a);
    }
    $welcome=sync_minister_accounts($state,$before);
    // Existing profiles receive credentials only after an explicit choice.
    unset($welcome[$id]);
    if (!$key && ($created=restore_login_key($state,$id)) && isset($state['accounts'][$created]['temporary_until'])) {
        $state['accounts'][$created]['temporary_until']=time();
    }
    if (field('email_action',false)==='welcome') {
        $resend=review_updated_welcome($state,restore_login_key($state,$id));
    }
    return $welcome;
}

function send_updated_welcome(&$state,$key) {
    $mode=welcome_candidates($state)[$key]['mode']??null;
    if (!$mode || communications_paused()) return ' Email address saved. Welcome email not sent. Review Portal accounts.';
    return resend_welcome($state,serialize($state),$key,$mode)
        ?' Welcome email accepted for delivery. The temporary password expires in 48 hours.'
        :' Email address saved. Welcome email rejected. Retry from Portal accounts.';
}

// Prepare credentials in the same revision as the profile. Only the caller holds plaintext until delivery.
function sync_minister_accounts(&$state,$before,$includeExisting=false) {
    $state['accounts']??=[];
    $contacts=$owners=$linked=$logins=$welcome=[];
    foreach ($state['people'] as $id=>$p) {
        $email=is_email($p['email'])?strtolower($p['email']):'';
        $phone=normalized_phone($p['phone']??'')?:'';
        $contacts[$id]=[$email,$phone];
        foreach ([$email,$phone] as $value) if ($value) $owners[$value][$id]=true;
    }
    foreach ($state['accounts'] as $key=>$a) {
        if (isset($a['shared_family'])) continue;
        foreach ($a['people'] as $id) $linked[$id]=$key;
        $logins[$a['login']]=$key;
        foreach (['code_email','code_phone','login'] as $field) {
            $value=$a[$field]??'';
            if ($value) $owners[$value][$a['automatic']??'manual-'.$key]=true;
        }
    }
    foreach ($state['people'] as $id=>$p) {
        $key=$linked[$id]??0;
        if (!$key && !empty($p['no_auto_login'])) continue;
        $old=$state['accounts'][$key]??[];
        if ($key && ($old['automatic']??0)!==$id) continue;
        if (!$key && !$includeExisting && isset($before['people'][$id])) {
            $oldProfile=$before['people'][$id];
            if ($oldProfile['email']===$p['email'] && $oldProfile['phone']===$p['phone'] && $oldProfile['active']===$p['active']) continue;
        }
        [$email,$phone]=$contacts[$id];
        if (!$key && !$email && !$phone) continue;
        $email=$email && count($owners[$email])===1?$email:'';
        $phone=$phone && count($owners[$phone])===1?$phone:'';
        $login=$email && preg_match('/^[a-z0-9._@+-]{3,80}$/D',$email)?$email:'minister-'.$id;
        while (isset($logins[$login]) && $logins[$login]!==$key) $login.='-m';
        $active=$p['active'] && ($email!=='' || $phone!=='');
        if ($old && $old['code_email']===$email && $old['code_phone']===$phone && $active===$old['active']) continue;
        if (!$key) $key=$state['next']++;
        $logins[$login]=$key;
        $account=['automatic'=>$id,'login'=>$login,'people'=>[$id],'active'=>$active,'code_email'=>$email,
            'code_phone'=>$phone,'version'=>wp_generate_uuid4(),'roles'=>[],'hash'=>''];
        if (!$old) $account['tracking_id']=wp_generate_uuid4();
        elseif (isset($old['tracking_id'])) $account['tracking_id']=$old['tracking_id'];
        if ($active) $account+=array_intersect_key($old,['family_profiles'=>true,'access_family'=>true]);
        if ($active && $old && $old['active'] && $old['code_email']===$email) {
            $account['hash']=$old['hash'];
            if (isset($old['password_changed'])) $account['password_changed']=$old['password_changed'];
            if (isset($old['temporary_until'])) $account['temporary_until']=$old['temporary_until'];
        } elseif ($active && $email) {
            $password=bin2hex(random_bytes(10));
            $account['hash']=password_hash($password,PASSWORD_DEFAULT);
            $account['temporary_until']=time()+2*DAY_IN_SECONDS;
            $welcome[$id]=$password;
        }
        $state['accounts'][$key]=$account;
    }
    return $welcome;
}

function send_welcomes($state,$welcome) {
    $sent=0;
    foreach ($welcome as $id=>$password) {
        $p=$state['people'][$id];
        if (deliver_message($state,'welcome',$p['email'],['temporary_password'=>$password,'portal'=>volunteer_url()],people:[$id])) $sent++;
    }
    return ' Welcome emails accepted for delivery: '.$sent.' of '.count($welcome).($sent<count($welcome)?'. Check mail delivery. Ministers can request a sign-in code.':'.');
}

// Keep successful authentication timestamps out of the schedule edit revision.
function login_activity_key($key,$a) {
    $identity=$a['tracking_id']??serialize([$a['login']??'',$a['people']??[]]);
    return 'serviam_login_'.hash('sha256',$key.'|'.$identity);
}

function login_activity($key,$a) {
    return (int)get_option(login_activity_key($key,$a),0);
}

function account_progress($key,$a) {
    $last=login_activity($key,$a);
    $login=$last?diagnostic_time($last):(!empty($a['restore_invite'])?'Awaiting invitation':(isset($a['tracking_id'])?'Never logged in':'History unknown'));
    if (isset($a['temporary_until'])) $password=$a['temporary_until']<=time()?'Temporary password expired':'Temporary password unchanged';
    elseif (!empty($a['password_changed'])) $password='Changed · '.diagnostic_time($a['password_changed']);
    elseif (!empty($a['hash'])) $password='Password set · change unknown';
    else $password=$a['active']?'Passcodes only':'No password';
    return [$login,$password];
}

// Only a single, unambiguous sign-in address may receive a password.
function welcome_candidates($state,$review=false) {
    if (!management_allowed($state,'resend_welcome')) return [];
    $owners=$addresses=$result=[];
    foreach ($state['people'] as $id=>$p) $owners[strtolower(trim($p['email']))][]=$id;
    foreach ($state['accounts']??[] as $key=>$account) {
        foreach (['login','code_email','code_phone'] as $field) {
            $value=strtolower(trim($account[$field]??''));
            if ($value!=='') $addresses[$value][$key]=true;
        }
    }
    foreach ($state['accounts']??[] as $key=>$a) {
        if (isset($a['shared_family']) || count($a['people'])!==1) continue;
        if (!empty($a['admin_tabs']) && !current_user_can('manage_options')) continue;
        $id=$a['people'][0]??0;
        $person=$state['people'][$id]??[];
        $email=strtolower(trim($person['email']??''));
        $signin=strtolower(trim($a['code_email']??''));
        if (empty($person['active']) || !is_email($email) || ($owners[$email]??[])!==[$id] || array_diff_key($addresses[$email]??[],[$key=>true])) continue;
        $repair=$email!==$signin;
        if ($repair && (!$review || !management_allowed($state,'people') || strlen($email)>80 || !preg_match('/^[a-z0-9._@+-]+$/D',$email))) continue;
        if (!$a['active']) {
            if (empty($a['restore_invite']) || !current_user_can('manage_options')) continue;
            if (!empty($a['code_phone']) && (count($addresses[$a['code_phone']])!==1 || normalized_phone($state['people'][$id]['phone'])!==$a['code_phone'])) continue;
            $mode='restore';
        } else {
            $mode='reset';
            if (isset($a['temporary_until'])) {
                $mode=login_activity($key,$a)?'started':(isset($a['tracking_id'])?'never':'pending');
            }
        }
        if ($repair) $mode=$mode==='restore'?'correct_restore':'correct';
        $result[$key]=compact('id','email','mode');
    }
    return $result;
}

function welcome_review_links($state,$rows) {
    $links=[];
    foreach ($rows as $key=>$row) {
        $person=$state['people'][$row['id']];
        $repair=in_array($row['mode'],['correct','correct_restore'],true);
        if (!$repair && (!in_array($row['mode'],['started','reset'],true) ||
            !in_array('email',array_column($person['contact_history']??[],'field'),true))) continue;
        $url=add_query_arg('account',$key,url('accounts'));
        $links[]='<li>'.esc_html($person['name'].' · '.$row['email']).' <a href="'.esc_url($url).'">'.
            ($repair?'Review sign-in email':'Review individual welcome email').'</a></li>';
    }
    if ($links) echo '<div><h3>Welcome emails requiring individual review</h3><p>These logins are excluded from bulk sends. Confirm the intended address before replacing a password.</p><ul>'.implode('',$links).'</ul></div>';
}

function welcome_controls($state,$single=0) {
    if (communications_paused()) { echo '<p>Resume sending in Settings before issuing welcome emails.</p>'; return; }
    if (!management_allowed($state,'resend_welcome')) return;
    $rows=welcome_candidates($state,true);
    $repair=false;
    if ($single) {
        if (!isset($rows[$single])) {
            echo '<p>To resend a welcome email, check portal access and match one active minister to a unique sign-in email. Review shared contacts separately.</p>';
            return;
        }
        $rows=[$single=>$rows[$single]];
        $repair=in_array($rows[$single]['mode'],['correct','correct_restore'],true);
        if ($repair) {
            $a=$state['accounts'][$single];
            echo '<h3>Review sign-in email</h3><p>Current sign-in email · '.esc_html(($a['code_email']??'')?:'None').'<br>Minister profile · '.esc_html($rows[$single]['email']).'</p>';
            echo '<p>Verify the profile address belongs to this minister. Sending replaces the sign-in email and any email-based username. Anyone with access to this mailbox can use this account.</p>';
        }
    } else {
        welcome_review_links($state,$rows);
        $rows=array_filter($rows,fn($row)=>in_array($row['mode'],['restore','never','pending'],true));
        echo '<details class="sv-welcome"><summary>Welcome emails · '.count($rows).' ready for review</summary>';
        echo '<p>Choose <strong>Select never logged in</strong> to reach invited ministers who have never signed in on this site. Restored logins awaiting activation and accounts with unknown history are separate. Open an individual account to reset a password after sign-in. Shared contacts, inactive ministers and disabled accounts without an invitation are excluded.</p>';
    }
    if ($rows) {
        form('resend_welcome');
        echo '<div data-welcome-list><p>Each selected login receives the welcome email with a new 48-hour password. This replaces the current password and signs out existing sessions. Restored logins will be enabled.</p>';
        if (!$single) echo '<button class="button" type="button" data-pick="never">Select never logged in ('.count(array_filter($rows,fn($row)=>$row['mode']==='never')).')</button> <button class="button" type="button" data-pick="restore">Select restored</button> <button class="button" type="button" data-pick="all">Select all listed</button> <button class="button" type="button" data-pick="none">Clear selection</button>';
        echo '<div class="sv-welcome-rows">';
        foreach ($rows as $key=>$row) {
            $a=$state['accounts'][$key];
            $label=['correct'=>'Update sign-in email and reset password','correct_restore'=>'Update sign-in email and enable restored login','restore'=>'Enable restored login','pending'=>'History unknown · Replace temporary password','never'=>'Never logged in · Replace temporary password','started'=>'Already signed in · Replace temporary password','reset'=>'Reset current password'][$row['mode']];
            $contacts=$row['email'].(!empty($a['code_phone'])?' · '.display_phone($a['code_phone']):'');
            echo '<label><input type="checkbox" data-welcome="'.esc_attr($row['mode']).'" value="'.(int)$key.'" '.($single?'checked':'').'> <span><strong>'.esc_html($state['people'][$row['id']]['name']).'</strong> · '.esc_html($contacts).'<br><small>'.esc_html($label).'</small></span></label>';
        }
        echo '</div><p role="status"></p></div>';
        finish($repair?'Update sign-in email and send welcome email':($single?'Resend welcome email':'Send selected welcome emails'),true);
    }
    if (!$single) echo '</details>';
}

function resend_welcome(&$state,$raw,$key,$mode) {
    require_valid(!communications_paused(),'Sending is paused. No password was changed.');
    $row=welcome_candidates($state,true)[$key]??null;
    require_valid($row && $row['mode']===$mode,'Account changed or cannot receive a welcome email. Review the sign-in contacts.');
    $old=$state['accounts'][$key];
    $password=bin2hex(random_bytes(10));
    $version=wp_generate_uuid4();
    $state['accounts'][$key]=['active'=>true,'hash'=>password_hash($password,PASSWORD_DEFAULT),
        'temporary_until'=>time()+2*DAY_IN_SECONDS,'version'=>$version]+$old;
    if (in_array($mode,['correct','correct_restore'],true)) {
        $state['accounts'][$key]['code_email']=$row['email'];
        if (is_email($old['login']) || isset($old['automatic'])) $state['accounts'][$key]['login']=$row['email'];
    }
    if (in_array($mode,['restore','correct_restore'],true)) $state['accounts'][$key]['tracking_id']=wp_generate_uuid4();
    unset($state['accounts'][$key]['restore_invite'],$state['accounts'][$key]['password_changed']);
    persist($state,$raw);
    $accepted=deliver_message($state,'welcome',$row['email'],['temporary_password'=>$password,'portal'=>volunteer_url()],people:[$row['id']]);
    if (!$accepted) {
        // Roll back only our change, never another administrator's subsequent edit.
        [$state,$latest]=read_state();
        require_valid(($state['accounts'][$key]['version']??null)===$version,'Email failed and the account changed. Review it before retrying.');
        $state['accounts'][$key]=$old;
        persist($state,$latest);
    }
    return $accepted;
}

function password_session($state) {
    $session=get_transient(session_key());
    $id=$session['id']??0;
    $a=$state['accounts'][$id]??[];
    return !empty($a['active']) && !empty($a['version']) && $a['version']===($session['version']??null)?$id:0;
}

function password_panel($required=false) {
    ob_start();
    echo $required?'<h3>Choose your own password</h3>':'<details><summary>Change password</summary>';
    if (isset($_GET['password_error'])) echo '<p role="alert">Use matching passwords of 12–72 bytes. Choose a different password.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    hidden('action','serviam_auth');
    portal_auth_fields();
    hidden('portal_token',portal_token());
    hidden('code_action','password');
    echo '<label>New password (12–72 characters)<input type="password" name="portal_password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
        <label>Confirm password<input type="password" name="repeat_password" autocomplete="new-password" required></label>
        <button>Save password</button></form>';
    if (!$required) echo '</details>';
    return ob_get_clean();
}

function replace_portal_password(&$state,$raw) {
    $id=password_session($state);
    require_valid($id && hash_equals(portal_token(),field('portal_token')),'Sign in again.');
    $password=portal_password();
    require_valid($password===wp_unslash($_POST['repeat_password']??''),'Choose a new password.');
    save_personal_password($state,$raw,$id,$password);
    return start_portal_session($id,$state['accounts'][$id]);
}

function save_personal_password(&$state,$raw,$id,$password) {
    $a=&$state['accounts'][$id];
    require_valid(strlen($password)>=12 && strlen($password)<=72 && !str_contains($password,"\0") &&
        !password_verify($password,$a['hash']),'Choose a different password of 12–72 bytes.');
    $a['hash']=password_hash($password,PASSWORD_DEFAULT);
    $a['password_changed']=time();
    unset($a['temporary_until']);
    $a['version']=wp_generate_uuid4();
    persist($state,$raw);
}
