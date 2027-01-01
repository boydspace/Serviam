# Serviam Mobile API v1

### Sacristy tablet design reference

For a future native check-in mode, follow the WordPress kiosk at /checkin/
(checkin-welcome.php and checkin.css). Reuse the Serviam Mobile Brand panel
with the church illustration, gold emblem and wordmark on the left at 43%
width from 740px up. Stack the brand above the controls on narrow screens.
Show the parish name and one Service check-in action. Fetch today's published
services in parish time on every entry. Return to the welcome screen on Done
or after the parish idle timeout (90 seconds by default, configurable from
15 to 3600 seconds), including time spent in the background. Keep
pairing intact and clear unfinished searches and dialogs. This is distinct
from personal minister login.

### Compatibility (Serviam 1.176.0)

GET parish and GET me return features and compatibility (plugin, api, minimum, recommended).
Mobile 0.23.0 sends X-Serviam-Version on parish API requests. Login and me record
the reported version for each active session independently of push permission.
Versions are three numeric components. The app must update below minimum and
can continue below recommended. A 426 serviam_update_required response carries
data.minimum. Discovery and logout stay available. Legacy requests without the
header continue until the minimum reaches 0.23.0. This is compatibility guidance,
never an authentication or authorization check. Raise minimum only after the
required build is available to every supported platform. Changes ship with the plugin.

Serviam 1.154.0 adds the WordPress side of an independent mobile client. No app publisher, store ID, or central parish directory is required.

## Connect a parish

A WordPress administrator opens Serviam → Settings → General settings → Mobile and enables access on an HTTPS site. The default is off. Safe Mode blocks all endpoints. Changing the site URL requires enabling access again.

Scan the QR code or copy the connection URL. It points to the public parish endpoint, usually `https://example.org/wp-json/serviam/mobile/v1/parish`. For manual entry use the WordPress REST root advertised by the site's api.w.org link. Support both pretty permalinks and `?rest_route=/serviam/mobile/v1/parish`. Preserve that query parameter when building subsequent URLs.

Verify the HTTPS address and show the parish name and domain before requesting credentials. Keep each parish's credentials separate. Never forward credentials to another origin on redirects. The QR code identifies the site only.

## Request contract

Use JSON with Content-Type application/json for POST. Send private calls with `Authorization: Bearer <token>`. Store tokens in iOS Keychain or Android Keystore-backed storage. Exclude these endpoints from page caches. The host must pass the Authorization header through to WordPress.

| Route relative to serviam/mobile/v1/ | Input and behavior |
| --- | --- |
| GET parish | Public name, site, API base, logo URL, time zone, protocol version and features |
| POST login | Public. Send login (username, email or mobile), password, device (label), platform (ios or android). Returns token, device UUID and expires (Unix seconds). |
| GET me | Active profiles and live announcements. Since 1.155.0, account contains the login's email, phone and owner (personal profile ID or null when self-service contact editing is unavailable). |
| POST account | Since 1.155.0. Send action (email, phone or password), current (current password) and value (new contact or password). For contact changes the response gives via (email or sms). Submit action confirm and value (six-digit code) from the same device within ten minutes. |
| GET schedule | Query month=YYYY-MM, profile (numeric ID from me), view=mine, family, parish or openings. Defaults to current parish month, first active profile and mine. |
| POST availability | Since 1.156.0. Send action read and a linked profile ID. To save, send action save, profile, returned stamp, dates (YYYY-MM-DD), rules and ranks in the returned service order. A 409 requires reloading. |
| POST position | Send profile (integer), event (string), slot (integer), stamp and action using the selected schedule row. |
| GET devices | Device labels, IDs, platforms, creation and expiry times, current and registered flags |
| POST revoke | Send device UUID as device to remove that login. |
| POST logout | Send {} to remove this login. |
| POST push-test | Since 1.164.0, send {} to test the current registered device only. Requires an enabled alert. Allow one minute between tests per account. Acceptance confirms provider handoff only. |
| POST push | Since 1.157.0 send token and types (reminders, cover, changes, emergency) after consent. Empty token removes this device's subscription. Missing types never enable alerts. GET me returns push.types, push.profiles and push.paused. |

Schedule times are local wall times in the parish timezone. Only published positions appear. The openings view filters on qualifications, availability and current requests. Family rows use the assigned family member as the actor. Use the row's actions array to offer signup, cover, request, withdraw or confirm. Confirmation covers a single assignment. Requesting a substitute leaves the minister assigned until someone covers it. Refresh after changes or a network timeout before attempting another action.

## Account and support

A mobile login expires after 30 days. The eleventh login retires the oldest active login. Password or account version changes invalidate existing sessions. Administrators can sign out all mobile devices from Settings. Sites advertising the password feature support POST /password. After login returns serviam_password_change with data.mobile true, submit op temporary with login, current and next. For recovery submit op request with email, then op reset with the returned challenge, six-digit code and next. Codes expire in ten minutes. Both paths require a fresh login after saving. Older clients can still use the portal. No WordPress administrator capabilities are granted.

WordPress errors contain code, message and data.status. Handle 400 as invalid input, 401 as a failed login or expired session, 403 as missing access or a required password change (serviam_password_change includes data.portal), 409 by reloading the affected resource, and 503 as unavailable. Avoid automatically repeating mutations.

Device metadata and push registrations are local WordPress options outside Serviam's transferable roster backup. Expired entries are ignored and pruned on the next device write for that account. Disabling access invalidates the credentials without erasing those options.

Push applies to active account holders, excluding delegated schedules. Portal category opt-outs apply, with emergency alerts following changes. Starting with 1.175.0, relay-android in push.providers allows Android clients to request a signed grant with POST push and op register-android. Send the grant and device token to Cathivio Push, then submit the returned opaque token and proof with the selected types to POST push. Update the relay before enabling Android clients. Existing Apple registration remains compatible. For legacy Expo devices, the plugin sends schedule details, profile ID and parish URL through Expo. It excludes minister names, contact details and cancellation reasons. If Expo push security is enabled, configure SERVIAM_EXPO_ACCESS_TOKEN on the server only. Allow outgoing HTTPS to exp.host and run WordPress cron for receipt checks. Delivery log acceptance means Expo accepted the request. Keep email or SMS available for critical updates.

## Account changes

On older sites hide editing when GET me omits account. The server derives the login from the device session and rejects target profile IDs. Shared contacts require parish staff. A phone change clears prior text consent. When texting is unavailable, the phone verification code goes to the login email. A successful change returns saved=true and invalidates all sessions. Discard the device token and sign in again. Never persist passwords or verification codes.

## Verification

The isolated WordPress integration suite includes tests/mobile.php. Test with synthetic profiles and mail interception. Check a real HTTPS host and physical devices before rollout. Verify authorization forwarding, cache exclusions, QR scanning, family visibility and revocation. Never use parish credentials in a shared test script.
## Availability campaigns

Serviam 1.169.0 advertises `availability_campaigns`. Each linked profile returned by `me` and the `availability` read response include open requests in `campaigns`. Each entry has a key, name, schedule dates (`from` and `to`), deadline and boolean `confirmed`. The deadline includes the entire day in the parish time zone.

Send the existing availability save payload with an optional `confirm` array of pending request keys for that profile. An omitted or empty list saves availability without confirming. A successful response echoes the accepted keys in `confirmed`. A stale stamp or ineligible selection requires reloading availability. Dates and confirmations are committed together. The existing campaign report and reminder checks use the same responses.

## Personal calendar subscriptions

Serviam 1.168.0 advertises `calendar`. Authenticated clients POST to `calendar` with an integer `profile` linked to the current account and `op` equal to `read`, `create` or `revoke`. Responses contain `profile`, `url` and `revision`. Inactive links have null URL and revision. Creation reuses an existing personal subscription. Revocation requires the current revision and returns 409 on stale requests.

The HTTPS URL grants read-only access to this profile’s published calendar without a device session. Keep it out of logs, analytics and offline storage. It is shared with the web portal. Revoking it stops future downloads from all clients using that link. It leaves separate family subscriptions unchanged. Calendar providers control refresh timing.

## Ministry roster

Authenticated POST /roster uses a numeric account-holder profile. Send op list with optional role and opening key. The response contains ministry choices, upcoming openings, names, captain and contact flags. Send op send with role, recipient and note to use the parish email relay. The server rechecks access and applies the portal's message limits. No contact details are returned. Avoid automatic retries after a timeout.

## Schedule acknowledgment

Add `reviews=1` to GET /schedule for the selected linked profile. Each review covers one published schedule across all upcoming months. POST /position with action `acknowledge`, numeric profile and plan, and the review version. Reload after a 409 and review the changed assignments. The portal and app share the same record. This leaves substitute requests unchanged. Older sites omit reviews.

## Mobile notification preferences

Authenticated POST /preferences accepts a numeric profile and op read or save. Only active account holders can edit their own choices. Save includes the revision and phone returned by read, all five modes (reminders, changes, signup, cover, groups), and separate boolean reminderConsent and otherConsent for new SMS selections. Each mode is email, sms, both or off. Reload after a 409. Push alerts use /push separately per device.
