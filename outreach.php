<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Prefer the parish's own page, including for previously emailed portal links.
function volunteer_url() {
    static $urls=[];
    $site=get_current_blog_id();
    if (isset($urls[$site])) return $urls[$site];
    $pages=get_posts(['post_type'=>'page','post_status'=>'publish','has_password'=>false,
        's'=>'my_ministry_schedule','posts_per_page'=>-1,'orderby'=>'ID','order'=>'ASC']);
    foreach ($pages as $page) {
        if (has_shortcode($page->post_content,'my_ministry_schedule')) return $urls[$site]=get_permalink($page);
    }
    return $urls[$site]=add_query_arg('serviam_portal','1',home_url('/'));
}

function substitutes_url() {
    return add_query_arg('sv_page','substitutes',volunteer_url());
}
add_action('template_redirect',function(){
    $legacy=($_GET['serviam_portal']??'')==='1';
    if (!$legacy) {
        $page=get_queried_object();
        if (!is_page() || !($page instanceof \WP_Post) || post_password_required($page) || is_preview() || is_feed()) return;
        if (!has_shortcode($page->post_content,'my_ministry_schedule') && !has_shortcode($page->post_content,'serviam_roster') && !has_shortcode($page->post_content,'serviam_parish_schedule')) return;
    }
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    nocache_headers();
    send_frame_options_header();
    header('X-Robots-Tag: noindex, nofollow');
    if (!$legacy) {
        // Preserve theme templates and remove accidental code wrappers on shortcode-only pages.
        add_filter('the_content',function($content)use($page){
            if (get_the_ID()===$page->ID && trim(strip_tags($content))==='[my_ministry_schedule]' &&
                !preg_match('/<(img|iframe|video|audio|script)\b/i',$content)) return '[my_ministry_schedule]';
            return $content;
        },10);
        return;
    }
    $url=volunteer_url();
    if (!str_contains($url,'serviam_portal=1')) {
        $params=[];
        if (($_GET['sv_page']??'')==='manage' && is_string($_GET['tab']??null) && isset(TABS[$_GET['tab']])) {
            $params['tab']=$_GET['tab'];
        }
        if (manager_page()) {
            foreach (['plan','wizard','focus_date','copy','from','to','edit','sv_year','add_year','account','access','template','ministry','minister','notice'] as $key) {
                if (isset($_GET[$key]) && is_string($_GET[$key])) $params[$key]=rawurlencode(wp_unslash($_GET[$key]));
            }
        }
        foreach (['sv_page','sv_renew','sv_group','sv_to','sv_for','sv_person','sv_role','sv_service','sv_available','sv_month','sv_view','serviam_view','opening','roster_saved','code_sent','signin_failed','password_error','reset_password','password_saved'] as $key) {
            if (isset($_GET[$key]) && is_string($_GET[$key])) $params[$key]=rawurlencode(wp_unslash($_GET[$key]));
        }
        wp_safe_redirect(add_query_arg($params,$url));
        exit;
    }
    status_header(200);
    $html=do_shortcode('[my_ministry_schedule]');
    if (!wp_is_block_theme()) {
        get_header();
        echo '<main class="serviam-volunteers">'.$html.'</main>';
        get_footer();
        exit;
    }
    $top=do_blocks('<!-- wp:template-part {"slug":"header","tagName":"header"} /-->');
    $bottom=do_blocks('<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Serviam · Volunteer portal</title>';
    wp_head();
    echo '</head><body '; body_class(); echo '>';
    wp_body_open();
    echo '<div class="wp-site-blocks">'.$top.'<main class="serviam-volunteers">'.$html.'</main>'.$bottom.'</div>';
    wp_footer();
    echo '</body></html>';
    exit;
},1);

function coverage_recipients($state,$key,$i,$busy) {
    $slot=$state['events'][$key]['slots'][$i];
    $requester=$state['people'][$slot['who']]??[];
    $exclude=[strtolower(trim($requester['email']??'')),$requester['phone']??''];
    $recipients=[];
    foreach ($state['people'] as $id=>$p) {
        if ($id===$slot['who'] || !can_cover($state,$id,$key,$i,$busy)) continue;
        foreach (notice_targets($state,$p,$slot['who']?'cover':'signup') as $address) {
            if (!in_array($address,$exclude,true)) $recipients[$address]??=$id;
        }
    }
    return $recipients;
}

function coverage_open($event,$slot) {
    return $event['live'] && upcoming($event) && empty($slot['arrival']) &&
        ($slot['who']?!empty($slot['request']):(!empty($slot['rotation_open']) || !empty($event['invites'][$slot['role']])));
}

function contact_ministry($state,$key,$i,$template,$draft=null,$retry=null,&$failed=[],&$accepted=[]) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    if (!coverage_open($event,$slot)) return [0,0];
    [$busy]=workload($state);
    $recipients=coverage_recipients($state,$key,$i,$busy);
    if ($retry!==null) $recipients=array_filter($recipients,fn($address)=>in_array(hash('sha256',$address),$retry,true),ARRAY_FILTER_USE_KEY);
    $profiles=[];
    if (str_contains(($draft??message_template($state,$template))['body'],POSITIONS_TOKEN)) {
        foreach ($state['people'] as $person=>$p) {
            $address=strtolower(trim($p['email']));
            if (isset($recipients[$address]) && in_array($address,notice_targets($state,$p,$slot['who']?'cover':'signup'),true) && can_cover($state,$person,$key,$i,$busy)) $profiles[$address][]=$person;
        }
    }
    $sent=0;
    foreach ($recipients as $address=>$id) {
        $values=message_values($state,$state['people'][$id],$event,$slot['role'])+['portal'=>volunteer_url()];
        if (in_array($template,['rotation_invite','rotation_followup'],true)) {
            $values['portal']=add_query_arg('opening',position_token($id,$key,$event,$slot['role'],'signup'),volunteer_url());
        }
        if (str_starts_with($address,'+')) $values['_reply_slot']=[$key,$i];
        if (deliver_notice($state,$template,$address,$values,$draft,people:$profiles[$address]??[$id],busy:$busy,role:$slot['role'])) {
            $sent++;
            if ($template==='sub_request') $accepted[hash('sha256',$address)]=$id;
        }
        else $failed[]=hash('sha256',$address);
    }
    return [$sent,count($recipients)];
}

function coverage_delay($state) {
    return $state['coverage_hours']??24;
}

function change_outreach(&$state,$op) {
    if ($op==='coverage_settings') {
        $hours=field('coverage_hours');
        require_valid(ctype_digit($hours) && (int)$hours<=168,'Choose 0 to 168 hours.');
        $state['coverage_hours']=(int)$hours;
        return 'Follow-up timing saved.';
    }
    $key=field('event');
    $e=$state['events'][$key]??[];
    if ($op==='start_sub') {
        $i=absint(field('slot'));
        $slot=$e['slots'][$i]??[];
        require_valid(!empty($slot['who']) && coverage_open($e,$slot) && empty($slot['outreach']['started']),'This request is no longer awaiting review.');
        $state['events'][$key]['slots'][$i]['outreach']=coverage_record('sub_request');
        return 'Substitute outreach started. Check Messages for any delivery issues.';
    }
    $role=absint(field('role'));
    require_valid(!empty($e['live']) && upcoming($e) && isset($state['roles'][$role]),'Select an upcoming published service.');
    if ($op==='close_signup') {
        unset($state['events'][$key]['invites'][$role]);
        return 'Invitation closed. Existing assignments and annual schedule settings are unchanged.';
    }
    foreach ($e['slots'] as $i=>$slot) {
        if ($slot['role']!==$role || $slot['who'] || !empty($slot['arrival'])) continue;
        $state['events'][$key]['invites'][$role]=coverage_record('invite');
        return 'Sign-up opened.';
    }
    require_valid(false,'This ministry has no open positions.');
}

function invitation_slot($e,$role) {
    foreach ($e['slots'] as $i=>$slot) {
        if ($slot['role']===$role && !$slot['who'] && empty($slot['arrival'])) return $i;
    }
    return null;
}

function coverage_record($template) {
    return ['started'=>time(),'token'=>wp_generate_uuid4(),'pending'=>$template];
}

// A ministry invitation follows the first remaining vacancy, even if the original slot fills.
function coverage_path($event,$i) {
    $slot=$event['slots'][$i];
    if ($slot['who']) return ['slots',$i,'outreach'];
    if (!empty($event['invites'][$slot['role']])) return ['invites',$slot['role']];
    return ['slots',$i,'rotation_notice'];
}

function &coverage_entry(&$event,$path) {
    $entry=&$event;
    foreach ($path as $part) $entry=&$entry[$part];
    return $entry;
}

// Persist the claim before sending. Concurrent workers cannot take the same batch.
function send_coverage($key,$path,$token) {
    if (communications_paused()) return;
    [$state,$raw]=read_state();
    $event=$state['events'][$key]??[];
    $i=$path[0]==='invites'?invitation_slot($event+['slots'=>[]],$path[1]):$path[1];
    if (!isset($event['slots'][$i]) || !coverage_open($event,$event['slots'][$i]) || coverage_path($event,$i)!==$path) return;
    $record=&coverage_entry($state['events'][$key],$path);
    if (!$token || ($record['token']??null)!==$token || empty($record['pending']) || ($record['next']??0)>time()) return;
    $template=$record['pending'];
    $claim=wp_generate_uuid4();
    $record['claim']=$claim;
    $record['next']=time()+HOUR_IN_SECONDS;
    try { persist($state,$raw); } catch (\InvalidArgumentException $ex) { return; }
    $failed=$accepted=[];
    [$sent,$total]=contact_ministry($state,$key,$i,$template,$record['draft']??null,$record['failed']??null,$failed,$accepted);
    for ($attempt=0;$attempt<3;$attempt++) {
        [$latest,$old]=read_state();
        if (!isset($latest['events'][$key])) break;
        // A volunteer may accept while the original batch is still sending.
        // The closing action already handled recipients from earlier batches.
        if ($accepted && empty($latest['events'][$key]['slots'][$i]['request'])) {
            $previous=$event['slots'][$i];
            $previous['outreach']=['recipients'=>$accepted];
            notify_sub_closed($latest,$previous,$key,$i);
            break;
        }
        $entry=&coverage_entry($latest['events'][$key],$path);
        if (($entry['claim']??null)!==$claim) break;
        if ($accepted) $entry['recipients']=$accepted+($entry['recipients']??[]);
        unset($entry['claim']);
        if ($failed) {
            $entry['failed']=$failed;
        } elseif (!$total && !isset($entry['failed'])) {
            $entry['no_recipients']=true;
        } else {
            if (str_ends_with($template,'_followup')) $entry['followed']=true;
            else $entry['started']=time();
            unset($entry['pending'],$entry['next'],$entry['draft'],$entry['failed']);
        }
        if ($total) unset($entry['no_recipients']);
        try { persist($latest,$old); break; } catch (\InvalidArgumentException $ex) { continue; }
    }
    return [$sent,$total];
}

function send_invitation($state,$key,$role,$draft) {
    $i=invitation_slot($state['events'][$key],$role);
    if ($i===null) return 'No openings remain.';
    $result=send_coverage($key,['invites',$role],$state['events'][$key]['invites'][$role]['token']);
    if (!$result) return 'Invitation queued. Check Messages for status.';
    [$sent,$total]=$result;
    return "Sign-up open. WordPress accepted $sent of $total invitation emails. Delivery is unconfirmed.";
}

function notify_sub_request($state,$before,$key,$i) {
    $slot=$state['events'][$key]['slots'][$i]??[];
    if (empty($slot['request']) || !empty($before['events'][$key]['slots'][$i]['outreach']['token'])) return;
    if (mobile_epoch() && !communications_paused() && coverage_open($state['events'][$key],$slot)) {
        [$busy]=workload($state);
        foreach ($state['people'] as $pid=>$person) {
            if ($pid!==$slot['who'] && can_cover($state,$pid,$key,$i,$busy))
                push_event($state,$pid,'cover',$state['events'][$key],$slot['role'],0,$slot['outreach']['token']);
        }
    }
    send_coverage($key,['slots',$i,'outreach'],$slot['outreach']['token']);
}

// Call only after the assignment change has been committed. Do not recalculate
// eligibility here: the volunteer who accepted is now busy at this service.
function notify_sub_closed($state,$previous,$key,$i) {
    $event=$state['events'][$key]??[];
    $slot=$event['slots'][$i]??[];
    if (empty($previous['request']) || empty($previous['outreach']['recipients']) ||
        empty($event['live']) || empty($slot['who']) || !empty($slot['request']) ||
        $slot['role']!==$previous['role'] || communications_paused()) return;
    $template=$slot['who']===$previous['who']?'sub_withdrawn':'sub_filled';
    foreach ($previous['outreach']['recipients'] as $hash=>$id) {
        if (!is_int($id)) continue;
        $person=$state['people'][$id]??[];
        if (empty($person['active'])) continue;
        foreach (notice_targets($state,$person,'cover') as $address) {
            if (hash('sha256',$address)!==$hash) continue;
            deliver_notice($state,$template,$address,message_values($state,$person,$event,$slot['role']),
                people:[$id],role:$slot['role']);
        }
    }
}

// Store the reservation with the edit. Only a successful save may send an invitation.
function save_with_rotation_notices(&$state,$raw,$keys) {
    $jobs=[];
    foreach ($keys as $key) {
        $event=$state['events'][$key];
        foreach ($event['slots'] as $i=>$slot) {
            if (empty($slot['rotation_open']) || $slot['who'] || !empty($slot['rotation_notice']) ||
                !empty($event['invites'][$slot['role']]) || !coverage_open($event,$slot)) continue;
            $notice=coverage_record('rotation_invite');
            $state['events'][$key]['slots'][$i]['rotation_notice']=$notice;
            $jobs[]=[$key,$i,$notice['token']];
        }
    }
    persist($state,$raw);
    foreach ($jobs as [$key,$i,$token]) send_coverage($key,['slots',$i,'rotation_notice'],$token);
}

function coverage_followups() {
    if (communications_paused()) return;
    [$state,$raw]=read_state();
    $hours=coverage_delay($state);
    $jobs=[];
    $now=time();
    $cutoff=current_time('Y-m-d H:i');
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || $e['date'].' '.$e['start'] <= $cutoff) continue;
        $start=(new \DateTimeImmutable($e['date'].' '.$e['start'],wp_timezone()))->getTimestamp();
        foreach ($e['slots'] as $i=>$slot) {
            if (!coverage_open($e,$slot)) continue;
            $path=coverage_path($e,$i);
            if ($path[0]==='invites' && invitation_slot($e,$slot['role'])!==$i) continue;
            if (isset($state['digest_reminders'][digest_slot_key($key,$e,$i)])) {
                $pending=coverage_entry($e,$path)['pending']??'';
                if (!$pending || str_ends_with($pending,'_followup')) continue;
            }
            $snapshot=$e;
            $record=coverage_entry($snapshot,$path);
            if (empty($record['started'])) continue;
            $due=$hours && $start<=$now+$hours*HOUR_IN_SECONDS;
            if (empty($record['pending'])) {
                if (!$due || !empty($record['followed']) || $now-$record['started']<HOUR_IN_SECONDS) continue;
                $record['pending']=$slot['who']?'sub_followup':($path[0]==='invites'?'invite_followup':'rotation_followup');
                $record['token']??=wp_generate_uuid4();
                $target=&coverage_entry($state['events'][$key],$path);
                $target=$record;
                unset($target);
            } elseif (str_ends_with($record['pending'],'_followup') && !$due) continue;
            if (($record['next']??0)<=$now) $jobs[]=[$key,$path,$record['token']];
        }
    }
    if (!$jobs) return;
    try { persist($state,$raw); } catch (\InvalidArgumentException $ex) { return; }
    foreach ($jobs as $job) send_coverage(...$job);
}
add_action('parish_reminder_tick',__NAMESPACE__.'\\coverage_followups',20);
