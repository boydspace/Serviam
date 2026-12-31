<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function mobile_support($accountId,$account,$profiles,$input) {
    $pid=$input['profile']??null;
    if (!is_int($pid) || !isset($profiles[$pid]) || !empty($account['preview']))
        return mobile_error('profile',403,'Choose a linked minister profile.');
    $topics=['problem'=>'Problem report','question'=>'Question','idea'=>'Suggestion'];
    $topic=$input['topic']??null;
    $message=$input['message']??null;
    $version=$input['version']??'';
    $platform=$input['platform']??'';
    if (!is_string($topic) || !isset($topics[$topic]) || !is_string($message) || strlen($message)>8000 ||
        !is_string($version) || !preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D',$version) ||
        !in_array($platform,['ios','android','web'],true))
        return mobile_error('input',400,'Check the report fields.');
    $note=trim(sanitize_textarea_field($message));
    if (!preg_match('/^.{1,2000}$/usD',$note)) return mobile_error('input',400,'Enter a message of up to 2,000 characters.');
    if (transmission_paused()) return mobile_error('paused',409,'Parish email is paused.');
    $reply=is_email($account['code_email']??'');
    if (!$reply) return mobile_error('contact',409,'Contact your parish office to check your sign-in email.');
    $to=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
    if (!$to) return mobile_error('support_mail',503,'Parish support email is unavailable.');
    if (!code_limit("mobile_support_wait:$accountId",1,30) || !code_limit("mobile_support:$accountId",5,HOUR_IN_SECONDS))
        return mobile_error('support_limit',429,'Please wait before sending another message.');
    $name=sanitize_text_field($profiles[$pid]);
    $subject='Serviam Mobile · '.$topics[$topic];
    $body="{$topics[$topic]} from Serviam Mobile\nMinister profile: $name\nAccount email: $reply\nApp: $version ($platform)\n\n$note";
    if (!send_email('mobile_support',$to,$subject,$body,['Reply-To: '.$reply]))
        return mobile_error('support_mail',503,'Parish support email is unavailable.');
    return ['sent'=>true];
}
