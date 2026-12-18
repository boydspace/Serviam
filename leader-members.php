<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function leader_member_matches($state,$role,$query) {
    require_valid(leader_allowed($state,$role,'members'),'You cannot manage this ministry.');
    $query=trim($query);
    require_valid(strlen($query)>=2,'Enter at least two letters.');
    $matches=[];
    foreach ($state['people'] as $id=>$p) {
        if (!$p['active'] || in_array($role,$p['roles'],true)) continue;
        if (stripos(remove_accents($p['name']),remove_accents($query))!==false)
            $matches[$id]=$p['name'];
    }
    sort_minister_options($matches,$state['people']);
    return array_slice($matches,0,15,true);
}

foreach (['wp_ajax_serviam_member_search','wp_ajax_nopriv_serviam_member_search'] as $hook) {
    add_action($hook,function(){
        [$state]=read_state();
        try {
            require_valid(portal_account($state) && hash_equals(portal_token(),field('portal_token')),'Please sign in again.');
            $matches=leader_member_matches($state,absint(field('role')),field('query'));
            wp_send_json_success(array_map(null,array_keys($matches),array_values($matches)));
        } catch (\InvalidArgumentException $e) {
            wp_send_json_error($e->getMessage(),403);
        }
    });
}

function leader_member_commitments($state,$role) {
    $dates=[];
    foreach ($state['events'] as $e) {
        if (!upcoming($e)) continue;
        foreach ($e['slots'] as $slot) {
            if ($slot['role']!==$role || !$slot['who']) continue;
            $id=$slot['who'];
            if (!isset($dates[$id]) || $e['date']<$dates[$id]) $dates[$id]=$e['date'];
        }
    }
    return $dates;
}

function change_leader_membership(&$state,$role,$add) {
    require_valid(leader_allowed($state,$role,'members'),'You cannot manage this ministry.');
    $id=absint(field('member'));
    $p=$state['people'][$id]??null;
    require_valid($p && in_array($role,$p['roles'],true)!==$add,'This membership has changed. Refresh the page.');
    if ($add) {
        require_valid($p['active'],'Ask an administrator to activate this minister first.');
        $state['people'][$id]['roles'][]=$role;
    } else {
        require_valid(!empty($_POST['confirm_remove']),'Confirm removal from this ministry.');
        $date=leader_member_commitments($state,$role)[$id]??null;
        require_valid(!$date,'Reassign the position on '.$date.' first.');
        $state['people'][$id]['roles']=array_values(array_diff($p['roles'],[$role]));
    }
    return $p['name'].($add?' added to ':' removed from ').$state['roles'][$role].'.';
}

function leader_members_panel($state,$role) {
    wp_enqueue_script('serviam-leader-members',plugins_url('leader-members.js',__FILE__),[],'1.62.0',true);
    $members=[];
    foreach ($state['people'] as $id=>$p) {
        if (in_array($role,$p['roles'],true)) $members[$id]=$p['name'].($p['active']?'':' (inactive)');
    }
    sort_minister_options($members,$state['people']);
    $dates=leader_member_commitments($state,$role);
    $open=(int)get_transient(session_key().'_members')===$role;
    if ($open) delete_transient(session_key().'_members');
    echo '<details data-leader-members="'.esc_url(admin_url('admin-ajax.php')).'"'.($open?' open':'').'><summary>Manage ministers · '.count($members).'</summary>';
    echo '<p>Search by name to add an existing minister. Removing someone here keeps their other ministries intact.</p>';
    portal_form('leader_add_member',0);
    hidden('role',$role);
    echo '<label>Find a minister <input type="search" autocomplete="off" placeholder="First or last name" minlength="2" required></label>
        <p role="status"></p><label>Matches <select name="member" required disabled></select></label>
        <button type="submit" disabled>Add to '.esc_html($state['roles'][$role]).'</button></form>';
    if (!empty($GLOBALS['serviam_account']['people'][0])) member_request_form($state,$role);
    foreach ($members as $id=>$name) {
        echo '<div style="padding:10px 0;border-top:1px solid #dce1ef"><strong>'.esc_html($name).'</strong>';
        if (isset($dates[$id])) {
            echo '<p>Reassign the upcoming position on '.esc_html(day($dates[$id])->format('M j, Y')).' before removal.</p>';
        } else {
            echo '<details><summary>Remove from ministry</summary>';
            portal_form('leader_remove_member',0);
            hidden('role',$role);
            hidden('member',$id);
            echo '<label><input type="checkbox" name="confirm_remove" required> Remove '.esc_html($name).' from '.esc_html($state['roles'][$role]).' only. Keep their parish profile and other ministries.</label>';
            finish('Confirm removal');
            echo '</details>';
        }
        echo '</div>';
    }
    echo '</details>';
}
