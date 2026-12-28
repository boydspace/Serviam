<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const PORTAL_PARTS=[
    'my_ministry_schedule'=>'all','serviam_register'=>'register','serviam_login'=>'login','serviam_assignments'=>'assignments','serviam_parish_schedule'=>'parish',
    'serviam_availability'=>'availability','serviam_openings'=>'openings',
    'serviam_substitutes'=>'substitutes','serviam_leader'=>'leader','serviam_roster'=>'roster','serviam_help'=>'help','serviam_announcements'=>'announcements'
];

function has_theme_uikit($registry) {
    $handles=array_merge($registry->queue,$registry->done);
    $seen=[];
    while ($handles) {
        $handle=array_pop($handles);
        if (isset($seen[$handle]) || !isset($registry->registered[$handle])) continue;
        $seen[$handle]=true;
        $asset=$registry->registered[$handle];
        $source=$handle.' '.$asset->src;
        if (preg_match('~(?:^|[/._ -])uikit(?:$|[/._ ?-]|\d)~i',$source) && !preg_match('~uikit[._-]icons~i',$source)) return true;
        $handles=array_merge($handles,$asset->deps);
    }
    return false;
}

function portal_markup($content) {
    if (!str_contains($content,'[serviam_') && !str_contains($content,'[my_ministry_schedule')) return false;
    foreach (PORTAL_PARTS as $tag=>$_) {
        if (str_contains($content,'['.$tag) && has_shortcode($content,$tag)) return true;
    }
    return false;
}

function portal_assets() {
    load_serviam();
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    if (!headers_sent()) nocache_headers();
    // YOOtheme includes UIkit outside the WordPress queues, including for child themes.
    if (!current_theme_supports('uikit') && !apply_filters('serviam_theme_has_uikit',get_template()==='yootheme')) {
        if (!has_theme_uikit(wp_styles())) wp_enqueue_style('serviam-uikit',plugins_url('uikit.min.css',__FILE__),[],'3.25.33');
        if (!has_theme_uikit(wp_scripts())) wp_enqueue_script('serviam-uikit',plugins_url('uikit.min.js',__FILE__),[],'3.25.33',true);
    }

    wp_enqueue_style('serviam-portal',plugins_url('portal.css',__FILE__),[],'1.120.0');

    wp_enqueue_script('serviam-navigation',plugins_url('portal-navigation.js',__FILE__),[],filemtime(__DIR__.'/portal-navigation.js'),true);
    wp_enqueue_script('serviam-phone',plugins_url('phone.js',__FILE__),[],'1.35.0',true);
    if (empty($_COOKIE[session_cookie()]) && !current_user_can('manage_options')) return;
    availability_assets();
    $manage=manager_page();
    if (current_user_can('manage_options') && !$manage) {
        wp_enqueue_media();
        backup_dashboard_assets();
    }
    wp_enqueue_script('serviam-feed',plugins_url('calendar-feed.js',__FILE__),[],'1.49.0',true);
    wp_enqueue_script('serviam-family-switch',plugins_url('family-switch.js',__FILE__),[],'1.66.0',true);
    wp_enqueue_script('serviam-leader-members',plugins_url('leader-members.js',__FILE__),[],'1.66.0',true);
    if ($manage) management_assets();
}
add_action('wp_enqueue_scripts',function(){
    if (!empty($GLOBALS['serviam_needs_portal'])) {
        portal_assets();
        return;
    }
    $post=get_post();
    if (!$post) return;
    if (portal_markup($post->post_content)) portal_assets();
},PHP_INT_MAX);

function account_preview($state) {
    $preview=$GLOBALS['serviam_account']??[];
    if (!current_user_can('manage_options') || empty($preview['preview'])) return;
    $id=$preview['preview_person']??0;
    $person=$state['people'][$id]??null;
    if (!$person) return;
    $card=static function($title,$fields) {
        echo '<section class="uk-card uk-card-default uk-card-body"><h3>'.esc_html($title).'</h3><dl class="sv-account-info">';
        foreach ($fields as $label=>$value) echo '<div><dt>'.esc_html($label).'</dt><dd>'.esc_html($value?:'Not set').'</dd></div>';
        echo '</dl></section>';
    };
    $card($person['name'],['Profile email'=>$person['email'],'Mobile'=>display_phone($person['phone']??'')]);
    $found=false;
    foreach ($state['accounts']??[] as $key=>$a) {
        if (!in_array($id,$a['holders']??$a['people']??[],true)) continue;
        $found=true;
        [$last,$password]=account_progress($key,$a);
        $shared=isset($a['shared_family']) || count($a['people']??[])>1;
        $card(($shared?'Shared login':'Portal login').' · '.($a['active']?'Enabled':'Disabled'),[
            'Username'=>$a['login']??'','Sign-in email'=>$a['code_email']??'',
            'Text codes'=>sms_enabled()?display_phone($a['code_phone']??''):'Texting is off',
            'Last sign-in'=>$last,'Password status'=>$password
        ]);
    }
    if (!$found) echo '<p>No login is registered to this minister. A family member may manage their schedule.</p>';
    else echo '<details class="uk-card uk-card-default uk-card-body"><summary>Change password</summary><p>In their own account, the minister enters a new password (12–72 characters), confirms it and selects <strong>Save password</strong>.</p></details>
        <p>Ministers can also select <strong>Sign out of Serviam</strong> on this tab.</p>';
}

function administrator_preview($state) {
    $profiles=[];
    $selected=absint($_GET['serviam_view']??0);
    foreach ($state['people'] as $id=>$p) {
        if (!$p['active']) continue;
        $profiles[$id]=$p['name'];
        if (!$selected && $p['email'] && !strcasecmp($p['email'],wp_get_current_user()->user_email)) $selected=$id;
    }
    sort_minister_options($profiles,$state['people']);
    if (!isset($profiles[$selected])) $selected=array_key_first($profiles);
    $a=['people'=>$selected?[$selected]:[],'roles'=>[],'active'=>true];
    foreach ($state['accounts']??[] as $account) {
        if ($account['active'] && in_array($selected,$account['people'],true)) {
            $a=array_diff_key($account,['hash'=>1,'version'=>1]);
            if ($account['people']===[$selected]) break;
        }
    }
    $GLOBALS['serviam_account']=$a+['preview'=>true,'preview_person'=>$selected,'children'=>parent_children($state,$a)];
    ob_start();
    echo '<div class="sv-admin"><span>Administrator preview · Read only</span>';
    if (linked_profile($state)) echo '<a href="'.esc_url(volunteer_url()).'">Return to my schedule</a>';
    else echo '<a href="'.esc_url(manager_url('accounts')).'">Connect my minister profile</a>';
    if ($profiles) {
        echo '<form method="get">';
        foreach (['serviam_portal','page_id','p','sv_page','sv_view','sv_month'] as $key) if (isset($_GET[$key])) hidden($key,sanitize_key($_GET[$key]));
        echo '<label>View as ';
        dropdown('serviam_view',$profiles,$selected);
        echo '</label><button>View</button></form>';
    } else echo '<p>Add an active minister to preview the portal.</p>';
    echo '</div>';
    return ob_get_clean();
}

foreach (PORTAL_PARTS as $tag=>$part) add_shortcode($tag,function()use($part){
    load_serviam();
    // The built-in portal renders its content before wp_head runs the theme's enqueue hooks.
    if (did_action('wp_enqueue_scripts') || PHP_SAPI==='cli') portal_assets();
    else $GLOBALS['serviam_needs_portal']=true;
    try {
        $html=portal_content($part);
        if ($html==='') return '';
        if ($part==='all' && manager_page()) return '<div data-sv-portal="all" class="sv-manager alignwide">'.$html.'</div>';
        return '<div data-sv-portal="'.esc_attr($part).'" class="serviam-portal uk-container alignwide">'.$html.'</div>';
    } finally {
        // Never leave a preview identity available to later shortcode callbacks.
        if (!empty($GLOBALS['serviam_account']['preview'])) $GLOBALS['serviam_account']=null;
    }
});
