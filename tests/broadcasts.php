<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli' || !defined('ABSPATH')) exit;
(static function($s,$call,$t,$b,$token,&$messages) {
    $s['leaders'][1]=[8];
    $s['people'][8]['family']='demo';
    $s['events']['first']['slots'][0]['who']=8;
    foreach (['people'=>['8'],'roles'=>['1','2'],'families'=>['demo'],'services'=>['first'],'leaders'=>[],'all'=>[]] as $group=>$ids)
        verify_result(count(broadcast_targets($s,$group,$ids,'general'))===1,'Broadcast targets '.$group);
    $draft=['mode'=>'preview','group'=>'people','ids'=>['8'],'level'=>'emergency','title'=>'Church closed','body'=>'Use the parish office entrance.'];
    $preview=broadcast_review($s,$draft);
    $send=['mode'=>'send','confirm'=>'yes','emergency'=>'SEND']+$draft+$preview;
    $deny=static function($input) use ($s){
        try {broadcast_review($s,$input);} catch (\InvalidArgumentException $e){return true;}
        return false;
    };
    verify_result($deny(['emergency'=>'']+$send) && $deny(['body'=>'changed']+$send) && $deny(['title'=>str_repeat('a',61)]+$draft),'Broadcast review and emergency confirmation');
    $user=get_current_user_id();
    wp_set_current_user(0);
    verify_result($deny($send),'No unauthorized broadcasts');
    wp_set_current_user($user);
    update_option(PAUSE_OPTION,1,false);
    verify_result($deny($send),'Communications pause stops broadcasts');
    delete_option(PAUSE_OPTION);
    $s['people'][8]['muted_notices']=['changes'];
    verify_result(!broadcast_targets($s,'all',[],'emergency'),'Emergency opt-out');
    $s['people'][8]['muted_notices']=[];
    broadcast_review($s,$send);
    verify_result($deny($send) && count($messages)===1 && $messages[0]['to']===$token && $messages[0]['data']['type']==='announcement','One broadcast per device and no replay');
    $items=$call('inbox',200,$b,['profile'=>8,'news'=>true])['items'];
    verify_result(in_array($preview['id'],array_column($items,'id'),true) && !in_array($preview['id'],array_column($call('inbox',200,$t,['profile'=>7,'news'=>true])['items'],'id'),true),'Targeted inbox privacy');
    $receipt=[8,'fake',hash('sha256',$token),'Broadcast',$preview['id']];
    $mock=static fn($pre,$args,$url)=>str_ends_with($url,'/getReceipts')?
        ['response'=>['code'=>200],'body'=>wp_json_encode(['data'=>['ticket1'=>['status'=>'ok']]])]:$pre;
    add_filter('pre_http_request',$mock,99,3);
    push_receipts(['ticket1'=>$receipt]);
    remove_filter('pre_http_request',$mock,99);
    ob_start();
    broadcast_history();
    $html=ob_get_clean();
    verify_result(str_contains($html,'Church closed') && str_contains($html,'1 forwarded') && !str_contains($html,$token),'Broadcast history');
    $email=wp_get_current_user()->user_email;
    $s['accounts'][8]['code_email']=$email;
    $s['people'][8]['email']=$email;
    broadcast_review($s,['mode'=>'test','ids'=>['7']]+$draft);
    verify_result(count($messages)===2 && $messages[1]['to']===$token && str_starts_with($messages[1]['title'],'TEST'),'Self-test ignores selected audience');
    delete_option('sv_bfeed_'.broadcast_reader($s,8,8));
})($s,$call,$t,$b,$token,$messages);
