<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function registration_roles($state) {
    return array_intersect_key($state['roles'],array_flip($state['registration_roles']??[]));
}

function registration_settings($state) {
    echo '<section id="registration"><h2>Minister self-registration</h2><p>Selected ministries appear on the public application. Clear all selections to close registration. Existing applications stay in Ministers for review.</p>';
    form('registration_settings');
    checks('Accept applications for','registration_roles',$state['roles'],array_keys(registration_roles($state)));
    echo '<p>When open, the form appears below portal sign-in. You can also place <code>[serviam_register]</code> on an uncached HTTPS page. Applicants verify their email before you receive a request. Only approval can add a minister.</p>';
    finish('Save registration settings',true);
    echo '</section>';
}

function registration_form($state,$embedded=false) {
    $roles=registration_roles($state);
    if (!$roles || communications_paused()) return $embedded?'':'<p>Online registration is currently closed. Please contact the parish office.</p>';
    wp_enqueue_script('serviam-register',plugins_url('registration.js',__FILE__),[],'1.101.0',true);
    ob_start();
    if ($embedded) echo '<details class="uk-card uk-card-default uk-card-body uk-margin"><summary>New to ministry? Apply to volunteer</summary>';
    echo '<section class="uk-card uk-card-default uk-card-body"><h2>Apply to volunteer</h2><p>Tell us where you would like to serve. Verify your email, then the parish will review your application. Please submit one form per person.</p>';
    echo '<form data-sv-registration method="post" action="'.esc_url(admin_url('admin-ajax.php')).'">';
    hidden('action','serviam_register');
    hidden('nonce',wp_create_nonce('serviam_register'));
    echo '<fieldset data-application><legend>Your details</legend><div class="uk-grid-small uk-child-width-1-2@s uk-grid">';
    input('First name','first_name','','text',true);
    input('Last name','last_name','','text',true);
    echo '</div>';
    input('Email address','email','','email',true);
    input('Phone (optional)','phone','','tel');
    echo '<input type="text" name="sv_empty" hidden tabindex="-1" autocomplete="off">';
    checks('Choose one or more ministries','interests',$roles,[]);
    echo '<label><input type="checkbox" name="consent" value="1" required> I agree that the parish may use these details to review my application and contact me about volunteering.</label></fieldset>';
    echo '<fieldset data-verification disabled hidden><legend>Check your email</legend><input type="hidden" name="challenge"><label>Six-digit verification code<input name="pin" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label></fieldset>';
    echo '<p role="status" aria-live="polite"></p><button class="button uk-button uk-button-primary" type="submit">Email me a code</button> <button class="uk-button uk-button-default" type="button" hidden>Start over</button><noscript>Enable JavaScript to submit this application.</noscript></form></section>';
    if ($embedded) echo '</details>';
    return ob_get_clean();
}

function registration_start($state) {
    $allowed=registration_roles($state);
    require_valid($allowed && !transmission_paused(),'Registration is currently closed.');
    require_valid(empty($_POST['sv_empty']) && field('consent',false)==='1','Please agree to the use of your details.');
    $first_name=field('first_name');
    $last_name=field('last_name');
    $name=$first_name.' '.$last_name;
    $email=field('email');
    require_valid(strlen($name)<=150 && strlen($email)<=254 && is_email($email),'Check the name and email address.');
    $phone=checked_phone(field('phone',false));
    $roles=array_values(array_intersect(array_keys($allowed),array_filter((array)($_POST['interests']??[]),'is_scalar')));
    require_valid($roles,'Select at least one available ministry.');
    require_valid(code_limit('registration-ip:'.($_SERVER['REMOTE_ADDR']??''),12,600) &&
        code_limit('registration-email:'.strtolower($email),4,600),'Please wait ten minutes before requesting another code.');
    $challenge=bin2hex(random_bytes(24));
    $code=(string)random_int(100000,999999);
    $record=['request'=>compact('first_name','last_name','name','email','phone','roles'),
        'expires'=>time()+600,'hash'=>hash_hmac('sha256',$challenge.$code,wp_salt('auth'))];
    require_valid(set_transient('sv_reg_'.$challenge,$record,600),'Unable to start registration. Try again later.');
    [$subject,$body]=render_message($state,'registration_code',compact('code'));
    if (!send_email('registration_code',$email,$subject,$body)) {
        delete_transient('sv_reg_'.$challenge);
        require_valid(false,'Could not send the verification email. Please contact the parish office.');
    }
    return $challenge;
}

function registration_verify($challenge,$pin) {
    require_valid(preg_match('/^[a-f0-9]{48}$/D',$challenge),'Start a new application.');
    $key='sv_reg_'.$challenge;
    $record=get_transient($key);
    require_valid($record && $record['expires']>time(),'This code expired. Please start over.');
    require_valid(code_limit('registration-pin:'.$challenge,5,600),'Too many attempts. Please start over.');
    require_valid(hash_equals($record['hash'],hash_hmac('sha256',$challenge.$pin,wp_salt('auth'))),'Check the six-digit code and try again.');
    [$state,$raw]=read_state();
    $r=$record['request'];
    require_valid(!array_diff($r['roles'],array_keys(registration_roles($state))) && !transmission_paused(),'Registration changed. Please start over or contact the parish.');
    foreach ($state['member_requests']??[] as $pending) {
        if (!empty($pending['registration']) && !strcasecmp($pending['email'],$r['email']) && !strcasecmp($pending['name'],$r['name']) && $pending['roles']===$r['roles']) {
            delete_transient($key);
            return;
        }
    }
    $r+=['registration'=>true,'leader'=>0,'role'=>$r['roles'][0],'submitted'=>time()];
    $state['member_requests'][$state['next']++]=$r;
    persist($state,$raw);
    delete_transient($key);
    $admin=administrator_address(get_option(ADMIN_MAIL_OPTION,[]))?:get_option('admin_email');
    [$subject,$body]=render_message($state,'registration_admin',['applicant'=>$r['name'],'ministry'=>registration_labels($state,$r['roles']),
        'review_link'=>url('people').'#member-requests']);
    send_email('registration_admin',$admin,$subject,$body);
}

add_action('wp_ajax_serviam_register',__NAMESPACE__.'\registration_ajax');
add_action('wp_ajax_nopriv_serviam_register',__NAMESPACE__.'\registration_ajax');
function registration_ajax() {
    if (!check_ajax_referer('serviam_register','nonce',false)) wp_send_json_error('Refresh the page to continue.',403);
    try {
        $challenge=field('challenge',false);
        if (!$challenge) wp_send_json_success(['challenge'=>registration_start(read_state()[0])]);
        registration_verify($challenge,field('pin'));
        wp_send_json_success(['submitted'=>true]);
    } catch (\InvalidArgumentException $e) {
        wp_send_json_error($e->getMessage(),422);
    }
}

function registration_labels($state,$roles) {
    return implode(', ',array_intersect_key($state['roles'],array_flip($roles)));
}

function registration_choices($state,$r,$new) {
    if (empty($r['registration'])) return;
    checks('Approve for','approved_roles',array_intersect_key($state['roles'],array_flip($r['roles'])),$r['roles']);
    if ($new && $r['phone']) echo '<label><input type="checkbox" name="verified_phone" value="1"> I verified the phone number. Save it for sign-in. Otherwise leave it off the new profile.</label>';
}

function registration_decision($state,$r,$decision) {
    $denied=$decision==='decline';
    $values=['applicant'=>$r['name'],'denial_reason'=>$denied?member_denial_reason():'',
        'ministry'=>registration_labels($state,$denied?$r['roles']:$state['member_decisions'][absint(field('request_id'))]['roles'])];
    $kind=$denied?'registration_denied':'registration_approved';
    [$subject,$body]=render_message($state,$kind,$values);
    return send_email($kind,$r['email'],$subject,$body)?'Applicant notification accepted by WordPress.':'Applicant notification failed. Contact the applicant directly.';
}
