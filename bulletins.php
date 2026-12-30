<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function bulletin_status($item,$today) {
    if ($item['status']!=='published') return $item['status']==='draft'?'Draft':'Archived';
    if ($item['start']>$today) return 'Scheduled';
    return $item['end']!=='' && $item['end']<$today?'Expired':'Live';
}

function bulletin_list($state,$liveOnly=false) {
    $items=$state['bulletins']??[];
    $today=current_time('Y-m-d');
    if ($liveOnly) $items=array_filter($items,fn($item)=>bulletin_status($item,$today)==='Live');
    uasort($items,fn($a,$b)=>[$b['pinned'],$b['start'],$b['updated']]<=>[$a['pinned'],$a['start'],$a['updated']]);
    return $items;
}

function bulletin_audience($state) {
    $addresses=[];
    foreach ($state['people'] as $p) {
        if (!$p['active'] || !wants_notice($p,'groups')) continue;
        foreach (notice_targets($state,$p,'groups') as $address) $addresses[$address]=true;
    }
    return array_keys($addresses);
}

function bulletin_url($id=0) {
    return add_query_arg(['template'=>'bulletins','bulletin'=>$id?:false],url('messages'));
}

function bulletin_change(&$state) {
    $id=absint(field('bulletin'));
    $action=field('bulletin_action');
    $old=$state['bulletins'][$id]??null;
    require_valid(!$id || $old,'Announcement no longer exists.');
    if ($action==='archive') {
        require_valid($old);
        $state['bulletins'][$id]['status']='archived';
        return 'Announcement archived.';
    }
    if ($action==='email') {
        require_valid($old && bulletin_status($old,current_time('Y-m-d'))==='Live','Only live announcements can be emailed.');
        require_valid(!communications_paused() && bulletin_audience($state) && isset($_POST['confirm_email']),'Confirm the email audience and check that sending is enabled.');
        // Claim this send in the revision-checked save before contacting WordPress mail.
        $state['bulletins'][$id]['emailed']=time();
        $state['bulletins'][$id]['batch']=wp_generate_uuid4();
        return 'Announcement email processed.';
    }
    require_valid($action==='save');
    $title=field('headline');
    $body=sanitize_textarea_field(wp_unslash((string)($_POST['bulletin_body']??'')));
    $start=field('starts');
    $end=field('expires',false);
    $status=field('visibility');
    $pinned=isset($_POST['pin']);
    $updated=time();
    require_valid(in_array($status,['draft','published'],true) && $body!=='' && strlen($title)<=240 && strlen($body)<=12000,'Enter a title and message within the length limits.');
    day($start);
    if ($end!=='') {
        day($end);
        require_valid($end>=$start,'The last day must be on or after the first day.');
    }
    if (!$id) $id=$state['next']++;
    $item=compact('title','body','start','end','status','pinned','updated');
    if (isset($old['emailed'])) $item['emailed']=$old['emailed'];
    $state['bulletins'][$id]=$item;
    return 'Announcement saved · '.bulletin_status($item,current_time('Y-m-d')).'. No email sent.';
}

function bulletin_email($state,$id) {
    if (isset($_POST['include_announcement_push'])) push_bulletin($state,$id);
    $item=$state['bulletins'][$id];
    $addresses=bulletin_audience($state);
    $body=$item['body']."\n\n".volunteer_url();
    $accepted=0;
    foreach ($addresses as $address) {
        $sms=!str_contains($address,'@');
        $message=$sms?(($state['parish_name']??'')?:'Serviam').': '.$item['title']."\n".$body.' Reply STOP to opt out.':$body;
        if ($sms?send_text($address,$message,$error,'parish_announcement'):send_email('parish_announcement',$address,$item['title'],$body)) {
            $accepted++;
            administrator_copy('announcement',$address,$sms?null:$item['title'],$message,false);
        }
    }
    return $accepted.' of '.count($addresses).' messages accepted. See the delivery log for details.';
}

function bulletin_copy($item) {
    $period=day($item['start'])->format('M j, Y');
    if ($item['end']!=='') $period.=' – '.day($item['end'])->format('M j, Y');
    echo '<small>'.($item['pinned']?'Pinned · ':'').esc_html($period).'</small><h3>'.esc_html($item['title']).'</h3>';
    echo '<div style="white-space:pre-wrap;overflow-wrap:anywhere">'.wp_kses(make_clickable(esc_html($item['body'])),['a'=>['href'=>true,'rel'=>true]],['http','https','mailto']).'</div>';
}

function portal_bulletins($state,$home=false) {
    $items=bulletin_list($state,true);
    if (!$items) {
        if (!$home) echo '<p>No current parish announcements.</p>';
        return;
    }
    if ($home) echo '<h3>Parish announcements</h3>';
    foreach ($home?array_slice($items,0,2):$items as $item) {
        echo '<article class="uk-card uk-card-default uk-card-body" style="margin:12px 0;overflow-wrap:anywhere;border-left:4px solid '.($item['pinned']?'#b77012':'#4841a7').'">';
        if ($home && strlen($item['body'])>320) $item['body']=wp_html_excerpt($item['body'],240,'…');
        bulletin_copy($item);
        echo '</article>';
    }
    if ($home) echo '<p><a href="'.sv_link(['sv_page'=>'announcements']).'">Read all announcements ('.count($items).')</a></p>';
}

function bulletin_screen($state) {
    $id=absint($_GET['bulletin']??0);
    $item=$state['bulletins'][$id]??null;
    $today=current_time('Y-m-d');
    $audience=count(bulletin_audience($state));
    echo '<section><h2>'.($item?'Edit announcement':'New parish announcement').'</h2>';
    echo '<p>All signed-in ministers can read published notices. Dates use '.esc_html(wp_timezone_string()).'. Sending messages is a separate action after publication.</p>';
    form('bulletin');
    hidden('bulletin',$item?$id:0);
    hidden('bulletin_action','save');
    input('Title','headline',$item['title']??'','text',true);
    echo '<label>Message<textarea name="bulletin_body" rows="5" required style="display:block;width:100%">'.esc_textarea($item['body']??'').'</textarea></label><p>Use plain text. Website addresses become links in the portal.</p><div class="line">';
    input('First day','starts',$item['start']??$today,'date',true);
    input('Last day (optional)','expires',$item['end']??'','date');
    echo '<label>Visibility';
    dropdown('visibility',['draft'=>'Draft · administrators only','published'=>'Publish on first day'],$item['status']??'draft');
    echo '</label></div><label><input type="checkbox" name="pin" '.checked(!empty($item['pinned']),true,false).'> Pin above other announcements</label>';
    finish('Save announcement',true);
    if ($item) echo '<a href="'.esc_url(bulletin_url()).'">Cancel edit</a>';
    echo '</section><section><h2>Parish announcements</h2>';
    $items=bulletin_list($state);
    if (!$items) echo '<p>No announcements yet. Save a draft to preview it here.</p>';
    foreach ($items as $key=>$row) {
        $status=bulletin_status($row,$today);
        echo '<article style="padding:18px 0;border-top:1px solid #dce1ef;overflow-wrap:anywhere"><strong>'.esc_html($status).'</strong> · ';
        bulletin_copy($row);
        echo '<div class="line"><a class="button" href="'.esc_url(bulletin_url($key)).'">'.($status==='Archived'?'Reopen as draft':'Edit').'</a>';
        if ($status!=='Archived') {
            form('bulletin','Archive this notice and hide it from the portal?');
            hidden('bulletin',$key);
            hidden('bulletin_action','archive');
            finish('Archive');
        }
        echo '</div>';
        if (!empty($row['emailed'])) echo '<p>Last email attempt · '.esc_html(wp_date('M j, Y g:i a',$row['emailed'])).'</p>';
        if ($status==='Live') {
            if (communications_paused()) echo '<p>Email is paused.</p>';
            elseif (!$audience) echo '<p>No eligible destinations.</p>';
            else {
                form('bulletin','Send this announcement to '.$audience.' addresses now?');
                hidden('bulletin',$key);
                hidden('bulletin_action','email');
                echo '<label><input type="checkbox" name="confirm_email" required> Send the saved message and portal link to '.$audience.' unique destinations by email or text according to group preferences.</label>';
                if (mobile_epoch()) echo '<label><input type="checkbox" name="include_announcement_push"> Also send a mobile alert to ministers who enabled parish announcement alerts and group messages.</label>';
                finish(empty($row['emailed'])?'Send announcement':'Resend announcement');
            }
        }
        echo '</article>';
    }
    echo '</section>';
}
