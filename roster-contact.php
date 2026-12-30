<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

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
    $senders=[];
    foreach ($groups[$selected] as $id) if (roster_contactable($state,$id,$selected)) $senders[$id]=$people[$id]['name'];
    $to=absint($_GET['sv_to']??0);
    echo '<section class="uk-card uk-card-default uk-card-body sv-roster"><h3>'.esc_html($state['roles'][$selected]).'</h3>';
    if (!$preview && $senders && !in_array($to,$groups[$selected],true) && roster_contactable($state,$to,$selected)) {
        echo '<h4>Message '.esc_html($people[$to]['name']).'</h4><p>Serviam emails your name, message and a link to reply here. A family may share an inbox. Leave out private information.</p>';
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
                echo $preview?'<button disabled>Contact</button>':'<a href="'.sv_link(['sv_group'=>$selected,'sv_to'=>$id]).'">Contact</a>';
            }
            echo '</div>';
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
    $note=sanitize_textarea_field($text);
    require_valid((bool)preg_match('/^.{1,1200}$/usD',$note),'Enter a message of up to 1,200 characters.');
    require_valid(code_limit("note:$from",10,HOUR_IN_SECONDS) && code_limit("pair:$from:$to",3,HOUR_IN_SECONDS),'Message limit reached. Try again in an hour.');
    $reply=add_query_arg(['sv_page'=>'roster','sv_group'=>$role,'sv_to'=>$from],volunteer_url());
    $name=$state['people'][$from]['name'];
    $ministry=$state['roles'][$role];
    // No contact headers, distribution copies, message archive or email login tokens.
    $body="$name sent you a message through $ministry.\n\n$note\n\nReply in Serviam (sign-in required)\n$reply\n\nPlease do not reply directly to this email.";
    require_valid(send_email('roster_contact',$state['people'][$to]['email'],sanitize_text_field("Serviam · $ministry"),$body),'Email could not be sent. Try again later.');
}
