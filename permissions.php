<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const MINISTRY_SECTIONS=[
    'schedule'=>'Edit assignments and create and publish schedules dedicated to the selected ministry.',
    'people'=>'Manage membership without changing shared profiles. A linked minister can also request new profiles for approval.',
    'attendance'=>'View reports or allow exports for selected ministries.',
    'messages'=>'View recipient counts or send group email to selected ministries.'
];
const MINISTRY_LEVELS=['schedule'=>'Edit','people'=>'Manage','attendance'=>'View and export','messages'=>'Send email'];

// Read the actual session, never the preview identity or a relative's account.
function management_tabs($state=null,$editing=false) {
    if (current_user_can('manage_options')) return TABS;
    if (empty($_COOKIE[session_cookie()])) return [];
    $session=get_transient(session_key());
    if (empty($session['version']) || !empty($session['reset_only'])) return [];
    $state??=read_state()[0];
    $a=$state['accounts'][$session['id']??0]??[];
    if (empty($a['active']) || ($a['version']??null)!==$session['version'] ||
        isset($a['shared_family']) || empty($a['admin_tabs'])) return [];
    if ($a['people'] && (count($a['people'])!==1 || empty($state['people'][$a['people'][0]]['active']))) return [];
    $keys=$editing?array_diff($a['admin_tabs'],$a['view_tabs']??[]):$a['admin_tabs'];
    if ($editing) foreach (MINISTRY_SECTIONS as $tab=>$_) {
        if (isset($a[$tab.'_access'])) $keys=array_diff($keys,[$tab]);
    }
    return array_intersect_key(TABS,array_flip($keys));
}

function ministry_schedule_access($state) {
    return ministry_section_access($state,'schedule');
}

function ministry_section_access($state,$tab) {
    $a=$GLOBALS['serviam_account']??[];
    if (!isset(MINISTRY_SECTIONS[$tab],$a[$tab.'_access'])) return null;
    if (empty($a['active']) || !in_array($tab,$a['admin_tabs']??[],true) ||
        (!empty($a['people']) && empty($state['people'][$a['people'][0]]['active']))) return [];
    return array_intersect_key($a[$tab.'_access'],$state['roles']);
}

function management_nonce($action='parish_roster') {
    return current_user_can('manage_options')?$action:$action.'|'.session_key();
}

function management_reader($state,$tab,$from,$to) {
    if ($tab==='schedule') return manager_agenda($state,$from,$to,true);
    if ($tab==='attendance') return attendance_screen($state,$from,$to,true);
    echo '<section><h2>'.esc_html(TABS[$tab]).'</h2>';
    if ($tab==='families') {
        $groups=family_groups($state['people'])+array_fill_keys(array_keys($state['family_names']??[]),[]);
        foreach ($groups as $key=>$members) {
            echo '<article><b>'.esc_html(household_title($state,$key,$members)).'</b>';
            foreach ($members as $id=>$name) {
                $away=$state['people'][$id]['away']??[];
                echo '<div>'.esc_html($name.($away?' · Unavailable '.family_date_summary($away):'')).'</div>';
            }
            echo '</article>';
        }
    } elseif ($tab==='messages') {
        foreach (message_catalog($state) as $id=>[$group,$title]) {
            $message=message_template($state,$id);
            echo '<details><summary>'.esc_html($group.' · '.$title).'</summary><b>'.esc_html($message['subject']??'Text message').'</b><p>'.nl2br(esc_html($message['body'])).'</p></details>';
        }
    } elseif ($tab==='accounts') {
        foreach ($state['accounts']??[] as $account) {
            if (!empty($account['admin_tabs'])) continue;
            $names=[];
            foreach (array_merge($account['people'],$account['family_profiles']??[]) as $id) $names[]=$state['people'][$id]['name']??'';
            echo '<article>'.esc_html($account['login'].' · '.($account['active']?'Enabled':'Disabled').' · '.implode(', ',$names)).'</article>';
        }
    } elseif ($tab==='settings') {
        echo '<p>Parish · '.esc_html($state['parish_name']??get_bloginfo('name')).'</p>';
        echo '<p>Special services · '.esc_html([0=>'Volunteer only',1=>'Preferred',2=>'Available',3=>'Backup'][$state['annual_default']??0]).'</p>';
        echo '<p>Assignment reminders · '.(empty($state['reminders'])?'Off':'On').'</p>';
        foreach (reminder_schedule($state) as $days=>$rule) echo '<p>'.esc_html($days.' day(s) before · '.($rule['time']?:'Service start time').' · '.($rule['email_only']?'Email':'Minister preference')).'</p>';
        echo '<p>Text messaging · '.(sms_enabled()?'Configured':'Off').'</p>';
    } else {
        if ($tab==='people') uasort($state['people'],__NAMESPACE__.'\compare_ministers');
        echo '<div class="report-scroll"><table class="uk-table uk-table-divider">';
        $header=true;
        foreach (export_rows($state,$tab) as $row) {
            if ($tab==='people') {
                if (!$header) $row[5]=$state['family_names'][$row[5]]??(str_starts_with($row[5],'HH-')?'Linked':$row[5]);
                unset($row[1],$row[2]);
            }
            $cell=$header?'th':'td';
            echo '<tr>';
            foreach ($row as $value) echo '<'.$cell.'>'.esc_html((string)$value).'</'.$cell.'>';
            echo '</tr>';
            $header=false;
        }
        echo '</table></div>';
    }
    echo '</section>';
}

// Authorize the operation independently of the tab or URL supplied by the browser.
function management_allowed($state,$op) {
    if (current_user_can('manage_options')) return true;
    $tabs=management_tabs($state,true);
    $required=match($op) {
        'restore_version','create_plan','annual_mode','apply_rules','ungroup','delete_schedule','generate','undo_arrival','fill',
        'emergency_cancel','retry_emergency','sign_in_sheet','admin_request_sub','admin_withdraw_sub','admin_replace',
        'assign','cancel','review_schedule','publish','draft','clear','clear_service','pdf'=>'schedule',
        'save_rule','toggle_rule','remove_rule'=>'rules',
        'sign_in_sheets','attendance_pdf','headcount','count_template','count_import','undo_count_import'=>'attendance',
        'restore_contact'=>isset($tabs['accounts'])?'people':'',
        'people','reverse_renewal','download_renewal','approve_renewal','deny_renewal','review_member','form'=>'people',
        'family_access','family_form','family_calendar','save_family','delete_family','save_family_dates'=>'families',
        'account','provision_accounts','resend_welcome'=>'accounts',
        'invite_texts'=>isset($tabs['people'])?'messages':'',
        'cert_batch'=>isset($tabs['people'],$tabs['messages'])?'roles':'',
        'save_requirement'=>'roles',
        'services','roles'=>$op,
        'bulletin','ack_reminder','availability_campaign','resend_gap','gap_settings','digest_frequency','volunteer_digest','start_sub','coverage_settings','invite_ministry','close_signup','save_message','test_message','email','leader_mail','admin_mail'=>'messages',
        'settings','cert_reminders','registration_settings','service_defaults','tablet_code','tablet_timeout','reset_tablets'=>'settings',
        'import'=>isset($tabs['settings'])?'people':'',
        'export'=>array_key_exists(field('dataset',false),EXPORT_LABELS)?field('dataset',false):'',
        'remove'=>in_array(field('type',false),['people','roles','services'],true)?field('type',false):'',
        'list'=>isset($tabs['people'])?'people':'families',
        default=>''
    };
    return isset($tabs[$required]);
}
