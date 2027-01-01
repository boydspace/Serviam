<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const TWILIO_OPTION='serviam_twilio_v1';

function external_twilio() {
    foreach (['ACCOUNT_SID','AUTH_TOKEN','FROM','MESSAGING_SERVICE_SID'] as $key) {
        $name='SERVIAM_TWILIO_'.$key;
        if (defined($name) || getenv($name)!==false) return true;
    }
    return false;
}

function twilio_config($key) {
    if (external_twilio()) {
        $name='SERVIAM_TWILIO_'.$key;
        return trim((string)(defined($name)?constant($name):getenv($name)));
    }
    $saved=get_option(TWILIO_OPTION,[]);
    if ($key!=='AUTH_TOKEN') return $saved[$key]??'';
    if (empty($saved['cipher']) || !function_exists('openssl_decrypt')) return '';
    return (string)openssl_decrypt($saved['cipher'],'aes-256-gcm',hash('sha256',wp_salt('auth'),true),0,
        base64_decode($saved['iv']),base64_decode($saved['tag']),$saved['ACCOUNT_SID']);
}

function save_twilio() {
    require_valid(!external_twilio(),'Twilio is managed through the server configuration.');
    $sid=field('account_sid');
    $token=field('auth_token',false);
    $from=checked_phone(field('sender_number',false));
    $service=field('messaging_sid',false);
    require_valid(preg_match('/^AC[a-fA-F0-9]{32}$/D',$sid),'Check your Twilio Account SID.');
    require_valid(($from && !$service) || (!$from && preg_match('/^MG[a-fA-F0-9]{32}$/D',$service)),
        'Enter either a Twilio phone number or a Messaging Service SID beginning with MG.');
    if ($token==='' && $sid===twilio_config('ACCOUNT_SID')) $token=twilio_config('AUTH_TOKEN');
    require_valid(preg_match('/^[a-fA-F0-9]{32}$/D',$token),'Enter the 32-character Twilio Auth Token for this account.');
    require_valid(function_exists('openssl_encrypt'),'OpenSSL is required to store Twilio credentials.');
    $iv=random_bytes(12);
    $cipher=openssl_encrypt($token,'aes-256-gcm',hash('sha256',wp_salt('auth'),true),0,$iv,$tag,$sid);
    require_valid($cipher!==false,'Could not encrypt the Twilio token.');
    $saved=['ACCOUNT_SID'=>$sid,'FROM'=>$from,'MESSAGING_SERVICE_SID'=>$service,
        'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'cipher'=>$cipher];
    require_valid(update_option(TWILIO_OPTION,$saved,false),'Could not save the Twilio settings.');
    return 'Twilio settings saved. Send a test text to check delivery.';
}

function test_twilio($state=[]) {
    require_valid(sms_enabled(),'Save your Twilio credentials first.');
    $number=checked_phone(field('test_phone'));
    $error='';
    $ok=deliver_message($state,'test_sms',$number,[],null,$error);
    require_valid($ok,$error);
    return 'Twilio accepted the test text. Check the receiving phone to confirm delivery.';
}

function settings_navigation() {
    if (!current_user_can('manage_options')) return;
    $base=url('settings');
    $active=in_array($_GET['history']??'',['backups','activity'],true)?$_GET['history']:
        (isset($_GET['legacy'])?'legacy':(($_GET['diagnostics']??'')==='1'?'diagnostics':'general'));
    secondary_navigation('Settings',[
        'general'=>['General settings',$base],
        'backups'=>['Backup & Migration',add_query_arg('history','backups',$base)],
        'activity'=>['Administrator activity',add_query_arg('history','activity',$base)],
        'diagnostics'=>['Diagnostics',add_query_arg('diagnostics',1,$base)],
        'legacy'=>['Import RTF schedule',add_query_arg('legacy',1,$base)],
    ],$active);
}

function settings_screen($state) {
    if (current_user_can('manage_options') && ($_GET['diagnostics']??'')==='1') {
        diagnostics_screen($state);
        return;
    }
    $links=['Registration'=>'#registration','Service defaults'=>'#preferences','Reminders'=>'#reminders'];
    if (current_user_can('manage_options')) $links+=['Mobile'=>'#mobile','Branding'=>'#branding','Twilio'=>'#twilio'];
    page_shortcuts('On this page',$links+['Tablet & setup'=>'#setup']);
    communication_control();
    registration_settings($state);
    mobile_settings($state);
    echo '<section id="preferences"><h2>Service defaults</h2>';
    form('service_defaults');
    echo '<label>Preferred services in the Ministers list';
    dropdown('show_preferred_times',[0=>'Service name only',1=>'Service name, times and recurrence'],(int)($state['show_preferred_times']??false));
    echo '</label><p>Ministers with multiple ministries also see the ministry beside each preference.</p>';
    echo '<label>Special / yearly services';
    dropdown('annual_default',[0=>'Off — ministers can volunteer but won’t be scheduled automatically',2=>'Available',1=>'Preferred',3=>'Backup'],$state['annual_default']??0);
    echo '</label><p>When off, Serviam skips these services during automatic scheduling. Qualified ministers can still sign up. Individual ministry preferences take priority. Existing assignments stay in place.</p>';
    finish('Save service defaults',true);
    echo '</section><div id="reminders"></div>';
    certification_reminder_fields($state);
    echo '<section><h2>Assignment reminders</h2><p>Remind ministers about their upcoming published assignments.</p>';
    form('settings');
    echo '<label><input type="checkbox" name="reminders" '.checked(!empty($state['reminders']),true,false).'> Enable assignment reminders (email by default)</label>';
    echo '<label><input type="checkbox" name="sms_reminders" '.checked(!empty($state['sms_reminders']),true,false).'> Allow text reminders for ministers who opt in</label>';
    echo '<label><input type="checkbox" name="sms_notifications" '.checked(!empty($state['sms_notifications']),true,false).'> Allow opt-in texts for assignment changes, openings, substitute requests and group messages</label>';
    echo '<p>Enable additional texts only when your messaging program covers these uses. Ministers must opt in separately in Account. Email is the default. Turning off assignment reminders leaves other notifications unchanged.</p>';
    reminder_fields($state);
    finish('Save reminder settings',true);
    echo '</section>';
    if (!current_user_can('manage_options')) return;
    echo '<div id="branding"></div>';
    branding_fields($state);
    echo '<div id="twilio"></div>';
    echo '<p>Publish <code>[serviam_sms_info]</code> on a public page to explain optional assignment texts. Verify the linked privacy policy and <a href="'.esc_url(home_url('/sms-terms/')).'">SMS terms</a> cover ministry reminders.</p>';
    echo '<section><h2>Twilio</h2><p>'.(sms_enabled()?'Configured for sign-in codes and optional reminders.':'Text messaging is not configured.').'</p>';
    if (external_twilio()) {
        echo '<p>Your server manages Twilio credentials. Remove the server settings to manage them here.</p>';
    } else {
        form('save_twilio');
        input('Account SID','account_sid',twilio_config('ACCOUNT_SID'),'text',true);
        echo '<label>Auth Token<input type="password" autocomplete="new-password" name="auth_token" placeholder="'.(twilio_config('AUTH_TOKEN')!==''?'Leave blank to keep saved token':'Enter your Auth Token').'"></label>';
        echo '<p>Choose one sender. Leave the other field empty.</p>';
        input('Twilio phone number','sender_number',twilio_config('FROM'),'tel');
        input('Messaging Service SID','messaging_sid',twilio_config('MESSAGING_SERVICE_SID'));
        finish('Save Twilio settings',true);
        if (get_option(TWILIO_OPTION)) {
            form('clear_twilio','Remove saved credentials? This stops text codes and text reminders.');
            finish('Disconnect Twilio');
        }
    }
    echo '<h3>Twilio webhooks</h3><p>In your Serviam Messaging Service, enable Advanced Opt-Out, choose Send a webhook for incoming messages, and use HTTP POST. Do not reuse another plugin\'s webhook.</p>';
    foreach (['inbound'=>'Incoming message webhook','status'=>'Delivery status callback'] as $kind=>$label) {
        $webhook=twilio_webhook_url($kind);
        echo '<label>'.esc_html($label).'<input type="url" readonly value="'.esc_attr($webhook).'" onclick="this.select()"></label>';
        $last=get_option('serviam_twilio_last_'.$kind);
        echo '<p>Last authenticated callback: '.($last?esc_html(wp_date('M j, Y g:i a',(int)$last)):'Not received yet.').'</p>';
        if (stripos($webhook,'https://')!==0) echo '<p role="alert">A public HTTPS URL is required for authenticated Twilio callbacks.</p>';
    }
    echo '<p>Twilio replies to STOP, START and HELP. STOP also withdraws all SMS consent for this number in Serviam. START lifts the local block only; a minister must then give fresh SMS consent. Other messages are not stored. Verify callbacks with a test number after configuring them.</p>';
    echo '</section>';
    reply_settings();
    echo '<section><h2>Send a test text</h2><p>Uses saved settings. This sends one real text to the number below. Twilio charges may apply.</p>';
    form('test_twilio','Send one test text to this number now?');
    input('Your mobile number','test_phone','','tel',true);
    finish('Send test text',true);
    echo '</section>';
}
