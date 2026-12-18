<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const ADMIN_MAIL_OPTION='serviam_administrator_mail';

function administrator_mail_screen() {
    $config=get_option(ADMIN_MAIL_OPTION,[]);
    $choices=[0=>'Choose an administrator'];
    foreach (get_users(['role'=>'administrator','orderby'=>'display_name']) as $user) {
        if (user_can($user,'manage_options')) $choices[$user->ID]=$user->display_name.' · '.$user->user_email;
    }
    echo '<section><h2>Administrator notifications</h2><p>Choose a WordPress administrator to receive private notifications by email. These settings stay on this site.</p>';
    echo '<p>Confirmed email and mobile changes always go to the selected administrator, or the WordPress administration email if no valid administrator is selected. These notices include the previous and new contact details.</p>';
    form('admin_mail');
    echo '<label>Deliver to';
    dropdown('administrator',$choices,$config['administrator']??0);
    echo '</label>';
    foreach (['copies'=>'Email me a copy of every outgoing Serviam email and text',
              'activity'=>'Email me when someone changes their schedule, availability or service preferences in the portal'] as $key=>$label) {
        echo '<label><input type="checkbox" name="'.$key.'" value="1" '.checked(!empty($config[$key]),true,false).'> '.esc_html($label).'</label>';
    }
    echo '<p>Copies include personalized content and one email per recipient, including tests. Sign-in notices omit the code. Activity includes sign-ups, substitute requests, withdrawals, coverage, swaps and coordinator edits. Selecting both may produce multiple emails for one change.</p>';
    finish('Save administrator notifications',true);
    echo '</section>';
}

function administrator_address($config) {
    $user=get_userdata((int)($config['administrator']??0));
    if (!$user || !in_array('administrator',$user->roles,true) || !user_can($user,'manage_options')) return '';
    return is_email($user->user_email)?:'';
}

function save_administrator_mail() {
    $config=['administrator'=>absint(field('administrator',false)),'copies'=>!empty($_POST['copies']),'activity'=>!empty($_POST['activity'])];
    if ($config['copies'] || $config['activity']) require_valid(administrator_address($config),'Choose a current administrator with a valid email address.');
    update_option(ADMIN_MAIL_OPTION,$config,false);
    return 'Administrator notifications saved.';
}

function notify_contact_change($state,$person,$field,$previous,$oldLogin) {
    $address=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
    if (!$address) return false;
    $phone=$field==='phone';
    $format=static fn($value)=>$value===''?'Not set':($phone?display_phone($value):$value);
    $before=$format($previous);
    if ($oldLogin!==$previous) $before.=' (profile), '.$format($oldLogin).' (sign-in)';
    [$subject,$body]=render_message($state,'contact_changed',[
        'name'=>$person['name'],'contact_type'=>$phone?'mobile number':'email address',
        'previous_contact'=>$before,'new_contact'=>$format($person[$field])
    ]);
    return send_email('contact_changed',$address,$subject,$body);
}

function administrator_copy($id,$to,$subject,$body,$html) {
    $config=get_option(ADMIN_MAIL_OPTION,[]);
    if (empty($config['copies']) || !($address=administrator_address($config))) return;
    if ($subject!==null && strcasecmp($address,$to)===0) return;
    $channel=$subject===null?'Text':'Email';
    if ($id==='welcome') {
        $subject='Account invitation';
        $body='A welcome email was sent. The temporary password is private.';
        $html=false;
    } elseif (in_array($id,['login_email','login_sms','contact_email','contact_sms'],true)) {
        $subject=str_starts_with($id,'contact_')?'Contact verification':'Sign-in notice';
        $body=str_starts_with($id,'contact_')?'A contact verification code was sent. The code is private.':'A sign-in code was sent. The code is private.';
        $html=false;
    }
    $title='[Serviam copy] '.$channel.' to '.$to.($subject!==null?' · '.$subject:'');
    send_email('administrator_copy',$address,sanitize_text_field($title),$body,$html?['Content-Type: text/html; charset=UTF-8']:[]);
}

function administrator_activity($before,$state,$op) {
    $config=get_option(ADMIN_MAIL_OPTION,[]);
    if (empty($config['activity']) || !($address=administrator_address($config))) return;
    $titles=['preferences'=>'Availability or preferences updated','signup'=>'Volunteer signed up','staff'=>'Assignment updated','create_plan'=>'Leader created draft','publish'=>'Leader published schedule',
        'request'=>'Substitute requested','withdraw'=>'Substitute request withdrawn','cover'=>'Substitute found','exchange'=>'Swap offered'];
    if (!isset($titles[$op])) return;
    $title=$titles[$op];
    $lines=[];
    foreach ($state['people'] as $id=>$person) {
        $old=$before['people'][$id];
        if ($old===$person) continue;
        $lines[]=$person['name'];
        foreach (['Added'=>[$person,$old],'Removed'=>[$old,$person]] as $label=>[$a,$b]) {
            $dates=array_diff($a['away']??[],$b['away']??[]);
            if ($dates) $lines[]=$label.' unavailable dates: '.implode(', ',$dates);
        }
        if (($old['preferences']??[])!==($person['preferences']??[])) $lines[]='Service preferences changed.';
        if (($old['away_rules']??[])!==($person['away_rules']??[])) $lines[]='Recurring unavailability changed.';
    }
    foreach ($state['events'] as $key=>$event) {
        if (($before['events'][$key]??null)===$event) continue;
        foreach ($event['slots'] as $i=>$slot) {
            $old=$before['events'][$key]['slots'][$i]??['who'=>0];
            if ($old===$slot && $op!=='publish') continue;
            $name=$state['people'][$old['who']]['name']??'Open';
            if ($old['who']!==$slot['who']) {
                $name.=' → '.($state['people'][$slot['who']]['name']??'Open');
                if ($op==='exchange') $title='Swap completed';
            }
            $lines[]=event_title($state,$event).' · '.$state['roles'][$slot['role']].' · '.$name;
        }
    }
    if ($lines) send_email('administrator_activity',$address,'[Serviam] '.$title,implode("\n",$lines));
}
