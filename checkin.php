<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const TABLET_IDLE_DEFAULT=90;
const TABLET_IDLE_MIN=15;
const TABLET_IDLE_MAX=3600;

function tablet_idle_seconds($state) {
    $seconds=$state['tablet_idle_seconds']??null;
    return is_int($seconds) && $seconds>=TABLET_IDLE_MIN && $seconds<=TABLET_IDLE_MAX
        ? $seconds : TABLET_IDLE_DEFAULT;
}

function save_tablet_timeout(&$state,$value) {
    $seconds=filter_var($value,FILTER_VALIDATE_INT,['options'=>[
        'min_range'=>TABLET_IDLE_MIN,'max_range'=>TABLET_IDLE_MAX
    ]]);
    require_valid($seconds!==false,'Enter a whole number of seconds from '.TABLET_IDLE_MIN.' to '.TABLET_IDLE_MAX.'.');
    $state['tablet_idle_seconds']=$seconds;
    return 'Welcome screen timer saved. Tablets will use it the next time a service page loads.';
}

function kiosk_url($key='', $demo=false) {
    $args=$demo?['ministry_checkin'=>'demo']:[];
    if ($key!=='') $args['service']=$key;
    return add_query_arg($args,home_url('/checkin/'));
}

function kiosk_services_url($demo=false) {
    return add_query_arg('view','services',kiosk_url('',$demo));
}

function checkin_events($state) {
    $today=current_time('Y-m-d');
    return array_filter($state['events'],fn($event)=>$event['live'] && $event['date']===$today);
}

function tablet_key() {
    return hash_hmac('sha256','serviam-paired-v2-'.get_current_blog_id().'-'.get_option('parish_tablet_version','1'),wp_salt('auth'));
}

function issue_tablet_code() {
    require_valid(isset(management_tabs(null,true)['settings']),'Administrator access required.');
    $code=sprintf('%08d',random_int(0,99999999));
    $record=['hash'=>hash_hmac('sha256',$code,tablet_key()),'until'=>time()+600,'tries'=>5];
    require_valid(set_transient('serviam_pairing',$record,600),'Could not create a pairing code.');
    return $code;
}

function redeem_tablet_code($code) {
    $record=get_transient('serviam_pairing');
    if (!$record || $record['until']<=time() || !delete_transient('serviam_pairing')) return false;
    if (hash_equals($record['hash'],hash_hmac('sha256',$code,tablet_key()))) return true;
    if (--$record['tries']>0) set_transient('serviam_pairing',$record,max(1,$record['until']-time()));
    return false;

}

function paired_tablet() {
    $cookie=$_COOKIE['parish_tablet']??'';
    return is_string($cookie) && hash_equals(hash('sha256',tablet_key()),$cookie);
}

function checkin_access() {
    return paired_tablet() || current_user_can('manage_options');
}

function arrival_action($key) {
    return 'parish_arrival_'.$key.'_'.(paired_tablet()?tablet_key():'wp');
}

function arrival_revision($key,$i,$slot) {
    return wp_create_nonce(arrival_action($key).'_'.$i.'_'.hash('sha256',serialize($slot)));
}

function undo_checkin(&$state,$key,$i) {
    $slot=&$state['events'][$key]['slots'][$i];
    if (isset($slot['original'])) {
        if ($slot['original']) {
            [$busy]=workload($state);
            require_valid(isset($state['people'][$slot['original']]) && can_cover($state,$slot['original'],$key,$i,$busy),
                'Original minister is no longer available. Choose another replacement or contact the coordinator.');
        }
        $slot['who']=$slot['original'];
    }
    unset($slot['arrival'],$slot['original']);
}

function record_arrival($key,$i,$person,$replacement=0,$revision='') {
    require_valid(checkin_access(),'This account cannot check in ministers.');
    [$state,$raw]=read_state();
    $event=checkin_events($state)[$key]??null;
    $before=$state;
    require_valid(($person || $replacement) && isset($event['slots'][$i]) && $event['slots'][$i]['who']===$person,
        'The schedule changed. Refresh before signing in.');
    $slot=&$state['events'][$key]['slots'][$i];
    if ($revision!=='') {
        require_valid(!empty($slot['arrival']) && hash_equals(arrival_revision($key,$i,$slot),$revision),
            'This sign-in has changed. Refresh before correcting it.');
        if (!$replacement) {
            undo_checkin($state,$key,$i);
            persist($state,$raw);
            administrator_activity($before,$state,'undo_arrival');
            return;
        }
    } elseif (!empty($slot['arrival'])) {
        require_valid(!$replacement,'This minister has already signed in.');
        return;
    }
    if (!$replacement) require_valid(!certification_gaps($state,$state['people'][$person],$slot['role'],$event['date']),'Please check with the coordinator before signing in.');
    if ($replacement) {
        [$busy]=workload($state);
        require_valid(isset($state['people'][$replacement]) && $replacement!==$person &&
            can_cover($state,$replacement,$key,$i,$busy),'This minister is unavailable or already scheduled.');
        $slot['original']??=$person;
        if ($slot['original']===$replacement) unset($slot['original']);
        $slot['who']=$replacement;
    }
    $slot['arrival']??=time();
    unset($slot['request'],$slot['offer'],$slot['outreach']);
    persist($state,$raw);
    administrator_activity($before,$state,'arrival');
    notify_sub_closed($state,$event['slots'][$i],$key,$i);
}

function demo_roster() {
    return [
        'roles'=>[1=>'Lector',2=>'Eucharistic Minister',3=>'Greeter'],
        'people'=>[1=>['name'=>'Alex Rivera'],2=>['name'=>'Sam Taylor'],3=>['name'=>'Jordan Lee'],4=>['name'=>'Morgan Patel'],
            5=>['name'=>'Jamie Kim','roles'=>[1,2]],6=>['name'=>'Avery Bell','roles'=>[2,3]],7=>['name'=>'Robin Cruz','roles'=>[1,3]]],
        'services'=>[1=>['name'=>'Morning Mass','track_headcount'=>true],2=>['name'=>'Evening Mass','track_headcount'=>true]],
        'events'=>[
            'morning'=>['live'=>true,'service'=>1,'date'=>current_time('Y-m-d'),'start'=>'09:00','end'=>'10:00',
                'slots'=>[['role'=>1,'who'=>1],['role'=>2,'who'=>2],['role'=>2,'who'=>0],['role'=>3,'who'=>4]]],
            'evening'=>['live'=>true,'service'=>2,'date'=>current_time('Y-m-d'),'start'=>'17:00','end'=>'18:00',
                'slots'=>[['role'=>1,'who'=>4],['role'=>3,'who'=>1],['role'=>3,'who'=>0]]]
        ]
    ];
}

function search_fill_ins($state,$key,$index,$term,$demo=false) {
    $event=checkin_events($state)[$key]??null;
    $slot=$event['slots'][$index]??null;
    if (!$slot || trim($term)==='') return [];
    if (!$demo) [$busy]=workload($state);
    $matches=[];
    foreach ($state['people'] as $id=>$p) {
        if (stripos(remove_accents($p['name']),remove_accents($term))===false) continue;
        if ($demo ? in_array($slot['role'],$p['roles']??[]) :
            eligible_for_service($state,$p,$event,$slot['role'],$busy[$id][$event['date']]??[])) {
            $matches[$id]=$p['name'];
        }
    }
    sort_minister_options($matches,$state['people'],false);
    $duplicates=array_count_values($matches);
    $result=[];
    foreach (array_slice($matches,0,12,true) as $id=>$name) {
        $result[]=['id'=>$id,'name'=>$name,'label'=>$duplicates[$name]>1?"$name (#$id)":$name];
    }
    return $result;
}

function kiosk_content($state,$key,$demo) {
    $writable=$demo || checkin_access();
    $events=checkin_events($state);
    headcount_button($state,$events,$key,$demo);
    if ($demo) echo '<aside>Practice mode · Sample names only. Reload to reset.</aside>';
    echo '<div class="date">'.esc_html(wp_date('l, F j, Y')).'</div>';
    if (!isset($events[$key])) {
        echo '<h1>Minister sign-in</h1>';
        if (!$events) echo '<p>No published services for today. Please check with your coordinator.</p>';
        else echo '<p>Choose your service to get started.</p>';
        foreach ($events as $id=>$e) {
            $label=$state['services'][$e['service']]['name'];
            if (!empty($e['plan'])) $label.=' · '.implode(', ',array_intersect_key($state['roles'],array_flip(array_column($e['slots'],'role'))));
            echo '<a class="tile" href="'.esc_url(kiosk_url($id,$demo)).'"><span>'.esc_html($label).'<small>'.esc_html(clock_time($e['start']).' – '.clock_time($e['end'])).'</small></span><b aria-hidden="true">→</b></a>';
        }
        return;
    }
    $event=$events[$key];
    echo '<h1>'.esc_html($state['services'][$event['service']]['name']).'</h1><p>'.esc_html(clock_time($event['start']).' – '.clock_time($event['end'])).' · '.($writable?'Tap your name or choose Fill in.':'Schedule only · Use the sacristy tablet to sign in.').'</p>';
    $groups=[];
    $total=$arrived=0;
    foreach ($event['slots'] as $i=>$slot) {
        $groups[$slot['role']][$i]=$slot;
        $total++;
        if (!empty($slot['arrival'])) $arrived++;
    }
    if (!$total) { echo '<p>No ministers assigned. Please check with your coordinator.</p>'; return; }
    if ($writable) echo '<div class="meter"><progress aria-label="Ministers signed in" value="'.$arrived.'" max="'.$total.'"></progress><strong role="status"><span id="count">'.$arrived.'</span> of '.$total.' signed in</strong></div>';
    foreach ($groups as $role=>$slots) {
        echo '<h2>'.esc_html($state['roles'][$role]).'</h2><div class="grid">';
        foreach ($slots as $i=>$slot) {
            $name=$slot['who']?$state['people'][$slot['who']]['name']:'Open position';
            if (!$writable) {
                if ($slot['who']) {
                    $person=$state['people'][$slot['who']];
                    $parts=isset($person['first_name'],$person['last_name'])
                        ? [$person['first_name'],$person['last_name']]
                        : preg_split('/\s+/u',trim($name));
                    $name=$parts[0];
                    if (count($parts)>1 && preg_match('/^\X/u',end($parts),$initial)) $name.=' '.$initial[0].'.';
                }
                echo '<div class="tile">'.esc_html($name).'</div>';
                continue;
            }
            $done=!empty($slot['arrival']);
            echo '<form data-role="'.(int)$role.'" method="post" action="'.esc_url(kiosk_url($key,$demo)).'">';
            hidden('slot',$i);
            if (!$demo) {
                hidden('_wpnonce',wp_create_nonce(arrival_action($key)));
                hidden('person',$slot['who']);
                if ($done) hidden('correct_arrival',arrival_revision($key,$i,$slot));
            }
            echo '<button class="tile" '.($done?'type="button" aria-expanded="false"':(!$slot['who']?'disabled':'')).'><span>'.esc_html($name).'</span><b>'.($done?'✓ Signed in':($slot['who']?'Sign in':'Open')).'</b></button>';
            echo '<details><summary>'.($done?'Correct sign-in':($slot['who']?'Fill in for '.esc_html($name):'Fill in here')).'</summary>';
            echo '<button type="button" class="cover" data-undo '.($done?'':'hidden').'>Undo sign-in</button>';
            hidden('replacement','');
            echo '<label><span>'.($done?'Choose a replacement':'Find your name').'</span><input type="search" autocomplete="off" placeholder="Type first or last name"></label>';
            echo '<div class="matches" aria-live="polite"></div></details>';
            echo '</form>';
        }
        echo '</div>';
    }
    if ($writable) echo '<p class="help">Missing your name? Please see the service coordinator.</p>';
}

add_action('template_redirect',function(){
    $clean=kiosk_path($_SERVER['REQUEST_URI']??'');
    if (!$clean && !isset($_GET['ministry_checkin'])) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    nocache_headers();
    send_frame_options_header();
    header('X-Robots-Tag: noindex, nofollow');
    $demo=($_GET['ministry_checkin']??'')==='demo';
    if (!$demo || !current_user_can('manage_options')) suspend_endpoint();
    $key=sanitize_text_field(wp_unslash($_GET['service']??''));
    if (!$clean && $_SERVER['REQUEST_METHOD']==='GET') {
        wp_safe_redirect(kiosk_url($key,$demo));
        exit;
    }
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['lookup'])) {
        if (!$demo && (!checkin_access() || !wp_verify_nonce(field('_wpnonce',false),arrival_action($key)))) {
            wp_send_json_error(null,403);
        }
        $index=field('slot',false);
        if (!ctype_digit($index)) wp_send_json_error(null,400);
        $state=$demo?demo_roster():read_state()[0];
        wp_send_json_success(search_fill_ins($state,$key,(int)$index,field('lookup',false),$demo));
    }
    if (!$demo && $_SERVER['REQUEST_METHOD']==='POST') {
        if (isset($_POST['pair_code'])) {
            if (!redeem_tablet_code(field('pair_code',false))) {
                wp_safe_redirect(add_query_arg('pair','retry',kiosk_url()),303);
                exit;
            }

            setcookie('parish_tablet',hash('sha256',tablet_key()),['expires'=>time()+YEAR_IN_SECONDS,'path'=>COOKIEPATH?:'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
            wp_safe_redirect(kiosk_url(),303);
            exit;
        }
        if (isset($_POST['headcount_event'])) {
            try {
                $eventKey=field('headcount_event');
                require_valid(wp_verify_nonce(field('count_nonce'),'count_'.arrival_action($eventKey)),'Refresh the page and try again.');
                $saved=save_headcount($eventKey,field('count_revision'),field('headcount',false),isset($_POST['clear_count']));
                wp_send_json_success($saved);
            } catch (\InvalidArgumentException $ex) {
                wp_send_json_error($ex->getMessage(),400);
            }
        }
        check_admin_referer(arrival_action($key));
        try {
            $index=field('slot');
            require_valid(ctype_digit($index));
            $replacement=field('replacement',false);
            require_valid($replacement==='' || (ctype_digit($replacement) && (int)$replacement>0));
            record_arrival($key,(int)$index,absint(field('person')),(int)$replacement,field('correct_arrival',false));
            wp_safe_redirect(kiosk_url($key),303);
            exit;
        } catch (\InvalidArgumentException $ex) {
            wp_die(esc_html($ex->getMessage()).' <a href="'.esc_url(kiosk_services_url()).'">Return to services</a>','Minister sign-in');
        }
    }
    $branding=read_state()[0];
    $state=$demo?demo_roster():$branding;
    $welcome=$key==='' && ($_GET['view']??'')!=='services' && !isset($_GET['pair']);
    status_header(200);
    ?>
    <!doctype html><html <?php language_attributes(); ?>><head>
    <meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Serviam · Minister sign-in</title>
    <link rel="stylesheet" href="<?php echo esc_url(plugins_url('checkin.css',__FILE__)); ?>?v=<?php echo filemtime(__DIR__.'/checkin.css'); ?>">
    <script defer src="<?php echo esc_url(plugins_url('checkin.js',__FILE__)); ?>?v=<?php echo filemtime(__DIR__.'/checkin.js'); ?>"></script>
    </head><body data-mode="<?php echo $demo?'demo':'live'; ?>">
    <?php if ($welcome) : ?>
        <?php require __DIR__.'/checkin-welcome.php'; ?>
        <a id="count-open" href="<?= esc_url(kiosk_services_url($demo).'#attendance') ?>">Record attendance</a>
    <?php else : ?>
    <header data-welcome="<?php echo esc_url(kiosk_url('',$demo)); ?>" data-idle-seconds="<?= tablet_idle_seconds($branding) ?>"><?php echo serviam_brand($branding); ?>
    <nav aria-label="Check-in">
    <?php if ($key!=='') : ?><a href="<?php echo esc_url(kiosk_services_url($demo)); ?>">All services</a><?php endif; ?>
    <a href="<?php echo esc_url(kiosk_url('',$demo)); ?>">Done</a></nav></header>
    <main><?php kiosk_content($state,$key,$demo); ?>
    <?php if (!$demo && !paired_tablet() && $key==='') : ?>
        <details class="pair-device" <?php if (isset($_GET['pair'])) echo 'open'; ?>>
            <summary>Pair this tablet</summary>
            <?php if (isset($_GET['pair'])) echo '<p role="alert">Invalid or expired code. Check your code or request a new one.</p>'; ?>
            <p>Ask your parish administrator for a one-time code from Serviam Settings. Only pair a parish device.</p>
            <form method="post" action="<?php echo esc_url(kiosk_url()); ?>">
                <label>Pairing code <input type="text" inputmode="numeric" autocomplete="one-time-code" name="pair_code" pattern="[0-9]{8}" maxlength="8" required></label>
                <button class="cover">Enable sign-in</button>
            </form>
        </details>
    <?php endif; ?></main>
    <dialog aria-labelledby="confirm-name"><h2 id="confirm-name"></h2>
    <form method="dialog"><button value="cancel">Cancel</button><button value="yes">Yes, sign me in</button></form></dialog>
    <?php endif; ?>
    </body></html>
    <?php
    exit;
},0);
