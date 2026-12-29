<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const PUSH_TYPES=['reminders','cover','changes','emergency'];

// Local, non-autoloaded history. Retry if another device marks items during delivery.
function mobile_inbox($epoch,$pid,$batch=[],$read=[]) {
    global $wpdb;
    $key='serviam_inbox_'.(int)$pid;
    $scope=hash('sha256',serialize([$epoch,production_mode()]));
    for ($attempt=0;$attempt<4;$attempt++) {
        $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s",$key));
        require_valid(!$wpdb->last_error);
        $data=json_decode((string)$raw,true);
        $items=($data['scope']??null)===$scope?$data['items']:[];
        $changed=false;
        foreach ($items as $i=>$item) {
            if (!$item['read'] && in_array($item['id'],$read,true)) {
                $items[$i]['read']=true;
                $changed=true;
            }
        }
        foreach ($batch as $identity=>$job) {
            $id=$job['reminder']?$identity:wp_generate_uuid4();
            if (in_array($id,array_column($items,'id'),true)) continue;
            array_unshift($items,['id'=>$id,'time'=>time(),'read'=>false]+
                array_intersect_key($job,array_flip(['type','title','body','date'])));
            $changed=true;
        }
        if (!$changed) return $items;
        $items=array_slice($items,0,50);
        $new=wp_json_encode(compact('scope','items'));
        require_valid($new!==false);
        $saved=$raw===null
            ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,%s,'no')",$key,$new))
            : $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",$new,$key,$raw));
        if ($saved===1) {
            wp_cache_delete($key,'options');
            return $items;
        }
    }
    throw new \InvalidArgumentException();
}

function push_binding($epoch,$id,$account) {
    return hash_hmac('sha256',serialize([$epoch,production_mode(),$id,$account['version']]),wp_salt('auth'));
}

// Only committed changes enter this request-local batch.
function push_event($state,$person,$kind,$event,$role=0,$lead=0) {
    if (!mobile_epoch() || communications_paused() || empty($state['people'][$person]['active'])) return;
    $type=in_array($kind,['assigned','released','rescheduled'],true)?'changes':$kind;
    if (!in_array($type,PUSH_TYPES,true)) return;
    $title=match($kind) {
        'reminders'=>'Assignment reminder','cover'=>'Substitute needed','emergency'=>'Service cancelled',
        'assigned'=>'New assignment','released'=>'Assignment released',default=>'Schedule changed'
    };
    $body=wp_strip_all_tags($state['services'][$event['service']]['name']??'Service').' · '.
        day($event['date'])->format('D, M j').' · '.clock_time($event['start']);
    if ($role) $body.=' · '.wp_strip_all_tags($state['roles'][$role]??'');
    $identity=hash('sha256',serialize([$person,$kind,$event['service'],$event['date'],$event['start'],$role,$lead]));
    $GLOBALS['serviam_push_jobs'][$identity]=['person'=>$person,'type'=>$type,'title'=>$title,'body'=>$body,
        'date'=>$event['date'],'month'=>substr($event['date'],0,7),'reminder'=>$kind==='reminders'];
    if (!has_action('shutdown',__NAMESPACE__.'\push_flush')) add_action('shutdown',__NAMESPACE__.'\push_flush',5);
}

function push_http($endpoint,$body) {
    if (transmission_paused() || !mobile_epoch()) return [];
    $headers=['Content-Type'=>'application/json','Accept'=>'application/json'];
    if (defined('SERVIAM_EXPO_ACCESS_TOKEN') && SERVIAM_EXPO_ACCESS_TOKEN)
        $headers['Authorization']='Bearer '.SERVIAM_EXPO_ACCESS_TOKEN;
    $response=wp_remote_post('https://exp.host/--/api/v2/push/'.$endpoint,[
        'headers'=>$headers,'timeout'=>8,'redirection'=>0,'body'=>wp_json_encode($body)]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) return [];
    $result=json_decode(wp_remote_retrieve_body($response),true);
    return is_array($result['data']??null)?$result['data']:[];
}

function push_invalid($ref) {
    [$id,$device,$digest]=$ref;
    [$state]=read_state();
    $account=$state['accounts'][$id]??null;
    if (empty($account['version']) || !mobile_epoch()) return;
    require_once __DIR__.'/mobile-api.php';
    $binding=push_binding(mobile_epoch(),$id,$account);
    [$devices,$previous]=mobile_devices($id,$binding);
    if (hash('sha256',$devices[$device]['push']??'')!==$digest) return;
    unset($devices[$device]['types'],$devices[$device]['push']);
    try { mobile_save_devices($id,$binding,$devices,$previous); } catch (\InvalidArgumentException $e) {}
}

function push_receipts($tickets) {
    if (!$tickets || !is_array($tickets)) return;
    $data=push_http('getReceipts',['ids'=>array_keys($tickets)]);
    foreach ($tickets as $ticket=>$ref) {
        if (($data[$ticket]['status']??'')==='error')
            log_delivery('Push','Device '.substr($ref[2],0,8),'Push receipt','Undelivered','The push provider rejected the notification.');
        if (($data[$ticket]['details']['error']??'')==='DeviceNotRegistered') push_invalid($ref);
    }
}

function push_flush() {
    global $wpdb;
    $jobs=$GLOBALS['serviam_push_jobs']??[];
    unset($GLOBALS['serviam_push_jobs']);
    $epoch=mobile_epoch();
    if (!$jobs || !$epoch || transmission_paused()) return;
    [$state]=read_state();
    $byPerson=[];
    foreach ($jobs as $key=>$job) {
        $p=$state['people'][$job['person']]??[];
        if (!empty($p['active']) && wants_notice($p,$job['type']==='emergency'?'changes':$job['type']))
            $byPerson[$job['person']][$key]=$job;
    }
    foreach ($byPerson as $pid=>$batch) {
        try { mobile_inbox($epoch,$pid,$batch); }
        catch (\InvalidArgumentException $e) { error_log('Serviam could not save mobile notifications.'); }
    }
    // One lookup for connected accounts for push delivery.
    $records=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM $wpdb->options WHERE option_name LIKE %s",
        $wpdb->esc_like('serviam_devices_').'%'));
    $messages=[];
    foreach ($records as $record) {
        $id=(int)substr($record->option_name,strlen('serviam_devices_'));
        $a=$state['accounts'][$id]??[];
        if (empty($a['active']) || empty($a['version']) || isset($a['temporary_until'])) continue;
        $stored=json_decode($record->option_value,true);
        if (($stored['binding']??'')!==push_binding($epoch,$id,$a)) continue;
        foreach ($stored['devices'] as $device=>$d) {
            if ($d['expires']<=time() || empty($d['push']) || empty($d['types'])) continue;
            foreach ($a['holders']??$a['people']??[] as $pid) foreach ($byPerson[$pid]??[] as $key=>$job) {
                if (!in_array($job['type'],$d['types'],true)) continue;
                $digest=hash('sha256',$d['push']);
                $dedup='sv_push_'.hash('sha256',$digest.$key);
                if ($job['reminder'] && get_transient($dedup)) continue;
                $messages[$dedup]=[['to'=>$d['push'],'title'=>'Serviam · '.$job['title'],'body'=>$job['body'],
                    'sound'=>'default','channelId'=>'serviam','priority'=>'high','ttl'=>$job['type']==='cover'?1800:3600,
                    'data'=>['type'=>$job['type'],'month'=>$job['month'],'profile'=>$pid,'site'=>home_url('/')]],
                    [$id,$device,$digest],$job['reminder']];
            }
        }
    }
    foreach (array_chunk($messages,100,true) as $batch) {
        $response=push_http('send',array_column($batch,0));
        $tickets=[];
        $i=0;
        foreach ($batch as $dedup=>[$message,$ref,$reminder]) {
            $ticket=$response[$i++]??[];
            if (($ticket['details']['error']??'')==='DeviceNotRegistered') push_invalid($ref);
            $accepted=($ticket['status']??'')==='ok' && !empty($ticket['id']);
            log_delivery('Push','Device '.substr($ref[2],0,8),$message['title'],$accepted?'Accepted':'Failed',
                $accepted?'Accepted by Expo. Device delivery is not confirmed.':'No acceptance from Expo.');
            if (!$accepted) continue;
            if ($reminder) set_transient($dedup,1,3*DAY_IN_SECONDS);
            $tickets[$ticket['id']]=$ref;
        }
        if ($tickets) wp_schedule_single_event(time()+900,'serviam_push_receipts',[$tickets]);
    }
}
