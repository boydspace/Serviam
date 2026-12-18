<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Text-only reader for the legacy four-column schedule. Never evaluate RTF fields.
function read_schedule_rtf($bytes,$year) {
    require_valid($year>=1900 && $year<=2200 && strlen($bytes)<=2097152 && str_starts_with($bytes,'{\rtf1'),'Choose a schedule RTF under 2 MB and enter its starting year.');
    require_valid(!preg_match('/\\\\(?:object|bin|pict|u-?\d)/i',$bytes),'Unsupported embedded data or Unicode controls. Use the original ANSI schedule export.');
    $rows=preg_split('/\\\\row\b/',$bytes);
    $header=false;
    $events=[];
    $previous=null;
    $months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    foreach ($rows as $row) {
        $cells=preg_split('/\\\\cell\b/',$row);
        if (count($cells)===1) {
            require_valid(!preg_match('/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d+,/',$row),'Incomplete service row in this export.');
            continue;
        }
        require_valid(count($cells)===5,'Expected four columns per schedule row.');
        array_pop($cells);
        foreach ($cells as &$value) {
            $value=str_replace(["\r","\n"],'',$value);
            $value=preg_replace('/\\\\(?:line|par)\b/',"\n",$value);
            $value=preg_replace('/\\\\[a-zA-Z]+-?\d* ?|[{}]/','',$value);
            $value=preg_replace_callback("/\\\\'([0-9a-f]{2})/i",fn($m)=>chr(hexdec($m[1])),$value);
            $value=trim(iconv('Windows-1252','UTF-8',$value));
        }
        unset($value);
        if (array_slice($cells,1)===['Lector','Eucharistic Minister','Nursing Home Visitation']) {
            $header=true;
            continue;
        }
        require_valid($header,'Expected Lector, Eucharistic Minister and Nursing Home Visitation columns.');
        $lines=array_map('trim',explode("\n",$cells[0]));
        require_valid(count($lines)<=2 && preg_match('/^(?:(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday), )?([A-Z][a-z]{2}) (\d{1,2}), (\d{1,2}):([0-5]\d) (AM|PM)$/D',$lines[0],$m),'Unrecognized service date near row '.(count($events)+1).'.');
        $month=array_search($m[2],$months,true);
        require_valid($month!==false && $m[4]>=1 && $m[4]<=12,'Invalid month or hour.');
        $month++;
        if ($previous && $previous->format('n')==12 && $month===1) $year++;
        require_valid(checkdate($month,(int)$m[3],$year),'Invalid calendar date.');
        $date=sprintf('%04d-%02d-%02d',$year,$month,$m[3]);
        $day=new \DateTimeImmutable($date);
        require_valid((!$previous || $day>=$previous) && (!$m[1] || $m[1]===$day->format('l')),'Dates are out of order or weekdays disagree. Check the starting year.');
        $previous=$day;
        $time=sprintf('%02d:%s',$m[4]%12+($m[6]==='PM'?12:0),$m[5]);
        $label=$lines[1]??'';
        $service=$day->format('l').' '.$time.($label!==''?' · '.$label:'');
        $slots=[];
        foreach (['Lector','Eucharistic Minister','Nursing Home Visitation'] as $i=>$role) {
            foreach (explode("\n",$cells[$i+1]) as $item) {
                $item=trim($item);
                if ($item==='') continue;
                $request=str_ends_with($item,' (sub requested)');
                $name=trim(preg_replace('/(?:\s*-\s*\(\d+\))?(?: \(sub requested\))?$/D','',$item));
                if ($name==='NOT FILLED') $name='';
                require_valid((!$request || $name!=='') && !preg_match('/[\\\\<>]|^\s*[=+@-]/',$name) && strlen($name)<160,'Unexpected minister text on '.$date.'.');
                $slots[]=compact('role','name','request');
            }
        }
        require_valid($slots && count($slots)<=50 && count($events)<500,'Expected 1–50 positions per service and up to 500 services.');
        $events[]=compact('date','time','service','slots');
    }
    require_valid($events && str_ends_with(trim($bytes),'}'),'Missing schedule rows or incomplete RTF.');
    return $events;
}
