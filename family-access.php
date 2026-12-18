<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function portal_profile_ids() {
    $account=$GLOBALS['serviam_account']??[];
    return array_unique(array_merge($account['people']??[],$account['family_profiles']??[],$account['children']??[]));
}

function parent_children($state,$account) {
    $holders=$account['holders']??$account['people']??[];
    if (!$holders || (!isset($account['shared_family']) && count($holders)!==1)) return [];
    $family=$state['people'][$holders[0]]['family']??'';
    if ($family==='') return [];
    foreach ($holders as $id) {
        $p=$state['people'][$id]??[];
        if (empty($p['active']) || (string)$p['family']!==(string)$family ||
            ($state['family_types'][$id]['type']??'')!=='parent' ||
            ($state['family_types'][$id]['family']??'')!==(string)$family) return [];
    }
    $children=[];
    foreach ($state['family_types']??[] as $id=>$info) {
        $p=$state['people'][$id]??[];
        if ($info['type']==='child' && $info['family']===(string)$family && !empty($p['active']) && (string)$p['family']===(string)$family) $children[]=$id;
    }
    return $children;
}

function family_access_url($family) {
    return add_query_arg('access',hash('sha256',(string)$family),url('families'));
}

function active_relatives($state,$family) {
    $members=[];
    foreach ($state['people'] as $id=>$p) {
        if ($family!=='' && (string)$p['family']===$family && $p['active']) $members[$id]=$p['name'];
    }
    return distinct_minister_labels($members);
}

// A matching surname or email by itself never authorizes another profile.
function minister_edges($state,$id) {
    $members=active_relatives($state,(string)($state['people'][$id]['family']??''));
    if (!isset($members[$id])) return;
    foreach ($state['accounts']??[] as $key=>$a) {
        if (empty($a['active']) || isset($a['shared_family']) || count($a['people'])!==1) continue;
        $owner=$a['people'][0];
        if (!isset($members[$owner])) continue;
        $children=parent_children($state,$a);
        foreach ($members as $target=>$name) {
            if ($owner===$target || ($owner!==$id && $target!==$id)) continue;
            yield [$key,$owner,$target,$owner===$id?$name:$members[$owner],
                in_array($target,$children,true),in_array($target,$a['family_profiles']??[],true)];
        }
    }
}

function minister_family_panel($state,$id) {
    $p=$state['people'][$id];
    if (!$p['active'] || $p['family']==='') return;
    echo '<details class="sv-sharing"><summary>Family access</summary><p>Check both directions for mutual access. Changes sign affected accounts out.</p>';
    $edges=iterator_to_array(minister_edges($state,$id));
    foreach ([1=>$p['name'].' can manage',0=>'Who can manage '.$p['name'].'?'] as $out=>$title) {
        echo '<fieldset><legend>'.esc_html($title).'</legend>';
        $found=false;
        foreach ($edges as [$key,$owner,$target,$name,$auto,$on]) {
            if (($owner===$id)!==(bool)$out) continue;
            $found=true;
            $field="family_edges[$key][$target]";
            if (!$auto) hidden($field,0);
            echo '<label><input type="checkbox" name="'.$field.'" value="1" '.checked($on || $auto,true,false).($auto?' disabled':'').'> '.esc_html($name).($auto?' · Automatic parent access':'').'</label>';
        }
        if (!$found) echo '<small>No eligible personal login. Check the family members and their sign-in accounts.</small>';
        echo '</fieldset>';
    }
    echo '<a href="'.esc_url(family_access_url($p['family'])).'">Parent, child & shared email settings</a></details>';
}

function save_minister_edges(&$state,$id) {
    require_valid(management_allowed($state,'family_access'),'Family editing access required.');
    if (($_POST['relative_id']??'')!=='keep' || empty($_POST['active'])) return;
    foreach (minister_edges($state,$id) as [$key,$owner,$target,$name,$auto,$on]) {
        $value=$_POST['family_edges'][$key][$target]??null;
        if ($auto || !in_array($value,['0','1'],true) || (bool)$value===$on) continue;
        $a=&$state['accounts'][$key];
        $profiles=$a['family_profiles']??[];
        if ($value==='1') $profiles[]=$target;
        else $profiles=array_values(array_diff($profiles,[$target]));
        $a['family_profiles']=$profiles;
        $a['access_family']=(string)$state['people'][$id]['family'];
        $a['version']=wp_generate_uuid4();
        unset($a);
    }
}

function shared_addresses($state,$family) {
    $inside=$outside=[];
    foreach ($state['people'] as $id=>$p) {
        $email=strtolower(trim($p['email']));
        if (!is_email($email)) continue;
        if ((string)$p['family']!==$family) $outside[$email]=true;
        elseif ($p['active']) $inside[$email][]=$id;
    }
    foreach ($state['accounts']??[] as $a) {
        if (($a['shared_family']??null)===$family) continue;
        $outside[strtolower($a['code_email']??'')]=true;
        $outside[strtolower($a['login'])]=true;
    }
    return array_filter(array_diff_key($inside,$outside),fn($ids)=>count($ids)>1);
}

function refresh_family_access(&$state) {
    foreach ($state['family_types']??[] as $id=>$info) {
        if ((string)($state['people'][$id]['family']??'')!==$info['family']) unset($state['family_types'][$id]);
    }
    foreach ($state['accounts']??[] as $key=>$a) {
        if (!isset($a['family_profiles'])) continue;
        $family=$a['access_family'];
        $members=active_relatives($state,$family);
        $ids=array_values(array_intersect($a['family_profiles'],array_keys($members)));
        if (isset($a['shared_family'])) {
            $holders=shared_addresses($state,$family)[$a['code_email']]??[];
            if (!$ids || $holders!==$a['holders']) {
                unset($state['accounts'][$key]);
                continue;
            }
        } elseif (!$a['active'] || !isset($members[$a['people'][0]??0])) $ids=[];
        if ($ids===$a['family_profiles']) continue;
        if ($ids) $state['accounts'][$key]['family_profiles']=$ids;
        else unset($state['accounts'][$key]['family_profiles'],$state['accounts'][$key]['access_family']);
        $state['accounts'][$key]['version']=wp_generate_uuid4();
    }
}

function save_family_access(&$state) {
    require_valid(management_allowed($state,'family_access'));
    $family=household_key($state);
    $members=active_relatives($state,$family);
    require_valid($members,'Choose an active family.');
    if (isset($_POST['family_types'])) {
        foreach ($members as $id=>$name) {
            $type=$_POST['family_types'][$id]??null;
            require_valid(in_array($type,['member','parent','child'],true),'Select a family role for each member.');
            if ($type==='member') unset($state['family_types'][$id]);
            else $state['family_types'][$id]=compact('family','type');
        }
        return 'Family roles saved. Parent access updates on the next portal visit.';
    }
    $selected=(array)($_POST['profiles']??[]);
    $ids=array_values(array_intersect(array_keys($members),$selected));
    require_valid(count($ids)===count($selected),'Choose active members of this family only.');
    $key=absint(field('account_id',false));
    $email=strtolower(field('shared_email',false));
    if ($email!=='') {
        $holders=shared_addresses($state,$family)[$email]??[];
        require_valid($holders,'Check this shared address in Ministers and Accounts.');
        $key=0;
        foreach ($state['accounts']??[] as $candidate=>$a) {
            if (($a['shared_family']??null)===$family && $a['code_email']===$email) $key=$candidate;
        }
        if (!$ids) {
            require_valid($key,'Choose at least one profile to share.');
            unset($state['accounts'][$key]);
            return 'Shared sign-in removed.';
        }
        if (!$key) {
            $key=$state['next']++;
            $state['accounts'][$key]=['tracking_id'=>wp_generate_uuid4(),'login'=>$email,'code_email'=>$email,'code_phone'=>'','people'=>[],'roles'=>[],
                'active'=>true,'hash'=>'','shared_family'=>$family,'holders'=>$holders];
        }
    } else {
        $a=$state['accounts'][$key]??[];
        require_valid(!empty($a['active']) && count($a['people'])===1 && isset($members[$a['people'][0]]),'Choose a personal login in this family.');
        $ids=array_values(array_diff($ids,$a['people']));
    }
    $state['accounts'][$key]['family_profiles']=$ids;
    $state['accounts'][$key]['access_family']=$family;
    $state['accounts'][$key]['version']=wp_generate_uuid4();
    return $email?'Family access saved. Request a sign-in code using the shared email.':'Family permissions saved. Sign in again to see the changes.';
}

function family_access_screen($state,$token) {
    echo '<p><a href="'.esc_url(url('families')).'">← All families</a></p>';
    foreach (family_groups($state['people']) as $key=>$all) {
        $family=(string)$key;
        if (hash('sha256',$family)!==$token) continue;
        $members=active_relatives($state,$family);
        echo '<section><h2>'.esc_html(household_title($state,$key,$all)).' · Portal access</h2>';
        if ($members) {
            echo '<h3>Parents and children</h3><p>Each parent or guardian automatically manages every child in this family, even a child without a login. Shared logins qualify when all mailbox holders are designated parents. Individual permissions below are separate.</p>';
            form('family_access');
            hidden('household',$token);
            foreach ($members as $id=>$name) {
                echo '<label>'.esc_html($name);
                dropdown('family_types['.$id.']',['member'=>'Family member','parent'=>'Parent or guardian','child'=>'Child account'],$state['family_types'][$id]['type']??'member');
                echo '</label>';
            }
            finish('Save family roles',true);
        }
        echo '
            <p>Choose whose assignments, sign-ups, availability and preferences each login can manage. These permissions never grant ministry leadership. Saving signs that login out.</p>
            <h3>Shared email</h3><p>Everyone who can read the mailbox can manage every selected profile. Include both parents and any children they manage. Sign in with an email code, then choose Change password if desired.</p>';
        $shared=shared_addresses($state,$family);
        if (!$shared) echo '<p>No available shared address. Use the same email on two active profiles in this family. Addresses used outside this family or reserved in Accounts need review.</p>';
        foreach ($shared as $email=>$holders) {
            $selected=[];
            foreach ($state['accounts']??[] as $a) {
                if (($a['shared_family']??null)===$family && $a['code_email']===$email) $selected=$a['family_profiles'];
            }
            echo '<article><h3>'.esc_html($email).'</h3><p>'.esc_html(implode(', ',array_intersect_key($members,array_flip($holders)))).'</p>';
            form('family_access','Confirm everyone with access to this mailbox may manage the selected profiles.');
            hidden('household',$token);
            hidden('shared_email',$email);
            checks('Profiles managed by this mailbox','profiles',$members,$selected);
            if ($selected) echo '<p>Clear all selections and save to turn off this shared login.</p>';
            finish($selected?'Save shared access':'Enable shared login',true);
            echo '</article>';
        }
        echo '<h3>Personal logins</h3><p>These changes work in one direction. A parent can manage a child without giving the child access to the parent. Choose all relatives for everyone who should manage the whole family.</p>';
        foreach ($state['accounts']??[] as $id=>$a) {
            $owner=$a['people'][0]??0;
            if (!$a['active'] || count($a['people'])!==1 || !isset($members[$owner])) continue;
            echo '<article><strong>'.esc_html($members[$owner].' · '.$a['login']).'</strong>';
            form('family_access');
            hidden('household',$token);
            hidden('account_id',$id);
            checks('Also manage','profiles',array_diff_key($members,[$owner=>true]),$a['family_profiles']??[]);
            finish('Save personal access');
            echo '</article>';
        }
        echo '<p>Manage sign-in contacts or existing multi-profile accounts under <a href="'.esc_url(url('accounts')).'">Accounts</a>.</p></section>';
        return;
    }
    echo '<p>Family no longer available.</p>';
}
