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
    $custom=!empty($config['custom_email']);
    $can_route=current_user_can('manage_options');
    if ($can_route || $custom) $choices['custom']='Custom email address';
    echo '<section><h2>Administrator notifications</h2><p>Choose one recipient for private notifications. These settings stay on this site.</p>';
    echo '<p>Mobile support and feedback messages go to this inbox or, if no valid recipient is selected, the WordPress administration email. Reply by email to reach the minister’s sign-in address.</p>';
    echo '<p>Use a trusted inbox. Everyone with access can see private notices, including previous and new contact details when a minister changes their email or mobile number.</p>';
    form('admin_mail');
    echo '<label>Deliver to';
    dropdown('administrator',$choices,$custom?'custom':($config['administrator']??0));
    echo '</label>';
    if ($can_route) {
        echo '<label>Custom email address<input type="email" name="custom_email" value="'.esc_attr($config['custom_email']??'').'"></label>';
        echo '<p>Choose Custom email address above and enter one address, including a shared mailbox or distribution list. No WordPress account is needed. Selecting an administrator clears the custom address.</p>';
    } elseif ($custom) {
        echo '<p>Only a WordPress administrator can change the custom recipient.</p>';
    }
    echo '<label><input type="checkbox" name="substitutes" value="1" '.checked($config['substitutes']??true,true,false).'> Email me about substitute requests, withdrawals, replacements and swaps</label>';
    echo '<p>Substitute alerts include tablet replacements and corrections. Without a valid recipient, substitute and contact change alerts go to the WordPress administration email.</p>';
    foreach (['copies'=>'Email me a copy of every outgoing Serviam email and text',
              'activity'=>'Email me when someone changes their schedule, availability or service preferences in the portal'] as $key=>$label) {
        echo '<label><input type="checkbox" name="'.$key.'" value="1" '.checked(!empty($config[$key]),true,false).'> '.esc_html($label).'</label>';
    }
    echo '<p>General activity includes sign-ups and coordinator edits. Substitute alerts are controlled separately. Copies include one email per recipient and may generate additional emails. Sign-in notices omit the code.</p>';
    finish('Save administrator notifications',true);
    echo '</section>';
}

function administrator_address($config) {
    if (!empty($config['custom_email'])) return is_email($config['custom_email'])?:'';
    $user=get_userdata((int)($config['administrator']??0));
    if (!$user || !in_array('administrator',$user->roles,true) || !user_can($user,'manage_options')) return '';
    return is_email($user->user_email)?:'';
}

function save_administrator_mail() {
    $config=['administrator'=>absint(field('administrator',false)),'copies'=>!empty($_POST['copies']),'activity'=>!empty($_POST['activity'])];
    $config['substitutes']=!empty($_POST['substitutes']);
    $previous=get_option(ADMIN_MAIL_OPTION,[]);
    if (field('administrator',false)==='custom') {
        $config['administrator']=0;
        if (current_user_can('manage_options')) {
            $email=$_POST['custom_email']??'';
            $config['custom_email']=is_string($email)?trim(wp_unslash($email)):'';
        } else {
            $config['custom_email']=$previous['custom_email']??'';
        }
        require_valid(administrator_address($config),'Enter one valid custom email address.');
    } elseif (!empty($previous['custom_email'])) {
        require_valid(current_user_can('manage_options'),'Only a WordPress administrator can change the custom recipient.');
    } else {
        require_valid(empty($_POST['custom_email']),'Choose Custom email address under Deliver to before saving.');
    }
    if ($config['copies'] || $config['activity']) require_valid(administrator_address($config),'Choose an administrator or a valid custom email address.');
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

function substitute_activity($before,$state,$op,$config) {
    $titles=['request'=>'Substitute requested','withdraw'=>'Substitute request withdrawn',
        'cover'=>'Substitute accepted','exchange'=>'Swap offered','staff'=>'Replacement assigned',
        'arrival'=>'Replacement checked in','undo_arrival'=>'Replacement check-in reversed'];
    if (!isset($titles[$op])) return false;
    $title=$titles[$op];
    $lines=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || ($before['events'][$key]??null)===$event) continue;
        foreach ($event['slots'] as $i=>$slot) {
            $old=$before['events'][$key]['slots'][$i]??null;
            if (!$old || $old===$slot || !$old['who']) continue;
            $name=$state['people'][$old['who']]['name']??'Unknown minister';
            if ($old['who']!==$slot['who']) {
                if (!$slot['who'] && empty($old['request'])) continue;
                if (!$slot['who']) $title='Substitute request closed · position open';
                elseif ($op==='exchange') $title='Swap completed';
                elseif ($op==='arrival' && !empty($old['arrival'])) $title='Replacement check-in corrected';
                $name.=' → '.($state['people'][$slot['who']]['name']??'Open position');
            } elseif ($op==='exchange' && !empty($slot['offer'])) {
                [$other,$index]=$slot['offer'];
                $target=$state['events'][$other]??null;
                if ($target) $name.=' offered to swap with '.($state['people'][$target['slots'][$index]['who']]['name']??'another minister').' · '.event_title($state,$target);
            } elseif (empty($old['request'])!==empty($slot['request'])) {
                $title=!empty($slot['request'])?'Substitute requested':'Substitute request withdrawn';
            } else continue;
            $lines[]=event_title($state,$event).' · '.$state['roles'][$slot['role']]."\n".$name;
        }
    }
    if (!$lines) return false;
    // Handle the event here even when muted so general activity cannot send a duplicate.
    if ($config['substitutes']??true) {
        $address=administrator_address($config) ?: is_email(get_option('admin_email'));
        if ($address) send_email('substitute_activity',$address,'[Serviam] '.$title,$title."\n\n".implode("\n\n",$lines));
    }
    return true;
}

function administrator_activity($before,$state,$op) {
    $config=get_option(ADMIN_MAIL_OPTION,[]);
    if (substitute_activity($before,$state,$op,$config)) return;
    if (empty($config['activity']) || !($address=administrator_address($config))) return;
    $titles=['preferences'=>'Availability or preferences updated','signup'=>'Volunteer signed up','staff'=>'Assignment updated','create_plan'=>'Leader created draft','publish'=>'Leader published schedule'];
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
            }
            $lines[]=event_title($state,$event).' · '.$state['roles'][$slot['role']].' · '.$name;
        }
    }
    if ($lines) send_email('administrator_activity',$address,'[Serviam] '.$title,implode("\n",$lines));
}
