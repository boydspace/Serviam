<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function minister_guides($family=false) {
    $schedule=$family===null?'My schedule or Family calendar':($family?'Family calendar':'My schedule');
    $contact=sms_enabled()?'sign-in email or mobile number':'sign-in email';
    $items=[];
    $add=function($group,$title,$page,$keywords,...$steps)use(&$items){
        $items[$group][]=compact('title','page','keywords','steps');
    };
    if (replies_enabled()) $add('Scheduling by text','How do I respond by text?','account','SMS substitute confirm signup volunteer open',
        'Use the personal mobile number on your account. In Notification preferences, choose Text or Email and text for reminders or changes, volunteer openings or substitute requests. Use the portal for shared numbers and other family members.',
        'Text SCHEDULE to your parish texting number for your next assignments. Reply CONFIRM followed by the number shown to acknowledge one assignment, or SUB and the number to ask for a substitute. You remain responsible until someone accepts. Use KEEP with the new number to withdraw the request.',
        'Text OPEN for positions you can cover. Reply YES with the number beside the position you want. Wait for confirmation before assuming you are scheduled. Codes expire after 24 hours. Request a new list if needed.');
    $add('Signing in','How do I sign in for the first time?','login','welcome invitation temporary password login',
        'Open the parish minister portal. Under Sign in with a password, enter the email address that received your welcome message and the temporary password.',
        'Select Sign in. Choose a personal password when prompted and select Save password. A temporary password lasts 48 hours. Use the newest invitation.',
        "Prefer a code? Enter your $contact and select Send a sign-in code. Enter the six digits on the same device within 10 minutes and select Verify code.");
    $add('Signing in','I forgot my password or my invitation expired.','login','locked out reset login',
        "On the sign-in screen, open Forgot your password? Enter your $contact and choose Send reset code.",
        'Enter the six-digit code in the same browser and select Verify code. Choose a new password of at least 12 characters, repeat it and select Save password.',
        'If you are already signed in, open Account and select Change password.');
    $add('Signing in','Why haven’t I received my code?','login','email spam text sms missing verification',
        "Check that you used the $contact registered with the parish. A shared inbox may receive mail for more than one person.",
        'Check junk mail and wait at least one minute before requesting a new code. Use the newest code in the browser where you requested it.',
        'If messages are paused, use your password. If you still cannot get in, ask the parish office to check your login. Never share a code or password.');
    $add('Account & contact','How do I change my notifications?','login','email text sms reminders volunteer substitute unsubscribe',
        'Open Account and find Notification preferences under your name. Choose Email, Text, Email and text, or Off separately for reminders, assignment changes, volunteer openings, substitutes and group messages.',
        'Confirm consent for new text selections and select Save notification preferences. You can still volunteer or cover a substitute request in the portal.',
        'Shared logins can have separate preferences for each authorized mailbox holder. Another member may still receive messages in the same inbox.');
    $add('Schedules','Where do I see my assignments?','assignments','mass shift print pdf download list',
        "Open $schedule. Choose Calendar and use the arrows to change months, or choose List for all upcoming assignments.",
        'Select a marked date for details. Check the service time and ministry. Choose Export PDF to save or print the displayed schedule. Open Review needed to see all upcoming dates for a schedule. Select I have reviewed these assignments for each profile. If dates change, review them again.',
        'Only published assignments appear. If something is missing, check the selected person and month, then contact your coordinator.');
    $add('Schedules','How do I see the whole parish schedule?','parish','full calendar list pdf print',
        'Open Full schedule. Choose a ministry or service and select Apply filters. Use Clear filters to return to the full parish view.',
        'Select a service on the calendar or switch to List. Export PDF is available when the selected view has services.');
    $add('Volunteering','How do I request a substitute or withdraw my request?','assignments','sub cancel need replacement cannot serve cover',
        "Find your assignment in $schedule or Full schedule. Check the date, ministry and name, then select Request a substitute.",
        'You remain assigned until someone takes the position. If the service is soon and the position is still uncovered, contact your coordinator directly.',
        'If you can serve after all, choose Withdraw request while it is still open. If someone has already taken it, contact the coordinator.');
    $add('Volunteering','How do I volunteer for an opening or cover someone?','parish','sign up signup sub fill in replacement',
        'Open Full schedule. Check the option to show only openings and substitute requests you or your family can cover. Select Apply filters.',
        'Choose Sign up for an open position or Cover for a substitute request. If several names appear, check who will be serving before you select the button.',
        'You can also use Volunteer or Substitutes. If no button appears, check your ministry qualifications, availability and overlapping assignments.');
    $add('Volunteering','Can I swap assignments?','substitutes','switch trade exchange sub',
        'Request a substitute for your own assignment. Open Substitutes to look for a compatible request from another minister.',
        'Review both services before choosing Offer to swap or Accept swap. An offer stays pending until accepted. Check your schedule again after the exchange.');
    $add('Availability','How do I block vacation dates or remove them?','availability','away unavailable time off cancel trip range family',
        'Open Availability and check the name above the form. Select Choose dates or Edit dates.',
        'Use Single days for separate dates or Date range for a trip. Select the first and last day. If relatives are listed, check only those who will also be away.',
        'To undo a date block, select the × beside it. Check each affected family profile. Choose Save preferences.',
        'Unavailable dates apply across ministries. For an assignment already on your schedule, request a substitute separately.');
    $add('Availability','How do I block recurring dates?','availability','unavailable repeat monthly first third last alternate weekend annual seasonal',
        'Choose Add repeat under your name. Select the pattern, starting date and days. For alternating weekends, choose Saturday and Sunday and start on the first Saturday you are away. Weeks start on Monday.',
        'For first and third Sundays, choose Selected weekdays each month, Sunday, First and Third. Check the upcoming dates. Add an exception to skip a date for this rule only.',
        'Save preferences. If you are already scheduled, arrange coverage or add an exception before saving. Remove repeat and save to stop a rule.');
    $add('Availability','Can I choose different services for each ministry?','availability','preferences times mass lector eucharistic special yearly annual',
        'Open Availability and find Service preferences by ministry. Set each service separately, such as Preferred for Saturday as a lector and Preferred for Sunday as a Eucharistic Minister.',
        'For Special / yearly services, choose Off to keep automatic assignments off. You can still volunteer for eligible openings unless you blocked the date or have a conflict.',
        'Select Save preferences. A preference helps with scheduling and does not reserve a position.');
    $add('Family & calendars','How do I manage my family’s schedules?','assignments','children parent household shared color',
        'If your login manages several profiles, My schedule becomes Family calendar. Choose Everyone for a color-coded view or select a name to see one person.',
        'On Availability, Volunteer and Substitutes, check the profile name before saving or signing up.',
        'If a family member is missing, ask the parish office to check your profile access and parent or child settings. A shared last name does not grant access.');
    $add('Family & calendars','How do I subscribe in Google Calendar or Apple Calendar?','assignments','sync phone ics iphone android color feed',
        "Open $schedule and expand Subscribe to calendar · Google & Apple. Choose Everyone for a combined calendar or separate names for individual colors. Using both can duplicate events.",
        'Select Create private subscription link. For Apple, choose Subscribe in Apple Calendar. For Google, choose Copy link and follow the instructions beside the private URL.',
        'Your app checks for changes periodically. A downloaded .ics file is a one-time copy. Check the portal for the latest assignments.',
        'Keep subscription links private. If you shared one by mistake, select Revoke subscription link and remove the old calendar from your app.');
    $add('Account & contact','How do I change my email or phone number?','login','mobile update profile verification',
        'Open Account and find Contact details. Enter one new contact and choose Verify new email or Verify new phone.',
        'Check the destination shown on screen. Enter the verification code within 10 minutes and select Confirm change. Your profile and login update together.',
        'Your password stays the same. Sign in again on other devices. If the form is unavailable, ask the parish office for help.');
    $add('Account & contact','How do I contact another minister?','roster','message ministry roster email privacy',
        'Open Ministry roster and choose a ministry you share. Select Contact beside the minister’s name if available.',
        'Check the sender if you manage several profiles. Write your message and select Send email. The recipient receives your name and a reply link.',
        'A family may share an inbox. Leave out confidential information. Use Request a substitute to put a coverage request on the schedule.');
    return $items;
}

function minister_signin_help() {
    $html='<details class="sv-access-help"><summary>Need help signing in?</summary>';
    foreach (minister_guides()['Signing in'] as $guide) {
        $html.='<details><summary>'.esc_html($guide['title']).'</summary><ol>';
        foreach ($guide['steps'] as $text) $html.='<li>'.esc_html($text).'</li>';
        $html.='</ol></details>';
    }
    return $html.'</details>';
}

function minister_help($pages=[],$standalone=false) {
    $guides=minister_guides($standalone?null: ($pages['assignments']??'')==='Family calendar');
    $html='<div class="sv-help"><div class="sv-help-tools" hidden><label>Search help<input type="search" placeholder="Try substitute, vacation or password" autocomplete="off"></label><label>Topic<select><option value="">All topics</option>';
    foreach ($guides as $group=>$_) $html.='<option>'.esc_html($group).'</option>';
    $html.='</select></label><button type="button">Clear</button></div><p role="status"></p><div class="sv-help-grid">';
    foreach ($guides as $group=>$items) {
        $html.='<section data-help-topic="'.esc_attr($group).'"><h3>'.esc_html($group).'</h3>';
        foreach ($items as $guide) {
            $page=$guide['page'];
            $html.='<details data-keywords="'.esc_attr($guide['keywords']).'"><summary>'.esc_html($guide['title']).'</summary><ol>';
            foreach ($guide['steps'] as $text) $html.='<li>'.esc_html($text).'</li>';
            $html.='</ol>';
            if (!$standalone && isset($pages[$page])) {
                $link=sv_link(['sv_page'=>$page,'sv_view'=>false,'sv_month'=>false,'sv_person'=>false,'sv_role'=>false,'sv_service'=>false,'sv_available'=>false,'sv_to'=>false]);
                $html.='<a href="'.$link.'">Open '.esc_html($pages[$page]).' →</a>';
            }
            $html.='</details>';
        }
        $html.='</section>';
    }
    $html.='</div><p><strong>Still need help?</strong> Contact the parish office with the service date, ministry and what you tried. Keep passwords, codes and calendar links private.</p>';
    if ($standalone) $html.='<a href="'.esc_url(volunteer_url()).'">Open the minister portal →</a>';
    return $html.'</div>';
}
