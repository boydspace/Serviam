<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const TABS = ['schedule'=>'Schedule','rules'=>'Pre-assignments','attendance'=>'Attendance and workload','people'=>'Ministers','families'=>'Families','accounts'=>'Accounts','services'=>'Services','roles'=>'Ministries','messages'=>'Messages','settings'=>'Settings'];
const DAYS = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
add_action('admin_menu', function(){
    // Keep the transparent fill out of WordPress svg-painter's double-quoted fill replacement.
    $mark = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" fill=\'none\' stroke="white" stroke-width="3.2" stroke-linejoin="round">
        <path d="M7 44V21Q7 9 24 3Q41 9 41 21V44Z M7 34Q18 34 24 41Q30 34 41 34"/>
        <path d="M24 12V34M15 20H33" stroke-width="4"/></svg>';
    $hook = add_menu_page('Serviam','Serviam','manage_options','parish-roster',__NAMESPACE__.'\render','data:image/svg+xml;base64,'.base64_encode($mark),26);
    add_action("load-$hook", __NAMESPACE__.'\management_assets');
    foreach (admin_sections(TABS) as $key=>$label) {
        add_submenu_page('parish-roster',$label,esc_html($label),'manage_options',sidebar_slug($key));
    }
});

function sidebar_slug($key) {
    if ($key==='dashboard') return 'parish-roster';
    return 'admin.php?page=parish-roster&tab='.($key==='backups'?'settings&history=backups':$key);
}

add_filter('submenu_file',function($file,$parent){
    if ($parent!=='parish-roster') return $file;
    $tab=sanitize_key($_GET['tab']??(isset($_GET['plan']) || isset($_GET['wizard'])?'schedule':'dashboard'));
    $tab=['email'=>'messages','tools'=>'settings','accounts'=>'people'][$tab]??$tab;
    if ($tab==='settings' && ($_GET['history']??'')==='backups') $tab='backups';
    return sidebar_slug(isset(admin_sections(TABS)[$tab])?$tab:'schedule');
},10,2);

function admin_sections($tabs) {
    $labels=['dashboard'=>'Dashboard']+directory_tabs($tabs)+['admin_help'=>'Admin help'];
    if (current_user_can('manage_options') && isset($tabs['settings'])) $labels['backups']='Backup & Migration';
    return $labels;
}

function management_assets() {
        wp_enqueue_script('serviam-navigation',plugins_url('portal-navigation.js',__FILE__),[],filemtime(__DIR__.'/portal-navigation.js'),true);
        backup_dashboard_assets();
        wp_enqueue_script('serviam-notifications',plugins_url('notifications.js',__FILE__),[],'1.147.0',true);
        if (current_user_can('manage_options')) {
            wp_enqueue_media();
            wp_enqueue_script('serviam-branding',plugins_url('branding.js',__FILE__),['media-editor'],'1.147.0',true);
        }
        wp_enqueue_style('parish-roster',plugins_url('roster.css',__FILE__),[],'1.147.0');
        wp_enqueue_script('serviam-phone',plugins_url('phone.js',__FILE__),[],'1.35.0',true);
        wp_enqueue_script('parish-roster',plugins_url('roster.js',__FILE__),[],filemtime(__DIR__.'/roster.js'),true);
        if (in_array($_GET['tab']??'',['messages','email'],true)) {
            wp_enqueue_style('serviam-messages',plugins_url('messages.css',__FILE__),['parish-roster'],filemtime(__DIR__.'/messages.css'));
            wp_enqueue_script('serviam-messages',plugins_url('messages.js',__FILE__),['parish-roster'],filemtime(__DIR__.'/messages.js'),true);
        }
        if (in_array($_GET['tab']??'',['people','families'],true)) {
            availability_assets();
            wp_enqueue_script('serviam-ministers',plugins_url('ministers.js',__FILE__),['parish-roster','serviam-availability'],'1.147.0',true);
        }
        if (isset($_GET['plan'])) {
            wp_enqueue_style('parish-editor',plugins_url('editor.css',__FILE__),['parish-roster'],filemtime(__DIR__.'/editor.css'));
            wp_enqueue_script('parish-editor',plugins_url('editor.js',__FILE__),['parish-roster'],filemtime(__DIR__.'/editor.js'),true);
        }
}

function url($tab) {
    if (!empty($GLOBALS['sv_schedule_front'])) return manager_url($tab);
    return admin_url('admin.php?page=parish-roster&tab='.(in_array($tab,['dashboard','admin_help'],true) || isset(TABS[$tab])?$tab:'schedule'));
}
function event_title($state,$e) {
    return day($e['date'])->format('D, M j, Y').' · '.clock_time($e['start']).' – '.clock_time($e['end']).' · '.$state['services'][$e['service']]['name'];
}
function clock_time($time) {
    return \DateTimeImmutable::createFromFormat('H:i',$time)->format('g:i a');
}
const ORDINALS=[1=>'First',2=>'Second',3=>'Third',4=>'Fourth',5=>'Fifth',-1=>'Last'];
const SERVICE_KINDS=['weekly'=>'Weekly','fortnight'=>'Every other week','ordinal'=>'Monthly · selected weekdays','monthday'=>'Monthly · calendar date','once'=>'Annual'];
function service_kind($s) {
    return !empty($s['once'])?'once':($s['kind']??'weekly');
}
function service_pattern_label($s) {
    $day=DAYS[$s['day']];
    $rule=match(service_kind($s)) {
        'once'=>$s['once'],
        'fortnight'=>'Every other '.$day.' from '.$s['anchor'],
        'ordinal'=>implode(' + ',array_intersect_key(ORDINALS,array_flip($s['weeks']))).' '.$day.(!empty($s['sunday_weekend'])?' (by Sunday)':''),
        'monthday'=>($s['monthday']===-1?'Last day':'Day '.$s['monthday']).' of each month',
        default=>$day
    };
    return $rule;
}
function service_label($s) {
    return $s['name'].' · '.service_pattern_label($s).' '.clock_time($s['start']).(empty($s['months'])?'':' / '.clock_time($s['alt_start']).' seasonal');
}
function hidden($name,$v) {
    echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($v).'">';
}
function form($op,$confirm='',$submitTab=null) {
    global $parish_context;
    echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'" data-confirm="'.esc_attr($confirm).'">';
    foreach ($parish_context as $k=>$v) hidden($k,$k==='tab' && $submitTab!==null?$submitTab:$v);
    hidden('op',$op);
}
function finish($label,$primary=false) {
    echo '<button class="button '.($primary?'button-primary':'').'">'.esc_html($label).'</button></form>';
}
function input($label,$key,$value='',$type='text',$required=false) {
    if ($type==='tel') $value=display_phone($value);
    echo '<label>'.esc_html($label).'<input type="'.esc_attr($type).'" name="'.esc_attr($key).'" value="'.esc_attr($value).'" '.($required?'required':'').'></label>';
}
function dropdown($key,$options,$value=0) {
    echo '<select aria-label="'.esc_attr($key).'" name="'.esc_attr($key).'">';
    foreach ($options as $id=>$text) echo '<option value="'.esc_attr($id).'" '.selected($id,$value,false).'>'.esc_html($text).'</option>';
    echo '</select>';
}
function checks($title,$name,$options,$selected) {
    echo '<fieldset><legend>'.esc_html($title).'</legend>';
    foreach ($options as $id=>$text) echo '<label><input type="checkbox" name="'.$name.'[]" value="'.(int)$id.'" '.checked(in_array($id,$selected),true,false).'>'.esc_html($text).'</label>';
    echo '</fieldset>';
}
function secondary_navigation($title,$links,$active) {
    echo '<nav class="sv-subnav" aria-label="'.esc_attr($title).'"><strong>'.esc_html($title).'</strong><div>';
    foreach ($links as $key=>[$label,$href]) {
        echo '<a href="'.esc_url($href).'"'.($active===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';
    }
    echo '</div></nav>';
}

function page_shortcuts($title,$links) {
    if (!$links) return;
    echo '<div class="sv-shortcuts"><strong>'.esc_html($title).'</strong>';
    foreach ($links as $label=>$href) echo '<a href="'.esc_url($href).'">'.esc_html($label).'</a>';
    echo '</div>';
}

function admin_navigation($state,$tab,$tabs,$editable,$dates=[]) {
    $labels=admin_sections($tabs);
    $active=$tab==='accounts' && isset($tabs['people'])?'people':$tab;
    if (current_user_can('manage_options') && isset($tabs['settings'])) {
        if ($tab==='settings' && ($_GET['history']??'')==='backups') $active='backups';
    }
    $groups=[
        'Overview'=>['dashboard','messages','attendance'],
        'Scheduling'=>['schedule','rules','services'],
        'People'=>['people','accounts','families','roles'],
        'Administration'=>['settings','backups','admin_help'],
    ];
    echo '<nav class="sv-admin-tabs sv-admin-menu" aria-label="Parish administration">';
    foreach ($groups as $heading=>$keys) {
        $visible=array_intersect($keys,array_keys($labels));
        if (!$visible) continue;
        echo '<div role="group" aria-label="'.esc_attr($heading).'"><strong>'.esc_html($heading).'</strong>';
        foreach ($visible as $id) {
            $href=$id==='backups'?add_query_arg('history','backups',url('settings')):url($id);
            if ($dates) $href=add_query_arg($dates,$href);
            $suffix='';
            if (isset($tabs[$id]) && !current_user_can('manage_options')) {
                $suffix=ministry_section_access($state,$id)!==null?' · By ministry':(isset($editable[$id])?'':' · View only');
            }
            echo '<a href="'.esc_url($href).'"'.($id===$active?' aria-current="page"':'').'>'.esc_html($labels[$id].$suffix).'</a>';
        }
        echo '</div>';
    }
    echo '</nav>';
    directory_navigation($tab,$tabs);
}

function render() {
    global $parish_context;
    if (!current_user_can('manage_options')) return;
    [$state,$raw] = read_state();
    $tab = sanitize_key($_GET['tab'] ?? (isset($_GET['plan']) || isset($_GET['wizard'])?'schedule':'dashboard'));
    if ($tab==='email') $tab='messages';
    if ($tab==='tools') $tab='settings';
    if (!in_array($tab,['dashboard','admin_help'],true) && !isset(TABS[$tab])) $tab = 'schedule';
    $from = sanitize_text_field($_GET['from'] ?? current_time('Y-m-01'));
    $to = sanitize_text_field($_GET['to'] ?? current_time('Y-m-t'));
    try { dates($from,$to); } catch (\InvalidArgumentException $ex) {
        $dateError=$ex->getMessage().' Showing the current month.';
        $from=current_time('Y-m-01');
        $to=current_time('Y-m-t');
    }
    $parish_context = compact('tab','from','to') + ['action'=>'parish_roster','_wpnonce'=>wp_create_nonce('parish_roster'),'revision'=>hash('sha256',$raw)];
    $editor=$tab==='schedule' && isset($_GET['plan']) && !isset($_GET['wizard']);
    echo '<div data-sv-portal="wp-admin" class="wrap parish'.($editor?' editing':'').'"><header><small>Catholic Ministry &amp; Volunteer Scheduling'.(empty($state['parish_name'])?'':' &nbsp; / &nbsp; '.esc_html($state['parish_name'])).'</small><h1>Serviam</h1></header>';
    admin_navigation($state,$tab,TABS,TABS,compact('from','to'));
    if (!empty($_GET['notice'])) echo '<p class="feedback">'.esc_html(sanitize_text_field(wp_unslash($_GET['notice']))).'</p>';
    if (isset($dateError)) echo '<p role="alert" class="vacant">'.esc_html($dateError).'</p>';
    management_screen($state,$tab,$from,$to);
    echo '</div>';
}

function management_screen($state,$tab,$from,$to) {
    production_panel($tab);
    if (!safe_mode() && communications_paused()) echo '<p class="vacant" role="status"><strong>Serviam email and texts are paused.</strong> Messages and sign-in codes cannot be sent.</p>';
    if ($tab==='admin_help') return administrator_help($state);
    if ($tab==='dashboard') return administrator_dashboard($state);
    if ($tab==='people') { renewal_queue($state); member_request_queue($state); }
    if ($tab==='families' && isset($_GET['access'])) {
        family_access_screen($state,sanitize_key($_GET['access']));
        return;
    }
    if ($tab === 'accounts') account_screen($state);
    elseif ($tab === 'settings') {
        settings_navigation();
        if (current_user_can('manage_options') && in_array($_GET['history']??'',['activity','backups'],true)) {
            if ($_GET['history']==='activity') activity_screen();
            else {
                echo '<h2>Backup &amp; Migration</h2>';
                page_shortcuts('Backup tools',['Export or import all data'=>'#transfer','Automatic backups'=>'#automatic-backups','Backup history'=>url('dashboard').'#sv-backups']);
                backup_screen();
                automatic_backup_screen();
            }
            return;
        }
        if (current_user_can('manage_options') && isset($_GET['legacy'])) {
            legacy_screen();
            return;
        }
        settings_screen($state);
        echo '<h2 id="setup">Tablet, import &amp; export</h2>';
        setup_screen($state);
    }
    elseif ($tab === 'people' || $tab==='families') minister_directory($tab==='families',$state);
    elseif ($tab === 'schedule') schedule_home($state,$from,$to);
    elseif ($tab === 'rules') rule_screen($state);
    elseif ($tab === 'attendance') attendance_screen($state,$from,$to);
    elseif ($tab === 'messages') messages_screen($state);
    else directory_screen($state,$tab);
}

function directory_screen($state,$tab) {
    $ministry=$tab==='roles';
    $rows = $state[$tab];
    uasort($rows,fn($a,$b)=>strnatcasecmp(is_array($a)?$a['name']:$a,is_array($b)?$b['name']:$b));
    $id = absint($_GET['edit'] ?? 0);
    if (!isset($rows[$id])) $id = 0;
    $v = $rows[$id] ?? [];
    $years=$tab==='services'?service_years($v):[];
    $editing='';
    if ($years) {
        $editing=(string)array_key_last($years);
        $yearKey=empty($GLOBALS['sv_schedule_front'])?'year':'sv_year';
        if (isset($_GET[$yearKey]) && isset($years[absint($_GET[$yearKey])])) $editing=(string)absint($_GET[$yearKey]);
        $v=$years[$editing]+$v;
    }
    $singular = ['roles'=>'ministry','services'=>'service'][$tab];
    if ($ministry) {
        requirement_panel($state);
        echo '<div data-ministry-directory><dialog class="parish-dialog sv-ministry-modal" id="sv-role" aria-labelledby="sv-role-title" data-initial="'.(int)$id.'"><div class="line"><h2 id="sv-role-title">Edit ministry</h2><button type="button" class="button" data-close-role>Cancel</button></div>';
    } else echo '<div class="columns"><section><h2>'.($id?'Edit ':'Add ').$singular.'</h2>';
    form($tab);
    hidden('id',$id);
    input('Name','name',$tab==='roles'?($rows[$id]??''):($v['name']??''),'text',true);
    if ($tab==='roles') {
        $options=[];
        foreach ($state['people'] as $person=>$p) $options[$person]=$p['name'];
        sort_minister_options($options,$state['people']);
        echo '<details><summary>Captains &amp; managers</summary><div data-account-members><p>Select as many captains as needed. Save the ministry, then set each captain’s permissions individually.</p>';
        input('Find a captain','leader_search','','search');
        hidden('manage_leaders',1);
        checks('Captains & managers','leaders',$options,$state['leaders'][$id]??[]);
        $links=minister_login_links($state);
        foreach ($links as $person=>$link) echo '<p hidden data-captain-link="'.(int)$person.'">'.esc_html($options[$person]??'').' '.$link.'</p>';
        echo '<p>After saving, choose <a href="'.esc_url(add_query_arg('template','leaders',url('messages'))).'">ministry leader notifications</a> in Messages.</p>';
        echo '</div></details>';
        ministry_cert_rosters($state);
        ministry_cert_fields($state);
    }
    if ($tab === 'services') {
        echo '<label><input type="checkbox" name="track_headcount" value="1" '.checked(!empty($v['track_headcount']),true,false).'> Allow ushers to record attendance on the tablet</label>';
        echo '<p>Optional for every date of this service. See Attendance → Service headcounts for trends.</p>';
        echo '<label>Service type';
        dropdown('kind',SERVICE_KINDS,service_kind($v));
        echo '</label><div data-kind="once">';
        $adding=$years && isset($_GET['add_year']);
        if ($years) {
            echo '<p>Saved dates</p><div class="line">';
            foreach ($years as $year=>$occurrence) {
                $link=add_query_arg(['edit'=>$id,$yearKey=>$year],url('services'));
                echo '<a class="button '.(!$adding && $editing===(string)$year?'button-primary':'').'" href="'.esc_url($link).'">'.esc_html($occurrence['once']).'</a>';
            }
            echo '<a class="button" href="'.esc_url(add_query_arg(['edit'=>$id,'add_year'=>1],url('services'))).'">+ Add another year</a></div>';
            hidden('edit_year',$adding?'new':$editing);
        }
        $rule=$v['annual_rule']??'manual';
        echo '<label>Annual date rule';
        dropdown('annual_rule',annual_rules(),$rule);
        echo '</label>';
        if ($rule==='fixed') echo '<label><input type="checkbox" name="reset_fixed" value="1"> Replace the recurring date ('.esc_html($v['annual_md']).') with this month and day</label>';
        $year=$adding?(int)array_key_last($years)+1:($editing?(int)$editing:(int)current_time('Y'));
        $calendar=[];
        foreach (array_unique(array_merge([$year],range((int)current_time('Y')-1,(int)current_time('Y')+15))) as $y) {
            if ($y<1583 || $y>9999) continue;
            $easter=gregorian_easter($y);
            foreach (EASTER_DATES as $key=>$item) $calendar[$y][$key]=$easter->modify($item[1].' days')->format('Y-m-d');
        }
        echo '<div data-annual-dates="'.esc_attr(wp_json_encode($calendar)).'" hidden><label>Calculation year';
        dropdown('annual_year',array_combine(array_keys($calendar),array_keys($calendar)),$year);
        echo '</label><button class="button" type="button" data-use-date></button></div>';
        input($adding?'New year’s service date':'Service date','once',$adding?'':($v['once']??''),'date');
        echo '<p>Saved dates override the rule. The schedule wizard calculates future years using the latest prior hours and staffing. Check local observances before publishing. Saving a new year creates a draft.</p>';
        echo '</div><div data-kind="weekly ordinal"><label>Day of the week';
        dropdown('day',DAYS,$v['day']??0);
        echo '</label></div><div data-kind="fortnight">';
        input('First service date','anchor',$v['anchor']??'','date');
        echo '<p>Repeats every 14 days starting on this date, even across months and schedule periods.</p></div>';
        echo '<div data-kind="ordinal"><div class="months">';
        checks('Occurrences each month','weeks',ORDINALS,$v['weeks']??[]);
        echo '</div><p>Choose one or more, such as First and Third. Last includes a fifth occurrence when present.</p>';
        echo '<label data-saturday><input type="checkbox" name="sunday_weekend" '.checked(!empty($v['sunday_weekend']),true,false).'> Count Saturdays by the following Sunday so both weekend services stay together.</label></div>';
        echo '<div data-kind="monthday"><label>Day of each month';
        dropdown('monthday',array_combine(range(1,31),range(1,31))+[-1=>'Last day'],$v['monthday']??1);
        echo '</label><p>Months without the selected date are skipped.</p></div><div class="line">';
        input('Starts','start',$v['start']??'09:00','time',true);
        input('Ends','end',$v['end']??'10:00','time',true);
        echo '</div><div data-kind="weekly fortnight ordinal monthday"><details '.(empty($v['months'])?'':'open').'><summary>Seasonal hours</summary><p>Use these hours every year in the selected months.</p><div class="line">';
        input('Alternate start','alt_start',$v['alt_start']??'','time');
        input('Alternate end','alt_end',$v['alt_end']??'','time');
        echo '</div><div class="months">';
        checks('Alternate months','months',array_combine(range(1,12),explode(' ','Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec')),$v['months']??[]);
        echo '</div><fieldset><legend>Seasonal positions · blank uses regular count</legend>';
        foreach ($state['roles'] as $r=>$label) {
            $value = ($v['alt_needs'][$r]??0) === ($v['needs'][$r]??0) ? '' : ($v['alt_needs'][$r]??0);
            echo '<label><input type="number" min="0" max="50" name="alt_needs['.$r.']" value="'.esc_attr($value).'">'.esc_html($label).'</label>';
        }
        echo '</fieldset></details></div><fieldset><legend>Regular positions per service</legend>';
        foreach ($state['roles'] as $r=>$label) echo '<label><input type="number" min="0" max="50" name="needs['.$r.']" value="'.(int)($v['needs'][$r]??0).'">'.esc_html($label).'</label>';
        echo '</fieldset><p>Time and staffing changes apply to new dates. Renaming updates every date.</p>';
    }
    finish('Save '.$singular,true);
    if ($id || $ministry) {
        if (!$ministry) echo '<a href="'.esc_url(url($tab)).'">Cancel edit</a>';
        form('remove','Remove this record?');
        hidden('type',$tab);
        hidden('id',$id);
        finish('Remove '.$singular);
    }
    if ($ministry) echo '</dialog><section><div class="line"><h2>Ministries · '.count($rows).'</h2><button type="button" class="button button-primary" data-edit-role="0">+ Add ministry</button><button type="button" class="button" data-library>Certification library</button></div>';
    else echo '</section><section><h2>'.TABS[$tab].' · '.count($rows).'</h2>';
    if ($rows) export_picker($tab);
    if ($rows) input('Search','filter','','search');
    if ($tab==='services') {
        uasort($rows,static function($a,$b){
            $order=static fn($s)=>[array_search(service_kind($s),array_keys(SERVICE_KINDS),true),($s['once']??'')?:$s['day'],$s['start'],$s['name']];
            return $order($a)<=>$order($b);
        });
        $group='';
    }
    foreach ($rows as $key=>$row) {
        $name = $row;
        $info = [];
        if ($tab==='roles') {
            $leaders=$state['leaders'][$key]??[];
            foreach ($leaders as $person) $info[]='Leader · '.$state['people'][$person]['name'];
            $certs=[];
            foreach ($state['requirements']??[] as $token=>$rule) if ($rule['mode']!=='archived' && in_array($key,$rule['roles'],true)) {
                $certs[]=$token;
                $info[]=$rule['name'].' ('.REQUIREMENT_MODES[$rule['mode']].')';
            }
            echo '<article class="sv-ministry-row"><div><strong>'.esc_html($name).'</strong><div>'.esc_html(implode(' · ',$info)).'</div></div><button type="button" class="button" data-edit-role="'.(int)$key.'" data-role-values="'.esc_attr(wp_json_encode(compact('name','leaders','certs'))).'">Edit ministry</button></article>';
            continue;
        }
        if ($tab==='services') {
            $heading=SERVICE_KINDS[service_kind($row)];
            if ($group!==$heading) {
                $group=$heading;
                echo '<h3 class="service-heading">'.$heading.'</h3>';
            }
            $name = service_label($row);
            if (!empty($row['once'])) $info[] = annual_rules()[$row['annual_rule']??'manual'].' · '.implode(', ',array_keys(service_years($row)));
            foreach ($row['needs'] as $role=>$n) $info[] = $n.' × '.$state['roles'][$role];
            if (!empty($row['months'])) {
                $info[] = implode(', ',array_map(fn($m)=>gmdate('M',gmmktime(0,0,0,$m,1,2026)),$row['months']));
                foreach ($row['alt_needs'] as $role=>$n) $info[] = $n.' × '.$state['roles'][$role];
            }
        }
        echo '<article><a href="'.esc_url(add_query_arg('edit',$key,url($tab))).'">'.esc_html($name).'</a><div>'.esc_html(implode(' · ',array_filter($info))).'</div></article>';
    }
    echo '</section></div>';
}

function schedule($state,$from,$to,$id) {
    $events=plan_events($state,$id,$from,$to);
    $plan=$state['plans'][$id]??null;
    $open = $total = $live = 0;
    foreach ($events as $e) {
        $live += (int)$e['live'];
        foreach ($e['slots'] as $slot) {
            $total++;
            if (!$slot['who']) $open++;
        }
    }
    echo '<section class="editor-top"><div class="line">';
    if ($plan) {
        echo '<h2>'.esc_html($plan['name']).'</h2><p>'.esc_html(period_text($plan)).'</p>';
        echo '<a class="button screen-only" href="'.esc_url(versions_url($id)).'">Version history</a>';
        echo '<span class="screen-only">'.deletion_link($id).'</span>';
    } else {
        echo '<h2>Existing dates outside schedules</h2><form method="get" class="line">';
        if (!empty($GLOBALS['sv_schedule_front'])) manager_query_fields();
        else hidden('page','parish-roster');
        hidden('plan',0);
        input('From','from',$from,'date',true);
        input('Through','to',$to,'date',true);
        finish('View dates');
    }
    echo '<span class="zone">'.esc_html(wp_timezone_string()).'</span></div>';
    echo '<div class="coverage"><progress max="'.max(1,$total).'" value="'.($total-$open).'"></progress><b>'.($total-$open).' of '.$total.' filled</b><strong>'.$open.' open</strong><span>'.$live.' of '.count($events).' services published</span></div>';
    if (!$state['services'] || !$state['people']) echo '<p>Start with Ministries, add service times and staffing needs in Services, then add your Ministers.</p>';
    $weekly = array_filter($state['services'],fn($s)=>empty($s['once']));
    if ($weekly && !$plan) {
        echo '<div class="actions">';
        form('generate');
        dropdown('service',array_map(__NAMESPACE__.'\service_label',$weekly));
        dropdown('repeat',['weekly'=>'Follow service pattern','once'=>'Once on From date'],'weekly');
        finish('Add services',true);
        echo '</div>';
    }
    if ($events) {
        echo '<div class="actions">';
        form('review_schedule'); finish('Publication readiness report & comparison');
        if ($live<count($events)) {
            form('apply_rules'); finish('Apply pre-assignments');
            form('fill'); finish('Auto-fill drafts',true);
            form('clear','Clear automatic assignments on drafts in this schedule?'); finish('Clear auto-fill');
            form('publish');
            if (array_filter($events,fn($e)=>!$e['live'] && (!isset($e['last_public']) || isset($e['last_public']['published_roles'])))) echo '<label><input type="checkbox" name="notify_first" value="1"> Email assignments on first publication</label>';
            finish($plan?'Publish schedule':'Publish range',true);
        }
        if ($live) {
            form('draft','Reopen for editing? Services and coverage emails pause until you publish again.'); finish($plan?'Reopen schedule':'Reopen range');
        }
        export_picker('schedule');
        echo '<button class="button" id="parish-print">Print</button></div>';
        if ($live<count($events)) echo '<p>Review conflicts before publishing. Changes to previously published assignments automatically email the affected ministers when republished. Removing a previously published service sends cancellation notices immediately.</p>';
        clearance_form($state,$events,$from,$to);
        $annualDrafts=array_filter($events,fn($e)=>!$e['live'] && !empty($state['services'][$e['service']]['once']));
        if ($annualDrafts) {
            $signup=count(array_filter($annualDrafts,fn($e)=>!empty($e['signup'])));
            echo '<details><summary>Annual staffing · '.$signup.' of '.count($annualDrafts).' draft services use volunteer signup</summary>';
            form('annual_mode');
            annual_mode_field($signup?'signup':'schedule');
            finish('Update annual drafts');
            echo '</details>';
        }
    }
    echo '</section>';
    if ($events) render_editor($state,$events,$from,$to);
    else echo '<section>No service dates in this period.</section>';
    echo '<section class="editor-notes">';
    if (!empty($plan['confirmation'])) {
        echo '<details class="screen-only"><summary>Annual services · choices at creation</summary>';
        foreach ($plan['confirmation'] as $date=>$entries) {
            echo '<article><b>'.esc_html(day($date)->format('D, M j, Y')).'</b>';
            foreach ($entries as [$status,$label]) echo '<p>'.esc_html($status.' · '.$label).'</p>';
            echo '</article>';
        }
        echo '</details>';
    }
    if ($plan && !$live) {
        echo '<details><summary>Change schedule settings</summary><p>Ungroup the draft to move its dates and assignments back to Existing dates. You can then create a new schedule with different settings.</p>';
        form('ungroup','Remove this draft schedule and return all its positions to Existing dates? Assignments will be preserved.');
        finish('Ungroup draft');
        echo '</details>';
    }
    echo '<details><summary>How assignments and publishing work</summary><p>Auto-fill respects pinned assignments and prioritizes eligible relatives for families marked Schedule together. Review openings before publishing. Publishing emails eligible ministers about new rotation openings. Manage the templates and follow-up timing in Messages.</p><p>Add <code>[my_ministry_schedule]</code> to an uncached page and grant access in Accounts.</p></details></section>';
}
