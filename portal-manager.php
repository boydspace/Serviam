<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function manager_page() {
    return ($_GET['sv_page']??'')==='manage' && (bool)management_tabs();
}

function manager_url($tab=null) {
    $tab??='dashboard';
    $base=add_query_arg('sv_page','manage',volunteer_url());
    return $tab==='schedule' || (!in_array($tab,['dashboard','admin_help'],true) && !isset(TABS[$tab]))?$base:add_query_arg('tab',$tab,$base);
}

function manager_login_link() {
    if (is_user_logged_in()) return '';
    $tab=($_GET['sv_page']??'')==='manage'?sanitize_key($_GET['tab']??'schedule'):'schedule';
    return '<p class="sv-manager-login">Serviam administrators use the regular portal sign-in. <a href="'.esc_url(wp_login_url(manager_url($tab))).'">WordPress administrator sign-in</a></p>';
}

function manager_query_fields() {
    parse_str((string)wp_parse_url(manager_url('schedule'),PHP_URL_QUERY),$params);
    foreach ($params as $key=>$value) hidden($key,$value);
}

function portal_manager($state,$raw) {
    $tabs=management_tabs($state);
    if (!$tabs) return '';
    global $parish_context;
    $old=$parish_context;
    $GLOBALS['sv_schedule_front']=true;
    ob_start();
    try {
        if (!current_user_can('manage_options')) portal_account($state);
        echo '<div class="serviam-portal uk-container">'.portal_heading($state);
        portal_navigation($state);
        echo '</div>';
        $from=sanitize_text_field($_GET['from']??current_time('Y-m-01'));
        $to=sanitize_text_field($_GET['to']??current_time('Y-m-t'));
        try { dates($from,$to); }
        catch (\InvalidArgumentException $ex) {
            echo '<p role="alert">'.esc_html($ex->getMessage()).' Showing the current month.</p>';
            $from=current_time('Y-m-01');
            $to=current_time('Y-m-t');
        }
        $tab=sanitize_key($_GET['tab']??array_key_first($tabs));
        if (!in_array($tab,['dashboard','admin_help'],true) && !isset($tabs[$tab])) {
            echo '<p role="alert">You do not have access to this section. <a href="'.esc_url(manager_url()).'">Open my sections</a></p>';
            return ob_get_clean();
        }
        $parish_context=compact('from','to','tab')+['sv_page'=>'manage','action'=>'parish_roster',
            '_wpnonce'=>wp_create_nonce(management_nonce()),'revision'=>hash('sha256',$raw)];
        $editable=management_tabs($state,true);
        $scope=current_user_can('manage_options')?null:ministry_section_access($state,$tab);
        $readonly=!isset($editable[$tab]);
        $editor=!$readonly && $tab==='schedule' && isset($_GET['plan']) && !isset($_GET['wizard']);
        echo '<div class="parish'.($editor?' editing':'').'">';
        echo '<nav class="sv-admin-tabs" aria-label="Parish administration">';
        foreach (['dashboard'=>'Dashboard']+directory_tabs($tabs)+['admin_help'=>'Admin help'] as $id=>$label) {
            $suffix=!current_user_can('manage_options') && ministry_section_access($state,$id)!==null?' · By ministry':(isset($editable[$id])?'':' · View only');
            if ($id==='dashboard' || $id==='admin_help') $suffix='';
            $active=$tab==='accounts' && isset($tabs['people'])?'people':$tab;
            echo '<a href="'.esc_url(url($id)).'"'.($active===$id?' aria-current="page"':'').'>'.esc_html($label).$suffix.'</a>';
        }
        echo '</nav>';
        directory_navigation($tab,$tabs);
        if (!empty($_GET['notice'])) echo '<p class="feedback">'.esc_html(sanitize_text_field(wp_unslash($_GET['notice']))).'</p>';
        if ($tab==='dashboard' || $tab==='admin_help') {
            management_screen($state,$tab,$from,$to);
        } elseif ($scope!==null) {
            $GLOBALS['parish_revision']=$parish_context['revision'];
            if ($tab==='schedule') scoped_schedule($state,$scope,$from,$to);
            elseif ($tab==='attendance') scoped_attendance($state,$scope,$from,$to);
            else scoped_contacts($state,$tab,$scope);
        } elseif ($readonly) {
            echo '<p class="feedback">View only · '.esc_html(TABS[$tab]).'</p>';
            management_reader($state,$tab,$from,$to);
        } else {
            if ($tab==='schedule' && !$editor && !isset($_GET['wizard'])) manager_agenda($state,$from,$to);
            management_screen($state,$tab,$from,$to);
        }
        echo '</div>';
        return ob_get_clean();
    } finally {
        $parish_context=$old;
        unset($GLOBALS['sv_schedule_front']);
    }
}

function scoped_notice() {
    $notice=session_key().'_notice';
    if ($message=get_transient($notice)) {
        delete_transient($notice);
        echo '<p role="status">'.esc_html($message).'</p>';
    }
}

function scoped_contacts($state,$tab,$scope) {
    scoped_notice();
    if (!$scope) echo '<p>No ministries are available for this section.</p>';
    foreach ($scope as $role=>$level) {
        $edit=$level==='edit';
        echo '<section><h2>'.esc_html($state['roles'][$role]).' · '.($edit?MINISTRY_LEVELS[$tab]:'View only').'</h2>';
        if ($tab==='messages') {
            if ($edit) leader_email_panel($state,$role);
            else echo '<p>Active email addresses · '.count(leader_recipients($state,$role)).'</p>';
        } elseif ($edit) {
            leader_members_panel($state,$role);
            member_request_history($state,$role);
        } else {
            $members=[];
            foreach ($state['people'] as $id=>$p) {
                if (in_array($role,$p['roles'],true)) $members[$id]=$p['name'].($p['active']?'':' (inactive)');
            }
            sort_minister_options($members,$state['people']);
            echo '<p>'.count($members).' ministers</p>';
            foreach ($members as $name) echo '<div>'.esc_html($name).'</div>';
        }
        echo '</section>';
    }
}

function scoped_schedule($state,$scope,$from,$to) {
    scoped_notice();
    if (isset($_GET['roster_saved'])) echo '<p role="status">Assignment saved.</p>';
    $visible=$state;
    $visible['events']=$visible['plans']=[];
    foreach ($state['events'] as $key=>$event) {
        $event['slots']=array_filter($event['slots'],fn($slot)=>isset($scope[$slot['role']]));
        if (!$event['slots']) continue;
        $visible['events'][$key]=$event;
        $plan=$event['plan']??0;
        if (isset($state['plans'][$plan])) $visible['plans'][$plan]=$state['plans'][$plan];
    }
    echo '<section><h2>My ministries</h2><div class="line">';
    foreach ($scope as $role=>$access) {
        $name=esc_html($state['roles'][$role]);
        if ($access==='edit') echo '<a class="button" href="#sv-edit-'.(int)$role.'">Edit '.$name.'</a>';
        else echo '<span>'.$name.' · View only</span>';
    }
    echo '</div></section>';
    manager_agenda($visible,$from,$to,true);
    if (!in_array('edit',$scope,true)) return;
    // Keep all assignments in the workload so hidden ministries still block conflicts.
    [$busy]=workload($state);
    foreach ($scope as $role=>$access) {
        if ($access!=='edit') continue;
        echo '<section id="sv-edit-'.(int)$role.'"><h2>'.esc_html($state['roles'][$role]).' · Manage upcoming assignments</h2>';
        leader_dashboard($state,$role,true,false,false);
        leader_schedule_panel($state,$role,$busy);
        echo '</section>';
    }
}

function manager_agenda($state,$from,$to,$readonly=false) {
    $plan=absint($_GET['plan']??0);
    if ($readonly && isset($state['plans'][$plan])) {
        $from=$state['plans'][$plan]['from'];
        $to=$state['plans'][$plan]['to'];
    } else $plan=0;
    echo '<section><h2>Parish schedule</h2><form class="line" method="get">';
    manager_query_fields();
    input('From','from',$from,'date',true);
    input('Through','to',$to,'date',true);
    finish('Show assignments',true);
    if ($readonly && !empty($state['plans'])) {
        echo '<div class="line">';
        foreach ($state['plans'] as $id=>$schedule) echo '<a class="button" href="'.esc_url(plan_url($id)).'">'.esc_html($schedule['name']).'</a>';
        echo '</div>';
    }
    $events=array_filter($state['events'],fn($e)=>$e['date']>=$from && $e['date']<=$to && (!$plan || ($e['plan']??0)===$plan));
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    echo '<details'.($readonly || isset($_GET['from'])?' open':'').'><summary>'.count($events).' services · drafts and published assignments</summary>';
    foreach ($events as $e) {
        $link=add_query_arg(['focus_date'=>$e['date'],'from'=>$from,'to'=>$to],plan_url($e['plan']??0));
        $title=esc_html(event_title($state,$e));
        echo '<article>'.($readonly?'<strong>'.$title.'</strong>':'<a href="'.esc_url($link).'">'.$title.'</a>').' · '.($e['live']?'Published':'Draft');
        foreach ($e['slots'] as $slot) {
            echo '<div>'.esc_html($state['roles'][$slot['role']].' · '.($state['people'][$slot['who']]['name']??'Open')).'</div>';
        }
        echo '</article>';
    }
    echo '</details></section>';
}
