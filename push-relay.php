<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
function relay_signed($op,$packets=[]) {
    $body=wp_json_encode(['op'=>$op,'site'=>home_url('/'),'time'=>time(),'nonce'=>bin2hex(random_bytes(16)),'packets'=>$packets]);
    return ['body'=>$body,'signature'=>hash_hmac('sha256',$body,SERVIAM_RELAY_KEY)];
}
function relay_send($packets) {
    $tickets=[];
    if (!isset(native_push_config()['relay'])) return [];
    foreach (array_chunk($packets,12,true) as $batch) {
        if (transmission_paused() || !mobile_epoch()) break;
        $response=wp_remote_post('https://push.myserviam.org/v1/index.php',[
            'headers'=>['Content-Type'=>'application/json'],'timeout'=>12,'redirection'=>0,'limit_response_size'=>32768,
            'body'=>wp_json_encode(relay_signed('send',array_values($batch)))]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) continue;
        $result=json_decode(wp_remote_retrieve_body($response),true)['tickets']??null;
        if (!is_array($result) || !array_is_list($result) || count($result)!==count($batch)) continue;
        foreach (array_keys($batch) as $j=>$i) {
            if (is_array($result[$j])) $tickets[$i]=['provider'=>'apns']+$result[$j];
        }
    }
    return $tickets;
}
