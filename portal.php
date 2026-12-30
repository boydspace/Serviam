<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/roster-contact.php';
require_once __DIR__.'/portal-home.php';
require_once __DIR__.'/minister-help.php';
function portal_content($part) {
    if (safe_mode() && !current_user_can('manage_options')) {
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        if (!headers_sent()) nocache_headers();
        return '<p role="status">Serviam is temporarily unavailable. Please check back later.</p>';
    }
    if ($part==='register') return registration_form(read_state()[0]);
    if ($part==='help') return '<h2>Minister Help Center</h2>'.minister_help([],true);
    $all=$part==='all';
    [$state,$raw]=read_state();
    $accountId=empty($_COOKIE[session_cookie()])?0:password_session($state);
    if ($accountId && isset($state['accounts'][$accountId]['temporary_until'])
        && !empty(get_transient(session_key())['reset_only']) && !current_user_can('manage_options')) {
        if (!empty($GLOBALS['serviam_login_rendered']) && !$all) return '';
        $GLOBALS['serviam_login_rendered']=true;
        return portal_heading($state).'<section class="uk-card uk-card-default uk-card-body serviam-access">'.
            '<p>Your account still has a temporary password. Choose a new password to continue to your schedule.</p>'.
            password_panel(true).login_panel(true).'</section>';
    }
    if ($all && manager_page($state)) return portal_manager($state,$raw);
    $signed=portal_account($state);
    $personal=linked_profile($state);
    $admin=current_user_can('manage_options') && (!$signed || isset($_GET['serviam_view']));
    if (!$signed && !$admin) {
        if (!empty($GLOBALS['serviam_login_rendered']) && !$all) return '';
        $GLOBALS['serviam_login_rendered']=true;
        $panel=$accountId?password_panel(true).login_panel(true):login_panel();
        $adminLink=$all || $part==='login'?manager_login_link():'';
        return portal_heading($state).'<section class="uk-card uk-card-default uk-card-body serviam-access">'.$panel.minister_signin_help().'</section>'.$adminLink.(($all || $part==='login')?registration_form($state,true):'');
    }
    $GLOBALS['parish_revision']=hash('sha256',$raw);
    ob_start();
    if ($all || $part==='login') echo portal_heading($state);
    if ($admin) {
        $selector=administrator_preview($state);
        if ($all || empty($GLOBALS['serviam_preview_rendered'])) echo $selector;
        $GLOBALS['serviam_preview_rendered']=true;
    } elseif ($personal && $all) {
        echo '<div class="sv-admin"><span>My profile · '.esc_html($state['people'][$personal]['name']).'</span><a href="'.esc_url(add_query_arg('serviam_view',$personal,volunteer_url())).'">Preview another minister</a></div>';
    }
    if ($all) $part=portal_navigation($state);
    if (in_array($part,['home','parish','roster','leader','openings','substitutes'],true)) {
        [$busy]=workload($state);
    }
    if (in_array($part,['home','assignments','parish','roster','leader','openings','substitutes'],true)) {
        uasort($state['events'],fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    }
    if ($part==='substitutes') $requests=opportunities($state);
    if ($part==='announcements') {
        if (!$all) echo '<h2>Parish announcements</h2>';
        portal_bulletins($state);
        return ob_get_clean();
    }
    if ($part==='help') {
        echo minister_help(portal_menu_pages($state));
        return ob_get_clean();
    }
    if ($part==='parish') {
        if (!$all) echo '<h2>Full schedule</h2>';
        if (isset($_GET['roster_saved'])) echo '<p role="status">Changes saved.</p>';
        parish_schedule($state,$busy,$admin);
        return ob_get_clean();
    }
    if (isset($_GET['password_saved'])) echo '<p role="status">Your password has been updated.</p>';
    if ($part==='roster') {
        ministry_roster($state,$admin,$busy);
        return ob_get_clean();
    }
    if ($part==='manage') {
        echo '<p><a href="'.esc_url(manager_url()).'">Open parish administration</a></p>';
        return ob_get_clean();
    }
    if ($part==='login') {
        if (!$admin && ($notice=get_transient(session_key().'_renewal_notice'))) {
            delete_transient(session_key().'_renewal_notice');
            echo '<p role="status">'.esc_html($notice).'</p>';
        }
        portal_renewals($state,$admin);
        if (!$admin && ($saved=get_transient(session_key().'_preferences_saved'))) {
            delete_transient(session_key().'_preferences_saved');
            echo '<p role="status">'.esc_html(is_string($saved)?$saved:'Notification preferences saved.').'</p>';
        }
        echo '<div id="sv-notification-preferences" style="scroll-margin-top:5rem">';
        notice_preferences($state,$admin);
        echo '</div>';
        if ($admin) account_preview($state);
        elseif ($personal) echo '<p>Signed in with WordPress · <a href="'.esc_url(manager_url('accounts')).'">Manage my minister profile</a> · <a href="'.esc_url(wp_logout_url(volunteer_url())).'">Sign out of WordPress</a></p>';
        else echo contact_panel($state).'<section class="uk-card uk-card-default uk-card-body">'.password_panel().login_panel(true).'</section>'.(management_tabs($state)?'':manager_login_link());
        return ob_get_clean();
    }
    if ($part==='openings' && !empty($_GET['opening'])) {
        if ($admin) echo '<fieldset disabled class="serviam-preview">';
        position_confirmation($state,$busy,sanitize_key($_GET['opening']));
        if ($admin) echo '</fieldset>';
    }
    if (isset($_GET['roster_saved'])) echo '<p role="status">Changes saved.</p>';
    if ($admin && !in_array($part,['assignments','home'],true)) echo '<fieldset disabled class="serviam-preview">';
    if ($part==='leader') leader_workspace($state,$busy);
    $profiles=[];
    foreach ($state['people'] as $id=>$p) if (owned($p,$id)) $profiles[$id]=$p['name'];
    if ($part==='home') {
        if ($admin) echo '<fieldset disabled class="serviam-preview">';
        portal_bulletins($state,true);
        portal_home($state,$profiles,$busy,$admin);
        if ($admin) echo '</fieldset>';
        return ob_get_clean();
    }
    if ($part==='assignments') {
        if (!$all) echo '<h2>My assignments</h2>';
        portal_schedule($state,$profiles,$admin);
        return ob_get_clean();
    }
    if (count($profiles)>1 && !in_array($part,['login','leader'],true)) {
        wp_enqueue_script('serviam-family-switch',plugins_url('family-switch.js',__FILE__),[],'1.62.0',true);
        echo '<label>Show schedules and preferences for <select data-family-switch><option value="">Everyone</option>';
        foreach ($profiles as $id=>$name) echo '<option value="'.(int)$id.'">'.esc_html($name).'</option>';
        echo '</select></label>';
    }
    $linked=$part==='leader';
    foreach ($state['people'] as $id=>$p) {
        if ($part==='leader' || $part==='login') break;
        if (!owned($p,$id)) continue;
        $linked=true;
        echo '<section data-serviam-profile="'.(int)$id.'" class="uk-card uk-card-default uk-card-body uk-margin"><h3 class="uk-card-title">'.esc_html($p['name']).'</h3>';
        if ($part==='availability') {
        echo '<details open><summary>Availability and service preferences</summary>';
        portal_form('preferences',$id);
        ac_portal($state,[$id=>$p['name']]);
        preference_fields($state,$p,false,$id);
        finish('Save preferences',true);
        echo '</details>';
        }
        if ($part==='openings') {
        $shown=false;
        foreach ($state['events'] as $key=>$event) {
            $openings=[];
            foreach ($event['slots'] as $i=>$slot) {
                if (!signup_open($state,$event,$slot) || !can_volunteer($state,$id,$key,$i,$busy)) continue;
                $openings[$slot['role']][]=$i;
            }
            if (!$openings) continue;
            if (!$shown) echo '<h4>Volunteer sign-ups</h4>';
            $shown=true;
            echo '<p><strong>'.esc_html(event_title($state,$event)).'</strong></p>';
            foreach ($openings as $role=>$indices) {
                portal_form('signup',$id,$key,$indices[0]);
                finish('Sign up · '.$state['roles'][$role].' ('.count($indices).' open)');
            }
        }
        if (!$shown) echo '<p>No open volunteer positions right now.</p>';
        }
        if ($part==='substitutes') {
        $showCover=true;
        $hasRequests=false;
        foreach ($requests as [$key,$i]) {
            $e=$state['events'][$key];
            $slot=$e['slots'][$i];
            $description=event_title($state,$e).' · '.$state['roles'][$slot['role']];
            if ($slot['who'] && $slot['who']!==$id && coverage_open($e,$slot) && can_volunteer($state,$id,$key,$i,$busy)) {
                if ($showCover) echo '<h4>Substitutes needed</h4>';
                $showCover=false;
                $hasRequests=true;
                portal_form('cover',$id,$key,$i);
                finish(portal_coverage_label($state,$slot,$description));
            }
            if ($slot['who']!==$id) continue;
            foreach ($requests as [$other,$j]) {
                if (!exchange_ok($state,$busy,$key,$i,$other,$j)) continue;
                $target=$state['events'][$other];
                $hasRequests=true;
                portal_form('exchange',$id,$key,$i);
                hidden('other',$other);
                hidden('other_slot',$j);
                $their=$target['slots'][$j];
                $accept=($their['offer']??null)===[$key,$i,$slot['request']];
                $pending=($slot['offer']??null)===[$other,$j,$their['request']];
                finish(($accept?'Accept swap of ':($pending?'Offer pending · ':'Offer to swap ')).$description.' for '.event_title($state,$target).' · '.$state['roles'][$target['slots'][$j]['role']]);
            }
        }
        if (!$hasRequests) echo '<p>No substitute or swap opportunities right now.</p>';
        }
        echo '</section>';
    }
    if ($part==='leader' && !empty($GLOBALS['serviam_account']['roles'])) {
        $linked=true;
        echo '<h3>Coordinate draft assignments</h3>';
        foreach ($state['events'] as $key=>$e) {
            if ($e['live'] || !upcoming($e)) continue;
            foreach ($e['slots'] as $i=>$slot) {
                if (!coordinates($state,$slot['role']) || leader_allowed($state,$slot['role'],'schedule')) continue;
                echo '<p>'.esc_html(event_title($state,$e).' · '.$state['roles'][$slot['role']].' · '.($state['people'][$slot['who']]['name']??'Open')).'</p>';
                portal_form('staff',0,$key,$i);
                $choices=[];
                foreach ($state['people'] as $id=>$p) {
                    if ($id===$slot['who'] || can_cover($state,$id,$key,$i,$busy)) $choices[$id]=$p['name'];
                }
                sort_minister_options($choices,$state['people']);
                dropdown('staff_id',[0=>'Open']+$choices,$slot['who']);
                finish('Save assignment');
            }
        }
    }
    if (!$linked && $all) echo '<p>Ask your parish coordinator to link your account.</p>';
    if ($admin) echo '</fieldset>';
    return ob_get_clean();
}

add_action('parish_reminder_tick',__NAMESPACE__.'\\remind');
function remind() {
    if (communications_paused()) return;
    [$state,$raw]=read_state();
    if (empty($state['reminders'])) return;
    $queue=[];
    $now=current_datetime();
    $cutoff=$now->format('Y-m-d H:i');
    $schedule=reminder_schedule($state);
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || $e['date'].' '.$e['start'] <= $cutoff) continue;
        $lead=due_reminder($schedule,$e,$now);
        if ($lead===null) continue;
        foreach ($e['slots'] as $i=>$slot) {
            $p=$state['people'][$slot['who']]??null;
            $history=reminder_history($slot);
            if (!$p || !$p['active'] || !wants_notice($p,'reminders') || ($history[$lead]??0)===$slot['who']) continue;
            $text=empty($schedule[$lead]['email_only']) && !empty($state['sms_reminders']) && !empty($p['sms_opt_in']) && $p['sms_opt_in']===$p['phone']
                && normalized_phone($p['phone']) && sms_enabled();
            $mode=reminder_choice($p);
            $legacy=!isset($p['notice_modes']['reminders']);
            $email=$mode==='sms' && !$legacy?'':$p['email'];
            if (!$text && !$email) {
                push_event($state,$slot['who'],'reminders',$e,$slot['role'],$lead);
                continue;
            }
            $queue[]=[$email,$text?$p['phone']:'',message_values($state,$p,$e,$slot['role'],$lead),$key,$i,$slot['who'],$lead,$mode==='both'];
            $history[$lead]=$slot['who'];
            $state['events'][$key]['slots'][$i]['reminded']=$history;
        }
    }
    if (!$queue) return;
    try { persist($state,$raw); } catch (\InvalidArgumentException $ex) { return; }
    foreach ($queue as [$address,$mobile,$values,$key,$i,$id,$lead,$both]) {
        $role=$state['events'][$key]['slots'][$i]['role'];
        push_event($state,$id,'reminders',$state['events'][$key],$role,$lead);
        $textSent=$mobile && deliver_message($state,"reminder_sms_$lead",$mobile,$values+['_reply_slot'=>[$key,$i]],people:[$id],role:$role);
        $emailSent=$address && ($both || !$textSent) && deliver_message($state,"reminder_email_$lead",$address,$values,people:[$id],role:$role);
        if (!$textSent && !$emailSent) {
            [$latest,$old]=read_state();
            if (($latest['events'][$key]['slots'][$i]['reminded'][$lead]??0)===$id) {
                unset($latest['events'][$key]['slots'][$i]['reminded'][$lead]);
                try { persist($latest,$old); } catch (\InvalidArgumentException $ex) {}
            }
        }
    }
}
