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
    return '<p><label>'.$control.esc_html($text).'</label><br><a href="'.esc_url($privacy).'">Privacy Policy</a> · <a href="'.esc_url($terms).'">SMS Terms and Conditions</a></p>';
}

function record_sms_choice(&$person,$previous,$source) {
    $current=$person['sms_opt_in']??'';
    if ($previous===$current) return;
    $person['sms_history'][]=['at'=>time(),'phone'=>$current?:$previous,'enabled'=>$current!=='','source'=>$source,'version'=>'assignment-v1'];
}

add_shortcode('serviam_sms_info',static function() {
    [$state]=read_state();
    $enabled=!empty($state['sms_notifications']) && sms_enabled() || !empty($state['reminders']) && !empty($state['sms_reminders']) && sms_enabled();
    $url=add_query_arg('sv_page','login',volunteer_url());
    return '<section class="serviam-sms-info"><h2>Ministry text notifications</h2>'
        .'<p>Text notifications are optional. You can use email instead. Signing in by text does not enroll you in reminders.</p>'
        .($enabled?'':'<p>New text reminder enrollment is currently unavailable.</p>')
        .'<ol><li><a href="'.esc_url($url).'">Sign in to the minister portal</a> and open <strong>Account</strong>.</li>'
        .'<li>Confirm your mobile number. Under <strong>Notification preferences</strong>, find your name.</li>'
        .'<li>Choose Text or Email and text for each category you want. Check the optional consent box for assignment reminders and the separate box for other selected notifications as applicable.</li>'
        .'<li>Choose <strong>Save notification preferences</strong>. To stop texts, select Email or Off and save.</li></ol>'
        .'<fieldset disabled style="min-width:0;padding:1em;border:1px solid #b7bfda"><legend>Enrollment example only</legend>'
        .'<label>Assignment reminders <select disabled><option>Email</option><option>Off</option><option>Text</option><option>Email and text</option></select></label>'
        .sms_disclosure($state,'example').sms_disclosure($state,'example',true).'</fieldset></section>';
});
