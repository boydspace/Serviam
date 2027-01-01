<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Site-local safety records never travel in a roster export.
function safety_keys($prefix) {
    global $wpdb;
    return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id DESC",$wpdb->esc_like($prefix).'%'));
}

function roster_allowed($a,$b) {
    return !get_option("sv_muted_$a") && !get_option("sv_muted_$b")
        && !get_option("sv_block_{$a}_$b") && !get_option("sv_block_{$b}_$a");
}

function roster_prime($owners,$people) {
    if (!function_exists('wp_prime_option_caches')) return;
    $keys=[];
    foreach ($people as $b) {
        $keys[]="sv_muted_$b";
        foreach ($owners as $a) {
            $keys[]="sv_block_{$a}_$b";
            $keys[]="sv_block_{$b}_$a";
        }
    }
    foreach (array_chunk($keys,500) as $batch) wp_prime_option_caches($batch);
}

function roster_recent($id) {
    return array_values(array_filter(get_transient("sv_recent_$id")?:[],fn($r)=>$r['time']>time()-30*DAY_IN_SECONDS));
}

function roster_receipt($from,$to,$role) {
    $rows=roster_recent($to);
    array_unshift($rows,['ref'=>wp_generate_uuid4(),'from'=>$from,'role'=>$role,'time'=>time()]);
    set_transient("sv_recent_$to",array_slice($rows,0,30),30*DAY_IN_SECONDS);
}

function roster_safety_list($state,$id,$role,$owners) {
    $targets=[];
    $label=fn($pid)=>$state['people'][$pid]['name']??'Former minister';
    foreach ($state['people'] as $pid=>$p) {
        if ($role && !in_array($pid,$owners,true) && roster_contactable($state,$pid,$role)) $targets[$pid]=[];
    }
    foreach (roster_recent($id) as $row) {
        $targets[$row['from']][]=['ref'=>$row['ref'],'label'=>wp_date('M j, Y g:i:s a',$row['time']).' · '.($state['roles'][$row['role']]??'Former ministry')];
    }
    $prefix="sv_block_{$id}_";
    foreach (safety_keys($prefix) as $key) $targets[(int)substr($key,strlen($prefix))]??=[];
    $list=[];
    foreach ($targets as $pid=>$recent) {
        if ($pid===$id) continue;
        $list[]=['id'=>$pid,'name'=>$label($pid),'blocked'=>(bool)get_option("sv_block_{$id}_$pid"),'recent'=>$recent];
    }
    return $list;
}

function roster_safety_action($state,$account,$id,$op,$target,$details='',$ref='') {
    $owners=$account['holders']??$account['people']??[];
    require_valid(empty($account['preview']) && in_array($id,$owners,true) && !empty($state['people'][$id]['active'])
        && is_int($target) && $target>0 && $target!==$id,'Select your own active profile.');
    $key="sv_block_{$id}_$target";
    if ($op==='unblock') {
        require_valid(delete_option($key),'Refresh your blocked list and try again.');
        return 'Block removed.';
    }
    $receipt=null;
    $known=false;
    foreach (roster_recent($id) as $r) {
        if ($r['from']!==$target) continue;
        $known=true;
        if ($ref===$r['ref']) $receipt=$r;
    }
    foreach ($state['people'][$id]['roles']??[] as $role) {
        if (!in_array($target,$owners,true) && isset($state['roles'][$role]) && roster_contactable($state,$target,$role)) $known=true;
    }
    require_valid($known || get_option($key),'This contact is unavailable.');
    if ($op==='block') {
        require_valid(get_option($key) || add_option($key,1,'',false),'Could not save this block.');
        return 'Private messages blocked across ministries.';
    }
    require_valid($op==='report' && ($ref==='' || $receipt),'Refresh the roster and select the message again.');
    $text=is_string($details)?trim(sanitize_textarea_field($details)):'';
    require_valid((bool)preg_match('/^.{1,2000}$/usD',$text),'Describe what happened in up to 2,000 characters.');
    require_valid(code_limit("safety:$id",6,HOUR_IN_SECONDS),'Report limit reached. Contact your parish directly.');
    $row=['by'=>$id,'target'=>$target,'time'=>time(),'details'=>$text,'receipt'=>$receipt];
    require_valid(add_option('sv_incident_'.wp_generate_uuid4(),$row,'',false),'Could not save this report. Contact your parish directly.');
    if (!communications_paused()) {
        $to=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
        if ($to) send_email('roster_safety',$to,'Serviam · Private message report',
            'A new report needs review. Open Serviam → Dashboard → Private message safety. Please review within 24 hours.');
    }
    return 'Report sent to parish administrators. For urgent concerns contact the parish directly.';
}

function roster_safety_controls($id,$target,$open=false) {
    $pid=$target['id'];
    echo '<details'.($open?' open':'').'><summary>'.esc_html($target['name']).($target['blocked']?' · Blocked':'').' · Report or '.($target['blocked']?'unblock':'block').'</summary>';
    $start=static function($op) use($id,$pid) {
        portal_form('roster_safety',$id);
        hidden('recipient',$pid);
        hidden('safety_op',$op);
    };
    $start($target['blocked']?'unblock':'block');
    finish($target['blocked']?'Unblock private messages':'Block private messages');
    $start('report');
    echo '<label>Message<select name="reference"><option value="">Other or older message</option>';
    foreach ($target['recent'] as $r) echo '<option value="'.esc_attr($r['ref']).'">'.esc_html($r['label']).'</option>';
    echo '</select></label><label>Describe the problem or paste relevant text. Parish administrators see your name and report. Leave out unrelated personal details.<textarea required maxlength="2000" rows="4" name="details"></textarea></label>';
    finish('Report to parish');
    echo '</details>';
}

function roster_screen_text($note) {
    // Collapse hidden formatting and spacing without changing the delivered message.
    $plain=preg_replace('/[\p{Cf}\p{Mn}]+/u','',$note);
    $plain=preg_replace('/\s+/u',' ',trim($plain));
    $compact=preg_replace('/[^\pL\pN]/u','',strtolower($plain));
    $blocked=['kill yourself','i will kill you',"i'll kill you",'i will hurt you',"i'll hurt you",'fuck you','send nudes','you piece of shit','send me your password','send your login code'];
    foreach (array_merge($blocked,(array)get_option('sv_moderation_phrases',[])) as $term) {
        $match=preg_replace('/[^\pL\pN]/u','',strtolower($term));
        if ($match!=='' && str_contains($compact,$match)) return false;
    }
    return preg_match_all('~\b(?:https?://|www\.)~iu',$plain)<4
        && !preg_match('~\b(?:https?://)[^\s/]+@|(?:bit\.ly|tinyurl\.com)/~iu',$plain);
}

function roster_safety_reminders() {
    if (communications_paused() || get_transient('sv_safety_reminded')) return;
    foreach (safety_keys('sv_incident_') as $key) {
        $row=get_option($key);
        if (!$row || $row['time']>time()-DAY_IN_SECONDS) continue;
        $address=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
        if ($address && send_email('roster_safety',$address,'Serviam · Message safety review overdue',
            'One or more reports have been open for at least 24 hours. Review Private message safety on the Serviam dashboard.')) {
            set_transient('sv_safety_reminded',1,DAY_IN_SECONDS);
        }
        break;
    }
}

function roster_safety_dashboard($state) {
    if (!current_user_can('manage_options')) return;
    $pending=safety_keys('sv_incident_');
    $muted=safety_keys('sv_muted_');
    $label=fn($id)=>esc_html(($state['people'][$id]['name']??'Former minister').' (#'.$id.')');
    $button=static function($key,$op,$title) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_moderate');
        hidden('record',$key);
        hidden('decision',$op);
        wp_nonce_field("sv_review_$key$op","sv_nonce_$key$op");
        if ($op==='close') echo '<label><input type="checkbox" required name="reviewed" value="1"> I reviewed this report and am ready to delete it.</label>';
        finish($title);
    };
    echo '<details class="uk-card uk-card-default uk-card-body" id="message-safety"'.($pending?' open':'').'><summary>Private message safety · '.count($pending).' open reports · '.count($muted).' restricted</summary><p>Review within 24 hours. Contact the reporter privately. A restriction stops private roster messages in both directions. Closing deletes the report and leaves restrictions in place.</p>';
    echo '<details><summary>Additional blocked phrases</summary><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    hidden('action','serviam_moderate');
    hidden('record','phrases');
    hidden('decision','save');
    wp_nonce_field('sv_review_phrasessave','sv_nonce_phrasessave');
    echo '<label>One phrase per line. Applies to all roster messages. Use specific phrases to avoid blocking ordinary words.<textarea rows="4" name="phrases" maxlength="2000">'.esc_textarea(implode("\n",(array)get_option('sv_moderation_phrases',[]))).'</textarea></label>';
    finish('Save phrases');
    echo '</details><p>Open reports stay here until closed. Remove details after review. An overdue reminder goes to the parish administrator daily when email is available.</p>';
    foreach ($pending as $key) {
        $r=get_option($key);
        if (!$r) continue;
        $id=$r['target'];
        if ($r['time']<=time()-DAY_IN_SECONDS) echo '<strong>Overdue · Review now</strong>';
        $receipt=$r['receipt'];
        echo '<article><h3>'.$label($id).'</h3><p>Reported by '.$label($r['by']).' · '.esc_html(wp_date('M j, Y g:i a',$r['time'])).'</p>';
        echo '<p>'.($receipt?'Email accepted '.esc_html(wp_date('M j, Y g:i:s a',$receipt['time']).' · '.($state['roles'][$receipt['role']]??'Former ministry')):'No linked message').'</p>';
        echo '<p>Reporter’s account (unverified)</p><blockquote>'.nl2br(esc_html($r['details'])).'</blockquote>';
        if (!get_option("sv_muted_$id")) $button($key,'restrict','Restrict private messaging');
        else echo '<p>Messaging restricted</p>';
        $button($key,'close','Close and delete report');
        echo '</article>';
    }
    foreach ($muted as $key) {
        echo '<p>'.$label((int)substr($key,9)).' · Restricted</p>';
        $button($key,'restore','Restore private messaging');
    }
    echo '</details>';
}

add_action('admin_post_serviam_moderate',function(){
    if (!current_user_can('manage_options')) wp_die('Administrator access required.');
    $key=field('record');
    $op=field('decision');
    check_admin_referer("sv_review_$key$op","sv_nonce_$key$op");
    $ok=false;
    if ($key==='phrases' && $op==='save') {
        $text=sanitize_textarea_field(wp_unslash($_POST['phrases']??''));
        if (strlen($text)>8000) wp_die('Phrase list is too long.');
        $list=array_values(array_filter(array_map('trim',explode("\n",$text)),'strlen'));
        $ok=update_option('sv_moderation_phrases',$list,false) || get_option('sv_moderation_phrases')===$list;
    }
    if ($op==='restore' && preg_match('/^sv_muted_[0-9]+$/D',$key)) $ok=delete_option($key);
    if (preg_match('/^sv_incident_[a-f0-9-]{36}$/D',$key) && ($r=get_option($key))) {
        if ($op==='restrict') $ok=add_option('sv_muted_'.$r['target'],time(),'',false);
        if ($op==='close' && ($_POST['reviewed']??'')==='1') $ok=delete_option($key);
    }
    if (!$ok) wp_die('Could not apply the change. Refresh your dashboard.');
    wp_safe_redirect((wp_get_referer()?:url('dashboard')).'#message-safety');
    exit;
});
