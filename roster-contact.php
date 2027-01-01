<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

require_once __DIR__.'/roster-safety.php';

// Delegated schedule access does not authorize speaking as another person.
function roster_memberships($state,$account=null) {
    $a=$account??$GLOBALS['serviam_account']??[];
    $members=[];
    foreach ($a['holders']??$a['people']??[] as $id) {
        $p=$state['people'][$id]??[];
        if (empty($p['active'])) continue;
        foreach ($p['roles']??[] as $role) {
            if (isset($state['roles'][$role])) $members[$role][]=$id;
        }
    }
    return $members;
}

function roster_contactable($state,$id,$role) {
    $p=$state['people'][$id]??[];
    return !empty($p['active']) && in_array($role,$p['roles'],true)
        && ($state['family_types'][$id]['type']??'')!=='child' && is_email($p['email']??'');
}

function roster_openings($state,$role) {
    $choices=[];
    foreach ($state['events']??[] as $key=>$event) {
        if (!$event['live'] || !upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if ($slot['role']!==$role || !empty($slot['arrival'])) continue;
            if (empty($slot['request']) && !signup_open($state,$event,$slot)) continue;
            $choices[hash('sha256',(string)$key)]=[$key,$i,$event['date'].' '.$event['start']];
            break;
        }
    }
    uasort($choices,fn($a,$b)=>strcmp($a[2],$b[2]));
    return $choices;
}

function ministry_roster($state,$preview,$busy=[]) {
    $groups=roster_memberships($state);
    $key=session_key().'_roster_note';
    if ($notice=get_transient($key)) {
        echo '<p role="status">'.esc_html($notice).'</p>';
        delete_transient($key);
    }
    $owners=$GLOBALS['serviam_account']['holders']??$GLOBALS['serviam_account']['people']??[];
    $recentByOwner=[];
    if (!$preview) {

        echo '<details id="message-safety"'.((!$groups || isset($_GET['sv_safety']))?' open':'').'><summary>Message safety · Report or unblock</summary><p>Blocks stop private messages both ways across ministries. Reports go to parish administrators. For urgent concerns contact your parish directly.</p>';
        foreach ($owners as $owner) {
            if (empty($state['people'][$owner]['active'])) continue;
            echo '<h4>'.esc_html($state['people'][$owner]['name']).' · Recent senders and blocked ministers</h4>';
            $recent=roster_safety_list($state,$owner,null,$owners);
            $recentByOwner[$owner]=array_column($recent,'recent','id');
            if (!$recent) echo '<p>No recent messages or blocks. Use the roster below to report older messages.</p>';
            foreach ($recent as $entry) roster_safety_controls($owner,$entry);
        }
        echo '</details>';
    }
    if (!$groups) {
        echo '<p>No active ministries are linked to your login.</p>';
        return;
    }
    $selected=absint($_GET['sv_group']??0);
    if (!isset($groups[$selected])) $selected=array_key_first($groups);
    echo '<nav class="sv-pills" aria-label="My ministries">';
    foreach ($groups as $role=>$ids) {
        echo '<a href="'.sv_link(['sv_group'=>$role,'sv_to'=>false,'sv_for'=>false]).'"'.($role===$selected?' aria-current="page"':'').'>'.esc_html($state['roles'][$role]).'</a>';
    }
    echo '</nav>';
    $people=array_filter($state['people'],fn($p)=>$p['active'] && in_array($selected,$p['roles'],true));
    uasort($people,__NAMESPACE__.'\compare_ministers');
    if (!$preview) roster_prime($owners,array_keys($people));
    $senders=[];
    foreach ($groups[$selected] as $id) if (roster_contactable($state,$id,$selected)) $senders[$id]=$people[$id]['name'];
    $to=absint($_GET['sv_to']??0);
    echo '<section class="uk-card uk-card-default uk-card-body sv-roster"><h3>'.esc_html($state['roles'][$selected]).'</h3>';
    $allSenders=$senders;
    if ($to) $senders=array_filter($senders,fn($id)=>roster_allowed($id,$to),ARRAY_FILTER_USE_KEY);
    if (!$preview && $senders && !in_array($to,$groups[$selected],true) && roster_contactable($state,$to,$selected)) {
        echo '<h4>Message '.esc_html($people[$to]['name']).'</h4><p>Keep messages respectful and ministry-related. Serviam emails your name, message and a link to reply here. A family may share an inbox. Leave out private information.</p>';
        portal_form('roster_contact',array_key_first($senders));
        hidden('recipient',$to);
        hidden('ministry',$selected);
        if (count($senders)>1) {
            echo '<label>Send as ';
            dropdown('sender',$senders,array_key_first($senders));
            echo '</label>';
        }
        echo '<label>Message<textarea name="note" required maxlength="1200" rows="5"></textarea></label>';
        finish('Send email',true);
        echo '<a href="'.sv_link(['sv_to'=>false]).'">Back to roster</a>';
    } else {
        $senders=$allSenders;
        $choices=roster_openings($state,$selected);
        $token=is_string($_GET['sv_for']??null)?$_GET['sv_for']:'';
        if ($choices) {
            $title='All active ministers';
            if (isset($choices[$token])) {
                [$eventKey,$index]=$choices[$token];
                $title=event_title($state,$state['events'][$eventKey]);
                $people=array_filter($people,fn($id)=>can_cover($state,$id,$eventKey,$index,$busy),ARRAY_FILTER_USE_KEY);
            }
            echo '<details><summary>Available for · '.esc_html($title).'</summary><p><a href="'.sv_link(['sv_for'=>false,'sv_to'=>false]).'">All active ministers</a></p>';
            foreach ($choices as $choice=>[$eventKey]) {
                echo '<p><a href="'.sv_link(['sv_group'=>$selected,'sv_for'=>$choice,'sv_to'=>false]).'">'.esc_html(event_title($state,$state['events'][$eventKey])).'</a></p>';
            }
            echo '</details>';
        }
        echo '<p>'.count($people).' listed · Ask a minister directly to confirm availability.</p>';
        foreach ($people as $id=>$p) {
            echo '<div class="sv-roster-row"><span>'.esc_html($p['name']);
            if (in_array($id,$state['leaders'][$selected]??[],true)) echo ' · Captain';
            echo '</span>';
            if ($senders && !in_array($id,$groups[$selected],true) && roster_contactable($state,$id,$selected)) {
                if ($preview || array_filter(array_keys($senders),fn($from)=>roster_allowed($from,$id))) echo $preview?'<button disabled>Contact</button>':'<a href="'.sv_link(['sv_group'=>$selected,'sv_to'=>$id]).'">Contact</a>';
            }
            $showSafety=!$preview && !in_array($id,$owners,true) && roster_contactable($state,$id,$selected);
            $manage=$showSafety && absint($_GET['sv_manage_sender']??0)===$id;
            if ($showSafety && !$manage) {
                echo '<a href="'.sv_link(['sv_manage_sender'=>$id,'sv_to'=>false]).'#sv-sender-'.$id.'">Report or block '.esc_html($p['name']).'</a>';
            }
            echo '</div>';
            if ($manage) {
                echo '<div id="sv-sender-'.$id.'">';
                foreach ($groups[$selected] as $owner) {
                    roster_safety_controls($owner,[
                        'id'=>$id,'name'=>$p['name'].(count($groups[$selected])>1?' · as '.$people[$owner]['name']:''),
                        'blocked'=>(bool)get_option("sv_block_{$owner}_$id"),'recent'=>$recentByOwner[$owner][$id]??[]
                    ],true);
                }
                echo '</div>';
            }
        }
    }
    echo '</section>';
}

function send_roster_note($state) {
    $role=absint(field('ministry'));
    $from=absint(field(isset($_POST['sender'])?'sender':'person'));
    $to=absint(field('recipient'));
    $note=is_string($_POST['note']??null)?wp_unslash($_POST['note']):'';
    relay_roster_note($state,$GLOBALS['serviam_account']??[],$role,$from,$to,$note);
}

function relay_roster_note($state,$account,$role,$from,$to,$text) {
    $owners=roster_memberships($state,$account)[$role]??[];
    require_valid(empty($account['preview']) && in_array($from,$owners,true)
        && !in_array($to,$owners,true) && roster_contactable($state,$from,$role)
        && roster_contactable($state,$to,$role),'This contact is unavailable.');
    require_valid(roster_allowed($from,$to),'This contact is unavailable.');
    $note=sanitize_textarea_field($text);
    require_valid((bool)preg_match('/^.{1,1200}$/usD',$note),'Enter a message of up to 1,200 characters.');
    $plain=preg_replace('/[\p{Cf}]+/u','',$note);
    require_valid(!preg_match("/\\b(?:kill yourself|i(?:'ll| will) (?:kill|hurt) you|fuck you|send nudes|you piece of shit)\\b|(?:https?:\\/\\/.*?){4}/isu",$plain),'Use respectful language and avoid repeated links.');
    require_valid(code_limit("note:$from",10,HOUR_IN_SECONDS) && code_limit("pair:$from:$to",3,HOUR_IN_SECONDS),'Message limit reached. Try again in an hour.');
    $reply=add_query_arg(['sv_page'=>'roster','sv_group'=>$role,'sv_to'=>$from],volunteer_url());
    $name=$state['people'][$from]['name'];
    $ministry=$state['roles'][$role];
    // No contact headers, distribution copies, message archive or email login tokens.
    $safety=add_query_arg(['sv_page'=>'roster','sv_safety'=>1],volunteer_url()).'#message-safety';
    $body="$name sent you a message through $ministry.\n\n$note\n\nReply in Serviam (sign-in required)\n$reply\n\nReport or block this sender in Message safety\n$safety\n\nPlease do not reply directly to this email.";
    require_valid(send_email('roster_contact',$state['people'][$to]['email'],sanitize_text_field("Serviam · $ministry"),$body),'Email could not be sent. Try again later.');
    roster_receipt($from,$to,$role);
}
