<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function wizard_hidden($input,$step) {
    if ($step!==1) {
        hidden('schedule_name',$input['name']);
        hidden('starts',$input['from']);
        hidden('ends',$input['to']);
    }
    if ($step!==2) foreach ($input['roles'] as $id) hidden('ministries[]',$id);
    if ($step!==3) foreach ($input['services'] as $id) hidden('templates[]',$id);
    if ($step!==4) {
        hidden('annual_mode',$input['annual_mode']??'signup');
        foreach ($input['annual'] as $token) hidden('annual[]',$token);
        foreach ($input['skip'] as $token) hidden('skip[]',$token);
    }
}

function wizard_choices($input,$state,&$days=null) {
    $choices=[];
    $range=dates($input['from'],$input['to']);
    foreach ($state['services'] as $id=>$s) {
        $count=$positions=0;
        $years=annual_years($s,$input['from'],$input['to']);
        $specific=[];
        foreach ($range as $date) {
            if ($years) {
                $occurrence=$years[$date->format('Y')]??null;
                if (!$occurrence || $occurrence['once']!==$date->format('Y-m-d')) continue;
                $s=$occurrence+$s;
            } elseif (!matches_recurrence($s,$date)) continue;
            $season=in_array((int)$date->format('n'),$s['months']??[],true);
            $needs=$season?($s['alt_needs']??$s['needs']):$s['needs'];
            $number=array_sum(array_intersect_key($needs,array_flip($input['roles'])));
            if ($number) {
                if (is_array($days)) {
                    $ymd=$date->format('Y-m-d');
                    $label=$s['name'].' · '.clock_time($season?$s['alt_start']:$s['start']);
                    $days[$ymd][$years?'annual':'weekly'][$id.'@'.$ymd]=['service'=>$id,'label'=>$label];
                }
                if ($years) $specific[]=$s['once'].' '.clock_time($s['start']);
                $count++;
                $positions+=$number;
            }
        }
        $label=$specific?$s['name'].' · '.implode(', ',$specific):service_label($s);
        if ($count) $choices[$id]=$label.' · '.$count.' '.($count===1?'date':'dates').' · '.$positions.' '.($positions===1?'position':'positions');
    }
    return $choices;
}

function annual_step($days,$input) {
    $found=false;
    ksort($days);
    foreach ($days as $date=>$day) {
        if (empty($day['annual'])) continue;
        $found=true;
        $weekly=array_filter($day['weekly']??[],fn($item)=>in_array($item['service'],$input['services'],true));
        $heading=day($date)->format('D, M j, Y');
        echo '<div class="annual-day"><div class="annual-date"><b>'.esc_html($heading).'</b>';
        if ($weekly) {
            echo '<label class="weekly-switch" hidden>Regular services <input type="checkbox" role="switch" aria-label="'.esc_attr('Regular services on '.$heading).'" checked></label>';
        }
        echo '</div><div class="annual-items">';
        foreach ($day['annual'] as $token=>$item) {
            echo '<label><input type="checkbox" name="annual[]" value="'.esc_attr($token).'" '.checked(in_array($token,$input['annual'],true),true,false).'> Include '.esc_html($item['label']).'</label>';
        }
        echo '</div>';
        if ($weekly) {
            echo '<div class="weekly-exceptions"><small>Regular times on this date</small>';
            foreach ($weekly as $token=>$item) {
                echo '<label><input type="checkbox" name="skip[]" value="'.esc_attr($token).'" '.checked(in_array($token,$input['skip'],true),true,false).'> Skip '.esc_html($item['label']).'</label>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
    if ($found) annual_mode_field($input['annual_mode']??'signup');
    else echo '<p class="feedback">No annual services match this period and these ministries. Continue to review the weekly dates.</p>';
}

function annual_mode_field($mode) {
    echo '<label>Staffing for included annual services ';
    dropdown('annual_mode',['signup'=>'Volunteer signup after publication','schedule'=>'Regular scheduling'],$mode);
    echo '</label><p>Volunteer signup leaves unfilled positions open for eligible ministers. Auto-fill and recurring pre-assignments skip these services. Existing assignments stay in place.</p>';
}

function plan_wizard($state,$from,$to) {
    $back=url('schedule');
    $target=add_query_arg('wizard',1,$back);
    $copy=$state['plans'][absint($_GET['copy']??0)]??[];
    $campaign=$state['availability_campaigns'][sanitize_key($_GET['ac']??'')]??null;
    if ($campaign && $campaign['status']!=='draft') {
        $copy=['name'=>$campaign['name'],'roles'=>array_intersect($campaign['roles'],array_keys($state['roles']))];
        $from=$campaign['from'];
        $to=$campaign['to'];
    }
    $input=['name'=>$copy['name']??'','from'=>$from,'to'=>$to,'roles'=>$copy['roles']??[],'services'=>$copy['services']??[],'annual'=>[],'skip'=>[]];
    $days=[];
    $step=1;
    $error='';
    $choices=[];
    if (isset($_POST['wizard_step'])) {
        check_admin_referer(management_nonce('parish_wizard'));
        $input=plan_input($state);
        $next=min(5,max(1,absint($_POST['wizard_step'])));
        try {
            if ($next>1) {
                require_valid($input['name']!=='','Enter a schedule name.');
                dates($input['from'],$input['to']);
                $step=2;
            }
            if ($next>2) {
                require_valid($input['roles'],'Choose at least one ministry.');
                $all=wizard_choices($input,$state,$days);
                require_valid($all,'No matching services. Check your dates and the staffing counts in Services.');
                $choices=array_filter($all,fn($id)=>empty($state['services'][$id]['once']),ARRAY_FILTER_USE_KEY);
                $input['services']=array_values(array_intersect($input['services'],array_keys($choices)));
                $step=3;
            }
            if ($next>=4) {
                require_valid($input['services'] || count($choices)<count($all),'Choose at least one recurring service.');
                $step=4;
            }
            if ($next===5) {
                $preview=$state;
                $result=build_plan($preview,$input);
                $step=5;
            }
        } catch (\InvalidArgumentException $ex) {
            $error=$ex->getMessage();
        }
    }
    echo '<section class="wizard"><div class="wizard-heading"><h2>Create schedule</h2><a href="'.esc_url($back).'">Cancel</a></div>';
    if (!$state['services']) {
        echo '<div class="wizard-body"><p>First add a service with its time and the ministries it needs.</p><a class="button button-primary" href="'.esc_url(url('services')).'">Add a service</a></div></section>';
        return;
    }
    echo '<ol aria-label="Schedule progress">';
    foreach ([1=>'Period',2=>'Ministries',3=>'Recurring',4=>'Annual',5=>'Review'] as $n=>$label) {
        echo '<li '.($step===$n?'aria-current="step"':($step>$n?'class="passed"':'')).'><span>'.($step>$n?'✓':$n).'</span>'.$label.'</li>';
    }
    echo '</ol>';
    echo '<form id="wizard-nav" method="post" action="'.esc_url($target).'">';
    wp_nonce_field(management_nonce('parish_wizard'));
    wizard_hidden($input,$step);
    if ($step===5) {
        echo '</form>';
        ac_review($state,$input);
        form('create_plan');
        wizard_hidden($input,5);
    }
    $titles=[1=>'Set the schedule period',2=>'Which ministries should be included?',3=>'Which recurring services should be scheduled?',4=>'Confirm annual services',5=>'Review your schedule'];
    $tips=[1=>'Choose a name and the first and last dates. Both dates are included.',
        2=>'Select all ministries that will share this schedule.',
        3=>'Seasonal hours and staffing apply automatically. For annual services only, leave these unchecked.',
        4=>'Select celebrations, then switch off regular services for that date or skip individual times.',
        5=>'Check the dates and staffing before creating your draft. You can publish it later.'];
    echo '<div class="wizard-body"><div class="wizard-context">Step '.$step.' of 5';
    if ($step>1) echo ' · '.esc_html($input['name'].' · '.period_text($input));
    echo '</div><h3>'.esc_html($titles[$step]).'</h3><p class="wizard-tip">'.esc_html($tips[$step]).'</p>';
    if ($error) echo '<p role="alert" class="vacant">'.esc_html($error).'</p>';
    if ($step===1) {
        input('Schedule name','schedule_name',$input['name'],'text',true);
        echo '<div class="line">';
        input('First date','starts',$input['from'],'date',true);
        input('Last date','ends',$input['to'],'date',true);
        echo '</div><p>Schedules can overlap and span up to 366 days.</p>';
    } else {
        if ($step===2) {
            checks('Ministries','ministries',$state['roles'],$input['roles']);
        } elseif ($step===3) {
            if ($choices) checks('Recurring services','templates',$choices,$input['services']);
            else echo '<p>No recurring services match. Continue to annual services.</p>';
        } elseif ($step===4) {
            annual_step($days,$input);
        } else {
            $count=count($result['keys']);
            echo '<div class="wizard-summary"><b>'.$count.($count===1?' service':' services').' · '.$result['total'].($result['total']===1?' position':' positions').'</b>';
            echo '<p>'.esc_html(implode(' · ',array_intersect_key($state['roles'],array_flip($input['roles'])))).'</p></div>';
            $rules=$result['rules'];
            if ($input['annual'] && $input['annual_mode']==='signup') echo '<p>Annual openings will be available for volunteer signup once you publish.</p>';
            if ($rules['applied']) {
                echo '<details><summary>Recurring pre-assignments · '.count($rules['applied']).'</summary>';
                foreach ($rules['applied'] as $entry) echo '<p>'.esc_html($entry).'</p>';
                echo '</details>';
            }
            if ($rules['skipped']) {
                echo '<details open class="omitted"><summary>Skipped pre-assignments · '.count($rules['skipped']).'</summary>';
                foreach ($rules['skipped'] as $entry) echo '<p>'.esc_html($entry).'</p>';
                echo '</details>';
            }
            foreach ($input['annual'] as $token) {
                [, $date]=explode('@',$token);
                echo '<p class="feedback">Included · '.esc_html($days[$date]['annual'][$token]['label'].' · '.$date).'</p>';
            }
            foreach ($result['skipped'] as $label) echo '<p class="omitted">Skipped · '.esc_html($label).'</p>';
            if ($result['carried']) echo '<p class="feedback">'.$result['carried'].($result['carried']===1?' matching position':' matching positions').' will move from existing drafts. Saved assignments will be kept.</p>';
            echo '<details><summary>Review service dates and staffing</summary>';
            foreach ($result['keys'] as $key) {
                $event=$preview['events'][$key];
                $needs=[];
                foreach (array_count_values(array_column($event['slots'],'role')) as $role=>$n) $needs[]=$n.' × '.$state['roles'][$role];
                echo '<article><b>'.esc_html(event_title($state,$event)).'</b><div>'.esc_html(implode(' · ',$needs)).'</div></article>';
            }
            echo '</details><label class="auto-choice"><input type="checkbox" name="auto_fill"> Automatically fill available positions now</label>';
        }
    }
    echo '</div><div class="wizard-footer">';
    if ($step>1) echo '<button class="button" form="wizard-nav" name="wizard_step" value="'.($step-1).'" formnovalidate>← Back</button>';
    else echo '<span></span>';
    if ($step===5) echo '<button type="submit" class="button button-primary">Create draft schedule</button>';
    else echo '<button class="button button-primary" name="wizard_step" value="'.($step+1).'">'.($step===4?'Review schedule':'Continue').' →</button>';
    echo '</div></form></section>';
}
