<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function sign_in_sheet_form($state) {
    $today=current_time('Y-m-d');
    $services=[];
    foreach ($state['events'] as $event) {
        if ($event['live']) $services[$event['service']]=service_label($state['services'][$event['service']]);
    }
    natcasesort($services);
    echo '<details class="plan-list"><summary>Printable sacristy sign-in sheets</summary>';
    echo '<p>Print a separate roster for each published service, including all ministries. Use the same date twice for a single day. Printing does not record attendance.</p>';
    form('sign_in_sheets');
    input('First date','sheet_from',$today,'date',true);
    input('Last date','sheet_to',day($today)->modify('+6 days')->format('Y-m-d'),'date',true);
    echo '<label>Service';
    dropdown('sheet_service',[0=>'All published services']+$services);
    echo '</label>';
    finish('Download sign-in sheets (PDF)',true);
    echo '</details>';
}

function download_sign_in_sheets($state,$op) {
    if ($op==='sign_in_sheet') {
        $event=$state['events'][field('event')]??null;
        require_valid($event && $event['live'],'Select a published service.');
        $from=$to=$event['date'];
        $service=$event['service'];
        $only=headcount_id($event);
    } else {
        $from=field('sheet_from');
        $to=field('sheet_to');
        $service=absint(field('sheet_service'));
        $only=null;
    }
    $pdf=sign_in_sheets_pdf($state,$from,$to,$service,$only);
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="sacristy-'.$from.($from===$to?'':'-'.$to).'.pdf"');
    echo $pdf;
    exit;
}

function sign_in_sheets_pdf($state,$from,$to,$service=0,$only=null) {
    dates($from,$to);
    $groups=[];
    foreach ($state['events'] as $event) {
        if (!$event['live'] || $event['date']<$from || $event['date']>$to || ($service && $service!=$event['service'])) continue;
        $id=headcount_id($event);
        if ($only!==null && $only!==$id) continue;
        $groups[$id]??=['slots'=>[]]+$event;
        foreach ($event['slots'] as $slot) $groups[$id]['slots'][]=$slot;
    }
    require_valid($groups,'No published services match those dates. Choose another service or date range.');
    ksort($groups);
    $pages=[];
    $page='';
    [$encode,$write]=pdf_text_tools($page);
    $wrap=static fn($text,$limit)=>explode("\n",wordwrap($encode($text),$limit,"\n",true));
    $stamp=wp_date('M j, Y g:i a');
    foreach ($groups as $event) {
        $service=$state['services'][$event['service']];
        $heading=$wrap($service['name'],30);
        $date=day($event['date'])->format('l, F j, Y').'   /   '.clock_time($event['start']);
        $parish=$wrap(($state['parish_name']??'')?:'Serviam',58);
        $part=0;
        $new=static function() use (&$pages,&$page,&$part,&$y,$write,$heading,$date,$parish,$service,$stamp) {
            if ($part) $pages[]=$page;
            $part++;
            $page="0.45 w 0.55 0.58 0.66 RG\n";
            $write(38,748,'SACRISTY   /   MINISTER SIGN-IN',10,true);
            $write(490,748,'Sheet '.$part,10,true);
            $y=725;
            foreach ($parish as $line) { $write(38,$y,$line,9); $y-=15; }
            $y-=6;
            foreach ($heading as $line) { $write(38,$y,$line,17,true); $y-=21; }
            $write(38,$y,$date,12,true);
            $y-=23;
            $write(38,$y,'Check the box if you served. If covering for someone, print your name in the last column.',10);
            $y-=31;
            $page.="0.93 0.94 0.98 rg 38 ".($y-8)." 536 25 re f\n";
            foreach ([44=>'Here',86=>'Ministry',228=>'Scheduled minister',418=>'Substitute / fill-in'] as $x=>$label) $write($x,$y,$label,10,true);
            $y-=8;
            require_valid($y>200,'Shorten the parish or service name to fit the sheet.');
            if ($part===1 && !empty($service['track_headcount'])) $write(38,71,'Attendance count (optional)   ______________',11,true);
            $write(38,40,'Serviam   /   Printed '.$stamp.'   /   Return to the parish office after the service.',9);
        };
        $new();
        $slots=$event['slots'];
        usort($slots,static fn($a,$b)=>strnatcasecmp($state['roles'][$a['role']],$state['roles'][$b['role']]));
        foreach ($slots as $slot) {
            $role=$wrap($state['roles'][$slot['role']],15);
            $name=$wrap($state['people'][$slot['original']??$slot['who']]['name']??'OPEN',19);
            if (!empty($slot['request'])) $name[]='Sub requested';
            $fill=isset($slot['original'])?$wrap($state['people'][$slot['who']]['name']??'',15):[];
            $height=max(36,16+13*max(count($role),count($name),count($fill)));
            if ($y-$height<100) $new();
            require_valid($y-$height>=100,'A minister or ministry name is too long for the sign-in sheet.');
            $page.="0.18 0.22 0.36 RG 49 ".($y-24)." 13 13 re S\n";
            if (!empty($slot['arrival'])) $write(51,$y-22,'X',11,true);
            foreach ([86=>$role,228=>$name,418=>$fill] as $x=>$lines) {
                foreach ($lines as $i=>$line) $write($x,$y-20-13*$i,$line,10,$x===228 && !$i);
            }
            $y-=$height;
            $page.="0.55 0.58 0.66 RG 38 $y m 574 $y l S\n";
        }
        if ($y>=146) {
            $write(38,$y-28,'Additional minister  ____________________________    Ministry  _______________________',10);
        }
        $pages[]=$page;
    }
    return letter_pdf($pages);
}
