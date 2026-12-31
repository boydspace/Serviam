# Serviam

Catholic Ministry & Volunteer Scheduling

### Recording attendance after Mass

**Undo an import** in Attendance → Service headcounts → Import history & undo. Parish-wide attendance editors can preview up to ten recent imports made with undo support. Choose the batch by its import time and service dates. Check each removal, restored value and protected correction before choosing **Undo this import**. The report filters do not limit an undo. Counts changed or cleared manually after the import stay as edited. Undo newer overlapping batches first. Undoing a batch removes it from this list and records the action in the administrator activity log.

Older imports made before undo support have no saved previous values. Correct those counts individually or import a corrected workbook. Undo history travels with new scheduler backups. Restoring an older backup also returns the undo history to that earlier point.

Open **Attendance → Multi-year trends** for a line graph of average attendance per Mass over the last five calendar years. Select 2–10 years, an ending year and one or all tracked services. Use the checkboxes to hide or show lines. The table below the graph lists every selected service with its average and number of counts for each year.

For five complete years, set the ending year to last year. To include this year and compare the same months and days, select the option to compare through today's date each year. Historical imports are included. Years without counts leave a gap, and recorded zeros count toward the average.

**Import previous years** from Attendance → Service headcounts → Import historical attendance. Enable attendance tracking in Services for each Mass first. Download the Excel template and enter one row per Mass in columns A–D of the first worksheet. Column F lists the service names to copy into column C.

| Date | Time | Service | Attendance |
| --- | --- | --- | --- |
| 2025-01-05 | 8:00 AM | Sunday Early Mass | 147 |

Use your own tracked service names. Match the same service across years even if its start time has changed. Enter the actual local start time for each date. Use Excel dates and times or text in YYYY-MM-DD and HH:MM or h:mm AM/PM format. Paste calculated counts as values. A blank or “Not recorded” is skipped. A zero is a recorded count. Use up to 5,000 entries per .xlsx file, up to 2 MB.

Choose **Preview import** and review the rows before confirming. The import covers the entire first sheet, including dates outside the report filters. Duplicate date, time and service combinations in one file must be corrected first. Existing counts are preserved unless you explicitly choose to replace differing counts. No past schedule or minister assignments are created. To verify the results, filter Service headcounts by the imported dates or compare the following year with the same dates last year.

In Attendance → Service headcounts, choose the dates and service, then select Enter count or Edit count. Parish-wide attendance editors can correct published services with tracking enabled once the service starts. Clear count returns a service to unrecorded and excludes it from averages. A recorded zero is included.

To download counts and graphs, select up to 366 days and one service or all tracked services. Choose **Apply filters**, select **PDF** or **Excel (.xlsx)**, then choose **Export headcounts**. Excel displays bars in the numeric cells for service averages and attendance by date.

For year-over-year attendance, set **Compare with** before applying filters. **Same dates last year** matches calendar dates and maps February 29 to February 28. **Same weekdays, 52 weeks earlier** pairs Sundays with Sundays. Choose a completed period or set Through to today for a partial month. Both exports include the comparison.

Each row matches the same service record across years, including seasonal time changes. A newly created replacement service appears separately. Change is the difference between average counts per Mass, calculated before rounding. Missing counts are skipped. If last year's average was zero, the percentage is unavailable.

WordPress administrators can open **Serviam → Settings → Backup & Migration** to export all data, preview an import, configure automatic backups or open backup history.

## Free updates from GitHub

Install the packaged ZIP with its original catholic-scheduler directory. Keep Serviam active so it can supply update information to WordPress. On WordPress 5.8 or later, use Plugins → Installed Plugins → Enable auto-updates for Serviam if desired. Manual updates remain available. Older versions without the updater need one manual installation of 1.122.0 or later.

Serviam checks the public boydspace/Serviam GitHub repository during WordPress update checks. No parish records, credentials or license keys are sent. GitHub receives the server's network requests. Results are cached for one hour, or ten minutes when no eligible release is available. Existing functionality continues offline. A newer release must be available at installation time and its ZIP must match the SHA-256 digest published by GitHub. This depends on the security of the GitHub account and is not independent package signing.

### Publishing a release

1. Review changes, run the integration tests and update the Version header in catholic-scheduler.php. Keep the plugin directory and main file names unchanged.
2. Push a matching tag such as v1.122.0 to the public boydspace/Serviam repository with the included GitHub Actions workflow enabled. The workflow checks syntax and builds a draft release. For manual packaging, attach a ZIP named serviam.zip containing the catholic-scheduler folder with plugin files directly inside it.
3. Review the draft, describe any compatibility changes and test the attached ZIP on a disposable WordPress site. Publish as the latest stable release only when ready. Drafts and prereleases are skipped. Use the attached serviam.zip instead of GitHub's automatic source archives.
4. Check Dashboard → Updates on a test site running the preceding updater-enabled version. Confirm update details, activation, Safe Mode and messaging settings. Keep a current backup before updating.

## Production Safe Mode

Fresh installations start in Safe Mode. Sites with an existing roster retain their previous status on upgrade or reactivation. The switch belongs to this WordPress site and stays in place during a Serviam data import.

Open Serviam → Dashboard as a WordPress administrator. Confirm Safe Mode is on before importing. Only WordPress administrators can preview the portal during setup. Public registration, sign-in, calendar feeds, live tablet check-in and Serviam email and SMS (including tests and codes) are blocked. Administration and configured backups continue.

Exclude portal, calendar and check-in pages from page and CDN caches. Clear existing caches when changing modes. Review the Parish Launch Wizard and complete the dashboard checklist. Choose **Go Live** to restore access. To open the portal with delivery still disabled, first pause communications in Messages. Due reminders and pending outreach can run on the next scheduled check after delivery resumes. Use the welcome campaign for imported accounts that need credentials.

Choose **Enable Safe Mode** on the dashboard to suspend access and sending again. Messages already accepted by a provider and previously downloaded calendars cannot be recalled. Other WordPress plugins remain independent. Keep a full site backup and hosting recovery access before installation.

## Administrator Help Center

Choose Admin help in Serviam in WordPress or in Parish Administration on the front end. Search by keyword, filter by section, expand a guide and follow its link to the relevant screen. Clear restores the full list. Guides stay readable when JavaScript is unavailable.

Help follows existing section and ministry permissions. View-only administrators get reading instructions. Ministry editors get ministry-specific tasks. Only WordPress administrators see restricted setup and recovery instructions. The minister portal Help tab remains separate.

## Parish announcements

Open Messages → Parish announcements in WordPress or Parish Administration. Parish-wide Messages edit access is required. Save a draft to preview the text and links. Choose Publish on first day, set an optional last day and pin important announcements. Both dates are inclusive in the WordPress time zone. Archive a notice to hide it immediately. Reopen it in the editor to save it as a draft or publish it again.

Signed-in ministers see up to two previews on Home and all live notices under Announcements. Use [serviam_announcements] for a separate signed-in page. Group email opt-outs do not hide the portal notices.

Saving a notice never sends email. For a live notice, review the saved message, check the audience confirmation and choose Email announcement. WordPress sends a separate copy with a portal link per unique eligible address. The communication pause, group email preferences and administrator copy settings apply. Resending includes all currently eligible addresses. Check the delivery log before resending.

## Twilio webhooks

In **Settings → Twilio**, copy the generated incoming message webhook and delivery status callback URLs. Configure your dedicated Messaging Service to send HTTP POST callbacks, and enable Advanced Opt-Out so Twilio sends recognized STOP, START and HELP events. Use the exact HTTPS URLs without redirects. For these keywords the incoming endpoint returns empty TwiML because Twilio handles the keyword replies. STOP blocks sends locally and withdraws reminder and category-specific text consent for every minister sharing the number. START removes the block but requires fresh consent before ministry notifications resume. HELP and unrelated replies do not change consent; unrelated message content is not stored. The separate opt-out safeguard survives schedule backup restoration; numbers with prior STOP/START history require fresh consent after restoring an older roster. Settings show the last authenticated inbound and status callbacks. The delivery log tracks Twilio message SIDs and provider status updates; a late callback cannot regress a terminal status. Verify a test text and STOP/START with a consenting test number before enabling bulk messages.

## Minister notification preferences

Add `[serviam_sms_info]` to a public WordPress Shortcode block for the read-only guide to parish-administered enrollment and existing-account notification preferences. New administrator assignment-reminder opt-ins require the consent method, staff name and explicit attestation. Retain the original written permission or a contemporaneous verbal-consent record. Serviam records the disclosure, actor, number and timestamp and attempts a single confirmation after saving new enrollment. Failed delivery is logged; check the message delivery log before retrying manually. Existing enrollments are not re-consented or texted on ordinary edits. Verify the parish name in Branding, the WordPress privacy policy and the SMS terms at /sms-terms/ before sharing it. The serviam_sms_terms_url filter can point to another terms page. Confirm the published policies cover ministry reminders. The guide never enrolls anyone.

In Account, choose email, text with email fallback (when enabled), or Off for assignment reminders. To start texts, select Text me, check the consent box and save. Changing your mobile number ends the old enrollment. New consent changes appear in the minister profile under Text reminder consent history. Earlier choices have no retroactive timestamps. Parish timing and email-only rules still apply. The four email checkboxes control assignment changes, opening invitations, substitute requests and parish or ministry group messages. All are enabled by default. Turning off an invitation category also removes its positions from emailed lists and follow-ups. The portal still shows eligible opportunities.

Preferences belong to each profile across ministries. Shared logins can manage authorized mailbox holders separately. Calendar delegation alone grants no notification controls. Account, certification, availability campaign, acknowledgment, direct roster contact and administrative messages remain separate. The parish communication pause takes precedence.

## Ministry leader dashboard

Open Ministry leader from the portal menu or the shortcut on Home. Leaders with several ministries can jump between them. Each ministry shows only the tools granted to that login. Draft coordinators keep their existing assignment controls.

Schedule leaders see upcoming published services, filled positions, open positions and substitute requests. A minister requesting a substitute still occupies the position until someone takes it. Choose a service under Needs coverage to open its editor. Upcoming drafts are counted separately. Ministry editors in Parish Administration also see the coverage overview in their schedule section.

Member managers see active ministers and their own pending requests. Email leaders see the number of distinct reachable addresses and a warning when sending is paused. Expand the ministry tools below the dashboard to work on the roster, review requests, email ministers or create schedules.

## Minister renewal history

In Account → Certification renewals, expand Renewal history beside the minister’s name to review decisions, expiration dates and denial reasons. For the latest denial, choose Resubmit corrected certificate to open the matching upload form. The same action appears beside the current record. While a request is pending, its proposed expiration appears in place of the upload form. Reviewers’ login details stay private.

## Certification renewal history

In Ministers, open a profile and expand Certification renewal history. Parish-wide minister editors can see pending requests and completed decisions in both WordPress and the parish portal. Times use the site's time zone. Each decision records the reviewer, the previous expiration at submission, the requested expiration, and the approved expiration or denial reason. The reviewer identity is saved at decision time.

Tracking begins with version 1.105.0 and includes requests still pending when you upgrade. Earlier decisions and manual date edits cannot be reconstructed. Encrypted Serviam backups include completed history. The profile history contains no document copies.

### Correct a decision

For decisions recorded from 1.106.0 onward, open the latest decision for that certification in the minister's renewal history. Reverse approval restores the previous date range or removes the record if none existed. Reverse denial approves the dates originally submitted. The uploaded file has already been deleted, so only confirm if you verified the certificate. If you need another copy, ask the minister to submit again.

The confirmation shows the effect before saving. The original decision remains visible with the correction time and reviewer. Each decision can be reversed once. New submissions, changed dates or subsequent decisions prevent reversal. Review affected assignments afterward. Serviam sends the minister a correction when email is available and enabled. Customize these messages in Messages → Certifications.

## Renewal links and administrator preview

Minister expiration emails include an Upload renewed certificate link. Denial emails include a Resubmit corrected certificate link alongside the reason for denial. Under Messages → Certifications, place [renewal_link] in the body of Minister expiration reminder or Renewal declined. Serviam appends the link to existing templates that omit it. The link selects the matching profile and requirement after sign-in. It does not grant access. Pending submissions show their status instead of another upload.

Use the portal’s View as selector and open Account to see a read-only upload form. When no requirement applies, expand Preview the minister upload form for an example. In Parish Administration → Ministers, Certification renewals shows pending requests or an empty queue.

## Submit a renewed certificate

In the portal, open Account → Certification renewals and choose Submit renewed certificate. Account holders can submit for their own profiles and linked children. Enter a start date on or before today and a future expiration later than the current one. Upload a PDF, JPG or PNG up to 2 MB (or the site limit if smaller). Submit proof only, without identity documents or background reports. The current certification remains in force while review is pending.

The notification administrator gets a review link. Parish-wide minister editors can open Ministers → Certification renewals awaiting approval from WordPress or the parish portal. Download and verify the document, correct dates if necessary and approve, or decline with an optional reason. The minister receives the outcome by email when sending is enabled and an email is available. Edit all three templates in Messages → Certifications.

Serviam uses OpenSSL and the site authentication salt to encrypt pending documents. PDF validation requires PHP Fileinfo. Uploaded evidence is untrusted and is not scanned for malware. Review files on a protected device and handle downloaded copies according to parish policy. Approval or denial deletes the stored upload. Serviam backups retain approved dates but exclude pending requests and uploads. Review pending items before restoring a backup or rotating site salts.

## Certification expiration emails

Under Settings → Reminders, enable certification reminders and enter up to three distinct lead times from 1 to 365 days. The suggested settings are 30 and 7 days. These reminders operate independently of assignment reminders and respect the master communication pause.

Serviam checks hourly using the parish date. For each active minister with a current dated record in a relevant ministry, it emails the minister, active leaders of the affected ministries and the selected notification administrator (falling back to the site administration email). Each address receives one message per minister, requirement, expiration date and reminder point. Shared addresses receive one message. Only the latest due reminder is sent after a missed check, up through the expiration day. WordPress mail failures are retried on the next check while due.

Edit both templates under Messages → Certifications. The placeholders [name], [certification], [expiration], [days_left] and [ministry] describe the minister and record. Settings travel with encrypted backups. Delivery history stays on the site, so review settings before resuming communications after migration.

## Compare before publishing

In the schedule editor, open Publication readiness report & comparison or choose Publish schedule to review before confirming. Ministry leaders see the comparison when reviewing their own draft for publication. Only drafts in the review are compared. Reopening a service captures the roster at that point, including volunteer changes since publication. Completed sign-ins are excluded. Services deleted separately are outside this review.

Expand Changed for previous and proposed rosters side by side. Strikethrough marks departing ministers and bold highlights additions. Time changes show the prior date and hours. Reordering equivalent slots makes no difference. Older drafts may lack opening counts and signup mode history. Expand First publication to see new rosters even when first assignment emails are off. Unchanged lists services with no recorded differences.

Review assignment email details separately. Only eligible upcoming changes trigger those messages. Reviewing or cancelling sends nothing. If the draft changes, review again before publishing.

## Automatic annual dates

In Services, choose Annual and select an annual date rule for each service time. Existing services remain manual until you opt in. For Easter-based celebrations select a calculation year and use the suggested date or enter a parish exception. For a fixed celebration enter its month and day using the first service date. February 29 skips non-leap years. Select the appropriate Thursday or Sunday rule for local transfers.

The schedule wizard projects unsaved years after the first saved year using Gregorian Easter or the fixed date. It inherits hours and staffing from the latest earlier year. Saved dates take priority. Review annual services and turn off conflicting weekly times for that date. Creating the draft saves each included annual date. Changing a rule leaves those saved dates intact. Use Add another year for a one-year exception before creating a schedule.

## Scheduling fairness and workload

In Attendance and workload choose Fairness & workload, set the dates, ministry and minister, then apply filters. Each row compares a minister with members of the same ministry. Filtering to one minister preserves the comparison group. Export with attendance edit permission to PDF, CSV, Excel or text.

For each published service, two filled positions shared among four eligible ministers contribute 0.5 to each person's equal share. Assigned people always count in the pool. Current availability and required certifications determine the other candidates. Open positions count toward opportunities only. A difference of one assignment or more in either direction flags a row for review. The estimate ignores concurrent commitments, rotations and teams. Check those before changing assignments. Drafts are excluded. Sign-ins and fill-ins appear separately from scheduled workload.

## Individual certification follow-up

In Ministries → Edit ministry → Ministers, Last emailed shows when WordPress last accepted an automatic reminder, bulk follow-up or individual follow-up for this minister and ministry. Tracking starts in 1.112.0 and stays on this site. No email recorded may include older deliveries. Acceptance does not confirm inbox delivery. Failed sends do not change the date.

Use Send email or Resend email beside the minister to preview and confirm a single message. It includes all currently outstanding required certificates in that ministry and skips pending submissions. The action is available only with a valid address and an eligible follow-up. Manual sends leave automatic timing unchanged.

## Email ministers about required certifications

Under Ministries → Edit ministry → Ministers, select Preview certification emails. Review the saved ministry’s recipients and expand a name to see their email before confirming. This action ignores roster search filters. Save any changes to the ministry before previewing. The button requires parish-wide editing access to Ministries, Ministers and Messages.

Each active minister with a valid email receives one message covering missing records, missing required expiration dates, expired certificates and certificates expiring within 30 days. Each item has its own upload link. Pending renewals and track-only requirements are excluded. The preview lists skipped ministers without valid addresses. It expires after ten minutes and can be sent once. A fresh preview allows an intentional resend.

Customize Messages → Certifications → Ministry certification follow-up. Keep [certification_list] in the body for the personalized upload links. Manual sending leaves the automatic reminder schedule unchanged.

## Ministry certification roster

Open Ministries → Edit ministry → Ministers. Parish-wide minister editors can see active members and each required certification as of today. Missing, expired and invalid records appear first, followed by expirations within 30 days. Each minister counts once under their most urgent status. A pending renewal does not replace the existing status. Search by name or filter for follow-up. Save requirement changes and reopen the popup to refresh the list.

## Ministry requirements and certifications

1. In Ministries, choose Add ministry or Edit ministry. Use the popup to select captains, attach existing certifications or create a new one. Start with Track only. Use Certification library to change shared names, expiration policies and scheduling rules. Unlinking the last ministry archives a certification and preserves its records.
2. In Ministers, edit a profile and expand Training and certifications. Enter verified dates. Replace the dates to renew or select Remove this record to revoke. Serviam keeps one current date range per person and requirement. Keep documents and background check details outside Serviam.
3. Check Training and certifications on the administrator dashboard for missing records and expirations within 30 days. Change the policy to Required to serve when ready. Every required record must be valid on the service date, including the start and expiration days. Archive a requirement to stop checking it while keeping its records.
4. Review affected drafts and published assignments on the dashboard. Existing names stay on the schedule until you reassign them. Unresolved requirements block publication, new assignments, volunteer coverage and tablet sign-in. Imported schedules can still be reviewed as drafts.

Parish-wide ministry editors manage requirements. Parish-wide minister editors maintain records and see the report. The assignment list also requires parish-wide schedule editing access. Encrypted backups include the requirements and dates.

**Consolidated volunteer invitations** — Open Messages → Sign-ups & substitutes. Choose all ministries or one ministry, with optional inclusive dates. By default the preview includes upcoming published vacancies and substitute requests. Clear the option to open closed vacancies if you want only existing sign-ups. Edit the wording here for this send or save a reusable template under Messages → Consolidated volunteer invitations. Keep [open_positions] once in the body.

Review invitations shows the addresses, personalized emails and services that will open. Nothing opens until confirmation. Each shared address receives one message with separate profile lists. The portal requires sign-in and checks availability again before a claim. Closed vacancies with eligible email recipients open before dispatch. They remain open if delivery fails. Check the delivery log before sending again. Administrator and ministry leader copies follow their own settings. New substitute alerts remain separate.

**Minister self-registration** — In Settings → Registration, select the ministries accepting applications and save. Registration starts closed. Clear all selections to close it again. The public form appears below portal sign-in and can also be embedded on an uncached HTTPS page with [serviam_register]. JavaScript is required. Applicants choose one or more ministries, provide a name and email, optionally provide a phone, and verify a six-digit email code within ten minutes. Verification permits submitting a request only. Requests are rate limited. The communication pause suspends new registrations.

Review pending self-registrations under Ministers or through the dashboard. Only parish-wide minister editors can review them. Compare potential matches carefully, especially when relatives share an address. Select the ministries you approve. Link a matching active profile to preserve its existing contacts, or create a distinct profile. Phone numbers become sign-in contacts only when the reviewer checks that they have verified them. A unique email normally receives a separate welcome email. Shared addresses may need manual family access setup. Declining can include a reason visible to the applicant. Customize verification, administrator notification and decision emails in Messages → Self-registration.

Pending applications and decisions travel with encrypted backups. Registration stays closed after transfer until you choose ministries on the destination site. Use an HTTPS page excluded from caching, and confirm outgoing email works before inviting applicants.

**Schedule version history** — Open a named schedule and select Version history in the editor. Parish-wide schedule editors can compare current staffing with the version before an assignment or service change, then check the confirmation box and restore eligible dates as drafts. The last 25 changes per schedule are recorded from installation of this feature forward. Assignment edits, volunteer sign-ups, substitutions, automatic scheduling, staffing changes and removals are tracked. A restore of an existing schedule creates another version, so it can be undone. History travels with encrypted backups. Dates outside named schedules are excluded.

Past dates and services with attendance are skipped. Reopen affected published services before restoring. Preview lists current conflicts and availability warnings. Restoring does not send email, publish a schedule, re-create substitute requests, or revert changes to master service templates, minister profiles or rotation rules. Check the draft and publication report before publishing. Under Schedule → Removed schedules, eligible deleted schedules can be recovered when their ministries, ministers and services still exist and dates do not overlap other schedules. Previously sent release emails cannot be recalled.

**Schedule acknowledgments** — Home links each minister to pending reviews in My schedule or Family calendar. Expand a schedule to review all of that profile’s upcoming published assignments across months, then select “I have reviewed these assignments.” Authorized household members can review each linked profile separately. Acknowledging means the schedule was reviewed. It does not record attendance, replace substitute requests or change assignments.

The Administrator Dashboard and schedule editor show pending and acknowledged ministers, with the latest acknowledgment time in parish time. Ministry-scoped reports cover only visible roles. Eligible administrators with parish-wide schedule access and Messages editing permission can select Send reminder for an individual who is still pending. Customize Schedule acknowledgment reminder in Messages. No additional messages go out automatically.

Existing published assignments start pending. Each schedule is tracked separately, with dates outside named schedules grouped as Other published services. Changes to the minister’s remaining dates, times, services or roles require another review. Past assignments drop off without resetting the rest. Only upcoming assignments are listed. The latest review is retained in the encrypted scheduler backup.

**Availability campaigns** — In Messages → Availability campaigns, choose a name, ministries, schedule dates, a response deadline and reminder frequency. Previewing saves a draft. Check missing addresses, the roster and sample email before starting. Launch captures the active profiles in the selected ministries. Each profile gets one personal invitation even when eligible for several selected ministries. Relatives sharing an email each get their own request. Up to 40 emails are processed at launch and up to 40 across campaigns per hourly check. The communication pause applies. The delivery log and campaign list show WordPress acceptance or failure. Missing addresses require coordinator follow-up.

On Home, ministers see outstanding requests. In Availability, review blocked dates and preferences, check the campaign box and select Save preferences. Authorized family members can confirm separately for each linked profile. Saving dates alone does not mark a response. Reminders go only to outstanding active participants who still belong to a selected ministry, every 1, 2, 3 or 7 days from the last attempt, or Off. Failed attempts are retried at that interval. The deadline includes the entire parish day. Closing stops requests and preserves saved dates.

Choose Create schedule on the campaign to prefill dates and ministries. The wizard review shows outstanding responses for matching dates and overlapping ministries. Existing availability rules apply to everyone, including nonresponders. Campaigns require parish-wide Messages editing access, and creating a schedule requires schedule editing access. Restores preserve confirmations and close active campaigns. Email attempt logs remain local to the site.

**Open position alerts** — Under Messages → Sign-ups & substitutes, choose separate lead times for ministry leaders and the administrator. Both start off. Choose 1–30 days before the service in parish time. Optionally include unanswered substitute requests. The hourly check includes late vacancies, even when sign-up is closed. It combines due items per address. Active leaders receive only their ministries and the selected administrator receives all ministries, with the WordPress administration address as fallback. These alerts are independent of volunteer reminders, leader activity and message copies. Each position is reported once per address per service, with retries governed by Automatic retries. The communication pause applies. Customize Open position alert in Messages and keep [coverage_list]. Review these site-specific settings after migration.

**Service coverage & notification history** — The Administrator Dashboard lists upcoming published openings and substitute requests, including positions without a recorded alert. It checks current assignments on each dashboard load. Expand the filled or past groups to review previously alerted positions. Serviam records the latest opening and all-clear attempts per recipient and position starting with version 1.94.0. Sent means WordPress accepted the email, with no guarantee of inbox delivery. Times use the site time zone. Only WordPress administrators see email addresses. Records stay on this site until 30 days after service start. Removed, rescheduled or unpublished services may no longer match their records. This view covers leader and administrator coverage alerts, excluding volunteer invitations.

**Automatic retries** — Under Messages → Sign-ups & substitutes → Open position alerts, choose Off or every 1, 2, 4, 6, 12 or 24 hours and a limit of 1–10 automatic retries. The default is three hourly retries for enabled alerts. The first send and manual attempts do not count. The hourly job checks elapsed time since the latest attempt and current eligibility for opening and all-clear emails. When the limit is reached, Serviam tries once to send the configured administrator a combined summary using the Coverage email retries exhausted template. Check the dashboard if that warning fails. Off disables both automatic retries and escalation. Manual retries remain available. Only failures reported to WordPress qualify, so later bounces are excluded.

**Retry all failed notifications** — In Service coverage & notification history, this button appears when eligible coverage emails have failed. The number counts emails after grouping by recipient, with separate summaries for vacancies and all-clears. Confirm to retry the current list. If the list has changed, refresh and review it first. Serviam reports how many messages WordPress accepted, how many failed and how many were skipped if sending paused. This action excludes unrelated delivery log entries.

**Resend or retry** — In Service coverage & notification history, confirm Resend notification or Retry email beside the intended recipient. Only that open position is included. Retry all-clear covers the recipient’s completed ministry or service and clears related pending retries. Actions require parish-wide schedule visibility and message editing permission. Serviam rechecks current recipients, timing, coverage, communication status and the last attempt before sending. A successful retry updates the hourly reminder records.

**Coverage complete** — In Open position alerts, enable “Email previous alert recipients when coverage is complete” before sending opening alerts. This option starts off. The next hourly check emails previously alerted, still authorized leaders when their ministry is covered and the administrator when the whole service is covered. Outstanding substitute requests prevent an all-clear. Drafts, canceled services removed from the schedule and services already started are excluded. A new opening after a successful follow-up can trigger another alert. Customize Coverage complete in Messages and retain [filled_list].

**Automatic volunteer reminders** — In Messages → Sign-ups & substitutes, set the interval when preparing a consolidated invitation. The default is Off. Choose daily, every two or three days, weekly, or every two weeks. An enabled interval replaces individual follow-ups for included openings. Each hourly WordPress cron check combines due openings across invitations into one email per eligible address. Serviam checks current availability and excludes filled positions, expired services and withdrawn requests. A later invitation with a frequency replaces the old interval for overlapping positions. New openings require a new invitation.

Expand an active reminder to see the positions and next check, change the interval or turn it off. Saving restarts the clock from now. Turning it off keeps sign-ups open and restores ordinary follow-up behavior. Edit the Consolidated volunteer reminder template separately. The master communication pause applies. Check Delivery log for failures. Active consolidated reminder schedules are excluded from transfers and restores to prevent unintended campaigns. Review follow-up settings before resuming mail.

**Schedule review and assignment emails** — Choose Check conflicts in a schedule or review the draft when publishing. Checks cover upcoming services. Duplicate assignments, inactive or unqualified ministers and overlapping commitments within the schedule or against published services require correction. Availability, other drafts, vacancies and substitute requests are flagged for review. Multiple ministries at the same service are allowed. First-time assignment emails in the main editor are opt-in. Reopen and edit an existing publication, then republish to send only the changes. Permanent removal of an entire previously published date sends releases on removal. Review the Assigned, Released and Service date or time changed templates under Messages. Paused notifications are skipped.

**Backup alerts** use Administrator notifications or the WordPress administration email. Automatic local failures and cloud failures each send one warning and a recovery email after successful verification. Connection-only alerts resolve on successful authorization. Upload failures require a verified cloud file. Paused or failed recovery messages retry at the next successful verification. Failed or paused email attempts retry on continuing failures. With backups enabled, hourly WordPress cron checks provider authorization between uploads. Actual uploads check write access, space and checksums. If WordPress, cron or mail stops working, these alerts may not arrive.

**Cloud retention** in Settings → Backup & Migration → Automatic backups is optional. Set separate regular and pre-restore limits (0 keeps all, 1–30 keeps the newest intact copies). With automatic backups enabled, WordPress cron checks after uploads and hourly, removing up to five older copies per category per pass. Lowering a limit can remove tracked files at the next check. Google Drive copies go to Trash and Dropbox copies use standard deletion. Only verified uploads recorded from 1.89 onward on this site and connection qualify. Prior connections, earlier versions and manually uploaded files require manual cleanup. Renamed or changed copies are skipped. Review Backup history for results.

**Off-site backups** in Settings → Backup & Migration → Automatic backups require HTTPS and a provider app. Register the displayed redirect URI and connect either Google Drive (enable Drive API, web OAuth client, drive.file, production consent, 5 MB maximum) or Dropbox (App folder, files.content.write, files.content.read, files.metadata.read, 150 MB maximum). Enable automatic backups and run Back up now. Confirm the verified filename in My Drive or Dropbox Apps, download it and preview Import all data with the separately saved password. Cloud storage is independent of local retention. Monitor quota and remove old copies manually. Cron retries the latest failed regular upload until superseded. A lost response can cause duplicates. Disconnect and revoke provider access when retiring a site.

**Automatic backups** are off by default. WordPress administrators can open Settings → Backup & Migration → Automatic backups, choose a daily or Monday run in site time and retain 1–30 copies. WordPress cron checks hourly and may run late on quiet sites. Keep each backup password separately and re-enter it after rotating WordPress salts. Download verified copies off-site. The local database holds these encrypted Serviam transfers and cannot protect against loss of the site. Use Import all data to preview a restore, then review account access and pair tablets again.

**Administrator activity** in Settings lets WordPress administrators search 90 days of recorded administrative actions by date and section. This site-local history begins after installation and stays outside transfers.

**Minister Help Center** is under Help in the full minister portal. Search by keyword or choose a topic, then open a question for step-by-step instructions. Sign-in help is available before login. Use [serviam_help] on a separate parish page for the public guide without member data. This shortcode does not create a page automatically.

**Administrator Notification Center** appears at the top of the Serviam dashboard. Filter by category or urgency and use Refresh alerts to check current records. Published coverage for today and tomorrow is urgent. Other upcoming needs cover the next 14 calendar days including today. One alert groups positions of the same type at a service. Failed messages count attempts over seven calendar days even if later retried. Disabled logins and tracked accounts without a sign-in are separate. WordPress administrators also see backup and scheduled-task checks. This view does not send mail or change records.

**Welcome email campaigns** are available to WordPress administrators in Messages, Portal accounts and the dashboard. Select eligible contacts, save a named campaign and preview each batch of 1, 5, 10 or 25. A test goes to the signed-in WordPress administrator with a placeholder password. Review recipients and confirm each live batch. Accepted means WordPress accepted the message. Check provider logs for delivery. Failed recipients can be retried separately. A changed login or interrupted send needs review. Campaign progress is stored on this site outside transfers. Removing a campaign leaves accounts and delivery logs intact.

**Schedule publication readiness report** is available in the schedule editor and runs again on Publish for the draft dates. Upcoming duplicate assignments, conflicts with published or simultaneously published services, inactive ministers and missing qualifications block publication. Acknowledge each remaining exception category to continue. Family checks cover selected active relatives eligible at the same service or assigned separately that day. Ministry leaders see a limited report that omits family relationships. Rotation checks follow dated turns and restarts. Volunteer-only dates skip rotation and family checks. Missing email is flagged once per assigned minister. Reviewing does not change assignments or send notifications.

**Parish Launch Wizard** opens on the Serviam Administrator Dashboard for WordPress administrators. Review ten steps, open setup pages in separate tabs and recheck. Progress stays on this site and is shared among WordPress administrators. Missing setup can reopen a reviewed step. The wizard can create a portal draft. Publish it in WordPress after review. Checklists never send messages, change the communication switch or publish schedules.

**Pre-restore safety copies** are created locally after confirmation for uploaded files, saved copies and cloud restores, even with scheduled backups off. Serviam stops if it cannot save, read back and decrypt the current scheduler data. In Dashboard → Backup history select the pre-restore safety copy and use the password entered for that restore. The latest three are kept separately from regular backups. These copies follow the same access restrictions as other exports. They do not preserve passwords or tablet pairings and use the same password locally and in the cloud. With automatic backups enabled and a provider connected, Serviam uploads the verified encrypted file as Serviam-Pre-restore-…parish before replacing data. A failed upload or checksum check stops the restore. Review Backup history, correct the issue and preview again. Cloud safety copies follow the separate safety retention limit.

**Restore from cloud storage** is available to WordPress administrators in Dashboard → Backup history. Connect the original Google Drive app and account or Dropbox app folder under Off-site backups. For existing Dropbox apps enable files.metadata.read and files.content.read alongside files.content.write and reconnect. Choose Browse backups, select a .parish file and preview with the original backup password. Serviam downloads and checks the file again at confirmation. Restore replaces scheduler records, disables portal accounts and requires tablet pairing again. No local backup or active backup schedule is required.

**Restore from history** lets WordPress administrators select a retained local copy, choose Preview restore and enter its original password. Review the replacement and access warnings before confirming within ten minutes. A changed roster or expired preview requires a new review. This uses the same account restrictions and tablet reset as a file import. A new local run can rotate out the selected file.

**Backup history** lists 90 days of recorded attempts on the dashboard. Select a retained local copy by number and date to download the encrypted .parish file. Older entries retain their original detail. The history excludes downloads and successful authorization checks.

**Back up now** on the dashboard runs the saved backup configuration, including cloud delivery and local retention. **Test connection** immediately refreshes authorization without uploading a file. It uses the usual failure and recovery notifications.

**Backup status** shows WordPress administrators the last verified local and cloud copies and the most recent provider authorization check in site time. An authorization check older than two hours is marked overdue while monitoring is on. Reconnecting resets the cloud copy history for the new connection.

**Administrator dashboard** opens from Serviam in WordPress or Parish Administration on the parish website. The main WordPress Dashboard also has a Serviam summary widget. Coverage includes the remainder of today and the next 13 dates in the parish timezone, using published services only. Each unfilled position counts separately. Select a service to review its date. Permissions determine the available summaries and actions. Never logged in counts tracked active accounts, including a shared login only once. The seven-day failure count includes failed email and text attempts even if a later retry succeeded.

**WP Mail SMTP Pro or FluentSMTP** — Configure one mail plugin and its default sender in WordPress. Serviam sends through wp_mail() without overriding the sender or storing SMTP credentials. Check Serviam → Settings → Diagnostics, then use Prepare test email and confirm receipt. Test again after changing providers. Review the mail plugin’s own logging and retention settings because authentication messages contain credentials. A pause in Serviam cannot recall messages already queued elsewhere.

**Before importing parish data**, a WordPress administrator can choose **Serviam → Settings → Pause email & texts** on the destination site. Sending starts enabled. The switch stays on this site when importing a Serviam backup. Pausing blocks Serviam emails and SMS, including copies, tests, sign-in codes and password resets. Password sign-in remains available. Messages already handed to a provider cannot be recalled. Check pending coverage outreach, reminders, time zone and recipients before resuming. Scheduled checks may send due messages after resuming. Skipped one-time messages are not automatically replayed. Select recipients in Portal accounts to issue fresh welcome emails.

**Messages → Delivery log** is available to WordPress administrators. Filter the last 30 days by recipient, channel, status and local dates. Accepted reports a successful WordPress or Twilio handoff. Confirm actual delivery with the provider or recipient. Failed group emails offer a single-recipient retry for up to 24 hours when the encrypted draft is available. Retry checks current recipients and regenerates personalized content. Other failures need a fresh action or their usual scheduled retry. The site-local log contains contact addresses and message categories, without message bodies or credentials. The hourly task removes older entries. Serviam scheduler transfers exclude the log and temporary retry drafts.

**Full schedule** in the minister portal shows the published parish schedule to signed-in members. Use **Export PDF** on My schedule, Family calendar or Full schedule. Calendar exports the displayed month. List exports all matching upcoming rows. Filters carry through to each download. Calendar includes prior months. List starts today. Filter by ministry and service. Choose **Only openings and substitute requests I can cover** and Apply filters to hide all other positions and empty services in calendar, list and PDF. For family accounts, matches include any eligible linked profile. Each service lists assignments and open positions. Use Sign up beside a ministry accepting volunteers, or Sign up as for an eligible linked family member. Closed vacancies stay visible without a button. Select Request a substitute beside your name or a linked profile to notify eligible ministers. Withdraw request cancels the search while keeping the assignment. Substitute requested appears beside each minister seeking help. Eligible ministers can choose Cover or Cover as directly on the schedule. The original assignment stays in place until coverage is confirmed. Child accounts show first names only. For a standalone view, place [serviam_parish_schedule] on an uncached HTTPS page. The regular portal includes this view automatically.

Requires PHP 8.0 or later. Tested with WordPress 7.2 and PHP 8.3.

WordPress administrators can open **Serviam → Settings → Diagnostics** in the dashboard or the front-end management area. This read-only screen checks the site clock, scheduled runs, coverage email issues, backup support and portal shortcode registrations. Prepare test email opens the template editor. Choose a test address and send manually, then confirm delivery in that inbox. The last completed check and test results are recorded from this release onward.

1. Activate Serviam in Plugins. Check the parish time zone in Settings → General.
2. Open Serviam in the admin sidebar. Administrators can manage the roster. Review the four starter ministries and add others as needed.
3. In Services, create a template for each shift or Mass. For example, set Sunday Mass from 9 to 10 with one lector and four Eucharistic ministers. Create a separate service for a nursing home visit. Include the location in the service name.
4. Open Ministers and select **+ Add minister**, or click a name to edit. Enter the entire first name (for example, Mary Anne) and last name (for example, Smith-Jones). For older profiles leave both fields blank to keep the original full name. Choose at least one ministry. Save the first member of a family without linking anyone. For each additional member, choose **Link family**, find someone in the family and select their group. Check names and contact details before saving. To split a previously combined family, edit one person, choose **Unlink this minister** and save. Edit each of their relatives and use **Change family** to select that person. Existing schedules stay unchanged. For shared Mass times, open **Families → Manage members**, select **Schedule family members together** and save. Auto-fill tries to place eligible relatives in different positions at the same service. It preserves existing assignments. Members may serve separately if qualifications, available places or conflicts prevent a full match. Expand **Availability and service preferences** to rank services or select unavailable dates on the calendar. Unique email addresses receive a portal invitation after saving an active profile. Inactive ministers are excluded from scheduling and group email. Saving keeps your current directory search. Clear it to see all ministers.
5. In Schedule choose Create schedule. Enter the name and dates, select ministries, choose recurring services and confirm annual dates. Review staffing before creating a draft. Select automatic filling if you want an initial set of assignments.
6. Save individual choices to pin pre-assignments. Auto-fill drafts prioritizes hard-to-fill roles, then fewer assignments across the entire stored schedule, then service preference, then relatives at the same service. Backup is a soft preference. Unavailable excludes the person from automatic scheduling. A different manual arrangement may fill remaining openings. Clear auto-fill preserves pins. Print or publish after review.
7. Publish each schedule independently. Reopen a schedule to edit it. Reopening hides its dates from volunteers until published again. Download PDF and Print apply to the open schedule.
8. For manual or shared-profile access, open **Accounts → Create account**. Set a unique username and choose a sign-in email, configured mobile number or password, then grant access to individual profiles and optional coordinator ministries. Use HTTPS. Old WordPress links are ignored. No WordPress users are created or deleted. Click a username to change permissions, reset its password or disable access. Saving revokes existing sessions. Sessions expire after eight hours. Add [my_ministry_schedule] in a Shortcode block on a page excluded from page and CDN caching. Verify access with a minister account.
9. Use Messages → Write group email for announcements. Test WordPress mail delivery before contacting the parish. Each unique address receives one plain-text message per send. Large groups may exceed hosting time limits. Check mail logs before retrying a partial send.

## Availability and service preferences

In **Availability**, select the correct person and choose **Add repeat**. Administrators can also edit repeating blocks in the minister profile. The calendar underlines recurring dates. Each rule blocks the whole day for that person across all ministries. One-time dates and family sharing stay separate.

- **Every week** blocks the weekdays you select.
- **Every other week** uses the Monday–Sunday week containing the start date. To block alternating weekends, start on the first Saturday away and select Saturday and Sunday.
- **Selected weekdays each month** counts each weekday independently. For example, select Sunday, First and Third. Last means the final occurrence even in a month with five Sundays.
- **Same date range every year** repeats the first inclusive period, including across New Year’s Day. For a single annual date, use the same start and end.

Choose a last date for weekly or monthly patterns, or leave it blank to continue indefinitely. Use **Add exception** to skip a date for one rule. Other rules, individual blocks and service preferences still apply. Review upcoming dates, then save. Resolve conflicts with existing assignments or make exceptions before saving. Removing a repeat and saving keeps separately blocked dates. Each person can have up to 24 rules with 100 exceptions per rule.

In the minister editor or volunteer portal, open **Availability and service preferences** and select **Choose dates**. Tap individual days to block or unblock them. For a vacation, select **Date range** and tap the first and last days. Use the month arrows to cross months. Both endpoints are included. Remove an entire selection with × or change individual days on the calendar. Select **Done**, then save the form. Unavailable dates apply across all ministries.

Set preferences separately under each ministry in the minister popup or volunteer portal. For example, choose Preferred for Saturday Mass under Lector and Unavailable for that same Mass under Eucharistic Minister. Preferred affects ranking. Unavailable prevents an assignment. Seasonal times appear only where staffing matches. Unavailable dates apply across all ministries.

Each ministry has one **Special / yearly services** choice if annual services need that ministry. Existing service preferences supply the initial choices. When old annual choices differ, leave **Keep existing choices** selected to retain them. Selecting a new annual preference applies to all annual services in that ministry, including future ones.

## Families

Open **Families → + Create family**. Enter a household name and check existing ministers. Search by name, email or phone. Selections remain checked as you search. Use **Show selected only** to review the group, then save. You can also save an empty family and add members later.

Choose **Manage members** to rename a family or check and uncheck members in one save. A minister can belong to one family. Moving someone from another household requires confirmation. Families with the same name stay separate. Deleting a family unlinks its members and keeps their profiles, unavailable dates and schedules. For a new minister, use **+ New minister** on a populated family. Select any member’s name to edit their availability.

### Family vacations

**Families** shows saved dates for each member. Choose **Unavailable dates** beside the household. Consecutive dates with the same people checked appear together. Use **Edit dates** and **Apply range** to change a period, uncheck a person to clear only their dates, or choose **Remove** to cancel the period for everyone listed. Use **Add dates** for new dates and select who will be away. **Reset changes** restores the original selections before saving. Choose **Save unavailable dates** to commit the changes.

Alternatively, open one parent’s profile and choose vacation dates. The person being edited is always included. Check the other parent’s name for that range and leave the children unchecked. You can choose different relatives for each range or select all listed relatives. The portal only lists relatives managed by the signed-in account. Changing families clears the selections. An upcoming assignment for anyone selected on those dates prevents the entire save.

Sharing copies dates once. Removing a date later only changes the calendar you edit. Existing unavailable dates for other family members stay in place.

## Volunteer signup for annual services

In the Annual step, include each celebration that needs volunteers and leave **Volunteer signup after publication** selected. Auto-fill and recurring pre-assignments skip these celebrations. Choose **Regular scheduling** to staff them automatically instead. In an existing draft use **Annual staffing** to switch modes. Saved assignments stay in place.

Publish the schedule with openings. Active ministers signed in to a Serviam account can use the **[my_ministry_schedule]** portal to claim eligible upcoming openings by date and ministry. The portal checks availability and conflicts again when saving. An excluded celebration has no openings. The sacristy tablet is for attendance.

## Transfer the entire scheduler

1. On the old site open **Serviam → Settings → Tablet, import & export**. Choose a unique password, enter it twice and click **Export all data**. Keep the encrypted `.parish` file and its password separately. There is no password recovery.
2. Install and activate the plugin on the destination site. Check the WordPress time zone. Recreate any pages containing scheduler shortcodes. Export the destination scheduler first if it contains anything you may need.
3. Under **Import all data**, choose the file, enter its password and click **Preview import**. Review the source, counts and account reset instructions. **Replace scheduler data** replaces the entire destination scheduler. It does not merge records or change the original website.
4. Review the restored schedules, minister links, coordinator access and reminders. Pair tablets using fresh one-time codes. If retiring the old site, disable its reminders to avoid duplicate emails.

### Sign-in activity

In Ministers & accounts → Portal accounts, filter by sign-in or password status. Successful sign-in with a temporary password, personal password or verified code updates the account’s last sign-in. Only saving a new password in the portal records a minister password change. Shared accounts have one activity record. Administrator previews do not count. Older accounts with no recorded activity have unknown history.

Open Welcome emails → Select never logged in to select only eligible invitations without a recorded sign-in. Review and confirm before sending. This excludes restored accounts still awaiting activation, accounts with unknown history and anyone who already signed in, even if they never replaced their temporary password. After a transfer, tracking starts on the destination when restored accounts are invited.

### Send welcome emails after moving sites

Use version 1.66.0 or later for both export and import. The transfer records which logins were enabled on the source. Import never sends invitations or activates accounts automatically. If an older backup lacks this information, verify and enable individual accounts before resending, or make a fresh export.

As a WordPress administrator, open **Ministers & accounts → Portal accounts → Welcome emails**. Review sign-in email addresses, mobile numbers and account permissions. Select restored accounts, review the list and confirm. Keep the page open until all results appear. WordPress acceptance does not guarantee inbox delivery. Failed submissions can be retried. For shared, mismatched or missing contacts, review the account and family access separately.

To replace a temporary password, select the pending login in the welcome list. To replace an established password, open that specific login and choose **Resend welcome email**. Each accepted invitation uses the current New minister welcome template and a fresh password valid for 48 hours. Previous passwords and sessions are invalidated. The minister chooses a personal password at sign-in.

The file includes the minister directory, family connections, availability, service preferences, ministries, service patterns and annual dates, recurring rules, drafts, published schedules, assignments, swap requests, check-ins, attendance history and scheduler settings. It excludes WordPress accounts, passwords, pages, site configuration and tablet credentials. Serviam usernames and permissions transfer disabled. Verify sign-in contacts, reset any passwords and enable each account on the destination.

Both sites need PHP OpenSSL. The destination PHP upload and POST limits must accommodate the backup file. Use only trusted backups and transfer them over HTTPS.

## Exports

Use Settings → Tablet, import & export or Ministers to download the parish directory. Directory exports include active and inactive ministers regardless of the search box. They contain full name, first name, last name, email, phone, family and ministries. The original five-column CSV format is still accepted. Keep downloaded contact information private. To import again, choose CSV, create the matching ministries first and use up to 500 records per file under 2 MB. New records start active. Account links, preferences and unavailable dates are excluded. Existing name and email pairs are skipped.

Ministries, Services and Pre-assignments also export their full lists. Schedule exports use the open schedule. Attendance exports use the applied date, ministry and minister filters and include totals. Select CSV, tab-separated TXT or Excel XLSX (requires PHP Zip). Schedules and attendance also support PDF. For spreadsheet safety, CSV and TXT prefix formula-like values with an apostrophe. Excel workbooks store these values as text.

## Recurring pre-assignments

For a nursing home with a fixed order, choose its service and ministry in **Pre-assignments**, then **Repeat → Minister rotation**. Add two or more ministers in order, set the start date and save. The first scheduled visit on or after that date gets the first minister. One position per visit rotates, wrapping back to the first minister after the last. Create schedules chronologically. Serviam counts matching scheduled dates from the start, including drafts and published visits, excluding volunteer-only services. An absence still counts as a turn. Auto-fill leaves missed turns open for qualified volunteers in the published portal. This works for any ministry once it is added to the service and has at least two qualified ministers. Deleting earlier visits can change the count for future drafts. To restart with a new order, end the old rule and start a new one on the next visit.

Open Serviam → Pre-assignments. Choose a service, ministry and minister. For someone who lectors on first and third Sundays, select the Sunday Mass, Lector, the minister, then Selected weeks of the month. Check First and Third and save. Leave the dates empty to keep the rule active indefinitely. Every other week requires a first service date. Every occurrence follows the service's own pattern.

Rules reserve matching positions when you create a schedule, including when auto-fill is off. The wizard review shows assignments and conflicts. Existing assignments take precedence, then rules in creation order. Unavailable ministers, overlapping services and full roles are skipped. Clearing auto-fill keeps recurring assignments. Unassign or replace a minister in the editor to make a one-date exception.

Click a rule's name to edit it, or pause, resume or remove it from the list. To update an existing draft, choose **Apply pre-assignments** in the schedule editor. Review all active rules and select **Apply changes**. Open positions are used first. The preview names any automatic assignments that would be replaced. Published dates, recorded attendance and pinned choices are protected. Removing a rule leaves earlier assignments in place. Reapplying can fill a position you deliberately left open.

## Managing schedules

Assigning, unassigning and pinning save immediately through AJAX. The editor updates the day, eligible ministers, coverage totals and print view without reloading. If another coordinator changes the roster, reload the editor before retrying.

Open a schedule to see its calendar. Amber dates need coverage and indigo dates are filled. Choose a date or use Next opening. Select a draft position, then search the Ministers panel and select a name to confirm. Assignment counts in this panel apply to the open schedule. Uncheck Eligible only to see other active ministers in the schedule’s ministries. Only eligible choices can be assigned. Use Pin assignment to keep an automatic selection or Unassign to clear it. On smaller screens the calendar scrolls horizontally. Editing assignments requires JavaScript. Print and Download PDF include the full schedule.

Create separate schedules for Mass ministries, the Sharing Shed and nursing home visits, even over the same dates. Service templates determine which positions exist. Different ministries at the same service can be split across schedules. A ministry at one service on one date cannot belong to two schedules. Auto-fill checks assignments across schedules for conflicts.

Use Reuse settings to start a fresh period with the same ministry and service selections. Enter the new dates and check the selections, especially one-time services. Assignments are not copied.

Existing dates outside schedules keeps earlier services accessible by date. Matching draft positions move into a new schedule with their assignments during creation. Published positions stay in place. To change an entire draft's configuration, use Change schedule settings → Ungroup draft. Its existing positions and assignments remain available. Removing an individual draft date discards that date’s assignments.

## Recurring services

Choose a pattern in Services. Existing weekly services continue to repeat weekly. Pattern changes apply to newly generated dates.

- **Weekly** repeats on the chosen weekday.
- **Every other week** repeats every 14 days starting with the first service date. The cycle continues across schedule periods.
- **Monthly · selected weekdays** uses the weekday and one or more occurrences. For example, select Sunday and First and Third, or Saturday and Second and Fourth. Choose only Last for the final occurrence, even in a five-weekend month. Saturdays can follow the Sunday of that weekend so paired services stay together across month boundaries.
- **Monthly · calendar date** uses a day number or Last day. Months missing a numbered date are skipped.

The Recurring step shows matching dates and position counts for the selected ministries and period. Review the generated dates before saving.

## Seasonal and special services

In Services set the regular weekly hours and staffing counts. Open Seasonal hours to select months with different hours or staffing. Leave a seasonal position blank to inherit the regular number, or enter zero to omit it. For an existing template edit its seasonal hours instead of creating a duplicate. Changes apply when generating new dates. Review and remove old draft dates before regenerating if needed.

Choose **Annual** for Ash Wednesday, Holy Thursday, Good Friday or the Easter Vigil. Enter the date, time and staffing. To reuse the same service, open it in Services and choose **Add another year**. Enter the next celebration’s date manually and save. Each year has its own draft, hours and staffing. The wizard shows only dates entered for the selected period and matching ministries. Create separate services for multiple celebrations in the same year.

In **Confirm annual services**, select the individual celebrations you want. Regular services stay on by default. Switch them off to skip all recurring times on that date, or check individual times to skip. For example, select the 8:30 pm Vigil and skip the regular 4 pm Saturday Mass. Other Saturdays remain unchanged. Leave the Recurring step empty for an annual-only schedule.

Check the included and skipped times before saving. Open a saved schedule and expand **Annual services · choices at creation** to review the original decisions. These choices do not change templates, previously created services outside this schedule or other schedules. When reusing settings, confirm annual dates again.

Choose a saved date to correct it within that year. Reopen published dates first. Moving a draft keeps assignments and checks availability and schedule boundaries. Dates with recorded attendance stay fixed. The service name and volunteer preferences are shared across years.

## Sacristy sign-in

In Serviam → Schedule, choose **Try sign-in demo**. Select a sample service and tap a name to confirm. Reload to reset the sample data. No attendance is stored in demo mode.

Open /checkin/ on your parish website. The public schedule shows abbreviated names and open positions for today without a login. Exclude this path from all page and CDN caches.

Under Serviam → Settings → Sacristy tablet, choose Generate pairing code. Open /checkin/ on the parish tablet, select Pair this tablet and enter the eight-digit code. Each code expires in ten minutes and is valid once. Pair each device separately. The device stays enabled for one year unless cookies are cleared or tablet access is reset. Old private URLs no longer enable attendance changes. Pair tablets again after upgrading to 1.32.0.

Tap a service and confirm your name, or choose Fill in for an absent minister or open position. Type part of your first or last name, tap a matching name and confirm. Only eligible ministers are returned. This records attendance and closes outstanding coverage requests. Anyone at the tablet can confirm a listed name. There is no individual identity verification. Administrators can review timestamps and original assignments in Schedule. Undo sign-in restores the original assignment if still eligible, or reopens a previously vacant position.

## Attendance report

Under Serviam → Attendance choose an inclusive date range, ministry and individual minister, then apply filters. Export attendance includes the applied filters, totals and details. The report covers published services. When a minister is selected, both names remain visible for substitutions but only the selected person's activity counts toward totals. Scheduled reflects the assignment after advance swaps or coverage arrangements, before any tablet fill-in. Served reflects recorded check-ins, including fill-ins. A volunteer filling a vacant position counts as a fill-in without a no-show.

A minister may serve once in each qualified ministry at a single service. Sign in separately for each ministry. Serving as a lector and Eucharistic Minister at the same Mass counts as two positions served. Overlapping separate services remain blocked.

After the service ends in the WordPress time zone, a scheduled minister without a check-in in any role at that service is marked as a no-show, even if someone filled in. This is inferred from the sign-in records. Verify missing check-ins, especially for dates when the tablet was not used.

## Volunteer portal and communication

Use Settings → Tablet, import & export to import a UTF-8 CSV. Enable reminders under Settings. Assign coordinator ministries in Accounts. Coordinators use the portal to assign eligible volunteers to upcoming draft positions for their ministry. Only parish administrators publish shared schedules. Leaders with schedule access can publish dedicated ministry schedules. The hourly WP-Cron task checks for published assignments starting within 24 hours. It depends on site traffic or an external cron runner and WordPress mail delivery.

On the portal, volunteers can change availability and preferences. Existing assignments must be covered or reassigned before blocking those times. Requesting a substitute lists the assignment for eligible volunteers. A volunteer can accept coverage directly, or two people requesting coverage can offer and accept a swap. Each slot has one outgoing swap offer. Withdraw a request to cancel an offer. Completed changes trigger email notifications.

Download the personal .ics file for Apple Calendar or Google Calendar, or use the Google Calendar link beside an assignment. Calendar exports are snapshots. Recheck after schedule changes.

In Schedule choose the dates, click View dates, then Download PDF. The PDF includes drafts, published services and open positions. For names outside Western European fonts use Print and Save as PDF.

The roster is stored in a non-autoloaded WordPress database option named parish_roster_v1. Protect database backups as private contact information. Deactivation and deletion retain the roster. Back up before making bulk changes. This version is intended for a single parish.


### Choosing relatives for the same Mass

Open Families → Manage members → Schedule family members together. Everyone includes future members automatically. Choose members lets you select two or more people. For example, select both parents and leave the children unchecked. Assign the children their own service preferences in Ministers. Unchecked members may still serve at the same Mass. A family has one group. Auto-fill applies this preference to open draft positions.

### Two-way scheduling by text

In **Settings → Twilio**, configure a dedicated SMS number or Messaging Service. Check that the approved messaging program covers the scheduling messages. Set Twilio's incoming message webhook to HTTP POST using the exact public HTTPS address shown under **Two-way text messaging**. Keep the default Twilio Auth Token signature and exclude this endpoint from caching and login challenges. A reverse proxy must report HTTPS to WordPress. Do not overwrite an Adoration Scheduler webhook. Enable scheduling by text and save. The switch is site-specific and starts off.

Each active minister needs a unique profile phone matching an active personal account's sign-in mobile. Family delegation does not extend to texts. In Account → Notification preferences, choose Text or Email and text for the relevant categories. Reminders or changes allow assignment management. Volunteer openings and substitute requests each control which opportunities are listed.

Text **SCHEDULE** for assignments or **OPEN** for eligible positions. Lists show three at a time. Follow the paging instruction for more. Use **CONFIRM** for one assignment, **SUB** to seek coverage, **KEEP** to withdraw a pending request, or **YES** to accept an opening or substitute request. Include the six-digit position code, never a sign-in code. Position codes are scoped to one mobile number and expire after 24 hours. Check the portal if a reply fails or does not arrive.

Safe Mode and the communication pause suspend scheduling replies. Twilio manages carrier opt-out and help keywords. Messages → Delivery log → Inbound shows the sender and command category without recording incoming text content. Received indicates receipt, not assignment success. Duplicate message identifiers are suppressed for 90 days. Test with consenting accounts before rollout.

### Sign-in codes and Twilio

Automatic accounts use unique profile contacts. Use Accounts to review shared contacts and manually managed credentials. Confirm that the account holder controls each destination. On the uncached HTTPS page containing [my_ministry_schedule], enter a registered email or phone and request a code. Enter it in the same browser within ten minutes. Five failed guesses invalidate a code. Allow one minute between requests. Email uses wp_mail and the site's configured delivery service.

Serviam accepts ten-digit North American numbers, with an optional leading 1, or international numbers with an explicit + country code. It stores digits prefixed by +, for example +12125550123. Older incomplete numbers are preserved for correction. Phone format validation does not verify ownership or SMS capability.

Open **Settings → Twilio**. Save the Account SID, Auth Token and either your Twilio phone number or Messaging Service SID. Leave the token blank on subsequent edits to keep it. The encrypted token uses the WordPress authentication salt. Enter it again after changing that salt. Use **Send test text** with your own mobile number. Twilio acceptance confirms the request. Check your phone for delivery. Alternatively, server environment variables or constants in wp-config.php override the administrator form as a complete set. Use your own Twilio values. Keep secrets out of the plugin, shared files and chat.

- SERVIAM_TWILIO_ACCOUNT_SID — Account SID beginning with AC
- SERVIAM_TWILIO_AUTH_TOKEN — private Auth Token for that account
- SERVIAM_TWILIO_FROM — SMS-capable Twilio number with country code, or use SERVIAM_TWILIO_MESSAGING_SERVICE_SID beginning with MG instead

Check Accounts for configuration status. Test with an approved recipient before inviting ministers. Status indicates configuration only. Check Twilio delivery logs if a message does not arrive. SMS charges may apply. Twilio credentials are excluded from Serviam backups.

### Assignment reminders

In Settings, enable assignment reminders and save. Choose up to three different lead times from 1 to 30 calendar days before a published assignment. For example, select 7 days before with Email only, then 1 day before with Use minister preference. Leave times blank for the service start time, or enter a parish-local time. Existing schedules default to one day before. The first hourly WordPress cron check after the chosen time triggers delivery, subject to site traffic. Missed advance notices expire at midnight. A missed day-before reminder can still go out before the service. Email is the default. To allow optional SMS, configure Twilio, enable text reminders in Settings and check the opt-in box on the profile of each minister who requested texts. Changing a mobile number clears the checkbox. Sign-in codes and assignment reminders use separate contact permissions.

Each assignment receives at most one successful reminder per chosen lead time. Email-only notices skip ministers without email. When SMS is unavailable or rejected, Serviam tries the minister’s email address if available. A delivery failure after Twilio accepts a message does not trigger an email. Ministers without an eligible contact method cannot receive reminders. Publication itself sends no immediate message.

The minister directory and assignment picker sort by last name, then first name. For older profiles with one combined name, Serviam uses the last word or the text before a comma. Edit those profiles to enter compound surnames in the Last name field.
### Parish branding

Under Settings, save an optional parish name and a square logo from the WordPress Media Library. The tablet and portal show the Serviam emblem when no logo is set. The parish name also appears in the admin header and assignment reminders. After moving to a different website, choose a logo from that site’s Media Library.

### Messages

Open Messages to edit the plain-text wording of all email and SMS sent by Serviam. Select a message and channel, place the cursor in the subject or body, and insert a field. The preview uses fictional service and minister details. Send a test uses the current draft and a single address or phone number. Twilio charges may apply. Save template changes future messages only. Restore default wording fills the editor and needs a save to take effect.

Each reminder lead time has its own email and text. Set days, delivery options and Twilio credentials in Settings. Wording follows the number of days before service. Removing a day hides its templates until that interval is selected again. A text failure uses that day's email template if email is available. Portal assignment and release notices are for published changes through the volunteer portal. Saving a template does not change when a message is triggered.

Choose a field in the editor to insert it at the cursor. Each message shows the fields it supports. For example, greet a minister with [first_name], list their qualified ministries with [ministries], or include [next_assignment] and [upcoming_assignments] for their published schedule. Service messages can include [leaders], [weekday] and [end_time]. Existing brace-style fields convert automatically when opened and use square brackets when saved.

Keep [code] in sign-in message bodies. Login tests use a fictional code. The Settings connection test uses the Twilio test template. Group email has a reusable starting template. Write group email copies that wording into a separate editor where you can change it for one send and choose a ministry or all active ministers. Shared addresses receive a single message. Templates are included in encrypted scheduler backups.

### Directory and service defaults

The Ministers list shows preferred service names by default, with ministry labels for people serving in multiple ministries. In Settings → Service defaults, choose Service name, times and recurrence to include seasonal variations. Open a ministry in Ministries to select its leaders. Leaders appear in both directories. This designation does not grant account permissions. Grant draft access separately through Accounts.

Link family shows the household name. The generated title uses the most common last name followed by Family. Explicit names distinguish households that share a surname. North American numbers display as +1 (212) 555-0123 and remain normalized for Twilio and export.

Settings now includes tablet setup, backups, imports and exports. Under Service defaults, special / yearly services start as unavailable for automatic scheduling. Individual preferences override this default. Change the preference to Parish default to follow the parish setting. A qualified minister may volunteer for a published annual signup even with automatic scheduling turned off. Blocked dates and assignment conflicts still apply.
### Clean tablet address

Serviam handles /checkin/ directly, without creating a WordPress page. Reserve that path for the tablet. On a new site, use WordPress pretty permalinks or configure the web server to pass this path to index.php. With plain permalinks on Apache, the following rule may be placed before the WordPress section of the site .htaccess file in the WordPress directory.

    RewriteEngine On
    RewriteRule ^checkin/?$ index.php [L]
### Sign-ups and substitutes

Reopening a schedule pauses coverage emails while keeping requests, offers and invitations for unchanged positions. To correct a checked-in position, use Undo sign-in before changing the assignment.

Imported substitute requests wait for review. After publishing, go to **Messages → Sign-ups & substitutes**, locate the request and choose **Email eligible substitutes**. Confirm the recipient count to begin outreach. Import and publication alone do not email these substitutes.

Check this screen for failed coverage emails and openings without eligible email addresses. On hourly checks Serviam retries rejected messages for still-eligible addresses and rechecks openings that had no recipients. WordPress acceptance does not confirm inbox delivery.

Open Messages → Sign-ups & substitutes. Choose Prepare invitation beside a published service and ministry, review recipients, and adjust the wording. Open sign-ups & send invitation opens that ministry's vacant positions in the volunteer portal and emails eligible ministers. If there are multiple openings for the same ministry, recipients receive one invitation. Closing a campaign leaves existing assignments and the schedule's annual signup setting intact. Reopening a schedule as a draft clears campaigns.

When a minister requests a substitute through the portal, Serviam saves the request and immediately emails other eligible ministers in that ministry. The requester remains assigned until covered. Recipients are active, qualified ministers with email addresses who can serve at that time. Each address receives a separate email. Shared addresses are deduplicated and the requester's address is excluded. Recipients need an enabled Serviam account linked to their profile to respond. The portal rechecks eligibility before saving.

Publishing a new rotation opening automatically emails available, qualified ministers once per email address for that position. Re-publishing an unchanged opening does not repeat the invitation. Customize **Rotation opening** and **Rotation reminder** in Messages. In these two templates [portal] links to the recipient's position for confirmation. Sign-up closes the opening without changing future turns.

Customize invitation, request and follow-up templates in Messages. Include [portal] or [open_positions] in the body. This opens the site's built-in volunteer portal at /?serviam_portal=1. Exclude this URL from page caches. An email link alone never assigns a volunteer.

The hourly WordPress cron task checks new substitute requests and explicit invitation campaigns independently of personal assignment reminders. One follow-up is scheduled within the selected lead time (default 24 hours), after at least one hour has passed since the invitation or request. Choose Off to disable follow-ups. An uncovered position may be too close to the service to get another email. Withdrawn, covered, closed, past and unpublished openings are skipped. Confirm the parish timezone in WordPress Settings → General and verify mail delivery before launch.
### Personalized volunteer lists

In Messages → Write group email, insert All available positions or type [open_positions] into the email body. You can also use it in invitations, substitute requests, assignment notices and email reminders. The preview and test emails show fictional examples.

Serviam checks each recipient's active ministries, service preferences, blocked dates and scheduling conflicts. The list includes published volunteer sign-ups and open substitute requests across all eligible ministries, even if you filtered the recipients by one ministry. To make a regular vacancy available, use Messages → Sign-ups & substitutes. Equivalent openings are grouped with a count. Shared group email addresses receive one message with separate lists for each selected profile.

Each Volunteer now link opens the selected position in the portal. Sign in to the linked Serviam account and confirm. Links do not grant access or change assignments on their own. When all openings have been filled or withdrawn, the portal explains that the position is unavailable. Emails using this token are sent as HTML with the entered text escaped. Other emails stay plain text.

## Email Template Designer

WordPress administrators can open **Messages → Email Template Designer** to customize the appearance of Serviam emails. Choose a starter design, adjust the logo, banner, colors and typography, then preview different messages at desktop and mobile widths. The preview uses sample information. Sending a test uses the current unsaved design and goes only to the signed-in administrator. Safe Mode and communication pauses still apply.

The design is off by default. You can save it while it is off. Before enabling it, check whether another plugin already wraps outgoing messages to avoid applying two layouts. To return to the original formatting, switch the design off and save. The design is stored separately from parish data and is not included in Serviam roster backups.

## Placeholder menu and administrator notifications

In Messages, click in the subject or body and open **Insert placeholder**. Browse categories or search for a label or field name. Enter inserts the first match and Escape returns to the editor. Only fields supported by that message appear.

In **Messages → Administrator notifications**, choose one recipient under **Deliver to**. WordPress administrators can select **Custom email address**, enter one trusted mailbox or distribution list and save. No account is needed for that address. Everyone on the list can receive private notices, including previous and new minister contact details. Selecting a WordPress administrator and saving clears the custom address. The recipient setting stays on this site and is excluded from scheduler transfers.

Substitute alerts start on and cover requests, withdrawals, replacements, swaps and tablet corrections. If no valid recipient is selected, substitute and contact change alerts go to the WordPress administration email. General activity and outgoing message copies start off. Activity notices include volunteer sign-ups, coordinator edits and changes to availability or preferences. Copies send one separate email per accepted outgoing message, including texts and tests. Sign-in notices omit codes. Large campaigns can generate many copies containing personal information.

## Ministry leader notifications

Assign leaders in Ministries, then open Messages → Ministry leader notifications. For each active leader with an email address, choose Message copies, Schedule activity, or both for the relevant ministry and save. Both start off. These choices are cleared on scheduler transfer.

Message copies include ministry-specific announcements, reminders, invitations and assignment updates. Personalized ministry, assignment and opening lists are filtered to that ministry. Free text is copied as written. Parish-wide announcements, sign-in codes and tests are excluded. A leader already receiving the original email does not get a second copy of that message. Group emails can produce many copies.

Schedule activity covers assignment edits, publication, portal sign-ups, substitute requests and swaps. Availability changes are reported by name without listing personal dates. Removing a leader or deactivating the minister stops delivery.

## Ministry leader portal

**Manage ministers** is an independent account permission for each ministry. In the portal, expand Manage ministers and type at least two letters to find an active parish minister by name. Choose the correct profile number and add the person. Confirm removal from the selected ministry only after reassigning any upcoming positions there. Removing the last membership keeps the parish profile active. Membership changes preserve service history, preferences, other ministries and leader permissions. Recurring rules stay in place and eligibility checks skip former members. Use Request a new minister for new profiles. Ask the parish office to revise recurring rules.

1. In Ministries, designate the leader for the ministry. Assign that ministry to the relevant services and qualify the ministers who can serve.
2. In Accounts, open the personal Serviam account. Verify its sign-in contact and link only that leader’s profile. Leave optional coordinator access blank for ministry-only access. Under Ministry leader access select Manage schedules, Email ministers, or both for the desired ministry. Save to revoke previous sessions.
3. Sign in through the normal volunteer portal. No WordPress account is required. Personal volunteering remains separate. Leader notifications in Messages are independent of management access.

Leaders can create date-range drafts from existing services, apply recurring rules automatically, optionally auto-fill, edit upcoming positions and publish upcoming drafts dedicated to their ministry. Annual dates use volunteer sign-up. Leaders can edit their own ministry's positions on shared schedules. Publishing those schedules and managing services, recurring rules and the directory remain administrator functions. Changing a published assignment notifies affected ministers. Opening a published rotation turn can send volunteer invitations.

Group mail goes separately to each unique active ministry email. Personalized lists are scoped to the selected ministry. Existing administrator and ministry copy settings apply. Removing leadership removes management access. Leader permissions must be granted again after a backup transfer.

## New minister approval

Leaders with Manage ministers can search for an existing active minister first. To propose a new person, choose Request a new minister, enter first and last names and optionally email and phone, then submit. The request remains pending and cannot be scheduled. Exact repeat requests for the same ministry are suppressed.

The administrator selected under Messages receives a review link. If no eligible administrator is selected, Serviam uses the WordPress administration email. Pending requests appear at the top of Ministers and are included in encrypted backups. Compare name, email and phone matches across active and inactive profiles and other pending requests. Shared contact details alone do not establish identity. Use an active match to add only the requested membership, confirm a distinct person to create a new active minister, or decline. Approval creates no login and grants no leadership permissions.

## Minister request decisions

After an administrator saves a decision, Serviam emails the requesting leader at their minister profile address. Both a new profile and a link to an existing one count as approval. When denying a request, enter an optional explanation for the leader. The reason appears in the email and in the requesting leader’s portal history. Other ministry leaders do not get copies through ministry notifications. Site administrator email copy settings still apply.

In the portal, expand **My minister requests** under a ministry with Manage ministers access. Filter by Pending, Approved or Denied. Each leader sees only their own submissions for that ministry, newest first. Completed entries show the review date and approval method or denial reason. Decisions are saved even when email fails and are included in encrypted backups. Requests pending at upgrade are visible. Decisions completed before 1.44.0 were not retained.

Edit both messages under Messages → Minister requests. Use [requested_name] for the proposed minister and [first_name] for the leader. [approval_detail] explains which approval path was used. Keep [denial_reason] in the denial message body. If the requester is no longer an active leader or lacks a valid email address, the review page warns you. A failed email does not reverse a saved decision.

## Account setup and modular portal

Creating an active profile directly, approving a new profile, or importing new ministers provisions a personal Serviam account when there is a usable contact. Unique email addresses receive the editable Messages → New minister welcome email after the roster is saved. The temporary password expires after 48 hours and only allows the minister to choose a personal password. It is excluded from administrator copies and scheduler backups. A sign-in code can also be used to access Change password. Email or phone works with a password, and one-time codes are sent by email or configured Twilio SMS. Use HTTPS and exclude portal pages from caching.

Existing ministers are not emailed at upgrade. Use Accounts → Set up missing accounts to invite eligible profiles. Verify contact ownership before creating a profile or importing a CSV. Shared contacts are excluded from automatic sign-in. An account with only a unique mobile needs Twilio or an administrator-set password. Add contact information before creating access for a profile with neither contact. Saving an account manually transfers management of its sign-in contacts to the administrator. Review these separately in Accounts if profile details change.

Signed-in WordPress administrators without a separate Serviam session automatically see a read-only preview. Choose View as to inspect another minister’s view. Minister actions require that person's Serviam session.

Use [my_ministry_schedule] on an uncached page to keep the parish theme and navigation around the portal. Portal links use the first published, password-free page containing the shortcode, ordered by page ID. The original /?serviam_portal=1 link remains available. Each section has a separate URL. Home shows the next three assignments for linked profiles, eligible openings and substitute requests. All available sections appear in the portal navigation. Authorized administrators enter Parish Administration from the button beside the parish logo. Choose a section to update the portal without refreshing the parish website. My schedule opens to the first upcoming assignment month. Select a date with assignments to see the details, or choose List for every upcoming assignment. Choose Today to return to the current month. Use Account to sign out or change a password.

Accounts managing multiple profiles open to Family calendar. Everyone shows all authorized profiles together. Select a name to filter assignments. Each person has a matching color in the calendar, the filter and the assignment details. On phones, colored dots indicate who serves each day. Tap the count to see names and service times. To include another adult, grant access to their profile in Families.

### Parish administration on the website

To delegate access, sign in as a WordPress administrator and go to **Parish administration → Accounts**. Choose a username or create an account. In **Serviam administrator**, choose **No access**, **View only** or **Edit** for each section and save. Existing grants retain Edit. View only includes reading and available filters. Exports require Edit. Schedule viewers can see draft and published assignments, including openings. These settings control parish administration. Review separate ministry leader and coordinator permissions if someone should also stop managing a specific ministry.

For an administrator who serves, open their existing personal Serviam login and select their name under **Manage these minister profiles**. Use an individual login with a private contact. Leave the profile empty for office staff who do not serve. Shared household logins cannot become administrators.

**Ministers & accounts** brings the minister directory and portal logins together. Choose **Sign-in & permissions** beside a name to edit that login. The Portal accounts list includes standalone logins. Access to each section still depends on your permissions.

Open a minister and expand **Family access** to select who can manage whom. Check both directions for mutual access. You need editing rights for Ministers and Families. Save a new family link and reopen the minister first. Parent access to children is automatic. Use the family settings link to manage parent and child roles or a shared email.

Under **Ministries**, select multiple **Captains & managers** and save. Set each captain’s permissions separately through their personal login. Notification choices are under Messages.

**Access by ministry** is available to WordPress administrators under Permissions. Set Schedule to **By ministry**, choose **Edit** for Sharing Shed, **View only** for each Mass ministry and **No access** elsewhere. Set Ministers, Attendance and Messages to **By ministry** independently to limit membership changes, attendance reports and emails to Sharing Shed. New ministries default to No access. Existing accounts keep their previous permissions until changed.

The administrator opens **Parish administration → Schedule** to see permitted assignments and filter dates. Select **Edit** beside a ministry to change upcoming assignments, including that ministry’s slots in shared services. The editor can also create and publish schedules dedicated to that ministry. A parish-wide editor handles shared publication, exports and bulk changes. By ministry overrides older leader and coordinator scheduling grants while selected. It leaves other sections, personal volunteering and communication permissions unchanged.

To see your own assignments while signed in as a WordPress administrator, open **Accounts → My minister profile**, choose your active minister record and click **Save my profile link**. Choose **Open my schedule** to manage your assignments. **Preview another minister** remains read-only. Choose **No link** and save to disconnect. Each WordPress administrator sets their own link. These links are excluded from transferred backups.

Serviam administrators use the regular portal sign-in with a password or a code. They can open **Parish administration** from the portal. An account without a minister profile goes straight to administration on sign-in. These permissions cover the whole parish within each selected section. For a single ministry, use ministry leader access instead.

Accounts permits managing ordinary logins. Families permits managing household access. Messages permits parish-wide communication. Settings includes reminders, service defaults and tablet pairing. Minister imports also require Ministers. Only WordPress administrators can grant or change Serviam administrator privileges, edit administrator accounts, access full backups and restores, or configure branding or Twilio. Backup restores discard administrator grants.

To revoke access, choose No access for the relevant sections and save. If an administration-only account has no remaining duties, also uncheck Enable portal access. Saving invalidates existing sign-ins.

WordPress administrators can use **WordPress administrator sign-in** below the portal login forms. WordPress signs you in and returns you to **Parish administration**. Already signed-in WordPress administrators with manage_options can select that tab directly. Use an uncached HTTPS page. Minister and ministry leader accounts retain their existing permissions. The minister preview remains read-only.

All ten Serviam sections share the same records and actions as the dashboard. Use Ministers and Families for profiles and households, Accounts for access, and Ministries and Services for qualifications and service times. Open **Messages → Write group email** to choose all ministries or a single ministry, review the sample and confirm sending. Settings includes reminders, branding, Twilio, tablet pairing, imports, exports and backups.

In Schedule, choose a date range to see assignments across ministries, including drafts and open slots. Select a service to open its schedule, or use the schedule list to create, edit, auto-fill, export, publish and reopen schedules. Publishing can send notices. Pre-assignments and Attendance are separate sections.

### Subscribe to a family schedule

Sign in as a minister, expand **Subscribe to calendar** and create a private link. Use **Subscribe in Apple Calendar**, or copy the link and use **Other calendars → + → From URL** in Google Calendar on a computer. Subscribe once. Downloading an .ics file gives a one-time snapshot.

Choose **Everyone** for the combined schedule or expand each person's name to create an independent subscription. To use different colors, subscribe once per person and set each calendar's color in your app. Hide or remove the combined calendar to avoid seeing duplicates. Each link can be revoked separately.

The feed lists published assignments from today onward for the selected profile or everyone the account manages, including automatic child access. Each event includes the person's name. The external calendar controls refresh timing and colors. The URL works without signing in, so keep it private. Use **Revoke subscription link** if it is shared accidentally. Remove saved calendars from devices separately. Account resets, access changes that reset the account session, and backup restores can require a new subscription.

Use a public HTTPS site and exclude requests containing the serviam_calendar parameter from page caches, analytics and URL logs. Local .test domains are unsuitable for external sync. Administrator previews never display subscription links.

For custom WordPress pages, use [serviam_login], [serviam_assignments], [serviam_availability], [serviam_openings], [serviam_substitutes] and [serviam_leader]. Each protected section prompts guests to sign in. Include [serviam_login] for sign-out and password settings.

UIkit 3.25.33 is bundled locally under the MIT license (uikit-license.txt). Serviam checks WordPress theme support and enqueued UIkit handles and URLs, including dependencies. For a theme that embeds UIkit under unrelated bundle names, declare add_theme_support('uikit') or use add_filter('serviam_theme_has_uikit', '__return_true') so Serviam skips its fallback assets.

## Family portal access

Open Families → Portal access beside the correct household. Family membership alone grants no access. To enable a shared mailbox, enter the same email on at least two active profiles in that household. Verify everyone who can read that mailbox. Select all profiles they may manage (including both parents and any children), then choose Enable shared login. An address associated with another household or already reserved by another account requires review. The family requests an email sign-in code on the portal and can then set a password. The shared sign-in does not grant leader or coordinator permissions.

Under Parents and children, designate each verified parent or guardian and each child, then save family roles. Each parent can immediately manage every active child in that household through their personal login. A shared login qualifies when all registered mailbox holders have the parent role. No child login or approval is required. Removing a role ends automatic access on the next request. Review any separate manual grants too. Set roles again after restoring a backup.

Under Personal logins, choose additional relatives for each active single-profile account. Permissions work in one direction. To give everyone reciprocal access, select the other relatives under each personal login. Children can be managed even without their own email. A shared login cannot distinguish people using the same inbox. Use separate personal contacts for different access levels. Existing manually linked multi-profile accounts remain managed in Accounts.

The portal shows all approved members and lets the user select one profile. Each profile retains independent assignments, availability, preferences and volunteer actions. Clearing shared selections removes the shared login. Changes sign the affected account out. Moving or deactivating a member removes their family access. Changing the group of people sharing the email requires fresh approval. Family portal permissions and shared logins need to be set up again after restoring a backup.

## Ministry roster and contact

Open **Ministry roster** in the portal or place `[serviam_roster]` on an uncached page. Each login sees its own active ministries. Delegated schedule access does not grant an additional identity for messaging. Choose a ministry to see active names and captains. **Available for** filters by upcoming published sign-ups or substitute requests, using the scheduling eligibility checks. Always confirm directly.

**Contact** sends a plain-text email through WordPress with a **Reply in Serviam** link. Both parties need an email on their minister profiles. Child profiles cannot send or receive direct notes. Recipients need portal access to reply. Shared inboxes may have multiple readers. Serviam does not store conversations or send administrator copies of these personal notes. Parish mail providers or logging plugins may retain mail. Send up to ten notes per hour and three to the same recipient.

Use **Forgot your password?** on the sign-in screen to request a six-digit verification code at the registered email or configured mobile number. Enter the code within ten minutes to choose a new password. Signed-in ministers can use **Account → Change password**.
## Scheduling teams

1. In Services, set enough positions for the ministry. A three-person counter team needs three counter positions at that service.
2. In Pre-assignments, select the ministry and then a matching service. Under **Schedule by** choose **Team**. Name the team and select at least two qualified members.
3. Choose every occurrence, selected weeks of the month or every other week. For example, schedule Counter Team A on the first and third Sundays and Team B on the second and fourth. Decide separately who covers a fifth Sunday. For a continuous two-week cycle, use every other week and stagger the start dates by seven days.
4. Save and review the next schedule. For a draft, use **Apply pre-assignments**. Team changes do not rewrite existing pins or published schedules.

For fixed team schedules, each named team is saved with its service, ministry and recurrence. During its date range, members are excluded from separate auto-fill and individual rules for that service and ministry, including off weeks. When a member is unavailable or positions are insufficient, review the skipped team. Existing manual assignments are preserved. Other eligible ministers can still fill openings. Manual edits, volunteer sign-ups and substitutions remain individual.
## Team rotations

In Pre-assignments select **Ministry → Service → Schedule by Team → Repeat Team rotation**. Name each team and check its members. Add more teams or use Move up and Move down to set the order. Teams are defined inside this rotation. Avoid creating separate fixed assignments for the same turns.

Set the start date and save. The first team takes the first scheduled occurrence on or after that date. Each matching date advances one turn, including fifth weekends. Create schedules in date order. After the last team the cycle repeats. An unavailable member leaves a volunteer opening after publication while available teammates stay assigned. Future turns keep their order. Review skips when manual assignments or seasonal limits leave too few positions.
## Import a legacy RTF schedule

As a WordPress administrator, open Settings → Tablet, import & export → Import RTF schedule. Upload the original ANSI RTF (up to 2 MB) with date/time, Lector, Eucharistic Minister and Nursing Home Visitation columns in that order. Confirm the starting year. The separate CSV is for reviewing extracted data.

Review the ministry, service and minister matches. One distinct source name maps to one person, so resolve identical names before import. Choose new records explicitly where needed. A new minister is active with the imported qualifications and no contact information. Review compound surnames afterward. New services default to 60 minutes. Repeated service groups become weekly templates and single occurrences become annual templates. Prefer matching existing services to keep seasonal settings. Only listed dates are imported.

Annual services default to Volunteer signup after publication. Imported names stay assigned, and automatic scheduling exclusions do not trigger warnings for these sign-ups. Blocked dates still trigger warnings. Choose Regular scheduling to apply automatic preferences to annual services. Check matches and conflicts, review warnings, then create the unpublished draft. Existing assignments and published dates are protected. Empty unplanned positions may be reused. Imported assignments are pinned, even for flagged availability exceptions. Open positions stay empty and sub requests stay attached. Import does not send messages. Review before publishing, which enables normal portal and notification behavior.
### Resolving import overlaps

Check matches to see the schedule names and links to conflicting dates. For an obsolete named schedule, use Delete schedule in the list or editor. Review the date and assignment counts before confirming permanent deletion. Reopen published schedules first. Schedules with attendance are protected. Upload the file again after deleting. Ungroup keeps the positions and assignments.

For Existing dates outside schedules, you may opt into replacing overlapping draft positions. Check matches again and read the replacement list before creating the draft. This preserves unrelated ministries and cannot replace named schedules, published services or attendance.

## Clear one ministry and service time

In a draft schedule, expand Clear by ministry and service time. Choose the exact ministry, service and start time, then check From and Through. The review lists the current assignments and any proposed new assignments. Confirm only after reviewing the dates. Published services and dates with attendance are protected.

- Clear assignments and keep positions leaves open slots for manual editing.
- Clear and reapply uses only matching pre-assignments and rotations. Dates without matching rules stay open.
- Remove positions frees those dates for a separate schedule. Other ministries at the same service stay in place.

All three choices remove the selected assignments, including imported and pinned names, requests and rotation openings. Service templates and recurring rules remain available.

### Choose a rotation starter

Select Clear and reapply for a draft range with an active rotation. Starting minister or Starting team shows the scheduled next turn. Leave Continue current rotation selected to preserve the order, or choose a starter for the first matching date. Review changes before confirming.

The choice applies to future turns until another saved restart. Already scheduled dates outside the selected range stay untouched. A substitute does not advance or reset the rotation. Changing the rotation order, service or ministry resets saved starting points.

## MyServiam Apple push relay

The current iOS migration build uses push.myserviam.org for Apple notifications. After enrollment, add the parish-specific SERVIAM_RELAY_KEY definition to wp-config.php. No Apple credential belongs on parish installations. The app sends its Apple token directly to the relay, which returns a parish-specific identifier. Push Notification Diagnostics shows whether the key is configured. Test with one consenting device before broader use. The relay processes alert text, parish URL and routing fields. Enable private previews to reduce lock-screen details. Delivery can be interrupted during an outage. Scheduling and other parish operations stay local.

## Direct delivery for earlier and independently configured builds

Older phones continue to use Expo. A migration build replaces its saved token when the minister opens a connected parish with alerts enabled and a matching provider configured. Configure the server first. Leaving providers unset disables new direct registrations. Removing a provider does not restore previously replaced Expo tokens.

Use only on an app-owner-controlled server. These credentials authorize sending for the whole app. Never give them to independent parishes or include them in WordPress exports, uploads, source control or the mobile app. Independent installations will need a trusted relay or their own separately signed app. Configure paths outside the document root in wp-config.php only for providers in use.

- Apple requires PHP cURL with HTTP/2 and OpenSSL. Use an Apple Push Services certificate for org.myserviam.mobile with its matching private key in one PEM file. Set SERVIAM_APNS_PEM to its absolute path and SERVIAM_APNS_PASSWORD to the key password if encrypted. Renew before expiry. TestFlight uses production. Set SERVIAM_APNS_SANDBOX to true only on a separate development site with development devices.
- Android requires Firebase Cloud Messaging HTTP v1 and a dedicated service account with permission to send messages. Set SERVIAM_FCM_JSON to the absolute path of its private JSON key. The Android build uses the separate google-services.json client configuration for org.myserviam.mobile in the same Firebase project.
- Permit outbound HTTPS to the selected Apple push host, or to oauth2.googleapis.com and fcm.googleapis.com for Android. Native delivery uses direct cURL connections. Check host egress controls before enabling it.
- In Push Notification Diagnostics confirm provider setup, then test a single consenting device. Verify foreground display, opening a notification after closing the app, private previews and opt-out. Configured means local prerequisites were detected. Provider acceptance does not guarantee display. Only Expo uses delayed receipts.
