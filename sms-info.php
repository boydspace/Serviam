<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function sms_disclosure($state,$mode,$extra=false) {
    $sender=trim($state['parish_name']??'')?:get_bloginfo('name');
    $privacy=get_privacy_policy_url()?:home_url('/privacy-policy/');
    $terms=apply_filters('serviam_sms_terms_url',home_url('/sms-terms/'));
    $control=match ($mode) {
        'new'=>'<input type="checkbox" name="'.($extra?'notice_consent':'sms_consent').'" value="1"> ',
        'example'=>'<input type="checkbox" disabled> ',
        default=>''
    };
    $text='I agree to receive assignment reminder texts from '.$sender.'. Message frequency varies. Message and data rates may apply. Reply STOP to unsubscribe or HELP for assistance. Texts are optional. You can serve without signing up for texts.';
    if ($extra) $text='I agree to receive texts from '.$sender.' for the categories where I selected Text or Email and text above. These may include assignment changes and cancellations, volunteer openings, substitute requests and updates, and parish or ministry group messages. Message frequency varies. Message and data rates may apply. Reply STOP to unsubscribe or HELP for assistance. Consent is optional and is not required to serve.';
    if ($mode==='mobile') return compact('text','privacy','terms');
    return '<p><label>'.$control.esc_html($text).'</label><br><a href="'.esc_url($privacy).'">Privacy Policy</a> · <a href="'.esc_url($terms).'">SMS Terms and Conditions</a></p>';
}

// The staff script is shared by the administration form and public A2P evidence.
function sms_staff_script($state) {
    $sender=trim($state['parish_name']??'')?:get_bloginfo('name');
    $privacy=get_privacy_policy_url()?:home_url('/privacy-policy/');
    $terms=apply_filters('serviam_sms_terms_url',home_url('/sms-terms/'));
    return 'Would you like to receive assignment reminder texts from '.$sender.' through Serviam? Message frequency varies. Message and data rates may apply. Reply STOP to unsubscribe or HELP for assistance. Texts are optional and are not required to serve. Our Privacy Policy is at '.$privacy.' and SMS Terms and Conditions are at '.$terms.'. Do you consent to receive these texts?';
}

function sms_admin_details($state) {
    $method=field('sms_consent_method',false);
    $staff=field('sms_consent_staff',false);
    require_valid(in_array($method,['verbal','written'],true),'Choose how the minister gave consent to assignment reminder texts.');
    require_valid($staff!=='' && strlen($staff)<=180,'Enter the name of the staff member who obtained consent.');
    require_valid(($_POST['sms_consent_attested']??'')==='1','Confirm the minister explicitly consented to texts at this number.');
    return ['method'=>$method,'staff'=>$staff,'actor'=>version_actor($state),'disclosure'=>sms_staff_script($state),'version'=>'assignment-v2'];
}

function record_sms_choice(&$person,$previous,$source,$details=[]) {
    $current=$person['sms_opt_in']??'';
    if ($previous===$current) return;
    $person['sms_history'][]=array_replace(['at'=>time(),'phone'=>$current?:$previous,'enabled'=>$current!=='','source'=>$source,'version'=>'assignment-v1'],$details);
}

function sms_new_enrollment($before,$person) {
    if (empty($person['active']) || empty($person['phone'])) return false;
    foreach (['reminders'=>'Assignment reminders']+NOTICE_TYPES as $type=>$_) {
        if (in_array(notice_choice($person,$type),['sms','both'],true) &&
            (!in_array(notice_choice($before,$type),['sms','both'],true) || ($before['phone']??'')!==$person['phone'])) return true;
    }
    return false;
}

// Called only after successful compare-and-swap on explicit enrollment paths.
// Never send for imports, restores, unrelated saves or an opt-out.
function sms_enrollment_confirmation($before,$state,$id) {
    $person=$state['people'][$id]??[];
    if (!sms_new_enrollment($before['people'][$id]??[],$person)) return '';
    // Re-read the current consent in case another request withdrew it.
    [$fresh]=read_state();
    $current=$fresh['people'][$id]??[];
    if (($current['phone']??'')!==$person['phone'] || !sms_new_enrollment($before['people'][$id]??[],$current)) return '';
    $sender=trim($fresh['parish_name']??'')?:get_bloginfo('name');
    $message=$sender.' - Serviam: You are enrolled in your selected ministry texts. Message frequency varies. Msg & data rates may apply. Reply HELP for help or STOP to unsubscribe.';
    $error=null;
    if (send_text($current['phone'],$message,$error,'sms_enrollment_confirmation')) return ' SMS enrollment confirmation accepted by Twilio.';
    return ' SMS consent saved, but the confirmation text could not be sent. Check the delivery log.';

}

add_shortcode('serviam_sms_info',static function() {
    load_serviam();
    [$state]=read_state();
    $enabled=!empty($state['sms_notifications']) && sms_enabled() || !empty($state['reminders']) && !empty($state['sms_reminders']) && sms_enabled();
    $url=add_query_arg('sv_page','login',volunteer_url());
    return '<section class="serviam-sms-info"><h2>Ministry text notifications</h2>'
        .'<p>Text notifications are optional. You can use email instead. Signing in by text does not enroll you in reminders.</p>'
        .'<h3>Enrollment through the parish office</h3><p>Parish staff create minister accounts; the public cannot register for Serviam online. Staff may record your voluntary, explicit verbal or written permission for assignment reminder texts at your mobile number. Written permission is retained by the parish. Consent is not required to serve.</p>'
        .'<p><strong>Verbal consent script:</strong> '.esc_html(sms_staff_script($state)).'</p>'
        .'<p>After you affirmatively consent, staff say: Thank you. We will record your permission and send a confirmation text. Staff then save the consent record and Serviam attempts to send that text. Ask the parish office to withdraw consent or reply STOP. To resume after STOP, reply START to the Serviam number and give fresh consent; START alone does not enroll you.</p>'
        .'<h3>Existing minister accounts</h3>'
        .($enabled?'':'<p>New text reminder enrollment is currently unavailable.</p>')
        .'<ol><li><a href="'.esc_url($url).'">Sign in to the minister portal</a> and open <strong>Account</strong>.</li>'
        .'<li>Confirm your mobile number. Under <strong>Notification preferences</strong>, find your name.</li>'
        .'<li>Choose Text or Email and text for each category you want. Check the optional consent box for assignment reminders and the separate box for other selected notifications as applicable.</li>'
        .'<li>Choose <strong>Save notification preferences</strong>. To stop texts, select Email or Off and save.</li></ol>'
        .(replies_enabled()?'<h3>Optional scheduling by text</h3>'.reply_instructions():'')
        .'<fieldset disabled style="min-width:0;padding:1em;border:1px solid #b7bfda"><legend>Enrollment example only</legend>'
        .'<label>Assignment reminders <select disabled><option>Email</option><option>Off</option><option>Text</option><option>Email and text</option></select></label>'
        .sms_disclosure($state,'example').sms_disclosure($state,'example',true).'</fieldset></section>';
});
