<?php
namespace {
    if (PHP_SAPI!=='cli') exit;
    define('ABSPATH',__DIR__);
    class WP_Error {
        function __construct(public $code,public $message,public $data){}
    }
}
namespace ParishRoster {
    function add_action(...$args){}
    function esc_html($value){return htmlspecialchars($value);}
    function native_push_config(){return [];}
    function communications_paused(){return false;}
    function wp_salt($kind){return 'test';}
    function push_binding(...$args){return 'example';}
    function get_option($name,$default){return ['site'=>'local','epoch'=>'test'];}
    function home_url($path){return 'local';}
    function safe_mode(){return false;}
    function is_ssl(){return true;}
    function get_file_data($path,$fields){
        preg_match('/Version: ([^\s]+)/',file_get_contents($path),$m);
        return ['plugin'=>$m[1]];
    }
    require dirname(__DIR__).'/mobile-api.php';
    $p=mobile_policy();
    ob_start();
    mobile_compatibility_panel([],true,false);
    $html=ob_get_clean();
    foreach (['Mobile compatibility','Disabled',$p['plugin'],$p['recommended'],'Connected devices'] as $label)
        if (!str_contains($html,$label)) throw new \Exception('Missing '.$label);
    $wpdb=new class {
        public $options='options';
        function esc_like($v){return $v;}
        function prepare($query,...$args){return $query;}
        function get_results($query){
            $active=['expires'=>time()+60,'name'=>'Phone'];
            $devices=[$active,$active+['app_version'=>'0.22.1'],$active+['app_version'=>MOBILE_RECOMMENDED],['expires'=>1]];
            return [(object)['option_name'=>'serviam_devices_1','option_value'=>json_encode(['binding'=>'example','devices'=>$devices])]];
        }
    };
    $state=['accounts'=>[1=>['active'=>true,'version'=>1,'holders'=>[1]]],'people'=>[1=>['active'=>true,'name'=>'A & B']]];
    ob_start();
    mobile_compatibility_panel($state,false,true);
    $html=ob_get_clean();
    foreach (['HTTPS required','Connected devices · 3','Current · 1','Unknown · 1','Update recommended · 1','A &amp; B','0.22.1'] as $label)
        if (!str_contains($html,$label)) throw new \Exception('Missing '.$label);
    if (!mobile_version_valid($p['plugin']) || version_compare($p['minimum'],$p['recommended'],'>'))
        throw new \Exception('Invalid version policy');
    foreach (['0.9.1'=>'Update recommended','0.23.0'=>'Current','0.0.1'=>'Update required','bad'=>'Unknown'] as $v=>$status)
        if (mobile_version_status($v,['minimum'=>'0.1.0','recommended'=>'0.23.0'])!==$status)
            throw new \Exception($v);
    $request=new class {
        public $version;
        function get_header($key){return $key==='x-serviam-version'?$this->version:'';}
    };
    foreach ([''=>200,'0.0.0'=>426,'1.2'=>400,$p['recommended']=>200] as $v=>$expected) {
        $request->version=$v;
        $r=mobile_access($request,'login');
        if (($r===true?200:$r->data['status'])!==$expected || mobile_access($request,'parish')!==true)
            throw new \Exception('Unexpected result for '.$v);
    }
    echo "Mobile version policy and access checks passed.\n";
}
