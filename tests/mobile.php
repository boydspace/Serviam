<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli' || !defined('ABSPATH')) exit;
(static function($s){
    [$orig]=read_state();
    $mode=get_option(MODE_OPTION);
    $https=$_SERVER['HTTPS']??null;
    $call=static function($route,$status,$token='',$data=null,$query=[]) {
        $request=new \WP_REST_Request($data===null?'GET':'POST','/'.MOBILE_NS.'/'.$route);
        $request->set_query_params($query);
        if ($data!==null) {
            $request->set_header('Content-Type','application/json');
            $request->set_body(wp_json_encode($data));
        }
        if ($token) $request->set_header('Authorization','Bearer '.$token);
        $result=rest_do_request($request);
        verify_result($result->get_status()===$status,"Mobile $route $status received ".$result->get_status().' '.($result->get_data()['code']??''));
        return $result->get_data();
    };
    try {
        $_SERVER['HTTPS']='on';
        update_option(MODE_OPTION,'live:mobile-test',false);
        $event=reset($s['events']);
        $event['live']=true;
        $event['slots']=[['role'=>1,'who'=>7,'manual'=>true],['role'=>2,'who'=>0,'manual'=>false]];
        $event['invites']=[2=>coverage_record('invite')];
        $s['events']=['first'=>$event,'draft'=>['live'=>false]+$event];
        $notice=['title'=>'Choir practice','body'=>'Meet in church','start'=>'2020-01-01','end'=>'','pinned'=>false,'updated'=>1,'status'=>'published','emailed'=>'private'];
        $s['bulletins']=[$notice,['status'=>'draft']+$notice,['end'=>'2020-01-02']+$notice,['start'=>'2099-01-01']+$notice];
        $pass=wp_generate_password(20);
        $s['accounts']=[];
        foreach ([7,8,9] as $id) $s['accounts'][$id]=['active'=>true,'people'=>[$id],'roles'=>[],'login'=>'member'.$id,'hash'=>password_hash($pass,PASSWORD_DEFAULT),'version'=>wp_generate_uuid4()];
        $s['accounts'][9]['temporary_until']=time()+60;
        $s['people'][9]['family']=$s['people'][7]['family']='123';
        $s['family_types']=[7=>['family'=>'123','type'=>'parent'],9=>['family'=>'123','type'=>'child']];
        update_option(OPTION,$s,false);
        $call('parish',503);
        update_option(MOBILE_OPTION,['epoch'=>'test','site'=>home_url('/')],false);
        $parish=$call('parish',200);
        verify_result(!str_contains(wp_json_encode($parish),'member7'),'Mobile discovery contains no login');
        $call('me',401);
        $login=['login'=>'member7','password'=>$pass,'platform'=>'ios','device'=>'Test iPad'];
        $call('login',401,'',['password'=>'wrong']+$login);
        $call('login',403,'',['login'=>'member9']+$login);
        $first=$call('login',200,'',$login);
        $t=$first['token'];
        $b=$call('login',200,'',['login'=>'member8','platform'=>'android']+$login)['token'];
        verify_result(count($call('me',200,$t)['profiles'])===2,'Mobile parent and child');
        $calendar=['op'=>'create','profile'=>7];
        $call('calendar',401,'',$calendar);
        $call('calendar',403,$b,$calendar);
        $call('calendar',400,$t,['op'=>'unknown']+$calendar);
        verify_result($call('calendar',200,$t,['op'=>'read']+$calendar)['url']===null,'Calendar read creates no link');
        $feed=$call('calendar',200,$t,$calendar);
        verify_result($feed===$call('calendar',200,$t,$calendar),'Calendar creation preserves existing subscriptions');
        [$fresh]=read_state();
        $secret=subscription_key($fresh['accounts'][7],7);
        $ical=subscription_data($fresh,$secret);
        verify_result($feed['url']===subscription_url($secret) && substr_count($ical,'BEGIN:VEVENT')===1,'Calendar link matches website and skips drafts');
        $fresh['events']['first']['slots'][0]['who']=8;
        verify_result(!str_contains(subscription_data($fresh,$secret),'BEGIN:VEVENT'),'Calendar removes covered assignments');
        $revoke=['op'=>'revoke','revision'=>$feed['revision']]+$calendar;
        $call('calendar',409,$t,['revision'=>'old']+$revoke);
        $call('calendar',200,$t,$revoke);
        [$fresh]=read_state();
        verify_result(subscription_data($fresh,$secret)===null,'Calendar revocation invalidates feed');
        $news=$call('me',200,$t)['announcements'];
        verify_result(count($news)===1 && $news[0]['title']==='Choir practice' && !isset($news[0]['emailed']),'Only live announcements and display fields on mobile');
        $call('schedule',403,$b,null,['profile'=>7]);
        $read=['action'=>'read','profile'=>7];
        [$beforeCampaigns]=read_state();
        $withCampaigns=$beforeCampaigns;
        $campaign=['name'=>'Spring','from'=>'2031-03-01','to'=>'2031-05-31','deadline'=>'2031-02-01',
            'roles'=>$withCampaigns['people'][7]['roles'],'audience'=>[7=>true],'status'=>'active','responses'=>[]];
        $withCampaigns['availability_campaigns']=['spring'=>$campaign,'another'=>$campaign,
            'late'=>['deadline'=>'2001-01-01']+$campaign,'closed'=>['status'=>'closed']+$campaign,
            'draft'=>['status'=>'draft']+$campaign,'other'=>['audience'=>[8=>true]]+$campaign];
        update_option(OPTION,$withCampaigns,false);
        $requests=$call('availability',200,$t,$read);
        verify_result(array_column($requests['campaigns'],'key')===['spring','another'] &&
            count($call('me',200,$t)['profiles'][0]['campaigns'])===2 &&
            !$call('availability',200,$t,['profile'=>9]+$read)['campaigns'],'Mobile campaigns respect audience, deadlines and family profiles');
        $reply=['action'=>'save','confirm'=>['spring'],'ranks'=>array_column($requests['services'],'rank')]+$requests;
        $call('availability',403,$b,$reply);
        $call('availability',409,$t,['confirm'=>['other']]+$reply);
        $call('availability',400,$t,['dates'=>[$event['date']]]+$reply);
        [$unchanged]=read_state();
        verify_result(!$unchanged['availability_campaigns']['spring']['responses'],'Rejected availability does not confirm campaign');
        $call('availability',200,$t,$reply);
        $call('availability',409,$t,$reply);
        [$answered]=read_state();
        verify_result(isset($answered['availability_campaigns']['spring']['responses'][7]) &&
            !$answered['availability_campaigns']['another']['responses'] && $answered['people']===$unchanged['people'],'Campaign confirmation without changed dates');
        $again=$call('availability',200,$t,$read);
        $call('availability',200,$t,['stamp'=>$again['stamp'],'confirm'=>['another'],'dates'=>['2031-03-05']]+$reply);
        [$answered]=read_state();
        verify_result(isset($answered['availability_campaigns']['another']['responses'][7]) &&
            $answered['people'][7]['away']===['2031-03-05'],'Mobile campaign response and dates saved together');
        update_option(OPTION,$beforeCampaigns,false);
        $call('availability',403,$b,$read);
        $call('availability',200,$t,['profile'=>9]+$read);
        $av=$call('availability',200,$t,$read);
        $ranks=array_column($av['services'],'rank');
        $ranks[0]=1;
        $save=['action'=>'save','stamp'=>$av['stamp'],'dates'=>['2031-03-04'],'ranks'=>$ranks,
            'rules'=>[['pattern'=>'monthly','from'=>'2031-03-01','to'=>'','days'=>[0],'weeks'=>[2],'except'=>['2031-03-09']]]]+$read;
        $call('availability',403,$b,$save);
        $call('availability',400,$t,['dates'=>[$event['date']]]+$save);
        $call('availability',400,$t,['rules'=>[['pattern'=>'bad']]]+$save);
        $call('availability',400,$t,['ranks'=>[99]+$ranks]+$save);
        $call('availability',200,$t,$save);
        $call('availability',409,$t,$save);
        $after=$call('availability',200,$t,$read);
        verify_result($after['dates']===$save['dates'] && $after['rules'][0]['except']===['2031-03-09'] &&
            $after['services'][0]['rank']===1,'Mobile availability round trip');
        $q=['month'=>'2030-01'];
        $positions=fn($token,$view)=>$call('schedule',200,$token,null,['view'=>$view]+$q)['positions'];
        $mine=$positions($t,'mine');
        verify_result(count($mine)===1 && $mine[0]['event']==='first','Mobile published schedule only');
        $call('position',403,$b,['action'=>'request']+$mine[0]);
        $call('position',200,$t,['action'=>'confirm']+$mine[0]);
        $token='ExpoPushToken[example_mobile_1234]';
        $call('push',400,$b,['token'=>$token,'types'=>['unknown']]);
        $call('push',200,$b,['token'=>$token,'types'=>PUSH_TYPES,'app_version'=>'0.10.5']);
        $messages=[];
        $intercept=static function($pre,$args,$url) use (&$messages) {
            if ($url!=='https://exp.host/--/api/v2/push/send') return $pre;
            $response=[];
            foreach (json_decode($args['body'],true) as $message) {
                $messages[]=$message;
                $response[]=['status'=>'ok','id'=>'ticket'.count($messages)];
            }
            return ['response'=>['code'=>200],'body'=>wp_json_encode(['data'=>$response])];
        };
        add_filter('pre_http_request',$intercept,99,3);
        $call('push-test',401,'',[]);
        $call('push-test',409,$t,[]);
        $call('push-test',400,$b,['token'=>$token]);
        verify_result($call('push-test',200,$b,[])['accepted'],'Expo accepted test');
        $call('push-test',429,$b,[]);
        verify_result(count($messages)===1 && $messages[0]['to']===$token && !isset($messages[0]['data']),'Only current device receives test');
        $rows=push_diagnostic_devices($s);
        $target=array_key_first(array_filter($rows,fn($r)=>$r['id']===8 && $r['choices']));
        ob_start();
        push_diagnostic_html($rows);
        $panel=ob_get_clean();
        verify_result($target && str_contains($panel,'0.10.5') && !str_contains($panel,$token) && !str_contains($panel,$rows[$target]['key']),'Private device diagnostics');
        delete_transient('serviam_test_push_8');
        $user=get_current_user_id();
        wp_set_current_user(0);
        push_diagnostic_test($rows,$target,'cover');
        wp_set_current_user($user);
        push_diagnostic_test($rows,$target,'unknown');
        update_option(PAUSE_OPTION,1,false);
        push_diagnostic_test($rows,$target,'cover');
        delete_option(PAUSE_OPTION);
        verify_result(count($messages)===1,'Push diagnostics reject unauthorized, invalid and paused tests');
        foreach (array_keys(PUSH_EXAMPLES) as $type) {
            delete_transient('serviam_test_push_8');
            $outcome=push_diagnostic_test($rows,$target,$type);
            verify_result(str_contains($outcome,'Expo accepted') && end($messages)['to']===$token && str_contains(end($messages)['title'],'TEST'),'Practice alert '.$type);
        }
        verify_result(count($messages)===6,'One device per practice alert');
        $messages=[];
        require __DIR__.'/broadcasts.php';
        $messages=[];
        $call('position',200,$t,['action'=>'request']+$mine[0]);
        push_flush();
        verify_result(count($messages)===1 && $messages[0]['data']['type']==='cover' && $messages[0]['to']===$token,'Push reaches eligible substitute');
        foreach (['assigned','emergency','reminders'] as $kind) push_event($s,8,$kind,$event,1);
        push_event($s,7,'assigned',$event,1);
        push_flush();
        verify_result(array_column(array_column($messages,'data'),'type')===['cover','changes','emergency','reminders'],'Push categories and device isolation');
        $call('inbox',403,$t,['profile'=>8]);
        $inbox=$call('inbox',200,$b,['profile'=>8])['items'];
        verify_result(array_column($inbox,'type')===['reminders','emergency','changes','cover'],'Newest mobile alerts first');
        $seen=$call('inbox',200,$b,['profile'=>8,'read'=>[$inbox[0]['id']]])['items'];
        verify_result($seen[0]['read'] && !$seen[1]['read'],'Read one notification');
        verify_result(count($call('inbox',200,$t,['profile'=>7])['items'])===1,'Inbox works without a push token');
        push_event($s,8,'reminders',$event,1);
        push_flush();
        $call('push',200,$b,['token'=>$token,'types'=>['cover']]);
        $seen=$call('inbox',200,$b,['profile'=>8,'read'=>array_column($inbox,'id')])['items'];
        verify_result(count($seen)===4 && !in_array(false,array_column($seen,'read'),true),'Reminder deduplication and mark all read');
        push_event($s,8,'assigned',$event,1);
        push_flush();
        update_option(PAUSE_OPTION,1,false);
        push_event($s,8,'cover',$event,1);
        push_flush();
        delete_option(PAUSE_OPTION);
        $bad=static fn($pre,$args,$url)=>str_ends_with($url,'/getReceipts')?
            ['response'=>['code'=>200],'body'=>wp_json_encode(['data'=>['bad'=>['status'=>'error','details'=>['error'=>'DeviceNotRegistered']]]])]:$pre;
        add_filter('pre_http_request',$bad,99,3);
        $device=array_values(array_filter($call('devices',200,$b)['devices'],fn($d)=>$d['current']))[0]['id'];
        push_receipts(['bad'=>[8,$device,hash('sha256',$token)]]);
        verify_result(!$call('me',200,$b)['push']['types'],'Invalid push registration retired');
        remove_filter('pre_http_request',$bad,99);
        $call('push',200,$b,['token'=>$token,'types'=>['cover']]);
        $call('push',200,$b,['token'=>'']);
        push_event($s,8,'cover',$event,1);
        push_flush();
        verify_result(count($messages)===4,'Push opt-out and duplicate suppression');
        remove_filter('pre_http_request',$intercept,99);
        $call('position',409,$t,['action'=>'request']+$mine[0]);
        $call('position',200,$t,['action'=>'withdraw']+$positions($t,'mine')[0]);
        $call('position',200,$t,['action'=>'request']+$positions($t,'mine')[0]);
        [$choice]=read_state();
        unset($choice['events']['first']['invites']);
        $choice['people'][8]['preferences']['by_role'][2][$event['service']]=0;
        $choice['people'][8]['preferences']['by_role'][1][$event['service']]=0;
        verify_result(!can_cover($choice,8,'first',0,[]) && can_volunteer($choice,8,'first',0,[]),'Voluntary substitute coverage outside preferences without expanding outreach');
        update_option(OPTION,$choice,false);
        verify_result(!can_cover($choice,8,'first',1,[]) && can_volunteer($choice,8,'first',1,[]),'Volunteer outside scheduling preferences without invitation');
        $open=$positions($b,'openings');
        verify_result(count($open)===2,'Mobile qualified substitute and signup');
        $call('position',200,$b,['action'=>'cover']+$open[0]);
        $call('position',200,$b,['action'=>'signup']+$open[1]);
        $call('push',200,$t,['token'=>'ExpoPushToken[example_test_1234]']);
        verify_result(!str_contains(wp_json_encode($call('devices',200,$t)),'example_test'),'Mobile push token private');
        $other=$call('login',200,'',$login);
        $call('revoke',200,$other['token'],['device'=>$first['device']]);
        $call('me',401,$t);
        $call('logout',200,$other['token'],[]);
        $call('me',401,$other['token']);
        verify_result($call('me',200,$b)['account']['owner']===8,'Account belongs to login');
        $edit=['action'=>'email','current'=>$pass,'value'=>'mobile-update@example.test'];
        $call('account',400,$b,['current'=>'wrong']+$edit);
        $call('account',400,$b,['profile'=>7]+$edit);
        $capture=static function($result,$mail) use (&$code) {
            if (preg_match('/\b\d{6}\b/',wp_strip_all_tags($mail['message']),$match)) $code=$match[0];
            return true;
        };
        add_filter('pre_wp_mail',$capture,99,2);
        foreach (['email'=>'mobile-update@example.test','phone'=>'+12025550193'] as $field=>$value) {
            $code=null;
            $response=$call('account',200,$b,compact('value')+['action'=>$field,'current'=>$pass]);
            verify_result($response['via']==='email' && $code,'Mobile confirmation delivered');
            $call('account',400,$b,['action'=>'confirm','value'=>'bad']);
            $call('account',200,$b,['action'=>'confirm','value'=>$code]);
            $call('me',401,$b);
            $b=$call('login',200,'',['login'=>$value]+$login)['token'];
            verify_result($call('me',200,$b)['account'][$field]===$value,'Verified login changed');
        }
        remove_filter('pre_wp_mail',$capture,99);
        $new=wp_generate_password(20);
        $call('account',400,$b,['action'=>'password','current'=>$pass,'value'=>$pass]);
        $call('account',200,$b,['action'=>'password','current'=>$pass,'value'=>$new]);
        $call('me',401,$b);
        $b=$call('login',200,'',['login'=>'mobile-update@example.test','password'=>$new]+$login)['token'];
        update_option(MODE_OPTION,'safe:test',false);
        $call('me',503,$b);
        update_option(MODE_OPTION,'live:mobile-test',false);
        update_option(MOBILE_OPTION,['site'=>home_url('/'),'epoch'=>'reset'],false);
        $call('me',401,$b);
    } finally {
        if ($https===null) unset($_SERVER['HTTPS']); else $_SERVER['HTTPS']=$https;
        delete_option(MOBILE_OPTION);
        foreach ([7,8,9] as $id) delete_option('serviam_devices_'.$id);
        update_option(OPTION,$orig,false);
        if ($mode===false) delete_option(MODE_OPTION); else update_option(MODE_OPTION,$mode,false);
    }
})($state);

