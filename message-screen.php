<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function messages_screen($state) {
    $catalog=message_catalog($state);
    $id=sanitize_key($_GET['template']??'');
    $compose=$id==='compose';
    if ($compose) $id='announcement';
    if (!isset($catalog[$id])) $id=array_key_first($catalog);
    $url=url('messages');
    $links=[
        'templates'=>['Email & text templates',$url],
        'compose'=>['Write group email',add_query_arg('template','compose',$url)],
        'outreach'=>['Sign-ups & substitutes',add_query_arg('template','outreach',$url)],
        'administrator'=>['Administrator notifications',add_query_arg('template','administrator',$url)],
        'leaders'=>['Ministry leader notifications',add_query_arg('template','leaders',$url)],
    ];
    if (management_allowed($state,'bulletin')) $links['bulletins']=['Parish announcements',bulletin_url()];
    if (management_allowed($state,'availability_campaign')) $links['availability_campaigns']=['Availability campaigns',availability_campaign_url()];
    if (current_user_can('manage_options')) {
        $links['broadcasts']=['Push notifications',add_query_arg('template','broadcasts',$url)];
        $links['designer']=['Email Template Designer',add_query_arg('template','designer',$url)];
        $links['welcome_campaign']=['Welcome email campaigns',campaign_url()];
        $links['delivery']=['Delivery log',add_query_arg('template','delivery',$url)];
    }
    $page=sanitize_key($_GET['template']??'');
    if (!isset($links[$page])) $page='templates';
    secondary_navigation('Messages',$links,$page);
    $shortcuts=[];
    if (isset(management_tabs($state,true)['settings'])) $shortcuts['Reminder timing']=url('settings').'#reminders';
    if (current_user_can('manage_options')) {
        $shortcuts['Twilio']=url('settings').'#twilio';
        $shortcuts['Communication settings']=url('settings').'#communications';
    }
    page_shortcuts('Related settings',$shortcuts);
    switch ($page) {
        case 'broadcasts': broadcast_screen($state); return;
        case 'designer': email_designer_screen($state); return;
        case 'bulletins': bulletin_screen($state); return;
        case 'availability_campaigns': ac_screen($state); return;
        case 'welcome_campaign': campaign_screen($state); return;
        case 'delivery': delivery_screen($state); return;
        case 'leaders': leader_mail_screen($state); return;
        case 'administrator': administrator_mail_screen(); return;
        case 'outreach': outreach_screen($state); return;
    }
    echo '<div class="msg-layout"><section class="msg-menu" aria-label="Message templates">';
    $group='';
    foreach ($catalog as $key=>[$category,$title,$subject]) {
        if ($group!==$category) {
            $group=$category;
            echo '<h3>'.esc_html($category).'</h3>';
        }
        echo '<a '.(!$compose && $id===$key?'aria-current="page"':'').' href="'.esc_url(add_query_arg('template',$key,$url)).'"><span>'.esc_html($title).'</span><small>'.($subject===null?'Text':'Email').'</small></a>';
    }
    echo '</section>';
    [$category,$title,$subject,$body,$fields]=$catalog[$id];
    $template=message_template($state,$id);
    $sms=$subject===null;
    $data=['values'=>example_values($state,$id),'subject'=>$subject,'body'=>$body,'sms'=>$sms];
    echo '<section class="msg-edit" data-message="'.esc_attr(wp_json_encode($data)).'"><h2>'.($compose?'Write group email':esc_html($title).' · '.($sms?'Text':'Email')).'</h2>';
    if ($compose) echo '<p>Each minister’s group preferences determine delivery by email, text or both. Shared destinations receive one message. Long texts may incur additional charges. Edits here apply only to this send.</p>';
    elseif ($id==='announcement') echo '<p>Save a starting message for future group emails. Use Write group email to choose recipients and send.</p>';
    elseif (in_array('code',$fields,true)) echo '<p>Keep <code>[code]</code> in the body. Codes expire after 10 minutes. Tests use a fictional code.</p>';
    elseif ($id==='gap_filled') echo '<p>Keep [filled_list] in the body. Enable follow-ups under Open position alerts.</p>';
    elseif ($id==='gap_alert') echo '<p>Keep [coverage_list] in the body. Set the timing for leaders and the administrator in Sign-ups &amp; substitutes.</p>';
    elseif ($id==='digest_reminder') echo '<p>Keep [open_positions] once in the body. Schedule these emails in Sign-ups &amp; substitutes.</p>';
    elseif ($id==='volunteer_digest') echo '<p>Keep [open_positions] once in the body. Choose recipients and send from Sign-ups &amp; substitutes.</p>';
    elseif ($id==='welcome') echo '<p>Keep [temporary_password] and [portal] in the message body. The password expires in 48 hours. Tests use a fictional password.</p>';
    elseif (in_array('portal',$fields,true)) echo '<p>Include the portal link or the available positions list so volunteers can respond. Manage openings and follow-up timing in Sign-ups &amp; substitutes.</p>';
    elseif ($category==='Reminders') {
        $days=(int)substr($id,strrpos($id,'_')+1);
        $rule=reminder_schedule($state)[$days];
        echo '<p>For published assignments. '.($sms?(!empty($state['reminders']) && !empty($state['sms_reminders']) && empty($rule['email_only']) && sms_enabled()?'Only ministers who opted in receive texts.':'Text reminders are currently off for this day. Check Settings.'):'Ministers can choose email, text, both or off.').'</p>';
    } elseif ($category==='Minister requests') echo '<p>Sent to the requesting ministry leader after the decision is saved. '.($id==='member_denied'?'Keep [denial_reason] in the body. It is blank when no reason is provided.':'[approval_detail] explains whether a new or existing profile was used.').'</p>';
    elseif ($category==='Portal changes') echo '<p>Sent when a published assignment changes through the minister portal.</p>';
    elseif ($category==='Text notifications') echo '<p>Sent only to ministers who opt in to this category.</p>';
    else echo '<p>Sent when an administrator tests the Twilio connection in Settings.</p>';
    form($compose?'email':'save_message',$compose?'Send to the selected group using their email and text preferences?':'');
    hidden('template',$id);
    if ($compose) {
        echo '<label>Recipients';
        dropdown('role',[0=>'All ministries']+$state['roles']);
        echo '</label>';
    }
    message_editor_fields($template,$fields,$sms,$compose?(!empty($state['sms_notifications'])?'Send group message':'Send group email'):'Save template',!$compose);
    echo '</section></div>';
}

function message_editor_fields($template,$fields,$sms,$submit,$restore) {
    if (!$sms) input('Subject','subject',$template['subject'],'text',true);
    echo '<label>Message<textarea name="body" rows="'.($sms?4:7).'" required>'.esc_textarea($template['body']).'</textarea></label>';
    field_picker($fields,$sms);
    echo '<div class="msg-sample"><h3>Preview · sample data</h3><strong></strong><p></p><small></small></div>';
    echo '<div class="line"><button class="button button-primary">'.esc_html($submit).'</button>';
    if ($restore) echo '<button type="button" class="button" data-default>Restore default wording</button>';
    echo '</div><details><summary>Send a test '.($sms?'text':'email').'</summary><p>Send this draft with sample data to one recipient. '.($sms?'Twilio charges may apply.':'').'</p>';
    input($sms?'Test mobile number':'Test email address','destination','','text');
    echo '<button type="button" class="button" data-test>Send test</button></details></form>';
}
