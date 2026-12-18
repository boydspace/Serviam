<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function launch_entry() {
    if (!current_user_can('manage_options')) return;
    echo '<div class="sv-launch" data-launch-url="'.esc_url(admin_url('admin-ajax.php')).'" data-front="'.(int)!empty($GLOBALS['sv_schedule_front']).'" data-nonce="'.esc_attr(wp_create_nonce('serviam_launch')).'">
    <div class="sv-launch-head"><div><strong>Parish Launch Wizard</strong><br>Check site readiness and resume your parish checklist.</div>
    <button type="button" class="button button-primary" data-launch="open">Open wizard</button></div>
    <div role="status"></div><div data-launch-body></div></div>';
}

function launch_pages() {
    $pages=[];
    foreach (get_posts(['post_type'=>'page','post_status'=>['publish','draft'],'has_password'=>false,
        's'=>'my_ministry_schedule','posts_per_page'=>-1,'orderby'=>'ID','order'=>'ASC']) as $page) {
        if (has_shortcode($page->post_content,'my_ministry_schedule')) $pages[$page->post_status]??=$page->ID;
    }
    return $pages;
}

function launch_steps($state) {
    $checks=diagnostic_checks($state);
    $settings=url('settings');
    $diagnostics=add_query_arg('diagnostics',1,$settings);
    $site=[];
    $required=true;
    foreach ($checks as $group=>$rows) foreach ($rows as [$label,$status,$detail]) {
        if ($group==='Email & reminders' || $label==='Automatic backups') continue;
        if ($status==='Review' || in_array($label,['Adoration Scheduler','Last completed check','Parish clock'],true))
            $site[]="$label · $detail";
        if ($status==='Review' && !in_array($label,['Parish clock','Task trigger'],true)) $required=false;
    }
    $pages=launch_pages();
    $portal=!empty($pages['publish']);
    $portalLinks=$portal?['Open portal'=>get_permalink($pages['publish'])]:[];
    if (!$portal && isset($pages['draft']) && current_user_can('edit_post',$pages['draft']))
        $portalLinks['Review draft']=admin_url('post.php?post='.$pages['draft'].'&action=edit');
    $mail=get_option('serviam_email_test',[]);
    $mailOK=!empty($mail['ok']) && empty($mail['paused']) && ($mail['route']??'')===mail_route() && mail_route_check(mail_route())[0]!=='Review';
    $paused=communications_paused();
    $active=count(array_filter($state['people'],fn($p)=>!empty($p['active'])));
    $accounts=count($state['accounts']??[]);
    $published=array_filter($state['events'],fn($e)=>$e['live'] && upcoming($e));
    $drafts=count(array_filter($state['events'],fn($e)=>!$e['live'] && upcoming($e)));
    $review=schedule_review($state,$published);
    $coverage=explode("\n",$review['summary'])[0];
    [$health,$backup]=backup_health();
    $cloud=get_option(CLOUD_ACCOUNT);
    $check=get_option('serviam_cloud_check',[]);
    $cloudOK=!$cloud || (!empty($check['ok']) && $check['at']>=time()-7200);
    $welcome=count(array_filter(welcome_candidates($state),fn($r)=>!in_array($r['mode'],['reset','started'],true)));
    $ready=!$paused;
    $steps=[];
    $add=function($key,$name,$available,$facts,$task,$links,$version='')use(&$steps){
        $fingerprint=hash('sha256',serialize([home_url(),$key,$version]));
        $saved=get_option('serviam_launch_'.$key,[]);
        $done=$available && ($saved['fingerprint']??'')===$fingerprint;
        $steps[$key]=compact('name','available','facts','task','links','fingerprint','done','saved');
    };
    $add('site','System requirements',$required,implode("\n",$site),
        'Check HTTPS, PHP, encryption, Adoration Scheduler and cron. Confirm the parish time zone and verify that the hourly task runs on this host.',
        ['Run diagnostics'=>$diagnostics,'WordPress time zone'=>admin_url('options-general.php')],wp_timezone_string());
    $add('brand','Parish branding',true,($state['parish_name']??'')?:'Using the default parish name.',
        'Check the parish name and logo in the portal and on the tablet. The default emblem is available if you prefer it.',
        ['Edit branding'=>$settings.'#branding','Tablet preview'=>kiosk_url('',true)],$state['parish_name']??'');
    $add('data','Ministers and services',$active && $state['roles'] && $state['services'],backup_counts($state)." · $active active ministers",
        'Import a transfer or CSV if needed. Review family links, qualifications and service times. A full transfer replaces existing records. Check communications before adding ministers.',
        ['Import data'=>add_query_arg('history','backups',$settings).'#transfer','Ministers'=>url('people'),'Services'=>url('services')],get_option('parish_tablet_version','1'));
    $add('portal','Minister portal',$portal,$portal?'Published · '.get_permalink($pages['publish']):'Publish a page containing [my_ministry_schedule].',
        'Use one portal page for all sections. Exclude the page from caching and test sign-in in a private browser window. The tablet uses /checkin/ separately.',
        $portalLinks,$pages['publish']??0);
    $add('tablet','Sacristy tablet',true,'Device pairing needs an on-site check.',
        'Generate a pairing code, open Check-in on the tablet and pair it. Try the demo and verify the live schedule. If your parish does not use a tablet, confirm that decision here.',
        ['Pairing code'=>$settings.'#tablet','Open Check-in'=>kiosk_url(),'Try demo'=>kiosk_url('',true)],get_option('parish_tablet_version','1'));
    $add('backup','Backups and recovery',$health==='OK' && $cloudOK,$backup."\n".($cloud?CLOUD_NAMES[$cloud['provider']].($cloudOK?' · Authorization checked':' · Test connection required'):'Local only · Keep an encrypted copy off site.'),
        'Enable a schedule and run Back up now. Keep the password separately. Download a copy and preview a restore without confirming it.',
        ['Backup settings'=>add_query_arg('history','backups',$settings),'Backup history'=>url('dashboard').'#sv-backups']);
    $add('schedule','Review schedules',$published && !$review['blocked'],$coverage." · $drafts upcoming draft services".($review['blocked']?"\nPublished assignments have conflicts.":''),
        'Review assignments, rotations, holiday exceptions and open positions. Resolve blocking conflicts and publish the intended dates. Publishing may send email if sending is enabled.',
        ['Schedules'=>url('schedule'),'Import legacy schedule'=>add_query_arg('legacy',1,$settings)]);
    $add('sending','Communications',$ready,($paused?'Email and texts paused':'Sending enabled').' · '.(!empty($state['reminders'])?'Reminders enabled':'Reminders off'),
        'Check pending outreach, reminder timing and recipients before enabling sending. Resuming allows scheduled messages and real email tests. Keep staging paused when using parish data.',
        ['Sending controls'=>$settings.'#communications','Reminders'=>$settings.'#reminders','Outreach'=>add_query_arg('template','outreach',url('messages'))]);
    $add('mail','Verify email delivery',$mailOK && $ready,mail_route().' · '.($mailOK?'WordPress accepted the test on '.diagnostic_time($mail['at']):'A successful test with the current mail route is needed.'),
        'Send a test to yourself and confirm it arrived in your inbox. WordPress acceptance alone cannot verify delivery.',
        ['Prepare test email'=>add_query_arg('template','login_email',url('messages')),'Delivery log'=>add_query_arg('template','delivery',url('messages'))],[$mail['at']??0,mail_route()]);
    $add('welcome','Welcome ministers',$ready && $portal && $mailOK && $accounts && $published && !$review['blocked'],
        "$accounts accounts · $welcome eligible for welcome email review",
        'Review access and shared contacts. Test with a pilot group first. Send welcome emails only to intended recipients and check the delivery log. Reissuing passwords signs out existing sessions. Confirm when invitations are handled.',
        ['Welcome campaigns'=>campaign_url(),'Portal accounts'=>url('accounts'),'Delivery log'=>add_query_arg('template','delivery',url('messages'))],get_option('parish_tablet_version','1'));
    return $steps;
}

function launch_render($steps,$selected='') {
    $todo=array_keys(array_filter($steps,fn($s)=>!$s['done']));
    $selected=$selected?:($todo[0]??'summary');
    $keys=array_keys($steps);
    $total=count($steps);
    $count=$total-count($todo);
    echo '<div class="sv-launch-head"><strong>'.$count.' of '.$total.' reviewed</strong><progress value="'.$count.'" max="'.$total.'"></progress><button type="button" class="button" data-launch="refresh">Recheck</button></div><div class="sv-launch-grid"><nav aria-label="Launch steps">';
    foreach ($steps as $key=>$step) {
        $status=$step['done']?'Reviewed':($step['available']?'Review':'Needs setup');
        echo '<button type="button" data-launch="visit" data-key="'.$key.'" '.($key===$selected?'aria-current="step"':'').'>'.esc_html($step['name']).'<small>'.$status.'</small></button>';
    }
    echo '<button type="button" data-launch="visit" data-key="summary" '.($selected==='summary'?'aria-current="step"':'').'>Launch summary</button></nav><div class="sv-launch-pane" data-current="'.esc_attr($selected).'">';
    if ($selected==='summary') {
        echo '<h3 tabindex="-1">'.($todo?'Outstanding steps':'Checklist reviewed').'</h3>';
        foreach ($todo as $key) echo '<p><button type="button" class="button" data-launch="visit" data-key="'.$key.'">'.esc_html($steps[$key]['name']).'</button></p>';
        echo '<p>Progress is shared by this site’s WordPress administrators. This checklist does not switch the site live, publish schedules or send invitations. Verify a minister sign-in, sign-up and substitute request before rollout.</p>';
    } else {
        $s=$steps[$selected];
        $i=array_search($selected,$keys,true);
        echo '<h3 tabindex="-1">Step '.($i+1).' · '.esc_html($s['name']).'</h3><p>'.esc_html($s['task']).'</p><div class="sv-launch-facts">'.nl2br(esc_html($s['facts'])).'</div>';
        echo '<div class="line">';
        foreach ($s['links'] as $label=>$link) echo '<a class="button" target="_blank" rel="noopener" href="'.esc_url($link).'">'.esc_html($label).' ↗</a>';
        if ($selected==='portal' && !$s['links'] && current_user_can('edit_pages')) echo '<button type="button" class="button" data-launch="draft">Create portal draft</button>';
        echo '</div><p>Setup opens in a new tab. Return here and choose Recheck.</p>';
        if ($s['done']) echo '<p>Reviewed · '.esc_html(diagnostic_time($s['saved']['at'])).'</p>';
        if (!$s['available']) echo '<p><strong>Needs setup.</strong> '.esc_html([
            'site'=>'Resolve flagged system checks in Diagnostics.',
            'data'=>'Add active ministers, ministries and service times.',
            'portal'=>'Publish the portal page.',
            'backup'=>'Verify a current automatic backup and any configured cloud destination.',
            'schedule'=>'Publish upcoming services and clear assignment conflicts.',
            'sending'=>'Sending is paused.',
            'mail'=>'Enable sending and run a successful test with one mail route.',
            'welcome'=>'Check portal, accounts, published schedules, sending and mail test.'
        ][$selected]??'Check settings.').'</p>';
        echo '<div class="line">';
        if ($i) echo '<button type="button" class="button" data-launch="visit" data-key="'.$keys[$i-1].'">Back</button>';
        if ($s['available']) echo '<button type="button" class="button button-primary" data-launch="'.($s['done']?'undo':'confirm').'" data-version="'.$s['fingerprint'].'">'.($s['done']?'Reopen step':'Mark reviewed &amp; continue').'</button>';
        echo '<button type="button" class="button" data-launch="visit" data-key="'.($keys[$i+1]??'summary').'">'.($s['done']?'Next':'Skip for now').'</button></div>';
    }
    echo '</div></div>';
}

function launch_action($action,$key,$version='') {
    require_valid(current_user_can('manage_options'));
    $steps=launch_steps(read_state()[0]);
    require_valid(isset($steps[$key]) || $key==='summary' || ($action==='open' && $key===''));
    if ($action==='draft') {
        require_valid($key==='portal' && current_user_can('edit_pages') && !launch_pages(),'Check existing portal pages and page permissions.');
        $id=wp_insert_post(['post_type'=>'page','post_title'=>'Ministry Schedule','post_status'=>'draft','post_content'=>'[my_ministry_schedule]'],true);
        require_valid($id && !is_wp_error($id),'Could not create a portal draft.');
        activity_record('setup','Created portal draft','Ministry Schedule');
        $steps=launch_steps(read_state()[0]);
    } elseif (in_array($action,['confirm','undo'],true)) {
        require_valid(isset($steps[$key]) && hash_equals($steps[$key]['fingerprint'],$version),'Settings changed. Recheck this step.');
        if ($action==='confirm') {
            require_valid($steps[$key]['available'],'This step needs setup. Recheck to see the latest status.');
            $record=['fingerprint'=>$version,'at'=>time()];
            update_option('serviam_launch_'.$key,$record,false);
            require_valid(get_option('serviam_launch_'.$key)===$record,'Could not save progress.');
            $steps[$key]['done']=true;
        } else {
            delete_option('serviam_launch_'.$key);
            $steps[$key]['done']=false;
        }
        activity_record('setup',$action==='confirm'?'Reviewed launch step':'Reopened launch step',$steps[$key]['name']);
        if ($action==='confirm') {
            $keys=array_keys($steps);
            $key=$keys[array_search($key,$keys,true)+1]??'summary';
        }
    } else require_valid(in_array($action,['open','visit','refresh'],true));
    ob_start();
    launch_render($steps,$key);
    return ob_get_clean();
}

add_action('wp_ajax_serviam_launch',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_launch','nonce',false)) wp_send_json_error('Refresh the dashboard to continue.',403);
    $GLOBALS['sv_schedule_front']=!empty($_POST['front']);
    try {
        $html=launch_action(field('task'),field('step',false),field('version',false));
    } catch (\InvalidArgumentException $e) { wp_send_json_error($e->getMessage(),400); }
    wp_send_json_success($html);
});
