<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function leader_mail_screen($state) {
    echo '<section><h2>Ministry leader notifications</h2><p>Choose what each leader receives at their minister email address. <a href="'.esc_url(url('roles')).'">Manage leaders in Ministries</a>.</p>
        <p><b>Message copies</b> sends one email per recipient for ministry group messages, reminders (including texts), invitations and assignment updates. Personalized lists are limited to this ministry. Parish-wide broadcasts, tests and sign-in codes are excluded.</p>
        <p><b>Schedule activity</b> includes draft assignments, publication, sign-ups, swaps, substitute requests and availability or preference changes. Both options start off.</p>';
    form('leader_mail');
    $count=0;
    foreach ($state['roles'] as $role=>$label) {
        if (empty($state['leaders'][$role])) continue;
        echo '<h3>'.esc_html($label).'</h3>';
        foreach ($state['leaders'][$role] as $id) {
            $p=$state['people'][$id];
            $enabled=$p['active'] && is_email($p['email']);
            echo '<article><strong>'.esc_html($p['name']).'</strong> · '.esc_html($p['email']).'<div class="line">';
            if (!$enabled) echo 'An active minister with a valid email is required.';
            else {
                $count++;
                foreach (['copies'=>'Message copies','activity'=>'Schedule activity'] as $kind=>$title) {
                    echo '<label><input type="checkbox" name="leader_mail['.(int)$role.']['.(int)$id.']['.$kind.']" value="1" '.checked(!empty($state['leader_mail'][$role][$id][$kind]),true,false).'> '.$title.'</label>';
                }
            }
            echo '</div></article>';
        }
    }
    if ($count) finish('Save leader notifications',true);
    else echo '<p>Assign an active leader with an email address in Ministries to get started.</p></form>';
    echo '</section>';
}

function save_leader_mail(&$state) {
    $state['leader_mail']=[];
    foreach ($state['leaders']??[] as $role=>$ids) foreach ($ids as $id) {
        $p=$state['people'][$id];
        if (!$p['active'] || !is_email($p['email'])) continue;
        foreach (['copies','activity'] as $kind) {
            if (!empty($_POST['leader_mail'][$role][$id][$kind])) $state['leader_mail'][$role][$id][$kind]=true;
        }
    }
    return 'Leader notifications saved.';
}

function leader_addresses($state,$role,$kind) {
    $addresses=[];
    foreach ($state['leader_mail'][$role]??[] as $id=>$settings) {
        if (empty($settings[$kind]) || !in_array($id,$state['leaders'][$role]??[],true)) continue;
        $p=$state['people'][$id]??[];
        if (!empty($p['active']) && is_email($p['email'])) $addresses[]=strtolower($p['email']);
    }
    return array_unique($addresses);
}

function leader_copy($state,$role,$id,$to,$values,$template,$people,$busy) {
    $addresses=leader_addresses($state,$role,'copies');
    if (!$addresses) return;
    $admin=get_option(ADMIN_MAIL_OPTION,[]);
    $exclude=[strtolower($to)];
    if (!empty($admin['copies'])) $exclude[]=strtolower(administrator_address($admin));
    $addresses=array_diff($addresses,$exclude);
    if (!$addresses) return;
    $values=recipient_values($state,$people,$template['subject']."\n".$template['body'],$role)+$values;
    $values['portal']=volunteer_url();
    $html=str_contains($template['body'],POSITIONS_TOKEN);
    $positions=$html?position_list_html($state,$people,$busy,$role):null;
    [$subject,$body]=render_message($state,$id,$values,$template,$positions);
    $title='['.$state['roles'][$role].'] '.($subject??'Text reminder').' · '.$values['name'];
    foreach ($addresses as $address) send_email('leader_copy',$address,sanitize_text_field($title),$body,$html?['Content-Type: text/html; charset=UTF-8']:[]);
}

function leader_activity($before,$state,$op) {
    if (empty($state['leader_mail'])) return;
    $titles=['preferences'=>'Availability or preferences updated','signup'=>'Volunteer signed up','staff'=>'Assignment updated',
        'request'=>'Substitute requested','withdraw'=>'Request withdrawn','cover'=>'Substitute found','exchange'=>'Swap update',
        'publish'=>'Schedule published','draft'=>'Schedule reopened','cancel'=>'Service canceled','create_plan'=>'Draft created'];
    foreach ($state['leader_mail'] as $role=>$_) {
        $addresses=leader_addresses($state,$role,'activity');
        if (!$addresses) continue;
        $lines=[];
        if ($op==='preferences') {
            foreach ($state['people'] as $id=>$p) {
                if (!in_array($role,$p['roles'],true)) continue;
                $old=$before['people'][$id];
                if (($old['away']??[])!==($p['away']??[]) || ($old['away_rules']??[])!==($p['away_rules']??[])) $lines[]=$p['name'].' updated unavailable dates.';
                if (($old['preferences']['by_role'][$role]??[])!==($p['preferences']['by_role'][$role]??[])) $lines[]=$p['name'].' updated service preferences.';
            }
        } else foreach ($state['events']+$before['events'] as $key=>$event) {
            $old=$before['events'][$key]??null;
            $current=$state['events'][$key]??null;
            if ($old===$current) continue;
            foreach ($event['slots'] as $i=>$slot) {
                if ($slot['role']!==$role) continue;
                $previous=$old['slots'][$i]??null;
                if ($current && $previous===$slot && $old['live']===$current['live']) continue;
                $name=$state['people'][$slot['who']]['name']??'Open';
                if ($previous && $previous['role']===$role && $previous['who']!==$slot['who'])
                    $name=($state['people'][$previous['who']]['name']??'Open').' → '.$name;
                $lines[]=event_title($state,$event).' · '.$name;
            }
        }
        if (!$lines) continue;
        $title='['.$state['roles'][$role].'] '.($titles[$op]??'Assignments updated');
        foreach ($addresses as $address) send_email('leader_activity',$address,sanitize_text_field($title),implode("\n",$lines));
    }
}
