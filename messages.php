<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/message-fields.php';

function message_catalog($state) {
    $recipient=['name','first_name','last_name','family','ministries','next_assignment'];
    $service=array_merge($recipient,['ministry','service','date','time','end_time','event','weekday','month','year','short_date','leaders','schedule','open_count']);
    $items=[];
    foreach (reminder_schedule($state) as $days=>$rule) {
        $label=$days===1?'1 day before':"$days days before";
        $fields=array_merge($service,['days']);
        $items["reminder_email_$days"]=['Reminders',$label,'[parish] · Ministry reminder',"[name], you are scheduled for [ministry] · [event]\n\nServiam",$fields];
        $items["reminder_sms_$days"]=['Reminders',$label,null,'[parish]: [name], you are scheduled for [ministry] · [event]',$fields];
    }
    $items['rescheduled']=['Portal changes','Service date or time changed','Your [ministry] assignment has moved',"Hello [first_name],\n\nYour [ministry] assignment has changed.\nPrevious: [previous_event]\nNew: [event]\n\nThank you for serving!\n[parish]",array_merge($service,['previous_event'])];
    $items['assigned']=['Portal changes','Assigned to a position','Ministry assignment updated','Assigned to [ministry] · [event]',$service];
    $items['released']=['Portal changes','Released from a position','Ministry assignment updated','Released from [ministry] · [event]',$service];
    $items['emergency_cancel']=['Portal changes','Emergency cancellation','Cancelled · [event]',"[parish] has cancelled the following service:\n\n[event]\n\n[cancel_reason]\n\nYou do not need to attend or find a substitute.",['event','cancel_reason']];
    $fields=array_merge($service,['portal']);
    $items['rotation_invite']=['Sign-ups & substitutes','Rotation opening','[parish] · Can you cover [ministry] on [short_date]?',"Hello [first_name],\n\nWe need a volunteer for [ministry] at [event]. Could you cover this turn? The rest of the rotation will stay the same.\n\nSign in to volunteer:\n[portal]\n\nThank you!\n[parish]",$fields];
    $items['rotation_followup']=['Sign-ups & substitutes','Rotation reminder','Volunteer still needed · [ministry] · [short_date]',"Hello [first_name],\n\nWe still need a volunteer for [ministry] at [event]. If you can help, please sign in to volunteer:\n[portal]\n\nThank you!\n[parish]",$fields];
    $items['registration_code']=['Self-registration','Verify application email','[parish] · Verify your volunteer application',"Enter [code] on your application form within 10 minutes. This code does not sign you in. If you didn’t apply, ignore this email.",['code']];
    $items['registration_admin']=['Self-registration','Application received','[parish] · Volunteer application for review',"[applicant] verified their email and applied for [ministry].\n\nReview this application and check possible duplicates in Ministers.\n[review_link]",['applicant','ministry','review_link']];
    $items['registration_approved']=['Self-registration','Application approved','[parish] · Volunteer application approved',"Hello [applicant],\n\nYou’ve been approved to serve in [ministry]. Thank you for volunteering! If you need help accessing your schedule, please contact the parish office.\n\n[portal]",['applicant','ministry','portal']];
    $items['registration_denied']=['Self-registration','Application declined','[parish] · Volunteer application update',"Hello [applicant],\n\nThank you for offering to serve in [ministry]. We’re unable to approve your application at this time.\n\n[denial_reason]\n\nPlease contact the parish office with any questions.",['applicant','ministry','denial_reason']];
    $items['approval_reversed']=['Certifications','Approval reversed','[parish] · Certification correction',"Hello [name],\n\nThe parish reversed the approval of your [certification] renewal and restored your previous record. Expiration date on file: [expiration]. Please contact the parish office with questions.",['name','certification','expiration']];
    $items['denial_reversed']=['Certifications','Denial reversed','[parish] · Certification correction',"Hello [name],\n\nThe parish reversed the denial of your [certification] renewal. Your submitted dates are now approved through [expiration].",['name','certification','expiration']];
    $items['renewal_pending']=['Certifications','Renewal awaiting review','[parish] · Certificate awaiting review',"[name] submitted a renewal for [certification]. Sign in to review the document and verify the dates.\n\n[review_link]",['name','certification','review_link']];
    $items['renewal_approved']=['Certifications','Renewal approved','[parish] · Certification approved',"Hello [name],\n\nYour [certification] renewal was approved. Your new expiration date is [expiration].\n\nThank you for serving!",['name','certification','expiration']];
    $items['renewal_denied']=['Certifications','Renewal declined','[parish] · Certification follow-up',"Hello [name],\n\nWe could not approve your [certification] renewal. Your dates have not changed.\n\n[denial_reason]\n\nUse the link below to submit your corrected certificate. Sign in if prompted.\n\n[renewal_link]",['name','certification','denial_reason','renewal_link']];
    $certFields=['name','certification','expiration','days_left','ministry'];
    $items['cert_batch']=['Certifications','Ministry certification follow-up','[parish] · Certification follow-up for [ministry]',"Hello [name],\n\nPlease upload the following certificates for [ministry]. Sign in if prompted.\n\n[certification_list]\n\nThank you for serving!\n[parish]",['name','ministry','certification_list']];
    $items['cert_minister']=['Certifications','Minister expiration reminder','[parish] · Certification renewal reminder',"Hello [name],\n\nYour [certification] expires on [expiration]. Renew your record for [ministry] by uploading your certificate. Sign in if prompted.\n\n[renewal_link]\n\nThank you for serving!\n[parish]",array_merge($certFields,['renewal_link'])];
    $items['cert_staff']=['Certifications','Leader and administrator alert','[parish] · Certification follow-up',"[name] has a certification due for renewal.\n\nCertification: [certification]\nExpires: [expiration]\nMinistry: [ministry]\n\nPlease follow up with the minister and confirm renewal with the parish office.",$certFields];
    $items['ack_reminder']=['Schedules','Schedule acknowledgment reminder','[parish] · Please review [schedule]',"Hi [name],\n\nPlease open [schedule] and review your upcoming assignments. Select “I have reviewed these assignments” when you’re done. If you need a substitute, request one separately.\n\n[portal]\n\nThank you,\n[parish]",['name','first_name','schedule','portal']];
    $acFields=['name','first_name','campaign','period','deadline','portal'];
    $items['availability_invite']=['Availability','Availability invitation','[parish] · Please confirm availability for [campaign]',"Hi [name],\n\nWe’re preparing the schedule for [period]. Please review your unavailable dates and service preferences by [deadline]. Check the confirmation box for [campaign] and save, even if nothing changed.\n\n[portal]\n\nThank you,\n[parish]",$acFields];
    $items['availability_reminder']=['Availability','Availability reminder','[parish] · Availability due [deadline]',"Hi [name],\n\nWe still need your availability for [campaign] ([period]). Please review your dates, check the confirmation box and save by [deadline].\n\n[portal]\n\nThank you,\n[parish]",$acFields];
    $items['gap_exhausted']=['Sign-ups & substitutes','Coverage email retries exhausted','[parish] · Coverage emails failed',"Automatic retries have stopped for these emails.\n\n[failed_list]\n\nCheck the email delivery log and retry from Service coverage on the Administrator Dashboard.",['failed_list']];
    $items['gap_filled']=['Sign-ups & substitutes','Coverage complete','[parish] · All positions filled',"All positions are covered for the services and ministries listed below. You can stop looking for volunteers for these positions.\n\n[filled_list]\n\n[portal]\n\n[parish]",['filled_list','portal']];
    $items['gap_alert']=['Sign-ups & substitutes','Open position alert','[parish] · Coverage needed for [open_count] position(s)',"These published services still need help.\n\n[coverage_list]\n\nPlease review the schedule and arrange coverage.\n[portal]\n\n[parish]",['coverage_list','open_count','portal']];
    $items['digest_reminder']=['Sign-ups & substitutes','Consolidated volunteer reminder','[parish] · Volunteers still needed',"Hello [first_name],\n\nWe still need help with these positions. Choose Volunteer now to sign in and confirm.\n\n[open_positions]\n\nThank you!\n[parish]",array_merge($recipient,['portal'])];
    $items['volunteer_digest']=['Sign-ups & substitutes','Consolidated volunteer invitations','[parish] · Opportunities to serve',"Hello [first_name],\n\nCan you help with any of these positions? Choose Volunteer now, sign in and confirm your selection.\n\n[open_positions]\n\nThank you for serving!\n[parish]",array_merge($recipient,['portal'])];
    $items['invite']=['Sign-ups & substitutes','Sign-up invitation','[parish] · Can you serve as [ministry]?',"Hello [first_name],\n\nWe need volunteers for [ministry] at [event].\n\nSign in and choose Sign up here:\n[portal]\n\nThank you for serving!\n[parish]",$fields];
    $items['invite_followup']=['Sign-ups & substitutes','Open position follow-up','[ministry] still needed · [date]',"Hello [first_name],\n\nWe still need help with [ministry] at [event]. If you can serve, please sign up here:\n[portal]\n\n[parish]",$fields];
    $items['sub_request']=['Sign-ups & substitutes','Substitute request','Substitute needed · [ministry] · [date]',"Hello [first_name],\n\nA minister has requested a substitute for [ministry] at [event].\n\nIf you can help, sign in and choose Cover:\n[portal]\n\nThank you!\n[parish]",$fields];
    $items['sub_followup']=['Sign-ups & substitutes','Substitute follow-up','Still looking for a substitute · [service]',"Hello [first_name],\n\nWe still need a substitute for [ministry] at [event]. Can you cover this assignment?\n\n[portal]\n\n[parish]",$fields];
    $items['sub_filled']=['Sign-ups & substitutes','Substitute found','Substitute found · [ministry] · [date]',"Hello [first_name],\n\nSomeone has agreed to cover the [ministry] assignment at [event]. This request is now closed.\n\nThank you for being willing to help!\n[parish]",$service];
    $items['sub_withdrawn']=['Sign-ups & substitutes','Substitute request withdrawn','Substitute no longer needed · [ministry] · [date]',"Hello [first_name],\n\nThe original minister can serve after all. The substitute request for [ministry] at [event] has been withdrawn.\n\nThank you for being willing to help!\n[parish]",$service];
    $code='Your Serviam sign-in code is [code]. It expires in 10 minutes. Do not share it.';
    $items['login_email']=['Sign-in codes','Minister sign-in','Serviam sign-in code',$code,['code']];
    $welcome=<<<'WELCOME'
Hello [first_name],

Thank you for sharing your time and gifts with our parish! We use Serviam, our online ministry scheduling portal, to help you see when you’re serving and let us know when you’re available.

Your account is ready. To get started, open Serviam on your phone, tablet, or computer.

[portal]

Sign in with the email address that received this message and the temporary password below.

[temporary_password]

This password expires in 48 hours. Please keep it private and choose your own password when you sign in. If it expires, you can request a sign-in code by email on the same page.

Once you’re signed in, start with My schedule to see your upcoming assignments. Then open Availability to mark any dates you can’t serve.

If you can’t make an assignment you already have, request a substitute from My schedule. You can also open Volunteer to sign up for an open position or Substitutes to cover for another minister.

We’re grateful for your service!

[parish]
WELCOME;
    $items['welcome']=['Sign-in codes','New minister welcome','[parish] · Welcome to Serviam, your ministry scheduling portal',$welcome,['first_name','name','temporary_password','portal']];
    $verify='Your Serviam contact change code is [code]. It expires in 10 minutes. Do not share this code.';
    $items['backup_recovery']=['Administrator notifications','Backup recovery','[parish] · Serviam recovery','The previously reported issue has been resolved.',[]];
    $items['backup_warning']=['Administrator notifications','Backup failure','[parish] · Serviam backup warning','Please review your Serviam backup settings. The backup password is needed to restore a saved copy.',[]];
    $items['contact_changed']=['Administrator notifications','Minister contact change','[parish] · Minister contact updated',"[name] updated their [contact_type] in Serviam.\n\nPrevious: [previous_contact]\nNew: [new_contact]\n\nThe minister profile and sign-in details have been updated.",['name','contact_type','previous_contact','new_contact']];
    $items['contact_email']=['Sign-in codes','Confirm contact change','Confirm your Serviam contact change',$verify,['code']];
    $items['contact_sms']=['Sign-in codes','Confirm mobile number',null,$verify,['code']];
    $items['login_sms']=['Sign-in codes','Minister sign-in',null,$code,['code']];
    $items['test_sms']=['Connection test','Twilio test',null,'Serviam test message. Your parish texting connection is working.',[]];
    $items['announcement']=['Outreach','Group email','[parish] · Ministry news',"Dear ministers,\n\nThank you for serving at [parish].",$recipient];
    $requestFields=array_merge($recipient,['ministry','requested_name']);
    $items['member_approved']=['Minister requests','Request approved','[parish] · [ministry] request approved',"Hello [first_name],\n\nYour request to add [requested_name] to [ministry] was approved. [approval_detail]\n\nThank you for serving!\n[parish]",array_merge($requestFields,['approval_detail'])];
    $items['member_denied']=['Minister requests','Request denied','[parish] · [ministry] request denied',"Hello [first_name],\n\nYour request to add [requested_name] to [ministry] was denied.\n\n[denial_reason]\n\nPlease contact the parish office if you have questions.\n[parish]",array_merge($requestFields,['denial_reason'])];
    foreach ([
        'assigned'=>'You are assigned to [ministry] at [event].',
        'released'=>'You are no longer assigned to [ministry] at [event].',
        'rescheduled'=>'Your [ministry] assignment moved from [previous_event] to [event].',
        'emergency_cancel'=>'Cancelled: [event]. [cancel_reason]',
        'invite'=>'Volunteer needed for [ministry] at [event]. [portal]',
        'invite_followup'=>'Still open: [ministry] at [event]. [portal]',
        'rotation_invite'=>'Can you cover [ministry] at [event]? [portal]',
        'rotation_followup'=>'Coverage still needed for [ministry] at [event]. [portal]',
        'sub_request'=>'Substitute needed for [ministry] at [event]. [portal]',
        'sub_followup'=>'Still looking for a substitute for [ministry] at [event]. [portal]',
        'sub_filled'=>'A substitute was found for [ministry] at [event]. Thank you!',
        'sub_withdrawn'=>'Substitute request withdrawn for [ministry] at [event]. Thank you!'
    ] as $kind=>$text) {
        $items[$kind.'_sms']=['Text notifications',$items[$kind][1].' · Text',null,'[parish]: '.$text.' Reply STOP to opt out.',$items[$kind][4]];
    }
    return $items;
}

function message_template($state,$id) {
    $entry=message_catalog($state)[$id]??null;
    require_valid($entry,'Select an available message.');
    $template=normalize_template($state['messages'][$id]??['subject'=>$entry[2],'body'=>$entry[3]]);
    if ($id==='renewal_denied' && !str_contains($template['body'],'[renewal_link]')) $template['body'].="\n\n[renewal_link]";
    if ($id==='cert_minister' && !str_contains($template['body'],'[renewal_link]')) $template['body'].="\n\nUpload your renewed certificate\n[renewal_link]";
    return $template;
}

function message_values($state,$person=[],$event=[],$role=0,$days=0) {
    $data=['parish'=>($state['parish_name']??'')?:'Serviam','website'=>home_url('/'),
        'portal'=>volunteer_url(),'checkin'=>kiosk_url(),'today'=>wp_date('l, F j, Y')];
    if (!$event) return $data;
    $date=day($event['date']);
    $leaders=array_map(fn($id)=>$state['people'][$id]['name'],$state['leaders'][$role]??[]);
    $open=array_filter($event['slots'],fn($slot)=>$slot['role']===$role && !$slot['who'] && empty($slot['arrival']));
    return $data+[
        'weekday'=>$date->format('l'),'month'=>$date->format('F'),'year'=>$date->format('Y'),'short_date'=>$date->format('M j, Y'),
        'schedule'=>$state['plans'][$event['plan']??0]['name']??'Parish schedule','open_count'=>(string)count($open),
        'leaders'=>implode(', ',$leaders)?:'Parish office',
        'name'=>$person['name'],'first_name'=>($person['first_name']??'')?:$person['name'],
        'last_name'=>$person['last_name']??'','ministry'=>$state['roles'][$role],
        'service'=>$state['services'][$event['service']]['name'],'date'=>day($event['date'])->format('l, F j, Y'),
        'time'=>clock_time($event['start']),'end_time'=>clock_time($event['end']),
        'event'=>event_title($state,$event),'days'=>(string)$days
    ];
}

function example_values($state,$id) {
    if ($id==='emergency_cancel') return message_values($state)+['event'=>'Sunday Mass · Jan 10, 2027 · 11 am','cancel_reason'=>'Snowstorm'];
    $days=(int)substr($id,strrpos($id,'_')+1);
    return message_values($state)+['certification_list'=>'Safety training · Missing · '.renewal_link(),'renewal_link'=>renewal_link(),'certification'=>'Safety training','expiration'=>'May 9, 2027','days_left'=>'30','applicant'=>'Maria Rivera','review_link'=>url('people').'#member-requests','campaign'=>'Summer ministries','period'=>'May 1 – Aug 31','deadline'=>'April 15','failed_list'=>'Open positions · leader@example.org · Sunday Mass · Lector','filled_list'=>'Sun, Jan 10, 2027 · 11:00 am · Sunday Mass · Lector','coverage_list'=>'Sun, Jan 10, 2027 · 11:00 am · Sunday Mass · Lector · Open × 2','name'=>'Maria Rivera','first_name'=>'Maria','last_name'=>'Rivera',
        'contact_type'=>'email address','previous_contact'=>'maria@example.org','new_contact'=>'rivera@example.org',
        'previous_event'=>'Sun, May 9, 2027 · 10:00 am · Sunday Mass',
        'temporary_password'=>'SAMPLE-ONLY-12345',
        'requested_name'=>'Alex Smith','approval_detail'=>'We created a new minister profile.','denial_reason'=>'Please confirm the spelling of the last name and resubmit.',
        'family'=>'Rivera Family','ministries'=>'Lector, Eucharistic Minister','leaders'=>'Jordan Lee','schedule'=>'Spring ministries',
        'weekday'=>'Sunday','month'=>'May','year'=>'2027','short_date'=>'May 9, 2027','open_count'=>'2',
        'next_assignment'=>'Sun, May 9, 2027 · 11:00 am · Sunday Mass · Lector',
        'upcoming_assignments'=>"Sun, May 9, 2027 · 11:00 am · Sunday Mass · Lector\nSun, May 16, 2027 · 11:00 am · Sunday Mass · Eucharistic Minister",
        'ministry'=>'Lector','service'=>'Sunday Mass','date'=>'Sunday, May 9, 2027','time'=>'11:00 am',
        'end_time'=>'12:00 pm','event'=>'Sun, May 9, 2027 · 11:00 am – 12:00 pm · Sunday Mass',
        'code'=>'123456','days'=>(string)$days,'portal'=>volunteer_url()];
}

function validate_message($state,$id,$template) {
    // Keep custom wording for inactive lead times when moving a schedule.
    if (preg_match('/^reminder_(email|sms)_([1-9]|[12]\d|30)$/D',$id,$match)) {
        $state['reminder_schedule']=[(int)$match[2]=>[]];
    }
    $entry=message_catalog($state)[$id]??null;
    require_valid($entry && is_array($template) && array_key_exists('subject',$template) && is_string($template['body']??null),'Invalid message template.');
    $template=normalize_template($template);
    $subject=$template['subject'];
    $body=$template['body'];
    require_valid($entry[2]===null?$subject===null:(is_string($subject) && trim($subject)!=='' && !preg_match('/[\r\n]/',$subject)),'Enter a single-line email subject.');
    require_valid(trim($body)!=='','Write a message first.');
    if ($id==='emergency_cancel') require_valid(str_contains($body,'[event]') && str_contains($body,'[cancel_reason]'),'Keep [event] and [cancel_reason] in the email body.');
    if ($id==='contact_changed') foreach ($entry[4] as $token) {
        require_valid(str_contains($body,"[$token]") && !str_contains($subject,"[$token]"),"Keep [$token] in the message body only.");
    }
    if ($id==='cert_batch') require_valid(substr_count($body,'[certification_list]')===1 && !str_contains($subject,'[certification_list]'),'Keep [certification_list] once in the email body.');
    if ($id==='gap_exhausted') require_valid(substr_count($body,'[failed_list]')===1 && !str_contains($subject,'[failed_list]'),'Keep [failed_list] once in the body only.');
    if ($id==='gap_filled') require_valid(substr_count($body,'[filled_list]')===1 && !str_contains($subject,'[filled_list]'),'Include [filled_list] once in the body only.');
    if ($id==='gap_alert') require_valid(substr_count($body,'[coverage_list]')===1 && !str_contains($subject,'[coverage_list]'),'Include [coverage_list] once in the body only.');
    if (in_array($id,['volunteer_digest','digest_reminder'],true)) require_valid(substr_count($body,POSITIONS_TOKEN)===1,'Include [open_positions] exactly once in the invitation.');
    if ($id==='renewal_pending') require_valid(str_contains($body,'[review_link]'),'Include [review_link] in the notification.');
    if ($id==='welcome') require_valid(str_contains($body,'[temporary_password]') && str_contains($body,'[portal]') && !str_contains($subject,'[temporary_password]'),'Keep [temporary_password] and [portal] in the body and passwords out of the subject.');
    if (in_array($id,['member_denied','registration_denied','renewal_denied'],true)) require_valid(str_contains($body,'[denial_reason]') && !str_contains($subject,'[denial_reason]'),'Keep [denial_reason] in the message body only.');
    $allowed=available_fields($entry[4],$subject===null);
    $positions=str_contains($body,POSITIONS_TOKEN);
    require_valid(!str_contains((string)$subject,POSITIONS_TOKEN) && !str_contains((string)$subject,'[upcoming_assignments]'),'Insert lists in the email body only.');
    $plain=preg_replace_callback('/\[([a-z_]+)\]/',static function($m)use($allowed){
        require_valid(in_array($m[1],$allowed,true),'Unknown field '.$m[0].'. Use the available fields.');
        return '';
    },$subject."\n".$body);
    require_valid(!strpbrk($plain,'{}[]'),'Check your brackets and use only the available fields.');
    if (in_array('code',$allowed,true)) {
        require_valid(str_contains($body,'[code]') && !str_contains((string)$subject,'[code]'),'Place [code] in the message body only.');
    }
    if (in_array('portal',$entry[4],true)) require_valid($positions || str_contains($body,'[portal]'),'Include [portal] or [open_positions] so volunteers have a link.');
}

function render_message($state,$id,$values=[],$draft=null,$positions=null) {
    $template=$draft?normalize_template($draft):message_template($state,$id);
    if (in_array($id,['sub_request','sub_followup','sub_request_sms','sub_followup_sms'],true)) $values['portal']=substitutes_url();
    $tokens=[];
    foreach ($values+message_values($state) as $key=>$value) $tokens['['.$key.']']=$value;
    $subject=$template['subject']===null?null:str_replace(["\r","\n"],' ',strtr($template['subject'],$tokens));
    if ($positions===null) return [$subject,strtr($template['body'],$tokens)];
    $parts=explode(POSITIONS_TOKEN,$template['body']);
    $parts=array_map(static fn($part)=>nl2br(esc_html(strtr($part,$tokens))),$parts);
    return [$subject,'<div style="font:16px/1.5 Arial,sans-serif">'.implode($positions,$parts).'</div>'];
}

function deliver_notice($state,$id,$to,$values=[],$draft=null,$people=[],$busy=null,$role=0,$scope=0) {
    if (str_starts_with($to,'+') && !str_contains($to,'@')) {
        if ($id==='announcement') {
            $draft=['subject'=>null,'body'=>'[parish]: '.$draft['subject']."\n".str_replace([POSITIONS_TOKEN,'[upcoming_assignments]'],'[portal]',$draft['body']).' Reply STOP to opt out.'];
        } else {
            $id.='_sms';
            $draft=null;
        }
    }
    return deliver_message($state,$id,$to,$values,$draft,people:$people,busy:$busy,role:$role,scope:$scope);
}

function deliver_message($state,$id,$to,$values=[],$draft=null,&$error=null,$people=[],$busy=null,$role=0,$scope=0) {
    $replySlot=$values['_reply_slot']??null;
    unset($values['_reply_slot']);
    $template=$draft?normalize_template($draft):message_template($state,$id);
    if ($people) $values=recipient_values($state,$people,$template['subject']."\n".$template['body'],$scope)+$values;
    $positions=str_contains($template['body'],POSITIONS_TOKEN)?position_list_html($state,$people,$busy,$scope):null;
    [$subject,$body]=render_message($state,$id,$values,$template,$positions);
    $kind=isset($values['code']) && $draft?'test_'.$id:$id;
    $retry=$id==='announcement' && $people && $draft?compact('people','draft','role','scope'):null;
    $html=$positions!==null;
    if ($id==='renewal_denied' && !empty($values['renewal_link'])) {
        $body=renewal_email_html($body,$values['renewal_link'],'Resubmit corrected certificate');
        $html=true;
    }
    if ($subject===null && $replySlot) $body.=reply_hint($state,$to,...$replySlot);
    $sent=$subject===null?send_text($to,$body,$error,$kind):send_email($kind,$to,$subject,$body,$html?['Content-Type: text/html; charset=UTF-8']:[],$retry);
    if (!$sent && communications_paused()) $error='Serviam email and texts are paused.';
    if ($sent) administrator_copy($id,$to,$subject,$body,$html);
    if ($sent && $role && $people) leader_copy($state,$role,$id,$to,$values,$template,$people,$busy);
    return $sent;
}

function posted_message($state,$id) {
    $entry=message_catalog($state)[$id]??null;
    require_valid($entry,'Unknown message.');
    $template=['subject'=>$entry[2]===null?null:field('subject'),'body'=>sanitize_textarea_field(wp_unslash($_POST['body']??''))];
    validate_message($state,$id,$template);
    return normalize_template($template);
}

function change_message(&$state,$op) {
    $id=field('template');
    $draft=posted_message($state,$id);
    if ($op==='test_message') {
        $sms=$draft['subject']===null;
        $target=field('destination');
        if ($sms) $target=checked_phone($target);
        else require_valid(is_email($target),'Enter a test email address.');
        $error='';
        $sent=deliver_message($state,$id,$target,example_values($state,$id),$draft,$error);
        if (!$sms) update_option('serviam_email_test',['at'=>time(),'ok'=>(bool)$sent,'route'=>mail_route(),'paused'=>communications_paused()],false);
        require_valid($sent,$error?:'WordPress could not send the test email.');
        return 'Test accepted. Check your '.($sms?'phone':'inbox').' to confirm delivery.';
    }
    $entry=message_catalog($state)[$id];
    if ($draft===['subject'=>$entry[2],'body'=>$entry[3]]) unset($state['messages'][$id]);
    else $state['messages'][$id]=$draft;
    return 'Message saved.';
}
