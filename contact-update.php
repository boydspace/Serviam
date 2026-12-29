<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function contact_owner($state) {
    $session=get_transient(session_key());
    $key=password_session($state);
    $a=$state['accounts'][$key]??[];
    if (!$key || !empty($session['reset_only']) || current_user_can('manage_options')) return 0;
    return personal_contact_key($state,$key);
}

function personal_contact_key($state,$key) {
    $a=$state['accounts'][$key]??[];
    if (isset($a['shared_family']) || count($a['people']??[])!==1) return 0;
    $id=$a['people'][0];
    if (empty($state['people'][$id]['active'])) return 0;
    foreach ($state['accounts'] as $other=>$row) {
        if ($other!==$key && in_array($id,$row['holders']??$row['people']??[],true)) return 0;
    }
    return $key;
}

function contact_panel($state) {
    if (communications_paused()) return '<p>Contact changes are unavailable while verification messages are paused.</p>';
    $key=contact_owner($state);
    if (!$key) return '<p>Please contact your parish administrator to update contact details for this login.</p>';
    $a=$state['accounts'][$key];
    $p=$state['people'][$a['people'][0]];
    $pending=get_transient('sv_change_'.session_key());
    $notice=get_transient('sv_notice_'.session_key());
    delete_transient('sv_notice_'.session_key());
    ob_start();
    echo '<section class="uk-card uk-card-default uk-card-body"><h3>Contact details</h3>';
    if ($notice) echo '<p role="status">'.esc_html($notice).'</p>';
    echo '<p>Each change updates your minister profile and sign-in details. Your password stays the same. Other devices will need to sign in again.</p>';
    $start=static function($mode) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_auth');
        hidden('portal_token',portal_token());
        hidden('code_action',$mode);
    };
    if ($pending) {
        echo '<p>Confirm your new '.esc_html($pending['field'].' ('.$pending['value'].')').'. Enter the code sent to '.esc_html($pending['to']).' within 10 minutes.</p>';
        $start('contact_confirm');
        echo '<label>Verification code<input name="verification" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" required></label><button>Confirm change</button></form>';
        $start('contact_cancel');
        echo '<button>Cancel change</button></form>';
    } else {
        foreach (['email'=>'Email address','phone'=>'Mobile number'] as $field=>$label) {
            $email=$field==='email';
            $start('contact_send');
            hidden('contact_field',$field);
            echo '<label>'.$label.'<input name="new_contact" type="'.($email?'email':'tel').'" value="'.esc_attr($email?$p['email']:display_phone($p['phone']??'')).'" required></label>';
            echo '<p>Verification goes to '.($email?'your new email address':(sms_enabled()?'your new number by text':'your current sign-in email')).'.</p>';
            echo '<button>Verify new '.$field.'</button></form>';
        }
    }
    echo '</section>';
    return ob_get_clean();
}

function validated_contact($state,$key,$id,$field,$value) {
    $a=$state['accounts'][$key];
    $p=$state['people'][$id];
    require_valid(in_array($field,['email','phone'],true));
    $email=$field==='email';
    $value=$email?strtolower($value):checked_phone($value);
    require_valid($value && (!$email || (is_email($value) && strlen($value)<=80 && preg_match('/^[a-z0-9._@+-]+$/D',$value))),'Enter a valid contact.');
    $channel='code_'.$field;
    require_valid($value!==($a[$channel]??'') || $value!==$p[$field],'Enter a different '.$field.'.');
    $conflict='This contact is already in use. Ask the parish administrator about shared contacts.';
    foreach ($state['people'] as $i=>$person) {
        if ($i!==$id) require_valid(($email?strtolower(trim($person['email'])):normalized_phone($person['phone']??''))!==$value,$conflict);
    }
    foreach ($state['accounts'] as $i=>$other) {
        if ($i!==$key) require_valid(($other[$channel]??'')!==$value && ($email?strtolower($other['login']):normalized_phone($other['login']))!==$value,$conflict);
    }
    return $value;
}

function apply_contact(&$state,$key,$id,$field,$value,$source) {
    $a=&$state['accounts'][$key];
    $p=&$state['people'][$id];
    $email=$field==='email';
    $channel='code_'.$field;
    if ($email && (is_email($a['login']) || isset($a['automatic']))) $a['login']=$value;
    if (!$email && normalized_phone($a['login'])) $a['login']=$value;
    $oldLogin=$a[$channel]??'';
    record_contact_change($p,$field,$p[$field],$value,$source,$oldLogin);
    $p[$field]=$a[$channel]=$value;
    $a['version']=wp_generate_uuid4();
    if (!$email) {
        $previous=$p['sms_opt_in']??'';
        unset($p['sms_opt_in']);
        clear_notice_number($p,'phone_change');
        record_sms_choice($p,$previous,'phone_change');
    }
    return $oldLogin;
}

function restore_login_key($state,$id) {
    $tabs=management_tabs($state,true);
    if (!isset($tabs['people'],$tabs['accounts'])) return 0;
    $key=0;
    foreach ($state['accounts']??[] as $i=>$a) {
        if (!in_array($id,$a['holders']??$a['people']??[],true)) continue;
        if ($key || isset($a['shared_family']) || $a['people']!==[$id] ||
            (!empty($a['admin_tabs']) && !current_user_can('manage_options'))) return 0;
        $key=$i;
    }
    return $key;
}

function restore_contact(&$state,$id,$index) {
    $key=restore_login_key($state,$id);
    require_valid($key && ctype_digit($index),'A single personal login and account editing access are required.');
    $entry=$state['people'][$id]['contact_history'][$index]??null;
    require_valid(!empty($entry['before']),'Choose a previous email address or phone number.');
    $field=$entry['field'];
    $value=validated_contact($state,$key,$id,$field,$entry['before']);
    apply_contact($state,$key,$id,$field,$value,'restore');
}

function change_contact(&$state,$raw,$mode) {
    $key=contact_owner($state);
    require_valid($key && hash_equals(portal_token(),field('portal_token')),'Please sign in again with a personal account.');
    $slot='sv_change_'.session_key();
    if ($mode==='contact_cancel') { delete_transient($slot); return null; }
    $confirm=$mode==='contact_confirm';
    verified_contact_change($state,$raw,$key,$slot,$confirm?'':field('contact_field'),
        $confirm?'':field('new_contact'),$confirm?field('verification',false):null);
    return $confirm?start_portal_session($key,$state['accounts'][$key]):null;
}

function verified_contact_change(&$state,$raw,$key,$slot,$field,$value,$verification) {
    require_valid(personal_contact_key($state,$key));
    $a=&$state['accounts'][$key];
    $id=$a['people'][0];
    $p=&$state['people'][$id];
    $confirm=$verification!==null;
    if ($confirm) {
        $record=get_transient($slot);
        require_valid($record && $record['until']>time() && $record['version']===$a['version'],'Code expired. Request another code.');
        if (!hash_equals($record['digest'],hash_hmac('sha256',$slot.$verification,wp_salt('auth')))) {
            if (--$record['tries']<=0) delete_transient($slot);
            else set_transient($slot,$record,600);
            throw new \InvalidArgumentException('Incorrect code. Try again or request another code.');
        }
        require_valid(delete_transient($slot),'Request another code.');
        $field=$record['field'];
        $value=$record['value'];
        require_valid($p[$field]===$record['old'],'Your profile changed. Try again.');
    }
    $value=validated_contact($state,$key,$id,$field,$value);
    $email=$field==='email';
    if (!$confirm) {
        $sms=!$email && sms_enabled();
        $to=$email || $sms?$value:($a['code_email']??'');
        require_valid($to,'Add a sign-in email first.');
        require_valid(code_limit('change:'.$key,5,HOUR_IN_SECONDS) && code_limit('wait:change:'.$field.':'.$to,1,60) && code_limit('count:'.$to,5,HOUR_IN_SECONDS),'Please wait before requesting another code.');
        $code=sprintf('%06d',random_int(0,999999));
        $record=compact('field','value','to')+['version'=>$a['version'],'old'=>$p[$field],'until'=>time()+600,'tries'=>5,
            'digest'=>hash_hmac('sha256',$slot.$code,wp_salt('auth'))];
        require_valid(set_transient($slot,$record,600),'Please try again.');
        if (!deliver_message($state,$sms?'contact_sms':'contact_email',$to,['code'=>$code])) {
            delete_transient($slot);
            throw new \InvalidArgumentException('Unable to send a code. Check the contact and try again.');
        }
        return $sms?'sms':'email';
    }
    if (!$email && sms_enabled() && $record['to']!==$value) throw new \InvalidArgumentException('Request another code.');
    $oldLogin=apply_contact($state,$key,$id,$field,$value,'minister');
    persist($state,$raw);
    notify_contact_change($state,$p,$field,$record['old'],$oldLogin);
    return 'saved';
}
