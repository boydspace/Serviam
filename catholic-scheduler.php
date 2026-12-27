<?php
/**
 * Plugin Name: Serviam
 * Description: Catholic Ministry & Volunteer Scheduling. Manage ministers, service times, assignments and attendance for your parish.
 * Version: 1.152.0
 * Author: Fr. Andy Boyd
 * Author URI: https://fatherboyd.com
 * Update URI: https://github.com/boydspace/Serviam
 * Requires PHP: 8.0
 */
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/github-updates.php';
require_once __DIR__.'/planner.php';
require_once __DIR__.'/preassignments.php';
require_once __DIR__.'/schedules.php';
require_once __DIR__.'/schedule-versions.php';
require_once __DIR__.'/schedule-review.php';
require_once __DIR__.'/wizard.php';
require_once __DIR__.'/automatic-backups.php';
require_once __DIR__.'/cloud-backups.php';
require_once __DIR__.'/cloud-retention.php';
require_once __DIR__.'/cloud-restore.php';
require_once __DIR__.'/backup-alerts.php';
require_once __DIR__.'/administrator-activity.php';
require_once __DIR__.'/admin.php';
require_once __DIR__.'/administrator-help.php';
require_once __DIR__.'/dashboard.php';
require_once __DIR__.'/notifications.php';
require_once __DIR__.'/launch.php';
require_once __DIR__.'/ministers.php';
require_once __DIR__.'/editor.php';
require_once __DIR__.'/attendance.php';
require_once __DIR__.'/headcounts.php';
require_once __DIR__.'/sacristy.php';
require_once __DIR__.'/sms-info.php';
require_once __DIR__.'/twilio-webhooks.php';
require_once __DIR__.'/emergency.php';
require_once __DIR__.'/headcount-import.php';
require_once __DIR__.'/community.php';
require_once __DIR__.'/accounts.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/onboarding.php';
require_once __DIR__.'/welcome-campaign.php';
require_once __DIR__.'/family-access.php';
require_once __DIR__.'/portal-layout.php';
require_once __DIR__.'/portal-schedule.php';
require_once __DIR__.'/portal-manager.php';
require_once __DIR__.'/calendar-feed.php';
require_once __DIR__.'/portal.php';
require_once __DIR__.'/diagnostics.php';
require_once __DIR__.'/reminders.php';
require_once __DIR__.'/communications.php';
require_once __DIR__.'/email-designer.php';
require_once __DIR__.'/bulletins.php';
require_once __DIR__.'/messages.php';
require_once __DIR__.'/administrator-mail.php';
require_once __DIR__.'/leader-mail.php';
require_once __DIR__.'/leader-portal.php';
require_once __DIR__.'/leader-members.php';
require_once __DIR__.'/member-requests.php';
require_once __DIR__.'/registration.php';
require_once __DIR__.'/certifications.php';
require_once __DIR__.'/renewals.php';
require_once __DIR__.'/certification-reminders.php';
require_once __DIR__.'/positions.php';
require_once __DIR__.'/outreach.php';
require_once __DIR__.'/outreach-screen.php';
require_once __DIR__.'/volunteer-digest.php';
require_once __DIR__.'/digest-reminders.php';
require_once __DIR__.'/gap-alerts.php';
require_once __DIR__.'/availability-campaigns.php';
require_once __DIR__.'/acknowledgments.php';
require_once __DIR__.'/text-replies.php';
require_once __DIR__.'/message-screen.php';
require_once __DIR__.'/branding.php';
require_once __DIR__.'/checkin.php';
register_deactivation_hook(__FILE__,function(){
    wp_clear_scheduled_hook('parish_reminder_tick');
    wp_clear_scheduled_hook('serviam_cloud_cleanup');
});
require_once __DIR__.'/export.php';
require_once __DIR__.'/downloads.php';
require_once __DIR__.'/backup.php';
require_once __DIR__.'/schedule-rtf.php';
require_once __DIR__.'/schedule-import.php';

const OPTION = 'parish_roster_v1';
require_once __DIR__.'/production-mode.php';
function initialize() {
    if (get_option(OPTION,null)===null) {
        update_option(MODE_OPTION,'safe:'.wp_generate_uuid4(),false);
        if (!safe_mode() || production_mode()==='safe:new') throw new \RuntimeException('Unable to initialize Serviam Safe Mode.');
    }
    add_option(OPTION, [
        'roles'=>[1=>'Lector', 'Eucharistic Minister', 'Nursing Home Ministry', 'Sharing Shed'],
        'people'=>[], 'services'=>[], 'events'=>[], 'next'=>5
    ], '', false);
}
register_activation_hook(__FILE__, __NAMESPACE__.'\initialize');

function read_state() {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s", OPTION));
    if ($raw === null) {
        initialize();
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s", OPTION));
    }
    $state=maybe_unserialize($raw);
    if (!is_array($state)) wp_die('Unable to load the parish roster.');
    foreach ($state['people'] as $id=>$p) {
        $state['people'][$id]['phone']=normalized_phone($p['phone']??'')??$p['phone'];
    }
    foreach ($state['events'] as $key=>$event) {
        if (!empty($state['services'][$event['service']]['once'])) $state['events'][$key]['annual']=true;
    }
    return [$state, $raw];
}

function field($key, $required=true) {
    $v = sanitize_text_field(wp_unslash((string)($_POST[$key] ?? '')));
    if ($required && $v === '') throw new \InvalidArgumentException('Complete the required fields.');
    return $v;
}

function require_valid($condition, $message='That selection is unavailable.') {
    if (!$condition) throw new \InvalidArgumentException($message);
}

function selection($rows) {
    $id = absint(field('id', false));
    require_valid(!$id || isset($rows[$id]));
    return $id;
}

function update_roster(&$state, $op, $from, $to) {
    $roles = $state['roles'];
    $people = $state['people'];
    $services = $state['services'];
    $events =& $state['events'];
    $range = dates($from, $to);
    if ($op==='sign_in_sheets' || $op==='sign_in_sheet') download_sign_in_sheets($state,$op);
    if ($op==='headcount') return edit_headcount($state,$from,$to);
    if ($op==='count_template') count_template($state);
    if ($op==='count_import') return import_headcounts($state);
    if ($op==='undo_count_import') return undo_count_import($state);
    if (in_array($op,['save_rule','toggle_rule','remove_rule'],true)) return change_rule($state,$op);
    if ($op==='create_plan') {
        $result=build_plan($state,plan_input($state));
        $added=isset($_POST['auto_fill'])?fill($state,$result['keys']):0;
        return 'Draft created. '.count($result['keys']).' services, '.$result['total'].' positions, '.count($result['rules']['applied']).' pre-assigned, '.count($result['rules']['skipped']).' skipped and '.$added.' auto-filled.';
    }
    $plan=absint(field('plan',false));
    if ($op==='restore_version') return restore_version($state);
    if ($op==='delete_schedule') return delete_schedule($state,$plan);
    if ($plan) {
        require_valid(isset($state['plans'][$plan]),'Schedule not found.');
        $from=$state['plans'][$plan]['from'];
        $to=$state['plans'][$plan]['to'];
    }
    $keys=array_keys(plan_events($state,$plan,$from,$to));
    if ($op==='annual_mode') {
        $mode=field('annual_mode');
        require_valid(in_array($mode,['signup','schedule'],true));
        foreach ($keys as $key) {
            if ($events[$key]['live'] || empty($services[$events[$key]['service']]['once'])) continue;
            $events[$key]['signup']=$mode==='signup';
        }
        return 'Annual draft settings saved. Existing assignments kept.';
    }
    if ($op==='apply_rules') return apply_rules($state,$keys,true);
    if ($op==='clear_service') return clear_service_positions($state,$keys,$from,$to);
    if ($op==='ungroup') {
        require_valid($plan);
        foreach ($keys as $key) require_valid(!$events[$key]['live'],'Reopen the schedule before ungrouping.');
        foreach ($keys as $key) unset($events[$key]['plan']);
        unset($state['plans'][$plan],$state['acknowledgments'][$plan]);
        return 'Draft ungrouped. All dates and assignments are under Existing dates.';
    }
    if ($op === 'reset_tablets') {
        update_option('parish_tablet_version',wp_generate_uuid4(),false);
        delete_transient('serviam_pairing');
        return 'Tablet access reset. Generate a new pairing code for each device.';
    }
    if ($op==='account') return save_account($state);
    if ($op==='digest_frequency') return update_digest_frequency($state,field('digest_batch'),digest_interval());
    if (in_array($op,['start_sub','coverage_settings','invite_ministry','close_signup'],true)) return change_outreach($state,$op);
    if (in_array($op,['save_message','test_message'],true)) return change_message($state,$op);
    if ($op==='save_twilio') return save_twilio();
    if ($op==='save_replies') return save_replies();
    if ($op==='test_twilio') return test_twilio($state);
    if ($op==='clear_twilio') {
        require_valid(!external_twilio() && delete_option(TWILIO_OPTION),'Could not remove the saved Twilio settings.');
        return 'Twilio disconnected.';
    }
    if ($op === 'import') return import_people($state);
    if ($op==='branding') return save_branding($state);
    if ($op==='cert_reminders') return save_cert_reminders($state);
    if ($op==='save_requirement') return save_requirement($state);
    if ($op==='registration_settings') {
        $state['registration_roles']=array_values(array_intersect(array_keys($roles),array_filter((array)($_POST['registration_roles']??[]),'is_scalar')));
        return $state['registration_roles']?'Registration settings saved.':'Self-registration closed.';
    }
    if ($op==='service_defaults') {
        $rank=field('annual_default');
        require_valid(in_array($rank,['0','1','2','3'],true),'Choose a valid annual preference.');
        $state['annual_default']=(int)$rank;
        if (isset($_POST['show_preferred_times'])) $state['show_preferred_times']=field('show_preferred_times')==='1';
        return 'Service defaults saved.';
    }
    if ($op === 'settings') {
        $state['reminder_schedule']=posted_reminders();
        require_valid(!isset($_POST['sms_reminders']) || isset($_POST['reminders']),'Enable assignment reminders before allowing text reminders.');
        $state['reminders'] = isset($_POST['reminders']);
        $state['sms_notifications']=isset($_POST['sms_notifications']);
        $state['sms_reminders']=$state['reminders'] && isset($_POST['sms_reminders']);

        return 'Settings saved.';
    }
    if ($op==='export') {
        if (field('dataset')==='attendance' && field('report_view',false)==='headcounts') {
            download_headcounts($state,$from,$to,absint(field('count_service')),field('format'),count_period(field('count_period',false)));
        }
        if (field('format')!=='pdf') download_table($state,$keys,$from,$to);
        $dataset=field('dataset');
        require_valid(in_array($dataset,['schedule','attendance'],true),'PDF is available for schedules and attendance.');
        $op=$dataset==='schedule'?'pdf':'attendance_pdf';
    }
    if ($op === 'pdf') download_pdf($state,$keys,$from,$to);
    if ($op === 'attendance_pdf') {
        $report=selected_attendance_report($state,$from,$to);
        $data=attendance_pdf($state,$report,$from,$to);
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="'.(!empty($report['workload'])?'workload':'attendance').'-'.$from.'-'.$to.'.pdf"');
        echo $data;
        exit;
    }
    if (in_array($op, ['roles','people','services'], true)) {
        $id = selection($state[$op]) ?: $state['next']++;
        $parts=[];
        if ($op==='people' && (isset($_POST['first_name']) || isset($_POST['last_name']))) {
            $first_name=field('first_name',false);
            $last_name=field('last_name',false);
            if ($first_name==='' && $last_name==='' && isset($people[$id]) && empty($people[$id]['first_name'])) {
                $name=$people[$id]['name'];
            } else {
                require_valid($first_name!=='' && $last_name!=='','Enter both first and last names.');
                $parts=compact('first_name','last_name');
                $name=$first_name.' '.$last_name;
            }
        } else {
            $name=field('name');
        }
        if ($op === 'roles') {
            require_valid(!in_array(strtolower($name), array_map('strtolower', array_diff_key($roles, [$id=>1]))), 'That ministry already exists.');
            $state['roles'][$id] = $name;
            ministry_requirements($state,$id);
            if (isset($_POST['manage_leaders'])) {
                $selected=(array)($_POST['leaders']??[]);
                $ids=array_values(array_intersect(array_keys($people),$selected));
                require_valid(count($ids)===count($selected),'Choose existing ministers as leaders.');
                if ($ids) $state['leaders'][$id]=$ids;
                else unset($state['leaders'][$id]);
                if (isset($state['leader_mail'][$id])) $state['leader_mail'][$id]=array_intersect_key($state['leader_mail'][$id],array_flip($ids));
                foreach ($state['accounts']??[] as $account=>$record) {
                    if (!in_array($record['people'][0]??0,$ids,true)) unset($state['accounts'][$account]['leader_access'][$id]);
                }
            }
        } elseif ($op === 'services') {
            $start = field('start');
            $end = field('end');
            $kind=field('kind',false) ?: 'weekly';
            require_valid(in_array($kind,['weekly','fortnight','ordinal','monthday','once'],true));
            $day=(int)field('day',in_array($kind,['weekly','ordinal'],true));
            foreach ([$start,$end] as $time) require_valid(preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time));
            require_valid($day >= 0 && $day <= 6, 'Choose a valid weekday.');
            require_valid($start < $end, 'Choose an end time later than the start on the same day. Check AM and PM.');
            $needs = [];
            foreach ($roles as $r=>$label) {
                $n = absint($_POST['needs'][$r] ?? 0);
                if ($n) $needs[$r] = min(50, $n);
            }
            require_valid($needs, 'Enter at least one position.');
            $once = $kind==='once' ? field('once',false) : '';
            if ($kind==='once') {
                $rule=field('annual_rule',false) ?: 'manual';
                require_valid(isset(annual_rules()[$rule]),'Select an annual date rule.');
                if (!$once && isset(EASTER_DATES[$rule])) {
                    $year=absint(field('annual_year'));
                    require_valid($year>=1583 && $year<=9999,'Choose a valid Gregorian year.');
                    $once=gregorian_easter($year)->modify(EASTER_DATES[$rule][1].' days')->format('Y-m-d');
                }
                require_valid($once!=='','Enter a service date.');
            }
            if ($once) $day = (int)day($once)->format('w');
            $anchor=$kind==='fortnight'?field('anchor'):'';
            if ($anchor) $day=(int)day($anchor)->format('w');
            $weeks=[];
            $sunday_weekend=false;
            $monthday=0;
            if ($kind==='ordinal') {
                $weeks=array_values(array_intersect([1,2,3,4,5,-1],(array)($_POST['weeks']??[])));
                require_valid($weeks,'Select at least one occurrence in the month.');
                $sunday_weekend=$day===6 && isset($_POST['sunday_weekend']);
            }
            if ($kind==='monthday') {
                $monthday=(int)field('monthday');
                require_valid($monthday===-1 || ($monthday>=1 && $monthday<=31),'Select a day of the month.');
            }
            $months = $once ? [] : array_values(array_intersect(range(1,12),(array)($_POST['months']??[])));
            $alt_start = field('alt_start',false);
            $alt_end = field('alt_end',false);
            if ($months) {
                foreach ([$alt_start,$alt_end] as $time) require_valid(preg_match('/^([01]\\d|2[0-3]):[0-5]\\d$/D',$time),'Enter both seasonal times.');
                require_valid($alt_start < $alt_end,'Check the seasonal end time.');
            }
            $alt_needs = $needs;
            if ($months) {
                foreach ($roles as $r=>$label) {
                    $value = $_POST['alt_needs'][$r] ?? '';
                    if ($value === '') continue;
                    $alt_needs[$r] = min(50,absint($value));
                }
            }
            $alt_needs = array_filter($alt_needs);
            require_valid($alt_needs,'Enter at least one seasonal position.');
            $record = compact('name','start','end','day','needs','once','months','alt_start','alt_end','alt_needs','kind','anchor','weeks','sunday_weekend','monthday');
            if (isset($_POST['track_headcount'])) $record['track_headcount']=true;
            foreach ($events as $event) {
                if ($event['service'] != $id) continue;
                require_valid(empty($services[$id]['once']) === ($once===''),'Remove existing service dates before switching between weekly and single-date services.');
            }
            if ($once) {
                $record['annual_rule']=$rule;
                if ($rule==='fixed') {
                    $record['annual_md']=substr($once,5);
                    if (($services[$id]['annual_rule']??'')==='fixed' && !isset($_POST['reset_fixed'])) {
                        $record['annual_md']=$services[$id]['annual_md'];
                    }
                }
                return save_occurrence($state,$id,$record);
            }
            $state['services'][$id] = $record;
        } else {
            $email = strtolower(field('email', false));
            require_valid(is_email($email), 'Enter a valid email address.');
            $phone = checked_phone(field('phone',false));
            $family = $people[$id]['family']??'';
            $active = isset($_POST['active']);

            $roles = array_values(array_intersect(array_keys($roles), (array)($_POST['roles'] ?? [])));
            $preferences = posted_preferences($services,$roles,$people[$id]??[]);
            $services = [];
            $away = preg_split('/[\s,]+/', field('away', false), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($away as $date) day($date);
            require_valid($roles, 'Choose at least one ministry.');
            $person = $parts+compact('preferences','name','family','email','phone','active','roles','services','away');
            save_away_rules($person,$people[$id]??[]);
            save_certifications($state,$people[$id]??[],$person);
            if (isset($_POST['sms_opt_in'])) {
                require_valid($phone!=='','Enter a mobile number for text reminders.');
                $person['sms_opt_in']=$phone;
            }
            foreach ($events as $event) {
                if ($event['date'] < current_time('Y-m-d')) continue;
                foreach ($event['slots'] as $slot) {
                    require_valid($slot['who'] != $id || eligible($person,$event,$slot['role'],[]),
                        'Reassign this minister first on '.$event['date'].'.');
                }
            }
            $person['family']=resolve_family($state['people'],$id,$state['family_names']??[]);
            if (isset($people[$id])) {
                $previous=$people[$id];
                if (isset($previous['muted_notices'])) {
                    $person['muted_notices']=$previous['muted_notices'];
                    if (isset($person['sms_opt_in'])) $person['muted_notices']=array_values(array_diff($person['muted_notices'],['reminders']));
                }
                if (isset($previous['renewal_history'])) $person['renewal_history']=$previous['renewal_history'];
                if (isset($previous['contact_history'])) $person['contact_history']=$previous['contact_history'];
                foreach (['email','phone'] as $field) {
                    record_contact_change($person,$field,$previous[$field],$person[$field],'administrator');
                }
            }
            $oldPerson=$people[$id]??[];
            if (isset($oldPerson['sms_history'])) $person['sms_history']=$oldPerson['sms_history'];
            if (!empty($oldPerson['sms_opt_in']) && $oldPerson['sms_opt_in']!==$phone) {
                require_valid(empty($person['sms_opt_in']),'Save the new number without text reminders first. Obtain separate permission for that number.');
            }
            foreach (['notice_modes','notice_phone'] as $field) if (isset($oldPerson[$field])) $person[$field]=$oldPerson[$field];
            if (($oldPerson['phone']??'')!==$phone) clear_notice_number($person,'administrator');
            if (isset($person['notice_modes']) && ($person['sms_opt_in']??'')!==($oldPerson['sms_opt_in']??'')) unset($person['notice_modes']['reminders']);
            $newSms=!empty($person['sms_opt_in']) && ($oldPerson['sms_opt_in']??'')!==$person['sms_opt_in'];
            if ($newSms) require_valid(!twilio_number_blocked($phone),'This number has opted out at Twilio. The minister must text START to the Serviam number before giving fresh consent.');
            $details=$newSms?sms_admin_details($state):[];
            record_sms_choice($person,$oldPerson['sms_opt_in']??'','administrator',$details);
            $state['people'][$id] = $person;
            share_unavailable($state,$id,true);
        }
        return 'Saved.';
    }
    if ($op === 'remove') {
        $type = field('type');
        require_valid(in_array($type,['roles','people','services'],true));
        $id = selection($state[$type]);
        require_valid($id);
        $warning = 'This record is in use. Remove its references first.';
        if ($type==='people') require_valid(empty($state['renewals'][$id]),'Review pending certifications before removing this minister.');
        $reference=['services'=>'service','roles'=>'role','people'=>'person'][$type];
        if ($type==='roles') foreach ($state['requirements']??[] as $rule) require_valid(!in_array($id,$rule['roles'],true),'Uncheck this ministry in its requirements first. Archive unused requirements.');
        foreach ($state['member_requests']??[] as $request) {
            require_valid(!($type==='roles' && in_array($id,$request['roles']??[$request['role']],true)) && !($type==='people' && $request['leader']===$id),'Review the pending minister request first.');
        }
        foreach ($state['rules']??[] as $rule) {
            $inRotation=$type==='people' && in_array($id,$rule['order']??[],true);
            $inTeam=$type==='people' && in_array($id,$rule['members']??[],true);
            require_valid(!$inTeam && !$inRotation && $rule[$reference]!==$id,'Remove the related recurring pre-assignment first.');
        }
        foreach ($events as $e) {
            if ($type==='roles') require_valid(!isset($e['last_public']['vacancies'][$id]),$warning);
            foreach ($e['last_public']['slots']??[] as $prior) {
                if ($type==='people') require_valid($prior['who']!==$id,$warning);
                if ($type==='roles') require_valid($prior['role']!==$id,$warning);
            }
            if ($type === 'services') require_valid($e['service'] != $id, $warning);
            foreach ($e['slots'] as $slot) {
                if ($type === 'people') require_valid($slot['who'] != $id && ($slot['original']??0) != $id, $warning);
                if ($type === 'roles') require_valid($slot['role'] != $id, $warning);
            }
        }
        if ($type !== 'people') foreach ($people as $p) require_valid(!in_array($id,$p[$type]), $warning);
        if ($type === 'roles') {
            foreach ($services as $s) {
                require_valid(!isset($s['needs'][$id]) && !isset($s['alt_needs'][$id]), $warning);
                foreach ($s['years']??[] as $occurrence) require_valid(!isset($occurrence['needs'][$id]),$warning);
            }

        }
        foreach ($state['accounts']??[] as $key=>$account) {
            if ($type==='people' && ($account['automatic']??0)===$id && $account['people']===[$id]) {
                unset($state['accounts'][$key]);
                continue;
            }
            require_valid(!in_array($id,$account[$type]??[],true),'Unlink this record in Accounts first.');
        }
        if ($type==='roles') unset($state['leaders'][$id],$state['leader_mail'][$id]);
        if ($type==='people') foreach ($state['leaders']??[] as $role=>$ids) {
            $state['leaders'][$role]=array_values(array_diff($ids,[$id]));
            unset($state['leader_mail'][$role][$id]);
        }
        unset($state[$type][$id]);
        return 'Removed.';
    }
    if ($op === 'generate') {
        require_valid(!$plan);
        $id = absint(field('service'));
        require_valid(isset($services[$id]) && empty($services[$id]['once']));
        $before=array_keys($events);
        $added=generate($state,$id,$range,field('repeat')==='weekly');
        $rules=apply_rules($state,array_diff(array_keys($events),$before));
        return $added.' services added. '.count($rules['applied']).' pre-assigned, '.count($rules['skipped']).' skipped. Existing dates were preserved.';
    }
    if ($op === 'email') {
        $role = absint(field('role'));
        require_valid(!$role || isset($roles[$role]));
        $draft=posted_message($state,'announcement');
        $recipients = [];
        foreach ($people as $personId=>$p) {
            if ($p['active'] && (!$role || in_array($role,$p['roles']))) {
                foreach (notice_targets($state,$p,'groups') as $address) $recipients[$address][]=$personId;
            }
        }
        require_valid($recipients, 'No reachable subscribers in this group.');
        $sent = 0;
        $busy=str_contains($draft['body'],POSITIONS_TOKEN)?workload($state)[0]:null;
        foreach ($recipients as $address=>$ids) {
            if (deliver_notice($state,'announcement',$address,[],$draft,people:$ids,busy:$busy,role:$role)) $sent++;
        }
        return $sent.' of '.count($recipients).' messages accepted by WordPress. Delivery is unconfirmed.';
    }
    require_valid($keys, 'No services in this range.');
    if ($op==='admin_replace') {
        $key=field('event');
        require_valid(in_array($key,$keys,true) && ctype_digit(field('slot')) && ctype_digit(field('replacement')));
        $index=(int)field('slot');
        $event=$events[$key];
        $entry=$event['slots'][$index]??[];
        $replacement=(int)field('replacement');
        require_valid($event['live'] && upcoming($event) && !empty($entry['who']) && $entry['who']===absint(field('person'))
            && empty($entry['arrival']),'This assignment has changed or the service has started. Refresh the schedule.');
        [$busy]=workload($state);
        require_valid($replacement!==$entry['who'] && isset($people[$replacement]) && can_cover($state,$replacement,$key,$index,$busy),
            'Choose an eligible replacement who is available for this service.');
        place($state,$key,$index,$replacement);
        return $people[$replacement]['name'].' replaced '.$people[$entry['who']]['name'].' for this service.';
    }
    if ($op==='admin_request_sub' || $op==='admin_withdraw_sub') {
        $key=field('event');
        require_valid(in_array($key,$keys,true) && ctype_digit(field('slot')));
        if ($op==='admin_withdraw_sub') {
            withdraw_substitute($state,$key,(int)field('slot'),absint(field('person')));
            return 'Substitute request withdrawn. The original minister remains scheduled. Follow-up emails have stopped.';
        }
        request_substitute($state,$key,(int)field('slot'),absint(field('person')));
        return 'Substitute requested. The original minister stays assigned until someone covers. Check Messages for email status.';
    }
    if ($op==='undo_arrival') {
        $key=field('event');
        $index=absint(field('slot'));
        require_valid(in_array($key,$keys,true) && isset($events[$key]['slots'][$index]['arrival']));
        undo_checkin($state,$key,$index);
        return 'Sign-in removed.';
    }
    if ($op === 'fill') return fill($state,$keys).' positions filled. Review remaining openings.';
    if ($op === 'assign' || $op === 'cancel') {
        $key = field('event');
        require_valid(in_array($key,$keys,true) && !$events[$key]['live'], 'Only drafts can be changed.');
        if ($op === 'cancel') {
            require_valid(!schedule_has_attendance($events[$key]),'Service dates with attendance cannot be deleted.');
            unset($events[$key]);
            return 'Service removed from the schedule.';
        }
        $e =& $events[$key];
        $i = absint(field('slot'));
        $id = absint(field('who',false));
        require_valid(isset($e['slots'][$i]));
        $slot =& $e['slots'][$i];
        require_valid(empty($slot['arrival']),'Undo the sign-in before changing this assignment.');
        if ($slot['who']===$id) {
            $slot['manual']=(bool)$id;
            return 'Assignment updated.';
        }
        unset($slot['outreach'],$slot['offer'],$slot['recurring'],$slot['rotation_notice']);
        $slot['who'] = 0;
        [$busy] = workload($state);
        require_valid(!$id || (isset($people[$id]) && eligible_for_service($state,$people[$id],$e,$slot['role'],$busy[$id][$e['date']] ?? [])), 'Minister is unavailable, already assigned or missing required certification.');
        $slot['who'] = $id;
        $slot['manual'] = (bool)$id;
        unset($slot['request'],$slot['reminded']);
        return 'Assignment updated.';
    }
    require_valid(in_array($op,['publish','draft','clear'],true));
    foreach ($keys as $key) {
        $event =& $events[$key];
        if ($op === 'clear') {
            if (!$event['live']) foreach ($event['slots'] as &$slot) if (!$slot['manual'] && empty($slot['arrival']) && empty($slot['request'])) $slot['who'] = 0;
            unset($slot);
        } else {
            if ($op==='draft' && $event['live']) $event['last_public']=published_snapshot($event);
            if ($op==='publish') unset($event['last_public']);
            $event['live'] = $op === 'publish';
        }
    }
    return $plan?'Schedule updated.':'Selected date range updated.';
}

foreach (['admin_post_parish_roster','admin_post_nopriv_parish_roster'] as $hook) add_action($hook, function(){
    global $wpdb;
    [$state,$raw] = read_state();
    if (!current_user_can('manage_options') && (($_POST['sv_page']??'')!=='manage' ||
        !isset(management_tabs($state,true)[field('tab',false)]) || !management_allowed($state,field('op',false)))) {
        wp_die('Access denied.','Serviam',['response'=>403]);
    }
    check_admin_referer(management_nonce());
    if (($_POST['sv_page']??'')==='manage') $GLOBALS['sv_schedule_front']=true;
    try {
        require_valid(hash_equals(hash('sha256',$raw),field('revision')), 'Roster changed. Reload and try again.');
        $op = field('op');
        if (in_array($op,['emergency_cancel','retry_emergency'],true)) emergency_request($state,$raw,$op);
        if ($op==='resend_welcome') {
            require_valid(isset($_POST['_parish_json']),'Use the welcome email controls in Portal accounts.');
            $prior=$state;
            $accepted=resend_welcome($state,$raw,absint(field('recipient')),field('mode'));
            if ($accepted) audit_change($prior,$state,$op);
            wp_send_json_success(['accepted'=>$accepted,'revision'=>hash('sha256',serialize($state))]);
        }
        if ($op==='tablet_code') wp_send_json_success(['code'=>issue_tablet_code()]);

        if ($op==='cert_batch') {
            require_valid(isset($_POST['_parish_json']));
            $only=null;
            if (isset($_POST['cert_recipient'])) {
                $recipient=field('cert_recipient');
                require_valid(ctype_digit($recipient) && (int)$recipient>0);
                $only=(int)$recipient;
            }
            wp_send_json_success(certification_batch($state,absint(field('id')),field('batch_token',false),$only));
        }
        if ($op==='volunteer_digest') {
            require_valid(isset($_POST['_parish_json']),'Use the invitation preview to review recipients.');
            $digest=volunteer_digest($state,posted_message($state,$op),absint(field('digest_role')),
                field('digest_start',false),field('digest_end',false),!empty($_POST['digest_open']),!empty($_POST['digest_subs']),null,digest_interval());
            wp_send_json_success(digest_request($state,$raw,$digest,field('digest_token',false)));
        }
        if ($op==='invite_ministry') $invitation=posted_message($state,'invite');
        $from = field('from');
        $to = field('to');
        $changes=[];
        if ($op==='publish' || $op==='review_schedule') {
            $plan=absint(field('plan',false));
            require_valid(!$plan || isset($state['plans'][$plan]));
            $reviewEvents=plan_events($state,$plan,$state['plans'][$plan]['from']??$from,$state['plans'][$plan]['to']??$to);
            if ($op==='publish') $reviewEvents=array_filter($reviewEvents,fn($e)=>!$e['live']);
            require_valid($reviewEvents,'No services to review.');
            $drafts=array_keys($reviewEvents);
            $review=schedule_review($state,$reviewEvents,!empty($_POST['notify_first']));
            $changes=$review['changes'];
            unset($review['changes']);
            $action='publish_'.hash('sha256',$raw.serialize([$drafts,$review]));
            if ($op==='review_schedule' || !isset($_POST['review_token'])) {
                require_valid(isset($_POST['_parish_json']),'Use the schedule editor to review before publishing.');
                $report=readiness_sections($review,$op==='publish');
                unset($review['comparison']);
                wp_send_json_success($review+['token'=>wp_create_nonce($action),'report'=>$report]);
            }
            require_valid(!$review['blocked'] && wp_verify_nonce(field('review_token'),$action),'Review the latest schedule before publishing.');
            require_review_acceptance($review);
        }
        if ($op==='backup') download_backup($state);
        $before=$state;
        if (in_array($op,['download_renewal','approve_renewal','deny_renewal'],true)) $renewalMessage=renewal_review($state,$op);
        if ($op==='auto_download') download_snapshot(absint(field('copy_id')));
        if (isset($renewalMessage)) $message=$renewalMessage;
        elseif ($op==='ack_reminder') {
            $message=ack_reminder($state);
        } elseif ($op==='availability_campaign') {
            $message=ac_change($state);
        } elseif ($op==='resend_gap') {
            $message=resend_gap(field('gap_id'),field('gap_version'),field('gap_kind')==='clear');
        } elseif ($op==='gap_settings') {
            $message=save_gap_settings();
        } elseif ($op==='auto_config') {
            $message=configure_backups();
        } elseif ($op==='auto_run') {
            require_valid(current_user_can('manage_options') && create_snapshot(),'Backup unavailable. Check your backup settings, encryption and database capacity or wait for the current run to finish.');
            $message='Local backup verified. '.(get_option(CLOUD_ACCOUNT)?(!empty(get_option(CLOUD_RESULT)['ok'])?'Cloud copy verified.':'Cloud copy unverified. Check Off-site backups.'):'');
        } elseif ($op==='communications') {
            require_valid(current_user_can('manage_options'));
            $pause=field('pause')==='1';
            update_option(PAUSE_OPTION,$pause?'1':'0',false);
            require_valid((bool)get_option(PAUSE_OPTION,false)===$pause,'Could not save communication settings.');
            $message=$pause?'Serviam sending paused.':'Serviam sending enabled.';
        } elseif ($op==='retry_delivery') {
            $message=retry_announcement($state,absint(field('delivery_id')));
        } elseif ($op==='link_my_profile') {
            $message=link_my_profile($state);
        } elseif ($op==='family_access') {
            $message=save_family_access($state);
        } elseif ($op==='provision_accounts') {
            $message='Account setup complete.';
        } elseif ($op==='review_member') {
            $message=review_member_request($state);
        } elseif ($op==='bulletin') {
            $message=bulletin_change($state);
        } elseif ($op==='leader_mail') {
            $message=save_leader_mail($state);
        } elseif ($op==='admin_mail') {
            $message=save_administrator_mail();
        } elseif ($op==='restore') {
            $message=restore_backup($state,$destinationKey);
        } else {
            $message = update_roster($state,$op,$from,$to);
        }
        if ($op==='clear_service') {
            $confirmation='clear-service-'.hash('sha256',$raw.serialize($message).field('plan',false).field('target_service').field('clear_mode'));
            if (!isset($_POST['clear_token'])) wp_send_json_success($message+['token'=>wp_create_nonce($confirmation)]);
            require_valid(wp_verify_nonce(field('clear_token'),$confirmation),'Review the updated positions before confirming.');
            $message=$message['action'].' · '.$message['count'].' positions updated.';
        }
        if ($op==='apply_rules') {
            if (empty($_POST['confirm_rules'])) wp_send_json_success($message);
            $message=count($message['applied']).' pre-assignments applied. '.count($message['skipped']).' skipped.';
        }
        $resend=0;
        $welcome=in_array($op,['review_member','import','provision_accounts'],true)
            ?sync_minister_accounts($state,$before,$op==='provision_accounts'):[];
        if ($op==='people') {
            $consentId=absint(field('id',false))?:array_key_first(array_diff_key($state['people'],$before['people']));
            $welcome=prepare_profile_logins($state,$before,absint(field('id',false)),$resend);
        }
        if ($op==='account' && field('email_action',false)==='welcome') {
            $key=absint(field('id'));
            require_valid(($before['accounts'][$key]['code_email']??'')!==($state['accounts'][$key]['code_email']??''),'Sign-in email unchanged.');
            $resend=review_updated_welcome($state,$key);
        }
        if ($op==='invite_ministry') $state['events'][field('event')]['invites'][absint(field('role'))]['draft']=$invitation;
        if ($op==='publish') save_with_rotation_notices($state,$raw,$drafts);
        elseif ($op==='restore') $message.=persist_restore($state,$raw,$before,$destinationKey);
        elseif (!in_array($op,['auto_config','auto_run','gap_settings','resend_gap','ack_reminder'],true)) persist($state,$raw);
        if ($op==='people') $message.=sms_enrollment_confirmation($before,$state,$consentId);
        if ($op==='bulletin' && field('bulletin_action')==='email') $message=bulletin_email($state,absint(field('bulletin')));
        if (isset($renewalMessage)) renewal_decided($before,$op);
        if ($op==='publish' && $review['exceptions']) activity_record('schedule','Accepted publication exceptions','Plan '.$plan.' · '.implode(', ',array_keys($review['exceptions'])));
        if ($op==='availability_campaign' && field('ac_action')==='start') ac_dispatch(field('ac_key'));
        if ($op!=='auto_run') audit_change($before,$state,$op);
        if (in_array($op,['cancel','clear_service','delete_schedule'],true)) {
            $changes=schedule_changes(array_diff_key($before['events'],$state['events']),false,true);
        }
        if ($op==='undo_arrival') administrator_activity($before,$state,'undo_arrival');
        if ($op==='admin_replace') {
            $key=field('event');
            $index=(int)field('slot');
            $event=$state['events'][$key];
            $slot=$event['slots'][$index];
            $changes=[['released',$before['events'][$key],$slot['role'],$before['events'][$key]['slots'][$index]['who']],
                ['assigned',$event,$slot['role'],$slot['who']]];
            administrator_activity($before,$state,'staff');
            leader_activity($before,$state,'staff');
        }
        if ($changes) $message.=email_schedule_changes($op==='publish'?$state:$before,$changes);
        if ($resend) $message.=send_updated_welcome($state,$resend);
        if ($welcome) $message.=send_welcomes($state,$welcome);
        if ($op==='review_member') {
            $request=$before['member_requests'][absint(field('request_id'))];
            $message.=' '.notify_member_decision($state,$request,field('decision'));
        }
        if (in_array($op,['assign','publish','draft','cancel','fill','clear','apply_rules','create_plan'],true)) leader_activity($before,$state,$op);
        if ($op==='admin_request_sub' || $op==='admin_withdraw_sub') {
            $activity=$op==='admin_request_sub'?'request':'withdraw';
            administrator_activity($before,$state,$activity);
            leader_activity($before,$state,$activity);
        }
        if (in_array($op,['admin_replace','admin_withdraw_sub'],true)) {
            $key=field('event');
            $index=(int)field('slot');
            notify_sub_closed($state,$before['events'][$key]['slots'][$index],$key,$index);
        }
        if (in_array($op,['start_sub','admin_request_sub'],true)) notify_sub_request($state,$before,field('event'),absint(field('slot')));
        if ($op==='invite_ministry') $message=send_invitation($state,field('event'),absint(field('role')),$invitation);
        if ($op==='restore') update_option('parish_tablet_version',wp_generate_uuid4(),false);
        $destination=$op==='resend_gap'?url('dashboard').'#sv-gap-history':url(field('tab'));
        if ($op==='bulletin') $destination=bulletin_url();
        if (in_array($op,['count_import','undo_count_import'],true)) $destination=add_query_arg('report_view','headcounts',url('attendance'));
        if ($op==='headcount') $destination=add_query_arg(['report_view'=>'headcounts','count_period'=>count_period(field('count_period',false)),'count_service'=>absint(field('count_service',false))],url('attendance'));
        if ($op==='ack_reminder') $destination=url('dashboard').'#sv-acknowledgments';
        if ($op==='family_access') $destination=add_query_arg('access',field('household'),url('families'));
        if (in_array($op,['auto_config','auto_run'],true)) $destination=add_query_arg('history','backups',url('settings'));
        if ($op==='retry_delivery') $destination=add_query_arg('template','delivery',url('messages'));
        if ($op==='admin_mail') $destination=add_query_arg('template','administrator',url('messages'));
        if ($op==='leader_mail') $destination=add_query_arg('template','leaders',url('messages'));
        if (in_array($op,['start_sub','coverage_settings','invite_ministry','close_signup','digest_frequency','gap_settings'],true)) $destination=add_query_arg('template','outreach',url('messages'));
        if ($op==='availability_campaign') $destination=availability_campaign_url();
        if ($op==='save_message') $destination=add_query_arg('template',field('template'),$destination);
        if ($op==='restore_version') $destination=plan_url(absint(field('version_plan')));
        elseif ($op==='create_plan') $destination=plan_url($state['next']-1);
        elseif (!in_array($op,['ungroup','delete_schedule'],true) && isset($_POST['plan'])) $destination=plan_url(absint($_POST['plan']));
        if (!empty($_POST['focus_date']) && $op!=='ungroup') $destination=add_query_arg('focus_date',field('focus_date'),$destination);
        $destination=add_query_arg(['from'=>$from,'to'=>$to,'notice'=>rawurlencode($message)],$destination);
        if (isset($_POST['_parish_json'])) wp_send_json_success(['redirect'=>$destination,'message'=>$message]);
        wp_safe_redirect($destination);
        exit;
    } catch (\InvalidArgumentException $ex) {
        if (isset($_POST['_parish_json'])) wp_send_json_error($ex->getMessage(),422);
        wp_die(esc_html($ex->getMessage()),'Scheduler',['back_link'=>true]);
    }
});

function persist(&$state,$raw,$trackVersions=true) {
    global $wpdb;
    refresh_family_access($state);
    if ($trackVersions) capture_versions($state,maybe_unserialize($raw));
    $new = serialize($state);
    if ($new === $raw) return;
    $ok = $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",$new,OPTION,$raw));
    require_valid($ok === 1, 'Save failed or roster changed. Reload and try again.');
    wp_cache_delete(OPTION,'options');
}
