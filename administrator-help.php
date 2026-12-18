<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

// Keep Help outside TABS. It describes existing grants and never grants access.
function admin_guides($state) {
    $tabs=management_tabs($state);
    if (!$tabs) return [];
    $wp=current_user_can('manage_options');
    $edit=management_tabs($state,true);
    $topics=[];
    $add=static function($tab,$access,$title,$destination,$keywords,...$steps) use (&$topics,$tabs,$edit,$state,$wp) {
        if ($tab!=='dashboard' && !isset($tabs[$tab])) return;
        $scope=$wp?null:ministry_section_access($state,$tab);
        if ($scope===[]) return;
        if ($access==='wp' && !$wp) return;
        if ($access==='edit' && !isset($edit[$tab])) return;
        if ($access==='local' && ($scope===null || !in_array('edit',$scope,true))) return;
        if ($access==='read' && ($scope!==null || isset($edit[$tab]))) return;
        if ($access==='scope' && $scope===null) return;
        $link=url($tab);
        if ($destination!=='') {
            if ($destination[0]==='#') $link.=$destination;
            else {
                [$key,$value]=explode('=',$destination,2);
                $link=add_query_arg($key,$value,$link);
            }
        }
        $topics[$tab][]=compact('title','keywords','steps','link');
    };
    $add('dashboard','all','Where should I start?','','access permissions missing tab',
        'Open Dashboard for a summary of the sections you manage. Choose a section in the administration menu to see its full details.',
        'View only lets you inspect records. By ministry limits you to named ministries. If a tool is missing, ask a WordPress administrator to check your Serviam account.');
    $add('dashboard','wp','Prepare the parish for launch','','setup checklist migration go live',
        'Work through the Parish Launch Wizard on the dashboard. Recheck each step after updating the linked settings.',
        'Verify the portal and tablet on the parish site. Test a minister login and review the first published schedule before sending welcome emails.');
    $add('dashboard','wp','Check backup health and restore a copy','#sv-backups','google drive dropbox recovery failure',
        'Compare the most recent successful local and cloud backups. Use Test connection after changing cloud credentials and Back up now to create a fresh copy.',
        'In Backup history, select a successful backup and review the restore preview. Confirm only if you intend to replace current data. Check the safety backup and review account access after restoring.');

    $add('schedule','all','Find a service and check coverage','','calendar list date open substitute',
        'Open Schedule and check the date range. Find the service by date and time, then read the assignments for the ministry you need.',
        'An open position has no assigned minister. A substitute request still belongs to the original minister until someone covers it.');
    $add('schedule','edit','Build a new schedule','wizard=1','wizard mass dates range draft',
        'Name the schedule and set its first and last days. Choose the ministries, then the recurring services.',
        'Review each annual service. For Holy Saturday, include the Vigil and turn off the regular Mass for that date if appropriate.',
        'Check the summary and create the draft. Review recurring assignments before using Auto-fill drafts.');
    $add('schedule','edit','Resolve an overlapping schedule','','duplicate existing draft conflict import',
        'Find the service date, time and ministry named in the warning. Check existing schedules and drafts covering that date.',
        'Open the existing schedule to change the assignment. For a separate schedule, adjust its dates or ministry selection so the same positions are not created twice.');
    $add('schedule','edit','Restart a rotation partway through a draft','','clear service time reapply order',
        'Open the draft and expand Clear by ministry and service time. Select the ministry, service and first date to change.',
        'Choose how to clear the positions and review the affected dates before confirming. When reapplying a rotation, select the person who should serve next.',
        'Check the last unchanged date and the first two new assignments before publishing.');
    $add('schedule','edit','Compare and publish changes','','readiness conflict release notice',
        'Open the draft and select Publication readiness report & comparison. Expand Changed to compare the prior roster with the draft.',
        'Correct blocking conflicts. Review openings, availability and substitute requests. Check whether to email assignments on first publication.',
        'Choose Publish schedule, check the email preview and acknowledge any intentional exceptions before confirming.');
    $add('schedule','edit','Recover an earlier schedule version','','undo restore history deleted',
        'Find Version history for the schedule. For a deleted schedule, look under Removed schedules.',
        'Check the version date and action, then review the proposed restoration. Choose Restore as draft and recheck conflicts before publishing.');
    $add('schedule','local','Manage coverage for my ministry','','leader sub draft publish',
        'Select Edit beside a ministry you manage. Under Needs coverage, select the service to open its assignments.',
        'Choose a qualified replacement. Save the draft or use Update & notify for a published assignment.',
        'Review the publication report for single-ministry drafts. Ask a parish administrator to publish shared schedules.');
    $add('rules','edit','Set up recurring assignments or rotating teams','','preassignment counters first third sunday',
        'Choose a ministry and service. Select an individual, a team or a rotation. Set the repeat pattern and the starting date.',
        'For a rotation, check the order before saving. New schedules apply the rule automatically. In an existing draft, choose Apply pre-assignments and review the results.');
    $add('rules','read','Review recurring assignments','','teams rotations',
        'Find the service and ministry in Pre-assignments. Check the repeat pattern and who is assigned. Ask an editor to change a rule.');
    $add('attendance','all','Check attendance, fill-ins and no-shows','','report sign in',
        'Select Attendance report, choose dates and a ministry, then apply the filters. Select a minister to see individual totals.',
        'Compare Scheduled with Actually served. Check for a missed tablet sign-in before following up about a no-show.');
    $add('attendance','all','Compare minister workloads','','fairness equal share frequency',
        'Select Fairness & workload and choose a date range. Compare scheduled positions with each person’s equal share.',
        'Current availability and certifications affect the estimate. Check rotations, teams and other commitments before adjusting a schedule.');
    $add('people','edit','Add a minister and set availability','','profile volunteer duplicate vacation',
        'Search the directory first. Choose Add minister and enter first and last names separately. Check the email and mobile number.',
        'Select qualified ministries before choosing service preferences. Add unavailable dates and save. Volunteer only keeps special services out of automatic scheduling.');
    $add('people','edit','Review a certificate renewal','','training approval denial expired',
        'Open the pending renewal in Ministers. Check the certificate and expiration date before approving. If denied, explain what needs to be corrected.',
        'The minister can resubmit from Account. To correct a decision, open the minister’s renewal history and review the reversal option.');
    $add('people','local','Manage members of my ministry','','roster request approval volunteer',
        'Expand Manage ministers. Search for an existing minister before requesting a new profile.',
        'Removing someone here removes only this ministry membership. Track new profiles under My minister requests.');
    $add('people','read','Find a minister','','directory profile roster',
        'Open Ministers to review the directory. Contact an editor for profile changes.');
    $add('people','scope','Check ministry membership','','roster members',
        'Find the named ministry and review its member list. Each ministry has its own access level.');
    $add('families','edit','Distinguish families with the same surname','','household relatives duplicate',
        'Search Families by member name and check who is already connected. Create a separate family for each household and add the correct existing ministers.',
        'Select who should serve together. Review portal access separately before allowing someone to manage another profile.');
    $add('families','edit','Record or cancel a family vacation','','unavailable dates children',
        'Open the family, choose unavailable dates and select only the members who will be away.',
        'Save and check the dates under each member. If plans change, edit or remove the affected entries.');
    $add('families','read','Review household availability','','vacation dates',
        'Find the family and check the unavailable dates beside each member. Ask a family editor to correct a date.');
    $add('accounts','all','Check an account and its linked profiles','','login password shared email',
        'Find the login in Portal accounts. Check whether access is enabled and which minister profiles it manages.',
        'A shared inbox can belong to several ministers. Verify the household before requesting changes to the linked profiles.');
    $add('accounts','wp','Grant administrator access by ministry','','permissions view only manager',
        'Choose a personal login and link the administrator’s own minister profile if they serve. Open the administrative permissions.',
        'Set only the sections needed. Choose ministry-specific access where available and set each ministry to view or edit as appropriate. Save and verify with the account holder.');
    $add('services','edit','Set seasonal Mass times and staffing','','summer winter Eucharistic minister',
        'Edit the weekly service. Enter the usual hours and ministry counts, then select the months when the alternate schedule applies.',
        'Enter the alternate hours and staffing. Save and check a schedule spanning the changeover month.');
    $add('services','edit','Calculate Easter and annual service dates','','Ash Wednesday Good Friday Vigil fixed',
        'Select Annual and choose a date rule. Confirm the calculated day and service time. Saved dates override the automatic rule.',
        'For a parish exception, add the specific year. Review the annual dates and conflicting weekly services in the schedule wizard.');
    $add('services','read','Check service times','','weekly annual dates',
        'Find the service and check the listed dates, times and staffing. Ask a service editor to change a pattern.');
    $add('roles','edit','Assign captains and managers','','ministry leaders multiple',
        'Open a ministry and select its captains. Save the ministry.',
        'Ask the account administrator to grant each captain the appropriate schedule, membership and email permissions. Naming a captain alone does not enable management.');
    $add('roles','edit','Check required certifications','','expired missing clearance training renewal',
        'Edit the ministry and review its requirements. Use Track only while entering records. Required rules affect eligibility on the service date.',
        'Open the Ministers list to see missing and expiring credentials. Email actions also require minister and messaging permissions.');
    $add('roles','read','Review ministries','','leaders directory',
        'Open Ministries to check the ministry list. Ask an editor to change captains or requirements.');
    $add('messages','edit','Publish a parish announcement','template=bulletins','news pinned expire',
        'Enter a title and message. Choose the first day and optional last day. Save a draft to preview the notice.',
        'Choose Publish on first day and save. For a live notice, confirm the audience separately to email a copy. Archive it to remove it from the portal.');
    $add('messages','edit','Collect availability before scheduling','template=availability_campaigns','campaign dates vacation',
        'Choose the schedule period and audience, then preview the recipients. Review the deadline before starting the campaign.',
        'Check responses before creating the schedule. Close the campaign when collection is complete.');
    $add('messages','edit','Invite volunteers and request substitutes','template=outreach','open positions digest follow up',
        'Set the ministry and date range for consolidated invitations. Choose whether to open closed vacancies, include substitutes and repeat reminders.',
        'Review the recipients and positions before sending. Check individual substitute requests and follow-up timing on the same page.');
    $add('messages','edit','Customize an email or text template','','tokens placeholders SMS',
        'Select a template and insert the available placeholders. Preserve any required link or code.',
        'Review the message and test it with your own address or number before using it with ministers.');
    $add('messages','wp','Send welcome emails to new ministers','template=welcome_campaign','first login onboarding password',
        'Review the campaign audience and exclude ministers who already signed in when appropriate. Check shared accounts and email addresses.',
        'Send a test to yourself. Review the final recipient list before starting the campaign. Reissuing a temporary password replaces the previous one.');
    $add('messages','wp','Troubleshoot missing emails','template=delivery','SMTP Fluent failed bounced delivery log',
        'Filter the delivery log by recipient and date. Paused means sending was disabled. Accepted means WordPress accepted the message, without confirming inbox delivery.',
        'Check the recipient’s notification preferences and spam folder. Review the mail provider log for delivery errors. Retry only after checking for duplicate sends.');
    $add('messages','read','Review message templates','','email text placeholders',
        'Open Messages to read the current subject and content for each template. Ask an editor to update the wording.');
    $add('messages','scope','Check the ministry email audience','','addresses shared contacts',
        'Find the ministry under Messages. The count reflects distinct eligible email addresses. Family members may share an address.');
    $add('messages','local','Email my ministry','','group outreach leader',
        'Expand Email ministers for the correct ministry. Enter a subject and message, then check the recipient count.',
        'Confirm the named ministry and send. Only active members who allow group messages are included.');
    $add('settings','all','Check notification defaults','','reminders SMS email timing',
        'Review the assignment reminder schedule. Email-only reminders use email even for ministers who prefer texts.',
        'Ministers can choose which notifications they receive in Account. Text reminders require parish texting setup and individual consent.');
    $add('settings','edit','Set reminders one week and one day before service','#reminders','7 days 1 day',
        'Enable assignment reminders. Choose 7 days before for one reminder and 1 day before for another.',
        'Choose delivery and local time for each, then save. Serviam checks hourly. Blank times use the service start time.');
    $add('settings','wp','Pair the sacristy tablet','#setup','kiosk sign in checkin fill in',
        'Open the check-in link shown under Sacristy tablet on the device. Anyone can view today’s published services.',
        'Generate a pairing code in Settings. Choose Pair this tablet on the device and enter the code within ten minutes. Bookmark the clean check-in address.');
    $add('settings','wp','Configure automatic backups','history=backups','cloud retention Google Drive Dropbox',
        'Choose the local backup schedule and retention. Keep the recovery password separately from the site.',
        'If using cloud storage, configure the destination and test the connection. Run a backup and verify both local and cloud results.');
    $add('settings','wp','Review administrator activity','history=activity','audit log changes',
        'Find the date and action in the activity log. Check the operation and recorded details before making corrections.');
    return $topics;
}

function administrator_help($state) {
    $topics=admin_guides($state);
    if (!$topics) return;
    $labels=['dashboard'=>'Dashboard']+TABS;
    $total=array_sum(array_map('count',$topics));
    echo '<section class="sv-admin-help"><h2>Administrator Help Center</h2><p>Find instructions for the sections you can access. Each guide links to its tools.</p>';
    echo '<div class="sv-guide-search" hidden><label>Search guides<input type="search" placeholder="Try a task or keyword" autocomplete="off"></label><label>Section<select><option value="">All sections</option>';
    foreach ($topics as $tab=>$_) echo '<option value="'.esc_attr($tab).'">'.esc_html($labels[$tab]).'</option>';
    echo '</select></label><button type="button" class="button">Clear</button></div><p role="status">'.$total.' guides</p><div class="sv-guide-grid">';
    foreach ($topics as $tab=>$guides) {
        $label=esc_html($labels[$tab]);
        echo '<div data-guide-section="'.esc_attr($tab).'"><h3>'.$label.'</h3>';
        foreach ($guides as $guide) {
            echo '<details data-search="'.esc_attr($guide['keywords']).'"><summary>'.esc_html($guide['title']).'</summary><ol>';
            foreach ($guide['steps'] as $step) echo '<li>'.esc_html($step).'</li>';
            echo '</ol><a href="'.esc_url($guide['link']).'">Open '.$label.' →</a></details>';
        }
        echo '</div>';
    }
    echo '</div></section>';
}
