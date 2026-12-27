<?php
// Standalone regression test: no real WordPress, database, network or texts.
namespace {
    define('ABSPATH',__DIR__);
    function add_action(...$args) {}
    function add_filter(...$args) {}
    function add_shortcode(...$args) {}
    function update_option(...$args) {}
    function rest_url($path) {return 'https://example.test/wp-json/'.$path;}
    class WP_Error {
        public function __construct(public $code,public $message,public $data) {}
    }
    class WP_REST_Response {
        public function __construct(public $data,public $status=200) {}
    }
}
namespace ParishRoster {
    function normalized_phone($phone) {return preg_match('/^\+1[2-9]\d{9}$/D',$phone)?$phone:($phone===''?'':null);}
    function sms_enabled() {return true;}
    function twilio_config($key) {return ['ACCOUNT_SID'=>'AC'.str_repeat('a',32),'AUTH_TOKEN'=>'test-token','FROM'=>'','MESSAGING_SERVICE_SID'=>'MG'.str_repeat('b',32)][$key];}
    require dirname(__DIR__).'/communications.php';
    require dirname(__DIR__).'/sms-info.php';
    require dirname(__DIR__).'/twilio-webhooks.php';
    function verify($value,$label) {if (!$value) throw new \RuntimeException($label); echo "PASS $label\n";}
    $official=['Digits'=>'1234','To'=>'+18005551212','From'=>'+14158675310','Caller'=>'+14158675310','CallSid'=>'CA1234567890ABCDE'];
    verify(twilio_signature('https://example.com/myapp.php?foo=1&bar=2',$official,'12345')==='L/OH5YylLD5NRKLltdqwSvS0BnU=','Twilio published signature fixture');
    verify(twilio_signature('https://example.test',['From'=>['bad']],'secret')==='','reject nonscalar signed parameters');
    class Request {
        public $headers=['content-type'=>'application/x-www-form-urlencoded'];
        public function __construct(public $data,public $method='POST') {}
        public function get_method() {return $this->method;}
        public function get_header($key) {return $this->headers[$key]??null;}
        public function get_body_params() {return $this->data;}
        public function sign($kind) {$this->headers['x-twilio-signature']=twilio_signature(twilio_webhook_url($kind),$this->data,twilio_config('AUTH_TOKEN'));}
    }
    $phone='+12125550123';
    $data=['AccountSid'=>twilio_config('ACCOUNT_SID'),'MessagingServiceSid'=>twilio_config('MESSAGING_SERVICE_SID'),
        'From'=>$phone,'To'=>'+12125550124','MessageSid'=>'SM'.str_repeat('1',32),'OptOutType'=>'STOP','Body'=>'STOP'];
    $request=new Request($data);$request->sign('inbound');
    verify(twilio_webhook_authorize($request,'inbound')===true,'signed incoming callback accepted');
    $request->data['From']='+12125550125';
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'tampered phone rejected');
    $request=new Request($data);$request->data['MessagingServiceSid']='MG'.str_repeat('c',32);$request->sign('inbound');
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'another messaging service rejected even with valid signature');
    $request=new Request($data);$request->data['AccountSid']='AC'.str_repeat('c',32);$request->sign('inbound');
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'wrong account rejected');
    $request=new Request($data,'GET');$request->sign('inbound');
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'non-POST rejected');
    $request=new Request($data);
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'missing signature rejected');
    $request=new Request(['AccountSid'=>twilio_config('ACCOUNT_SID'),'MessageSid'=>'SM'.str_repeat('2',32),'MessageStatus'=>'delivered']);
    $request->sign('status');
    verify(twilio_webhook_authorize($request,'status')===true,'signed outgoing delivery callback accepted');
    verify(twilio_webhook_authorize($request,'inbound') instanceof \WP_Error,'status signature cannot authenticate inbound route');
    $minister=['phone'=>$phone,'active'=>true,'sms_opt_in'=>$phone,'notice_phone'=>$phone,
        'notice_modes'=>['reminders'=>'both','changes'=>'both','cover'=>'sms','groups'=>'email'],'muted_notices'=>[]];
    $other=$minister;$other['phone']='+12125550199';$other['sms_opt_in']=$other['notice_phone']=$other['phone'];
    $state=['people'=>[1=>$minister,2=>$minister,3=>$other]];
    twilio_withdraw_consent($state,$phone,'twilio_stop');
    foreach ([1,2] as $id) {
        $m=$state['people'][$id];
        verify(!isset($m['sms_opt_in'],$m['notice_phone']) && reminder_choice($m)==='email' && notice_choice($m,'changes')==='email'
            && notice_choice($m,'cover')==='off' && notice_choice($m,'groups')==='email','STOP withdraws all text consent; preserves non-text choices for profile '.$id);
        verify(count($m['sms_history'])===3 && count(array_filter($m['sms_history'],fn($h)=>$h['source']==='twilio_stop' && !$h['enabled']))===3,'STOP audit trail for profile '.$id);
    }
    verify($state['people'][3]===$other,'unrelated number unchanged');
    $snapshot=$state;
    twilio_withdraw_consent($state,$phone,'twilio_stop');
    verify($state===$snapshot,'repeated STOP does not duplicate consent history');
    twilio_withdraw_consent($state,$phone,'twilio_start');
    verify($state===$snapshot,'START does not re-enroll revoked profiles');
    verify(TWILIO_DELIVERY_STATES['delivered'][1]>TWILIO_DELIVERY_STATES['sent'][1]
        && TWILIO_DELIVERY_STATES['undelivered'][1]>TWILIO_DELIVERY_STATES['queued'][1],'terminal status priority prevents regression');
    verify(twilio_message_sid('SM'.str_repeat('a',32)) && !twilio_message_sid('MG'.str_repeat('a',32)),'message SID type validation');
    $request=new Request(array_replace($data,['OptOutType'=>'','Body'=>'Hello']));
    $result=twilio_inbound_webhook($request);
    verify($result->status===200 && $result->data==='<Response/>','unrelated reply ignored and empty TwiML returned');
}
