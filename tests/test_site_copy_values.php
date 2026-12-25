<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: each test copy's own settings (#210 P3), no database
 * ==============================================================================
 *
 * Path: tests/test_site_copy_values.php
 *
 * Proves the rules of _functions/fn_site_copy_values.php that need no
 * database (the real-database behaviour is in
 * tests/integration/site_copy_values_real_mysql.php):
 *   - decision 0083's three groups, checked against the settings screen's
 *     registry (every secret and every switch it names is in the right group);
 *   - which row a copy uses (live, its own, unset, practice money);
 *   - the audit key naming the copy;
 *   - the save refusals (unknown copy, shared setting, payment mode, a test
 *     copy that cannot read its own settings);
 *   - the Go2My.Link pacing tag (round-twenty-one L7);
 *   - the settings screen's "this test site / live" line and button;
 *   - the upgrade file only adds (decision 0074).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P3)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_admin_settings.php');
requireFn('fn_go2mylink.php');
requireFn('fn_migrations.php');

// ==============================================================================
// ✅ The three groups (decision 0083)
// ==============================================================================
foreach (['site_url', 'dynamic_redirect_base_url', 'go2mylink_api_key', 'go2mylink_api_base_url', 'graph_client_secret', 'paypal_mode', 'email_enabled', 'dynamic_qr_enabled', 'debug_mode', 'trusted_proxy_ips', 'api_cors_allowed_origins', 'graph_token_cache', 'sso_microsoft_jwks_cache', 'sso_signula_client_secret', 'hcaptcha_secret_key'] as $svcKey) {
    assertEquals('own', siteCopySettingGroup($svcKey), 'group own (never borrowed): ' . $svcKey);
}
foreach (['link_check_cap_per_day', 'link_check_recheck_share_percent', 'link_check_allowance_member_per_day', 'email_queue_retention_days', 'error_log_retention_days', 'link_check_queue_keep_days', 'activity_visitor_details_cleared_to'] as $svcKey) {
    assertEquals('shared', siteCopySettingGroup($svcKey), 'group shared (live only): ' . $svcKey);
}
foreach (['email_from_name', 'go2mylink_timeout_seconds', 'billing_currencies', 'sso_enabled', 'sso_microsoft_discovery_url', 'site_name'] as $svcKey) {
    assertEquals('follow', siteCopySettingGroup($svcKey), 'group follow (live until changed): ' . $svcKey);
}

// 🔑 Every secret on the settings screen is one of a test copy's own (a key
//    for an outside service), and every name in the two lists is a real
//    setting (no typo that would silently put a setting in "follow").
$svcRegistry = adminSettingsRegistry();
foreach ($svcRegistry as $svcKey => $svcField) {
    if (adminSettingsFieldIsSecret($svcField)) {
        assertEquals('own', siteCopySettingGroup($svcKey), 'every secret on the settings screen is a test copy\'s own: ' . $svcKey);
    }
}
$svcSeed = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'seed_data.sql');
foreach (array_merge(siteCopySettingOwnKeys(), siteCopySettingSharedKeys()) as $svcKey) {
    $svcKnown = isset($svcRegistry[$svcKey]) || str_contains($svcSeed, "'" . $svcKey . "'") || in_array($svcKey, ['activity_visitor_details_cleared_to', 'activity_log_scrubbed_to', 'error_log_scrubbed_to', 'activity_email_details_cleared_to', 'error_log_details_cleared_to'], true);
    // 📧 #210 P6: the testers list is on a TEST site's screen only.
    if ($svcKey === 'test_site_email_testers') {
        siteCopyValuesPretend('alpha');
        $svcKnown = isset(adminSettingsRegistry()[$svcKey]);
        siteCopyValuesPretend(null);
    }
    assertTrue($svcKnown, 'a group list names a real setting: ' . $svcKey);
}
assertEquals('activity_visitor_details_cleared_to', CUERCODE_VISITOR_DETAILS_MARK_KEY, 'the shared bookkeeping row is the visitor-details mark');

// ==============================================================================
// ✅ Which row a copy uses (siteCopySettingResolve(), pure)
// ==============================================================================
$svcLive = ['settingValue' => 'https://cuercode.net', 'settingType' => 'url', 'isSensitive' => 0, 'isEditable' => 1, 'updatedAt' => '2026-11-01 00:00:00'];
$svcOwn  = ['site_url' => ['valueText' => 'https://alpha.cuercode.net', 'valueType' => 'string', 'isEncrypted' => 0, 'updatedAt' => '2026-11-30 00:00:00']];
assertEquals(['source' => 'live', 'group' => 'own', 'row' => $svcLive], siteCopySettingResolve('site_url', $svcLive, 'live', $svcOwn), 'live uses the live row, even with test values around');
assertEquals(['source' => 'unset', 'group' => 'own', 'row' => null], siteCopySettingResolve('site_url', $svcLive, 'unknown', $svcOwn), 'decision 0085: an unknown copy uses none of live\'s own settings (nor any test copy\'s)');
assertEquals('live', siteCopySettingResolve('email_from_name', ['settingValue' => 'CueRCode'], 'unknown', [])['source'], 'decision 0085: an unknown copy still shows live\'s following values');
$svcResolved = siteCopySettingResolve('site_url', $svcLive, 'alpha', $svcOwn);
assertEquals('copy', $svcResolved['source'], 'alpha uses its own value when it has one');
assertEquals('https://alpha.cuercode.net', $svcResolved['row']['settingValue'], '... the value itself');
assertEquals('url', $svcResolved['row']['settingType'], '... read as live\'s type');
assertEquals(['source' => 'unset', 'group' => 'own', 'row' => null], siteCopySettingResolve('site_url', $svcLive, 'beta', []), 'an own setting beta has not set: nothing (never live\'s)');
assertEquals('live', siteCopySettingResolve('email_from_name', ['settingValue' => 'CueRCode'], 'alpha', [])['source'], 'a following setting alpha has not changed: live\'s');
assertEquals('live', siteCopySettingResolve('email_queue_retention_days', ['settingValue' => '30'], 'alpha', ['email_queue_retention_days' => ['valueText' => '1', 'valueType' => 'integer', 'isEncrypted' => 0, 'updatedAt' => null]])['source'], 'a shared setting is always live\'s, even if a row were there');
$svcForced = siteCopySettingResolve('paypal_mode', ['settingValue' => 'live', 'settingType' => 'string'], 'rc', ['paypal_mode' => ['valueText' => 'live', 'valueType' => 'string', 'isEncrypted' => 0, 'updatedAt' => null]]);
assertEquals('forced', $svcForced['source'], 'the payment mode on a test copy is forced');
assertEquals('sandbox', $svcForced['row']['settingValue'], '... to practice money, whatever is stored');
$svcSecret = siteCopySettingResolve('go2mylink_api_key', null, 'alpha', ['go2mylink_api_key' => ['valueText' => 'CIPHERTEXT', 'valueType' => 'string', 'isEncrypted' => 1, 'updatedAt' => null]]);
assertEquals(1, $svcSecret['row']['isSensitive'], 'a test copy\'s secret is read as encrypted (getConfig() decrypts it)');

// ==============================================================================
// ✅ The audit key names the copy
// ==============================================================================
assertEquals('site_url', siteCopyAuditKey('site_url', 'live'), 'live: the key as before');
assertEquals('site_url', siteCopyAuditKey('site_url', 'unknown'), 'unknown: the key as before (it saves nothing anyway)');
assertEquals('rc:go2mylink_connection', siteCopyAuditKey('go2mylink_connection', 'rc'), 'a test copy: "<copy>:<key>"');

// ==============================================================================
// ✅ Save refusals
// ==============================================================================
assertContains('cannot tell which copy it is', siteCopySettingSaveRefusal('email_from_name', null, 'unknown'), 'an unknown copy saves nothing');
assertEquals('', siteCopySettingSaveRefusal('email_queue_retention_days', null, 'live'), 'live saves anything, shared settings included');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
// 🧱 No database here: the copy's own settings cannot be read, so it refuses (D-071).
assertEquals('unreadable', siteCopyValuesProblem(), 'a test copy with no readable table has a problem');
assertContains('cannot read its own settings', siteCopySettingSaveRefusal('email_from_name'), '... and refuses every save, saying why');
assertContains('cannot read its own settings', siteCopyValuesBanner(), '... and its banner says so');
assertContains('stay unset', siteCopyValuesBanner(), '... and says its own addresses, keys and switches stay unset (never live\'s)');
assertEquals('alpha:x', siteCopyAuditKey('x'), 'the pretend copy is used by the audit key');
siteCopyValuesPretend('live');
siteCopyValuesLoad(true);
assertEquals('', siteCopyValuesBanner(), 'live never has the banner');
assertEquals('not_test', siteCopyValuesLoad()['state'], 'live never loads test values');
siteCopyValuesPretend(null);

// ==============================================================================
// ✅ Pacing tag (round-twenty-one L7)
// ==============================================================================
$svcSettings = ['apiBaseUrl' => 'https://go2my.link/api/v1', 'apiKey' => 'g2ml_abcdefgh_' . str_repeat('x', 43)];
assertEquals('', go2mylinkPaceTag($svcSettings, 'live'), 'live\'s count is the empty tag (its rows as before)');
$svcTag = go2mylinkPaceTag($svcSettings, 'alpha');
assertEquals(1, preg_match('/^[0-9a-f]{16}$/D', $svcTag), 'a test copy\'s tag is 16 hexadecimal characters');
assertEquals($svcTag, go2mylinkPaceTag($svcSettings, 'beta'), 'two copies with the same key share one count, as Go2My.Link does');
assertFalse($svcTag === go2mylinkPaceTag(['apiBaseUrl' => $svcSettings['apiBaseUrl'], 'apiKey' => 'g2ml_other'], 'alpha'), 'another key is another count');
assertFalse(str_contains($svcTag, 'abcdefgh'), 'the tag does not hold the key');
assertEquals('', go2mylinkPaceTagOf(['paceTag' => 'not-a-tag']), 'a malformed tag counts as live\'s');

// ==============================================================================
// ✅ The settings screen's "this test site / live" line
// ==============================================================================
$svcField = $svcRegistry['email_from_name'];
$svcState = ['exists' => true, 'hasValue' => true, 'value' => 'Alpha Sender', 'siteCopy' => ['copy' => 'alpha', 'group' => 'follow', 'source' => 'copy', 'copyState' => 'ready', 'live' => ['exists' => true, 'hasValue' => true, 'value' => 'CueRCode']]];
$svcHtml = adminSettingsRenderField($svcField, ['state' => $svcState]);
assertContains('Live: CueRCode.', $svcHtml, 'a changed following setting shows live\'s value beside it');
assertContains('name="use_live" value="email_from_name"', $svcHtml, '... with a "Use live value" button');
assertEquals(1, substr_count($svcHtml, 'id="copy-email_from_name"'), 'the line is inside the box once');
$svcSecretHtml = adminSettingsRenderField($svcRegistry['go2mylink_api_key'], ['state' => ['exists' => false, 'hasValue' => false, 'value' => null, 'siteCopy' => ['copy' => 'beta', 'group' => 'own', 'source' => 'unset', 'copyState' => 'ready', 'live' => ['exists' => true, 'hasValue' => true, 'value' => null]]]]);
assertContains('Not set on the beta test site', $svcSecretHtml, 'an unset own secret says it is off on this test site');
assertFalse(str_contains($svcSecretHtml, 'use_live'), 'an own setting has no "Use live value" button');
$svcSharedHtml = adminSettingsRenderField($svcRegistry['email_queue_retention_days'], ['state' => ['exists' => true, 'hasValue' => true, 'value' => '30', 'readOnlyHere' => true, 'siteCopy' => ['copy' => 'alpha', 'group' => 'shared', 'source' => 'live', 'copyState' => 'ready', 'live' => ['exists' => true, 'hasValue' => true, 'value' => '30']]]]);
assertTrue(str_starts_with($svcSharedHtml, '<fieldset disabled>'), 'a shared setting is drawn read-only on a test copy');
$svcLiveHtml = adminSettingsRenderField($svcField, ['state' => ['exists' => true, 'hasValue' => true, 'value' => 'CueRCode']]);
assertFalse(str_contains($svcLiveHtml, 'copy-') || str_contains($svcLiveHtml, 'fieldset disabled'), 'on live the box is exactly as before');
$svcProcessed = adminSettingsProcessSection('email-records', ['f' => ['email_queue_retention_days' => '5']], ['email_queue_retention_days' => ['exists' => true, 'hasValue' => true, 'value' => '30', 'readOnlyHere' => true]]);
assertEquals([], $svcProcessed['changes'], 'a shared setting posted from a test copy is not even looked at');

// ==============================================================================
// ✅ The upgrade only adds (decision 0074)
// ==============================================================================
$svcDefinition = require CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0040_site_copy_values.php';
assertEquals([], migrationValidateDefinition($svcDefinition, '0040_site_copy_values'), 'upgrade 0040 passes the runner\'s checks');
$svcTypes = [];
foreach ($svcDefinition['steps'] as $svcStep) {
    $svcTypes[] = $svcStep['type'] . ':' . $svcStep['table'];
}
assertEquals(['create_table:tblSiteCopyValues', 'add_column:tblGo2MyLinkCalls'], $svcTypes, 'it makes one table and adds one column, nothing else');
assertContains("NOT NULL DEFAULT ''", $svcDefinition['steps'][1]['sql'], 'the added column has a default, so live\'s rows need nothing');
