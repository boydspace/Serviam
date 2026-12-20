<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/codes.php';
require_once __DIR__.'/contact-update.php';
function account_screen($state) {
    $accounts=$state['accounts']??[];
    if ($accounts && function_exists('wp_prime_option_caches')) {
        $keys=[];
        foreach ($accounts as $key=>$a) $keys[]=login_activity_key($key,$a);
        wp_prime_option_caches($keys);
    }
    $id=absint($_GET['account']??0);
    if (isset($_GET['account'])) echo '<section>';
    else {
    echo '<section><h2>Portal accounts</h2><p>Use Serviam logins for the minister portal. Only give access to profiles this person may manage. Family membership alone grants no access.</p>';
    echo '<p>'.(sms_enabled()?'Twilio configured for text codes.':'Text codes are off. Configure Twilio in Settings to enable them.').'</p>';
        if (current_user_can('manage_options')) profile_link_form($state);
        if (current_user_can('manage_options')) echo '<p><a class="button button-primary" href="'.esc_url(campaign_url()).'">Welcome email campaigns</a></p>';
        welcome_controls($state);
        $linked=[];
        foreach ($accounts as $a) foreach ($a['people'] as $person) $linked[$person]=true;
        $unlinked=array_diff_key($state['people'],$linked);
        $missing=count(array_filter($unlinked,fn($p)=>$p['email'] || $p['phone']));
        if (count($unlinked)>$missing) echo '<p>'.(count($unlinked)-$missing).' profiles need an email or mobile number before setup.</p>';
        echo '<p>Personal logins use the minister’s email address. Manage shared family logins in Families.</p>';
        if ($missing) {
            form('provision_accounts','Create missing Serviam accounts and send temporary passwords to eligible ministers now?');
            finish('Set up '.$missing.' missing accounts & send invitations',true);
        }
        echo '<a class="button button-primary" href="'.esc_url(add_query_arg('account',0,url('accounts'))).'">+ Create account</a>';
        echo '<p>Last sign-in includes temporary passwords and verified email or text codes. Shared logins show activity for the account as a whole. History before this update is unknown.</p>';
        $neverOnly=($_GET['activity']??'')==='never';
        $disabledOnly=($_GET['activity']??'')==='disabled';
        echo '<label id="sv-account-activity">Account activity <select data-login-filter><option value="">All accounts</option><option value="never" '.selected($neverOnly,true,false).'>Never logged in</option><option value="disabled" '.selected($disabledOnly,true,false).'>Disabled accounts</option><option value="signed">Logged in</option><option value="pending">Logged in · temporary password unchanged</option><option value="changed">Password changed by minister</option><option value="unknown">History unknown</option></select></label>';
        echo '<div style="overflow-x:auto"><table data-login-table class="widefat striped"><thead><tr><th>Username</th><th>Minister profiles</th><th>Coordinates</th><th>Status</th><th>Last sign-in</th><th>Password</th></tr></thead><tbody>';
        foreach ($accounts as $key=>$a) {
            if (!empty($a['admin_tabs']) && !current_user_can('manage_options')) continue;
            [$last,$password]=account_progress($key,$a);
            $activity=login_activity($key,$a)?'signed':($last==='Never logged in'?'never':($last==='History unknown'?'unknown':''));
            if ($activity==='signed' && isset($a['temporary_until'])) $activity.=' pending';
            if (!empty($a['password_changed'])) $activity.=' changed';
            if (empty($a['active'])) $activity='disabled';
            $rowStart='<tr '.(($disabledOnly && !empty($a['active'])) || ($neverOnly && ($last!=='Never logged in' || !$a['active']))?'hidden ':'').'data-login-status="'.esc_attr($activity).'">';
            $progress='<td>'.esc_html($last).'</td><td>'.esc_html($password).'</td>';
            if (isset($a['shared_family'])) {
                $names=array_map(fn($i)=>$state['people'][$i]['name'],$a['family_profiles']);
                echo $rowStart.'<td><a href="'.esc_url(family_access_url($a['shared_family'])).'">'.esc_html($a['code_email']).'</a></td><td>'.esc_html(implode(', ',$names)).'</td><td>—</td><td>Shared family login</td>'.$progress.'</tr>';
                continue;
            }
            $names=array_map(fn($i)=>$state['people'][$i]['name'],$a['people']);
            if (count($a['people'])===1) {
                $profile=$a['people'][0];
                $family=$state['people'][$profile]['family']??'';
                if ($family!=='') {
                    $type=$state['family_types'][$profile]['type']??'member';
                    $names[]=['member'=>'Family member','child'=>'Child account','parent'=>'Parent or guardian'][$type];
                }
            }
            $roles=array_map(fn($i)=>$state['roles'][$i],$a['roles']);
            if (!empty($a['admin_tabs'])) {
                $scoped=array_filter(array_keys(MINISTRY_SECTIONS),fn($tab)=>isset($a[$tab.'_access']));
                foreach (['Edit'=>array_diff($a['admin_tabs'],$a['view_tabs']??[],$scoped),'View only'=>array_diff($a['view_tabs']??[],$scoped)] as $level=>$keys) {
                    if ($keys) $names[]=$level.' · '.implode(', ',array_intersect_key(TABS,array_flip($keys)));
                }
                foreach ($scoped as $tab) foreach (['edit'=>MINISTRY_LEVELS[$tab],'view'=>'View only'] as $level=>$label) {
                    $labels=array_intersect_key($state['roles'],array_filter($a[$tab.'_access'],fn($value)=>$value===$level));
                    if ($labels) $names[]=TABS[$tab].' · '.$label.' · '.implode(', ',$labels);
                }
            }
            if (!empty($a['automatic'])) {
                $p=$state['people'][$a['automatic']];
                if ($p['active'] && (!$a['code_email'] || ($p['phone'] && !$a['code_phone']))) $names[]='Review shared or missing contacts';
                if ($a['active'] && !$a['code_email'] && !sms_enabled()) $names[]='SMS unavailable';
            }
            echo $rowStart.'<td><a href="'.esc_url(add_query_arg('account',$key,url('accounts'))).'">'.esc_html($a['login']).'</a></td><td>'.esc_html(implode(', ',$names)).'</td><td>'.esc_html(implode(', ',$roles)).'</td><td>'.($a['active']?'Enabled':'Disabled').'</td>'.$progress.'</tr>';
        }
        echo '</tbody></table></div></section>';
        return;
    }
    $a=$accounts[$id]??[];
    $person=absint($_GET['profile']??0);
    if (!$id && isset($state['people'][$person],management_tabs($state,true)['people'])) {
        $p=$state['people'][$person];
        $a=['people'=>[$person],'login'=>$p['email']?:'minister-'.$person,'code_email'=>$p['email'],'code_phone'=>$p['phone']];
    }
    if (!empty($a['admin_tabs']) && !current_user_can('manage_options')) {
        echo '<p>Only a WordPress administrator can change this login.</p></section>';
        return;
    }
    if (isset($a['shared_family'])) {
        echo '<a href="'.esc_url(family_access_url($a['shared_family'])).'">Manage family access</a></section>';
        return;
    }
    $profiles=$a['people']??[];
    $primary=count($profiles)===1?$profiles[0]:0;
    $title=$state['people'][$primary]['name']??$a['login']??'New account';
    if ($a) {
        [$last,$password]=account_progress($id,$a);
        echo '<p>Last sign-in · '.esc_html($last).' &nbsp; | &nbsp; '.esc_html($password).'</p>';
        welcome_controls($state,$id);
    }
    echo '<div class="sv-account"><a href="'.esc_url(url('accounts')).'">← All accounts</a>';
    if ($primary && isset(management_tabs($state,true)['people'])) echo ' · <a href="'.esc_url(add_query_arg('edit',$primary,url('people'))).'">Edit minister & family access</a>';
    echo '<div class="sa-title"><h2>'.esc_html($title).'</h2><span data-status></span></div>';
    form('account');
    hidden('id',$id);
    echo '<div class="sa-nav" hidden>';
    foreach (['signin'=>'Sign-in','profiles'=>'Linked profiles','permissions'=>'Permissions'] as $key=>$label) {
        echo '<button type="button" data-page="'.$key.'">'.$label.' <small></small></button>';
    }
    echo '</div><div data-panel="signin"><div class="sa-grid">';
    input('Username','login',$a['login']??'','text',true);
    echo '<label class="sa-enabled"><input type="checkbox" name="enabled" '.checked($a['active']??true,true,false).'> Enable portal access</label>';
    if ($primary) echo '<span hidden data-personal-login></span>';
    input('Sign-in email','code_email',$a['code_email']??'','email',true);
    input('Mobile number','code_phone',$a['code_phone']??'','tel');
    echo '</div><p>Use contact details that belong to this account holder.'.(sms_enabled()?'':' Text sign-in is off.').'</p>';
    echo '<details><summary>'.(empty($a['hash'])?'Set a password':'Change or remove password').'</summary><label>New password <input type="password" autocomplete="new-password" minlength="12" maxlength="72" name="portal_password"></label><p>Use 12–72 characters or leave blank to keep the current password.</p>';
    if (!empty($a['hash'])) echo '<label><input type="checkbox" name="clear_password"> Remove password and use sign-in codes</label>';
    echo '</details></div>';
    $names=[];
    foreach ($state['people'] as $i=>$p) $names[$i]=$p['name'];
    sort_minister_options($names,$state['people']);
    echo '<div data-panel="profiles" data-account-members><h3>Whose schedule can this account manage?</h3>';
    echo '<p>Choose one profile for a personal login. Office staff can leave this empty.</p>';
    echo '<div class="sa-chips" data-linked></div>';
    echo '<label>Find a minister<input type="search" autocomplete="off" placeholder="Search by name"></label>';
    checks('Minister profiles','people',$names,$profiles);
    echo '<p data-empty hidden>No matching ministers.</p>';
    if ($primary && ($family=$state['people'][$primary]['family']??'')!=='' && isset(management_tabs($state,true)['families'])) {
        echo '<p><a href="'.esc_url(family_access_url($family)).'">Manage family access for '.esc_html($state['people'][$primary]['name']).'</a></p>';
    }
    echo '</div><div data-panel="permissions">';
    if (current_user_can('manage_options')) {
        echo '<h3>Parish administration</h3><p>Leave all sections at No access for a regular minister. Choose By ministry to limit a section to specific ministries.</p>';
        echo '<fieldset class="sv-permissions"><legend class="screen-reader-text">Administrative sections</legend>';
        foreach (TABS as $key=>$label) {
            $level=!in_array($key,$a['admin_tabs']??[],true)?'none':(in_array($key,$a['view_tabs']??[],true)?'view':'edit');
            $options=['none'=>'No access','view'=>'View only','edit'=>'Edit'];
            if (isset(MINISTRY_SECTIONS[$key])) {
                $options['ministry']='By ministry';
                if (isset($a[$key.'_access'])) $level='ministry';
            }
            echo '<label>'.esc_html($label);
            dropdown('access_level['.$key.']',$options,$level);
            echo '</label>';
        }
        echo '</fieldset><div data-scope-table><h3>Ministry permissions</h3><p>These choices override older leader and coordinator permissions for each column.</p><div class="sa-scroll"><table><thead><tr><th>Ministry</th>';
        foreach (MINISTRY_SECTIONS as $tab=>$help) echo '<th data-scope="'.$tab.'">'.esc_html(TABS[$tab]).'</th>';
        echo '</tr></thead><tbody>';
        foreach ($state['roles'] as $role=>$label) {
            echo '<tr><th scope="row">'.esc_html($label).'</th>';
            foreach (MINISTRY_SECTIONS as $tab=>$help) {
                echo '<td data-scope="'.$tab.'"><label><span class="screen-reader-text">'.esc_html($label.' '.TABS[$tab]).'</span>';
                dropdown($tab.'_access['.$role.']',['none'=>'No access','view'=>'View only','edit'=>MINISTRY_LEVELS[$tab]],$a[$tab.'_access'][$role]??'none');
                echo '</label></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></div><details><summary>What do these permissions allow?</summary>';
        foreach (MINISTRY_SECTIONS as $tab=>$help) echo '<p><b>'.esc_html(TABS[$tab]).'</b> · '.esc_html($help).'</p>';
        echo '<p>Parish-wide Edit includes exports where available. Accounts can reset ordinary logins. Families can grant household access.</p></details>';
    }
    echo '<details data-coordinators><summary>Draft scheduling · coordinators</summary>';
    checks('Assign volunteers to drafts','roles',$state['roles'],$a['roles']??[]);
    echo '</details><details data-leaders><summary>Ministry leader access</summary>';
    foreach ($state['leaders']??[] as $role=>$ids) foreach ($ids as $person) {
        if (empty($state['people'][$person]['active'])) continue;
        echo '<fieldset data-leader="'.(int)$person.'"><legend>'.esc_html($state['roles'][$role].' · '.$state['people'][$person]['name']).'</legend>';
        foreach (['schedule'=>'Manage schedules','email'=>'Email ministers','members'=>'Manage ministers'] as $key=>$label) {
            $on=$primary===$person && !empty($a['leader_access'][$role][$key]);
            echo '<label><input type="checkbox" name="leader_access['.(int)$person.']['.(int)$role.']['.$key.']" '.checked($on,true,false).'> '.$label.'</label>';
        }
        echo '</fieldset>';
    }
    echo '</details></div><div class="sa-footer"><button class="button button-primary">Save account</button><a href="'.esc_url(url('accounts')).'">Cancel</a><small>Saving signs this account out on all devices.</small></div></form></div></section>';
}

function portal_password() {
    $value=$_POST['portal_password']??'';
    return is_string($value)?wp_unslash($value):'';
}
function save_account(&$state) {
    $accounts=$state['accounts']??[];
    $id=selection($accounts);
    require_valid(!isset($accounts[$id]['shared_family']),'Manage shared logins under Families.');
    $login=strtolower(field('login'));
    require_valid(preg_match('/^[a-z0-9._@+-]{3,80}$/D',$login),'Use 3–80 letters, numbers or . _ @ + - for the username.');
    $active=isset($_POST['enabled']);
    $people=array_values(array_intersect(array_keys($state['people']),(array)($_POST['people']??[])));
    $roles=array_values(array_intersect(array_keys($state['roles']),(array)($_POST['roles']??[])));
    $admin_tabs=array_values(array_intersect(array_keys(TABS),(array)($_POST['admin_tabs']??[])));
    $view_tabs=[];
    $scopes=[];
    if (isset($_POST['access_level'])) {
        $admin_tabs=[];
        foreach (TABS as $key=>$label) {
            $level=$_POST['access_level'][$key]??'none';
            if (isset(MINISTRY_SECTIONS[$key]) && $level==='ministry') {
                $scope=[];
                foreach ($state['roles'] as $role=>$label) {
                    $grant=$_POST[$key.'_access'][$role]??'none';
                    require_valid(in_array($grant,['none','view','edit'],true),'Choose a valid ministry permission.');
                    if ($grant!=='none') $scope[$role]=$grant;
                }
                require_valid($scope,'Choose at least one ministry for '.TABS[$key].'.');
                $scopes[$key.'_access']=$scope;
                $level='view';
            }
            require_valid(in_array($level,['none','view','edit'],true),'Choose a valid access level.');
            if ($level!=='none') $admin_tabs[]=$key;
            if ($level==='view') $view_tabs[]=$key;
        }
    }
    require_valid(current_user_can('manage_options') || (!$admin_tabs && empty($accounts[$id]['admin_tabs'])),'Only WordPress administrators can manage Serviam administrators.');
    require_valid(!$admin_tabs || !$people || (count($people)===1 && !empty($state['people'][$people[0]]['active'])),'Use a personal login with one active minister or no profile for administration.');
    require_valid(!$active || $people || $roles || $admin_tabs,'Select a minister profile, coordinator ministry or administrative section, or disable the account.');
    $profileEmail=count($people)===1?strtolower(trim($state['people'][$people[0]]['email'])):'';
    $code_email=isset($_POST['code_email'])?strtolower(field('code_email',false)):($profileEmail?:($accounts[$id]['code_email']??''));
    $code_phone=checked_phone(field('code_phone',false));
    $personal=count($people)===1 && $id && $accounts[$id]['people']===$people;
    if ($personal && $code_email!==($accounts[$id]['code_email']??'')) {
        $person=$people[0];
        require_valid(restore_login_key($state,$person)===$id,'Review shared logins and minister permissions before changing this email.');
        $code_email=validated_contact($state,$id,$person,'email',$code_email);
    }
    require_valid(is_email($code_email),'Enter a valid sign-in email.');
    if (count($people)===1) {
        if (!$personal || $code_email===($accounts[$id]['code_email']??'')) {
            require_valid($profileEmail===$code_email,'Use the minister profile email for this login. Review the profile before linking it.');
        }
        if (is_email($login)) $login=$code_email;
    }
    foreach ($accounts as $key=>$other) {
        if ($key===$id) continue;
        require_valid($other['login']!==$login,'Username already in use.');
        require_valid(!$code_email || ($other['code_email']??'')!==$code_email,'This sign-in email belongs to another account.');
        require_valid(!$code_phone || ($other['code_phone']??'')!==$code_phone,'This sign-in number belongs to another account.');
    }
    $password=portal_password();
    $hash=isset($_POST['clear_password'])?'':($accounts[$id]['hash']??'');
    if ($password!=='') {
        require_valid(strlen($password)>=12 && strlen($password)<=72 && !str_contains($password,"\0"),'Use a password of 12 to 72 bytes.');
        $hash=password_hash($password,PASSWORD_DEFAULT);
    }
    require_valid($hash || !$active || $code_email || ($code_phone && sms_enabled()),'Provide a sign-in email, a mobile number with Twilio configured, or a password.');
    $version=wp_generate_uuid4();
    $leader_access=[];
    foreach ((array)($_POST['leader_access']??[]) as $person=>$grants) {
        require_valid($people===[$person] && !empty($state['people'][$person]['active']),'Link only the selected leader’s minister profile to this account.');
        foreach ((array)$grants as $role=>$flags) {
            require_valid(in_array($person,$state['leaders'][$role]??[],true),'Designate this minister as a leader in Ministries first.');
            foreach (['schedule','email','members'] as $key) if (!empty($flags[$key])) $leader_access[$role][$key]=true;
        }
    }
    $key=$id?:$state['next']++;
    if ($personal && $code_email!==($accounts[$id]['code_email']??'')) {
        $profile=&$state['people'][$people[0]];
        record_contact_change($profile,'email',$profile['email'],$code_email,'administrator',$accounts[$id]['code_email']??'');
        $profile['email']=$code_email;
        unset($profile);
    }
    $state['accounts'][$key]=compact('login','active','people','roles','hash','version','code_email','code_phone','leader_access','admin_tabs','view_tabs');
    $state['accounts'][$key]+=$scopes;
    if (!$id || $people!==$accounts[$id]['people']) $state['accounts'][$key]['tracking_id']=wp_generate_uuid4();
    else {
        if (isset($accounts[$id]['tracking_id'])) $state['accounts'][$key]['tracking_id']=$accounts[$id]['tracking_id'];
        if ($password==='' && $hash && isset($accounts[$id]['password_changed'])) $state['accounts'][$key]['password_changed']=$accounts[$id]['password_changed'];
    }
    if ($id && $people===$accounts[$id]['people'] && isset($accounts[$id]['family_profiles'])) {
        $state['accounts'][$id]+=array_intersect_key($accounts[$id],['family_profiles'=>true,'access_family'=>true]);
    }
    if ($id && $password==='' && $hash && isset($accounts[$id]['temporary_until'])) $state['accounts'][$id]['temporary_until']=$accounts[$id]['temporary_until'];
    if ($personal && !$active && !empty($accounts[$id]['restore_invite'])) $state['accounts'][$id]['restore_invite']=true;
    if ($personal && $code_email!==($accounts[$id]['code_email']??'') && isset($state['accounts'][$id]['temporary_until'])) {
        $state['accounts'][$id]['temporary_until']=time();
    }
    return 'Portal account saved.';
}

function linked_profile($state) {
    if (!current_user_can('manage_options')) return 0;
    $id=$state['wp_profiles'][get_current_user_id()]??0;
    return !empty($state['people'][$id]['active'])?$id:0;
}

function profile_link_form($state) {
    $options=[];
    foreach ($state['people'] as $id=>$person) {
        if ($person['active']) $options[$id]=$person['name'].($person['email']?' · '.$person['email']:'');
    }
    sort_minister_options($options,$state['people']);
    echo '<h3>My minister profile</h3><p>Connect your WordPress login ('.esc_html(wp_get_current_user()->user_login).') to your own assignments. This changes only your portal view.</p>';
    form('link_my_profile');
    dropdown('my_profile',[0=>'No link · administrator preview']+$options,linked_profile($state));
    finish('Save my profile link',true);
    if (linked_profile($state)) echo '<p><a href="'.esc_url(volunteer_url()).'">Open my schedule</a></p>';
}

function link_my_profile(&$state) {
    require_valid(current_user_can('manage_options'),'WordPress administrator access required.');
    $id=absint(field('my_profile'));
    require_valid(!$id || !empty($state['people'][$id]['active']),'Choose an active minister.');
    if ($id) $state['wp_profiles'][get_current_user_id()]=$id;
    else unset($state['wp_profiles'][get_current_user_id()]);
    return $id?'Minister profile connected.':'Profile disconnected.';
}

function personal_session($state) {
    $person=linked_profile($state);
    if (!$person) return get_transient(session_key());
    foreach ($state['accounts']??[] as $id=>$account) {
        if ($account['active'] && $account['people']===[$person] && !isset($account['shared_family'])) {
            return ['id'=>$id,'version'=>$account['version']];
        }
    }
    return [];
}

function session_cookie() {
    return 'serviam_'.get_current_blog_id();
}
function session_key() {
    $cookie=$_COOKIE[session_cookie()]??'';
    return 'serviam_session_'.hash('sha256',is_string($cookie)?$cookie:'');
}
function portal_token() {
    if (current_user_can('manage_options')) return wp_create_nonce('serviam_personal_'.session_key());
    return hash_hmac('sha256',session_key(),wp_salt('nonce'));
}
function portal_account($state) {
    $GLOBALS['serviam_account']=null;
    $person=linked_profile($state);
    if (!$person && empty($_COOKIE[session_cookie()])) return false;
    $session=personal_session($state);
    if ($person && !$session) {
        $a=['people'=>[$person],'roles'=>[],'active'=>true];
        $GLOBALS['serviam_account']=$a+['children'=>parent_children($state,$a)];
        return true;
    }
    if (!empty($session['reset_only'])) return false;
    $a=$state['accounts'][$session['id']??0]??null;
    if (empty($a['active']) || empty($a['version']) || $a['version']!==($session['version']??null)) return false;
    $GLOBALS['serviam_account']=array_diff_key($a,['hash'=>1,'version'=>1]);
    $GLOBALS['serviam_account']['children']=parent_children($state,$a);
    return true;
}
add_action('template_redirect',function(){
    if (!empty($_COOKIE[session_cookie()]) && !headers_sent()) nocache_headers();
});
function start_portal_session($id,$a,$resetOnly=false) {
    $secret=bin2hex(random_bytes(32));
    $_COOKIE[session_cookie()]=$secret;
    if (!set_transient(session_key(),['id'=>$id,'version'=>$a['version'],'reset_only'=>$resetOnly],$resetOnly?10*MINUTE_IN_SECONDS:8*HOUR_IN_SECONDS)) return false;
    update_option(login_activity_key($id,$a),time(),false);
    return $secret;
}
function portal_signin($state,$login,$password) {
    $limit='serviam_limit_'.hash('sha256',$_SERVER['REMOTE_ADDR']??'');
    $tries=(int)get_transient($limit);
    if ($tries>=12 || strlen($password)>72 || str_contains($password,"\0")) return false;
    $login=strtolower(trim($login));
    $phone=normalized_phone($login);
    $matches=array_filter($state['accounts']??[],fn($a)=>$a['active'] && $login!=='' &&
        ($a['login']===$login || ($a['code_email']??'')===$login || ($phone && ($a['code_phone']??'')===$phone)));
    if (count($matches)===1) {
        $id=array_key_first($matches);
        $a=$matches[$id];
        if (($a['temporary_until']??PHP_INT_MAX)>time() && password_verify($password,$a['hash'])) {
            return start_portal_session($id,$a,isset($a['temporary_until']));
        }
    }
    set_transient($limit,$tries+1,10*MINUTE_IN_SECONDS);
    return false;
}
function portal_auth_fields() {
    renewal_auth_field();
    if (($_GET['sv_page']??'')==='substitutes') hidden('sv_return','substitutes');
    elseif (($_GET['sv_preferences']??'')==='1') hidden('sv_return','preferences');
}

function login_panel($logout=false) {
    ob_start();
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    hidden('action','serviam_auth');
    portal_auth_fields();
    if ($logout) {
        hidden('logout',1);
        hidden('portal_token',portal_token());
        echo '<button>Sign out of Serviam</button>';
    } else {
        echo '<h2>Minister sign in</h2>';
        if (communications_paused()) echo '<p role="status">Email and text codes are temporarily paused. Use your password or contact the parish office.</p>';
        if (isset($_GET['signin_failed'])) echo '<p role="alert">Sign-in failed. Check your details or try again later.</p>';
        if (!communications_paused()) code_panel();
        input('Email, phone or username','login','','text',true);
        echo '<label>Password <input type="password" name="portal_password" autocomplete="current-password" required></label><button>Sign in</button></form>';
        if (communications_paused()) return ob_get_clean();
        echo '<details'.(isset($_GET['reset_password'])?' open':'').'><summary>Forgot your password?</summary><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_auth');
        portal_auth_fields();
        hidden('code_action','send');
        hidden('reset_password',1);
        echo '<p>Verify your contact with a six-digit code, then choose a new password.</p>';
        input(sms_enabled()?'Sign-in email or mobile number':'Sign-in email','contact','',sms_enabled()?'text':'email',true);
        echo '<button>Send reset code</button></form></details>';
        return ob_get_clean();
    }
    echo '</form>';
    return ob_get_clean();
}
foreach (['admin_post_serviam_auth','admin_post_nopriv_serviam_auth'] as $hook) add_action($hook,function(){
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $site=wp_parse_url(home_url());
    $expected=$site['scheme'].'://'.$site['host'].(isset($site['port'])?':'.$site['port']:'');
    if ($_SERVER['REQUEST_METHOD']!=='POST' || $origin!==$expected) wp_die('Please sign in from the parish website.');
    $url=remove_query_arg(['code_sent','signin_failed','roster_saved','password_error'],wp_get_referer()?:home_url('/'));
    if (!isset($_POST['logout']) && ($target=renewal_hint($_POST))) $url=renewal_link($target);
    elseif (!isset($_POST['logout']) && ($_POST['sv_return']??'')==='substitutes') $url=substitutes_url();
    elseif (!isset($_POST['logout']) && ($_POST['sv_return']??'')==='preferences') $url=preferences_url();
    $challenge=session_cookie().'_challenge';
    $options=['path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax'];
    $mode=field('code_action',false);
    $url=remove_query_arg(['reset_password','password_saved'],$url);
    if (isset($_POST['reset_password'])) $url=add_query_arg('reset_password',1,$url);
    if ($mode==='send') {
        $token=request_code(read_state()[0],field('contact',false));
        // Preserve a working code if the resend was throttled.
        if (get_transient(code_key($token)) || empty($_COOKIE[$challenge])) {
            if (is_string($_COOKIE[$challenge]??null)) delete_transient(code_key($_COOKIE[$challenge]));
            setcookie($challenge,$token,$options+['expires'=>time()+600]);
        }
        wp_safe_redirect(add_query_arg('code_sent',1,$url));
        exit;
    }
    $old=session_key();
    if (in_array($mode,['contact_send','contact_confirm','contact_cancel'],true)) {
        [$state,$raw]=read_state();
        try {
            $secret=change_contact($state,$raw,$mode);
            if ($secret) set_transient('sv_notice_'.session_key(),'Contact and sign-in details updated.',120);
        } catch (\InvalidArgumentException $ex) {
            if (contact_owner($state)) set_transient('sv_notice_'.session_key(),$ex->getMessage(),120);
            $secret=null;
        }
        if ($secret===null) {
            wp_safe_redirect($url);
            exit;
        }
    } elseif ($mode==='password') {
        [$state,$raw]=read_state();
        try { $secret=replace_portal_password($state,$raw); $url=add_query_arg('password_saved',1,$url); }
        catch (\InvalidArgumentException $ex) {
            wp_safe_redirect(add_query_arg('password_error',1,$url));
            exit;
        }
    } elseif (isset($_POST['logout'])) {
        if (!hash_equals(portal_token(),field('portal_token'))) wp_die('Reload the portal.');
        $secret='';
    } elseif ($mode==='check') {
        $secret=redeem_code(read_state()[0],$_COOKIE[$challenge]??'',field('code',false),isset($_POST['reset_password']));
        if (!$secret) $url=add_query_arg('code_sent',1,$url);
    } else {
        $secret=portal_signin(read_state()[0],field('login',false),portal_password());
    }
    if ($secret===false) $url=add_query_arg('signin_failed',1,$url);
    else {
        if (is_string($_COOKIE[$challenge]??null)) delete_transient(code_key($_COOKIE[$challenge]));
        setcookie($challenge,'',$options+['expires'=>1]);
        delete_transient($old);
        setcookie(session_cookie(),$secret,['expires'=>$secret?time()+8*HOUR_IN_SECONDS:1,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
        if ($secret && !current_user_can('manage_options')) {
            $state=read_state()[0];
            $session=get_transient(session_key());
            if (empty($state['accounts'][$session['id']??0]['people']) && management_tabs($state)) $url=manager_url();
        }
    }
    wp_safe_redirect($url);
    exit;
});
