<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// A new connection or site starts a separate inventory. Never infer ownership from a filename.
function retention_key($account,$kind) {
    return 'serviam_inventory_'.$kind.'_'.hash('sha256',serialize([home_url(),get_current_blog_id(),$account]));
}

function retention_limit($kind) {
    $config=get_option(AUTO_CONFIG,[]);
    $n=$config[$kind]??0;
    return !empty($config['secret']) && is_int($n) && $n>=1 && $n<=30?$n:0;
}

function track_cloud_copy($account,$kind,$file) {
    $key=retention_key($account,$kind);
    $rows=get_option($key,[]);
    unset($rows[$file['id']]);
    $rows[$file['id']]=$file;
    if (!update_option($key,$rows,false) && get_option($key)!==$rows) {
        activity_record('backups','Cloud cleanup failed','Could not track '.$file['name'].'. Manage this copy manually.');
        return;
    }
    if (retention_limit($kind) && count($rows)>retention_limit($kind) && !wp_next_scheduled('serviam_cloud_cleanup'))
        wp_schedule_single_event(time()+60,'serviam_cloud_cleanup');
}

function retention_request($token,$url,$method='GET',$body=null) {
    $args=['method'=>$method,'headers'=>['Authorization'=>'Bearer '.$token],'redirection'=>0,'timeout'=>10,'limit_response_size'=>65536];
    if ($body!==null) {
        $args['headers']['Content-Type']='application/json';
        $args['body']=wp_json_encode($body);
        $args['data_format']='body';
    }
    $response=wp_remote_request($url,$args);
    $code=(int)wp_remote_retrieve_response_code($response);
    $data=json_decode(wp_remote_retrieve_body($response),true);
    if (($method==='GET' && $code===404) || ($code===409 && str_starts_with($data['error_summary']??'','path/not_found'))) return null;
    require_valid($code===200 && is_array($data),'Cloud metadata or cleanup request failed. Check app permissions.');
    return $data;
}

function retention_file($drive,$token,$file) {
    $url='https://www.googleapis.com/drive/v3/files/'.rawurlencode($file['id']);
    $row=$drive?retention_request($token,$url.'?fields=id,name,md5Checksum,trashed'):
        retention_request($token,'https://api.dropboxapi.com/2/files/get_metadata','POST',['path'=>$file['id']]);
    if ($row===null || !empty($row['trashed'])) return false;
    return ($row['id']??null)===$file['id'] && ($row['name']??null)===$file['name']
        && ($row[$drive?'md5Checksum':'content_hash']??null)===$file['hash']
        && ($drive || (!empty($file['rev']) && ($row['rev']??null)===$file['rev']));
}

function cleanup_cloud_copies() {
    global $wpdb;
    $account=get_option(CLOUD_ACCOUNT);
    if (!$account || (!retention_limit('cloud_keep') && !retention_limit('safety_keep'))) return;
    $lock='sv_retention_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return;
    try {
        $drive=$account['provider']==='drive';
        $token=null;
        foreach (['cloud_keep','safety_keep'] as $kind) {
            $keep=retention_limit($kind);
            $key=retention_key($account,$kind);
            $rows=get_option($key,[]);
            if (!$keep || count($rows)<=$keep) continue;
            if (!$token) {
                $app=json_decode(seal_backup_secret($account['secret'],true),true);
                $token=cloud_token($app,['grant_type'=>'refresh_token','refresh_token'=>$app['refresh_token']])['access_token'];
            }
            // Count only intact copies, newest first. Missing or modified files are left alone.
            $remaining=$keep;
            $batch=5;
            foreach (array_reverse($rows,true) as $id=>$file) {
                $intact=retention_file($drive,$token,$file);
                if ($intact && $remaining>0) { $remaining--; continue; }
                if (get_option(CLOUD_ACCOUNT)!==$account || retention_limit($kind)!==$keep || get_option($key)!==$rows) return;
                if ($intact) {
                    if ($drive) {
                        $result=retention_request($token,'https://www.googleapis.com/drive/v3/files/'.rawurlencode($file['id']).'?fields=id,trashed','PATCH',['trashed'=>true]);
                        require_valid(!empty($result['trashed']) && $result['id']===$file['id']);
                    } else {
                        $result=retention_request($token,'https://api.dropboxapi.com/2/files/delete_v2','POST',['path'=>$file['id'],'parent_rev'=>$file['rev']]);
                        require_valid(($result['metadata']['id']??null)===$file['id']);
                    }
                    activity_record('backups','Cloud copy removed',CLOUD_NAMES[$account['provider']].' · '.$file['name'],true);
                }
                unset($rows[$id]);
                require_valid(update_option($key,$rows,false));
                if (--$batch===0) break;
            }
        }
        backup_recovered('retention','Cloud cleanup restored','Cloud retention checks completed.');
    } catch (\Throwable $e) {
        $message='Cloud cleanup stopped. Check your provider connection and permissions. Serviam will retry at the next hourly check.';
        activity_record('backups','Cloud cleanup failed',$message,true);
        backup_warning('retention',$message);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

add_action('serviam_cloud_cleanup',__NAMESPACE__.'\cleanup_cloud_copies');
add_action('parish_reminder_tick',__NAMESPACE__.'\cleanup_cloud_copies',55);
