<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

require_once __DIR__.'/native-push.php';
require_once __DIR__.'/push-relay.php';

function push_preview($device,$title,$body,$urgent=false) {
    if (empty($device['privatePreview'])) return compact('title','body');
    return ['title'=>$urgent?'Serviam · Emergency alert':'Serviam',
        'body'=>'Open Serviam to view this notification.'];
}

const PUSH_TYPES=['reminders','cover','changes','emergency','announcement'];

function mobile_target($event,$role,$request='') {
    return hash('sha256',wp_json_encode([(string)$event['service'],$event['date'],$event['start'],(string)$role,$request]));
}

function mobile_bulletin_id($id,$item) {
    return 'news-'.hash('sha256',serialize([$id,$item['updated'],$item['title'],$item['body']]));
}

function mobile_news($state) {
    $news=[];
    foreach (bulletin_list($state,true) as $id=>$item) {
        $news[]=['id'=>mobile_bulletin_id($id,$item),'type'=>'announcement','time'=>(int)$item['updated'],
            'date'=>$item['start'],'title'=>$item['title'],'body'=>$item['body']];
        if (count($news)>=20) break;
    }
    return $news;
}

// Count the same capped feeds shown in the notification center. Only account
// holders receive alerts. A shared broadcast counts once per unread profile.
function mobile_badge($state,$epoch,$id,$known=[]) {
    $a=$state['accounts'][$id]??[];
    $total=0;
    $news=null;
    foreach (array_unique($a['holders']??$a['people']??[]) as $pid) {
        if (empty($state['people'][$pid]['active'])) continue;
        $items=$known[$pid]??mobile_inbox($epoch,$pid,[],[],
            array_merge(broadcast_news($state,$id,$pid),$news??=mobile_news($state)));
        foreach ($items as $item) if (empty($item['read'])) $total++;
    }
    return min(9999,$total);
}

// A badge lookup failure must never suppress delivery.
function push_badge($state,$epoch,$id,&$cache) {
    if (!isset($cache[$id])) {
        try { $cache[$id]=['badge'=>mobile_badge($state,$epoch,$id)]; }
        catch (\Throwable $e) { $cache[$id]=[]; }
    }
    return $cache[$id];
}

// Local, non-autoloaded history. Retry if another device marks items during delivery.
function mobile_inbox($epoch,$pid,$batch=[],$read=[],$news=[]) {
    global $wpdb;
    $key='serviam_inbox_'.(int)$pid;
    $scope=hash('sha256',serialize([$epoch,production_mode()]));
    for ($attempt=0;$attempt<4;$attempt++) {
        $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s",$key));
        require_valid(!$wpdb->last_error);
        $data=json_decode((string)$raw,true);
        $items=($data['scope']??null)===$scope?$data['items']:[];
        $changed=false;
        $seen=($data['scope']??null)===$scope?($data['seen']??[]):[];
        $newReads=array_diff(array_intersect(array_column($news,'id'),$read),$seen);
        if ($newReads) {
            $seen=array_slice(array_merge($newReads,$seen),0,80);
            $changed=true;
        }
        foreach ($items as $i=>$item) {
            if (!$item['read'] && in_array($item['id'],$read,true)) {
                $items[$i]['read']=true;
                $changed=true;
            }
        }
        foreach ($batch as $identity=>$job) {
            if ($job['type']==='announcement') continue;
            $id=$job['id']??($job['reminder']?$identity:wp_generate_uuid4());
            if (in_array($id,array_column($items,'id'),true)) continue;
            array_unshift($items,['id'=>$id,'time'=>time(),'read'=>false]+
                array_intersect_key($job,array_flip(['type','title','body','date','target','kind'])));
            $changed=true;
        }
        $items=array_slice($items,0,50);
        $result=$items;
        if ($news) {
            foreach ($news as $entry) $result[]=$entry+['read'=>in_array($entry['id'],$seen,true)];
            usort($result,static fn($a,$b)=>$b['time']<=>$a['time']);
            $result=array_slice($result,0,50);
        }
        if (!$changed) return $result;
        $new=wp_json_encode(compact('scope','items','seen'));
        require_valid($new!==false);
        $saved=$raw===null
            ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,%s,'no')",$key,$new))
            : $wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",$new,$key,$raw));
        if ($saved===1) {
            wp_cache_delete($key,'options');
            return $result;
        }
    }
    throw new \InvalidArgumentException();
}

function push_binding($epoch,$id,$account) {
    return hash_hmac('sha256',serialize([$epoch,production_mode(),$id,$account['version']]),wp_salt('auth'));
}

// Only committed changes enter this request-local batch.
function push_event($state,$person,$kind,$event,$role=0,$lead=0,$request='') {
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
    if ($request!=='') $identity=hash('sha256',$identity.$request);
    $GLOBALS['serviam_push_jobs'][$identity]=['person'=>$person,'type'=>$type,'title'=>$title,'body'=>$body,
        'id'=>$kind==='reminders'?$identity:wp_generate_uuid4(),'kind'=>$kind,
        'target'=>mobile_target($event,$role,$request),
        'date'=>$event['date'],'month'=>substr($event['date'],0,7),'reminder'=>$kind==='reminders'];
    if (!has_action('shutdown',__NAMESPACE__.'\push_flush')) add_action('shutdown',__NAMESPACE__.'\push_flush',5);
}

function push_bulletin($state,$id) {
    $item=$state['bulletins'][$id];
    if (!mobile_epoch() || communications_paused() || bulletin_status($item,current_time('Y-m-d'))!=='Live') return;
    $key=mobile_bulletin_id($id,$item);
    foreach ($state['people'] as $pid=>$person) {
        if (empty($person['active']) || !wants_notice($person,'groups')) continue;
        $GLOBALS['serviam_push_jobs'][$key.'-'.$pid]=['person'=>$pid,'id'=>$key,'type'=>'announcement',
            'title'=>'Parish announcement','body'=>'Open Serviam to read the announcement.',
            'month'=>substr($item['start'],0,7),'reminder'=>false];
    }
    if (!has_action('shutdown',__NAMESPACE__.'\push_flush')) add_action('shutdown',__NAMESPACE__.'\push_flush',5);
}

function push_http($endpoint,$body) {
    if (transmission_paused() || !mobile_epoch()) return [];
    if ($endpoint==='getReceipts') return expo_push_http($endpoint,$body);
    if ($endpoint!=='send') return [];
    $legacy=$direct=$relay=$tickets=[];
    foreach ($body as $i=>$packet) {
        $provider=push_provider($packet['to']);
        if ($provider==='Expo') $legacy[$i]=$packet;
        elseif ($provider==='relay') $relay[$i]=$packet;
        elseif ($provider) $direct[$i]=$packet;
    }
    if ($legacy) {
        $results=expo_push_http('send',array_values($legacy));
        foreach (array_keys($legacy) as $j=>$i) $tickets[$i]=$results[$j]??[];
    }
    if ($direct) $tickets+=native_push_send($direct,native_push_config());
    if ($relay) $tickets+=relay_send($relay);
    return $tickets;
}

function push_accepted_message($ticket) {
    return 'Accepted by '.(isset($ticket['provider'])?strtoupper($ticket['provider']):'Expo').'. Device delivery is not confirmed.';
}

function expo_push_http($endpoint,$body) {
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

function push_failure_reason($result) {
    return match($result['details']['error']??'') {
        'DeviceNotRegistered'=>'Device registration expired. Enable alerts again on the device.',
        'InvalidCredentials','MismatchSenderId'=>'Check the app’s push provider credentials.',
        'MessageTooBig'=>'The notification exceeded the provider size limit.',
        'MessageRateExceeded'=>'The provider rate limit was reached.',
        default=>'No confirmation from the push provider.'
    };
}

function mobile_test_push($id,$current,$device,$example='') {
    require_once __DIR__.'/mobile-api.php';
    if (transmission_paused()) return mobile_error('push_paused',503,'Parish communications are paused.');
    if (empty($device['push']) || empty($device['types']))
        return mobile_error('push_missing',409,'Enable alerts on this device first.');
    $key='serviam_test_push_'.$id;
    if (get_transient($key)) return mobile_error('push_wait',429,'Wait one minute between tests.');
    set_transient($key,1,60);
    $ref=[$id,$current,hash('sha256',$device['push'])];
    $title=$example!==''?'Serviam · TEST · '.$example:'Serviam · Test notification';
    $ticket=push_http('send',[['to'=>$device['push'],'title'=>$title,
        'body'=>$example!==''?'Practice alert only. No schedule changes or action needed.':'Push notifications are working on this device.','sound'=>'default',
        'channelId'=>'serviam','priority'=>'high','ttl'=>120]])[0]??[];
    $accepted=($ticket['status']??'')==='ok' && !empty($ticket['id']);
    $invalid=($ticket['details']['error']??'')==='DeviceNotRegistered';
    log_delivery('Push','Device '.substr($ref[2],0,8),$title,$accepted?'Accepted':'Failed',
        $accepted?push_accepted_message($ticket):push_failure_reason($ticket));
    if ($invalid) {
        push_invalid($ref);
        return mobile_error('push_missing',409,'Register this device again.');
    }
    if (!$accepted) return mobile_error('push_failed',502,'The push provider did not confirm the test.');
    if (!isset($ticket['provider'])) wp_schedule_single_event(time()+900,'serviam_push_receipts',[[$ticket['id']=>[...$ref,$title]]]);
    return ['accepted'=>true];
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
        if (isset($ref[4])) broadcast_receipt($ref[4],$ticket,$data[$ticket]['status']??'unknown');
        if (($data[$ticket]['status']??'')==='error')
            log_delivery('Push','Device '.substr($ref[2],0,8),$ref[3]??'Push receipt','Undelivered',push_failure_reason($data[$ticket]));
        elseif (($data[$ticket]['status']??'')==='ok')
            log_delivery('Push','Device '.substr($ref[2],0,8),$ref[3]??'Push receipt','Forwarded','Accepted by the device push service. Display is unconfirmed.');
        else log_delivery('Push','Device '.substr($ref[2],0,8),$ref[3]??'Push receipt','Unknown','No receipt was available at the scheduled check.');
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
        $category=match($job['type']){'emergency'=>'changes','announcement'=>'groups',default=>$job['type']};
        if (!empty($p['active']) && wants_notice($p,$category))
            $byPerson[$job['person']][$key]=$job;
    }
    foreach ($byPerson as $pid=>$batch) {
        if (!array_filter($batch,static fn($job)=>$job['type']!=='announcement')) continue;
        try { mobile_inbox($epoch,$pid,$batch); }
        catch (\InvalidArgumentException $e) { error_log('Serviam could not save mobile notifications.'); }
    }
    // One lookup for connected accounts for push delivery.
    $records=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM $wpdb->options WHERE option_name LIKE %s",
        $wpdb->esc_like('serviam_devices_').'%'));
    $badges=[];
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
                $messages[$dedup]=[push_badge($state,$epoch,$id,$badges)+push_preview($d,'Serviam · '.$job['title'],$job['body'],$job['type']==='emergency')+['to'=>$d['push'],
                    'sound'=>'default','channelId'=>'serviam','priority'=>'high','ttl'=>$job['type']==='cover'?1800:3600,
                    'data'=>['type'=>$job['type'],'month'=>$job['month'],'profile'=>$pid,'site'=>home_url('/'),'notification'=>$job['id']]],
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
                $accepted?push_accepted_message($ticket):push_failure_reason($ticket));
            if (!$accepted) continue;
            if ($reminder) set_transient($dedup,1,3*DAY_IN_SECONDS);
            if (!isset($ticket['provider'])) $tickets[$ticket['id']]=[...$ref,$message['title']];
        }
        if ($tickets) wp_schedule_single_event(time()+900,'serviam_push_receipts',[$tickets]);
    }
}
