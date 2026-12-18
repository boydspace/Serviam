<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function renewal_limit() {
    return min(2*MB_IN_BYTES,wp_max_upload_size());
}

function can_submit_renewal($state,$id,$key) {
    $a=$GLOBALS['serviam_account']??[];
    $p=$state['people'][$id]??null;
    $rule=$state['requirements'][$key]??null;
    return owned($p,$id) && in_array($id,array_merge($a['holders']??$a['people']??[],$a['children']??[]),true)
        && $rule && $rule['mode']!=='archived' && array_intersect($rule['roles'],$p['roles']);
}

function renewal_dates($from,$until,$prior) {
    day($from);
    day($until);
    $today=current_time('Y-m-d');
    require_valid($from<=$today && $until>$today && $until>($prior['until']??''),
        'Enter a valid start date on or before today and a future expiration later than the current one.');
    return compact('from','until');
}

function renewal_file_type($bytes,$extension) {
    require_valid($bytes!=='' && strlen($bytes)<=renewal_limit(),'Choose a smaller file.');
    if ($extension==='pdf' && str_starts_with($bytes,'%PDF-') && str_ends_with(rtrim($bytes),'%%EOF')
        && function_exists('finfo_open') && (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)==='application/pdf') return 'pdf';
    $image=@getimagesizefromstring($bytes);
    if ($image && $image[2]===IMAGETYPE_JPEG && in_array($extension,['jpg','jpeg'],true)) return 'jpg';
    if ($image && $image[2]===IMAGETYPE_PNG && $extension==='png') return 'png';
    throw new \InvalidArgumentException('Choose a valid PDF, JPG or PNG file.');
}

function renewal_document($request) {
    $key=$request['document'];
    $data=get_option('serviam_proof_'.$key,[]);
    $bytes=!empty($data['cipher']) && function_exists('openssl_decrypt') ?
        openssl_decrypt($data['cipher'],'aes-256-gcm',hash('sha256',wp_salt('auth'),true),0,base64_decode($data['iv']),base64_decode($data['tag']),$key):false;
    require_valid($bytes!==false,'Document unavailable. Ask the minister to resubmit after declining this request.');
    return $bytes;
}

function queue_renewal(&$state,$raw,$id,$key,$dates,$bytes,$extension) {
    require_valid(empty($GLOBALS['serviam_account']['preview']) && can_submit_renewal($state,$id,$key),'This certification is unavailable.');
    require_valid(!isset($state['renewals'][$id][$key]),'This certification is already awaiting review.');
    $previous=$state['people'][$id]['certifications'][$key]??[];
    $dates=renewal_dates($dates['from'],$dates['until'],$previous);
    $type=renewal_file_type($bytes,$extension);
    require_valid(function_exists('openssl_encrypt'),'Private uploads are unavailable. Contact your parish office.');
    $document=wp_generate_uuid4();
    $iv=random_bytes(12);
    $cipher=openssl_encrypt($bytes,'aes-256-gcm',hash('sha256',wp_salt('auth'),true),0,$iv,$tag,$document);
    $iv=base64_encode($iv);
    $tag=base64_encode((string)$tag);
    require_valid($cipher!==false && add_option('serviam_proof_'.$document,compact('cipher','iv','tag'),'',false),'Unable to store the document. Try a smaller file.');
    $state['renewals'][$id][$key]=compact('previous','document','type','dates')+['submitted'=>time()];
    try { persist($state,$raw); }
    catch (\Throwable $e) {
        delete_option('serviam_proof_'.$document);
        throw $e;
    }
    $address=administrator_address(get_option(ADMIN_MAIL_OPTION,[])) ?: is_email(get_option('admin_email'));
    if ($address) deliver_message($state,'renewal_pending',$address,[
        'name'=>$state['people'][$id]['name'],'certification'=>$state['requirements'][$key]['name'],
        'review_link'=>manager_url('people').'#sv-renewals']);
}

function submit_renewal(&$state,$raw) {
    $id=absint(field('person'));
    $key=field('requirement');
    require_valid(empty($GLOBALS['serviam_account']['preview']) && can_submit_renewal($state,$id,$key),'This certification is unavailable.');
    $file=$_FILES['proof']??[];
    require_valid(($file['error']??1)===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) && filesize($file['tmp_name'])<=renewal_limit(),
        'Upload a PDF, JPG or PNG up to '.size_format(renewal_limit()).'.');
    $bytes=file_get_contents($file['tmp_name']);
    require_valid($bytes!==false,'Could not read the uploaded file.');
    queue_renewal($state,$raw,$id,$key,['from'=>field('valid_from'),'until'=>field('expires')],$bytes,strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)));
}

function renewal_reviewer($state) {
    if (current_user_can('manage_options')) {
        $user=wp_get_current_user();
        return ($user->display_name?:$user->user_login).' (WordPress · '.$user->user_login.')';
    }
    $session=get_transient(session_key());
    $account=$state['accounts'][$session['id']??0]??null;
    require_valid($account && isset(management_tabs($state,true)['people']),'Sign in again to review this renewal.');
    $name=$state['people'][$account['people'][0]??0]['name']??'';
    return $name!==''?$name.' (Serviam · '.$account['login'].')':$account['login'].' (Serviam)';
}

function reversal_block($state,$id,$index) {
    $p=$state['people'][$id]??[];
    $row=$p['renewal_history'][$index]??[];
    if (!isset($row['requirement'])) return 'Earlier record · Full dates were not saved.';
    if (isset($row['reversal'])) return 'Already reversed.';
    $key=$row['requirement'];
    $rule=$state['requirements'][$key]??[];
    if (!$rule || $rule['mode']==='archived' || empty($p['active']) || !array_intersect($p['roles'],$rule['roles'])) return 'This requirement is no longer active for this minister.';
    if (isset($state['renewals'][$id][$key])) return 'A new submission is pending.';
    foreach (array_reverse($p['renewal_history'],true) as $i=>$other) {
        if ($i===$index) break;
        if (($other['requirement']??null)===$key) return 'A newer decision exists.';
    }
    $expected=$row['status']==='Approved'?['from'=>$row['approved_from'],'until'=>$row['approved']]:$row['prior_record'];
    if (($p['certifications'][$key]??[])!=$expected) return 'The certification has changed since review.';
    if ($row['status']==='Denied' && ($row['requested']<=current_time('Y-m-d') || $row['requested']<=($expected['until']??''))) return 'The submitted dates are no longer valid for renewal.';
    return '';
}

function reverse_renewal(&$state,$id,$index) {
    require_valid(isset(management_tabs($state,true)['people']),'Only parish-wide minister administrators can reverse decisions.');
    $blocked=reversal_block($state,$id,$index);
    require_valid(!$blocked,$blocked);
    $reviewer=renewal_reviewer($state);
    $p=&$state['people'][$id];
    $row=&$p['renewal_history'][$index];
    $key=$row['requirement'];
    $restore=$row['status']==='Approved';
    $record=$restore?$row['prior_record']:renewal_dates($row['requested_from'],$row['requested'],$row['prior_record']);
    if ($record) $p['certifications'][$key]=$record;
    else unset($p['certifications'][$key]);
    $row['reversal']=['reviewer'=>$reviewer,'time'=>time()];
    return $restore?'Approval reversed. Previous certification restored. Review affected assignments.':'Denial reversed. Submitted certification dates approved.';
}

function notify_reversal($state,$id,$index) {
    $person=$state['people'][$id];
    $row=$person['renewal_history'][$index];
    if (!is_email($person['email'])) return 'No minister email on file.';
    $approved=$row['status']==='Denied';
    $until=$approved?$row['requested']:$row['previous'];
    $sent=deliver_message($state,$approved?'denial_reversed':'approval_reversed',$person['email'],[
        'name'=>$person['name'],'certification'=>$row['name'],'expiration'=>$until?day($until)->format('F j, Y'):'None recorded']);
    return $sent?'Minister notification sent.':'Minister notification was not sent. Check the email log.';
}

function minister_renewal_history($state,$id) {
    if (!isset(management_tabs($state,true)['people'])) return;
    $history=$state['people'][$id]['renewal_history']??[];
    foreach ($state['renewals'][$id]??[] as $key=>$request) {
        $history[]=['name'=>$state['requirements'][$key]['name'],'submitted'=>$request['submitted'],
            'previous'=>$request['previous']['until']??'','requested'=>$request['dates']['until'],'status'=>'Pending'];
    }
    uasort($history,fn($a,$b)=>$b['submitted']<=>$a['submitted']);
    echo '<details><summary>Certification renewal history ('.count($history).')</summary>';
    if (!$history) echo '<p>No renewals recorded since tracking began.</p>';
    $stamp=static fn($time)=>esc_html(wp_date('M j, Y · g:i a T',$time));
    foreach ($history as $index=>$row) {
        echo '<article style="padding:12px 0;border-top:1px solid #dce0ef;overflow-wrap:anywhere"><strong>'.esc_html($row['name'].' · '.$row['status']).'</strong>';
        echo '<div>Submitted '.$stamp($row['submitted']).'</div>';
        echo '<div>Previous expiration · '.esc_html($row['previous']?:'None recorded').'</div>';
        echo '<div>Requested expiration · '.esc_html($row['requested']).'</div>';
        if (isset($row['reviewed'])) {
            echo '<div>'.esc_html($row['status'].' by '.$row['reviewer']).' · '.$stamp($row['reviewed']).'</div>';
            if ($row['status']==='Approved') echo '<div>Approved expiration · '.esc_html($row['approved']).'</div>';
            elseif ($row['reason']!=='') echo '<div>Reason · '.esc_html($row['reason']).'</div>';
            if (isset($row['reversal'])) {
                echo '<div><strong>'.($row['status']==='Approved'?'Approval reversed · Previous record restored':'Denial reversed · Requested dates approved').'</strong> by '.esc_html($row['reversal']['reviewer']).' · '.$stamp($row['reversal']['time']).'</div>';
            } elseif ($why=reversal_block($state,$id,$index)) {
                echo '<small>'.esc_html($why).'</small>';
            } else {
                $restore=$row['status']==='Approved';
                $prior=$row['prior_record'];
                $effect=$restore?($prior?'Restore '.$prior['from'].' through '.($prior['until']?:'no expiration').'.':'Remove the approved dates. There was no previous record.')
                    :'Approve '.$row['requested_from'].' through '.$row['requested'].'. The original upload was deleted. Confirm you verified the certificate.';
                echo '<button type="button" class="button" data-reverse-renewal="'.(int)$index.'" data-effect="'.esc_attr($row['name'].' · '.$effect).'">'.($restore?'Reverse approval':'Reverse denial').'</button>';
            }
        }
        echo '</article>';
    }
    echo '</details>';
}

function validate_renewal_history($person,$check) {
    $check(is_array($person['renewal_history']??[]));
    foreach ($person['renewal_history']??[] as $entry) {
        foreach (['name','previous','requested','approved','status','reviewer','reason'] as $field) $check(is_string($entry[$field]??null));
        foreach (['submitted','reviewed'] as $field) $check(is_int($entry[$field]??null) && $entry[$field]>0);
        $check(in_array($entry['status'],['Approved','Denied'],true) && $entry['reviewer']!=='');
        if ($entry['previous']!=='') day($entry['previous']);
        day($entry['requested']);
        if ($entry['status']==='Approved') day($entry['approved']);
        else $check($entry['approved']==='');
        if (isset($entry['requirement'])) {
            $check(wp_is_uuid($entry['requirement']) && is_array($entry['prior_record']??null));
            $prior=$entry['prior_record'];
            $check(($prior['until']??'')===$entry['previous']);
            if ($prior) {
                $check(is_string($prior['from']??null) && isset($prior['until']));
                day($prior['from']);
            }
            $check(is_string($entry['requested_from']??null) && is_string($entry['approved_from']??null));
            $check(day($entry['requested_from'])<=day($entry['requested']));
            if ($entry['status']==='Approved') $check(day($entry['approved_from'])<=day($entry['approved']));
        }
        if (isset($entry['reversal'])) $check(isset($entry['requirement']) && is_string($entry['reversal']['reviewer']??null) && is_int($entry['reversal']['time']??null));
    }
}

function renewal_review(&$state,$op) {
    require_valid(isset(management_tabs($state,true)['people']),'Only parish-wide minister administrators can review documents.');
    $id=absint(field('person'));
    $key=field('requirement');
    $r=$state['renewals'][$id][$key]??null;
    require_valid($r && $r['document']===field('document'),'Refresh the pending requests.');
    if ($op==='download_renewal') {
        $bytes=renewal_document($r);
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="certification.'.$r['type'].'"');
        echo $bytes;
        exit;
    }
    $person=$state['people'][$id];
    $rule=$state['requirements'][$key];
    require_valid(in_array($op,['approve_renewal','deny_renewal'],true));
    if ($op==='approve_renewal') {
        require_valid($person['active'] && $rule['mode']!=='archived' && array_intersect($person['roles'],$rule['roles'])
            && ($person['certifications'][$key]??[])===$r['previous'],'Profile or certification changed. Decline this request and ask for a new submission.');
        renewal_document($r);
        $dates=renewal_dates(field('valid_from'),field('expires'),$r['previous']);
        $state['people'][$id]['certifications'][$key]=$dates;
    }
    $state['people'][$id]['renewal_history'][]=[
        'requirement'=>$key,'prior_record'=>$r['previous'],'requested_from'=>$r['dates']['from'],'approved_from'=>$dates['from']??'',
        'name'=>$rule['name'],'submitted'=>$r['submitted'],'previous'=>$r['previous']['until']??'',
        'requested'=>$r['dates']['until'],'approved'=>$dates['until']??'',
        'status'=>$op==='approve_renewal'?'Approved':'Denied','reviewed'=>time(),
        'reviewer'=>renewal_reviewer($state),'reason'=>$op==='deny_renewal'?field('reason',false):''
    ];
    unset($state['renewals'][$id][$key]);
    if (!$state['renewals'][$id]) unset($state['renewals'][$id]);
    return $op==='approve_renewal'?'Certification approved and dates updated.':'Submission declined. Certification dates unchanged.';
}

function renewal_decided($before,$op) {
    $id=absint(field('person'));
    $key=field('requirement');
    $r=$before['renewals'][$id][$key];
    delete_option('serviam_proof_'.$r['document']);
    $p=$before['people'][$id];
    $approved=$op==='approve_renewal';
    if (is_email($p['email'])) deliver_message($before,$approved?'renewal_approved':'renewal_denied',$p['email'],[
        'name'=>$p['name'],'certification'=>$before['requirements'][$key]['name'],
        'renewal_link'=>$approved?'':renewal_link(renewal_target($id,$key)),
        'expiration'=>$approved?day(field('expires'))->format('F j, Y'):'',
        'denial_reason'=>field('reason',false)?:'Please contact the parish office for assistance.']);
}

function renewal_inputs($dates=[]) {
    input('Valid from','valid_from',$dates['from']??'','date',true);
    input('New expiration','expires',$dates['until']??'','date',true);
}

// A navigation hint only. Profile ownership and ministry checks still apply.
function renewal_target($id,$key) {
    return hash_hmac('sha256',$id.'|'.$key,wp_salt('nonce'));
}

function renewal_email_html($body,$link,$label) {
    $button='<a href="'.esc_url($link).'">'.esc_html($label).'</a>';
    return str_replace(esc_html($link),$button,nl2br(esc_html($body)));
}

function renewal_link($target='') {
    $args=['sv_page'=>'login'];
    if ($target!=='') $args['sv_renew']=$target;
    return add_query_arg($args,volunteer_url()).'#sv-upload';
}

function renewal_hint($source) {
    $value=$source['sv_renew']??'';
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value)?$value:'';
}

function renewal_auth_field() {
    if ($target=renewal_hint($_GET)) hidden('sv_renew',$target);
}

function renewal_upload_controls($preview) {
    if ($preview) echo '<fieldset disabled><legend>Upload preview · Read only</legend>';
    renewal_inputs();
    echo '<label>Certificate (PDF, JPG or PNG, up to '.esc_html(size_format(renewal_limit())).')<input type="file" name="proof" accept=".pdf,.png,.jpg,.jpeg" required></label><button type="submit">Submit for approval</button>';
    if ($preview) echo '</fieldset>';
}

function portal_renewal_history($state,$id,$preview) {
    $p=$state['people'][$id]??[];
    $a=$GLOBALS['serviam_account']??[];
    if (!owned($p,$id) || !in_array($id,array_merge($a['holders']??$a['people']??[],$a['children']??[]),true)) return;
    $rows=array_reverse($p['renewal_history']??[]);
    if (!$rows) return;
    $seen=[];
    echo '<details><summary>Renewal history · '.esc_html($p['name']).' ('.count($rows).')</summary>';
    foreach ($rows as $row) {
        $key=$row['requirement']??'';
        $status=$row['status'];
        $reversed=isset($row['reversal']);
        $latest=!isset($seen[$key]);
        $seen[$key]=true;
        echo '<article style="border-top:1px solid #dce1ef;padding:14px 0"><strong>'.esc_html($row['name'].' · '.$status).'</strong>';
        echo '<div>Submitted '.esc_html(wp_date('M j, Y · g:i a',$row['submitted'])).' · Reviewed '.esc_html(wp_date('M j, Y · g:i a',$row['reviewed'])).'</div>';
        echo '<div>Previous expiration · '.esc_html($row['previous']?:'None recorded').' · Requested · '.esc_html($row['requested']).'</div>';
        if ($status==='Approved') echo '<div>Approved expiration · '.esc_html($row['approved']).'</div>';
        else echo '<p><strong>Reason for denial</strong> · '.esc_html($row['reason']?:'Please contact the parish office for assistance.').'</p>';
        if ($reversed) {
            echo '<div>'.($status==='Denied'?'Denial reversed · Submitted dates approved':'Approval reversed · Previous record restored').' · '.esc_html(wp_date('M j, Y',$row['reversal']['time'])).'</div>';
        } elseif ($latest && $status==='Denied' && $key && can_submit_renewal($state,$id,$key) && !isset($state['renewals'][$id][$key])) {
            if ($preview) echo '<button type="button" disabled>Resubmit corrected certificate</button>';
            else echo '<a class="uk-button uk-button-primary" href="'.esc_url(renewal_link(renewal_target($id,$key))).'">Resubmit corrected certificate</a>';
        }
        echo '</article>';
    }
    echo '</details>';
}

function portal_renewals($state,$preview) {
    $target=renewal_hint($_GET);
    $items=[];
    $matched=false;
    foreach (portal_profile_ids() as $id) foreach ($state['requirements']??[] as $key=>$rule) {
        if (!can_submit_renewal($state,$id,$key)) continue;
        $item=[$id,$key,$rule];
        if ($target===renewal_target($id,$key)) {
            $matched=true;
            array_unshift($items,$item);
        } else $items[]=$item;
    }
    ob_start();
    foreach (portal_profile_ids() as $person) portal_renewal_history($state,$person,$preview);
    $history=ob_get_clean();
    if (!$items && !$preview && !$target && !$history) return;
    echo '<section id="sv-upload" style="scroll-margin-top:60px" class="uk-card uk-card-default uk-card-body"><h3>Certification renewals</h3>';
    if ($target && !$matched) echo '<p role="status">This renewal is unavailable for the current account. Check that you signed in with the correct account or contact the parish office.</p>';
    if (!$items && $preview) {
        echo '<p>No active certification applies to the profiles this account can manage. Assign a requirement to the minister’s ministry to enable uploads.</p>';
        echo '<p><a href="'.esc_url(manager_url('roles')).'">Manage ministry requirements</a></p>';
        echo '<details><summary>Preview the minister upload form</summary>';
        renewal_upload_controls(true);
        echo '</details>';
    }
    echo $history;
    if ($items) echo '<p>Upload only proof of certification. Leave out background reports and identity documents. Your current dates stay in place until approval.</p>';
    foreach ($items as $i=>[$id,$key,$rule]) {
        $p=$state['people'][$id];
        $record=$p['certifications'][$key]??[];
        echo '<h4>'.esc_html($p['name'].' · '.$rule['name']).'</h4><p>'.esc_html(credential_status($rule,$record,current_time('Y-m-d')).(!empty($record['until'])?' · Expires '.$record['until']:'')).'</p>';
        if (isset($state['renewals'][$id][$key])) {
            echo '<p role="status">Awaiting administrator review · Proposed expiration '.esc_html($state['renewals'][$id][$key]['dates']['until']).'</p>';
            continue;
        }
        $retry=false;
        foreach (array_reverse($p['renewal_history']??[]) as $row) {
            if (($row['requirement']??'')!==$key) continue;
            $retry=$row['status']==='Denied' && !isset($row['reversal']);
            if ($retry) echo '<p><strong>Renewal denied</strong> · '.esc_html($row['reason']?:'Please contact the parish office for assistance.').'</p>';
            break;
        }
        echo '<details'.(($matched || $preview) && !$i?' open':'').'><summary'.($retry?' class="uk-button uk-button-primary"':'').'>'.($retry?'Resubmit corrected certificate':'Submit renewed certificate').'</summary>';
        if (!$preview) {
            portal_form('submit_renewal',$id);
            hidden('requirement',$key);
        }
        renewal_upload_controls($preview);
        if (!$preview) echo '</form>';
        echo '</details>';
    }
    echo '</section>';
}

function renewal_queue($state) {
    if (!isset(management_tabs($state,true)['people'])) return;
    if (empty($state['renewals'])) {
        echo '<section id="sv-renewals"><details><summary>Certification renewals · No pending submissions</summary><p>Ministers upload proof under Account → Certification renewals. New submissions appear here for review.</p></details></section>';
        return;
    }
    echo '<section id="sv-renewals"><h2>Certification renewals awaiting approval</h2><p>Verify the uploaded document and dates before approving. Both decisions remove the uploaded file. Treat uploads as untrusted documents.</p>';
    foreach ($state['renewals'] as $id=>$requests) foreach ($requests as $key=>$r) {
        $p=$state['people'][$id];
        echo '<details><summary>'.esc_html($p['name'].' · '.$state['requirements'][$key]['name'].' · Submitted '.wp_date('M j, Y',$r['submitted'])).'</summary>';
        echo '<p>Current expiration · '.esc_html(($p['certifications'][$key]['until']??'')?:'None').'</p>';
        foreach (['download_renewal'=>'Download certificate','approve_renewal'=>'Approve renewal','deny_renewal'=>'Decline renewal'] as $op=>$title) {
            form($op,$op==='download_renewal'?'':$title.' and remove the uploaded file?');
            hidden('person',$id);
            hidden('requirement',$key);
            hidden('document',$r['document']);
            if ($op==='approve_renewal') renewal_inputs($r['dates']);
            if ($op==='deny_renewal') input('Reason sent to minister (optional)','reason');
            finish($title,$op==='approve_renewal');
        }
        echo '</details>';
    }
    echo '</section>';
}
