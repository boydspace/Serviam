<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function mobile_schedule($request,$state,$profiles) {
    $query=$request->get_query_params();
    $view=$query['view']??'mine';
    $pid=filter_var($query['profile']??array_key_first($profiles),FILTER_VALIDATE_INT);
    if (!isset($profiles[$pid])) return mobile_error('profile',403,'Choose a linked profile.');
    $month=$query['month']??current_time('Y-m');
    if (!in_array($view,['mine','family','parish','openings'],true) || !is_string($month) ||
        !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)) return mobile_error('filter',400,'Choose a view and month.');
    [$busy]=workload($state);
    $now=current_time('Y-m-d H:i');
    $rows=[];
    foreach ($state['events'] as $key=>$event) {
        if (empty($event['live']) || !str_starts_with($event['date'],$month.'-')) continue;
        foreach ($event['slots'] as $i=>$s) {
            [$assigned,$name]=parish_position($state,$s);
            if ($view==='mine' && $assigned!==$pid) continue;
            if ($view==='family' && !isset($profiles[$assigned])) continue;
            $actor=$view==='family'?$assigned:$pid;
            $own=$actor===$s['who'];
            $requested=!empty($s['request']);
            $actions=[];
            $confirmed=false;
            if ($own) {
                $items=$state['acknowledgments'][$event['plan']??0][$actor]['items']??[];
                $confirmed=in_array(ack_item($state,$event,$s['role']),$items,true);
            }
            if (empty($s['arrival']) && $event['date'].' '.$event['start']>$now) {
                if ($own) {
                    $actions[]=$requested?'withdraw':'request';
                    if (!$requested && !$confirmed) $actions[]='confirm';
                } elseif (($s['who']?coverage_open($event,$s):signup_open($state,$event,$s)) &&
                    can_volunteer($state,$actor,$key,$i,$busy)) {
                    $actions[]=$s['who']?'cover':'signup';
                }
            }
            if ($view==='openings' && ($own || !$actions)) continue;
            $rows[]=[
                'event'=>(string)$key,'slot'=>$i,'profile'=>$actor,'date'=>$event['date'],
                'start'=>$event['start'],'end'=>$event['end'],'service'=>$state['services'][$event['service']]['name']??'Service',
                'ministry'=>$state['roles'][$s['role']]??'Ministry','assigned'=>$assigned?($profiles[$assigned]??$name):null,
                'mine'=>$own,'requested'=>$requested,'confirmed'=>$confirmed,'actions'=>$actions,
                'target'=>$own?mobile_target($event,$s['role']):($requested?mobile_target($event,$s['role'],$s['outreach']['token']??''):null),
                'stamp'=>$actions?reply_stamp($state,$actor,$key,$i):null
            ];
        }
    }
    usort($rows,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $result=['view'=>$view,'month'=>$month,'timezone'=>wp_timezone_string(),'positions'=>$rows];
    if (($query['reviews']??null)==='1') {
        $result['reviews']=[];
        foreach (ack_groups($state,[$pid=>true]) as $plan=>$people) {
            $group=$people[$pid];
            $result['reviews'][]=[
                'profile'=>$pid,'plan'=>(int)$plan,'title'=>ack_title($state,$plan),
                'version'=>$group['version'],'changed'=>$group['changed'],'partial'=>$group['partial'],
                'reviewed'=>$group['at']?wp_date('M j, Y g:i a',$group['at']):null,
                'lines'=>array_map(static fn($line)=>substr($line,17),$group['lines'])
            ];
        }
    }
    return $result;
}

function mobile_change($input,$state,$raw,$profiles) {
    $id=$input['profile']??null;
    if (!is_int($id) || !isset($profiles[$id])) return mobile_error('profile',403,'Choose a linked profile.');
    $key=$input['event']??null;
    $i=$input['slot']??null;
    $op=$input['action']??null;
    if ($op==='acknowledge') {
        $plan=$input['plan']??null;
        $version=$input['version']??null;
        if (!is_int($plan) || $plan<0 || !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D',$version))
            return mobile_error('input',400,'Choose a schedule to review.');
        $at=record_schedule_review($state,$id,$plan,$version);
        persist($state,$raw);
        return ['saved'=>true,'action'=>$op,'profile'=>$id,'plan'=>$plan,'at'=>$at];
    }
    if (!is_string($key) || !is_int($i) || !is_string($input['stamp']??null) ||
        !in_array($op,['signup','cover','request','withdraw','confirm'],true))
        return mobile_error('input',400,'Choose a position and action.');
    // Match the original PHP array key type when validating the displayed slot.
    $key=array_key_first([$key=>true]);
    $e=$state['events'][$key]??[];
    $s=$e['slots'][$i]??[];
    require_valid($s && !empty($e['live']) && upcoming($e) && empty($s['arrival']) &&
        hash_equals(reply_stamp($state,$id,$key,$i),$input['stamp']));
    $before=$state;
    if ($op==='confirm') {
        require_valid($s['who']===$id);
        reply_confirm($state,$id,$e,$s);
    } else {
        [$busy]=workload($state);
        change_position($state,$op,$id,$key,$i,$busy);
    }
    persist($state,$raw);
    if ($op!=='confirm') position_notifications($before,$state,$op,$key,$i);
    return ['saved'=>true,'action'=>$op];
}
