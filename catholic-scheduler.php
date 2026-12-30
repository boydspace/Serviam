<?php
/**
 * Plugin Name: Serviam
 * Description: Catholic Ministry & Volunteer Scheduling. Manage ministers, service times, assignments and attendance for your parish.
 * Version: 1.169.0
 * Author: Fr. Andy Boyd
 * Author URI: https://fatherboyd.com
 * Update URI: https://github.com/boydspace/Serviam
 * Requires PHP: 8.0
 */
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/github-updates.php';
register_deactivation_hook(__FILE__,function(){
    wp_clear_scheduled_hook('parish_reminder_tick');
    wp_clear_scheduled_hook('serviam_cloud_cleanup');
});
const OPTION = 'parish_roster_v1';
require_once __DIR__.'/production-mode.php';
function initialize() {
    if (get_option(OPTION,null)===null) {
        update_option(MODE_OPTION,'safe:'.wp_generate_uuid4(),false);
        if (!safe_mode() || production_mode()==='safe:new') throw new \RuntimeException('Unable to initialize Serviam Safe Mode.');
    }
    add_option(OPTION, [
        'roles'=>[1=>'Lector', 'Eucharistic Minister', 'Nursing Home Ministry', 'Sharing Shed'],
        'people'=>[], 'services'=>[], 'events'=>[], 'next'=>5
    ], '', false);
}
register_activation_hook(__FILE__, __NAMESPACE__.'\initialize');

// Keep hook registration lightweight. Load the application before the matching
// WordPress dispatch, including shortcodes rendered by widgets and page builders.
function load_serviam() {
    require_once __DIR__.'/serviam-runtime.php';
}

require_once __DIR__.'/portal-layout.php';
require_once __DIR__.'/sms-info.php';
require_once __DIR__.'/twilio-webhooks.php';
add_action('serviam_push_receipts',static function($tickets){
    load_serviam();
    push_receipts($tickets);
});
add_action('rest_api_init',static function(){
    require_once __DIR__.'/mobile-api.php';
    mobile_routes();
});

add_action('init',function(){
    if (!wp_next_scheduled('parish_reminder_tick')) wp_schedule_event(time()+300,'hourly','parish_reminder_tick');
});
foreach (['parish_reminder_tick','serviam_cloud_cleanup','wp_dashboard_setup'] as $hook) {
    add_action($hook,__NAMESPACE__.'\load_serviam',-100,0);
}

add_action('admin_menu',function(){
    require_once __DIR__.'/admin.php';
    require_once __DIR__.'/ministers.php';
},-100);
add_action('admin_init',function(){
    $action=$_REQUEST['action']??'';
    if (($_GET['page']??'')==='parish-roster' ||
        (is_string($action) && (str_starts_with($action,'serviam_') || str_starts_with($action,'parish_')))) {
        load_serviam();
    }
},-100);

function session_cookie() {
    return 'serviam_'.get_current_blog_id();
}
function kiosk_path($uri) {
    return untrailingslashit((string)wp_parse_url($uri,PHP_URL_PATH))===untrailingslashit(wp_parse_url(home_url('/checkin/'),PHP_URL_PATH));
}
add_action('template_redirect',function(){
    if (!empty($_COOKIE[session_cookie()]) && !headers_sent()) nocache_headers();
    if (isset($_GET['serviam_calendar']) || isset($_GET['ministry_checkin']) ||
        ($_GET['serviam_portal']??'')==='1' || kiosk_path($_SERVER['REQUEST_URI']??'')) {
        load_serviam();
        return;
    }
    $post=get_queried_object();
    if (is_page() && $post instanceof \WP_Post && portal_markup($post->post_content)) load_serviam();
},-20);

// WP-CLI and maintenance scripts can call Serviam functions directly.
if (PHP_SAPI==='cli') load_serviam();
