<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function reminder_schedule($state) {
    return $state['reminder_schedule']??[1=>['time'=>'','email_only'=>false]];
}

function reminder_fields($state) {
    $schedule=reminder_schedule($state);
    $days=array_keys($schedule);
    $options=[0=>'Off',1=>'1 day before'];
    for ($i=2;$i<=30;$i++) $options[$i]="$i days before";
    echo '<fieldset class="serviam-times"><legend>When to send reminders</legend>';
    echo '<p>Choose up to three days. Leave a time blank to use the service start time. Serviam checks hourly and sends on the first check after the chosen time in '.esc_html(wp_timezone_string()).'.</p>';
    for ($i=0;$i<3;$i++) {
        $day=$days[$i]??0;
        $row=$schedule[$day]??[];
        echo '<div class="line"><label>Reminder '.($i+1);
        dropdown("lead[$i]",$options,$day);
        echo '</label>';
        input('Send at',"at[$i]",$row['time']??'','time');
        echo '<label>Delivery';
        dropdown("email_only[$i]",[0=>'Use minister preference',1=>'Email only'],(int)($row['email_only']??false));
        echo '</label></div>';
    }
    echo '<p>For a weekly heads-up and a final reminder, choose 7 days before and 1 day before. Email-only reminders skip ministers without an email address.</p></fieldset>';
}

function posted_reminders() {
    $rows=[];
    for ($i=0;$i<3;$i++) {
        $day=$_POST['lead'][$i]??0;
        if (!$day) continue;
        require_valid(is_numeric($day) && (string)(int)$day===(string)$day && $day>=1 && $day<=30,'Choose a reminder from 1 to 30 days before service.');
        require_valid(!isset($rows[$day]),'Choose a different day for each reminder.');
        $time=$_POST['at'][$i]??'';
        require_valid(is_string($time) && ($time==='' || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)),'Choose a valid reminder time.');
        $rows[$day]=['time'=>$time,'email_only'=>!empty($_POST['email_only'][$i])];
    }
    require_valid($rows || empty($_POST['reminders']),'Choose at least one reminder day.');
    krsort($rows,SORT_NUMERIC);
    return $rows;
}

// Work in parish calendar days so a daylight-saving change keeps the local hour.
// Skip elapsed advance notices. A missed day-before check can still run before service.
function due_reminder($schedule,$event,$now) {
    $day=new \DateTimeImmutable($event['date'],$now->getTimezone());
    $today=$now->setTime(0,0);
    $days=(int)$today->diff($day)->format('%r%a');
    if ($days===0 && $event['start']>$now->format('H:i') && isset($schedule[1])) return 1;
    if (!isset($schedule[$days])) return null;
    $time=$schedule[$days]['time']?:$event['start'];
    return $now->format('H:i')>=$time?$days:null;
}

function reminder_history($slot) {
    $sent=$slot['reminded']??[];
    return is_array($sent)?$sent:[1=>$sent];
}
