<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const EXPORT_LABELS=['people'=>'ministers','roles'=>'ministries','services'=>'services','rules'=>'pre-assignments','schedule'=>'schedule','attendance'=>'attendance'];
const EXPORT_TYPES=['csv'=>'text/csv; charset=UTF-8','txt'=>'text/plain; charset=UTF-8','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

function export_picker($dataset,$filters=[],$scoped=false) {
    $formats=['csv'=>'CSV','xlsx'=>'Excel (.xlsx)','txt'=>'Text (.txt, tab-separated)'];
    if (in_array($dataset,['schedule','attendance'],true)) $formats=['pdf'=>'PDF']+$formats;
    $headcounts=$dataset==='attendance' && ($filters['report_view']??'')==='headcounts';
    if ($headcounts) $formats=['pdf'=>'PDF','xlsx'=>'Excel (.xlsx)'];
    if ($scoped) {
        portal_form('ministry_attendance_export',0);
        foreach (['from','to'] as $field) hidden($field,$GLOBALS['parish_context'][$field]);
    } else form('export');
    hidden('dataset',$dataset);
    foreach ($filters as $key=>$value) hidden($key,$value);
    echo '<span class="parish-export">';
    dropdown('format',$formats,array_key_first($formats));
    echo '<button class="button">Export '.esc_html($headcounts?'headcounts':(($filters['report_view']??'')==='workload'?'workload':EXPORT_LABELS[$dataset])).'</button></span></form>';
}

function export_rows($state,$dataset,$keys=[],$report=null) {
    $roles=$state['roles'];
    $people=$state['people'];
    $services=$state['services'];
    switch ($dataset) {
        case 'people':
            yield ['name','first_name','last_name','email','phone','family','ministries'];
            foreach ($people as $p) {
                $labels=array_map(fn($id)=>$roles[$id],$p['roles']);
                yield [$p['name'],$p['first_name']??'',$p['last_name']??'',$p['email'],$p['phone'],$p['family'],implode('|',$labels)];
            }
            break;
        case 'roles':
            yield ['Ministry','Active ministers','Inactive ministers'];
            foreach ($roles as $id=>$name) {
                $members=array_filter($people,fn($p)=>in_array($id,$p['roles'],true));
                $active=count(array_filter($members,fn($p)=>$p['active']));
                yield [$name,$active,count($members)-$active];
            }
            break;
        case 'services':
            yield ['Service','Pattern','Annual date','Seasonal months','Start','End','Ministry','Positions'];
            foreach ($services as $s) {
                $periods=service_years($s) ?: [$s];
                if (!empty($s['months'])) $periods[]=['season'=>implode(', ',$s['months']),'start'=>$s['alt_start'],'end'=>$s['alt_end'],'needs'=>$s['alt_needs']??$s['needs']];
                foreach ($periods as $period) foreach ($period['needs'] as $id=>$count) {
                    yield [$s['name'],empty($s['once'])?service_label($s):'Annual',$period['once']??'',$period['season']??'',$period['start'],$period['end'],$roles[$id],$count];
                }
            }
            break;
        case 'rules':
            yield ['Minister','Ministry','Service','Pattern','Weeks','From','Through','Status'];
            foreach ($state['rules']??[] as $r) {
                $weeks=array_map(fn($w)=>ORDINALS[$w],$r['weeks']);
                yield [rule_names($people,$r),$roles[$r['role']],service_label($services[$r['service']]),isset($r['teams'])?'Team rotation':RULE_PATTERNS[$r['pattern']],implode(', ',$weeks),$r['start'],$r['end'],$r['active']?'Active':'Paused'];
            }
            break;
        case 'schedule':
            yield ['Date','Start','End','Service','Ministry','Minister','Status'];
            foreach ($keys as $key) {
                $e=$state['events'][$key];
                foreach ($e['slots'] as $slot) {
                    yield [$e['date'],$e['start'],$e['end'],$services[$e['service']]['name'],$roles[$slot['role']],$people[$slot['who']]['name']??'Open',$e['live']?'Published':'Draft'];
                }
            }
            break;
        case 'attendance':
            if (!empty($report['workload'])) {
                yield WORKLOAD_HEADERS;
                foreach ($report['rows'] as $row) yield array_values($row);
                yield [];
                yield ['Period',$report['from'],$report['to']];
                break;
            }
            yield ['Date','Start','Service','Ministry','Scheduled','Actually served','Outcome','Fill-in','No-show'];
            foreach ($report['rows'] as $r) {
                yield [$r['date'],$r['start'],$services[$r['service']]['name'],$roles[$r['role']],$people[$r['scheduled']]['name']??'',$people[$r['served']]['name']??'',$r['status'],$r['fill']?'Yes':'No',$r['absent']?'Yes':'No'];
            }
            yield [];
            yield ['Report',$report['label']];
            foreach ($report['totals'] as $label=>$value) yield [$label,$value];
            break;
    }
}

// Protect spreadsheet users from formulas in text files, including leading whitespace.
function export_text($value) {
    $text=(string)$value;
    return preg_match("/^[\s\x{FEFF}]*[=+@'-]/u",$text) ? "'".$text : $text;
}

function delimited_export($rows,$separator) {
    $stream=fopen('php://temp','w+b');
    if ($separator===',') fwrite($stream,"\xEF\xBB\xBF");
    foreach ($rows as $row) {
        require_valid(fputcsv($stream,array_map(__NAMESPACE__.'\export_text',$row),$separator,'"','')!==false,'Unable to write the export.');
    }
    rewind($stream);
    $data=stream_get_contents($stream);
    fclose($stream);
    return $data;
}

function workbook_export($rows,$bars=[]) {
    require_valid(class_exists('\ZipArchive'),'Excel export requires PHP Zip. Choose CSV or TXT instead.');
    $path=wp_tempnam('parish.xlsx');
    require_valid($path,'Unable to create a temporary workbook.');
    $zip=new \ZipArchive();
    try {
        require_valid($zip->open($path,\ZipArchive::OVERWRITE|\ZipArchive::CREATE)===true,'Could not open the workbook.');
        $office='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relations='<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="'.$office.'/';
        $parts=[
            '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels'=>$relations.'officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml'=>'<workbook xmlns="'.$main.'" xmlns:r="'.$office.'"><sheets><sheet name="Parish" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels'=>$relations.'worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
        ];
        $xml='<worksheet xmlns="'.$main.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="9" width="24" customWidth="1"/></cols><sheetData>';
        foreach ($rows as $i=>$row) {
            $xml.='<row r="'.($i+1).'">';
            foreach ($row as $column=>$value) {
                $ref=chr(65+$column).($i+1);
                $xml.='<c r="'.$ref.'" ';
                if (is_int($value) || is_float($value)) $xml.='t="n"><v>'.$value.'</v></c>';
                else {
                    $text=htmlspecialchars((string)$value,ENT_XML1|ENT_QUOTES|ENT_DISALLOWED|ENT_SUBSTITUTE,'UTF-8');
                    $xml.='t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
                }
            }
            $xml.='</row>';
        }
        $xml.='</sheetData>';
        foreach ($bars as $index=>$range) {
            $xml.='<conditionalFormatting sqref="'.$range.'"><cfRule type="dataBar" priority="'.($index+1).'"><dataBar minLength="0" maxLength="100"><cfvo type="num" val="0"/><cfvo type="max"/><color rgb="FF8279DF"/></dataBar></cfRule></conditionalFormatting>';
        }
        $parts['xl/worksheets/sheet1.xml']=$xml.'</worksheet>';
        foreach ($parts as $name=>$body) require_valid($zip->addFromString($name,$body),'Unable to write the workbook.');
        require_valid($zip->close(),'Unable to finish the workbook.');
        $data=file_get_contents($path);
        require_valid($data!==false,'Unable to read the workbook.');
        return $data;
    } finally {
        unset($zip);
        wp_delete_file($path);
    }
}

function download_table($state,$keys,$from,$to) {
    $dataset=field('dataset');
    $format=field('format');
    require_valid(isset(EXPORT_LABELS[$dataset],EXPORT_TYPES[$format]),'Choose a supported export format.');
    $report=$dataset==='attendance'?selected_attendance_report($state,$from,$to):null;
    $rows=export_rows($state,$dataset,$keys,$report);
    $data=$format==='xlsx'?workbook_export($rows):delimited_export($rows,$format==='csv'?',':"\t");
    $suffix=in_array($dataset,['schedule','attendance'],true)?$from.'-to-'.$to:current_time('Y-m-d');
    nocache_headers();
    header('Content-Type: '.EXPORT_TYPES[$format]);
    header('Content-Disposition: attachment; filename="'.(!empty($report['workload'])?'workload':EXPORT_LABELS[$dataset]).'-'.$suffix.'.'.$format.'"');
    echo $data;
    exit;
}
