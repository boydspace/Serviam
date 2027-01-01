<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Only enable direct delivery on a trusted sender. Never distribute keys with the plugin.
function native_push_config() {
    static $config;
    if (isset($config)) return $config;
    $config=[];
    if (defined('SERVIAM_RELAY_KEY') && is_string(SERVIAM_RELAY_KEY) && preg_match('/^[a-f0-9]{64}$/D',SERVIAM_RELAY_KEY))
        $config['relay']=true;
    if (!function_exists('curl_multi_init') || !function_exists('openssl_sign')) return [];
    if (defined('SERVIAM_APNS_PEM') && is_file(SERVIAM_APNS_PEM) && is_readable(SERVIAM_APNS_PEM)
        && defined('CURL_VERSION_HTTP2') && (curl_version()['features'] & CURL_VERSION_HTTP2)) {
        $pem=file_get_contents(SERVIAM_APNS_PEM);
        $cert=openssl_x509_parse($pem);
        $password=defined('SERVIAM_APNS_PASSWORD')?SERVIAM_APNS_PASSWORD:'';
        $key=openssl_pkey_get_private($pem,$password);
        if ($key && $cert && ($cert['subject']['UID']??'')==='org.myserviam.mobile'
            && $cert['validFrom_time_t']<=time() && $cert['validTo_time_t']>time()
            && openssl_x509_check_private_key($pem,$key))
            $config['apns']=['pem'=>SERVIAM_APNS_PEM,'password'=>$password];
    }
    if (defined('SERVIAM_FCM_JSON') && is_file(SERVIAM_FCM_JSON) && is_readable(SERVIAM_FCM_JSON)) {
        $account=json_decode(file_get_contents(SERVIAM_FCM_JSON),true);
        if (($account['type']??'')==='service_account' && preg_match('/^[a-z0-9-]+$/D',$account['project_id']??'')
            && is_email($account['client_email']??'') && openssl_pkey_get_private($account['private_key']??''))
            $config['fcm']=$account;
    }
    return $config;
}

function push_provider($token) {
    if (preg_match('/^relay:[a-f0-9]{64}$/D',$token)) return 'relay';
    if (preg_match('/^Expo(nent)?PushToken\[[a-zA-Z0-9_-]{10,180}\]$/D',$token)) return 'Expo';
    if (preg_match('/^apns:(?:[a-f0-9]{2}){16,128}$/D',$token)) return 'apns';
    if (preg_match('/^fcm:[A-Za-z0-9_:-]{32,4096}$/D',$token)) return 'fcm';
    return '';
}

function push_token_allowed($token,$platform,$providers) {
    if (!is_string($token)) return false;
    $provider=push_provider($token);
    return $token==='' || $provider==='Expo' || (isset($providers[$provider])
        && ($provider==='fcm'?'android':'ios')===$platform);
}

function fcm_access($account) {
    static $access;
    if (isset($access)) return $access;
    $access='';
    $url='https://oauth2.googleapis.com/token';
    $encode=static fn($s)=>rtrim(strtr(base64_encode($s),'+/','-_'),'=');
    $now=time();
    $jwt=$encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(wp_json_encode([
        'iss'=>$account['client_email'],'aud'=>$url,'iat'=>$now,'exp'=>$now+3600,
        'scope'=>'https://www.googleapis.com/auth/firebase.messaging']));
    if (!openssl_sign($jwt,$sig,$account['private_key'],OPENSSL_ALGO_SHA256)) return '';
    $response=wp_remote_post($url,['redirection'=>0,'timeout'=>8,'body'=>[
        'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt.'.'.$encode($sig)]]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) return '';
    $token=json_decode(wp_remote_retrieve_body($response),true)['access_token']??'';
    if (is_string($token) && preg_match('/^[!-~]+$/D',$token)) $access=$token;
    return $access;
}

function native_payload($provider,$packet) {
    $data=$packet['data']??(object)[];
    $badge=$packet['badge']??null;
    $valid=is_int($badge) && $badge>=0 && $badge<=9999;
    if ($provider==='apns') return ['aps'=>['alert'=>['title'=>$packet['title'],'body'=>$packet['body']],
        'sound'=>'default']+($valid?['badge'=>$badge]:[]),'body'=>$data];
    // Data-only FCM messages let the Android client handle foreground and background taps alike.
    return ['message'=>['token'=>substr($packet['to'],4),'android'=>[
        'priority'=>$packet['priority']==='high'?'HIGH':'NORMAL','ttl'=>$packet['ttl'].'s',
        'restricted_package_name'=>'org.myserviam.mobile'],
        'data'=>['title'=>$packet['title'],'message'=>$packet['body'],'body'=>wp_json_encode($data),
            'sound'=>'default','channelId'=>'serviam']+($valid?['badge'=>(string)$badge]:[])]];
}

function native_ticket($provider,$status,$body) {
    $result=json_decode($body,true);
    if ($status===200 && ($provider==='apns' || !empty($result['name'])))
        return ['provider'=>$provider,'status'=>'ok','id'=>wp_generate_uuid4()];
    $error='ProviderError';
    if ($status===429) $error='MessageRateExceeded';
    elseif ($status===413) $error='MessageTooBig';
    elseif (in_array($status,[401,403],true)) $error='InvalidCredentials';
    elseif ($provider==='apns' && $status===410 && ($result['reason']??'')==='Unregistered')
        $error='DeviceNotRegistered';
    elseif ($provider==='fcm' && $status===404)
        foreach ($result['error']['details']??[] as $detail)
            if (($detail['errorCode']??'')==='UNREGISTERED') $error='DeviceNotRegistered';
    return ['provider'=>$provider,'status'=>'error','details'=>['error'=>$error]];
}

function native_push_send($packets,$config) {
    $tickets=[];
    if (!$config || !$packets) return [];
    $multi=curl_multi_init();
    // Keep connections warm across a batch, with bounded concurrency and no redirect following.
    foreach (array_chunk($packets,12,true) as $batch) {
        if (transmission_paused() || !mobile_epoch()) break;
        $handles=[];
        foreach ($batch as $i=>$p) {
            $provider=push_provider($p['to']);
            if (!isset($config[$provider])) continue;
            $headers=['Content-Type: application/json'];
            $options=[];
            if ($provider==='apns') {
                $host=defined('SERVIAM_APNS_SANDBOX') && SERVIAM_APNS_SANDBOX?'api.sandbox.push.apple.com':'api.push.apple.com';
                $url='https://'.$host.'/3/device/'.substr($p['to'],5);
                $headers[]='apns-topic: org.myserviam.mobile';
                $headers[]='apns-push-type: alert';
                $headers[]='apns-expiration: '.(time()+$p['ttl']);
                $options=[CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_2_0,CURLOPT_SSLCERT=>$config['apns']['pem'],
                    CURLOPT_KEYPASSWD=>$config['apns']['password']];
            } else {
                $access=fcm_access($config['fcm']);
                if (!$access) continue;
                $headers[]='Authorization: Bearer '.$access;
                $url='https://fcm.googleapis.com/v1/projects/'.$config['fcm']['project_id'].'/messages:send';
            }
            $handle=curl_init($url);
            if (!curl_setopt_array($handle,$options+[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_POSTFIELDS=>wp_json_encode(native_payload($provider,$p)),CURLOPT_TIMEOUT=>8,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2])) continue;
            curl_multi_add_handle($multi,$handle);
            $handles[$i]=[$handle,$provider];
        }
        do {
            $code=curl_multi_exec($multi,$active);
            if ($active && curl_multi_select($multi,0.5)===-1) usleep(10000);
        } while ($active && $code===CURLM_OK);
        foreach ($handles as $i=>[$handle,$provider]) {
            $tickets[$i]=native_ticket($provider,curl_errno($handle)?0:curl_getinfo($handle,CURLINFO_HTTP_CODE),
                (string)curl_multi_getcontent($handle));
            curl_multi_remove_handle($multi,$handle);
        }
    }
    curl_multi_close($multi);
    return $tickets;
}
