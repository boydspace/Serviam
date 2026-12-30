<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function mobile_availability_snapshot($state,$id) {
    $p=$state['people'][$id];
    $choices=ministry_choices($state['services']);
    $services=[];
    foreach ($p['roles'] as $role) {
        foreach ($choices[$role]??[] as $key=>$times) {
            $annual=$key==='annual';
            if ($annual) {
                $values=array_unique(array_map(fn($s)=>preference($p,$s,$role,true,'default'),array_keys($times)));
                $rank=count($values)===1?reset($values):'keep';
            } else $rank=preference($p,$key,$role,false);
            $services[]=['role'=>$role,'ministry'=>$state['roles'][$role],'key'=>$key,
                'name'=>$annual?'Special / yearly services':$state['services'][$key]['name'],
                'time'=>$annual?'':implode(' / ',$times),'rank'=>$rank];
        }
    }
    $data=['profile'=>$id,'dates'=>array_values($p['away']??[]),'rules'=>array_values($p['away_rules']??[]),
        'services'=>$services,'annualDefault'=>$state['annual_default']??0];
    $data['campaigns']=ac_requests($state,$id);
    $data['stamp']=hash('sha256',serialize([$data,$p['preferences']??[],$p['services']??[]]));
    return $data;
}

function mobile_availability($state,$raw,$profiles,$input) {
    $id=$input['profile']??null;
    if (!is_int($id) || !isset($profiles[$id])) return mobile_error('profile',403,'Choose a linked minister.');
    $data=mobile_availability_snapshot($state,$id);
    if (($input['action']??null)==='read') return $data;
    if (($input['action']??null)!=='save' || !is_array($input['dates']??null) ||
        !is_array($input['ranks']??null) || count($input['ranks'])!==count($data['services']))
        return mobile_error('input',400,'Reload your availability and try again.');
    require_valid($data['stamp']===($input['stamp']??null));
    $confirm=$input['confirm']??[];
    if (!is_array($confirm) || array_values($confirm)!==$confirm || count($confirm)>count($data['campaigns']))
        return mobile_error('input',400,'Choose current availability requests.');
    $pending=array_column(array_filter($data['campaigns'],fn($c)=>!$c['confirmed']),'key');
    foreach ($confirm as $key) require_valid(in_array($key,$pending,true));
    require_valid(count(array_unique($confirm))===count($confirm));
    ac_record_responses($state,$id,$confirm);
    if ($confirm && $input['dates']===$data['dates'] && ($input['rules']??null)===$data['rules'] &&
        $input['ranks']===array_column($data['services'],'rank')) {
        persist($state,$raw);
        return ['saved'=>true,'confirmed'=>$confirm];
    }
    $p=$state['people'][$id];
    try {
        foreach ($input['dates'] as $date) {
            require_valid(is_string($date) && strlen($date)===10,'Choose a valid date.');
            day($date);
        }
        $p['away']=array_values(array_unique($input['dates']));
        sort($p['away']);
        $rules=validate_away_rules($input['rules']??null);
        if ($rules) $p['away_rules']=$rules;
        else unset($p['away_rules']);
        $ranks=[];
        foreach ($data['services'] as $i=>$service) {
            $rank=$input['ranks'][$i]??null;
            require_valid(in_array($rank,[0,1,2,3],true) ||
                ($service['key']==='annual' && ($rank==='default' || ($rank==='keep' && $service['rank']==='keep'))),
                'Choose a valid service preference.');
            $ranks[$service['role']][$service['key']]=$rank;
        }
        $p['preferences']=posted_preferences($state['services'],$p['roles'],$p,['ministry_rank'=>$ranks]);
        $p['services']=[];
        check_availability_assignments($state,$id,$p);
    } catch (\InvalidArgumentException $e) {
        return mobile_error('availability',400,$e->getMessage());
    }
    $state['people'][$id]=$p;
    persist($state,$raw);
    return ['saved'=>true,'confirmed'=>$confirm];
}
