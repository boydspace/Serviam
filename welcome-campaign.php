<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const CAMPAIGNS='serviam_welcome_campaigns';
const CAMPAIGN_MODES=['never'=>'Never logged in','restore'=>'Restored login','pending'=>'History unknown'];

function campaign_url() {
    return add_query_arg('template','welcome_campaign',url('messages'));
}

function campaign_identity($state,$key) {
    $account=$state['accounts'][$key]??[];
    return hash_hmac('sha256',serialize([$key,$account['people']??[],strtolower($account['code_email']??''),get_option('parish_tablet_version','1')]),wp_salt('nonce'));
}

function campaign_candidates($state) {
    $rows=array_filter(welcome_candidates($state),fn($row)=>isset(CAMPAIGN_MODES[$row['mode']]));
    uasort($rows,fn($a,$b)=>strnatcasecmp(minister_sort_key($state['people'][$a['id']]),minister_sort_key($state['people'][$b['id']])));
    foreach ($rows as $key=>&$row) {
        $account=$state['accounts'][$key];
        $row['name']=$state['people'][$row['id']]['name'];
        $row['phone']=empty($account['code_phone'])?'':display_phone($account['code_phone']);
        $row['fingerprint']=hash_hmac('sha256',serialize([$row,$account['version']??'',campaign_identity($state,$key)]),wp_salt('nonce'));
    }
    unset($row);
    return $rows;
}

function campaign_sample($state,$person) {
    $template=message_template($state,'welcome');
    validate_message($state,'welcome',$template);
    $values=recipient_values($state,[$person],$template['subject']."\n".$template['body']);
    $values+=['temporary_password'=>'(sample only — no valid password)','portal'=>volunteer_url()];
    [$subject,$body]=render_message($state,'welcome',$values);
    return [$subject,str_replace(POSITIONS_TOKEN,'(Personalized openings appear here)',$body)];
}

function campaign_save($all) {
    update_option(CAMPAIGNS,$all,false);
    require_valid(get_option(CAMPAIGNS,[])===$all,'Campaign could not be saved. Check the delivery log before retrying.');
}

function campaign_batch($state,$campaign,$retry=false) {
    $eligible=campaign_candidates($state);
    $rows=[];
    foreach ($campaign['rows'] as $key=>$item) {
        if ($item['status']!==($retry?'failed':'pending') || !isset($eligible[$key]) || $item['fingerprint']!==$eligible[$key]['fingerprint']) continue;
        $rows[$key]=$eligible[$key];
        if (count($rows)>=$campaign['size']) break;
    }
    return $rows;
}

function campaign_request($action,$cid,$args) {
    require_valid(current_user_can('manage_options'));
    [$state,$raw]=read_state();
    $all=get_option(CAMPAIGNS,[]);
    $campaign=$all[$cid]??null;
    if ($action==='create') {
        $name=sanitize_text_field($args['name']??'');
        $size=absint($args['size']??0);
        require_valid($name!=='' && strlen($name)<=120 && in_array($size,[1,5,10,25],true),'Enter a campaign name and choose a batch size.');
        $selected=$args['selected']??[];
        require_valid(is_array($selected) && $selected,'Select at least one eligible recipient.');
        $rows=[];
        foreach (campaign_candidates($state) as $key=>$row) {
            if (($selected[$key]??null)!==$row['fingerprint']) continue;
            $rows[$key]=['fingerprint'=>$row['fingerprint'],'identity'=>campaign_identity($state,$key),'status'=>'pending','at'=>0];
        }
        require_valid(count($rows)===count($selected),'Recipients changed. Refresh the list and review the contacts.');
        $cid=wp_generate_uuid4();
        $all[$cid]=['name'=>$name,'size'=>$size,'rows'=>$rows,'created'=>time()];
        campaign_save($all);
        activity_record('messages','Created welcome campaign',$name.' · '.count($rows).' recipients');
        return ['id'=>$cid];
    }
    require_valid($campaign,'Select an existing campaign.');
    if ($action==='archive') {
        unset($all[$cid]);
        campaign_save($all);
        activity_record('messages','Removed welcome campaign',$campaign['name']);
        return ['id'=>''];
    }
    $retry=!empty($args['retry']);
    $batch=campaign_batch($state,$campaign,$retry);
    require_valid($batch,'No eligible recipients remain in this group. Refresh the campaign.');
    $proof=hash_hmac('sha256',serialize([$cid,$retry,$batch,message_template($state,'welcome'),volunteer_url(),$state['parish_name']??'',wp_get_session_token()]),wp_salt('nonce'));
    if ($action==='preview') {
        $sample=absint($args['sample']??0)?:array_key_first($batch);
        require_valid(isset($batch[$sample]));
        [$subject,$body]=campaign_sample($state,$batch[$sample]['id']);
        return compact('subject','body','proof','sample')+['list'=>array_map(fn($r)=>$r['name'].' · '.$r['email'].' · '.CAMPAIGN_MODES[$r['mode']].($r['phone']?' · '.$r['phone']:''),$batch)];
    }
    require_valid(!transmission_paused(),'Sending is paused. No passwords were changed.');
    require_valid(hash_equals($proof,(string)($args['proof']??'')),'Recipients or template changed. Preview this batch again.');
    if ($action==='test') {
        $key=absint($args['sample']??0);
        require_valid(isset($batch[$key]));
        [$subject,$body]=campaign_sample($state,$batch[$key]['id']);
        $address=wp_get_current_user()->user_email;
        require_valid(is_email($address) && send_email('test_welcome',$address,'[TEST] '.$subject,"Preview only. No account was changed.\n\n".$body),'Test failed. Check the delivery log.');
        return ['notice'=>'WordPress accepted the test. Check your inbox.'];
    }
    require_valid($action==='send' && !empty($args['confirm']),'Confirm the reviewed batch.');
    $accepted=$failed=$skipped=0;
    foreach ($batch as $key=>$row) {
        if (transmission_paused()) break;
        [$state,$raw]=read_state();
        $current=campaign_candidates($state)[$key]??null;
        if ($current!==$row) { $skipped++; continue; }
        $item=&$all[$cid]['rows'][$key];
        // Reserve before dispatch. An interrupted send must never automatically reset a password again.
        $item['status']='unknown';
        $item['at']=time();
        campaign_save($all);
        $ok=resend_welcome($state,$raw,$key,$row['mode']);
        $item['status']=$ok?'accepted':'failed';
        if ($ok) $accepted++; else $failed++;
        unset($item);
        campaign_save($all);
    }
    $notice="$accepted accepted by WordPress · $failed failed · $skipped changed or skipped";
    if (transmission_paused()) $notice.=' · Sending paused';
    activity_record('messages','Welcome campaign batch',$campaign['name'].' · '.$notice);
    return ['notice'=>$notice,'id'=>$cid];
}

function campaign_screen($state,$cid='') {
    if (!current_user_can('manage_options')) return;
    $all=get_option(CAMPAIGNS,[]);
    $campaign=$all[$cid]??null;
    $rows=campaign_candidates($state);
    welcome_review_links($state,welcome_candidates($state,true));
    echo '<section data-campaign="'.esc_attr($campaign?$cid:'').'" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-front="'.(int)!empty($GLOBALS['sv_schedule_front']).'" data-nonce="'.esc_attr(wp_create_nonce('serviam_campaign')).'"><h2>Welcome email campaigns</h2>';
    echo '<p><a target="_blank" rel="noopener" href="'.esc_url(add_query_arg('template','welcome',url('messages'))).'">Edit welcome template</a> · <a target="_blank" rel="noopener" href="'.esc_url(add_query_arg('template','delivery',url('messages'))).'">Delivery log</a> · <a href="'.esc_url(url('accounts')).'">Portal accounts</a></p>';
    if (communications_paused()) echo '<p role="alert">Sending is paused. You can still save and preview campaigns.</p>';
    echo '<div class="line"><label>Saved campaigns<select data-campaign-select><option value="">New campaign</option>';
    foreach (array_reverse($all,true) as $id=>$entry) echo '<option value="'.esc_attr($id).'" '.selected($id,$cid,false).'>'.esc_html($entry['name'].' · '.diagnostic_time($entry['created'])).'</option>';
    echo '</select></label><button type="button" class="button" data-cmd="open">Open</button></div><p role="status" aria-live="polite"></p>';
    if (!$campaign) {
        echo '<h3>Choose recipients</h3><p>Only active ministers with one unambiguous sign-in email and an eligible invitation appear here. Shared accounts and ministers who already signed in are excluded. Review unknown histories separately.</p>
        <div class="line"><label>Campaign name<input data-name maxlength="100" placeholder="January invitations"></label><label>Emails per batch<select data-size><option>1</option><option>5</option><option selected>10</option><option>25</option></select></label></div>
        <div class="line"><label>Search<input type="search" data-search placeholder="Name or email"></label><label>Invitation status<select data-mode><option value="">All eligible</option>';
        foreach (CAMPAIGN_MODES as $mode=>$label) echo '<option value="'.$mode.'">'.esc_html($label).'</option>';
        echo '</select></label><button type="button" class="button" data-cmd="pick">Select visible only</button><button type="button" class="button" data-cmd="clear">Clear all</button></div><div class="sv-welcome-rows">';
        foreach ($rows as $key=>$row) echo '<label><input type="checkbox" data-pick-key="'.(int)$key.'" data-mode-key="'.$row['mode'].'" value="'.esc_attr($row['fingerprint']).'"><span><strong>'.esc_html($row['name']).'</strong> · '.esc_html($row['email']).'<br><small>'.esc_html(CAMPAIGN_MODES[$row['mode']]).'</small></span></label>';
        if (!$rows) echo '<p>No eligible invitations. Review account access and shared contacts in Portal accounts.</p>';
        echo '</div><p data-total>0 selected · '.count($rows).' eligible</p><button type="button" class="button button-primary" data-cmd="create">Save campaign for review</button>';
    } else {
        echo '<h3>'.esc_html($campaign['name']).'</h3><p>Up to '.(int)$campaign['size'].' emails per batch. Each batch requires approval. Accepted means WordPress accepted the email. Check your mail provider for bounces.</p>';
        $pending=campaign_batch($state,$campaign);
        $retry=campaign_batch($state,$campaign,true);
        echo '<div class="line">';
        if ($pending) echo '<button type="button" class="button button-primary" data-cmd="preview">Preview next '.count($pending).'</button>';
        if ($retry) echo '<button type="button" class="button" data-cmd="retry">Preview failed only ('.count($retry).')</button>';
        echo '<button type="button" class="button" data-cmd="open">Refresh status</button></div><div data-preview></div>';
        $counts=['pending'=>0,'accepted'=>0,'failed'=>0,'review'=>0,'signed'=>0,'changed'=>0];
        $table='';
        foreach ($campaign['rows'] as $key=>$item) {
            $a=$state['accounts'][$key]??[];
            $same=$a && campaign_identity($state,$key)===$item['identity'];
            $status=$item['status'];
            if (!$same || ($status!=='accepted' && ($rows[$key]['fingerprint']??'')!==$item['fingerprint']) || $status==='unknown') $status='review';
            $counts[$status]++;
            $name=$same?($state['people'][$a['people'][0]]['name']??'Missing minister'):'Account changed';
            [$login,$password]=$same?account_progress($key,$a):['—','—'];
            if ($same && login_activity($key,$a)) $counts['signed']++;
            if ($same && !empty($a['password_changed'])) $counts['changed']++;
            $table.='<tr><td>'.esc_html($name).'</td><td>'.esc_html(ucfirst($status).($item['at']?' · '.diagnostic_time($item['at']):'')).'</td><td>'.esc_html($login).'</td><td>'.esc_html($password).'</td></tr>';
        }
        echo '<h3>Campaign progress</h3><p>'.sprintf('%d pending · %d accepted · %d failed · %d need review · %d signed in · %d changed password',...array_values($counts)).'</p>';
        if ($counts['review']) echo '<p>Review changed accounts or interrupted sends in Portal accounts and the delivery log before issuing another invitation.</p>';
        echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr><th>Minister</th><th>Last attempt</th><th>Last sign-in</th><th>Password</th></tr></thead><tbody>'.$table.'</tbody></table></div><p><button type="button" class="button" data-cmd="archive">Remove campaign history</button></p>';
    }
    echo '</section>';
}

add_action('wp_ajax_serviam_campaign',function(){
    global $wpdb;
    if (!current_user_can('manage_options') || !check_ajax_referer('serviam_campaign','nonce',false)) wp_send_json_error('Refresh the page and sign in again.',403);
    $GLOBALS['sv_schedule_front']=!empty($_POST['front']);
    $lock='sv_campaign_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) wp_send_json_error('Another campaign operation is running. Refresh before retrying.');
    try {
        $action=field('task');
        $cid=field('cid',false);
        $args=json_decode(wp_unslash($_POST['payload']??''),true);
        require_valid(is_array($args));
        $result=$action==='open'?['id'=>$cid]:campaign_request($action,$cid,$args);
        if (isset($result['id'])) {
            ob_start();
            campaign_screen(read_state()[0],$result['id']);
            $result['html']=ob_get_clean();
        }
    } catch (\Throwable $e) {
        $error=$e instanceof \InvalidArgumentException?$e->getMessage():'Unable to verify the result. Refresh and review the delivery log.';
    } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    if (isset($error)) wp_send_json_error($error);
    wp_send_json_success($result);
});
