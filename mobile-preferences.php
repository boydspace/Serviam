<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function mobile_notice_snapshot($state,$id) {
    $person=$state['people'][$id];
    $phone=$person['phone']??'';
    $modes=$allowed=[];
    foreach (['reminders'=>'Assignment reminders']+NOTICE_TYPES as $key=>$_) {
        $modes[$key]=notice_choice($person,$key);
        $allowed[$key]=can_choose_sms($state,$person,$key);
    }
    $reminder=sms_disclosure($state,'mobile');
    $other=sms_disclosure($state,'mobile',true);
    $revision=hash('sha256',wp_json_encode([$id,$phone,$modes,$allowed,$reminder,$other]));
    return compact('modes','allowed','revision','phone','reminder','other')+[
        'hasEmail'=>!empty($person['email']),'remindersEnabled'=>!empty($state['reminders']),
        'paused'=>communications_paused()
    ];
}

function mobile_preferences($state,$raw,$id,$input) {
    $snapshot=mobile_notice_snapshot($state,$id);
    if (($input['op']??null)==='read') return $snapshot;
    if (($input['op']??null)!=='save' || !is_array($input['modes']??null))
        return mobile_error('input',400,'Choose each notification method.');
    if (($input['revision']??null)!==$snapshot['revision'])
        return mobile_error('stale',409,'Reload your preferences before saving.');
    $before=$state;
    apply_notice_modes($state,$id,$input['modes'],$input['phone']??null,
        ($input['reminderConsent']??null)===true,($input['otherConsent']??null)===true,'mobile');
    persist($state,$raw);
    $confirmation=sms_enrollment_confirmation($before,$state,$id);
    return mobile_notice_snapshot($state,$id)+['saved'=>true,'confirmation'=>trim($confirmation)];
}
