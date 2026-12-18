<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function member_request_form($state,$role) {
    echo '<details><summary>Request a new minister</summary><p>Serviam will check for duplicates. A parish administrator must approve this request before the minister can be scheduled.</p>';
    portal_form('leader_request_member',0);
    hidden('role',$role);
    input('First name','first_name','','text',true);
    input('Last name','last_name','','text',true);
    input('Email (optional)','email','','email');
    input('Phone (optional)','phone','','tel');
    finish('Submit for approval');
    echo '</details>';
}

function member_request_history($state,$role) {
    if (!leader_allowed($state,$role,'members') || empty($GLOBALS['serviam_account']['people'][0])) return;
    $leader=$GLOBALS['serviam_account']['people'][0];
    $rows=[];
    $counts=['Pending'=>0,'Approved'=>0,'Denied'=>0];
    foreach (['member_requests','member_decisions'] as $group) {
        foreach ($state[$group]??[] as $id=>$r) {
            if ($r['leader']!==$leader || $r['role']!==$role) continue;
            $status=$group==='member_requests'?'Pending':($r['decision']==='decline'?'Denied':'Approved');
            $counts[$status]++;
            $rows[$id]=['status'=>$status]+$r;
        }
    }
    krsort($rows,SORT_NUMERIC);
    echo '<details data-request-history><summary>My minister requests · '.count($rows).($counts['Pending']?' ('.$counts['Pending'].' pending)':'').'</summary>';
    if (!$rows) {
        echo '<p>No requests to show for this ministry.</p></details>';
        return;
    }
    echo '<label>Show <select><option value="">All requests</option>';
    foreach ($counts as $status=>$count) echo '<option value="'.$status.'">'.$status.' ('.$count.')</option>';
    echo '</select></label><div style="max-height:28rem;overflow:auto" tabindex="0" aria-label="My requests, newest first">';
    $colors=['Pending'=>'#785105','Approved'=>'#433da1','Denied'=>'#973627'];
    foreach ($rows as $id=>$r) {
        $status=$r['status'];
        echo '<article data-status="'.$status.'" style="padding:14px 0;border-bottom:1px solid #dce1ef">';
        echo '<strong>'.esc_html($r['name']).'</strong> · <b style="color:'.$colors[$status].'">'.$status.'</b>';
        echo '<div><small>Submitted '.esc_html(wp_date('M j, Y',$r['submitted']));
        if (isset($r['decided'])) echo ' · Reviewed '.esc_html(wp_date('M j, Y',$r['decided']));
        echo '</small></div>';
        if ($status==='Denied') {
            echo '<div style="white-space:pre-wrap;overflow-wrap:anywhere"><b>Reason</b> · '.esc_html($r['reason']!==''?$r['reason']:'No reason provided.').'</div>';
        } elseif ($status==='Approved') {
            echo '<div>'.($r['decision']==='link'?'Existing profile used.':'New profile created.').'</div>';
        }
        echo '</article>';
    }
    echo '<p hidden role="status">No requests with this status.</p></div></details>';
}

function member_denial_reason() {
    return sanitize_textarea_field(wp_unslash((string)($_POST['denial_reason']??'')));
}

function member_matches($state,$request,$except=0) {
    $matches=[];
    $normalize=static fn($name)=>strtolower(preg_replace('/[\s\p{P}]+/u','',remove_accents($name)));
    foreach (['people','member_requests'] as $group) foreach ($state[$group]??[] as $id=>$p) {
        if ($group==='member_requests' && $except===$id) continue;
        $reasons=[];
        if ($normalize($request['name'])===$normalize($p['name'])) $reasons[]='name';
        if ($request['email']!=='' && strcasecmp($request['email'],trim($p['email']))===0) $reasons[]='email';
        if ($request['phone']!=='' && $request['phone']===normalized_phone($p['phone'])) $reasons[]='phone';
        if ($reasons) $matches[$group][$id]=$reasons;
    }
    return $matches;
}

function request_new_member(&$state,$raw,$role) {
    require_valid(leader_allowed($state,$role,'members') && !empty($GLOBALS['serviam_account']['people'][0]),'A linked minister profile and ministry access are required.');
    $leader=$GLOBALS['serviam_account']['people'][0];
    $first_name=field('first_name');
    $last_name=field('last_name');
    $name=$first_name.' '.$last_name;
    $email=field('email',false);
    require_valid(!$email || is_email($email),'Check the email address.');
    $phone=checked_phone(field('phone',false));
    $request=compact('first_name','last_name','name','email','phone','role','leader')+['submitted'=>time()];
    $matches=member_matches($state,$request);
    set_transient(session_key().'_members',$role,120);
    foreach ($matches['member_requests']??[] as $id=>$reasons) {
        $other=$state['member_requests'][$id];
        if ($role===$other['role'] && in_array('name',$reasons,true) && !strcasecmp($email,$other['email']) && $phone===$other['phone'])
            return 'This request is already awaiting administrator review.';
    }
    $state['member_requests'][$state['next']++]=$request;
    persist($state,$raw);
    $address=administrator_address(get_option(ADMIN_MAIL_OPTION,[]))?:get_option('admin_email');
    $body=$state['people'][$leader]['name'].' submitted a new minister request for '.$state['roles'][$role].".\n\n";
    if ($matches) $body.="Possible duplicate found. Compare the records before approving.\n\n";
    $body.="Review in Serviam:\n".url('people').'#member-requests';
    $sent=send_email('minister_request',$address,'[Serviam] New minister request for review',$body);
    return $sent?'Request submitted for administrator approval.':'Request saved in Ministers. The email notification failed. Please let the parish office know.';
}

function review_member_request(&$state) {
    require_valid(management_allowed($state,'review_member'),'Administrator access required.');
    $id=absint(field('request_id'));
    $r=$state['member_requests'][$id]??null;
    require_valid($r,'This request is no longer pending.');
    $decision=field('decision');
    $role=$r['role'];
    $matches=member_matches($state,$r,$id);
    $approved=[$role];
    if (!empty($r['registration']) && $decision!=='decline') {
        $approved=array_values(array_intersect($r['roles'],array_keys($state['roles']),array_filter((array)($_POST['approved_roles']??[]),'is_scalar')));
        require_valid($approved,'Choose at least one requested ministry to approve.');
        if (empty($_POST['verified_phone'])) $r['phone']='';
    }
    if ($decision==='new') {
        require_valid(!$matches || !empty($_POST['distinct']),'Confirm this is a different person before creating a new profile.');
        $state['people'][$state['next']++]=array_intersect_key($r,array_flip(['name','first_name','last_name','phone','email']))+
            ['active'=>true,'roles'=>$approved,'preferences'=>[],'family'=>'','services'=>[],'away'=>[]];
        $message='New minister approved and added to the ministry.';
    } elseif ($decision==='link') {
        $person=absint(field('existing'));
        require_valid(isset($matches['people'][$person]) && !empty($state['people'][$person]['active']),'Choose an active matching profile.');
        foreach ($approved as $approvedRole) if (!in_array($approvedRole,$state['people'][$person]['roles'],true)) $state['people'][$person]['roles'][]=$approvedRole;
        $message='Approved using the existing profile. Contact information was left unchanged.';
    } else {
        require_valid($decision==='decline');
        $message='Request declined. No minister records changed.';
    }
    // Store the outcome in the same roster revision, independently of email delivery.
    $state['member_decisions'][$id]=array_intersect_key($r,array_flip(['role','leader','name','submitted']))+
        ['decision'=>$decision,'decided'=>time(),'reason'=>$decision==='decline'?member_denial_reason():''];
    if (!empty($r['registration'])) $state['member_decisions'][$id]+=['registration'=>true,'roles'=>$decision==='decline'?$r['roles']:$approved];
    unset($state['member_requests'][$id]);
    return $message;
}

function request_leader_email($state,$request) {
    $id=$request['leader'];
    $leader=$state['people'][$id]??[];
    if (empty($leader['active']) || !in_array($id,$state['leaders'][$request['role']]??[],true)) return '';
    return is_email($leader['email'])?:'';
}

// Called only after the revision-checked roster update succeeds.
function notify_member_decision($state,$request,$decision) {
    if (!empty($request['registration'])) return registration_decision($state,$request,$decision);
    $address=request_leader_email($state,$request);
    if (!$address) return 'No email sent. Check the requesting leader’s status and email address.';
    $denied=$decision==='decline';
    $reason=$denied?member_denial_reason():'';
    $values=['requested_name'=>$request['name'],'ministry'=>$state['roles'][$request['role']],
        'denial_reason'=>$reason,'approval_detail'=>$decision==='link'?'We used an existing minister profile.':'We created a new minister profile.'];
    // This is a private response to the requester, independent of ministry-wide copy settings.
    $sent=deliver_message($state,$denied?'member_denied':'member_approved',$address,$values,
        people:[$request['leader']],scope:$request['role']);
    return $sent?'WordPress accepted the leader notification for delivery.':'The decision was saved, but the notification failed. Please contact the leader directly.';
}

function member_request_queue($state) {
    $queue=$state['member_requests']??[];
    if (!$queue) return;
    echo '<section id="member-requests"><h2>Minister requests · '.count($queue).'</h2>';
    foreach ($queue as $id=>$r) {
        $matches=member_matches($state,$r,$id);
        $public=!empty($r['registration']);
        $source=$public?'Self-registration · Email verified':'Requested by '.$state['people'][$r['leader']]['name'];
        echo '<article><h3>'.esc_html($r['name'].' · '.registration_labels($state,$r['roles']??[$r['role']])).'</h3><p>'.esc_html($source.' · '.wp_date('M j, Y',$r['submitted'])).'</p>';
        echo '<p>'.esc_html(($r['email']?:'No email').' · '.(display_phone($r['phone'])?:'No phone')).'</p>';
        $address=$public?$r['email']:request_leader_email($state,$r);
        echo $address?'<p>Decision email to '.esc_html($address).'</p>':'<p class="vacant">No decision email can be sent. Check the requesting leader’s status and email address.</p>';
        echo $matches?'<strong>Possible duplicates</strong>':'<p>No matching name, email or phone found.</p>';
        foreach ($matches as $group=>$rows) foreach ($rows as $other=>$reasons) {
            $p=$state[$group][$other];
            $status=$group==='member_requests'?'Pending · '.$state['roles'][$p['role']]:($p['active']?'Active':'Inactive');
            echo '<p>'.esc_html($status.' · '.$p['name'].' · '.$p['email'].' · '.display_phone($p['phone']).' · Matches '.implode(', ',$reasons)).'</p>';
            if ($group==='people' && $p['active']) {
                form('review_member','Use this existing profile and keep its current contact information?');
                hidden('request_id',$id);
                hidden('existing',$other);
                hidden('decision','link');
                registration_choices($state,$r,false);
                finish('Use existing profile · '.$p['name'],true);
            }
        }
        form('review_member','Create the profile and send a welcome email if the email address is unique?');
        hidden('request_id',$id);
        hidden('decision','new');
        if ($matches) echo '<label><input type="checkbox" name="distinct" required> I checked these matches and this is a different person.</label>';
        registration_choices($state,$r,true);
        finish('Approve new profile',!$matches);
        form('review_member','Deny this request? Any reason you enter will be included in the decision email.');
        hidden('request_id',$id);
        hidden('decision','decline');
        echo '<label>Reason for denial (optional, shared with the requester by email)<textarea name="denial_reason" rows="3" placeholder="Explain what needs to change or what to do next."></textarea></label>';
        finish('Deny request');
        echo '</article>';
    }
    echo '</section>';
}
