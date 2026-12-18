<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function cloud_restore_controls() {
    $account=get_option(CLOUD_ACCOUNT);
    if (!current_user_can('manage_options') || !$account) return;
    $name=CLOUD_NAMES[$account['provider']];
    echo '<div data-cloud-browser><p><button type="button" class="button" data-cloud-list>Browse '.esc_html($name).' backups</button></p>
        <p role="status" aria-live="polite"></p>
        <form hidden><label>Cloud copies<select name="copy_id" style="max-width:100%"></select></label>
        <button type="button" class="button" data-cloud-source data-sv-restore="'.esc_attr(wp_create_nonce('serviam_dashboard_restore')).'">Preview restore</button></form>
        <button type="button" hidden style="display:none" class="button" data-cloud-more>Load more files</button></div>';
}

// Only accept provider file references and pagination cursors issued to this admin on this connection.
function cloud_ticket($account,$kind,$data) {
    $payload=rtrim(strtr(base64_encode(wp_json_encode([$data,time()+30*MINUTE_IN_SECONDS])),'+/','-_'),'=');
    return $payload.'.'.cloud_signature($account,$kind,$payload);
}

function cloud_signature($account,$kind,$payload) {
    return hash_hmac('sha256',serialize([$account,$kind,$payload,get_current_blog_id(),get_current_user_id(),wp_get_session_token()]),wp_salt('nonce'));
}

function cloud_ticket_data($account,$kind,$ticket) {
    [$payload,$mac]=array_pad(explode('.',$ticket,2),2,'');
    require_valid(hash_equals(cloud_signature($account,$kind,$payload),$mac),'Cloud selection changed. Browse backups again.');
    [$data,$expires]=json_decode(base64_decode(strtr($payload,'-_','+/'),true),true);
    require_valid($expires>=time(),'Cloud selection expired. Browse backups again.');
    return $data;
}

function cloud_read($account,$cursor='',$file=null) {
    $drive=$account['provider']==='drive';
    $app=json_decode(seal_backup_secret($account['secret'],true),true);
    require_valid(($app['provider']??null)===$account['provider'] && isset(CLOUD_NAMES[$app['provider']]),'Reconnect cloud storage.');
    $token=cloud_token($app,['grant_type'=>'refresh_token','refresh_token'=>$app['refresh_token']]);
    $args=['headers'=>['Authorization'=>'Bearer '.$token['access_token']],'timeout'=>60,'redirection'=>0,
        'limit_response_size'=>$file?$file['size']+1:4000000];
    if ($drive) {
        $url='https://www.googleapis.com/drive/v3/files';
        if ($file) $url.='/'.rawurlencode($file['id']).'?alt=media';
        else {
            $query=['q'=>"trashed = false",'orderBy'=>'modifiedTime desc',
                'fields'=>'nextPageToken,files(id,name,size,md5Checksum,modifiedTime)','pageSize'=>100];
            if ($cursor!=='') $query['pageToken']=$cursor;
            $url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
        }
        $response=wp_remote_get($url,$args);
    } else {
        $args['data_format']='body';
        if ($file) {
            $url='https://content.dropboxapi.com/2/files/download';
            $args['headers']['Dropbox-API-Arg']=wp_json_encode(['path'=>$file['id']]);
            $args['headers']['Content-Type']='text/plain';
            $args['body']='';
        } else {
            $url='https://api.dropboxapi.com/2/files/list_folder'.($cursor!==''?'/continue':'');
            $args['headers']['Content-Type']='application/json';
            $args['body']=wp_json_encode($cursor!==''?['cursor'=>$cursor]:['path'=>'','limit'=>100]);
        }
        $response=wp_remote_post($url,$args);
    }
    require_valid($account===get_option(CLOUD_ACCOUNT),'Connection changed. Browse backups again.');
    $code=(int)wp_remote_retrieve_response_code($response);
    require_valid($code===200,match($code){
        401,403=>$drive?'Reconnect the same Google Drive app and account.':'Enable files.metadata.read and files.content.read in your Dropbox app, then reconnect in Off-site backups.',
        404,409=>'Cloud file or folder unavailable. Browse backups again.',
        429=>'Cloud provider is busy. Try again later.',
        default=>'Unable to read cloud storage. Check the connection and try again.'
    });
    return wp_remote_retrieve_body($response);
}

function cloud_files($more='') {
    require_valid(current_user_can('manage_options'));
    $account=get_option(CLOUD_ACCOUNT);
    require_valid($account,'Connect cloud storage first.');
    $drive=$account['provider']==='drive';
    $cursor=$more!==''?cloud_ticket_data($account,'cursor',$more):'';
    $data=json_decode(cloud_read($account,$cursor),true);
    $rows=$data[$drive?'files':'entries']??null;
    require_valid(is_array($rows),'Invalid cloud listing. Refresh and try again.');
    $files=[];
    foreach ($rows as $row) {
        $name=$row['name']??'';
        $size=(int)($row['size']??0);
        $hash=$row[$drive?'md5Checksum':'content_hash']??'';
        $id=$row['id']??'';
        if (!$id || !preg_match('/\.parish$/iD',$name) || $size<1 || $size>($drive?5000000:150000000)
            || strlen($hash)!==($drive?32:64) || !preg_match('/^[a-f0-9]+$/iD',$hash)) continue;
        $stamp=strtotime($row[$drive?'modifiedTime':'server_modified']??'')?:0;
        $files[]=['ticket'=>cloud_ticket($account,'file',compact('name','size','hash','id')),
            'stamp'=>$stamp,'label'=>diagnostic_time($stamp).' · '.$name.' · '.size_format($size)];
    }
    $next=$drive?($data['nextPageToken']??''):(!empty($data['has_more'])?($data['cursor']??''):'');
    return ['files'=>$files,'more'=>$next!==''?cloud_ticket($account,'cursor',$next):'','provider'=>CLOUD_NAMES[$account['provider']]];
}

function cloud_archive($ticket) {
    require_valid(current_user_can('manage_options'));
    $account=get_option(CLOUD_ACCOUNT);
    require_valid($account,'Connect cloud storage first.');
    $file=cloud_ticket_data($account,'file',$ticket);
    $bytes=cloud_read($account,'',$file);
    $hash=$account['provider']==='drive'?md5($bytes):dropbox_backup_hash($bytes);
    require_valid(strlen($bytes)===$file['size'] && hash_equals(strtolower($file['hash']),$hash),
        'Cloud file changed or download incomplete. Browse backups again. No records were replaced.');
    return [$bytes,CLOUD_NAMES[$account['provider']].' · '.$file['name']];
}

add_action('wp_ajax_serviam_cloud_files',function(){
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_dashboard_backup','nonce',false)) wp_send_json_error('Refresh the dashboard and sign in again.',403);
    try { $result=cloud_files(field('more',false)); }
    catch (\InvalidArgumentException $e) { wp_send_json_error($e->getMessage(),400); }
    catch (\Throwable $e) { wp_send_json_error('Cloud listing unavailable. Check the connection.',500); }
    wp_send_json_success($result);
});
