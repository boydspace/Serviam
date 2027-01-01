<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function mobile_roster($state,$account,$profiles,$input) {
    $id=$input['profile']??null;
    $denied=mobile_error('roster',403,'Select your own minister profile to access this ministry.');
    if (!is_int($id) || !isset($profiles[$id]) || !empty($account['preview']) ||
        !in_array($id,$account['holders']??$account['people']??[],true)) return $denied;
    $memberships=roster_memberships($state,$account);
    $groups=[];
    foreach ($memberships as $key=>$owners) {
        if (in_array($id,$owners,true)) $groups[]=['id'=>$key,'name'=>$state['roles'][$key]];
    }
    $op=$input['op']??null;
    $invalid=mobile_error('input',400,'Check your ministry and message.');
    if (in_array($op,['block','unblock','report'],true)) {
        try {
            return ['notice'=>roster_safety_action($state,$account,$id,$op,$input['recipient']??null,$input['details']??'',$input['reference']??'')];
        } catch (\InvalidArgumentException $e) {
            return mobile_error('roster_note',400,$e->getMessage());
        }
    }
    if ($op!=='list' && $op!=='send') return $invalid;
    $empty=['groups'=>[],'role'=>null,'members'=>[],'openings'=>[],'canSend'=>false,'paused'=>communications_paused()];
    if (!$groups && $op==='list') $empty['safety']=roster_safety_list($state,$id,null,[]);
    if (!$groups) return $op==='list'?$empty:$denied;
    $role=$input['role']??($op==='list'?$groups[0]['id']:null);
    if (!is_int($role) || !in_array($id,$memberships[$role]??[],true)) return $denied;
    if ($op==='send') {
        $to=$input['recipient']??null;
        $note=$input['note']??null;
        if (!is_int($to) || !is_string($note) || strlen($note)>4800) return $invalid;
        if (communications_paused()) return mobile_error('paused',409,'Parish email is paused.');
        try {
            relay_roster_note($state,$account,$role,$id,$to,$note);
        } catch (\InvalidArgumentException $e) {
            return mobile_error('roster_note',400,$e->getMessage());
        }
        return ['sent'=>true];
    }
    $choices=roster_openings($state,$role);
    $openings=[];
    foreach ($choices as $key=>[$event]) $openings[]=['key'=>$key,'name'=>event_title($state,$state['events'][$event])];
    $filter=$input['opening']??'';
    if (!is_string($filter)) return $invalid;
    if ($filter!=='') {
        if (!isset($choices[$filter])) return mobile_error('opening',409,'This opening is no longer available.');
        [$event,$index]=$choices[$filter];
        [$busy]=workload($state);
    }
    $paused=communications_paused();
    $canSend=!$paused && roster_contactable($state,$id,$role);
    $people=array_filter($state['people'],fn($p)=>!empty($p['active']) && in_array($role,$p['roles']??[],true));
    uasort($people,__NAMESPACE__.'\compare_ministers');
    roster_prime([$id],array_keys($people));
    $safety=roster_safety_list($state,$id,$role,$account['holders']??$account['people']??[]);
    $members=[];
    foreach ($people as $pid=>$person) {
        if ($filter!=='' && !can_cover($state,$pid,$event,$index,$busy)) continue;
        $members[]=['id'=>$pid,'name'=>$person['name'],
            'captain'=>in_array($pid,$state['leaders'][$role]??[],true),
            'contact'=>$canSend && !in_array($pid,$memberships[$role],true) && roster_contactable($state,$pid,$role) && roster_allowed($id,$pid)];
    }
    return compact('groups','role','members','openings','canSend','paused','safety');
}
