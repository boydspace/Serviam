<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Compare only the assignments this person reviewed. A past date dropping
// off the calendar, or changes to other ministers, should not require another review.
function ack_item($state,$event,$role) {
    $service=$state['services'][$event['service']]['name']??'Service';
    $ministry=$state['roles'][$role]??'Ministry';
    return $event['date'].' '.$event['start'].' '.$role.' '.hash('sha256',serialize([$event['service'],$service,$event['end'],$role,$ministry]));
}
function ack_groups($state,$profiles=null,$scope=null,$only=null) {
    $groups=[];
    $now=current_time('Y-m-d H:i');
    foreach ($state['events'] as $event) {
        $plan=$event['plan']??0;
        $start=$event['date'].' '.$event['start'];
        if (!$event['live'] || $start<=$now || ($only!==null && $plan!==$only)) continue;
        foreach ($event['slots'] as $slot) {
            $id=$slot['who']??0;
            $role=$slot['role'];
            if (!$id || empty($state['people'][$id]['active']) || ($profiles!==null && !isset($profiles[$id]))) continue;
            if ($scope!==null && !isset($scope[$role])) continue;
            $service=$state['services'][$event['service']]['name']??'Service';
            $ministry=$state['roles'][$role]??'Ministry';
            $groups[$plan][$id]['items'][]=ack_item($state,$event,$role);
            $groups[$plan][$id]['lines'][]=$start.'|'.day($event['date'])->format('D, M j, Y').' · '.clock_time($event['start']).' – '.clock_time($event['end']).' · '.$service.' · '.$ministry;
        }
    }
    foreach ($groups as $plan=>$people) foreach ($people as $id=>$group) {
        sort($group['items'],SORT_STRING);
        sort($group['lines'],SORT_STRING);
        $record=$state['acknowledgments'][$plan][$id]??[];
        $prior=[];
        foreach ($record['items']??[] as $item) {
            if (substr($item,0,16)<=$now) continue;
            if ($scope!==null && !isset($scope[explode(' ',$item)[2]])) continue;
            $prior[]=$item;
        }
        $group['at']=$prior===$group['items']?$record['at']:0;
        $group['changed']=!$group['at'] && (bool)$prior;
        $group['partial']=!$group['at'] && !empty($record['partial']) && !array_diff($prior,$group['items']) ? count($prior) : 0;
        $group['version']=hash('sha256',serialize([$plan,$id,$group['items']]));
        $groups[$plan][$id]=$group;
    }
    return $groups;
}

function ack_title($state,$plan) {
    return $state['plans'][$plan]['name']??'Other published services';
}

function acknowledge_schedule(&$state,$id) {
    require_valid(owned($state['people'][$id]??null,$id),'This profile is not linked to your account.');
    $plan=field('ack_plan');
    require_valid(ctype_digit($plan));
    record_schedule_review($state,$id,(int)$plan,field('ack_version'));
}

// Each caller checks access to the profile before applying the reviewed snapshot.
function record_schedule_review(&$state,$id,$plan,$version) {
    $group=ack_groups($state,[$id=>true],null,$plan)[$plan][$id]??null;
    require_valid($group && hash_equals($group['version'],$version),'Your assignments changed. Refresh your schedule and review the latest dates.');
    if ($group['at']) return $group['at'];
    $at=time();
    $state['acknowledgments'][$plan][$id]=['items'=>$group['items'],'at'=>$at];
    return $at;
}

function ack_portal($state,$profiles,$preview,$home=false) {
    foreach (ack_groups($state,$profiles) as $plan=>$people) foreach ($people as $id=>$group) {
        $title=esc_html($profiles[$id].' · '.ack_title($state,$plan));
        if ($home) {
            if (!$group['at']) echo '<p class="uk-alert-primary uk-padding-small"><a href="'.sv_link(['sv_page'=>'assignments','sv_person'=>$id]).'#ack-'.$plan.'-'.$id.'">Review and acknowledge</a> · '.$title.'</p>';
            continue;
        }
        $status=$group['at']?'Acknowledged · '.wp_date('M j, Y g:i a',$group['at']):($group['changed']?'Assignments changed · Review again':'Review needed');
        if ($group['partial']) $status=$group['partial'].' of '.count($group['items']).' confirmed';
        echo '<details class="uk-card uk-card-default uk-card-body uk-margin" id="ack-'.(int)$plan.'-'.(int)$id.'"><summary><strong>'.$title.'</strong> · '.esc_html($status).'</summary>';
        echo '<p>All upcoming assignments in this schedule, across all months</p><ul>';
        foreach ($group['lines'] as $line) echo '<li>'.esc_html(substr($line,17)).'</li>';
        echo '</ul>';
        if (!$group['at']) {
            echo '<p>Acknowledging means you have reviewed these assignments. If you need coverage, request a substitute separately.</p>';
            if (!$preview) {
                portal_form('ack_schedule',$id);
                hidden('ack_plan',$plan);
                hidden('ack_version',$group['version']);
                finish('I have reviewed these assignments',true);
            }
        }
        echo '</details>';
    }
}

function ack_report($state,$scope=null,$only=null) {
    $groups=ack_groups($state,null,$scope,$only);
    if (!$groups) return;
    $canEmail=$scope===null && can_resend_gap($state) && !communications_paused();
    echo '<section id="sv-acknowledgments"><h3>Schedule acknowledgments</h3><p>Upcoming published assignments'.($scope!==null?' in your ministries':'').' · Acknowledgment records review only.</p>';
    foreach ($groups as $plan=>$people) {
        $confirmed=array_filter($people,fn($group)=>$group['at']);
        $pending=array_diff_key($people,$confirmed);
        echo '<details><summary><strong>'.esc_html(ack_title($state,$plan)).'</strong> · '.count($confirmed).' of '.count($people).' acknowledged · '.count($pending).' pending</summary>';
        echo '<div style="overflow:auto;max-height:420px"><table class="widefat striped"><thead><tr><th>Minister</th><th>Assignments</th><th>Status</th><th>Follow-up</th></tr></thead><tbody>';
        foreach ($pending+$confirmed as $id=>$group) {
            $p=$state['people'][$id];
            $status=$group['at']?'Acknowledged · '.wp_date('M j, Y g:i a',$group['at']):($group['changed']?'Changed · Review again':'Pending');
            if ($group['partial']) $status=$group['partial'].' of '.count($group['items']).' confirmed';
            echo '<tr><td>'.esc_html($p['name']).'</td><td>'.count($group['items']).'</td><td>'.esc_html($status).'</td><td>';
            if (!$group['at'] && $canEmail) {
                if (!is_email($p['email']??'')) echo 'Missing email';
                else {
                    form('ack_reminder','Email a schedule review reminder to '.$p['name'].'?', 'messages');
                    hidden('ack_plan',$plan);
                    hidden('person',$id);
                    hidden('ack_version',$group['version']);
                    finish('Send reminder');
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
    echo '</section>';
}

function ack_reminder($state) {
    require_valid(can_resend_gap($state) && !transmission_paused(),'Check messaging permissions and the communication switch.');
    $plan=absint(field('ack_plan'));
    $id=absint(field('person'));
    $group=ack_groups($state,[$id=>true],null,$plan)[$plan][$id]??null;
    require_valid($group && !$group['at'] && hash_equals($group['version'],field('ack_version')),'This review request has changed. Refresh the dashboard.');
    $p=$state['people'][$id];
    require_valid(is_email($p['email']??''),'No valid email address.');
    [$subject,$body]=render_message($state,'ack_reminder',['name'=>$p['name'],'first_name'=>($p['first_name']??'')?:$p['name'],
        'schedule'=>ack_title($state,$plan),'portal'=>add_query_arg(['sv_page'=>'assignments','sv_person'=>$id],volunteer_url()).'#ack-'.$plan.'-'.$id]);
    return send_email('ack_reminder',$p['email'],$subject,$body)?'Reminder accepted by WordPress.':'Reminder failed. Check the delivery log.';
}
