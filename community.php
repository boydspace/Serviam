<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// One preference per service, with separate qualifying times for each staffing pattern.
function preference_periods($s) {
    $years=service_years($s);
    if ($years) {
        foreach ($years as $year) yield [$year['once'].' · '.clock_time($year['start']),array_keys($year['needs'])];
        return;
    }
    $months=$s['months']??[];
    $regular=array_diff(range(1,12),$months);
    $monthNames=static fn($list)=>implode(', ',array_map(fn($n)=>gmdate('M',gmmktime(0,0,0,$n,1,2026)),$list));
    $pattern=service_pattern_label($s).' ';
    if ($regular) yield [$pattern.clock_time($s['start']).($months?' · '.$monthNames($regular):''),array_keys($s['needs'])];
    if ($months) {
        yield [$pattern.clock_time($s['alt_start']).' · '.$monthNames($months),array_keys($s['alt_needs']??$s['needs'])];
    }
}

function ministry_choices($services) {
    $choices=[];
    foreach ($services as $id=>$s) {
        $annual=!empty($s['once']);
        foreach (preference_periods($s) as [$time,$roles]) {
            foreach ($roles as $role) {
                if ($annual) $choices[$role]['annual'][$id]=true;
                else $choices[$role][$id][]=$time;
            }
        }
    }
    return $choices;
}

function availability_assets() {
    wp_enqueue_style('serviam-availability',plugins_url('availability.css',__FILE__),[],filemtime(__DIR__.'/availability.css'));
    wp_enqueue_script('serviam-availability',plugins_url('availability.js',__FILE__),[],filemtime(__DIR__.'/availability.js'),true);
}

function availability_relatives($people,$id,$family,$admin) {
    if ($family==='') return [];
    $members=[];
    foreach ($people as $other=>$relative) {
        if ($id===$other || $relative['family']!==$family) continue;
        if (!$admin && !owned($relative,$other)) continue;
        $members[$other]=$relative['name'];
    }
    return $members;
}

function posted_family_dates($field='family_dates') {
    $raw=$_POST[$field]??'{}';
    require_valid(is_string($raw),'Check the family date selections.');
    $dates=json_decode(wp_unslash($raw),true,4);
    require_valid(is_array($dates),'Check the family date selections.');
    return $dates;
}

function share_unavailable(&$state,$id,$admin) {
    $dates=posted_family_dates();
    $p=$state['people'][$id];
    $members=availability_relatives($state['people'],$id,$p['family'],$admin);
    // Previously opened forms support only the complete household.
    if (!empty($_POST['family_away'])) {
        require_valid(!$dates && $members && $members===availability_relatives($state['people'],$id,$p['family'],true),'Reload the calendar and choose relatives again.');
        foreach (preg_split('/[\s,]+/',field('family_away'),-1,PREG_SPLIT_NO_EMPTY) as $date) $dates[$date]=array_keys($members);
    }
    apply_family_dates($state,$members,$dates,$p['away']);
}

function apply_family_dates(&$state,$members,$dates,$selected) {
    if (!$dates) return 0;
    $byPerson=[];
    foreach ($dates as $date=>$ids) {
        require_valid(is_array($ids) && in_array($date,$selected,true),'Choose a date on the calendar before sharing.');
        foreach ($ids as $other) {
            require_valid(is_int($other) && isset($members[$other]),'Only linked relatives you manage can receive these dates.');
            $byPerson[$other][$date]=true;
        }
    }
    foreach ($state['events'] as $event) {
        if (!isset($dates[$event['date']]) || !upcoming($event)) continue;
        foreach ($event['slots'] as $slot) {
            $other=$slot['who'];
            if (!isset($byPerson[$other][$event['date']])) continue;
            require_valid(false,$members[$other].' is scheduled on '.$event['date'].'. Arrange coverage or deselect this relative for that date. No changes were saved.');
        }
    }
    foreach ($byPerson as $other=>$days) {
        $away=array_unique(array_merge($state['people'][$other]['away'],array_keys($days)));
        sort($away,SORT_STRING);
        $state['people'][$other]['away']=$away;
    }
    return count($byPerson);
}

function preference_fields($state,$p,$editableRoles=false,$personId=0) {
    $members=availability_relatives($state['people'],$personId,$p['family']??'',$editableRoles);
    echo '<div class="serviam-away" data-relatives="'.esc_attr(wp_json_encode($members)).'" data-person-name="'.esc_attr($p['name']??'').'" data-today="'.esc_attr(current_time('Y-m-d')).'">';
    input('Unavailable dates for all ministries · YYYY-MM-DD, comma separated','away',implode(', ',$p['away']??[]));
    hidden('away_rules',wp_json_encode($p['away_rules']??[]));
    echo '</div>';
    $roles=$p['roles']??[];
    $choices=ministry_choices($state['services']);
    $any=false;
    echo '<fieldset data-preferences><legend>Service preferences by ministry</legend><p>Volunteer only skips automatic scheduling. You can still choose a published opening. Block dates when you cannot serve.</p>';
    foreach ($state['roles'] as $role=>$name) {
        $show=in_array($role,$roles,true);
        if ((!$show && !$editableRoles) || empty($choices[$role])) continue;
        $any=$any || $show;
        echo '<fieldset data-ministry-choice="'.(int)$role.'"'.($show?'':' hidden').'><legend>'.esc_html($name).'</legend>';
        $items=$choices[$role];
        $annual=$items['annual']??[];
        unset($items['annual']);
        if ($annual) $items['annual']=$annual;
        foreach ($items as $key=>$times) {
            $options=[1=>'Preferred',2=>'Available',3=>'Backup',0=>'Volunteer only'];
            if ($key==='annual') {
                $label='Special / yearly services';
                $default=$state['annual_default']??0;
                $options[0]='Off — volunteer only, no automatic assignments';
                $options=['default'=>'Parish default · '.$options[$default]]+$options;
                $ranks=array_unique(array_map(fn($id)=>preference($p,$id,$role,true,'default'),array_keys($times)));
                $rank=count($ranks)===1?reset($ranks):'keep';
                if ($rank==='keep') $options=['keep'=>'Keep existing choices']+$options;
            } else {
                $label=$state['services'][$key]['name'].' · '.implode(' / ',$times);
                $rank=preference($p,$key,$role,false);
            }
            echo '<label style="display:block;margin:8px 0">'.esc_html($label).' ';
            dropdown("ministry_rank[$role][$key]",$options,$rank);
            echo '</label>';
        }
        echo '</fieldset>';
    }
    echo '<p data-no-services role="status"'.($any?' hidden':'').'>'.(!$roles && $editableRoles?'Choose a ministry above to see eligible services.':'No services currently need these ministries.').'</p>';
    echo '<small>Special services marked unavailable are excluded from auto-scheduling. You can still volunteer for open sign-ups unless you blocked that date or have a conflict.</small></fieldset>';
}

function posted_preferences($services,$roles,$previous,$input=null) {
    $input??=$_POST;
    $prefs=$previous['preferences']??[];
    $choices=ministry_choices($services);
    foreach ($services as $id=>$s) {
        if (!empty($previous['services']) && !in_array($id,$previous['services'])) $prefs[$id]=0;
        // Accept existing forms opened before the update.
        if (isset($input['rank'][$id]) && !isset($input['ministry_rank'])) {
            $allowed=false;
            foreach ($roles as $role) {
                if (isset($choices[$role][$id]) || isset($choices[$role]['annual'][$id])) $allowed=true;
            }
            if (!$allowed) continue;
            $value=$input['rank'][$id];
            require_valid(in_array($value,[0,1,2,3,'0','1','2','3'],true));
            $prefs[$id]=(int)$value;
        }
    }
    foreach ($roles as $role) {
        foreach ($choices[$role]??[] as $key=>$times) {
            $rank=$input['ministry_rank'][$role][$key]??null;
            if ($rank===null || ($key==='annual' && $rank==='keep')) continue;
            if ($key==='annual' && $rank==='default') {
                unset($prefs['by_role'][$role][$key]);
                continue;
            }
            require_valid(in_array($rank,[0,1,2,3,'0','1','2','3'],true),'Choose a valid service preference.');
            $prefs['by_role'][$role][$key]=(int)$rank;
        }
    }
    return $prefs;
}
function setup_screen($state) {
    if (current_user_can('manage_options')) {
        echo '<section><h2>Import a schedule</h2><p>Preview an RTF schedule, match ministers and services, then save a draft.</p><a class="button button-primary" href="'.esc_url(add_query_arg('legacy',1,url('settings'))).'">Import RTF schedule</a></section>';
    }
    echo '<section id="tablet"><h2>Sacristy tablet</h2><p>Bookmark <a href="'.esc_url(kiosk_url()).'">'.esc_html(kiosk_url()).'</a> on the tablet. Anyone can view today’s published schedule without logging in.</p><p>To enable sign-ins and fill-ins for one year, generate a code here, then select <strong>Pair this tablet</strong> on the device. Each code works once for 10 minutes. Generating a new code replaces the previous one.</p>';
    form('tablet_code');
    finish('Generate pairing code',true);
    echo '<p>Tap <strong>Service check-in</strong> for today’s services and tablet pairing. Tap <strong>Done</strong> to return immediately.</p>';
    form('tablet_timeout');
    echo '<label>Return to the welcome screen after (seconds of inactivity)<input type="number" name="tablet_idle_seconds" min="'.TABLET_IDLE_MIN.'" max="'.TABLET_IDLE_MAX.'" step="1" required value="'.tablet_idle_seconds($state).'" aria-describedby="tablet-timer-help"></label>';
    echo '<p id="tablet-timer-help">Choose '.TABLET_IDLE_MIN.' to '.TABLET_IDLE_MAX.' seconds. The default is '.TABLET_IDLE_DEFAULT.' seconds. This applies to all parish tablets and the demo.</p>';
    finish('Save welcome screen timer',true);
    echo '<a class="button" href="'.esc_url(kiosk_url()).'">Open check-in</a> <a class="button" href="'.esc_url(kiosk_url('',true)).'">Try the demo</a>';
    form('reset_tablets','Disable all paired tablets and outstanding codes?');
    finish('Reset tablet access');
    echo '</section>';
    echo '<section><h2>Volunteer access</h2><p>Use <code>[my_ministry_schedule]</code> for the complete portal, or place the sections below on uncached HTTPS pages. Signed-in WordPress administrators can preview a minister’s view.</p>';
    foreach (['serviam_login'=>'Sign in, sign out and change password','serviam_assignments'=>'Assignments and calendar','serviam_availability'=>'Availability and preferences','serviam_openings'=>'Volunteer openings','serviam_substitutes'=>'Substitutes and swaps','serviam_leader'=>'Leader tools and request history'] as $tag=>$description)
        echo '<p><code>['.$tag.']</code> · '.$description.'</p>';
    if (isset(management_tabs($state)['accounts'])) echo '<p>New ministers receive accounts automatically. Use <a href="'.esc_url(url('accounts')).'">Accounts</a> to review contacts, invite existing ministers or grant leader permissions.</p>';
    if (!isset(management_tabs($state,true)['people'])) { echo '</section>'; return; }
    echo '</section><section><h2>Import ministers</h2><p>UTF-8 CSV, up to 500 rows. Use this header and separate ministry names with a vertical bar. Create ministries first. Leave family blank unless linking relatives. Matching family codes link everyone with that code, including existing ministers. Keep exported codes unchanged. Existing name and email pairs are skipped.</p><pre class="sv-csv-example">first_name,last_name,email,phone,family,ministries<br>Mary Anne,Smith-Jones,jane@example.org,212-555-0123,,Lector|Sharing Shed</pre>';
    form('import','Add ministers and email welcome invitations to new eligible profiles?');
    echo '<label>Minister CSV file <input type="file" accept=".csv" name="directory" required></label>';
    finish('Import CSV');
    echo '</section><section><h2>Export ministers</h2><p>Download all active and inactive ministers with separate first and last names and a full name column for older records. Choose CSV to import them again. Store contact information privately.</p>';
    export_picker('people');
    echo '</section>';
}
function import_people(&$state) {
    $file = $_FILES['directory']??[];
    require_valid(isset($file['tmp_name']) && is_uploaded_file($file['tmp_name']) && !$file['error'] && $file['size']<=2000000,'Choose a CSV file under 2 MB.');
    $stream = fopen($file['tmp_name'],'rb');
    return read_csv($state,$stream);
}
function read_csv(&$state,$stream) {
    $header = fgetcsv($stream,0,',','"','');
    $header=array_map('trim',str_replace("\xEF\xBB\xBF",'',$header?:[]));
    $columns=['email','phone','family','ministries'];
    require_valid(in_array($header,[
        array_merge(['name'],$columns),
        array_merge(['first_name','last_name'],$columns),
        array_merge(['name','first_name','last_name'],$columns)
    ],true),'Check the CSV header.');
    $lookup = array_map('strtolower',$state['roles']);
    $known = [];
    foreach ($state['people'] as $p) $known[strtolower($p['name']."\n".$p['email'])]=true;
    $added = $skipped = 0;
    $line = 1;
    while (($row=fgetcsv($stream,0,',','"',''))!==false) {
        $line++;
        if ($row===[null]) continue;
        require_valid(count($row)===count($header) && $line<=501,"Check CSV row $line or split into smaller files.");
        $row=array_map(static function($cell){
            // Reverse the protective prefix used by the directory exporter.
            return str_starts_with($cell,"'") && export_text(substr($cell,1))===$cell ? substr($cell,1) : $cell;
        },$row);
        $record=array_combine($header,array_map('sanitize_text_field',$row));
        [$email,$phone,$family,$labels]=array_slice(array_values($record),-4);
        $phone=checked_phone($phone,"CSV row $line. ");
        $name=$record['name']??'';
        $first_name=$record['first_name']??'';
        $last_name=$record['last_name']??'';
        $parts=[];
        if ($first_name!=='' || $last_name!=='') {
            require_valid($first_name!=='' && $last_name!=='',"Enter both names on row $line.");
            $name=$first_name.' '.$last_name;
            $parts=compact('first_name','last_name');
        }
        require_valid($name!=='' && (!$email || is_email($email)),"Check name and email on row $line.");
        $roles = [];
        foreach (explode('|',$labels) as $label) {
            $role = array_search(strtolower(trim($label)),$lookup,true);
            require_valid($role!==false,"Unknown ministry on row $line.");
            $roles[] = $role;
        }
        $key = strtolower($name."\n".$email);
        if (isset($known[$key])) { $skipped++; continue; }
        $known[$key]=true;
        $state['people'][$state['next']++] = $parts+compact('name','email','phone','family','roles') +
            ['active'=>true,'away'=>[],'services'=>[]];
        $added++;
    }
    return "$added ministers added. $skipped duplicates skipped.";
}
function upcoming($event) {
    return $event['date'].' '.$event['start'] > current_time('Y-m-d H:i');
}
function portal_form($action,$person,$key='',$slot=0) {
    echo '<form method="post" '.($action==='submit_renewal'?'enctype="multipart/form-data" ':'').'action="'.esc_url(admin_url('admin-post.php')).'" style="margin:8px 0">';
    hidden('action','parish_self');
    hidden('op',$action);
    hidden('person',$person);
    hidden('event',$key);
    hidden('slot',$slot);
    hidden('portal_token',portal_token());
    hidden('revision',$GLOBALS['parish_revision']);
}
function owned($p,$id) {
    return $p && $p['active'] && in_array($id,portal_profile_ids(),true);

}
function coordinates($state,$role) {
    if (ministry_schedule_access($state)!==null) return false;
    return in_array($role,$GLOBALS['serviam_account']['roles']??[],true);
}
function signup_promoted($state,$event,$slot) {
    return (!empty($slot['rotation_open']) || !empty($event['invites'][$slot['role']]) || (!empty($event['signup']) && !empty($state['services'][$event['service']]['once'])))
        && signup_open($state,$event,$slot);
}

function signup_open($state,$event,$slot) {
    return $event['live'] && upcoming($event) && !$slot['who'] && empty($slot['arrival']);
}

function opportunities($state) {
    $requests = [];
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || !upcoming($e)) continue;
        foreach ($e['slots'] as $i=>$slot) if (!empty($slot['request'])) $requests[] = [$key,$i];
    }
    return $requests;
}
// Voluntary signup and substitute coverage both override ordinary service preferences.
function can_volunteer($state,$id,$key,$i,$busy) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    return eligible_for_service($state,$state['people'][$id],$event,$slot['role'],$busy[$id][$event['date']]??[],true);
}
function can_cover($state,$id,$key,$i,$busy,$except=null) {
    $event = $state['events'][$key];
    $conflicts = $busy[$id][$event['date']]??[];
    if ($except!==null) $conflicts = array_filter($conflicts,fn($e)=>[$e['key'],$e['index']]!==$except);
    return eligible_for_service($state,$state['people'][$id],$event,$event['slots'][$i]['role'],$conflicts);
}
function exchange_ok($state,$busy,$key,$i,$other,$j) {
    $a = $state['events'][$key]['slots'][$i]??[];
    $b = $state['events'][$other]['slots'][$j]??[];
    return $key!==$other && !empty($a['request']) && !empty($b['request']) &&
        $a['who']!==$b['who'] && $state['events'][$other]['live'] && upcoming($state['events'][$other]) &&
        can_cover($state,$a['who'],$other,$j,$busy,[$key,$i]) && can_cover($state,$b['who'],$key,$i,$busy,[$other,$j]);
}
function place(&$state,$key,$i,$id) {
    $slot =& $state['events'][$key]['slots'][$i];
    $slot = ['role'=>$slot['role'],'who'=>$id,'manual'=>(bool)$id]+array_intersect_key($slot,['rotation_open'=>true]);
}
function request_substitute(&$state,$key,$i,$id) {
    $event=$state['events'][$key]??[];
    $slot=$event['slots'][$i]??[];
    require_valid($id && !empty($event['live']) && upcoming($event) && ($slot['who']??0)===$id && empty($slot['arrival']),
        'Choose an assigned minister at an upcoming published service.');
    require_valid(empty($slot['request']),'A substitute has already been requested.');
    $entry=&$state['events'][$key]['slots'][$i];
    $entry['outreach']=coverage_record('sub_request');
    $entry['request']=wp_generate_uuid4();
    unset($entry['offer']);
}

function withdraw_substitute(&$state,$key,$i,$id) {
    $event=$state['events'][$key]??[];
    $slot=$event['slots'][$i]??[];
    require_valid($id && !empty($event['live']) && upcoming($event) && ($slot['who']??0)===$id
        && empty($slot['arrival']) && !empty($slot['request']),'This substitute request is no longer active.');
    $entry=&$state['events'][$key]['slots'][$i];
    unset($entry['outreach'],$entry['offer']);
    $entry['request']=false;
}

function change_position(&$state,$op,$id,$key,$i,$busy) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    require_valid($event['live'] && upcoming($event) && !empty($state['people'][$id]['active']));
    if ($op==='signup') {
        require_valid(signup_open($state,$event,$slot) && can_volunteer($state,$id,$key,$i,$busy),'This position is no longer available to you. Refresh your schedule.');
        place($state,$key,$i,$id);
    } elseif ($op==='request') {
        request_substitute($state,$key,$i,$id);
    } elseif ($op==='withdraw') {
        withdraw_substitute($state,$key,$i,$id);
    } elseif ($op==='cover') {
        require_valid($slot['who'] && $slot['who']!==$id && coverage_open($event,$slot) && can_volunteer($state,$id,$key,$i,$busy),'This substitute request is no longer available to you.');
        place($state,$key,$i,$id);
    } else require_valid(false);
}

function position_notifications($before,$state,$op,$key,$i) {
    administrator_activity($before,$state,$op);
    leader_activity($before,$state,$op);
    if ($op==='request') notify_sub_request($state,$before,$key,$i);
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || $e===$before['events'][$key]) continue;
        foreach ($e['slots'] as $i=>$slot) {
            notify_sub_closed($state,$before['events'][$key]['slots'][$i],$key,$i);
            $old = $before['events'][$key]['slots'][$i]['who'];
            if ($old===$slot['who']) continue;
            foreach ([$old,$slot['who']] as $who) {
                if (!$who) continue;
                push_event($state,$who,$who===$old?'released':'assigned',$e,$slot['role']);
                foreach (notice_targets($state,$state['people'][$who],'changes') as $email) deliver_notice($state,$who===$old?'released':'assigned',$email,
                    message_values($state,$state['people'][$who],$e,$slot['role']),people:[$who],role:$slot['role']);
            }
        }
    }
}

function check_availability_assignments($state,$id,$p) {
    foreach ($state['events'] as $e) {
        if (!upcoming($e)) continue;
        foreach ($e['slots'] as $slot) {
            require_valid($slot['who']!==$id || eligible($p,$e,$slot['role'],[]),'You are scheduled on '.$e['date'].'. Arrange coverage or contact your coordinator before blocking this date.');
        }
    }
}

function self_update(&$state) {
    $op = field('op');
    $id = absint(field($op==='staff'?'staff_id':'person'));
    $p = $state['people'][$id]??null;
    if ($op!=='staff') require_valid(owned($p,$id),'This record is not linked to your account.');
    if ($op==='calendar') download_calendar($state,$id);
    if ($op==='preferences') {
        $p['preferences'] = posted_preferences($state['services'],$p['roles'],$p);
        $p['services'] = [];
        $p['away'] = preg_split('/[\s,]+/',field('away',false),-1,PREG_SPLIT_NO_EMPTY);
        save_away_rules($p,$p);
        foreach ($p['away'] as $date) day($date);
        check_availability_assignments($state,$id,$p);
        $state['people'][$id]=$p;
        share_unavailable($state,$id,false);
        ac_confirm($state,$id,(array)($_POST['ac_confirm']??[]));
        return;
    }
    $key = field('event');
    $i = absint(field('slot'));
    $event = $state['events'][$key]??null;
    require_valid(isset($event['slots'][$i]) && upcoming($event));
    $slot = $event['slots'][$i];
    [$busy] = workload($state);
    if ($op==='staff') {
        require_valid((!$event['live'] && coordinates($state,$slot['role'])) || leader_allowed($state,$slot['role'],'schedule'),'You cannot manage this position.');
        require_valid(empty($slot['arrival']),'Attendance has already been recorded.');
        if ($slot['who']===$id) return;
        require_valid(!$id || ($p && can_cover($state,$id,$key,$i,$busy)));
        place($state,$key,$i,$id);
        return;
    }
    require_valid($event['live']);
    if ($op!=='exchange') {
        change_position($state,$op,$id,$key,$i,$busy);
    } else {
        $other = field('other');
        $j = absint(field('other_slot'));
        require_valid($slot['who']===$id && exchange_ok($state,$busy,$key,$i,$other,$j));
        $target=$state['events'][$other]['slots'][$j];
        if (($target['offer']??null)!==[$key,$i,$slot['request']]) {
            $state['events'][$key]['slots'][$i]['offer']=[$other,$j,$target['request']];
            return;
        }
        place($state,$key,$i,$target['who']);
        place($state,$other,$j,$id);
    }
}
foreach (['admin_post_parish_self','admin_post_nopriv_parish_self'] as $hook) add_action($hook,function(){

    $direct=in_array($_POST['op']??'',['signup','cover','request','withdraw'],true) && ($_POST['sv_inline']??'')==='1';
    [$state,$raw] = read_state();
    try {
        require_valid(portal_account($state) && hash_equals(portal_token(),field('portal_token')),'Please sign in again.');
        // Acknowledgments validate their own current assignment snapshot so other families can respond independently.
        if (field('op')==='ack_schedule') {
            acknowledge_schedule($state,absint(field('person')));
            persist($state,$raw);
            wp_safe_redirect(add_query_arg('roster_saved',1,wp_get_referer()?:add_query_arg('sv_page','assignments',volunteer_url())));
            exit;
        }
        require_valid(hash_equals(hash('sha256',$raw),field('revision')),'Schedule changed. Refresh the page and try again.');
        $before = $state;
        if (field('op')==='notice_preferences') {
            save_notice_preferences($state,absint(field('person')));
            persist($state,$raw);
            $confirmation=sms_enrollment_confirmation($before,$state,absint(field('person')));
            set_transient(session_key().'_preferences_saved','Notification preferences saved.'.$confirmation,90);
            wp_safe_redirect(wp_get_referer()?:add_query_arg('sv_page','login',volunteer_url()));
            exit;
        }
        if (field('op')==='submit_renewal') {
            try {
                submit_renewal($state,$raw);
                $notice='Certificate submitted for administrator review.';
            } catch (\InvalidArgumentException $e) { $notice=$e->getMessage(); }
            set_transient(session_key().'_renewal_notice',$notice,120);
            wp_safe_redirect(wp_get_referer()?:add_query_arg('sv_page','login',volunteer_url()));
            exit;
        }
        if (in_array(field('op'),['roster_contact','roster_safety'],true)) {
            try {
                if (field('op')==='roster_safety') {
                    $notice=roster_safety_action($state,$GLOBALS['serviam_account']??[],absint(field('person')),field('safety_op'),absint(field('recipient')),wp_unslash($_POST['details']??''),$_POST['reference']??'');
                } else {
                    send_roster_note($state);
                    $notice='Message sent through the parish email system.';
                }
            } catch (\InvalidArgumentException $e) {
                $notice=$e->getMessage();
            }
            set_transient(session_key().'_roster_note',$notice,120);
            wp_safe_redirect(remove_query_arg('sv_to',wp_get_referer()?:add_query_arg('sv_page','roster',volunteer_url())));
            exit;
        }
        if (field('op')==='ministry_attendance_export') scoped_attendance_export($state);
        if (in_array(field('op'),['enable_feed','disable_feed'],true)) {
            $person=field('person');
            require_valid(ctype_digit($person));
            change_subscription($state,field('op')==='enable_feed',(int)$person);
            persist($state,$raw);
            wp_safe_redirect(add_query_arg(['roster_saved'=>'subscription','sv_feed'=>$person],wp_get_referer()?:volunteer_url()).'#sv-subscribe');
            exit;
        }
        if (str_starts_with(field('op'),'leader_')) {
            $notice=leader_action($state,$raw,field('op'));
            audit_change($before,$state,field('op'));
            set_transient(session_key().'_notice',$notice,120);
            wp_safe_redirect(remove_query_arg(['opening','roster_saved'],wp_get_referer()?:volunteer_url()));
            exit;
        }
        self_update($state);
        if (field('op')==='staff' && !empty($before['events'][field('event')]['slots'][absint(field('slot'))]['who']) && !absint(field('staff_id'))) {
            save_with_rotation_notices($state,$raw,[field('event')]);
        } else persist($state,$raw);
        if (field('op')==='staff') audit_change($before,$state,'staff');
        position_notifications($before,$state,field('op'),field('event',false),absint(field('slot',false)));
        if ($direct) {
            $name=$state['people'][absint(field('person'))]['name'];
            wp_send_json_success(match(field('op')) {
                'request'=>"Substitute requested for $name. The assignment stays in place until someone accepts.",
                'withdraw'=>"Request withdrawn. $name remains scheduled.",
                'cover'=>"Coverage confirmed for $name.",
                'signup'=>"Sign-up confirmed for $name."
            });
        }
        wp_safe_redirect(add_query_arg('roster_saved',1,remove_query_arg('opening',wp_get_referer()?:home_url('/'))));
        exit;
    } catch (\InvalidArgumentException $ex) {
        if ($direct) wp_send_json_error($ex->getMessage(),409);
        wp_die(esc_html($ex->getMessage()),'Ministry schedule',['back_link'=>true]);
    }
});
