<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function day($value) {
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        throw new \InvalidArgumentException('Choose a valid date.');
    }
    return $d;
}

function dates($from, $to) {
    $first = day($from);
    $last = day($to);
    if ($first > $last || $first->diff($last)->days > 365) {
        throw new \InvalidArgumentException('Choose a date range of 1 to 366 days.');
    }
    return new \DatePeriod($first, new \DateInterval('P1D'), $last->modify('+1 day'));
}

function preference($p,$service,$role,$annual,$annualDefault=0) {
    if (!empty($p['services']) && !in_array($service,$p['services'])) return 0;
    $rank=$p['preferences']['by_role'][$role][$annual?'annual':$service] ?? $p['preferences'][$service] ?? null;
    return $rank??($annual?$annualDefault:2);
}

function event_preference($p,$event,$role) {
    // Annual ranks govern automated placements. Manual and volunteer choices
    // still require qualifications, an available date and no conflicts.
    if (!empty($event['annual']) && (!empty($event['signup']) || !isset($event['annual_default']))) return 2;
    return preference($p,$event['service'],$role,!empty($event['annual']),$event['annual_default']??0);
}

function validate_away_rules($rules) {
    require_valid(is_array($rules) && count($rules)<=24,'Use up to 24 recurring availability rules.');
    $result=[];
    foreach ($rules as $rule) {
        require_valid(is_array($rule) && in_array($rule['pattern']??null,['weekly','alternate','monthly','annual'],true)
            && is_string($rule['from']??null) && is_string($rule['to']??null),'Check the recurring dates.');
        $pattern=$rule['pattern'];
        $from=$rule['from'];
        $to=$rule['to'];
        $start=day($from);
        if ($to!=='') require_valid(day($to)>=$start,'The last blocked date must be on or after the first date.');
        if ($pattern==='annual') require_valid($to!=='' && day($to)<$start->modify('+1 year'),'Choose the first annual date range, shorter than one year.');
        $days=$pattern==='annual'?[]:($rule['days']??null);
        $weeks=$pattern==='monthly'?($rule['weeks']??null):[];
        foreach ([[$days,0,6,$pattern!=='annual'],[$weeks,1,6,$pattern==='monthly']] as [$items,$low,$high,$required]) {
            require_valid(is_array($items) && (!$required || $items) && count($items)<=$high-$low+1,'Select weekdays and, for monthly blocks, which occurrences.');
            foreach ($items as $item) require_valid(is_int($item) && $item>=$low && $item<=$high,'Invalid weekday or occurrence.');
        }
        $except=$rule['except']??[];
        require_valid(is_array($except) && count($except)<=100,'Use up to 100 exceptions per rule.');
        foreach ($except as $date) {
            require_valid(is_string($date),'Check your exception dates.');
            day($date);
        }
        $days=array_values($days);
        $weeks=array_values($weeks);
        $except=array_values(array_unique($except));
        $result[]=compact('pattern','from','to','days','weeks','except');
    }
    return $result;
}

function save_away_rules(&$person,$previous) {
    $rules=$previous['away_rules']??[];
    if (isset($_POST['away_rules'])) {
        require_valid(is_string($_POST['away_rules']),'Invalid recurring availability.');
        $rules=validate_away_rules(json_decode(wp_unslash($_POST['away_rules']),true,8));
    }
    if ($rules) $person['away_rules']=$rules;
    else unset($person['away_rules']);
}

function unavailable_on($person,$date) {
    if (in_array($date,$person['away']??[],true)) return true;
    foreach ($person['away_rules']??[] as $rule) {
        if ($date<$rule['from'] || in_array($date,$rule['except'],true)) continue;
        if ($rule['pattern']==='annual') {
            $md=substr($date,5);
            $a=substr($rule['from'],5);
            $b=substr($rule['to'],5);
            if ($a<=$b?($md>=$a && $md<=$b):($md>=$a || $md<=$b)) return true;
            continue;
        }
        if ($rule['to']!=='' && $date>$rule['to']) continue;
        $d??=day($date);
        if (!in_array((int)$d->format('w'),$rule['days'],true)) continue;
        if ($rule['pattern']==='alternate') {
            $anchor=day($rule['from'])->modify('monday this week');
            if (intdiv($anchor->diff($d)->days,7)%2) continue;
        }
        if ($rule['pattern']==='monthly') {
            $n=(int)$d->format('j');
            if (!in_array(intdiv($n-1,7)+1,$rule['weeks'],true) &&
                !($n+7>(int)$d->format('t') && in_array(6,$rule['weeks'],true))) continue;
        }
        return true;
    }
    return false;
}

function eligible($person, $event, $role, $busy, $voluntary=false) {
    if ((!$voluntary && event_preference($person,$event,$role) === 0) || !$person['active'] || !in_array($role, $person['roles']) ||
        unavailable_on($person,$event['date'])) {
        return false;
    }
    foreach ($busy as $other) {
        if ($other['service']===$event['service'] && $other['date']===$event['date'] &&
            $other['start']===$event['start'] && $other['role']!==$role) continue;
        if ($other['start'] < $event['end'] && $event['start'] < $other['end']) {
            return false;
        }
    }
    return true;
}

function commitment($event,$role,$key,$index) {
    return ['service'=>$event['service'],'date'=>$event['date'],'start'=>$event['start'],
        'end'=>$event['end'],'role'=>$role,'key'=>$key,'index'=>$index];
}

function workload($state) {
    $busy = $counts = $households = [];
    foreach ($state['events'] as $key => $event) {
        foreach ($event['slots'] as $index=>$slot) {
            $id = $slot['who'];
            if (!$id) continue;
            $busy[$id][$event['date']][] = commitment($event,$slot['role'],$key,$index);
            $counts[$id] = ($counts[$id] ?? 0) + 1;
            $family = $state['people'][$id]['family'];
            if ($family !== '') $households[$key][$family] = true;
        }
    }
    return [$busy, $counts, $households];
}

// Match distinct relatives to openings. A flexible member can move to make room
// for someone who can only serve in one ministry.
function family_matches($state,$event,$members,$busy,$counts,$first) {
    $assigned=array_column($event['slots'],'who');
    $choices=[];
    foreach (array_diff($members,$assigned) as $id) {
        $p=$state['people'][$id];
        foreach ($event['slots'] as $i=>$slot) {
            if ($slot['who'] || !empty($slot['rotation_open']) || isset($event['team_only'][$slot['role']][$id]) || !eligible_for_service($state,$p,$event,$slot['role'],$busy[$id][$event['date']]??[])) continue;
            $choices[$i][$id]=[event_preference($p,$event,$slot['role']),$counts[$id]??0,$id];
        }
    }
    if (!isset($choices[$first])) return [];
    foreach ($choices as &$pool) asort($pool);
    unset($pool);
    uasort($choices,fn($a,$b)=>count($a)<=>count($b));
    $placed=[];
    $match=function($slot,&$seen) use (&$match,&$placed,$choices) {
        foreach ($choices[$slot] as $id=>$score) {
            if (!isset($placed[$id])) {
                $placed[$id]=$slot;
                return true;
            }
        }
        foreach ($choices[$slot] as $id=>$score) {
            if (isset($seen[$id])) continue;
            $seen[$id]=true;
            if ($match($placed[$id],$seen)) {
                $placed[$id]=$slot;
                return true;
            }
        }
        return false;
    };
    foreach (array_unique(array_merge([$first],array_keys($choices))) as $slot) {
        $seen=[];
        $match($slot,$seen);
    }
    return array_flip($placed);
}
function team_reservations($rules,$date,$service) {
    $members=[];
    foreach ($rules as $rule) {
        if (!isset($rule['team']) || !$rule['active']) continue;
        if ($rule['pattern']==='rotation' && !matches_rule($rule,$service,$date)) continue;
        if (($rule['start'] && $date<$rule['start']) || ($rule['end'] && $date>$rule['end'])) continue;
        foreach ($rule['members'] as $member) $members[$rule['role']][$member]=$rule['team'];
    }
    return $members;
}

function fill(&$state, $keys) {
    $reserved=[];
    foreach ($state['rules']??[] as $rule) {
        if (isset($rule['team']) && $rule['active']) $reserved[$rule['service']][]=$rule;
    }
    $teamOnly=[];
    [$busy, $counts, $families] = workload($state);
    $jobs = $groups = [];
    foreach ($state['people'] as $id=>$p) {
        $selection=$state['together'][$p['family']]??[];
        if ($p['family']!=='' && ($selection===true || in_array($id,$selection,true))) $groups[$p['family']][]=$id;
    }
    $groups=array_filter($groups,fn($ids)=>count($ids)>1);
    $anchors=[];
    foreach ($keys as $key) {
        $event = $state['events'][$key];
        $event['annual_default']=$state['annual_default']??0;
        if ($event['live'] || !empty($event['signup'])) continue;
        $teamOnly[$key]=team_reservations($reserved[$event['service']]??[],$event['date'],$state['services'][$event['service']]);
        foreach ($event['slots'] as $existing) {
            $who=$existing['who'];
            $family=$state['people'][$who]['family']??'';
            if (in_array($who,$groups[$family]??[],true)) $anchors[$key][$family]=true;
        }
        foreach ($event['slots'] as $i => $slot) {
            if ($slot['who'] || !empty($slot['rotation_open'])) continue;
            $pool = [];
            foreach ($state['people'] as $id => $person) {
                if (isset($teamOnly[$key][$slot['role']][$id])) continue;
                if (eligible_for_service($state,$person, $event, $slot['role'], $busy[$id][$event['date']] ?? [])) $pool[] = $id;
            }
            // Measure scarcity using distinct available people before reusing a minister.
            $assigned=array_column($event['slots'],'who');
            $anchored=$anchors[$key]??[];
            $jobs[] = [!$anchored,count(array_diff($pool,$assigned)), $key, $i, $pool];
        }
    }
    sort($jobs);
    $filled = 0;
    foreach ($jobs as [, , $key, $i, $pool]) {
        if ($state['events'][$key]['slots'][$i]['who']) continue;
        $event = $state['events'][$key];
        $event['annual_default']=$state['annual_default']??0;
        $best = null;
        $event['team_only']=$teamOnly[$key]??[];
        foreach ($pool as $id) {
            $p = $state['people'][$id];
            if (!eligible_for_service($state,$p, $event, $event['slots'][$i]['role'], $busy[$id][$event['date']] ?? [])) continue;
            $group=in_array($id,$groups[$p['family']]??[],true);
            $anchor=$group && isset($anchors[$key][$p['family']]) && !in_array($id,array_column($event['slots'],'who'),true);
            $score = [!$anchor,$counts[$id] ?? 0, event_preference($p,$event,$event['slots'][$i]['role']), !$group, $id];
            if ($best === null || $score < $best) $best = $score;
        }
        if (!$best) continue;
        $id = $best[4];
        $family = $state['people'][$id]['family'];
        $group=in_array($id,$groups[$family]??[],true);
        $matches=$group ? family_matches($state,$event,$groups[$family],$busy,$counts,$i) : [];
        foreach ($matches ?: [$i=>$id] as $index=>$who) {
            $state['events'][$key]['slots'][$index]['who'] = $who;
            $busy[$who][$event['date']][] = commitment($event,$event['slots'][$index]['role'],$key,$index);
            $counts[$who] = ($counts[$who]??0) + 1;
            if ($group) $anchors[$key][$family] = true;
            $filled++;
        }

    }
    return $filled;
}

// Gregorian Easter using the Meeus/Jones/Butcher integer algorithm.
function gregorian_easter($year) {
    $a=$year%19;
    $b=intdiv($year,100);
    $c=$year%100;
    $f=intdiv($b+8,25);
    $g=intdiv($b-$f+1,3);
    $h=(19*$a+$b-intdiv($b,4)-$g+15)%30;
    $l=(32+2*($b%4)+2*intdiv($c,4)-$h-($c%4))%7;
    $m=intdiv($a+11*$h+22*$l,451);
    $n=$h+$l-7*$m+114;
    return day(sprintf('%04d-%02d-%02d',$year,intdiv($n,31),1+$n%31));
}

const EASTER_DATES=[
    'ash'=>['Ash Wednesday',-46], 'palm'=>['Palm Sunday',-7],
    'holy_thursday'=>['Holy Thursday',-3], 'good_friday'=>['Good Friday',-2],
    'vigil'=>['Holy Saturday / Easter Vigil',-1], 'easter'=>['Easter Sunday',0],
    'mercy'=>['Divine Mercy Sunday',7], 'ascension'=>['Ascension Thursday',39],
    'ascension_sunday'=>['Ascension on Sunday',42], 'pentecost'=>['Pentecost Sunday',49],
    'trinity'=>['Trinity Sunday',56], 'corpus_thursday'=>['Corpus Christi on Thursday',60],
    'corpus_sunday'=>['Corpus Christi on Sunday',63], 'sacred_heart'=>['Sacred Heart of Jesus',68]
];

function annual_rules() {
    return ['manual'=>'Enter each year manually','fixed'=>'Same month and day each year']+array_map(fn($item)=>$item[0],EASTER_DATES);
}

function annual_years($service,$from,$to) {
    $years=service_years($service);
    $rule=$service['annual_rule']??'manual';
    if (!$years || $rule==='manual' || !isset(annual_rules()[$rule])) return $years;
    $last=(int)substr($to,0,4);
    for ($year=(int)substr($from,0,4);$year<=$last;$year++) {
        if (isset($years[$year]) || $year<min(array_keys($years))) continue;
        $base=$years[max(array_filter(array_keys($years),fn($y)=>$y<$year))];
        if ($rule==='fixed') {
            $md=$service['annual_md']??substr($service['once'],5);
            if (!checkdate((int)substr($md,0,2),(int)substr($md,3),$year)) continue;
            $date=day($year.'-'.$md);
        } else {
            $date=gregorian_easter($year)->modify(EASTER_DATES[$rule][1].' days');
        }
        $years[$year]=['once'=>$date->format('Y-m-d'),'day'=>(int)$date->format('w')]+$base;
    }
    ksort($years);
    return $years;
}

function service_years($service) {
    if (empty($service['once'])) return [];
    return $service['years']??[substr($service['once'],0,4)=>array_intersect_key($service,array_flip(['once','day','start','end','needs']))];
}

function save_occurrence(&$state,$id,$record) {
    $date=$record['once'];
    $year=substr($date,0,4);
    $years=service_years($state['services'][$id]??[]);
    $old=$years[$year]??null;
    $editing=field('edit_year',false);
    require_valid(!$old || !$editing || $editing===$year,'That year already has a date. Select it in Services to edit it.');
    $current=array_intersect_key($record,array_flip(['once','day','start','end','needs']));
    if ($old && $old!=$current) {
        $moves=[];
        foreach ($state['events'] as $key=>$event) {
            if ($event['service']!==$id || $event['date']!==$old['once']) continue;
            require_valid(!$event['live'],'Reopen this year’s published service before changing its date or hours.');
            require_valid(!array_filter(array_column($event['slots'],'arrival')),'A date with attendance cannot be moved.');
            require_valid($old['needs']==$record['needs'],'To change staffing, remove this year’s draft date first. Other years will be preserved.');
            $plan=$state['plans'][$event['plan']??0]??null;
            require_valid(!$plan || ($date>=$plan['from'] && $date<=$plan['to']),'The new date is outside its schedule period. Ungroup the draft first.');
            $event['date']=$date;
            $event['start']=$record['start'];
            $event['end']=$record['end'];
            foreach ($event['slots'] as &$slot) unset($slot['request'],$slot['offer'],$slot['reminded']);
            unset($slot);
            $moves[$key]=$event;
        }
        if ($moves) {
            $remaining=array_diff_key($state['events'],$moves);
            [$busy]=workload(['events'=>$remaining,'people'=>$state['people']]);
            foreach ($moves as $key=>$event) {
                foreach ($event['slots'] as $slot) {
                    $who=$slot['who'];
                    if (!$who) continue;
                    $person=$state['people'][$who];
                    require_valid(eligible_for_service($state,$person,$event,$slot['role'],$busy[$who][$date]??[]),$person['name'].' is unavailable at the new time. Reassign this position first.');
                }
                $remaining[$date.'_'.$record['start'].'_'.$id.'_'.md5($key)]=$event;
            }
            ksort($remaining);
            $state['events']=$remaining;
        }
    }
    $years[$year]=$current;
    ksort($years);
    $state['services'][$id]=end($years)+['years'=>$years]+$record;
    generate($state,$id,dates($date,$date),false);
    return "Service saved for $date. Other years are unchanged.";
}

// Both the wizard and generation use calendar days, independent of daylight saving changes.
function matches_recurrence($s,$date) {
    $kind=$s['kind']??'weekly';
    if ($kind==='monthday') {
        $target=$s['monthday']===-1?(int)$date->format('t'):$s['monthday'];
        return (int)$date->format('j')===$target;
    }
    if ($s['day']!==(int)$date->format('w')) return false;
    if ($kind==='fortnight') {
        $first=day($s['anchor']);
        return $date>=$first && $first->diff($date)->days%14===0;
    }
    if ($kind==='ordinal') {
        $basis=!empty($s['sunday_weekend'])?$date->modify('+1 day'):$date;
        $n=(int)$basis->format('j');
        return in_array(intdiv($n-1,7)+1,$s['weeks'],true) ||
            (in_array(-1,$s['weeks'],true) && $n+7>(int)$basis->format('t'));
    }
    return true;
}

function generate(&$state, $service, $range, $weekly) {
    $s = $state['services'][$service];
    $years=annual_years($s,$range->start->format('Y-m-d'),$range->end->modify('-1 day')->format('Y-m-d'));
    $added = 0;
    $existing = [];
    foreach ($state['events'] as $old) if ($old['service'] == $service) $existing[$old['date']] = true;
    foreach ($state['cancellations']??[] as $old) if ($old['service']==$service) $existing[$old['date']]=true;
    foreach ($range as $date) {
        if ($weekly && !matches_recurrence($s,$date)) continue;
        $ymd = $date->format('Y-m-d');
        if ($years) {
            $occurrence=$years[$date->format('Y')]??null;
            if (!$occurrence || $occurrence['once']!==$ymd) continue;
            $s=$occurrence+$s;
        }
        if (isset($existing[$ymd])) {
            if (!$weekly) break;
            continue;
        }
        $alt = in_array((int)$date->format('n'),$s['months'] ?? [],true);
        $start = $alt ? $s['alt_start'] : $s['start'];
        $end = $alt ? $s['alt_end'] : $s['end'];
        $key = $ymd . '_' . $start . '_' . $service;
        $slots = [];
        $needs = $alt ? ($s['alt_needs'] ?? $s['needs']) : $s['needs'];
        foreach ($needs as $role => $n) {
            for ($i = 0; $i < $n; $i++) $slots[] = ['role'=>$role, 'who'=>0, 'manual'=>false];
        }
        $state['events'][$key] = [
            'date'=>$ymd, 'service'=>$service, 'start'=>$start, 'end'=>$end,
            'slots'=>$slots, 'live'=>false
        ];
        if ($years) $state['events'][$key]['annual']=true;
        $added++;
        if (!$weekly) break;
    }
    ksort($state['events']);
    return $added;
}
