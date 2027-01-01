<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const MOBILE_OPTION='serviam_mobile_access';
const MOBILE_NS='serviam/mobile/v1';
require_once __DIR__.'/mobile-privacy.php';
require_once __DIR__.'/mobile-compatibility.php';

function mobile_epoch() {
    $config=get_option(MOBILE_OPTION,[]);
    return ($config['site']??'')===home_url('/') ? ($config['epoch']??'') : '';
}

function mobile_settings($state) {
    if (!current_user_can('manage_options')) return;
    $enabled=mobile_epoch()!=='';
    $url=rest_url(MOBILE_NS.'/parish');
    $secure=is_ssl() && str_starts_with($url,'https://') && str_starts_with(home_url('/'),'https://');
    echo '<section id="mobile"><h2>Serviam Mobile</h2><p><strong>'.($enabled?'Enabled':'Off').'</strong> · API version 1</p>';
    if (!$secure) echo '<p role="alert">Use HTTPS for the parish website and WordPress administration to connect mobile devices.</p>';
    if (safe_mode()) echo '<p>Mobile connections are suspended in Safe Mode.</p>';
    echo '<p>Allow ministers to use their Serviam login to view schedules, volunteer and manage substitute requests. Turning access off signs out all connected devices.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('serviam_mobile_settings');
    hidden('action','serviam_mobile_settings');
    hidden('epoch',mobile_epoch());
    if ($enabled || $secure) echo '<button class="button button-primary" name="mode" value="'.($enabled?'off':'on').'">'.($enabled?'Disable mobile access':'Enable mobile access').'</button>';
    if ($enabled && $secure) echo ' <button class="button" name="mode" value="reset">Sign out all mobile devices</button>';
    echo '</form>';
    mobile_compatibility_panel($state,$secure,$enabled);
    if ($enabled && $secure && !safe_mode()) {
        wp_enqueue_script('serviam-mobile-qr',plugins_url('mobile-qr.js',__FILE__),[],'1.180.0',true);
        echo '<h3>Parish QR code</h3><p>Download the code for your bulletin or display it for ministers to scan. It contains only the public connection address. Each minister signs in separately.</p>';
        echo '<p>In Serviam Mobile, tap <strong>Scan parish QR code</strong>, check the website and connect. If already connected, choose Change parish on the sign-in screen. For manual entry use <strong>'.esc_html(home_url('/')).'</strong>.</p>';
        echo '<h4>In-app scanner · All versions</h4>';
        echo '<div data-sv-qr="'.esc_attr($url).'"></div><a href="'.esc_url($url).'">Check parish connection</a><p style="overflow-wrap:anywhere">'.esc_html($url).'</p>';
        $appLink='https://myserviam.org/connect/#'.rawurlencode($url);
        echo '<details><summary>Phone camera · Serviam Mobile 0.29 or later</summary><p>Scan and tap the banner. Confirm the parish address in Serviam. Test on your phone before printing. Requires verified MyServiam app links.</p>';
        echo '<div data-sv-qr="'.esc_attr($appLink).'"></div></details>';
    }
    privacy_queue_screen();
    echo '</section>';
}

add_action('admin_post_serviam_mobile_settings',function(){
    if (!current_user_can('manage_options') || $_SERVER['REQUEST_METHOD']!=='POST') wp_die('Forbidden','',['response'=>403]);
    check_admin_referer('serviam_mobile_settings');
    $mode=$_POST['mode']??'';
    if (($_POST['epoch']??null)!==mobile_epoch() || !in_array($mode,['on','off','reset'],true)) wp_die('Refresh settings and try again.');
    if ($mode==='off') delete_option(MOBILE_OPTION);
    else {
        if (!is_ssl() || !str_starts_with(home_url('/'),'https://') || !str_starts_with(rest_url(),'https://')) wp_die('HTTPS required.');
        if (!update_option(MOBILE_OPTION,['site'=>home_url('/'),'epoch'=>wp_generate_uuid4()],false)) wp_die('Unable to enable mobile access.');
    }
    wp_safe_redirect(url('settings').'#mobile');
    exit;
});
