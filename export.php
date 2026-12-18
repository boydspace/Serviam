<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function calendar_times($e) {
    $values=[];
    foreach (['start','end'] as $key) {
        $local=new \DateTimeImmutable($e['date'].' '.$e[$key],wp_timezone());
        $values[]=gmdate('Ymd\THis\Z',$local->getTimestamp());
    }
    return $values;
}
function calendar_title($state,$e,$slot) {
    return $state['services'][$e['service']]['name'].' · '.$state['roles'][$slot['role']];
}
function google_calendar($state,$e,$slot) {
    return 'https://calendar.google.com/calendar/render?'.http_build_query([
        'action'=>'TEMPLATE','text'=>calendar_title($state,$e,$slot),'dates'=>implode('/',calendar_times($e))
    ],'','&',PHP_QUERY_RFC3986);
}
function calendar_data($state,$id,$personName='') {
    $feed=is_array($id);
    $ids=$feed?$id:[$id];
    $lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Serviam//Catholic Ministry and Volunteer Scheduling//EN','CALSCALE:GREGORIAN'];
    if ($feed) $lines[]='X-WR-CALNAME:Serviam '.($personName===''?'Family Calendar':preg_replace('/[,;\r\n\\\\]/u',' ',$personName));
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || ($feed?$e['date']<current_time('Y-m-d'):!upcoming($e))) continue;
        foreach ($e['slots'] as $i=>$slot) {
            $who=$slot['who'];
            if (!$who || !in_array($who,$ids,true)) continue;
            [$start,$end]=calendar_times($e);
            $name=$feed?$state['people'][$who]['name'].' · ':'';
            $title=strtr($name.calendar_title($state,$e,$slot),["\\"=>"\\\\",","=>"\\,",";"=>"\\;","\r"=>' ',"\n"=>' ']);
            $uid=hash('sha256',home_url()."|$key|$i|$who");
            array_push($lines,'BEGIN:VEVENT','UID:'.$uid,'DTSTAMP:'.gmdate('Ymd\THis\Z'),'DTSTART:'.$start,'DTEND:'.$end,'SUMMARY:'.$title,'END:VEVENT');
        }
    }
    $lines[]='END:VCALENDAR';
    $output='';
    foreach ($lines as $line) {
        $width=0;
        foreach (preg_split('//u',$line,-1,PREG_SPLIT_NO_EMPTY) as $char) {
            if ($width+strlen($char)>75) { $output.="\r\n "; $width=1; }
            $output.=$char;
            $width+=strlen($char);
        }
        $output.="\r\n";
    }
    return $output;
}
function download_calendar($state,$id) {
    nocache_headers();
    header('Content-Type: text/calendar; charset=UTF-8');
    header('Content-Disposition: attachment; filename="my-ministries.ics"');
    echo calendar_data($state,$id);
    exit;
}
// Rebuild the visible schedule from the current session. Never trust posted event IDs.
function portal_pdf_schedule($state,$scope,$month,$person=0,$role=0,$service=0,$available=false) {
    require_valid(in_array($scope,['personal','parish'],true));
    require_valid($month==='list' || preg_match('/^[1-9]\d{3}-(0[1-9]|1[012])$/D',$month));
    $parish=$scope==='parish';
    $today=current_time('Y-m-d');
    $available=$available && $parish;
    if ($available) {
        $profiles=schedule_profiles($state);
        [$busy]=workload($state);
    }
    $events=$people=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || (!$parish && !upcoming($event))) continue;
        if ($month==='list'?$event['date']<$today:!str_starts_with($event['date'],$month.'-')) continue;
        if ($parish && $service && $service!==$event['service']) continue;
        $slots=[];
        foreach ($event['slots'] as $i=>$slot) {
            if ($parish) {
                if ($available && !available_position($state,$profiles,$busy,$key,$i)) continue;
                if ($role && $role!==$slot['role']) continue;
                [$id,$name]=parish_position($state,$slot);
                if ($available && $id) $name.=' (substitute requested)';
            } else {
                $id=$slot['who'];
                $profile=$state['people'][$id]??null;
                if (!$id || ($person && $person!==$id) || !owned($profile,$id)) continue;
                $name=$profile['name'];
            }
            if ($id) $people[$id]=['name'=>$name];
            $slots[]=['role'=>$slot['role'],'who'=>$id];
        }
        if (!$slots && (!$parish || $role || $available)) continue;
        $events[$key]=['slots'=>$slots,'plan'=>1]+array_intersect_key($event,array_flip(['service','start','end','date','live']));
    }
    require_valid($events,'No published assignments match this view. Refresh your schedule and try again.');
    uasort($events,fn($a,$b)=>[$a['date'],$a['start']]<=>[$b['date'],$b['start']]);
    $title=$parish?($available?'Available positions':'Full parish schedule'):($person?$people[$person]['name']:'Family schedule');
    if ($parish && $role) $title.=' · '.$state['roles'][$role];
    return compact('events','people')+['plans'=>[1=>['name'=>$title]],'roles'=>$state['roles'],'services'=>$state['services']];
}

function export_portal_schedule() {
    try {
        [$state]=read_state();
        $signed=portal_account($state);
        $admin=current_user_can('manage_options');
        require_valid(($signed || $admin) && hash_equals(portal_token(),field('portal_token')),'Sign in and refresh your schedule.');
        if ($admin && (!$signed || isset($_POST['preview']))) {
            $_GET['serviam_view']=absint(field('preview',false));
            administrator_preview($state);
        }
        $copy=portal_pdf_schedule($state,field('scope'),field('month'),absint(field('person',false)),absint(field('role',false)),absint(field('service',false)),field('available',false)==='1');
        $dates=array_column($copy['events'],'date');
        download_pdf($copy,array_keys($copy['events']),min($dates),max($dates));
    } catch (\InvalidArgumentException $ex) {
        wp_die(esc_html($ex->getMessage()),'Serviam',['response'=>400,'back_link'=>true]);
    }
}
add_action('admin_post_serviam_schedule_pdf',__NAMESPACE__.'\export_portal_schedule');
add_action('admin_post_nopriv_serviam_schedule_pdf',__NAMESPACE__.'\export_portal_schedule');

function download_pdf($state,$keys,$from,$to) {
    $data=schedule_pdf($state,$keys,$from,$to);
    nocache_headers();
    header('Content-Type: application/pdf');
    $id=$state['events'][$keys[0]??'']['plan']??0;
    $slug=sanitize_title($state['plans'][$id]['name']??'ministries');
    header('Content-Disposition: attachment; filename="'.$slug.'-'.$from.'-'.$to.'.pdf"');
    echo $data;
    exit;
}

// Letter-size PDF using the built-in Helvetica fonts and WinAnsi encoding.
function schedule_pdf($state,$keys,$from,$to) {
    return roster_pdf($state,$keys,$from,$to,null);
}

function attendance_pdf($state,$report,$from,$to) {
    return roster_pdf($state,[],$from,$to,$report);
}

function pdf_text_tools(&$page) {
    $encode=static function($text) {
        require_valid(function_exists('iconv'),'Use Print and Save as PDF on this server.');
        $encoded=@iconv('UTF-8','Windows-1252',$text);
        require_valid($encoded!==false,'This schedule contains characters outside the PDF font. Choose Print and Save as PDF to preserve all names.');
        return $encoded;
    };
    $write=static function($x,$y,$text,$size=11,$bold=false,$color='0.110 0.161 0.282') use (&$page) {
        $font=$bold?'F2':'F1';
        $safe=strtr($text,["\\"=>"\\\\","("=>"\\(",")"=>"\\)","\r"=>' ',"\n"=>' ']);
        $page.="BT $color rg /$font $size Tf $x $y Td ($safe) Tj ET\n";
    };
    return [$encode,$write];
}

function roster_pdf($state,$keys,$from,$to,$report) {
    $pages=[];
    $page='';
    $y=0;
    [$encode,$write]=pdf_text_tools($page);
    $plan=$state['plans'][$state['events'][$keys[0]??'']['plan']??0]??null;
    $new=static function() use (&$page,&$pages,&$y,$write,$from,$to,$encode,$report,$plan) {
        if ($page!=='') $pages[]=$page;
        $page="0.125 0.204 0.318 rg 0 691 612 101 re f\n";
        $write(40,747,$report?(!empty($report['workload'])?'Scheduling Fairness & Workload':'Attendance Report'):'Ministry Schedule',22,true,'1 1 1');
        $write(40,718,$encode(day($from)->format('M j, Y').' – '.day($to)->format('M j, Y')),12,false,'0.98 0.86 0.63');
        $write(40,26,'Serviam',9,true);
        $write(522,26,'Page '.(count($pages)+1),9);
        $y=662;
        if ($plan) {
            foreach (explode("\n",wordwrap($encode($plan['name']),58,"\n",true)) as $line) {
                $write(40,$y,$line,13,true);
                $y-=20;
            }
        }
        if ($report) {
            foreach (explode("\n",wordwrap($encode($report['label']),68,"\n",true)) as $line) {
                $write(40,$y,$line,11,true);
                $y-=15;
            }
            $x=40;
            foreach ($report['totals'] as $label=>$total) {
                $write($x,$y-12,$label.'  '.$total,11,true,'0.263 0.239 0.631');
                $x+=133;
            }
            $y-=34;
            if (isset($report['timeline'])) {
                $write(105,26,'Missing counts excluded from averages. Recorded zeros included.',8);
                return;
            }
            if (!empty($report['workload'])) {
                foreach ([40=>'Minister / Ministry',219=>'Opport.',268=>'Scheduled',330=>'Share',374=>'Diff.',412=>'Served',458=>'Fills',493=>'Workload'] as $x=>$title) $write($x,$y,$title,9,true);
                $y-=19;
                $write(40,26,'Share divides filled positions among assigned and eligible ministers using current records. Served includes fill-ins.',8);
                return;
            }
            foreach ([40=>'Service / Ministry',222=>'Scheduled',344=>'Actually served',472=>'Outcome'] as $x=>$title) {
                $write($x,$y,$title,10,true);
            }
            $y-=19;
            $write(105,26,'Served includes fill-ins. No-shows reflect missing check-ins after the service ends.',8);
        }
    };
    $new();
    if (isset($report['timeline'])) {
        if (!empty($report['comparison'])) {
            $comparison=$report['comparison'];
            $heading=true;
            foreach ($comparison['lines'] as $line) {
                [$name,$avg,$n,$prior,$m,$delta,$pct]=comparison_text($line);
                $lines=explode("\n",wordwrap($encode($name),30,"\n",true));
                if ($y-count($lines)*12-($heading?42:0)<52) {
                    $new();
                    $heading=true;
                }
                if ($heading) {
                    $write(40,$y,'Average attendance compared with '.$comparison['start'].' to '.$comparison['end'],12,true);
                    $y-=20;
                    foreach ([40=>'Service',220=>'Selected (counts)',335=>'Last year (counts)',450=>'Change',508=>'Change %'] as $x=>$title) $write($x,$y,$title,9,true);
                    $y-=17;
                    $heading=false;
                }
                foreach ([220=>"$avg ($n)",335=>"$prior ($m)",450=>$delta,508=>$pct] as $x=>$text) $write($x,$y,$encode($text),9);
                foreach ($lines as $text) {
                    $write(40,$y,$text,9);
                    $y-=12;
                }
                $y-=9;
            }
            $y-=12;
        }
        foreach (['averages'=>'Average attendance by service','timeline'=>'Attendance by date'] as $key=>$title) {
            $values=$report[$key];
            if (!$values) continue;
            $peak=max(1,max(array_column($values,1)));
            $heading=true;
            foreach ($values as [$label,$value]) {
                $lines=explode("\n",wordwrap($encode($label),46,"\n",true));
                if ($y-12*count($lines)-($heading?24:0)<52) {
                    $new();
                    $heading=true;
                }
                if ($heading) {
                    $write(40,$y,$title,13,true);
                    $y-=23;
                    $heading=false;
                }
                if ($value>0) {
                    $width=round(174*$value/$peak,2);
                    $page.="0.28 0.25 0.67 rg 317 ".($y-1)." $width 9 re f\n";
                }
                $write(504,$y,$value??'Not recorded',9,true);
                foreach ($lines as $line) {
                    $write(40,$y,$line,9);
                    $y-=12;
                }
                $y-=9;
            }
            $y-=12;
        }
    } elseif ($report) {
        if (!$report['rows']) $write(40,$y,'No published positions match these filters.');
        foreach ($report['rows'] as $row) {
            if (!empty($report['workload'])) {
                $columns=[40=>[$row['name']."\n".$row['ministry'],28],219=>[$row['opportunities'],7],268=>[$row['scheduled'],7],
                    330=>[$row['share'],7],374=>[$row['gap'],7],412=>[$row['served'],7],458=>[$row['fills'],5],493=>[$row['status'],14]];
            } else {
            $date=day($row['date'])->format('M j, Y').' · '.clock_time($row['start']);
            $scheduled=$state['people'][$row['scheduled']]['name']??'Open position';
            $served=$state['people'][$row['served']]['name']??'—';
            $columns=[
                40=>[$date."\n".$state['services'][$row['service']]['name']."\n".$state['roles'][$row['role']],25],
                222=>[$scheduled.($row['absent']?"\nNo-show":''),17],
                344=>[$served.($row['arrival']?"\n".wp_date('g:i a',$row['arrival']):''),17],
                472=>[$row['status'],14]
            ];
            }
            $height=0;
            foreach ($columns as $x=>[$text,$limit]) {
                $columns[$x]=explode("\n",wordwrap($encode($text),$limit,"\n",true));
                $height=max($height,count($columns[$x]));
            }
            if ($y-12*$height<49) $new();
            for ($i=0;$i<$height;$i++) {
                if ($y<50) $new();
                foreach ($columns as $x=>$lines) {
                    if (!isset($lines[$i])) continue;
                    $warning=$lines[$i]==='No-show';
                    $write($x,$y,$lines[$i],9,$warning || ($x===40 && !$i),$warning?'0.65 0.24 0.08':'0.110 0.161 0.282');
                }
                $y-=12;
            }
            $page.="0.863 0.882 0.937 RG 40 ".($y+3)." m 572 ".($y+3)." l S\n";
            $y-=11;
        }
    } elseif (!$keys) $write(40,$y,'No services scheduled.');
    foreach ($keys as $key) {
        $e=$state['events'][$key];
        $heading=$encode(($e['live']?'Published':'Draft').'  |  '.event_title($state,$e));
        $lines=explode("\n",wordwrap($heading,69,"\n",true));
        $header=static function() use ($lines,&$y,$write) {
            foreach ($lines as $line) {
                $write(40,$y,$line,11,true);
                $y-=16;
            }
            $y-=5;
        };
        $required=54+16*count($lines)+21*count($e['slots']);
        if ($y<min(662,$required) && $y<662 && $key!==$keys[0]) $new();
        $header();
        foreach ($e['slots'] as $slot) {
            $role=explode("\n",wordwrap($encode($state['roles'][$slot['role']]),28,"\n",true));
            $name=explode("\n",wordwrap($encode($state['people'][$slot['who']]['name']??'OPEN'),43,"\n",true));
            $height=max(count($role),count($name));
            for ($line=0;$line<$height;$line++) {
                if ($y<54) { $new(); $header(); }
                $write(48,$y,$role[$line]??'',10);
                $write(255,$y,$name[$line]??'',10,false,$slot['who']?'0.110 0.161 0.282':'0.65 0.24 0.08');
                $y-=14;
            }
            $page.="0.863 0.882 0.937 RG 40 ".($y+7)." m 572 ".($y+7)." l S\n";
            $y-=7;
        }
        $y-=13;
    }
    $pages[]=$page;
    return letter_pdf($pages);
}

function letter_pdf($pages) {
    $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>''];
    foreach (['Helvetica','Helvetica-Bold'] as $font) $objects[]="<< /Type /Font /Subtype /Type1 /BaseFont /$font /Encoding /WinAnsiEncoding >>";
    $kids=[];
    foreach ($pages as $content) {
        $n=count($objects)+1;
        $kids[]="$n 0 R";
        $objects[]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.($n+1).' 0 R >>';
        $objects[]='<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
    }
    $objects[2]='<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';
    $pdf="%PDF-1.4\n";
    $count=count($objects)+1;
    $xref="xref\n0 $count\n0000000000 65535 f \n";
    foreach ($objects as $id=>$object) {
        $xref.=sprintf("%010d 00000 n \n",strlen($pdf));
        $pdf.="$id 0 obj\n$object\nendobj\n";
    }
    return $pdf.$xref."trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
}
