<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function subscription_key($account,$person=0) {
    $seed=$person?($account['person_feeds'][$person]??''):($account['feed_seed']??'');
    if (empty($account['active']) || !$seed || empty($account['version'])) return '';
    return hash_hmac('sha256',home_url().'|'.$account['version'].'|'.($person?$person.'|':'').$seed,wp_salt('auth'));
}

function subscription_url($token) {
    return add_query_arg('serviam_calendar',$token,home_url('/','https'));
}

function set_person_feed(&$account,$person,$enable) {
    if ($enable) $account['person_feeds'][$person]=bin2hex(random_bytes(32));
    else unset($account['person_feeds'][$person]);
}

function change_subscription(&$state,$enable,$person=0) {
    $session=personal_session($state);
    require_valid(!empty($session['id']) && portal_account($state) && portal_profile_ids(),'A personal Serviam account is required for subscriptions.');
    $id=$session['id'];
    if ($person) {
        require_valid(owned($state['people'][$person]??null,$person),'This profile is unavailable.');
        set_person_feed($state['accounts'][$id],$person,$enable);
        return;
    }
    if ($enable) $state['accounts'][$id]['feed_seed']=bin2hex(random_bytes(32));
    else unset($state['accounts'][$id]['feed_seed']);
}

function subscription_data($state,$token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
    foreach ($state['accounts']??[] as $a) {
        if (empty($a['active']) || (empty($a['feed_seed']) && empty($a['person_feeds']))) continue;
        $ids=array_merge($a['people']??[],$a['family_profiles']??[],parent_children($state,$a));
        $active=array_filter($ids,fn($id)=>!empty($state['people'][$id]['active']));
        if (hash_equals(subscription_key($a),$token)) return calendar_data($state,$active);
        foreach (array_intersect($active,array_keys($a['person_feeds']??[])) as $person) {
            if (hash_equals(subscription_key($a,$person),$token)) return calendar_data($state,[$person],$state['people'][$person]['name']);
        }
    }
    return null;
}

add_action('template_redirect',function(){
    if (!isset($_GET['serviam_calendar'])) return;
    suspend_endpoint();
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    [$state]=read_state();
    $data=subscription_data($state,$_GET['serviam_calendar']);
    if ($data===null) {
        status_header(404);
        exit;
    }
    status_header(200);
    header('Content-Type: text/calendar; charset=UTF-8');
    header('Content-Disposition: inline; filename="serviam-family.ics"');
    if ($_SERVER['REQUEST_METHOD']!=='HEAD') echo $data;
    exit;
},-10);

function subscription_panel($state,$admin) {
    $open=($_GET['roster_saved']??'')==='subscription';
    echo '<details id="sv-subscribe"'.($open?' open':'').'><summary>Subscribe to calendar · Apple, Google &amp; Outlook</summary>';
    echo '<p>Choose the combined calendar or subscribe separately to give each person a color in your calendar app. Using both can show duplicate events. Published assignments update when your app refreshes.</p>';
    if ($admin) {
        echo '<p>Private links are available only when signed in as a minister.</p></details>';
        return;
    }
    $session=personal_session($state);
    $account=$state['accounts'][$session['id']??0]??[];
    if (empty($session['version']) || $session['version']!==($account['version']??null) || !empty($session['reset_only'])) {
        echo '<p>A personal Serviam account is required for subscriptions.</p></details>';
        return;
    }
    if (str_ends_with((string)wp_parse_url(home_url(),PHP_URL_HOST),'.test')) {
        echo '<p>This local test site is unreachable from external calendars. Use the public parish site for live updates.</p>';
    }
    echo '<p>Keep links private. Anyone with a link can read the assignments on that calendar.</p>';
    subscription_controls($account,0,'Everyone · combined calendar',$open);
    foreach (portal_profile_ids() as $id) {
        if (owned($state['people'][$id]??null,$id)) subscription_controls($account,$id,$state['people'][$id]['name'],$open);
    }
    echo '</details>';
}

function subscription_controls($account,$person,$name,$open) {
    $token=subscription_key($account,$person);
    $selected=$open && absint($_GET['sv_feed']??0)===$person;
    echo '<details'.($selected?' open':'').'><summary>'.esc_html($name).($token?' · Link active':'').'</summary>';
    if ($token) {
        $url=subscription_url($token);
        echo '<p><a href="'.esc_url(preg_replace('~^https:~','webcal:',$url),['webcal']).'">Subscribe in Apple Calendar</a></p>';
        echo '<label>Private calendar URL<input type="text" readonly value="'.esc_attr($url).'" data-sv-feed></label>';
        echo '<button type="button" data-sv-copy>Copy link</button> <span role="status"></span>';
        wp_enqueue_script('serviam-feed',plugins_url('calendar-feed.js',__FILE__),[],'1.49.0',true);
        echo '<p>In Google Calendar on a computer, choose Other calendars → + → From URL. Paste the link and select Add calendar.</p>';
        echo '<p>In Outlook on the web, choose Calendar → Add calendar → Subscribe from web. Paste the link, name the calendar and select Import.</p>';
        echo '<p>Revoking stops future updates on every connected device. Remove the old calendar from your app to clear saved events.</p>';
        portal_form('disable_feed',$person);
        finish('Revoke subscription link');
    } else {
        portal_form('enable_feed',$person);
        finish('Create private subscription link');
    }
    echo '</details>';
}
