<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function portal_heading($state) {
    $button='';
    if (management_tabs($state)) {
        $url=manager_url();
        parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$params);
        ob_start();
        echo '<form class="sv-management-button" method="get" action="'.esc_url($url).'">';
        foreach ($params as $key=>$value) hidden($key,$value);
        echo '<button type="submit">Parish Administration</button></form>';
        $button=ob_get_clean();
    }
    return '<div class="sv-brand">'.serviam_brand($state).$button.'</div>';
}

function sv_link($args) {
    return esc_url(add_query_arg($args,remove_query_arg(['opening','roster_saved','signin_failed','code_sent','password_error'])));
}

function portal_menu_pages($state) {
    $pages=['home'=>'Home','assignments'=>'My schedule','parish'=>'Full schedule','openings'=>'Volunteer','substitutes'=>'Substitutes','availability'=>'Availability'];
    $a=$GLOBALS['serviam_account']??[];
    if (roster_memberships($state)) $pages['roster']='Ministry roster';
    elseif (!empty($a['holders']??$a['people']??[])) $pages['roster']='Message safety';
    if (count(portal_profile_ids())>1) $pages['assignments']='Family calendar';
    if (!empty($a['leader_access']) || !empty($a['roles'])) $pages['leader']='Ministry leader';
    if (management_tabs($state)) {
        if (!current_user_can('manage_options') && !portal_profile_ids()) $pages=[];
        $pages['manage']='Parish administration';
        $pages['parish']='Full schedule';
    }
    if (bulletin_list($state,true)) $pages['announcements']='Announcements';
    $pages['login']='Account';
    $pages['help']='Help';
    return $pages;
}

function portal_navigation($state) {
    $pages=portal_menu_pages($state);
    $page=manager_page($state)?'manage':(!empty($_GET['opening'])?'openings':($_GET['sv_page']??''));
    if ($page==='' && (isset($_GET['sv_view']) || isset($_GET['sv_month']) || isset($_GET['sv_person']) || isset($_GET['sv_feed']))) $page='assignments';
    if (!is_string($page) || !isset($pages[$page])) $page=array_key_first($pages);
    echo '<nav class="sv-tabs" aria-label="Minister portal">';
    foreach ($pages as $key=>$label) {
        if ($key==='manage') continue;
        $link=sv_link(['sv_page'=>$key]+array_fill_keys(['sv_renew','tab','edit','account','access','template','sv_year','add_year','ministry','minister','plan','wizard','focus_date','notice','copy','from','to','diagnostics','sv_person','sv_view','sv_month','sv_feed','sv_to','password_saved','sv_role','sv_service','sv_available'],false));
        echo '<a href="'.$link.'"'.($page===$key?' aria-current="page"':'').'>'.$label.'</a>';
    }
    echo '</nav><h2>'.($page==='home'?(count(portal_profile_ids())>1?'Family overview':'My overview'):($page==='help'?'Minister Help Center':$pages[$page])).'</h2>';
    return $page;
}

function parish_position($state,$slot) {
    $id=$slot['original']??$slot['who'];
    $person=$state['people'][$id]??[];
    $name=$id?($person['name']??'Assigned'):'Open position';
    if (($state['family_types'][$id]['type']??'')==='child') $name=trim($person['first_name']??'')?:'Assigned';
    return [$id,$name];
}

function portal_coverage_label($state,$slot,$description) {
    [$id,$name]=parish_position($state,$slot);
    return ($id && $name && $name!=='Assigned' ? 'Cover for '.$name.' · ' : 'Cover ').$description;
}

function parish_position_actions($state,$profiles,$busy,$key,$i,$op) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    $action=$op==='cover'?'Cover':'Sign up';
    foreach ($profiles as $person=>$label) {
        if ($person===$slot['who'] || !can_volunteer($state,$person,$key,$i,$busy)) continue;
        echo '<div class="sv-direct-signup">';
        portal_form($op,$person,$key,$i);
        $text=count($profiles)>1?$action.' as '.$label:$action;
        $target=$op==='cover'?' for '.parish_position($state,$slot)[1]:'';
        echo '<button aria-label="'.esc_attr($text.$target.' · '.$state['roles'][$slot['role']].' · '.event_title($state,$event)).'">'.esc_html($text).'</button></form></div>';
    }
}

function parish_sub_button($state,$key,$i,$name) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    $withdraw=!empty($slot['request']);
    $text=$withdraw?'Withdraw request':'Request a substitute';
    echo '<div class="sv-direct-signup sv-sub-action">';
    portal_form($withdraw?'withdraw':'request',$slot['who'],$key,$i);
    echo '<button aria-label="'.esc_attr($text.' · '.$name.' · '.$state['roles'][$slot['role']].' · '.event_title($state,$event)).'">'.esc_html($text).'</button></form></div>';
}

function schedule_profiles($state) {
    $profiles=[];
    foreach (portal_profile_ids() as $id) {
        $person=$state['people'][$id]??null;
        if (owned($person,$id)) $profiles[$id]=$person['name'];
    }
    return $profiles;
}

function available_position($state,$profiles,$busy,$key,$i) {
    $event=$state['events'][$key];
    $slot=$event['slots'][$i];
    if ($slot['who']?!coverage_open($event,$slot):!signup_open($state,$event,$slot)) return false;
    foreach ($profiles as $id=>$name) {
        if ($id!==$slot['who'] && can_volunteer($state,$id,$key,$i,$busy)) return true;
    }
    return false;
}

function parish_schedule($state,$busy,$preview) {
    $eligible=schedule_profiles($state);
    $profiles=$preview?[]:$eligible;
    $available=($_GET['sv_available']??'')==='1';
    $roles=$services=$days=$matches=[];
    $today=current_time('Y-m-d');
    $list=($_GET['sv_view']??'')==='list';
    foreach ($state['events'] as $event) {
        if (!$event['live']) continue;
        $services[$event['service']]=$state['services'][$event['service']]['name'];
        foreach ($event['slots'] as $slot) $roles[$slot['role']]=$state['roles'][$slot['role']];
    }
    natcasesort($services);
    natcasesort($roles);
    $role=absint($_GET['sv_role']??0);
    $service=absint($_GET['sv_service']??0);
    if (!isset($roles[$role])) $role=0;
    if (!isset($services[$service])) $service=0;
    foreach (active_cancellations($state) as $record) {
        echo '<article role="status"><strong>Cancelled · '.esc_html($record['title']).'</strong><p>'.esc_html($record['reason']).'</p></article>';
    }
    echo '<p>Published services for the whole parish. Choose a date to see who is scheduled.</p><form class="sv-parish-filters" method="get">';
    foreach (['page_id','p','serviam_portal','serviam_view','sv_page','sv_view','sv_month'] as $param) {
        if (isset($_GET[$param]) && is_string($_GET[$param])) hidden($param,sanitize_key($_GET[$param]));
    }
    echo '<label>Ministry';
    dropdown('sv_role',[0=>'All ministries']+$roles,$role);
    echo '</label><label>Service';
    dropdown('sv_service',[0=>'All services']+$services,$service);
    echo '</label><label class="sv-available"><input type="checkbox" name="sv_available" value="1" '.checked($available,true,false).'> '.(count($eligible)>1?'Only openings and substitute requests someone in my family can cover':'Only openings and substitute requests I can cover').'</label><button>Apply filters</button>';
    if ($role || $service || $available) echo '<a href="'.sv_link(['sv_role'=>false,'sv_service'=>false,'sv_available'=>false]).'">Clear filters</a>';
    echo '</form>';
    foreach ($state['events'] as $key=>$e) {
        if (!$e['live'] || ($service && $e['service']!==$service)) continue;
        if ($role && !in_array($role,array_column($e['slots'],'role'),true)) continue;
        if ($list && $e['date']<$today) continue;
        if ($available) {
            foreach ($e['slots'] as $i=>$slot) {
                if ($role && $slot['role']!==$role) continue;
                if (available_position($state,$eligible,$busy,$key,$i)) $matches[$key][$i]=true;
            }
            if (empty($matches[$key])) continue;
        }
        $days[$e['date']][]=[$e['start'],$key,null];
    }
    [$days]=schedule_view($state,$days,[],[],true,['role'=>$role,'service'=>$service,'available'=>(int)$available]);
    if (!$days) echo '<p class="sv-empty">'.($list?'No matching services from today.':'No matching services this month.').'</p>';
    foreach ($days as $date=>$rows) {
        echo '<section class="sv-day" id="sv-'.$date.'"><h3>'.day($date)->format('l, F j, Y').'</h3>';
        foreach ($rows as [$time,$key]) {
            $event=$state['events'][$key];
            echo '<div class="sv-parish-service" data-sv-service="'.esc_attr(hash('sha256',(string)$key)).'"><strong>'.esc_html(clock_time($time).' · '.$services[$event['service']]).'</strong><dl>';
            $groups=$open=$requests=$mine=[];
            foreach ($event['slots'] as $i=>$slot) {
                if ($role && $slot['role']!==$role) continue;
                if ($available && empty($matches[$key][$i])) continue;
                // Show the scheduled person, never who checked in as a fill-in.
                [,$name]=parish_position($state,$slot);
                $groups[$slot['role']]??=[];
                if ($slot['who'] && coverage_open($event,$slot)) $requests[$slot['role']][$i]=$name;
                elseif (isset($profiles[$slot['who']]) && empty($slot['arrival']) && upcoming($event)) $mine[$slot['role']][$i]=$name;
                else $groups[$slot['role']][]=$name;
                if ($profiles && signup_open($state,$event,$slot)) $open[$slot['role']]??=$i;
            }
            foreach ($groups as $r=>$names) {
                echo '<dt>'.esc_html($roles[$r]).'</dt><dd>'.esc_html(implode(', ',$names));
                if (isset($open[$r])) parish_position_actions($state,$profiles,$busy,$key,$open[$r],'signup');
                foreach ($mine[$r]??[] as $i=>$name) {
                    echo '<div class="sv-own-assignment"><strong>'.esc_html($name).'</strong>';
                    parish_sub_button($state,$key,$i,$name);
                    echo '</div>';
                }
                foreach ($requests[$r]??[] as $i=>$name) {
                    echo '<div class="sv-cover-request"><strong>'.esc_html($name).'</strong> <span>Substitute requested</span>';
                    if (isset($profiles[$event['slots'][$i]['who']])) parish_sub_button($state,$key,$i,$name);
                    parish_position_actions($state,$profiles,$busy,$key,$i,'cover');
                    echo '</div>';
                }
                echo '</dd>';
            }
            echo '</dl></div>';
        }
        echo '</section>';
    }
}

function portal_schedule($state,$profiles,$admin) {
    if ($profiles) subscription_panel($state,$admin);
    $person=absint($_GET['sv_person']??0);
    $colors=[];
    if (count($profiles)>1) {
        $palette=['#4941af','#203451','#b53562','#a55408','#1265b2','#793896','#475373','#ac372d'];
        $ids=array_keys($profiles);
        sort($ids,SORT_NUMERIC);
        foreach ($ids as $index=>$id) {
            $color=$palette[$index]??'hsl('.(205+(($index*53)%175)).' 60% 36%)';
            $colors[$id]=' style="--sv-person:'.$color.'"';
        }
        echo '<nav class="sv-pills" aria-label="Family schedules">';
        if (!isset($profiles[$person])) $person=0;
        foreach ([0=>'Everyone']+$profiles as $id=>$name) {
            echo '<a href="'.sv_link(['sv_person'=>$id]).'"'.($person===$id?' aria-current="true"':'').($colors[$id]??'').'>'.esc_html($name).'</a>';
        }
        echo '</nav>';
        if ($person) $profiles=[$person=>$profiles[$person]];
    }
    ack_portal($state,$profiles,$admin);
    $days=[];
    foreach ($state['events'] as $key=>$event) {
        if (!$event['live'] || !upcoming($event)) continue;
        foreach ($event['slots'] as $i=>$slot) {
            if (isset($profiles[$slot['who']])) $days[$event['date']][]=[$event['start'],$key,$i];
        }
    }
    ksort($days);
    foreach ($days as $date=>$rows) sort($days[$date]);
    [$days,$list]=schedule_view($state,$days,$profiles,$colors,false,['person'=>count($profiles)===1?array_key_first($profiles):0]);
    personal_schedule_rows($state,$days,$list,$profiles,$colors,$admin);
}

function schedule_view($state,$days,$profiles=[],$colors=[],$parish=false,$filters=[]) {
    $today=current_time('Y-m-d');
    $month=$_GET['sv_month']??'';
    if (!is_string($month) || !preg_match('/^[1-9]\d{3}-(0[1-9]|1[012])$/D',$month)) {
        $month=substr($today,0,7);
        foreach ($days as $date=>$_) if ($date>=$today) {
            $month=substr($date,0,7);
            break;
        }
    }
    $first=day($month.'-01');
    $list=($_GET['sv_view']??'')==='list';
    echo '<div class="sv-tools"><div>';
    if ($list) echo '<strong>'.($parish?'Services from today':'All upcoming assignments').'</strong>';
    else {
        echo '<a aria-label="Previous month" href="'.sv_link(['sv_month'=>$first->modify('-1 month')->format('Y-m')]).'">‹</a>';
        echo '<strong>'.$first->format('F Y').'</strong>';
        echo '<a aria-label="Next month" href="'.sv_link(['sv_month'=>$first->modify('+1 month')->format('Y-m')]).'">›</a>';
        echo '<a href="'.sv_link(['sv_month'=>substr($today,0,7)]).'">Today</a>';
    }
    echo '</div><nav aria-label="Schedule view">';
    foreach (['calendar'=>'Calendar','list'=>'List'] as $mode=>$label) {
        echo '<a href="'.sv_link(['sv_view'=>$mode]).'"'.($list===($mode==='list')?' aria-current="true"':'').'>'.$label.'</a>';
    }
    echo '</nav>';
    if ($days && ($list || array_filter(array_keys($days),fn($date)=>str_starts_with($date,$month)))) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        hidden('action','serviam_schedule_pdf');
        hidden('portal_token',portal_token());
        hidden('scope',$parish?'parish':'personal');
        hidden('month',$list?'list':$month);
        if (current_user_can('manage_options') && !empty($GLOBALS['serviam_account']['preview'])) hidden('preview',absint($_GET['serviam_view']??0));
        foreach ($filters as $key=>$value) hidden($key,$value);
        finish('Export PDF');
    }
    echo '</div>';
    if (!$list) {
        echo '<div class="sv-month">';
        foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $weekday) echo '<b>'.$weekday.'</b>';
        $offset=(int)$first->format('w');
        for ($n=1-$offset;$n<=ceil(($offset+$first->format('t'))/7)*7-$offset;$n++) {
            if ($n<1 || $n>$first->format('t')) {echo '<div class="sv-blank"></div>';continue;}
            $date=sprintf('%s-%02d',$month,$n);
            echo '<div><time datetime="'.$date.'"'.($today===$date?' aria-current="date"':'').'>'.$n.'</time>';
            if (isset($days[$date])) {
                echo '<a href="#sv-'.$date.'"><b>'.count($days[$date]).'<span class="uk-hidden-visually">'.($parish?' services':' assignments').'</span></b>';
                foreach ($days[$date] as [$time,$key,$i]) {
                    if ($parish) {
                        echo '<span>'.esc_html(clock_time($time).' · '.$state['services'][$state['events'][$key]['service']]['name']).'</span>';
                        continue;
                    }
                    $slot=$state['events'][$key]['slots'][$i];
                    $id=$slot['who'];
                    echo '<span'.($colors[$id]??'').'>'.($colors?'<strong>'.esc_html($profiles[$id]).'</strong><br>':'').esc_html(clock_time($time).' · '.$state['roles'][$slot['role']]).'</span>';
                    if ($colors) echo '<i aria-hidden="true"'.$colors[$id].'></i>';
                }
                echo '</a>';
            }
            echo '</div>';
        }
        echo '</div>';
        $days=array_filter($days,fn($date)=>str_starts_with($date,$month),ARRAY_FILTER_USE_KEY);
    }
    return [$days,$list];
}

function personal_schedule_rows($state,$days,$list,$profiles,$colors,$admin) {
    if ($admin) echo '<fieldset disabled class="serviam-preview">';
    if (!$days) echo '<p class="sv-empty">'.($list?'No upcoming published assignments.':'No upcoming assignments this month.').'</p>';
    foreach ($days as $date=>$rows) {
        echo '<section class="sv-day" id="sv-'.$date.'"><h3>'.day($date)->format('l, F j, Y').'</h3>';
        foreach ($rows as [$time,$key,$i]) {
            $e=$state['events'][$key];
            $slot=$e['slots'][$i];
            $id=$slot['who'];
            echo '<article'.($colors[$id]??'').'><div><strong>'.esc_html(clock_time($time).' – '.clock_time($e['end']).' · '.$state['services'][$e['service']]['name']).'</strong><br>'.esc_html($profiles[$id].' · '.$state['roles'][$slot['role']]).'<br><a target="_blank" rel="noopener noreferrer" href="'.esc_url(google_calendar($state,$e,$slot)).'">Add to Google Calendar</a></div>';
            if (!empty($slot['arrival'])) echo 'Signed in';
            elseif (empty($slot['request'])) {
                portal_form('request',$id,$key,$i);
                finish('Request a substitute');
            } else {
                echo '<div>Coverage requested. You remain assigned until someone accepts.';
                portal_form('withdraw',$id,$key,$i);
                finish('Withdraw request');
                echo '</div>';
            }
            echo '</article>';
        }
        echo '</section>';
    }
    foreach ($profiles as $id=>$name) {
        portal_form('calendar',$id);
        finish('Download calendar (.ics) · '.$name);
    }
    if ($admin) echo '</fieldset>';
}
