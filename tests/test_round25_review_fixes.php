<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-five check findings (#210): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round25_review_fixes.php
 *
 *   M1  Only the live copy queues or sends email (emailCopyRefusal()): a
 *       test copy's email would go out from live's queue with live's
 *       account. The admin screens say so. (The real queue is checked in
 *       section K of tests/integration/site_copy_values_real_mysql.php.)
 *   M2  A test copy cannot loosen a limit that protects the shared data:
 *       such settings are 'shared' or 'stricter' (the stricter of the test
 *       and live values applies, direction per setting), every number
 *       setting must be classified, and actions on real members' codes,
 *       reports and trust are refused on a test site (decision 0078).
 *       (Real database: section L of site_copy_values_real_mysql.php.)
 *   L1  Enter on the test settings page presses a hidden save button,
 *       never "Use live value" (the rendered page: section J).
 *   L3  A test copy using live's Go2My.Link address and key shares live's
 *       pacing count, so it honours live's minute, day and wait.
 *   Info A test copy stores only lower-case setting keys.
 *
 * NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 round twenty-five)
 * @see         .claude/plans/launch-round25-review-report.md
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_email.php');
requireFn('fn_admin_settings.php');
requireFn('fn_go2mylink.php');

// ==============================================================================
// ✉️ M1: only the live copy queues or sends email
// ==============================================================================
assertEquals('', emailCopyRefusal('live'), 'M1: the live copy may send email');
foreach (['alpha', 'beta', 'rc'] as $r25Copy) {
    // 🧪 #210 P6: the list is built now; with nobody on it nothing is sent.
    assertContains('no tester is listed yet', emailCopyRefusal($r25Copy), 'M1: the ' . $r25Copy . ' test copy with no testers listed sends no email (decision 0075)');
}
assertContains('cannot tell which copy it is', emailCopyRefusal('unknown'), 'M1: a copy that cannot tell which copy it is sends no email');

foreach (['alpha', 'unknown'] as $r25Copy) {
    siteCopyValuesPretend($r25Copy);
    assertEquals(false, queueEmail('someone@example.invalid', 'verification', ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A']), 'M1: queueEmail() as ' . $r25Copy . ' queues nothing');
    $r25Sent = sendEmailNow('someone@example.invalid', 'Subject', '<p>Body</p>');
    assertTrue($r25Sent[0] === false && str_contains((string) $r25Sent[1], 'skipped:') && str_contains((string) $r25Sent[1], 'email'), 'M1: sendEmailNow() as ' . $r25Copy . ' sends nothing (' . (string) $r25Sent[1] . ')');
}
siteCopyValuesPretend(null);

$r25Registry = adminSettingsRegistry();
$r25Note = adminSettingsRenderField($r25Registry['email_enabled'], ['state' => ['exists' => true, 'hasValue' => true, 'value' => '1', 'siteCopy' => ['copy' => 'alpha', 'group' => 'own', 'source' => 'copy', 'copyState' => 'ready', 'live' => ['exists' => true, 'hasValue' => true, 'value' => '1']]]]);
assertContains('nobody at all while that list is empty', $r25Note, 'M1, #210 P6: the test site\'s email switch says it emails only the listed testers, whatever it says');
$r25LiveNote = adminSettingsRenderField($r25Registry['email_enabled'], ['state' => ['exists' => true, 'hasValue' => true, 'value' => '1']]);
assertFalse(str_contains($r25LiveNote, 'list of testers'), 'M1: the live switch is drawn as before');
$r25Index = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("adminStatusHtml('bad', 'Off: ' . \$adminEmailCopyRefusal . '.')", $r25Index, 'M1: the admin home page says email is off on a test copy, and why');

// ==============================================================================
// 🔒 M2: a test copy cannot loosen limits that protect the shared data
// ==============================================================================
assertEquals('shared', siteCopySettingGroup('abuse_auto_suspend_reports'), 'M2: "reports that suspend a code" is shared (it decides about real codes)');
assertEquals('shared', siteCopySettingGroup('bot_protection_provider'), 'M2: the human-check provider is shared ("none" would open the shared accounts)');
assertEquals('stricter', siteCopySettingGroup('password_reset_request_daily_cap'), 'M2: the password-reset cap: the stricter applies');
assertEquals('stricter', siteCopySettingGroup('password_min_length'), 'M2: the shortest password: the stricter applies');
assertEquals('higher', siteCopySettingStricterKeys()['password_min_length'], 'M2: a longer shortest password is stricter');
assertEquals('higher', siteCopySettingStricterKeys()['lockout_duration'], 'M2: a longer lock-out is stricter');
assertEquals('lower', siteCopySettingStricterKeys()['max_login_attempts'], 'M2: fewer sign-in tries is stricter');
assertEquals('copy', siteCopyStricterPick('lower', '10', '3'), 'M2: lower is stricter: the test copy\'s 3 beats live\'s 10');
assertEquals('live', siteCopyStricterPick('lower', '10', '50'), 'M2: a looser 50 on the test copy is not used');
assertEquals('copy', siteCopyStricterPick('higher', '8', '12'), 'M2: higher is stricter: 12 beats 8');
assertEquals('live', siteCopyStricterPick('higher', '8', '4'), 'M2: a shorter 4 is not used');
assertEquals('live', siteCopyStricterPick('lower', null, '3'), 'M2: with no live row, live\'s default applies');
assertEquals('live', siteCopyStricterPick('lower', '10', 'abc'), 'M2: a value that is not a number is not used');
$r25Own = ['dynamic_code_changes_per_day' => ['valueText' => '50', 'valueType' => 'integer', 'isEncrypted' => 0, 'updatedAt' => null]];
$r25Resolved = siteCopySettingResolve('dynamic_code_changes_per_day', ['settingValue' => '10', 'settingType' => 'integer'], 'alpha', $r25Own);
assertTrue($r25Resolved['source'] === 'live' && $r25Resolved['row']['settingValue'] === '10' && $r25Resolved['ownRow']['settingValue'] === '50', 'M2: alpha\'s looser value is kept for its screen but live\'s applies');
$r25Own['dynamic_code_changes_per_day']['valueText'] = '3';
$r25Resolved = siteCopySettingResolve('dynamic_code_changes_per_day', ['settingValue' => '10', 'settingType' => 'integer'], 'alpha', $r25Own);
assertTrue($r25Resolved['source'] === 'copy' && $r25Resolved['row']['settingValue'] === '3', 'M2: alpha\'s stricter value applies');
assertEquals(['source' => 'live', 'group' => 'stricter', 'row' => ['settingValue' => '10']], siteCopySettingResolve('dynamic_code_changes_per_day', ['settingValue' => '10'], 'live', $r25Own), 'M2: live is untouched by any test value');

// 🧾 Every number setting on the settings screen is either own, shared,
//    stricter, or named here as not a protecting limit - so a new limit
//    cannot be added without deciding how test sites treat it.
$r25NotLimits = [
    'bot_protection_timeout_seconds', 'go2mylink_timeout_seconds', 'link_safety_timeout_seconds',
    'go2mylink_takedown_max_wait_minutes', 'go2mylink_failures_before_pause', 'go2mylink_failure_pause_seconds', 'go2mylink_pause_alert_minutes', 'takedown_stuck_alert_minutes',
    // 💷 Commercial: each test site's own (#210 package B)
    'billing_vat_rate_percent', 'billing_refund_window_days', 'billing_price_promise_default_months', 'billing_trial_days',
];
foreach (adminSettingsRegistry() as $r25Key => $r25Field) {
    if (!in_array($r25Field['kind'], ['int', 'decimal'], true)) {
        continue;
    }
    $r25Group = siteCopySettingGroup($r25Key);
    assertTrue($r25Group !== 'follow' || in_array($r25Key, $r25NotLimits, true), 'M2: number setting "' . $r25Key . '" is classified for test sites (' . $r25Group . ')');
}

// 👥 Decision 0078: actions on real members are refused on a test site
assertEquals('', siteCopyMemberActionRefusal('live'), 'M2: live may act on members');
assertContains('decision 0078', siteCopyMemberActionRefusal('beta'), 'M2: beta may not act on real members\' codes, reports or trust');
$r25Takedown = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php');
$r25Abuse    = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_abuse_reports.php');
$r25Links    = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php');
$r25Held     = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_held.php');
$r25Changes  = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php');
// 🧪 #210 P8: each now names the member acted on (a test account is allowed, decision 0078).
assertEquals(3, substr_count($r25Takedown, '$memberRefusal = siteCopyCodeActionRefusal($redirectId);'), 'M2: suspending, lifting and blocking one more address (#225) refuse on a test site (except a test account\'s code, or one made there: round 28 L2)');
// 📣 #210 P8 (decision 0078): filing a report on a test site follows the code rule too (abuseReportCopyRefusal()).
assertEquals(1, substr_count($r25Abuse, 'siteCopyMemberActionRefusal('), 'M2: dismissing reports refuses on a test site (except a test account\'s)');
assertEquals(3, substr_count($r25Abuse, 'siteCopyCodeActionRefusal('), 'M2: settling and filing (with its comment) a report follow the code rule (round 28 L2, #210 P8)');
assertTrue(str_contains($r25Links, '$memberRefusal = siteCopyMemberActionRefusal(null, $userId);') && str_contains($r25Links, '$memberRefusal = siteCopyMemberActionRefusal(null, siteCopyOwnerOfFlag($flagId));'), 'M2: trust and review flags refuse on a test site (except for a test account)');
assertContains('$memberRefusal = siteCopyCodeActionRefusal($redirectId);', $r25Held, 'M2: the held-code actions refuse on a test site');
assertContains('$memberRefusal = siteCopyCodeActionRefusal($redirectId);', $r25Changes, 'M2: ending a cooling-off refuses on a test site');

// ==============================================================================
// ⏎ L1: Enter on the test settings page saves, never "Use live value"
// ==============================================================================
$r25Page = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'settings' . DIRECTORY_SEPARATOR . 'index.php');
$r25Hidden   = strpos($r25Page, '<button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Save</button>');
$r25Fieldset = strpos($r25Page, '<fieldset <?php if (!$settingsCanEdit) { ?>disabled<?php } ?>>');
assertTrue($r25Hidden !== false && $r25Fieldset !== false && $r25Hidden < $r25Fieldset, 'L1: a hidden save button comes before every box (and so before any "Use live value" button)');

// ==============================================================================
// 🔑 L3: a test copy using live's Go2My.Link key shares live's count
// ==============================================================================
$r25Live = ['apiBaseUrl' => 'https://go2my.link/api/v1', 'apiKey' => 'g2ml_live_' . str_repeat('a', 40)];
assertEquals('', go2mylinkPaceTag($r25Live, 'alpha', $r25Live), 'L3: alpha with live\'s address and key counts with live (honours live\'s wait)');
assertEquals(16, strlen(go2mylinkPaceTag(['apiBaseUrl' => 'https://go2my.link/api/v1', 'apiKey' => 'g2ml_alpha_' . str_repeat('b', 40)], 'alpha', $r25Live)), 'L3: alpha with its own key keeps its own count');
assertEquals(16, strlen(go2mylinkPaceTag(['apiBaseUrl' => 'https://test.go2my.link/api/v1', 'apiKey' => $r25Live['apiKey']], 'alpha', $r25Live)), 'L3: the same key on another Go2My.Link is another count');
assertEquals('', go2mylinkPaceTag(['apiBaseUrl' => 'x', 'apiKey' => 'y'], 'live', ['apiBaseUrl' => '', 'apiKey' => '']), 'L3: live is counted as before');

// ==============================================================================
// 🔤 Info: a test copy stores only real-looking (lower-case) setting keys
// ==============================================================================
assertTrue(siteCopySettingKeyIsValid('site_url') && siteCopySettingKeyIsValid('sso_microsoft_jwks_cache'), 'Info: real keys are accepted');
assertFalse(siteCopySettingKeyIsValid('SITE_URL') || siteCopySettingKeyIsValid('Site_Url') || siteCopySettingKeyIsValid('') || siteCopySettingKeyIsValid('site url') || siteCopySettingKeyIsValid(str_repeat('a', 101)), 'Info: capitals, spaces, empty and over-long keys are refused');
