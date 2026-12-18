<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function household_title($state,$key,$members) {
    if (isset($state['family_names'][$key])) {
        $stored=$state['family_names'][$key];
        foreach ($members as $name) if (strcasecmp($stored,$name.' family')===0) return surname_title($state,$members);
        return $stored;
    }
    if (!preg_match('/^HH-[a-f0-9-]{36}$/D',(string)$key)) return (string)$key;
    return surname_title($state,$members);
}
function surname_title($state,$members) {
    $surnames=[];
    foreach ($members as $id=>$name) {
        $last=trim($state['people'][$id]['last_name']??'');
        if ($last==='') $last=str_contains($name,',')?trim(explode(',',$name,2)[0]):preg_replace('/^.*\s/u','',trim($name));
        $surnames[$last]=($surnames[$last]??0)+1;
    }
    arsort($surnames);
    return $surnames?array_key_first($surnames).' Family':'Family';
}

function household_key($state) {
    $token=field('household',false);
    if ($token==='') return '';
    foreach (family_groups($state['people'])+($state['family_names']??[]) as $key=>$unused) {
        if (hash('sha256',(string)$key)===$token) return (string)$key;
    }
    require_valid(false,'This family changed. Reload the directory.');
}

function family_date_summary($dates) {
    $dates=array_unique($dates);
    sort($dates,SORT_STRING);
    $ranges=[];
    for ($i=0;$i<count($dates);$i++) {
        $first=$last=day($dates[$i]);
        while (isset($dates[$i+1]) && $last->modify('+1 day')->format('Y-m-d')===$dates[$i+1]) {
            $last=day($dates[++$i]);
        }
        $ranges[]=$first===$last?$first->format('M j, Y'):
            $first->format($first->format('Y')===$last->format('Y')?'M j':'M j, Y').' – '.$last->format('M j, Y');
    }
    return implode(' · ',$ranges);
}

function family_availability_form($state,$revision) {
    $key=household_key($state);
    $members=family_groups($state['people'])[$key]??[];
    require_valid($members,'Add members to this family first.');
    sort_minister_options($members,$state['people']);
    echo '<form data-family-calendar><div class="minister-fields"><h3>'.esc_html(household_title($state,$key,$members)).'</h3>';
    hidden('op','save_family_dates');
    hidden('revision',$revision);
    hidden('household',field('household'));
    $saved=[];
    foreach ($members as $id=>$name) {
        foreach (array_unique($state['people'][$id]['away']) as $date) $saved[$date][]=$id;
    }
    ksort($saved);
    echo '<p>Uncheck a member to clear their dates. Remove a range to clear it for everyone checked. Changes take effect when you save.</p>';
    echo '<div class="serviam-away" data-family-calendar data-saved="'.esc_attr(wp_json_encode($saved)).'" data-relatives="'.esc_attr(wp_json_encode($members)).'" data-today="'.esc_attr(current_time('Y-m-d')).'">';
    input('Dates','away',implode(',',array_keys($saved)));
    echo '</div></div><div class="minister-footer"><button type="button" class="button" data-close>Cancel</button>';
    echo '<button type="submit" class="button button-primary">Save unavailable dates</button></div></form>';
}

function save_family_dates(&$state) {
    $key=household_key($state);
    $members=family_groups($state['people'])[$key]??[];
    require_valid($members,'Add members to this family first.');
    $selected=array_filter(explode(',',field('away',false)),'strlen');
    $dates=posted_family_dates();
    $removed=posted_family_dates('removed_dates');
    require_valid($selected || $removed,'Select dates to add or remove.');
    foreach ($selected as $date) {
        require_valid(!empty($dates[$date]) || !empty($removed[$date]),'Select at least one family member for each new range.');
        day($date);
    }
    $changed=[];
    foreach ($removed as $date=>$ids) {
        require_valid(is_array($ids) && $ids,'Invalid date removal.');
        foreach ($ids as $id) {
            require_valid(is_int($id) && isset($members[$id]) && in_array($date,$state['people'][$id]['away'],true)
                && !in_array($id,(array)($dates[$date]??[]),true),'Check the selected family and dates before removing availability.');
            $changed[$id][$date]=true;
        }
    }
    // Check conflicts only for newly blocked dates. Keep unchanged entries intact.
    $added=[];
    foreach ($dates as $date=>$ids) {
        require_valid(is_array($ids) && in_array($date,$selected,true),'Check the selected dates.');
        foreach ($ids as $id) {
            require_valid(is_int($id) && isset($members[$id]),'Choose members of this family only.');
            if (!in_array($date,$state['people'][$id]['away'],true)) $added[$date][]=$id;
        }
    }
    apply_family_dates($state,$members,$added,$selected);
    foreach ($changed as $id=>$days) {
        $state['people'][$id]['away']=array_values(array_diff($state['people'][$id]['away'],array_keys($days)));
    }
    foreach ($added as $ids) foreach ($ids as $id) $changed[$id]??=[];
    $count=count($changed);
    if (!$count) return 'No changes to unavailable dates.';
    return 'Unavailable dates saved for '.$count.($count===1?' member.':' members.');
}

function household_form($state,$revision) {
    $key=household_key($state);
    $groups=family_groups($state['people']);
    $title=$key===''?'':household_title($state,$key,$groups[$key]??[]);
    $people=$state['people'];
    uasort($people,static function($a,$b) use ($key) {
        $order=($b['family']===$key)<=>($a['family']===$key);
        return $order ?: compare_ministers($a,$b);
    });
    echo '<form data-household><div class="minister-fields">';
    hidden('op','save_family');
    hidden('revision',$revision);
    hidden('household',field('household',false));
    input('Family name','name',$title,'text',true);
    echo '<label><input type="checkbox" name="together" value="1" '.checked(!empty($state['together'][$key]),true,false).'> Schedule family members together</label>';
    $together=$state['together'][$key]??true;
    echo '<fieldset data-group-options hidden><legend>Who should serve at the same Mass?</legend>';
    echo '<label><input type="radio" name="group_mode" value="all" '.checked($together===true,true,false).'> Everyone in this family</label>';
    echo '<label><input type="radio" name="group_mode" value="some" '.checked(is_array($together),true,false).'> Choose members</label>';
    echo '<div data-group-list data-initial="'.esc_attr(wp_json_encode(is_array($together)?$together:[])).'"></div>';
    echo '<small>Auto-fill tries to place eligible members together. Others follow their own service preferences.</small></fieldset>';
    echo '<label>Find ministers<input type="search" placeholder="Name, email or phone" data-find-member></label>';
    echo '<p>Choose existing ministers below. Families can share a name. Each minister can belong to one family.</p>';
    echo '<div class="line"><b data-member-count aria-live="polite"></b><label><input type="checkbox" data-selected-only> Show selected only</label></div>';
    echo '<div class="household-members">';
    $titles=[];
    $labels=distinct_minister_labels(array_map(fn($p)=>$p['name'],$people));
    foreach ($groups as $group=>$names) $titles[$group]=household_title($state,$group,$names);
    foreach ($people as $id=>$p) {
        $old=$p['family'];
        $here=$key!=='' && $old===$key;
        $move=$old!=='' && !$here;
        $detail=implode(' · ',array_filter([$p['email'],display_phone($p['phone']),$p['active']?'':'Inactive']));
        echo '<label><input type="checkbox" data-member="'.(int)$id.'" '.checked($here,true,false).'><span><b>'.esc_html($labels[$id]).'</b><small>'.esc_html($detail).'</small>';
        if ($move) echo '<em>Currently in '.esc_html($titles[$old]).'</em>';
        echo '</span></label>';
    }
    echo '</div><p data-no-members hidden>No matching ministers.</p></div><div class="minister-footer">';
    if ($key!=='') echo '<button type="button" data-remove class="button-link-delete">Delete family</button>';
    echo '<button type="button" class="button" data-close>Cancel</button><button type="submit" class="button button-primary">'.($key===''?'Create family':'Save family').'</button></div></form>';
}

function change_household(&$state,$remove) {
    $key=household_key($state);
    if ($remove) {
        require_valid($key!=='','Select an existing family.');
        unset($state['family_names'][$key],$state['together'][$key]);
        foreach ($state['people'] as $id=>$p) {
            if ($p['family']===$key) $state['people'][$id]['family']='';
        }
        return 'Family deleted. Minister records kept.';
    }
    $name=field('name');
    $ids=json_decode(field('members'),true);
    require_valid(is_array($ids),'Choose family members again.');
    $selected=[];
    foreach ($ids as $id) {
        require_valid(is_int($id) && isset($state['people'][$id]),'Choose existing ministers only.');
        $old=$state['people'][$id]['family'];
        require_valid($old==='' || $old===$key || field('confirm_moves',false)==='1','Confirm moving members from other families.');
        $selected[$id]=true;
    }
    if ($key==='') $key='HH-'.wp_generate_uuid4();
    $state['family_names'][$key]=$name;
    if (isset($_POST['together'])) $state['together'][$key]=true;
    else unset($state['together'][$key]);
    if (isset($_POST['together']) && field('group_mode',false)==='some') {
        $subset=array_values(array_intersect(array_keys($selected),(array)($_POST['group_ids']??[])));
        require_valid(count($subset)>=2,'Choose at least two family members to serve together.');
        $state['together'][$key]=$subset;
    }
    foreach ($state['people'] as $id=>$p) {
        if (isset($selected[$id])) $state['people'][$id]['family']=$key;
        elseif ($p['family']===$key) $state['people'][$id]['family']='';
    }
    return $name.' saved with '.count($selected).' '.(count($selected)===1?'member.':'members.');
}
