<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Site-local state stays outside the transferable parish data.
const MODE_OPTION='serviam_production_mode';

function production_mode() {
    global $wpdb;
    $mode=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s",MODE_OPTION));
    if ($wpdb->last_error!=='') return 'safe:error';
    // Sites installed before this feature have a roster and no switch.
    if ($mode===null) return get_option(OPTION,null)===null?'safe:new':'live:legacy';
    return $mode;
}

function safe_mode() {
    return !str_starts_with(production_mode(),'live:');
}

function mode_checks() {
    return [
        'backup'=>'I have a current site backup and a recovery plan.',
        'portal'=>'I reviewed the portal, public check-in page, permissions and cache exclusions.',
        'schedule'=>'I checked imported accounts, published schedules and open requests.',
        'delivery'=>'I reviewed the recipients, reminders and messages that may go out after launch.'
    ];
}

function change_production_mode($action,$revision,$checks) {
    $current=production_mode();
    if (!current_user_can('manage_options') || $current==='safe:error' || $revision!==$current) return false;
    $launch=$action==='launch';
    if ($launch) {
        if (!safe_mode() || !is_array($checks)) return false;
        foreach (mode_checks() as $key=>$label) if (($checks[$key]??null)!=='1') return false;
    } elseif ($action!=='suspend' || safe_mode()) return false;
    $next=($launch?'live:':'safe:').wp_generate_uuid4();
    return update_option(MODE_OPTION,$next,false) && production_mode()===$next;
}

add_action('admin_post_serviam_mode',function(){
    $revision=sanitize_text_field(wp_unslash($_POST['revision']??''));
    check_admin_referer('serviam_mode_'.$revision);
    if (!change_production_mode($_POST['mode']??'',$revision,$_POST['checks']??[]))
        wp_die('Mode change declined. Refresh the Serviam dashboard and review the checklist.','Serviam',['response'=>403,'back_link'=>true]);
    wp_safe_redirect(admin_url('admin.php?page=parish-roster&tab=dashboard'));
    exit;
});

function production_panel($tab) {
    if (!current_user_can('manage_options')) return;
    $revision=production_mode();
    $safe=!str_starts_with($revision,'live:');
    if (!$safe && $tab!=='dashboard') return;
    echo '<section class="sv-production" style="border-left:5px solid '.($safe?'#b45309':'#4842aa').'"><h2>Production Safe Mode · '.($safe?'On':'Off').'</h2>';
    if ($safe) echo '<p role="status">Only WordPress administrators can preview the portal. Check-in, calendar feeds, sign-ups, reminders and all Serviam email and texts are suspended. Backups continue.</p>';
    if ($tab!=='dashboard') {
        echo '<a class="button" href="'.esc_url(url('dashboard')).'">Review launch checklist</a></section>';
        return;
    }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('serviam_mode_'.$revision);
    hidden('action','serviam_mode');
    hidden('revision',$revision);
    hidden('mode',$safe?'launch':'suspend');
    if ($safe) {
        echo '<p>Review the Parish Launch Wizard below. Go Live opens the portal and resumes scheduled checks. ';
        echo get_option(PAUSE_OPTION,false)?'Your separate message pause will stay on.':'Due reminders and pending outreach may send on the next check.';
        echo '</p><fieldset><legend><strong>Launch checklist</strong></legend>';
        foreach (mode_checks() as $key=>$label)
            echo '<p><label><input type="checkbox" required name="checks['.esc_attr($key).']" value="1"> '.esc_html($label).'</label></p>';
        echo '</fieldset><button class="button button-primary" type="submit">Go Live</button>';
    } else {
        echo '<p>Suspend public access, reminders and Serviam messages immediately. Administration and backups stay available.</p><button type="submit" class="button">Enable Safe Mode</button>';
    }
    echo '</form></section>';
}

function suspend_endpoint() {
    if (!safe_mode()) return;
    nocache_headers();
    if (wp_doing_ajax()) wp_send_json_error('Serviam is temporarily unavailable.',503);
    wp_die('Serviam is temporarily unavailable. Please check back later.','Serviam',['response'=>503]);
}

(static function(){
foreach (['serviam_auth','parish_self','serviam_schedule_pdf','parish_roster'] as $action) {
    foreach (['admin_post_','admin_post_nopriv_'] as $prefix)
        add_action($prefix.$action,function()use($action){
            if (in_array($action,['parish_roster','serviam_schedule_pdf'],true) && current_user_can('manage_options')) return;
            suspend_endpoint();
        },1);
}
foreach (['serviam_register','serviam_member_search','parish_editor_day','parish_editor_assign','serviam_ministers','serviam_notifications'] as $action) {
    foreach (['wp_ajax_','wp_ajax_nopriv_'] as $prefix)
        add_action($prefix.$action,function()use($action){
            if ($action!=='serviam_register' && current_user_can('manage_options')) return;
            suspend_endpoint();
        },1);
}
})();
