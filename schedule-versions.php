<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Store scheduling fields only. Never resurrect attendance, substitute requests,
// invitation state, reminders or the baseline used for publication emails.
function version_event($event) {
    $copy=array_intersect_key($event,array_flip(['date','service','start','end','annual','signup','annual_default']));
    $copy['slots']=[];
    foreach ($event['slots'] as $slot) {
        $copy['slots'][]=array_intersect_key($slot,array_flip(['role','who','manual','recurring','rotation_open']));
    }
    return $copy;
}

function version_events($state,$id) {
    $events=[];
    foreach ($state['events'] as $key=>$event) {
        if (($event['plan']??0)===$id) $events[$key]=version_event($event);
    }
    ksort($events);
    return $events;
}

function version_actor($state) {
    if (current_user_can('manage_options')) return wp_get_current_user()->display_name;
    $profiles=$GLOBALS['serviam_account']['people']??[];
    if (count($profiles)===1) return $state['people'][reset($profiles)]['name']??'Portal user';
    return wp_doing_cron()?'Scheduled task':'Parish portal';
}

// Called before the existing compare-and-swap, so a failed save cannot leave
// a phantom revision. Reverse deltas store only the dates changed at each save.
function capture_versions(&$state,$before) {
    // The ID counter only moves backwards when a different roster replaces this one.
    if (($state['next']??0)<($before['next']??0)) return;
    if (empty($before['plans']) || ($state['events']===$before['events'] && ($state['plans']??[])===$before['plans'])) return;
    $changes=[];
    foreach ($before['events']+$state['events'] as $key=>$_) {
        $old=$before['events'][$key]??null;
        $new=$state['events'][$key]??null;
        if ($old===$new) continue;
        foreach (array_unique([$old['plan']??0,$new['plan']??0]) as $id) {
            if (!$id || !isset($before['plans'][$id])) continue;
            $was=($old['plan']??0)===$id?version_event($old):null;
            $next=($new['plan']??0)===$id?version_event($new):null;
            if ($was!==$next) $changes[$id][$key]=$was;
        }
    }
    foreach ($before['plans'] as $id=>$plan) {
        if ($id>=($state['next']??0)) continue;
        if (!isset($changes[$id]) && $plan===($state['plans'][$id]??null)) continue;
        $delta=$changes[$id]??[];
        $action=match(field('op',false)) {
            'assign','staff'=>'Assignment edit','apply_rules'=>'Pre-assignments','fill'=>'Automatic scheduling',
            'emergency_cancel'=>'Emergency cancellation',
            'clear','clear_service'=>'Clear positions','cancel'=>'Service removed','annual_mode'=>'Annual service settings',
            'signup'=>'Volunteer sign-up','exchange','cover'=>'Substitute or swap','restore_version'=>'Version restore',
            'delete_schedule'=>'Schedule deletion','ungroup'=>'Ungroup schedule',default=>'Schedule update'
        };
        $entry=['time'=>time(),'actor'=>version_actor($before),'action'=>$action,'plan'=>$plan,'delta'=>$delta,'removed'=>!isset($state['plans'][$id])];
        $state['schedule_versions'][$id]=array_slice([wp_generate_uuid4()=>$entry]+($before['schedule_versions'][$id]??[]),0,25,true);
    }
}

function version_target($state,$id,$token) {
    $events=version_events($state,$id);
    foreach ($state['schedule_versions'][$id]??[] as $key=>$entry) {
        if (!empty($entry['removed'])) $events=[];
        foreach ($entry['delta'] as $date=>$event) {
            if ($event===null) unset($events[$date]);
            else $events[$date]=$event;
        }
        if ($key===$token) {
            ksort($events);
            return $events;
        }
    }
    throw new \InvalidArgumentException('That version is no longer available.');
}

function version_description($state,$e) {
    if (!$e) return 'No service';
    $lines=[];
    foreach ($e['slots'] as $slot) {
        $name=$slot['who']?($state['people'][$slot['who']]['name']??'Missing minister'):'Open';
        $lines[]=($state['roles'][$slot['role']]??'Missing ministry').' · '.$name.(!empty($slot['recurring'])?' (recurring)':(!empty($slot['manual'])?' (manual)':'')).(!empty($slot['rotation_open'])?' (rotation)':'');
    }
    if (!empty($e['signup'])) $lines[]='Volunteer sign-up';
    return $e['date'].' · '.$e['start'].' – '.$e['end']."\n".implode("\n",$lines);
}

function preview_version($state,$id,$token) {
    $entry=$state['schedule_versions'][$id][$token]??null;
    require_valid($id && $entry,'Choose a saved schedule version.');
    $current=version_events($state,$id);
    $target=version_target($state,$id,$token);
    $candidate=$state;
    if (!isset($candidate['plans'][$id])) $candidate['plans'][$id]=$entry['plan'];
    $rows=$errors=$warnings=$changed=[];
    $keys=array_keys($current+$target);
    sort($keys,SORT_STRING);
    foreach ($keys as $key) {
        $old=$current[$key]??null;
        $new=$target[$key]??null;
        if ($old===$new) continue;
        $event=$new??$old;
        $existing=$state['events'][$key]??null;
        $label=$event['date'].' · '.$event['start'].' · '.($state['services'][$event['service']]['name']??'Missing service');
        $status='Draft';
        if (($old && !upcoming($old)) || ($new && !upcoming($new)) || ($existing && schedule_has_attendance($existing))) {
            $status='Protected · unchanged';
        } elseif ($existing && ($existing['plan']??0)!==$id) {
            $errors[]=$label.' belongs to another schedule or ungrouped dates.';
            $status='Blocked';
        } elseif (!empty($existing['live'])) {
            $errors[]='Reopen the schedule before restoring published dates.';
            $status='Published';
        } elseif (!$new && isset($existing['last_public'])) {
            $errors[]=$label.' has a previous publication. Remove it through the schedule editor.';
            $status='Blocked';
        } else {
            $changed[]=$key;
            if (!$new) unset($candidate['events'][$key]);
            else {
                $restored=$new+['plan'=>$id,'live'=>false];
                if (isset($existing['last_public'])) $restored['last_public']=$existing['last_public'];
                if (isset($existing['invites'])) $restored['invites']=array_intersect_key($existing['invites'],array_flip(array_column($new['slots'],'role')));
                foreach ($restored['slots'] as $i=>$slot) {
                    if ($slot===($old['slots'][$i]??null)) $restored['slots'][$i]=$existing['slots'][$i];
                }
                $candidate['events'][$key]=$restored;
            }
        }
        $rows[]=[$label,version_description($state,$old),version_description($state,$new),$status];
    }
    if (!$changed) $errors[]='There are no eligible changes to restore.';
    if (!$errors) {
        ksort($candidate['events']);
        $reviewEvents=array_intersect_key($candidate['events'],array_flip($changed));
        foreach ($reviewEvents as $key=>$e) {
            foreach ($candidate['events'] as $otherKey=>$other) {
                if ($key===$otherKey || $other['service']!==$e['service'] || $other['date']!==$e['date']) continue;
                if (array_intersect(array_column($other['slots'],'role'),array_column($e['slots'],'role'))) $errors[]='Overlapping schedule on '.$e['date'].'.';
            }
        }
        try {
            validate_backup($candidate);
            $review=schedule_review($candidate,$reviewEvents);
            $errors=array_merge($errors,$review['groups']['Blocking conflicts']??[]);
            $warnings=$review['groups']['Availability and draft overlaps']??[];
        } catch (\InvalidArgumentException $ex) {
            $errors[]='This version contains missing or invalid records. Check services, ministries and ministers before restoring.';
        }
    }
    return compact('candidate','rows','errors','warnings','changed');
}

function version_nonce_action($state,$id,$token,$review) {
    return 'sv_restore_'.hash('sha256',serialize([$id,$token,$review['rows'],$review['warnings'],$review['changed'],$state['schedule_versions'][$id][$token]]));
}

function restore_version(&$state) {
    require_valid(isset(management_tabs($state,true)['schedule']),'Schedule editing access is required.');
    $id=absint(field('version_plan'));
    $token=field('version_id');
    $review=preview_version($state,$id,$token);
    require_valid(!$review['errors'] && field('version_confirm',false)==='yes' &&
        wp_verify_nonce(field('version_nonce',false),management_nonce(version_nonce_action($state,$id,$token,$review))),
        'Review the latest changes and confirm before restoring.');
    $state=$review['candidate'];
    return 'Restored '.count($review['changed']).' draft service dates. Review before publishing. No emails sent.';
}

function versions_url($id) {
    return add_query_arg('versions',$id,url('schedule'));
}

function versions_screen($state,$id) {
    require_valid(isset(management_tabs($state,true)['schedule']));
    $history=$state['schedule_versions'][$id]??[];
    $latest=reset($history);
    $title=$state['plans'][$id]['name']??$latest['plan']['name']??'Schedule';
    echo '<section><div class="line"><a class="button" href="'.esc_url(url('schedule')).'">All schedules</a>';
    if (isset($state['plans'][$id])) echo '<a class="button" href="'.esc_url(plan_url($id)).'">Open schedule</a>';
    echo '</div><h2>Version history · '.esc_html($title).'</h2>';
    $token=sanitize_key($_GET['compare']??'');
    if ($token && isset($history[$token])) {
        $review=preview_version($state,$id,$token);
        $version=$history[$token];
        echo '<h3>Before '.esc_html($version['action'].' · '.wp_date('M j, Y g:i:s a',$version['time'])).'</h3>';
        echo '<p>Only upcoming draft services can change. Past services and dates with attendance stay as they are. This restores assignments and staffing, without restoring substitute requests or sending email.</p>';
        echo '<div style="overflow:auto;max-height:480px"><table class="widefat striped"><thead><tr><th>Service</th><th>Current</th><th>Selected version</th><th>Result</th></tr></thead><tbody>';
        foreach ($review['rows'] as $row) {
            echo '<tr>';
            foreach ($row as $text) echo '<td>'.nl2br(esc_html($text)).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        foreach (array_unique($review['errors']) as $error) echo '<p class="vacant" role="alert">'.esc_html($error).'</p>';
        foreach ($review['warnings'] as $warning) echo '<p>'.esc_html($warning).'</p>';
        if (!$review['errors']) {
            form('restore_version','Restore the previewed draft changes? No emails will be sent.');
            hidden('version_plan',$id);
            hidden('version_id',$token);
            hidden('version_nonce',wp_create_nonce(management_nonce(version_nonce_action($state,$id,$token,$review))));
            echo '<label><input type="checkbox" required name="version_confirm" value="yes"> I reviewed the changes to '.count($review['changed']).' service dates.</label>';
            finish('Restore as draft',true);
        }
        echo '<p><a href="'.esc_url(versions_url($id)).'">Cancel and return to history</a></p>';
    } else {
        echo '<p>Preview the schedule as it was before a change. Serviam keeps the last 25 scheduling changes. Times use '.esc_html(wp_timezone_string()).'.</p>';
        if (!$history) echo '<p>No saved versions yet. Your next assignment or staffing change will save the current schedule here.</p>';
        foreach ($history as $key=>$entry) {
            echo '<p class="line"><strong>'.esc_html(wp_date('M j, Y g:i:s a',$entry['time'])).'</strong> '.esc_html($entry['action'].' · '.$entry['actor'].' · '.count($entry['delta']).' service dates').' <a class="button" href="'.esc_url(add_query_arg('compare',$key,versions_url($id))).'">Preview previous version</a></p>';
        }
        if ($token) echo '<p>This version is no longer available.</p>';
    }
    echo '</section>';
}

function validate_versions($state,$check) {
    $check(is_array($state['schedule_versions']??[]));
    foreach ($state['schedule_versions']??[] as $id=>$entries) {
        $check(is_int($id) && $id>0 && $id<$state['next'] && is_array($entries) && count($entries)<=25);
        foreach ($entries as $key=>$row) {
            $check(is_string($key) && wp_is_uuid($key) && is_int($row['time']??null) && is_string($row['action']??null) && is_string($row['actor']??null));
            $plan=$row['plan']??[];
            $check(is_array($row['delta']??null) && is_string($plan['name']??null) && is_array($plan['roles']??null) && is_array($plan['services']??null));
            foreach (array_merge($plan['roles'],$plan['services']) as $ref) $check(is_int($ref));
            $check(is_string($plan['from']??null) && is_string($plan['to']??null));
            dates($plan['from'],$plan['to']);
            foreach ($row['delta'] as $dateKey=>$event) {
                $check(is_string($dateKey) && preg_match('/^[a-zA-Z0-9_:.\\-]+$/D',$dateKey));
                if ($event===null) continue;
                $check(is_array($event['slots']??null) && is_int($event['service']??null) && is_string($event['date']??null));
                $check(is_string($event['start']??null) && is_string($event['end']??null));
                foreach ($event['slots'] as $slot) $check(is_int($slot['role']??null) && is_int($slot['who']??null) && is_bool($slot['manual']??null));
                $check($event===version_event($event));
            }
        }
    }
}
