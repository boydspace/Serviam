<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

const FIELD_GROUPS=[
    'Certifications'=>['certification_list'=>'Required certificates with upload links','renewal_link'=>'Upload renewed certificate','certification'=>'Certification name','expiration'=>'Expiration date','days_left'=>'Days remaining'],
    'Self-registration'=>['applicant'=>'Applicant name','review_link'=>'Review link'],
    'Availability'=>['campaign'=>'Campaign name','period'=>'Schedule dates','deadline'=>'Response deadline'],
    'Coverage alerts'=>['failed_list'=>'Failed coverage emails','filled_list'=>'Covered services and ministries','coverage_list'=>'Unfilled positions by service'],
    'Contact changes'=>['contact_type'=>'Contact type','previous_contact'=>'Previous contact','new_contact'=>'New contact'],
    'Minister request'=>['requested_name'=>'Requested minister','approval_detail'=>'How the request was approved','denial_reason'=>'Reason for denial'],
    'Minister'=>['first_name'=>'First name','last_name'=>'Last name','name'=>'Full name','ministries'=>'Qualified ministries','family'=>'Family name'],
    'Volunteer opportunities'=>['open_positions'=>'All available positions','upcoming_assignments'=>'Upcoming assignments','next_assignment'=>'Next assignment','portal'=>'Volunteer portal link'],
    'Cancellation'=>['cancel_reason'=>'Cancellation reason'],
    'Service'=>['ministry'=>'Ministry','leaders'=>'Ministry leaders','service'=>'Service name','schedule'=>'Schedule name','previous_event'=>'Previous service date and time','event'=>'Full service details','open_count'=>'Open positions in this ministry'],
    'Date and time'=>['date'=>'Full date','short_date'=>'Short date','weekday'=>'Weekday','month'=>'Month','year'=>'Year','time'=>'Start time','end_time'=>'End time','days'=>'Reminder lead days'],
    'Parish'=>['parish'=>'Parish name','website'=>'Website link','today'=>'Today’s date','checkin'=>'Check-in link'],
    'Access'=>['code'=>'Sign-in code','temporary_password'=>'Temporary password']
];

function normalize_template($template) {
    foreach (['subject','body'] as $key) {
        if (!is_string($template[$key]??null)) continue;
        $text=str_replace('{{AllAvailablePositions}}','[open_positions]',$template[$key]);
        $template[$key]=preg_replace('/\{([a-z_]+)\}/','[$1]',$text);
    }
    return $template;
}

function available_fields($fields,$sms) {
    $fields=array_merge($fields,['parish','website','today','checkin']);
    if (in_array('cancel_reason',$fields,true)) return $fields;
    if ($fields===['name','first_name','schedule','portal','parish','website','today','checkin']) return $fields;
    if (array_intersect(['certification_list','certification','applicant','campaign','coverage_list','filled_list','failed_list'],$fields)) return $fields;
    if (!in_array('contact_type',$fields,true) && !in_array('code',$fields,true) && !in_array('temporary_password',$fields,true)) {
        $fields[]='portal';
        if (!$sms) {
            $fields[]='open_positions';
            $fields[]='upcoming_assignments';
        }
    }
    return $fields;
}

function recipient_values($state,$people,$text,$onlyRole=0) {
    $names=$first=$last=$ministries=$families=$assignments=[];
    $needSchedule=str_contains($text,'[upcoming_assignments]') || str_contains($text,'[next_assignment]');
    $groups=str_contains($text,'[family]')?family_groups($state['people']):[];
    foreach ($people as $id) {
        $p=$state['people'][$id];
        $names[]=$p['name'];
        $first[]=($p['first_name']??'')?:$p['name'];
        $last[]=$p['last_name']??'';
        foreach ($p['roles'] as $role) if (!$onlyRole || $role===$onlyRole) $ministries[$role]=$state['roles'][$role];
        $key=$p['family']??'';
        if (isset($groups[$key])) $families[$key]=household_title($state,$key,$groups[$key]);
    }
    if ($needSchedule) {
        foreach ($state['events'] as $event) {
            if (!$event['live'] || !upcoming($event)) continue;
            foreach ($event['slots'] as $slot) {
                if (($onlyRole && $slot['role']!==$onlyRole) || !in_array($slot['who'],$people,true)) continue;
                $person=count($people)>1?$state['people'][$slot['who']]['name'].' · ':'';
                $assignments[]=[$event['date'],$event['start'],$person.event_title($state,$event).' · '.$state['roles'][$slot['role']]];
            }
        }
        sort($assignments);
    }
    $lines=array_column($assignments,2)?:['No upcoming assignments'];
    return ['name'=>implode(' & ',$names),'first_name'=>implode(' & ',$first),
        'last_name'=>implode(' & ',array_unique(array_filter($last))),
        'family'=>implode(' & ',$families)?:implode(' & ',$names),'ministries'=>implode(', ',$ministries),
        'next_assignment'=>$lines[0],'upcoming_assignments'=>implode("\n",$lines)];
}

function field_picker($fields,$sms) {
    $allowed=available_fields($fields,$sms);
    echo '<details class="msg-picker"><summary>Insert placeholder</summary>
        <p>Choose a field for this message. Lists and sign-in codes always go in the body.</p>
        <input type="search" aria-label="Find a placeholder" placeholder="Search names or placeholders…">
        <div class="msg-browser"><div class="msg-categories" aria-label="Categories"></div><div class="msg-options">';
    foreach (FIELD_GROUPS as $group=>$labels) {
        $choices=array_intersect_key($labels,array_flip($allowed));
        if (!$choices) continue;
        echo '<div class="msg-fields"><strong>'.esc_html($group).'</strong>';
        foreach ($choices as $key=>$label) {
            $token='['.$key.']';
            echo '<button type="button" data-insert="'.esc_attr($token).'">'.esc_html($label).' <code>'.esc_html($token).'</code></button>';
        }
        echo '</div>';
    }
    echo '<p hidden role="status">No matching placeholders.</p></div></div>';
    if (in_array('open_positions',$allowed,true)) echo '<small>All available positions adds personalized Volunteer now links. Upcoming assignments lists published commitments.</small>';
    echo '</details>';
}
