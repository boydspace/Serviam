<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const AC_INTERVALS=[0=>'Off',1=>'Every day',2=>'Every 2 days',3=>'Every 3 days',7=>'Weekly'];
function availability_campaign_url() {
    return add_query_arg('template','availability_campaigns',url('messages'));
}

function ac_members($state,$campaign) {
    $members=[];
    foreach ($state['people'] as $id=>$p) {
        if (ac_member($campaign,$id,$p)) $members[$id]=$p;
    }
    return $members;
}

function ac_member($campaign,$id,$p) {
    return !empty($p['active']) && array_intersect($campaign['roles'],$p['roles']??[])
        && (!isset($campaign['audience']) || isset($campaign['audience'][$id]));
}

function ac_requests($state,$id) {
    $items=[];
    foreach ($state['availability_campaigns']??[] as $key=>$c) {
        if (!ac_open($c) || !ac_member($c,$id,$state['people'][$id]??[])) continue;
        $items[]=['key'=>(string)$key,'name'=>$c['name'],'from'=>$c['from'],'to'=>$c['to'],
            'deadline'=>$c['deadline'],'confirmed'=>isset($c['responses'][$id])];
    }
    usort($items,fn($a,$b)=>[$a['confirmed'],$a['deadline']]<=>[$b['confirmed'],$b['deadline']]);
    return $items;
}

function ac_open($c) {
    return $c['status']==='active' && $c['deadline']>=current_time('Y-m-d');
}

function ac_change(&$state) {
    $action=field('ac_action');
    $today=current_time('Y-m-d');
    if ($action==='create') {
        $input=plan_input($state);
        dates($input['from'],$input['to']);
        $deadline=field('deadline');
        day($deadline);
        require_valid($deadline>=$today && $deadline<=$input['from'],'Choose a deadline from today through the first schedule date.');
        $interval=field('interval');
        require_valid(isset(AC_INTERVALS[$interval]) && $input['roles'] && $input['name']!=='','Choose ministries, a campaign name and reminder frequency.');
        $c=array_intersect_key($input,array_flip(['name','from','to','roles']))+['deadline'=>$deadline,'interval'=>(int)$interval,'status'=>'draft','responses'=>[]];
        require_valid(ac_members($state,$c),'No active ministers in these ministries.');
        $state['availability_campaigns'][wp_generate_uuid4()]=$c;
        return 'Draft saved. Review recipients before sending.';
    }
    $key=field('ac_key');
    require_valid(isset($state['availability_campaigns'][$key]));
    $c=&$state['availability_campaigns'][$key];
    if ($action==='start') {
        require_valid($c['status']==='draft' && $c['deadline']>=$today,'Choose a current draft.');
        require_valid(!transmission_paused(),'Resume communications before launching.');
        $c['audience']=array_fill_keys(array_keys(ac_members($state,$c)),true);
        require_valid($c['audience'],'No active recipients.');
        $c['status']='active';
        return 'Collection started. Check recipient status below.';
    }
    require_valid($action==='close' && $c['status']!=='closed');
    if ($c['status']==='draft') {
        unset($state['availability_campaigns'][$key]);
        return 'Draft discarded.';
    }
    $c['status']='closed';
    return 'Campaign closed. Saved availability is unchanged.';
}

function ac_confirm(&$state,$id,$keys) {
    require_valid(owned($state['people'][$id]??null,$id),'This profile is unavailable.');
    ac_record_responses($state,$id,$keys);
}

// Each caller authorizes the profile through its own authenticated session.
function ac_record_responses(&$state,$id,$keys) {
    foreach ($keys as $key) {
        $c=is_string($key)?($state['availability_campaigns'][$key]??null):null;
        require_valid($c && ac_open($c) && ac_member($c,$id,$state['people'][$id]??[]),'This availability request is no longer open for this profile. Refresh and try again.');
        $state['availability_campaigns'][$key]['responses'][$id]=time();
    }
}

function ac_portal($state,$profiles,$home=false) {
    foreach ($state['availability_campaigns']??[] as $key=>$c) {
        if (!ac_open($c)) continue;
        foreach (array_intersect_key($profiles,ac_members($state,$c)) as $id=>$name) {
            $title=esc_html($c['name'].' · '.period_text($c));
            if (isset($c['responses'][$id])) {
                if (!$home) echo '<p><strong>Confirmed</strong> · '.$title.'</p>';
                continue;
            }
            $due=esc_html(day($c['deadline'])->format('M j, Y'));
            if ($home) {
                echo '<p class="uk-alert-primary uk-padding-small"><a href="'.sv_link(['sv_page'=>'availability']).'">Review availability for '.esc_html($name).'</a> · '.$title.' · Due '.$due.'</p>';
            } else {
                echo '<p class="uk-alert-primary uk-padding-small"><label><input type="checkbox" name="ac_confirm[]" value="'.esc_attr($key).'"> Confirm my availability for <strong>'.$title.'</strong></label><br>Due '.$due.'. Review your dates below, then save even if nothing changed.</p>';
            }
        }
    }
}

function ac_values($c,$p) {
    return ['name'=>$p['name'],'first_name'=>($p['first_name']??'')?:$p['name'],'campaign'=>$c['name'],
        'period'=>period_text($c),'deadline'=>day($c['deadline'])->format('F j, Y'),
        'portal'=>add_query_arg('sv_page','availability',volunteer_url())];
}

function ac_dispatch($only='') {
    if (!$only && !tick_may_run('availability')) return;
    global $wpdb;
    if (transmission_paused()) return;
    $lock='sv_avail_'.md5(DB_NAME.$wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return;
    try {
        [$state]=read_state();
        $budget=40;
        foreach ($state['availability_campaigns']??[] as $key=>$c) {
            if (($only && $only!==$key) || !ac_open($c)) continue;
            $option='serviam_ac_'.$key;
            wp_cache_delete($option,'options');
            $log=get_option($option,[]);
            $eligible=ac_members($state,$c);
            foreach (array_diff_key($eligible,$log)+$eligible as $id=>$p) {
                if (isset($c['responses'][$id]) || !is_email($p['email']??'')) continue;
                $previous=$log[$id]??[];
                if ($previous && (!$c['interval'] || $previous['at']+$c['interval']*DAY_IN_SECONDS>time())) continue;
                if (!$budget || transmission_paused()) return;
                [$fresh]=read_state();
                $live=$fresh['availability_campaigns'][$key]??null;
                if (!$live || !ac_open($live)) break;
                if (isset($live['responses'][$id]) || !isset(ac_members($fresh,$live)[$id]) || $fresh['people'][$id]['email']!==$p['email']) continue;
                $kind=!empty($previous['accepted'])?'availability_reminder':'availability_invite';
                [$subject,$body]=render_message($fresh,$kind,ac_values($live,$fresh['people'][$id]));
                $log[$id]=['at'=>time(),'status'=>'Pending','accepted'=>!empty($previous['accepted'])];
                if (!update_option($option,$log,false)) return;
                $ok=send_email($kind,$p['email'],$subject,$body);
                $log[$id]['status']=$ok?'Sent':'Failed';
                if ($ok) $log[$id]['accepted']=true;
                update_option($option,$log,false);
                $budget--;
            }
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
add_action('parish_reminder_tick',__NAMESPACE__.'\ac_dispatch',24,0);

function ac_screen($state) {
    echo '<section><h2>Availability campaigns</h2><p>Ask active ministers to review their dates before you create a schedule. A minister in several selected ministries gets one invitation. Shared addresses receive one per profile.</p>';
    form('availability_campaign');
    hidden('ac_action','create');
    input('Campaign name','schedule_name','','text',true);
    echo '<div class="line">';
    input('Schedule starts','starts','','date',true);
    input('Schedule ends','ends','','date',true);
    input('Respond by','deadline','','date',true);
    echo '<label>Remind nonresponders';
    dropdown('interval',AC_INTERVALS,7);
    echo '</label></div>';
    checks('Ministries','ministries',$state['roles'],[]);
    finish('Preview recipients',true);
    echo '<p>Preview saves a draft without sending email. Serviam sends up to 40 invitations at launch and processes remaining messages on hourly checks. Customize the <a href="'.esc_url(add_query_arg('template','availability_invite',url('messages'))).'">invitation</a> or <a href="'.esc_url(add_query_arg('template','availability_reminder',url('messages'))).'">reminder</a>.</p></section>';
    foreach (array_reverse($state['availability_campaigns']??[],true) as $key=>$c) {
        $draft=$c['status']==='draft';
        $members=ac_members($state,$c);
        $pending=array_diff_key($members,$c['responses']);
        $missing=array_filter($pending,fn($p)=>!is_email($p['email']??''));
        $total=count($members);
        $done=$total-count($pending);
        $status=$c['status']==='active' && !ac_open($c)?'Deadline passed':ucfirst($c['status']);
        echo '<section><h2>'.esc_html($c['name']).' · '.$status.'</h2><p>'.esc_html(period_text($c).' · '.implode(', ',array_intersect_key($state['roles'],array_flip($c['roles'])))).'</p>';
        echo '<p>Due '.esc_html(day($c['deadline'])->format('M j, Y')).' · Reminders · '.esc_html(AC_INTERVALS[$c['interval']]).'</p>';
        echo '<p><strong>'.$done.' of '.$total.' confirmed</strong> · '.count($pending).' outstanding · '.count($missing).' without a valid email</p>';
        $log=get_option('serviam_ac_'.$key,[]);
        foreach (['Awaiting confirmation'=>$pending,'Confirmed'=>array_diff_key($members,$pending)] as $heading=>$list) {
            if (!$list) continue;
            echo '<details'.($c['status']!=='closed' && $heading==='Awaiting confirmation'?' open':'').'><summary>'.esc_html($heading).' ('.count($list).')</summary><div style="overflow:auto;max-height:320px"><table class="widefat striped"><thead><tr><th>Minister</th><th>Last email</th><th>Response</th></tr></thead><tbody>';
            foreach ($list as $id=>$p) {
                $mail=$log[$id]??null;
                $label=$mail?$mail['status'].' · '.wp_date('M j, g:i a',$mail['at']):($draft?'Ready':'Not sent');
                if (isset($missing[$id])) $label='Missing email';
                echo '<tr><td>'.esc_html($p['name']).'</td><td>'.esc_html($label).'</td><td>'.esc_html(isset($c['responses'][$id])?wp_date('M j, g:i a',$c['responses'][$id]):'Pending').'</td></tr>';
            }
            echo '</tbody></table></div></details>';
        }
        if ($draft && $members) {
            [$subject,$body]=render_message($state,'availability_invite',ac_values($c,reset($members)));
            echo '<details><summary>Preview first invitation</summary><p><strong>'.esc_html($subject).'</strong></p><p>'.nl2br(esc_html($body)).'</p></details>';
        }
        echo '<div class="line">';
        if ($draft && $members && $c['deadline']>=current_time('Y-m-d') && !communications_paused()) {
            form('availability_campaign','Start collecting availability and send '.($total-count($missing)).' invitations?');
            hidden('ac_key',$key);
            hidden('ac_action','start');
            finish('Start campaign and send invitations',true);
        }
        if (!$draft && isset(management_tabs($state,true)['schedule'])) {
            echo '<a class="button" href="'.esc_url(add_query_arg(['wizard'=>1,'ac'=>$key,'from'=>$c['from'],'to'=>$c['to']],url('schedule'))).'">Create schedule</a>';
        }
        if ($c['status']!=='closed') {
            form('availability_campaign','Close this campaign and stop collecting responses? Saved dates will remain in place.');
            hidden('ac_key',$key);
            hidden('ac_action','close');
            finish($draft?'Discard draft':'Close campaign');
        }
        echo '</div></section>';
    }
}

function ac_review($state,$input) {
    foreach ($state['availability_campaigns']??[] as $c) {
        if ($c['status']==='draft' || $input['from']!==$c['from'] || $input['to']!==$c['to']) continue;
        $c['roles']=array_intersect($c['roles'],$input['roles']);
        $members=ac_members($state,$c);
        if (!$members) continue;
        $pending=array_diff_key($members,$c['responses']);
        echo '<details><summary>'.esc_html($c['name']).' · '.count($pending).' of '.count($members).' awaiting confirmation</summary><p>Scheduling uses saved dates for everyone, including nonresponders.</p>';
        if ($pending) echo '<p>'.esc_html(implode(', ',array_column($pending,'name'))).'</p>';
        echo '</details>';
    }
}
