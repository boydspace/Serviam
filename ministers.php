<?php
namespace ParishRoster;
defined('ABSPATH') || exit;
require_once __DIR__.'/families.php';

const DIRECTORY_NOTICES=[
    'reminders'=>'Assignment reminders',
    'changes'=>'Assignment changes',
    'signup'=>'Volunteer openings',
    'cover'=>'Substitute requests',
    'groups'=>'Group messages'
];

function minister_directory($families=false,$state=null) {
    global $parish_context;
    echo '<section id="minister-directory" data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr($parish_context['_wpnonce']).'">';
    echo '<div class="plan-title"><h2>'.($families?'Families':'Ministers').' <small id="minister-count"></small></h2><button type="button" class="button button-primary" '.($families?'data-family-edit=""':'data-minister="0"').' disabled>'.($families?'+ Create family':'+ Add minister').'</button></div>';
    echo '<div class="minister-tools"><input type="search" aria-label="Search directory" placeholder="'.($families?'Search by family, member or contact':'Search by name, family, contact or ministry').'">';
    if (!$families) {
        echo '<select data-text-filter aria-label="Filter by text consent"><option value="">All text preferences</option><option value="yes">Opted in to texts</option><option value="no">No text opt-in</option><optgroup label="Opted in by category">';
        foreach (DIRECTORY_NOTICES as $type=>$label) echo '<option value="'.$type.'">'.esc_html($label).'</option>';
        echo '</optgroup></select>';
        if ($state && management_allowed($state,'invite_texts')) echo '<button type="button" class="button" data-invite-texts>Invite ministers to receive texts</button>';
        export_picker('people');
    }
    echo '</div><noscript>Enable JavaScript to manage this directory.</noscript><p role="status">Loading…</p><button type="button" class="button" data-retry hidden>Reload directory</button>';
    if (!$families) echo '<div class="minister-head"><b>Minister &amp; family</b><b>Contact &amp; notifications</b><b>Ministries</b><b>Preferred services</b></div>';
    echo '<div id="minister-rows" '.($families?'hidden':'').'></div>';
    echo '<div id="family-rows" hidden></div><dialog aria-labelledby="minister-heading"><div class="minister-heading"><h2 id="minister-heading">Minister</h2><button type="button" aria-label="Close" data-close>×</button></div><div id="minister-content"></div></dialog></section>';
}

// Keep the existing storage and CSV key. Only an explicit link can create a new group.
function resolve_family(&$people,$id,$familyNames=[]) {
    $current=$people[$id]['family']??'';
    if (!isset($_POST['relative_id'])) return $current;
    $choice=field('relative_id',false);
    if ($choice==='keep') return $current;
    if ($choice==='') return '';
    if (str_starts_with($choice,'family:')) {
        foreach (array_keys(family_groups($people)+$familyNames) as $key) {
            if ($choice==='family:'.hash('sha256',(string)$key)) return (string)$key;
        }
        require_valid(false,'That family has changed. Reopen the minister and choose again.');
    }
    require_valid(ctype_digit($choice) && (int)$choice!==$id && isset($people[(int)$choice]),'Choose an existing relative from the list.');
    $relative=(int)$choice;
    if ($people[$relative]['family']==='') $people[$relative]['family']='HH-'.wp_generate_uuid4();
    return $people[$relative]['family'];
}

function minister_sort_key($p) {
    $last=trim($p['last_name']??'');
    if ($last==='') {
        $full=trim($p['name']);
        $last=str_contains($full,',')?explode(',',$full,2)[0]:preg_replace('/^.*\s/u','',$full);
    }
    return remove_accents($last.', '.($p['first_name']??$p['name']));
}
function compare_ministers($a,$b) {
    return strnatcasecmp(minister_sort_key($a),minister_sort_key($b));
}
function distinct_minister_labels($options) {
    $keys=array_map(fn($label)=>strtolower(trim($label)),$options);
    $counts=array_count_values($keys);
    foreach ($keys as $id=>$key) {
        if ($counts[$key]>1) $options[$id].=' (#'.$id.')';
    }
    return $options;
}
function sort_minister_options(&$options,$people,$distinguish=true) {
    uksort($options,fn($a,$b)=>compare_ministers($people[$a],$people[$b]));
    if ($distinguish) $options=distinct_minister_labels($options);
}
function family_groups($people) {
    $groups=[];
    foreach ($people as $id=>$p) {
        if ($p['family']!=='') $groups[$p['family']][$id]=$p['name'];
    }
    return $groups;
}

function preferred_times($state,$p,$choices) {
    $lines=[];
    $details=!empty($state['show_preferred_times']);
    foreach ($p['roles'] as $role) {
        $prefix=$details || count($p['roles'])>1 ? $state['roles'][$role].' · ' : '';
        foreach ($choices[$role]??[] as $key=>$times) {
            if ($key==='annual') {
                foreach ($times as $id=>$unused) {
                    if (preference($p,$id,$role,true,$state['annual_default']??0)===1) {
                        $lines[]=$prefix.'Special / yearly';
                        break;
                    }
                }
            } elseif (preference($p,$key,$role,false)===1) {
                $lines[]=$prefix.$state['services'][$key]['name'].($details?' · '.implode(' / ',$times):'');
            }
        }
    }
    return $lines;
}

function family_rows($state) {
    $editPeople=isset(management_tabs($state,true)['people']);
    $people=$state['people'];
    uasort($people,__NAMESPACE__.'\compare_ministers');
    $groups=family_groups($people)+array_fill_keys(array_keys($state['family_names']??[]),[]);
    foreach ($groups as $key=>$members) {
        $title=household_title($state,$key,$members);
        echo '<div class="family-row"><div><b>'.esc_html($title).'</b>';
        if (!$members) echo '<small>No members yet</small>';
        foreach ($members as $id=>$name) {
            $p=$people[$id];
            echo '<div>'.($editPeople?'<button type="button" class="button-link" data-minister="'.(int)$id.'">'.esc_html($name).'</button>':esc_html($name)).' <small>'.esc_html(implode(' · ',array_filter([$p['email'],display_phone($p['phone'])]))).'</small></div>';
            echo '<div class="member-away">'.($p['away']?'Unavailable · '.esc_html(family_date_summary($p['away'])):(!empty($p['away_rules'])?'':'No unavailable dates')).'</div>';
            if (!empty($p['away_rules'])) echo '<div class="member-away">Recurring blocks · '.count($p['away_rules']).'</div>';
        }
        echo '</div><div>';
        $group=$state['together'][$key]??[];
        if ($group) echo '<strong>Schedule together · '.esc_html($group===true?'Everyone':implode(', ',array_intersect_key($members,array_flip($group)))).'</strong> ';
        echo '<button type="button" class="button" data-family-edit="'.hash('sha256',(string)$key).'">Manage members</button>';
        if ($members) echo '<a class="button" href="'.esc_url(family_access_url($key)).'">Portal access</a>';
        if ($members) echo '<button type="button" class="button" data-away-family="'.hash('sha256',(string)$key).'">Unavailable dates</button>';
        if ($members && $editPeople) echo '<button type="button" class="button" data-add-relative="'.(int)array_key_first($members).'">+ New minister</button>';
        echo '</div></div>';
    }
}

function directory_tabs($tabs) {
    if (isset($tabs['people'],$tabs['accounts'])) {
        unset($tabs['accounts']);
        $tabs['people']='Ministers & accounts';
    }
    return $tabs;
}

function directory_navigation($tab,$tabs) {
    if (!isset($tabs['people'],$tabs['accounts']) || !in_array($tab,['people','accounts'],true)) return;
    secondary_navigation('Ministers & accounts',[
        'people'=>['Minister directory',url('people')],
        'accounts'=>['Portal accounts',url('accounts')],
    ],$tab);
}

function minister_login_links($state) {
    if (!isset(management_tabs($state,true)['accounts'])) return [];
    $links=[];
    foreach ($state['accounts']??[] as $key=>$a) {
        foreach ($a['people'] as $person) {
            $label=count($a['people'])>1?'Linked account · '.esc_html($a['login']):'Sign-in & permissions';
            $links[$person]=($links[$person]??'').' '.(!empty($a['admin_tabs']) && !current_user_can('manage_options')
                ? 'Protected login' : '<a href="'.esc_url(add_query_arg('account',$key,url('accounts'))).'">'.$label.'</a>');
        }
    }
    if (isset(management_tabs($state,true)['people'])) foreach ($state['people'] as $person=>$p) {
        $links[$person]??='<a href="'.esc_url(add_query_arg(['account'=>0,'profile'=>$person],url('accounts'))).'">Set up login</a>';
    }
    return $links;
}

function minister_rows($state) {
    $links=minister_login_links($state);
    $history=get_option(TEXT_INVITE_HISTORY,[]);
    $legacy=previous_invitation_addresses();
    $eligible=[];
    if (management_allowed($state,'invite_texts')) {
        foreach (text_invitation_audience($state) as $members) $eligible+=$members;
    }
    $rows=$state['people'];
    uasort($rows,__NAMESPACE__.'\compare_ministers');
    $groups=family_groups($rows);
    $choices=ministry_choices($state['services']);
    foreach ($rows as $id=>$p) {
        $labels=array_map(fn($role)=>$state['roles'][$role],$p['roles']);
        $modes=[];
        foreach (DIRECTORY_NOTICES as $type=>$_) $modes[$type]=notice_choice($p,$type);
        $texts=array_keys(array_intersect($modes,['sms','both']));
        echo '<article data-texts="'.esc_attr($texts?'yes '.implode(' ',$texts):'no').'"><div><button type="button" class="button-link" data-minister="'.(int)$id.'">'.esc_html($p['name']).'</button>'.($p['active']?'':' <small>Inactive</small>');
        if ($p['family']!=='') echo '<span>'.esc_html(household_title($state,$p['family'],$groups[$p['family']])).'</span>';
        if (isset($links[$id])) echo '<span>'.$links[$id].'</span>';
        echo '</div><div>'.esc_html($p['email']).'<span>'.esc_html(display_phone($p['phone'])).'</span>';
        echo '<details class="minister-notices"><summary>'.($texts?'Text opt-in · '.count($texts).' of '.count(DIRECTORY_NOTICES):'No text opt-in').'</summary>';
        foreach (DIRECTORY_NOTICES as $type=>$label) {
            echo '<span>'.esc_html($label).' <strong>'.esc_html(NOTICE_CHANNELS[$modes[$type]]).'</strong></span>';
        }
        echo '</details>';
        $stamp=$history[$id]??0;
        $previous=$legacy[strtolower(trim($p['email']))]??0;
        $label=$stamp?'Last invitation':($previous?'Last invitation to this email':'No invitation recorded');
        echo '<span>'.esc_html($label.(($stamp || $previous)?' · '.wp_date('M j, Y · g:i a T',$stamp?:$previous):'')).'</span>';
        if (isset($eligible[$id])) echo '<button type="button" class="button-link" data-invite-person="'.(int)$id.'" aria-label="'.esc_attr('Send text opt-in invitation to '.$p['name']).'">'.($stamp || $previous?'Resend invitation':'Send invitation').'</button>';
        echo '</div><div>'.esc_html(implode(' · ',$labels));
        foreach ($state['leaders']??[] as $role=>$ids) if (in_array($id,$ids,true)) echo '<span><b>Leader · '.esc_html($state['roles'][$role]).'</b></span>';
        echo '</div><div class="preferred-times">';
        foreach (preferred_times($state,$p,$choices)?:['None selected'] as $line) echo '<span>'.esc_html($line).'</span>';
        echo '</div></article>';
    }
}

function record_contact_change(&$person,$field,$before,$after,$source,$login=null) {
    if ($before===$after && ($login===null || $login===$before)) return;
    $entry=compact('field','before','after','source')+['time'=>time()];
    if ($login!==null && $login!==$before) $entry['login']=$login;
    $person['contact_history'][]=$entry;
}

function minister_contact_history($person,$restore=false) {
    $history=$person['contact_history']??[];
    echo '<details><summary>Contact history ('.count($history).')</summary>';
    if (!$history) echo '<p>No email or phone changes recorded since tracking began.</p>';
    foreach (array_reverse($history,true) as $index=>$entry) {
        $phone=$entry['field']==='phone';
        $format=static fn($value)=>esc_html($value===''?'Not set':($phone?display_phone($value):$value));
        echo '<article style="padding:12px 0;border-top:1px solid #dce0ef;overflow-wrap:anywhere"><strong>'.($phone?'Phone number':'Email address').'</strong> · '.esc_html(wp_date('M j, Y · g:i a T',$entry['time'])).' · '.($entry['source']==='minister'?'Minister portal':($entry['source']==='restore'?'Restored by administrator':'Administrator'));
        echo '<div>Previous: '.$format($entry['before']).'</div>';
        if (isset($entry['login'])) echo '<div>Previous sign-in: '.$format($entry['login']).'</div>';
        echo '<div>New: '.$format($entry['after']).'</div>';
        if ($restore && $entry['before']!=='' && $entry['before']!==$person[$entry['field']]) {
            echo '<button type="button" class="button" data-restore-contact="'.(int)$index.'" data-value="'.esc_attr($phone?display_phone($entry['before']):$entry['before']).'">Restore '.($phone?'phone number':'email address').'</button>';
        }
        echo '</article>';
    }
    echo '</details>';
}

function minister_form($state,$id) {
    $v=$state['people'][$id]??[];
    form('people');
    hidden('id',$id);
    echo '<div class="minister-fields">';
    $legacy=$id && empty($v['first_name']);
    if ($legacy) {
        echo '<p>Saved name: <b>'.esc_html($v['name']).'</b>. Enter both parts below or leave both blank to keep this name.</p>';
        hidden('name',$v['name']);
    }
    echo '<div class="minister-contact">';
    input('First name','first_name',$v['first_name']??'','text',!$legacy);
    input('Last name','last_name',$v['last_name']??'','text',!$legacy);
    input('Email','email',$v['email']??'','email',true);
    input('Phone · 10 digits or +country code (optional)','phone',$v['phone']??'','tel');
    echo '</div>';
    if ($id && isset(management_tabs($state,true)['people'])) minister_contact_history($v,restore_login_key($state,$id));
    echo '<p>New active ministers with a unique email receive a login and temporary password. Email changes also update personal sign-in details. Manage shared logins in Families.</p>';
    echo '<label><input type="checkbox" name="sms_opt_in" '.checked(!empty($v['phone']) && ($v['sms_opt_in']??'')===$v['phone'],true,false).'> This minister opted in to assignment reminder texts at this number</label>';
    echo '<details'.(empty($v['sms_opt_in'])?' open':'').'><summary>Record new SMS consent</summary><p>For a new opt-in only, read the script below and obtain explicit consent at the number entered above. Existing consent is preserved on ordinary edits.</p>';
    echo '<p>'.esc_html(sms_staff_script($state)).'</p><p>After yes: Thank you. We will record your permission and send a confirmation text.</p><label>Consent method <select name="sms_consent_method"><option value="">Choose method</option><option value="verbal">Verbal (in person or by phone)</option><option value="written">Written permission on file</option></select></label>';
    input('Staff member who obtained consent','sms_consent_staff','','text');
    echo '<label><input type="checkbox" name="sms_consent_attested" value="1"> The minister explicitly agreed to assignment reminder texts at this mobile number; I have recorded or retained their permission.</label></details>';
    if (!empty($v['sms_history'])) {
        echo '<details><summary>Text consent history</summary>';
        foreach (array_reverse($v['sms_history']) as $entry) {
            echo '<p>'.esc_html(wp_date('M j, Y g:i a',$entry['at']).' · '.($entry['enabled']?'Opted in':'Stopped').' · '.display_phone($entry['phone']).' · '.str_replace('_',' ',$entry['source']).' · '.$entry['version'].(isset($entry['method'])?' · '.$entry['method'].' · Staff: '.$entry['staff'].' · Recorded by: '.$entry['actor']:'')).'</p>';
        }
        echo '</details>';
    }
    echo '<div class="minister-roles">';
    checks('Ministries · choose at least one','roles',$state['roles'],$v['roles']??[]);
    echo '</div>';
    family_picker($state,$id);
    certification_fields($state,$v);
    if ($id) minister_renewal_history($state,$id);
    if ($id && management_allowed($state,'family_access')) minister_family_panel($state,$id);
    if ($id) echo '<label><input type="checkbox" name="active" '.checked($v['active'],true,false).'> Active minister</label>';
    else hidden('active',1);
    echo '<details><summary>Availability and service preferences</summary>';
    preference_fields($state,$v,true,$id);

    echo '</details></div><div class="minister-footer">';
    if ($id) echo '<button class="button-link-delete" type="button" data-remove>Remove minister</button>';
    echo '<button type="button" class="button" data-close>Cancel</button><button type="submit" class="button button-primary">'.($id?'Save changes':'Add minister').'</button></div></form>';
}

function family_picker($state,$id) {
    $people=$state['people'];
    $key=$people[$id]['family']??'';
    $all=family_groups($people);
    unset($people[$id]);
    uasort($people,__NAMESPACE__.'\compare_ministers');
    $groups=family_groups($people);
    $members=$groups[$key]??[];
    echo '<div class="family-picker"><b>Family (optional)</b>';
    hidden('relative_id',$key!==''?'keep':'');
    echo '<p data-family-summary aria-live="polite">'.esc_html($key!==''?household_title($state,$key,$all[$key]):'No family linked.').'</p>';
    echo '<small>Set scheduling preferences on the Families tab.</small>';
    echo '<div class="line">';
    if ($people || !empty($state['family_names'])) echo '<button type="button" class="button" data-family-search>'.($key!==''?'Change family':'Link family').'</button>';
    echo '<button type="button" class="button-link" data-family-clear '.($key===''?'hidden':'').'>Unlink this minister</button></div>';
    echo '<div data-family-options hidden><input type="search" placeholder="Find a relative by name, email or phone" aria-label="Find a relative"><div class="family-results">';
    $seen=[];
    foreach ($people as $other=>$p) {
        $group=$p['family'];
        if ($group!=='' && isset($seen[$group])) continue;
        $seen[$group]=true;
        $names=$groups[$group]??[$other=>$p['name']];
        $contacts=[];
        foreach ($names as $who=>$name) {
            $person=$people[$who];
            $contacts[]=implode(' · ',array_filter([$name,$person['email'],display_phone($person['phone'])]));
        }
        $title=$group!==''?household_title($state,$group,$all[$group]):surname_title($state,$names);
        $choice=$group!==''?'family:'.hash('sha256',$group):(string)$other;
        echo '<button type="button" data-relative="'.(int)$other.'" data-choice="'.esc_attr($choice).'" data-members="'.esc_attr(wp_json_encode($names)).'"><b>'.esc_html($title).'</b><span>'.esc_html(implode(' / ',$contacts)).'</span></button>';
    }
    foreach (array_diff_key($state['family_names']??[],$all) as $group=>$title) {
        echo '<button type="button" data-relative="family:'.hash('sha256',(string)$group).'" data-members="{}"><b>'.esc_html($title).'</b><span>No members yet</span></button>';
    }
    echo '<p hidden>No match. Save the first person separately, then link the next relative.</p></div></div></div>';
}

foreach (['wp_ajax_serviam_ministers','wp_ajax_nopriv_serviam_ministers'] as $hook) add_action($hook,function(){
    global $parish_context;
    [$state,$raw]=read_state();
    $tabs=management_tabs($state,true);
    if (!isset($tabs['people']) && !isset($tabs['families'])) wp_send_json_error('Access denied.',403);
    check_ajax_referer(management_nonce());
    if (($_POST['sv_page']??'')==='manage') $GLOBALS['sv_schedule_front']=true;
    try {
        $op=field('op');
        if (!management_allowed($state,$op) || ($op==='remove' && !isset($tabs['people']))) wp_send_json_error('Access denied.',403);
        if ($op==='invite_texts') wp_send_json_success(text_invitation_request($state));
        $id=selection($state['people']);
        $revision=hash('sha256',$raw);
        $message='';
        if ($op==='family_form' || $op==='family_calendar') {
            ob_start();
            if ($op==='family_calendar') family_availability_form($state,$revision);
            else household_form($state,$revision);
            wp_send_json_success(['html'=>ob_get_clean()]);
        }
        if ($op==='form') {
            require_valid($state['roles'] || $id,'Create a ministry in the Ministries tab first.');
            $parish_context=['tab'=>'people','action'=>'parish_roster','_wpnonce'=>wp_create_nonce(management_nonce()),'revision'=>$revision];
            ob_start();
            minister_form($state,$id);
            wp_send_json_success(['html'=>ob_get_clean()]);
        }
        $before=$state;
        if ($op==='reverse_renewal') {
            require_valid(hash_equals($revision,field('revision')) && ctype_digit(field('history_index')),'Reopen the profile to review the latest history.');
            $index=(int)field('history_index');
            $message=reverse_renewal($state,$id,$index);
            persist($state,$raw);
            $revision=hash('sha256',serialize($state));
            $message.=' '.notify_reversal($state,$id,$index);
        } elseif ($op==='restore_contact') {
            require_valid(hash_equals($revision,field('revision')),'The roster changed. Reopen the profile to review the latest history.');
            restore_contact($state,$id,field('history_index'));
            persist($state,$raw);
            $revision=hash('sha256',serialize($state));
            $message='Contact restored for '.$state['people'][$id]['name'].'. Sign-in details updated.';
        } elseif (in_array($op,['save_family','delete_family','save_family_dates'],true)) {
            require_valid(hash_equals($revision,field('revision')),'The roster changed. Reopen the family before saving.');
            $message=$op==='save_family_dates'?save_family_dates($state):change_household($state,$op==='delete_family');
            persist($state,$raw);
            $revision=hash('sha256',serialize($state));
        } elseif ($op!=='list') {
            require_valid(in_array($op,['people','remove'],true));
            require_valid(hash_equals($revision,field('revision')),'The roster changed. Close this window and reopen the minister before saving.');
            if ($op==='remove') require_valid($id && field('type')==='people');
            $from=current_time('Y-m-d');
            $name=$state['people'][$id]['name']??'';
            $before=$state;
            if ($op==='people' && $id && isset($_POST['family_edges'])) save_minister_edges($state,$id);
            update_roster($state,$op,$from,$from);
            if ($op==='people') {
                $consentId=$id?:array_key_first(array_diff_key($state['people'],$before['people']));
                $name=$state['people'][$consentId]['name'];
            }
            $resend=0;
            $welcome=$op==='people'?prepare_profile_logins($state,$before,$id,$resend):[];
            persist($state,$raw);
            $message=$name.($op==='remove'?' removed.':($id?' updated.':' added.'));
            if ($op==='people') $message.=sms_enrollment_confirmation($before,$state,$consentId);
            if ($resend) $message.=send_updated_welcome($state,$resend);
            $revision=hash('sha256',serialize($state));
            if ($welcome) $message.=send_welcomes($state,$welcome);
        }
        ob_start();
        if ($op!=='list') audit_change($before,$state,$op);
        if (isset($tabs['people'])) minister_rows($state);
        $html=ob_get_clean();
        ob_start();
        if (isset($tabs['families'])) family_rows($state);
        wp_send_json_success(['html'=>$html,'families'=>ob_get_clean(),'revision'=>$revision,'message'=>$message]);
    } catch (\InvalidArgumentException $ex) {
        wp_send_json_error($ex->getMessage(),422);
    }
});
