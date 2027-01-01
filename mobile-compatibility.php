<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const MOBILE_FEATURES=['family','schedule','position','devices','push_registration','account','availability','push_delivery','inbox','password','preferences','roster','calendar','availability_campaigns','support','privacy'];
const MOBILE_BASELINE='0.1.0';
const MOBILE_RECOMMENDED='0.23.0';

function mobile_version_valid($v) {
    return is_string($v) && preg_match('/^(?:0|[1-9][0-9]{0,4})(?:\.(?:0|[1-9][0-9]{0,4})){2}$/D',$v);
}

function mobile_policy() {
    $header=get_file_data(__DIR__.'/catholic-scheduler.php',['plugin'=>'Version']);
    return ['plugin'=>$header['plugin'],'api'=>1,'minimum'=>MOBILE_BASELINE,'recommended'=>MOBILE_RECOMMENDED];
}

function mobile_version_status($version,$policy) {
    if (!mobile_version_valid($version)) return 'Unknown';
    if (version_compare($version,$policy['minimum'],'<')) return 'Update required';
    return version_compare($version,$policy['recommended'],'<')?'Update recommended':'Current';
}

function mobile_compatibility_panel($state,$secure,$enabled) {
    require_once __DIR__.'/push-diagnostics.php';
    $policy=mobile_policy();
    $available=$secure && $enabled && !safe_mode();
    $api=!$secure?'HTTPS required':(!$enabled?'Disabled':(safe_mode()?'Paused in Safe Mode':'Enabled'));
    $providers=native_push_config();
    $push=isset($providers['relay'])?'Parish relay key configured':(isset($providers['apns'])?'Direct Apple delivery configured':'No native push sender configured');
    if (communications_paused()) $push.=' · Communications paused';
    echo '<h3>Mobile compatibility</h3><div class="card"><dl>';
    foreach (['Serviam plugin'=>$policy['plugin'],'Mobile API'=>'v'.$policy['api'].' · '.$api,
        'HTTPS'=>$secure?'Enabled':'Required','Minimum app version'=>$policy['minimum'],
        'Recommended app version'=>$policy['recommended'],'Push notifications'=>$push] as $label=>$value)
        echo '<dt><strong>'.esc_html($label).'</strong></dt><dd>'.esc_html($value).'</dd>';
    echo '</dl><p>Version requirements come with Serviam updates. Push delivery is checked separately in Dashboard → Push notification diagnostics.</p>';
    if ($available) echo '<p><button type="button" class="button" data-sv-check-api="'.esc_url(rest_url(MOBILE_NS.'/parish')).'" data-plugin="'.esc_attr($policy['plugin']).'" data-site="'.esc_attr(home_url('/')).'">Test parish connection</button> <span role="status">Check the public mobile API from this browser.</span></p>';
    $rows=$enabled?push_diagnostic_devices($state):[];
    $counts=['Update required'=>0,'Update recommended'=>0,'Unknown'=>0,'Current'=>0];
    $issues=[];
    foreach ($rows as $row) {
        $device=$row['device'];
        $version=$device['app_version']??'';
        $status=mobile_version_status($version,$policy);
        ++$counts[$status];
        if ($status!=='Current') $issues[]=[$row['name'],$device['name']??$device['platform']??'Device',$status==='Unknown'?'Unreported':$version,$status];
    }
    echo '<h4>Connected devices · '.count($rows).'</h4><p>Current · '.$counts['Current'].' &nbsp; Update recommended · '.$counts['Update recommended'].' &nbsp; Update required · '.$counts['Update required'].' &nbsp; Unknown · '.$counts['Unknown'].'</p>';
    if ($issues) {
        echo '<p>Last reported versions are shown. Older apps may only report a version when enabling notifications.</p><div style="overflow:auto"><table class="widefat"><thead><tr><th>Minister</th><th>Device</th><th>App</th><th>Status</th></tr></thead><tbody>';
        foreach ($issues as $cells) {
            echo '<tr>';
            foreach ($cells as $cell) echo '<td>'.esc_html($cell).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
}
