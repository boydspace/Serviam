<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function editor_day_url($date,$from,$to) {
    global $parish_context;
    return add_query_arg(['focus_date'=>$date,'from'=>$from,'to'=>$to],plan_url($parish_context['plan']));
}

add_action('wp_ajax_parish_editor_day',fn()=>editor_request(false));
add_action('wp_ajax_parish_editor_assign',fn()=>editor_request(true));
add_action('wp_ajax_nopriv_parish_editor_day',fn()=>editor_request(false));
add_action('wp_ajax_nopriv_parish_editor_assign',fn()=>editor_request(true));

function editor_request($saving) {
    global $parish_context;
    [$state,$raw]=read_state();
    if (!isset(management_tabs($state,true)['schedule'])) wp_send_json_error(null,403);
    check_ajax_referer(management_nonce());
    $revision=hash('sha256',$raw);
    if (!hash_equals($revision,field('revision',false))) wp_send_json_error('The schedule changed. Reload to see the latest assignments.',409);
    $plan=absint(field('plan',false));
    if ($plan && !isset($state['plans'][$plan])) wp_send_json_error(null,404);
    $from=$state['plans'][$plan]['from']??field('from',false);
    $to=$state['plans'][$plan]['to']??field('to',false);
    $focus=field('focus_date',false);
    try {
        dates($from,$to);
        day($focus);
    } catch (\InvalidArgumentException $ex) {
        wp_send_json_error(null,400);
    }
    $events=plan_events($state,$plan,$from,$to);
    if (!in_array($focus,array_column($events,'date'),true)) wp_send_json_error(null,404);
    if ($saving) {
        try {
            $key=field('event');
            $index=field('slot');
            $who=field('who');
            require_valid(ctype_digit($index) && ctype_digit($who) && isset($events[$key]['slots'][(int)$index]) && $events[$key]['date']===$focus);
            $before=$state;
            update_roster($state,'assign',$from,$to);
            persist($state,$raw);
            if (($_POST['sv_page']??'')==='manage') $GLOBALS['sv_schedule_front']=true;
            audit_change($before,$state,'assign');
            leader_activity($before,$state,'assign');
            $revision=hash('sha256',serialize($state));
            $events[$key]=$state['events'][$key];
            $open=$dayOpen=$total=0;
            foreach ($events as $event) {
                $total+=count($event['slots']);
                $remaining=count(array_filter($event['slots'],fn($slot)=>!$slot['who']));
                $open+=$remaining;
                if ($event['date']===$focus) $dayOpen+=$remaining;
            }
            $title=day($focus)->format('F j, Y').' · '.($dayOpen?"$dayOpen open":'Fully staffed');
            $name=$state['people'][(int)$who]['name']??'Open';
        } catch (\InvalidArgumentException $ex) {
            wp_send_json_error($ex->getMessage(),409);
        }
    }
    $parish_context=compact('plan','from','to','revision')+['tab'=>'schedule','action'=>'parish_roster','_wpnonce'=>wp_create_nonce(management_nonce())];
    if (($_POST['sv_page']??'')==='manage') {
        $GLOBALS['sv_schedule_front']=true;
        $parish_context['sv_page']='manage';
    }
    ob_start();
    render_editor($state,$events,$from,$to,$focus);
    $html=ob_get_clean();
    wp_send_json_success($saving?compact('html','revision','total','open','dayOpen','title','name'):$html);
}

function editor_calendar($days,$focus,$from,$to) {
    echo '<aside class="calendar-pane"><h3>Service dates</h3><div class="calendar-key"><span>Needs coverage</span><span>Filled</span></div><div class="months-scroll">';
    $month=day($from)->modify('first day of this month');
    $last=day($to);
    while ($month<=$last) {
        $active=$month->format('Y-m')===substr($focus,0,7);
        echo '<div class="month'.($active?' current-month':'').'"><h4>'.esc_html($month->format('F Y')).'</h4><div class="date-grid">';
        foreach (['Su','Mo','Tu','We','Th','Fr','Sa'] as $label) echo '<small>'.$label.'</small>';
        for ($i=0;$i<(int)$month->format('w');$i++) echo '<span></span>';
        for ($n=1;$n<=(int)$month->format('t');$n++) {
            $date=$month->format('Y-m-').sprintf('%02d',$n);
            if (!isset($days[$date])) {
                echo '<span>'.($date<$from || $date>$to?'':$n).'</span>';
                continue;
            }
            $open=$days[$date]['open'];
            $text=day($date)->format('F j, Y').' · '.($open?"$open open":'Fully staffed');
            echo '<a data-date="'.$date.'" href="'.esc_url(editor_day_url($date,$from,$to)).'" class="'.($open?'needs':'complete').'" '.($focus===$date?'aria-current="date"':'').' title="'.esc_attr($text).'" aria-label="'.esc_attr($text).'">'.$n.'</a>';
        }
        echo '</div></div>';
        $month=$month->modify('+1 month');
    }
    echo '</div>';
    editor_next_gap($days,$focus,$from,$to);
    echo '<div class="day-status" role="status"></div></aside>';
}

function editor_next_gap($days,$focus,$from,$to) {
    $gaps=array_keys(array_filter($days,fn($day)=>$day['open']>0));
    $other=array_values(array_diff($gaps,[$focus]));
    if ($other) {
        $next=$other[0];
        foreach ($other as $date) if ($date>$focus) { $next=$date; break; }
        echo '<a class="next-gap" href="'.esc_url(editor_day_url($next,$from,$to)).'">Next opening · '.esc_html(day($next)->format('M j')).' →</a>';
    }
}

function render_editor($state,$events,$from,$to,$requested=null) {
    global $parish_context;
    $days=$counts=$roles=[];
    foreach ($events as $key=>$event) {
        $date=$event['date'];
        $days[$date]??=['events'=>[],'open'=>0];
        $days[$date]['events'][$key]=$event;
        foreach ($event['slots'] as $slot) {
            $roles[$slot['role']]=$state['roles'][$slot['role']];
            $id=$slot['who'];
            if (!$id) $days[$date]['open']++;
            else $counts[$id]=($counts[$id]??0)+1;
        }
    }
    $dates=array_keys($days);
    $focus=$requested??sanitize_text_field(wp_unslash($_GET['focus_date']??''));
    if (!isset($days[$focus])) {
        $today=current_time('Y-m-d');
        $focus=$dates[0];
        foreach ($dates as $date) if ($date>=$today) { $focus=$date; break; }
    }
    $index=array_search($focus,$dates,true);
    [$busy]=workload($state);
    $people=[];
    foreach ($state['people'] as $id=>$person) {
        if (!$person['active'] || !array_intersect($person['roles'],array_keys($roles))) continue;
        $people[$id]=['name'=>$person['name'],'sortName'=>minister_sort_key($person),'count'=>$counts[$id]??0,'roles'=>array_values(array_intersect($person['roles'],array_keys($roles)))];
    }
    $pools=[];
    if ($requested===null) {
        echo '<div id="service-board" class="service-board" data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce(management_nonce())).'" data-revision="'.esc_attr($parish_context['revision']??'').'">';
        editor_calendar($days,$focus,$from,$to);
    } else editor_next_gap($days,$focus,$from,$to);
    echo '<div class="day-pane"><div class="day-switch"><div><small>'.esc_html(day($focus)->format('l')).'</small><h2>'.esc_html(day($focus)->format('F j, Y')).'</h2></div><div>';
    foreach ([-1=>'Previous',1=>'Next'] as $offset=>$label) {
        $target=$dates[$index+$offset]??null;
        if ($target) echo '<a class="button" aria-label="'.$label.' service day" href="'.esc_url(editor_day_url($target,$from,$to)).'">'.($offset<0?'←':'→').'</a>';
    }
    echo '</div></div>';
    $first=$vacancy=null;
    $number=0;
    $indices=array_flip(array_keys($events));
    $canRequest=management_allowed($state,'admin_request_sub');
    foreach ($days[$focus]['events'] as $key=>$event) {
        $service=$state['services'][$event['service']]['name'];
        $time=clock_time($event['start']);
        $live=$event['live'];
        echo '<div class="service-card" data-print-index="'.$indices[$key].'"><div class="service-time"><div><b>'.esc_html($service).'</b><span>'.esc_html($time.' – '.clock_time($event['end'])).'</span></div><small>'.($live?'Published':'Draft').(!empty($event['signup'])?' · Volunteer signup':'').'</small></div>';
        foreach ($event['slots'] as $i=>$slot) {
            $role=$slot['role'];
            $who=$slot['who'];
            $label=$roles[$role];
            $name=$who?$state['people'][$who]['name']:(!empty($slot['rotation_open'])?'Open for volunteers':'Open position');
            $mode=$live?'':(!empty($slot['recurring'])?'Recurring':($slot['manual']?'Pinned':($who?'Auto':'Choose')));
            echo '<div class="duty'.(!$who?' unfilled':'').'">';
            $locked=$live || !empty($slot['arrival']);
            $tag=$locked?'div':'button';
            echo '<'.$tag.' class="duty-row"';
            if (!$locked) {
                $first??=$number;
                if (!$who) $vacancy??=$number;
                $pool=$event['service'].'-'.$role;
                if (!isset($pools[$pool])) {
                    $pools[$pool]=[];
                    foreach ($people as $id=>$summary) {
                        $person=$state['people'][$id];
                        if (eligible_for_service($state,$person,$event,$role,$busy[$id][$focus]??[])) $pools[$pool][$id]=event_preference($person,$event,$role);
                    }
                }
                echo ' type="button" data-index="'.$number++.'" data-pool="'.esc_attr($pool).'" data-event="'.esc_attr($key).'" data-slot="'.$i.'" data-person="'.$who.'" data-context="'.esc_attr($time.' · '.$service).'" aria-pressed="false"';
            }
            echo '><span class="duty-label">'.esc_html($label).'</span><b>'.esc_html($name).'</b><small>'.$mode.'</small></'.$tag.'>';
            if (!empty($slot['arrival'])) {
                echo '<div class="arrival">';
                if (isset($slot['original'])) echo esc_html($slot['original']?'Filled in for '.$state['people'][$slot['original']]['name']:'Filled open position').' · ';
                echo 'Signed in '.esc_html(wp_date('g:i a',$slot['arrival']));
                form('undo_arrival','Remove this check-in and restore the original assignment?');
                hidden('event',$key);
                hidden('slot',$i);
                hidden('focus_date',$focus);
                finish('Undo sign-in');
                echo '</div>';
            }
            $requestedSub=!empty($slot['request']);
            if ($requestedSub) echo '<p>Substitute requested</p>';
            if ($canRequest && $live && $who && empty($slot['arrival']) && upcoming($event)) {
                echo '<div class="arrival">';
                $assignment=$name.' ('.$label.') at '.$service.' on '.$focus.' at '.$time;
                if ($requestedSub) form('admin_withdraw_sub','Withdraw the substitute request for '.$assignment.'? The minister will stay scheduled and follow-up emails will stop.');
                else form('admin_request_sub','Request a substitute for '.$assignment.'? Eligible ministers will be notified according to your email settings.');
                hidden('event',$key);
                hidden('slot',$i);
                hidden('person',$who);
                hidden('focus_date',$focus);
                finish($requestedSub?'Withdraw request':'Request a substitute');
                echo '<details class="sv-replace"><summary>Change minister</summary>';
                $choices=[];
                foreach ($people as $candidate=>$summary) {
                    if ($candidate!==$who && can_cover($state,$candidate,$key,$i,$busy)) $choices[$candidate]=$summary['name'];
                }
                if ($choices) {
                    sort_minister_options($choices,$state['people']);
                    form('admin_replace','Replace '.$assignment.'? This updates the published schedule immediately, closes any substitute request and notifies both ministers according to their preferences.');
                    hidden('event',$key);
                    hidden('slot',$i);
                    hidden('person',$who);
                    hidden('focus_date',$focus);
                    echo '<label>Replacement for '.esc_html($name).'<select name="replacement" required><option value="">Choose a minister</option>';
                    foreach ($choices as $candidate=>$display) echo '<option value="'.(int)$candidate.'">'.esc_html($display).'</option>';
                    echo '</select></label>';
                    finish('Save replacement',true);
                } else echo '<p>No eligible replacements are available for this service.</p>';
                echo '</details>';
                echo '</div>';
            }
            echo '</div>';
        }
        if ($live) {
            form('sign_in_sheet');
            hidden('event',$key);
            finish('Sign-in sheet (PDF)');
        }
        if (!$live) {
            form('cancel','Remove this service date and its assignments? Previously published ministers will receive release emails unless sending is paused.');
            hidden('event',$key);
            hidden('focus_date',$focus);
            finish('Remove date');
        } elseif (upcoming($event) && !schedule_has_attendance($event) && !isset($state['headcounts'][headcount_id($event)])) {
            echo '<details><summary>Emergency cancellation</summary>';
            form('emergency_cancel');
            hidden('event',$key);
            echo '<label>Reason shared with the parish<input name="cancel_reason" maxlength="240" required></label>';
            finish('Review cancellation');
            echo '</details>';
        }
        echo '</div>';
    }
    echo '</div><aside class="people-pane" id="minister-picker"><h3>Ministers</h3>';
    echo '<noscript>Enable JavaScript to choose ministers.</noscript><div class="chosen-role" aria-live="polite"></div>';
    echo '<input type="search" aria-label="Find a minister" placeholder="Search by name" autocomplete="off">';
    echo '<div class="picker-controls"><label>Sort by<select id="people-sort"><option value="name">Last name</option><option value="count">Fewest assignments</option><option value="rank">Preference</option></select></label></div>';
    if ($first!==null) {
        echo '<label class="eligible-check"><input type="checkbox" checked> Eligible only</label>';
        form('assign');
        hidden('event','');
        hidden('slot','');
        hidden('who','');
        hidden('focus_date',$focus);
        echo '<div class="selected-actions"></div></form>';
    } else {
        echo '<label>Ministry';
        dropdown('directory-role',[0=>'All ministries']+$roles);
        echo '</label>';
    }
    echo '<div class="picker-count" role="status"></div><div class="candidate-list"></div></aside>';
    $data=['people'=>$people,'pools'=>$pools,'selected'=>$vacancy??$first];
    echo '<script type="application/json" id="editor-data">'.wp_json_encode($data,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
    if ($requested!==null) return;
    echo '</div>';
    echo '<div class="full-print">';
    foreach ($events as $event) {
        echo '<section><h2>'.esc_html(event_title($state,$event)).' · '.($event['live']?'Published':'Draft').'</h2>';
        foreach ($event['slots'] as $slot) echo '<p>'.esc_html($roles[$slot['role']]).' — <span>'.esc_html($state['people'][$slot['who']]['name']??'Open').'</span></p>';
        echo '</section>';
    }
    echo '</div>';
}
