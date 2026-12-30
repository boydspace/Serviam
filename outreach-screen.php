<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function coverage_status($record) {
    if (!empty($record['failed'])) echo '<p role="alert">Email failed for '.count($record['failed']).' addresses. Serviam will retry only those still eligible on the next hourly check. Please confirm coverage.</p>';
    elseif (!empty($record['no_recipients'])) echo '<p role="alert">No eligible destinations. Check ministry contacts. Serviam will check again hourly.</p>';
    elseif (!empty($record['pending'])) echo '<p>Email pending</p>';
    elseif (!empty($record['followed'])) echo '<p>Follow-up accepted by WordPress</p>';
}

function outreach_screen($state) {
    $url=add_query_arg('template','outreach',url('messages'));
    $selected=sanitize_key($_GET['opening']??'');
    $events=array_filter($state['events'],fn($e)=>$e['live'] && upcoming($e));
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $open=$requests=[];
    foreach ($events as $key=>$e) {
        foreach ($e['slots'] as $i=>$slot) {
            if (!empty($slot['arrival'])) continue;
            $role=$slot['role'];
            if (!$slot['who']) {
                $token=hash('sha256',$key.'|'.$role);
                $open[$token]??=['key'=>$key,'role'=>$role,'index'=>$i,'count'=>0];
                $open[$token]['count']++;
            } elseif (!empty($slot['request'])) $requests[]=[$key,$i];
        }
    }
    echo '<section><h2>Sign-ups &amp; substitutes</h2><p>Qualified ministers can volunteer for published openings without an invitation, even outside their usual service preferences. To send invitations, choose multiple services or one opening below. Blocked dates and conflicting assignments are excluded. Volunteers use their Serviam accounts to claim a position.</p>';
    echo '<a href="'.esc_url(volunteer_url()).'" target="_blank" rel="noopener">Open volunteer portal ↗</a> · <a href="'.esc_url(add_query_arg('template','invite',url('messages'))).'">Edit email templates</a></section>';
    if (!$selected) gap_settings_screen($state);
    if (!$selected) digest_reminder_screen($state);
    if (!$selected && ($open || $requests)) volunteer_digest_screen($state);
    if (isset($open[$selected])) {
        ['key'=>$key,'role'=>$role,'index'=>$i,'count'=>$count]=$open[$selected];
        $event=$events[$key];
        [$busy]=workload($state);
        $recipients=coverage_recipients($state,$key,$i,$busy);
        $entry=message_catalog($state)['invite'];
        $draft=message_template($state,'invite');
        $values=message_values($state,['name'=>'Maria Rivera','first_name'=>'Maria','last_name'=>'Rivera'],$event,$role)+['portal'=>volunteer_url()];
        $data=['values'=>$values+example_values($state,'invite'),'subject'=>$entry[2],'body'=>$entry[3],'sms'=>false];
        echo '<section class="msg-edit" data-message="'.esc_attr(wp_json_encode($data)).'"><h2>'.esc_html($state['roles'][$role].' · '.event_title($state,$event)).'</h2>';
        echo '<p>'.(int)$count.' open · '.count($recipients).' eligible destinations. Sending opens these positions in the portal. Edits apply to this email only. Text subscribers receive the separate invitation text.</p>';
        if ($recipients) echo '<details><summary>Review recipients</summary><p>'.esc_html(implode(', ',array_map(fn($id)=>$state['people'][$id]['name'],$recipients))).'</p></details>';
        form('invite_ministry','Open sign-ups and notify '.count($recipients).' eligible addresses now?');
        hidden('event',$key);
        hidden('role',$role);
        hidden('template','invite');
        message_editor_fields($draft,$entry[4],false,'Open sign-ups & send invitation',false);
        echo '<a href="'.esc_url($url).'">Return to openings</a></section>';
        return;
    }
    if ($selected) echo '<p>This opening is no longer available.</p>';
    echo '<section><h2>Substitute requests · '.count($requests).'</h2><p>When a minister requests a substitute, Serviam immediately emails eligible ministers. A withdrawal, accepted offer or reassignment stops further requests.</p>';
    foreach ($requests as [$key,$i]) {
        $event=$events[$key];
        $slot=$event['slots'][$i];
        echo '<article><b>'.esc_html($state['roles'][$slot['role']].' · '.$state['people'][$slot['who']]['name']).'</b><div>'.esc_html(event_title($state,$event)).'</div>';
        if (empty($slot['outreach']['started'])) {
            [$busy]=workload($state);
            $count=count(coverage_recipients($state,$key,$i,$busy));
            echo '<p>Awaiting review · No emails scheduled for this request.</p>';
            form('start_sub','Email '.$count.' eligible addresses and start follow-ups for this request?');
            hidden('event',$key);
            hidden('slot',$i);
            finish('Email eligible substitutes ('.$count.')');
        } else coverage_status($slot['outreach']);
        echo '</article>';
    }
    echo '</section><section><h2>Follow-up timing</h2>';
    form('coverage_settings');
    echo '<label>Send one follow-up if a substitute or volunteer is still needed';
    dropdown('coverage_hours',[0=>'Off',2=>'2 hours before',6=>'6 hours before',12=>'12 hours before',24=>'1 day before',48=>'2 days before',72=>'3 days before',168=>'1 week before'],coverage_delay($state));
    echo '</label><p>Publishing an open rotation turn emails eligible ministers automatically. This timing applies to rotation openings, substitute requests and invitations. Serviam checks hourly and waits at least one hour after the first email. Off disables follow-ups only.</p>';
    finish('Save follow-up timing',true);
    echo '</section><section><h2>Invite volunteers · '.count($open).'</h2><p>Choose a ministry with openings in a published service. You can review the recipients and customize the email before sending.</p>';
    if (!$open) echo '<p>No upcoming published services have open positions.</p>';
    foreach ($open as $token=>$row) {
        $key=$row['key'];
        $role=$row['role'];
        $event=$events[$key];
        $invite=$event['invites'][$role]??[];
        echo '<article><b>'.esc_html($state['roles'][$role]).' · '.(int)$row['count'].' open</b><div>'.esc_html(event_title($state,$event)).'</div>';
        if ($invite) coverage_status($invite);
        elseif (!empty($event['signup'])) echo '<p>Annual volunteer sign-up is already open.</p>';
        if (!$invite) foreach ($event['slots'] as $position) {
            if ($position['role']===$role && !$position['who'] && !empty($position['rotation_notice'])) coverage_status($position['rotation_notice']);
        }
        echo '<a class="button" href="'.esc_url(add_query_arg('opening',$token,$url)).'">'.($invite?'Review &amp; resend':'Prepare invitation').'</a>';
        if ($invite) {
            form('close_signup','Stop this invitation and its follow-up? Existing assignments and annual signup settings will stay in place.');
            hidden('event',$key);
            hidden('role',$role);
            finish(!empty($event['signup'])?'Stop invitation follow-up':'Close sign-up');
        }
        echo '</article>';
    }
    echo '</section>';
}
