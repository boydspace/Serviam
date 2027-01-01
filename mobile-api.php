<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/mobile-setup.php';

function mobile_routes() {
    foreach (['parish','login','password','me','account','availability','devices','logout','revoke','push','push-test','schedule','position','inbox','preferences','roster','calendar','support','privacy'] as $path) {
        register_rest_route(MOBILE_NS,'/'.$path,[
            'methods'=>in_array($path,['parish','me','devices','schedule'],true)?'GET':'POST',
            'permission_callback'=>static function($request) use ($path){
                return mobile_access($request,$path);
            },
            'callback'=>static function($request) use ($path){
                // Recheck inside the callback. REST permissions can run separately for OPTIONS.
                return mobile_dispatch($request,$path);
            },
        ]);
    }
    add_filter('rest_post_dispatch',static function($response,$server,$request){
        if (str_starts_with($request->get_route(),'/'.MOBILE_NS.'/')) {
            $response->header('Cache-Control','private, no-store, max-age=0');
            $response->header('Vary','Authorization',false);
        }
        return $response;
    },10,3);
}

function mobile_error($code,$status,$message) {
    return new \WP_Error('serviam_'.$code,$message,['status'=>$status]);
}

function mobile_access($request,$path) {
    if (!is_ssl() || !mobile_epoch() || safe_mode()) return mobile_error('offline',503,'Mobile access is unavailable.');
    if (!in_array($path,['parish','logout'],true)) {
        $v=(string)$request->get_header('x-serviam-version');
        if ($v!=='' && !mobile_version_valid($v)) return mobile_error('version',400,'Invalid app version.');
        // Pre-0.23 clients did not send a version. Keep them working until the
        // published minimum explicitly drops support for those releases.
        if (($v==='' && version_compare(MOBILE_BASELINE,'0.23.0','>=')) ||
            ($v!=='' && version_compare($v,MOBILE_BASELINE,'<'))) {
            return new \WP_Error('serviam_update_required','Update Serviam Mobile to continue.',[
                'status'=>426,'minimum'=>MOBILE_BASELINE]);
        }
    }
    if (in_array($path,['parish','login','password'],true)) return true;
    if (!preg_match('/^Bearer ([1-9]\d{0,17})\.([a-f0-9]{64})$/iD',(string)$request->get_header('authorization'),$parts))
        return mobile_error('session',401,'Sign in again.');
    return true;
}

function mobile_profiles($state,$account) {
    $ids=array_merge($account['people']??[],$account['family_profiles']??[],parent_children($state,$account));
    $profiles=[];
    foreach (array_unique($ids) as $id) {
        if (!empty($state['people'][$id]['active'])) $profiles[(int)$id]=$state['people'][$id]['name'];
    }
    return $profiles;
}

// Device records stay local, outside transferable roster backups. Compare the
// previous value on writes so simultaneous updates cannot restore revoked access.
function mobile_devices($id,$binding) {
    global $wpdb;
    $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s",'serviam_devices_'.$id));
    $data=json_decode((string)$raw,true);
    $devices=($data['binding']??null)===$binding?($data['devices']??[]):[];
    return [array_filter($devices,fn($d)=>$d['expires']>time()),$raw];
}
function mobile_save_devices($id,$binding,$devices,$raw) {
    global $wpdb;
    $key='serviam_devices_'.$id;
    $new=wp_json_encode(compact('binding','devices'));
    require_valid($new!==false);
    if ($new===$raw) return;
    if ($raw===null) {
        require_valid($wpdb->insert($wpdb->options,['option_name'=>$key,'option_value'=>$new,'autoload'=>'no'])===1);
    } else {
        require_valid($wpdb->query($wpdb->prepare("UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",$new,$key,$raw))===1);
    }
    wp_cache_delete($key,'options');
}
function mobile_dispatch($request,$path) {
    $access=mobile_access($request,$path);
    if (is_wp_error($access)) return $access;
    $epoch=mobile_epoch();
    if (!$epoch) return mobile_error('offline',503,'Mobile access is unavailable.');
    $input=$request->get_json_params()??[];
    $invalid=mobile_error('input',400,'Check the request fields.');
    if (!is_array($input) || ($request->get_method()==='POST' && !$request->is_json_content_type())) return $invalid;
    load_serviam();
    [$state,$raw]=read_state();
    if ($path==='parish') return [
        'version'=>1,'name'=>trim($state['parish_name']??'')?:get_bloginfo('name'),
        'site'=>home_url('/'),'api'=>rest_url(MOBILE_NS.'/'),'logo'=>parish_logo($state),
        'timezone'=>wp_timezone_string(),'features'=>MOBILE_FEATURES,'compatibility'=>mobile_policy()
    ];
    if ($path==='password') {
        $op=$input['op']??null;
        foreach ($input as $field) if (!is_string($field) || strlen($field)>254) return $invalid;
        if ($op==='request') {
            $email=trim($input['email']??'');
            if (!is_email($email)) return $invalid;
            return ['challenge'=>request_code($state,$email,'mobile_reset')];
        }
        $next=$input['next']??'';
        if (strlen($next)<12 || strlen($next)>72 || str_contains($next,"\0")) return $invalid;
        if ($op==='temporary') {
            $id=verified_account_id($state,$input['login']??'',$input['current']??'');
            if (!$id || !isset($state['accounts'][$id]['temporary_until']))
                return mobile_error('login',401,'Sign in again or request a code.');
        } elseif ($op==='reset' && preg_match('/^[0-9]{6}$/D',$input['code']??'')) {
            $id=consume_login_code($state,$input['challenge']??'',$input['code'],'mobile_reset');
            if (!$id) return mobile_error('reset_code',400,'Invalid or expired code.');
        } else return $invalid;
        try {
            save_personal_password($state,$raw,$id,$next);
            return ['saved'=>true];
        } catch (\InvalidArgumentException $e) {
            return mobile_error('new_password',400,'Choose a different password.');
        }
    }
    if ($path==='login') {
        foreach (['login','password','device','platform'] as $k) if (!is_string($input[$k]??null) || strlen($input[$k])>254) return $invalid;
        $name=substr(sanitize_text_field($input['device']),0,64);
        if (!$name || !in_array($input['platform'],['ios','android'],true)) return $invalid;
        $id=verified_account_id($state,$input['login'],$input['password']);
        if (!$id) return mobile_error('login',401,'Check your sign-in details or try again later.');
    } else {
        [$number,$secret]=explode('.',substr($request->get_header('authorization'),7));
        $id=(int)$number;
    }
    $a=$state['accounts'][$id]??[];
    $expired=mobile_error('session',401,'Sign in again.');
    if (empty($a['active']) || empty($a['version'])) return $expired;
    if (isset($a['temporary_until'])) {
        if ($path!=='login') return $expired;
        return new \WP_Error('serviam_password_change','Choose a permanent password first.',['status'=>403,'portal'=>volunteer_url(),'mobile'=>true]);
    }
    $binding=push_binding($epoch,$id,$a);
    [$devices,$previous]=mobile_devices($id,$binding);
    $profiles=mobile_profiles($state,$a);
    try {
        if ($path==='login') {
            if (!$profiles) return mobile_error('profiles',403,'No active minister profiles.');
            $secret=bin2hex(random_bytes(32));
            $device=wp_generate_uuid4();
            $expires=time()+30*DAY_IN_SECONDS;
            if (count($devices)>=10) array_shift($devices);
            $devices[$device]=['privatePreview'=>true,'name'=>$name,'platform'=>$input['platform'],'created'=>time(),'expires'=>$expires,'hash'=>hash('sha256',$secret)];
            $version=$request->get_header('x-serviam-version');
            if (mobile_version_valid($version)) $devices[$device]['app_version']=$version;
            mobile_save_devices($id,$binding,$devices,$previous);
            update_option(login_activity_key($id,$a),time(),false);
            return ['token'=>$id.'.'.$secret,'expires'=>$expires,'device'=>$device];
        }
        $current=null;
        foreach ($devices as $key=>$d) if (hash_equals($d['hash'],hash('sha256',$secret))) $current=$key;
        if (!$current) return $expired;
        if ($path==='privacy') return mobile_privacy_request($id,$a,$profiles,$input);
        if ($path==='support') {
            require_once __DIR__.'/mobile-support.php';
            return mobile_support($id,$a,$profiles,$input);
        }
        if ($path==='calendar') {
            $pid=$input['profile']??null;
            if (!is_int($pid) || !isset($profiles[$pid])) return mobile_error('profile',403,'Choose a linked profile.');
            $op=$input['op']??null;
            if (!in_array($op,['read','create','revoke'],true) || array_diff(array_keys($input),['profile','op','revision'])) return $invalid;
            $key=subscription_key($a,$pid);
            if ($op==='revoke' && (!$key || ($input['revision']??null)!==hash('sha256',$key)))
                return mobile_error('stale',409,'Refresh your calendar link before revoking it.');
            if ($op==='revoke' || ($op==='create' && !$key)) {
                set_person_feed($state['accounts'][$id],$pid,$op==='create');
                persist($state,$raw);
                $key=subscription_key($state['accounts'][$id],$pid);
            }
            return ['profile'=>$pid,'url'=>$key?subscription_url($key):null,'revision'=>$key?hash('sha256',$key):null];
        }
        if ($path==='roster') {
            require_once __DIR__.'/mobile-roster.php';
            return mobile_roster($state,$a,$profiles,$input);
        }
        if ($path==='preferences') {
            $pid=$input['profile']??null;
            if (!is_int($pid) || !isset($profiles[$pid]) || !in_array($pid,$a['holders']??$a['people']??[],true))
                return mobile_error('profile',403,'Choose your own minister profile.');
            require_once __DIR__.'/mobile-preferences.php';
            return mobile_preferences($state,$raw,$pid,$input);
        }
        if ($path==='inbox') {
            if (($input['badgeOnly']??false)===true) return ['badge'=>mobile_badge($state,$epoch,$id)];
            $pid=$input['profile']??null;
            if (!is_int($pid) || !isset($profiles[$pid])) return mobile_error('profile',403,'Choose a linked profile.');
            $read=$input['read']??[];
            if (!is_array($read) || count($read)>50 || array_filter($read,fn($v)=>!is_string($v))) return $invalid;
            $news=($input['news']??false)===true?array_merge(broadcast_news($state,$id,$pid),mobile_news($state)):[];
            $items=mobile_inbox($epoch,$pid,[],$read,$news);
            $result=['items'=>$items];
            if (($input['badge']??false)===true && ($input['news']??false)===true) {
                try { $result['badge']=mobile_badge($state,$epoch,$id,[$pid=>$items]); }
                catch (\InvalidArgumentException $e) {} // Keep the primary feed available.
            }
            return $result;
        }
        if ($path==='devices') {
            $list=[];
            foreach ($devices as $key=>$d) $list[]=['id'=>$key,'current'=>$key===$current,'registered'=>isset($d['push'])]+array_intersect_key($d,array_flip(['name','platform','created','expires']));
            return ['devices'=>$list];
        }
        if ($path==='logout' || $path==='revoke') {
            $key=$path==='logout'?$current:($input['device']??null);
            if (!is_string($key) || !isset($devices[$key])) return $invalid;
            unset($devices[$key]);
            mobile_save_devices($id,$binding,$devices,$previous);
            return ['revoked'=>true];
        }
        if (!$profiles) return $expired;
        if ($path==='availability') {
            require_once __DIR__.'/mobile-availability.php';
            return mobile_availability($state,$raw,$profiles,$input);
        }
        if ($path==='push-test') {
            if ($input) return $invalid;
            return mobile_test_push($id,$current,$devices[$current]);
        }
        if ($path==='push') {
            if (($input['op']??'')==='register-android') {
                if ($devices[$current]['platform']!=='android' || !isset(native_push_config()['relay'])) return $invalid;
                return relay_signed('register',[],'android');
            }
            if (($input['op']??'')==='register-apple') {
                if ($devices[$current]['platform']!=='ios' || !isset(native_push_config()['relay'])) return $invalid;
                return relay_signed('register');
            }
            if (array_key_exists('privatePreview',$input)) {
                if (count($input)!==1 || !is_bool($input['privatePreview'])) return $invalid;
                $devices[$current]['privatePreview']=$input['privatePreview'];
                mobile_save_devices($id,$binding,$devices,$previous);
                return ['privatePreview'=>$input['privatePreview']];
            }
            $token=$input['token']??null;
            $androidRelay=$devices[$current]['platform']==='android' && is_string($token)
                && push_provider($token)==='relay' && isset(native_push_config()['relay']);
            if (!$androidRelay && !push_token_allowed($token,$devices[$current]['platform'],native_push_config())) return $invalid;
            if (push_provider($token)==='relay' && (!is_string($input['proof']??null)
                || !hash_equals(hash_hmac('sha256',($androidRelay?'android:':'').$token,SERVIAM_RELAY_KEY),$input['proof']))) return $invalid;
            $types=$input['types']??[];
            if (!is_array($types) || count($types)>count(PUSH_TYPES)) return $invalid;
            foreach ($types as $type) if (!in_array($type,PUSH_TYPES,true)) return $invalid;
            if ($token==='') unset($devices[$current]['push'],$devices[$current]['types']);
            else {
                foreach ($devices as &$other) if (($other['push']??null)===$token) unset($other['push'],$other['types']);
                unset($other);
                $devices[$current]['push']=$token;
                $devices[$current]['registered_at']=time();
                $version=$request->get_header('x-serviam-version')?:($input['app_version']??'');
                if (mobile_version_valid($version))
                    $devices[$current]['app_version']=$version;
                $devices[$current]['types']=array_values(array_unique($types));
            }
            mobile_save_devices($id,$binding,$devices,$previous);
            return ['privatePreview'=>!empty($devices[$current]['privatePreview']),'registered'=>$token!=='','delivery_enabled'=>$token!=='' && (bool)$types,'types'=>$devices[$current]['types']??[]];
        }
        if ($path==='account') return mobile_account_change($state,$raw,$id,$current,$input);
        if ($path==='me') {
            $version=$request->get_header('x-serviam-version');
            if (mobile_version_valid($version) && ($devices[$current]['app_version']??'')!==$version) {
                $devices[$current]['app_version']=$version;
                mobile_save_devices($id,$binding,$devices,$previous);
            }
            $list=[];
            foreach ($profiles as $pid=>$name) $list[]=['id'=>$pid,'name'=>$name,'campaigns'=>ac_requests($state,$pid)];
            $announcements=[];
            foreach (bulletin_list($state,true) as $item) {
                $announcements[]=array_intersect_key($item,array_flip(['title','body','pinned','start']));
            }
            $owner=personal_contact_key($state,$id)?$a['people'][0]:null;
            $account=['owner'=>$owner,'email'=>$a['code_email']??'','phone'=>$a['code_phone']??''];
            return ['profiles'=>$list,'compatibility'=>mobile_policy(),'features'=>MOBILE_FEATURES,'timezone'=>wp_timezone_string(),'announcements'=>$announcements,'account'=>$account,
                'push'=>['providers'=>array_merge(array_keys(native_push_config()),isset(native_push_config()['relay'])?['relay-android']:[]),'privatePreview'=>!empty($devices[$current]['privatePreview']),'types'=>$devices[$current]['types']??[],'paused'=>communications_paused(),'announcements'=>true,
                    'profiles'=>array_values(array_intersect(array_keys($profiles),$a['holders']??$a['people']??[]))]];
        }
        require_once __DIR__.'/mobile-schedule.php';
        if ($path==='schedule') return mobile_schedule($request,$state,$profiles);
        if ($path==='position') return mobile_change($input,$state,$raw,$profiles);
        return $invalid;
    } catch (\InvalidArgumentException $e) {
        return mobile_error('conflict',409,'This information changed or is unavailable. Refresh and try again.');
    }
}

function mobile_account_change(&$state,$raw,$id,$device,$input) {
    $a=$state['accounts'][$id];
    $op=$input['action']??null;
    if (!in_array($op,['password','email','phone','confirm'],true) ||
        array_diff(array_keys($input),['action','current','value']) ||
        !is_string($input['value']??null) || strlen($input['value'])>254)
        return mobile_error('input',400,'Check the request fields.');
    $value=$input['value'];
    $slot='sv_mobile_change_'.$device;
    if ($op!=='confirm') {
        $current=$input['current']??null;
        if (!is_string($current) || $current==='' || verified_account_id($state,$a['login'],$current)!==$id)
            return mobile_error('account',400,'Check your current password or try again later.');
    }
    try {
        if ($op==='password') {
            save_personal_password($state,$raw,$id,$value);
        } else {
            if (!personal_contact_key($state,$id))
                return mobile_error('account',403,'Ask the parish office to update shared contact information.');
            $confirm=$op==='confirm';
            $via=verified_contact_change($state,$raw,$id,$slot,$op,trim($value),$confirm?trim($value):null);
            if (!$confirm) return ['via'=>$via];
        }
        return ['saved'=>true];
    } catch (\InvalidArgumentException $e) {
        return mobile_error('account',400,$e->getMessage());
    }
}
