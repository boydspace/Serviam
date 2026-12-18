<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Keep operational timestamps separate from the roster's optimistic edit lock.
add_action('parish_reminder_tick',function(){
    update_option('serviam_tick_started',time(),false);
},1);
add_action('parish_reminder_tick',function(){
    update_option('serviam_tick_completed',time(),false);
},99);

function diagnostic_time($time) {
    return $time?wp_date('M j, Y · g:i a',(int)$time):'Not observed yet';
}

function mail_route() {
    $plugins=[];
    if (defined('WPMS_PLUGIN_FILE')) {
        $file=WPMS_PLUGIN_FILE;
        $meta=is_readable($file)?get_file_data($file,['name'=>'Plugin Name','version'=>'Version']):[];
        $pro=stripos($meta['name']??'',' Pro')!==false || str_contains(plugin_basename($file),'wp-mail-smtp-pro/');
        $plugins[]=trim(($pro?'WP Mail SMTP Pro':'WP Mail SMTP').' '.($meta['version']??''));
    }
    if (defined('FLUENTMAIL_PLUGIN_FILE')) {
        $file=FLUENTMAIL_PLUGIN_FILE;
        $meta=is_readable($file)?get_file_data($file,['version'=>'Version']):[];
        $plugins[]=trim('FluentSMTP '.($meta['version']??''));
    }
    return $plugins?implode(' + ',$plugins):'WordPress mail';
}

function mail_route_check($route) {
    if (str_contains($route,' + ')) return ['Review',$route.' detected together. Use only one SMTP plugin and test again.'];
    if ($route==='WordPress mail') return ['Info','Serviam uses wp_mail(). WP Mail SMTP and FluentSMTP were not detected. Other mail handlers may be active.'];
    return ['Info',$route.' detected. Configure the sender and connection in that plugin. Send a Serviam test and verify receipt.'];
}

function diagnostic_checks($state) {
    global $wp_version,$shortcode_tags;
    $checks=[];
    $add=function($group,$label,$status,$detail)use(&$checks){
        $checks[$group][]=[$label,$status,$detail];
    };
    $add('Website','WordPress & PHP',PHP_VERSION_ID>=80000?'OK':'Review',"WordPress $wp_version · PHP ".PHP_VERSION.' · Serviam requires PHP 8.0 or later.');
    $add('Website','Secure portal',is_ssl() && wp_parse_url(home_url(),PHP_URL_SCHEME)==='https'?'OK':'Review','Use HTTPS for the website and portal.');
    $crypto=function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
    $add('Website','Backup encryption',$crypto?'OK':'Review',$crypto?'OpenSSL is available.':'Enable PHP OpenSSL before transferring a backup.');
    $zone=wp_timezone_string();
    $add('Website','Automatic backups',...backup_health());
    [$limit,$message]=count_import_support();
    $add('Website','Attendance spreadsheet import',$limit?'OK':'Review',$message);
    $add('Scheduled tasks','Parish clock',str_contains($zone,'/')?'Info':'Review',"$zone · ".diagnostic_time(time()).' · Confirm the local time in WordPress Settings → General.');
    $next=wp_get_scheduled_event('parish_reminder_tick');
    $ok=$next && $next->interval===HOUR_IN_SECONDS && $next->timestamp>=time()-HOUR_IN_SECONDS;
    $add('Scheduled tasks','Hourly check',$ok?'OK':'Review',$next?'Next scheduled check · '.diagnostic_time($next->timestamp).($ok?'':'. Check the host’s cron configuration.'):'Missing. Reload the site and check WordPress cron.');
    $external=defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
    $add('Scheduled tasks','Task trigger',$external?'Review':'Info',$external?'Page visits do not trigger cron. Confirm a server task runs wp-cron.php.':'WordPress cron enabled. Low traffic can delay reminders.');
    $last=(int)get_option('serviam_tick_completed',0);
    $start=(int)get_option('serviam_tick_started',0);
    $stalled=$start>$last && time()-$start>900;
    $add('Scheduled tasks','Last completed check',$stalled || ($last && time()-$last>7200)?'Review':($last?'OK':'Info'),diagnostic_time($last).($stalled?' · A run started over 15 minutes ago without finishing.':(!$last?' · Check again after the first hourly run.':'')));
    $rules=[];
    foreach (reminder_schedule($state) as $days=>$row) {
        $rules[]=$days.' '.($days===1?'day':'days').' before at '.($row['time']?:'service time').' · '.($row['email_only']?'email only':'minister preference');
    }
    $enabled=!empty($state['reminders']) && $rules;
    $add('Email & reminders','Master communication switch',communications_paused()?'Review':'OK',communications_paused()?'All Serviam email and texts are paused in Settings.':'Sending enabled.');
    $add('Email & reminders','Assignment reminders',$enabled?'OK':'Review',$enabled?implode(' / ',$rules):'Off. Enable reminders and choose days in Settings.');
    $mail=get_option('serviam_email_test',[]);
    $route=mail_route();
    $add('Email & reminders','WordPress mail routing',...mail_route_check($route));
    $same=$mail && ($mail['route']??'')===$route;
    $detail='No test recorded yet. Use the test link below.';
    if ($mail) {
        $detail=diagnostic_time($mail['at']).' · '.($mail['route']??'Previous configuration');
        $detail.=!empty($mail['paused'])?' · Test skipped while paused.':(!empty($mail['ok'])?' · WordPress accepted the test. Confirm receipt in the inbox.':' · Test failed. Check your mail provider.');
        if (!$same) $detail.=' Run another test with the current plugin.';
    }
    $add('Email & reminders','Last Serviam test email',!$mail?'Info':($same && !empty($mail['ok'])?'OK':'Review'),$detail);
    $problems=$waiting=0;
    foreach ($state['events'] as $event) {
        if (!$event['live'] || !upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if (!coverage_open($event,$slot)) continue;
            $path=coverage_path($event,$i);
            if ($path[0]==='invites' && invitation_slot($event,$slot['role'])!==$i) continue;
            $record=coverage_entry($event,$path);
            if (!empty($record['failed']) || !empty($record['no_recipients'])) $problems++;
            if ($slot['who'] && empty($record['started'])) $waiting++;
        }
    }
    $add('Email & reminders','Coverage outreach',$problems+$waiting?'Review':'OK',"$problems delivery issues · $waiting substitute requests awaiting review.");
    $version=defined('ADORATION_SCHEDULER_VERSION')?ADORATION_SCHEDULER_VERSION:'';
    $add('Plugin compatibility','Adoration Scheduler',$version && version_compare($version,'1.0.11','<')?'Review':'Info',$version?"Version $version · ".(version_compare($version,'1.0.11','<')?'Update to address the known Action Scheduler conflict.':'Includes the 1.0.11 Action Scheduler fix.'):'Not detected.');
    $add('Plugin compatibility','Action Scheduler','Info',(class_exists('ActionScheduler',false)?'Loaded. ':'Not detected. ').'Serviam uses WordPress cron independently.');
    $conflicts=[];
    foreach (PORTAL_PARTS as $tag=>$part) {
        $handler=$shortcode_tags[$tag]??null;
        if (!$handler instanceof \Closure || wp_normalize_path((new \ReflectionFunction($handler))->getFileName())!==wp_normalize_path(__DIR__.'/portal-layout.php')) $conflicts[]=$tag;
    }
    $add('Plugin compatibility','Portal shortcodes',$conflicts?'Review':'OK',$conflicts?'Missing or replaced · '.implode(', ',$conflicts):'All Serviam portal shortcodes are registered.');
    return $checks;
}

function diagnostics_screen($state) {
    if (!current_user_can('manage_options')) return;
    $checks=diagnostic_checks($state);
    $count=count(array_filter(array_merge(...array_values($checks)),fn($row)=>$row[1]==='Review'));
    echo '<section class="sv-health"><a href="'.esc_url(url('settings')).'">← Settings</a><h2>Diagnostics</h2><p><strong>'.($count?"$count to review":'No flagged checks').'</strong> · '.esc_html(diagnostic_time(time())).'</p><p>These checks do not send messages or run scheduled tasks. They cannot guarantee compatibility with every plugin or confirm inbox delivery.</p>';
    echo '<div class="line"><a class="button" href="'.esc_url(add_query_arg('diagnostics',1,url('settings'))).'">Refresh checks</a><a class="button" href="'.esc_url(add_query_arg('template','login_email',url('messages'))).'">Prepare test email</a><a class="button" href="'.esc_url(add_query_arg('template','outreach',url('messages'))).'">Review coverage</a></div></section>';
    foreach ($checks as $group=>$rows) {
        echo '<section class="sv-health"><h2>'.esc_html($group).'</h2>';
        foreach ($rows as [$label,$status,$detail]) echo '<div class="sv-check"><strong>'.esc_html($label).'</strong><span class="sv-check-'.esc_attr($status).'">'.esc_html($status).'</span><div>'.esc_html($detail).'</div></div>';
        echo '</section>';
    }
}
