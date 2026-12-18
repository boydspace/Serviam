<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function headcount_import_form($state) {
    $names=[];
    foreach ($state['services'] as $service) {
        if (!empty($service['track_headcount'])) $names[]=$service['name'];
    }
    if (!$names) return;
    echo '<details><summary class="button">Import historical attendance</summary>
        <p>Use one row per Mass on the first worksheet. Enter the date, local start time, tracked service name and attendance. Older dates do not need a schedule. The import covers the entire sheet regardless of the report filters.</p>';
    form('count_template');
    finish('Download Excel template');
    echo '<p>Use Excel dates and times or text such as <b>2025-01-05</b> and <b>8:00 AM</b>. Paste values only. Blank counts are skipped. Zero means nobody attended.</p>';
    form('count_import');
    echo '<label>Excel workbook (.xlsx, up to 2 MB and 5,000 entries)<input required type="file" name="counts_file" accept=".xlsx"></label>
        <label><input type="checkbox" name="replace_counts" value="1"> Replace existing counts that differ</label>';
    finish('Preview import',true);
    echo '</details>';
}

function count_template($state) {
    $rows=[['Date','Time','Service','Attendance','','Tracked service names']];
    foreach ($state['services'] as $s) {
        if (!empty($s['track_headcount'])) $rows[]=['','','','','',$s['name']];
    }
    $data=workbook_export($rows);
    nocache_headers();
    header('Content-Type: '.EXPORT_TYPES['xlsx']);
    header('Content-Disposition: attachment; filename="attendance-template.xlsx"');
    echo $data;
    exit;
}

// Read only the required workbook parts. Never extract paths or follow external links.
function count_xml($zip,$path,$limit) {
    $info=$zip->statName($path);
    require_valid($info && $info['size']>0 && $info['size']<=$limit,'Missing or oversized Excel data. Use the attendance template.');
    $xml=$zip->getFromName($path,$limit+1);
    require_valid($xml && !str_contains($xml,"\0") && stripos($xml,'<!DOCTYPE')===false,'Invalid worksheet XML.');
    $doc=new \DOMDocument();
    require_valid(@$doc->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT) && !$doc->doctype,'Could not read the Excel worksheet.');
    return $doc;
}

function count_excel_rows($path) {
    require_valid(class_exists('\ZipArchive') && class_exists('\DOMDocument'),'Excel import requires PHP Zip and DOM.');
    $zip=new \ZipArchive();
    require_valid($zip->open($path)===true,'Choose an unencrypted .xlsx workbook.');
    try {
        $book=count_xml($zip,'xl/workbook.xml',524288);
        $first=$book->getElementsByTagName('sheet')->item(0);
        $rid=$first?->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');
        $epoch=$book->getElementsByTagName('workbookPr')->item(0)?->getAttribute('date1904');
        $sheet='';
        foreach (count_xml($zip,'xl/_rels/workbook.xml.rels',262144)->getElementsByTagName('Relationship') as $rel) {
            if ($rid && $rel->getAttribute('Id')===$rid) $sheet=$rel->getAttribute('Target');
        }
        require_valid(preg_match('~^(?:/xl/)?worksheets/[a-zA-Z0-9_-]+\.xml$~D',$sheet),'Use a standard Excel worksheet as the first sheet.');
        $strings=[];
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            $shared=count_xml($zip,'xl/sharedStrings.xml',2097152);
            foreach ($shared->getElementsByTagName('si') as $s) $strings[]=$s->textContent;
            unset($shared);
        }
        $doc=count_xml($zip,str_starts_with($sheet,'/')?substr($sheet,1):'xl/'.$sheet,5242880);
        $rows=[];
        $header=false;
        foreach ($doc->getElementsByTagName('row') as $row) {
            $number=(int)$row->getAttribute('r');
            $cells=array_fill(0,4,'');
            foreach ($row->getElementsByTagName('c') as $cell) {
                if (!preg_match('/^([A-D])[0-9]+$/D',$cell->getAttribute('r'),$match)) continue;
                $type=$cell->getAttribute('t');
                require_valid(!$cell->getElementsByTagName('f')->length && !in_array($type,['e','b'],true),"Row $number contains a formula, error or checkbox. Paste values only.");
                $value=$type==='inlineStr'?$cell->textContent:($cell->getElementsByTagName('v')->item(0)?->textContent??'');
                if ($type==='s') {
                    require_valid(ctype_digit($value) && isset($strings[$value]),"Invalid text in row $number.");
                    $value=$strings[$value];
                }
                $cells[ord($match[1])-65]=trim($value);
            }
            if (!$header) {
                $header=array_map('strtolower',$cells)===['date','time','service','attendance'];
                continue;
            }
            if ($cells[3]==='' || strtolower($cells[3])==='not recorded') continue;
            require_valid(count($rows)<5000,'Import up to 5,000 counts at once.');
            $rows[]=[$number,...$cells];
        }
        require_valid($header && $rows,'Use Date, Time, Service and Attendance in columns A–D with at least one count.');
        return [$rows,in_array($epoch,['1','true'],true)];
    } finally {
        $zip->close();
    }
}

function count_date_time($date,$time,$epoch) {
    if (preg_match('/^\d{1,7}(?:\.0+)?$/D',$date)) {
        $serial=(int)$date;
        require_valid($epoch || $serial>60,'Invalid Excel date.');
        $date=day($epoch?'1904-01-01':'1899-12-30')->modify("+$serial days")->format('Y-m-d');
    } elseif (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D',$date,$m)) {
        $date=sprintf('%04d-%02d-%02d',$m[3],$m[1],$m[2]);
    }
    day($date);
    if (is_numeric($time)) {
        $minutes=(float)$time*1440;
        require_valid($minutes>=0 && round($minutes)<1440 && abs($minutes-round($minutes))<0.0001,'Use an Excel time or HH:MM.');
        $minutes=(int)round($minutes);
        $time=sprintf('%02d:%02d',intdiv($minutes,60),$minutes%60);
    } else {
        require_valid(preg_match('/^(\d{1,2}):([0-5]\d)(?::00)?\s*(am|pm)?$/iD',$time,$m),'Use HH:MM or a time like 8:00 AM.');
        $hour=(int)$m[1];
        require_valid(isset($m[3])?($hour>=1 && $hour<=12):$hour<=23,'Invalid hour.');
        if (isset($m[3])) $hour=$hour%12+(strtolower($m[3])==='pm'?12:0);
        $time=sprintf('%02d:%s',$hour,$m[2]);
    }
    return [$date,$time];
}

function count_import_plan($state,$path,$replace) {
    [$rows,$epoch]=count_excel_rows($path);
    $names=[];
    foreach ($state['services'] as $id=>$s) {
        if (!empty($s['track_headcount'])) $names[strtolower(trim($s['name']))][]=$id;
    }
    $seen=$changes=$errors=[];
    $now=current_time('Y-m-d H:i');
    $added=$updated=$skipped=0;
    $details='';
    foreach ($rows as [$number,$date,$time,$name,$value]) {
        try {
            [$date,$start]=count_date_time($date,$time,$epoch);
            require_valid($date.' '.$start<=$now,'This Mass has not started yet.');
            $matches=$names[strtolower($name)]??[];
            require_valid(count($matches)===1,'Use a unique tracked service name from the template.');
            require_valid(preg_match('/^[0-9]{1,6}(?:\.0+)?$/D',$value),'Enter a whole count from 0 to 999,999.');
            $service=$matches[0];
            $name=$state['services'][$service]['name'];
            $count=(int)$value;
            $record=compact('date','start','service','name','count');
            $key=headcount_id($record);
            require_valid(!isset($seen[$key]),'Duplicate Mass. Check row '.($seen[$key]??'').'.');
            $seen[$key]=$number;
            $old=$state['headcounts'][$key]['count']??null;
            if ($old!==null && (!$replace || $old===$count)) {
                $skipped++;
                $action=$old===$count?'Unchanged':'Keep '.$old;
            } else {
                $changes[$key]=$record;
                if ($old===null) {
                    $added++;
                    $action='Add';
                } else {
                    $updated++;
                    $action='Replace '.$old;
                }
            }
            $details.='<tr><td>'.$number.'</td><td>'.esc_html($date.' '.clock_time($start).' · '.$name).'</td><td>'.$count.'</td><td>'.$action.'</td></tr>';
        } catch (\InvalidArgumentException $ex) {
            $errors[]='Row '.$number.' · '.$ex->getMessage();
        }
    }
    require_valid(!$errors,count($errors)." row(s) need attention. Nothing saved.\n".implode("\n",array_slice($errors,0,20)));
    $report='<p>'.$added.' new · '.$updated.' replacements · '.$skipped.' skipped</p><div style="max-height:50vh;overflow:auto"><table class="widefat striped"><thead><tr><th>Row</th><th>Service</th><th>File count</th><th>Action</th></tr></thead><tbody>'.$details.'</tbody></table></div>';
    return compact('changes','report','added','updated','skipped');
}

function import_headcounts(&$state) {
    $file=$_FILES['counts_file']??[];
    require_valid(isset($_POST['_parish_json']) && ($file['error']??null)===UPLOAD_ERR_OK &&
        is_string($file['tmp_name']) && is_uploaded_file($file['tmp_name']) && $file['size']<=2097152 &&
        strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))==='xlsx','Choose an Excel .xlsx file up to 2 MB.');
    $plan=count_import_plan($state,$file['tmp_name'],!empty($_POST['replace_counts']));
    $action=management_nonce('count_import_'.hash('sha256',field('revision').serialize($plan['changes'])));
    if (!isset($_POST['count_token'])) {
        wp_send_json_success(['report'=>$plan['report'],'token'=>$plan['changes']?wp_create_nonce($action):'']);
    }
    require_valid($plan['changes'] && wp_verify_nonce(field('count_token'),$action),'Preview this spreadsheet again before importing.');
    $state['headcounts']=$plan['changes']+($state['headcounts']??[]);
    return 'Attendance imported. '.$plan['added'].' added, '.$plan['updated'].' updated, '.$plan['skipped'].' skipped. Select the imported dates to see the counts.';
}
