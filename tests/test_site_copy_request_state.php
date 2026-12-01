<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Each copy's own cookie, human-check health and email rules (#210 P6)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_request_state.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. SESSION COOKIE: live keeps CUERCODE_SID exactly as before; each test
 *      site and an unknown copy has its own name (with "__Host-" over
 *      HTTPS), and the start-up file uses it.
 *   2. HUMAN-CHECK HEALTH: live keeps "health:<provider>" and its test lock
 *      name; a test site remembers its own results under its own names, so a
 *      provider refusing alpha's keys never closes live's forms.
 *   3. EMAIL (decision 0075): a test site emails only the testers on its own
 *      list, with [ALPHA], [BETA] or [RC] in front of the subject; every
 *      other address is skipped with the reason recorded; with nobody listed
 *      it sends nothing; an unknown copy sends nothing (0085); live is
 *      unchanged. The queue runner skips (for good) a queued email to an
 *      address no longer on the list. The list is a setting only a test
 *      site's screen shows, and each test site keeps its own.
 *   4. JOB TIME LIMITS (decision 0087 item 6): the "jobs are running" and
 *      takeover limits are Global Admin settings, shared (set on live),
 *      with the numbers used before as defaults.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P6)
 * @see         web/CueRCode.net/_functions/fn_site_copy.php
 * @see         web/CueRCode.net/_functions/fn_email.php
 */

requireFn('fn_site_copy_rows.php');
requireFn('fn_email.php');
requireFn('fn_human_check.php');
requireFn('fn_admin_settings.php');

$rsFunctions = CUERCODE_FUNCTIONS_DIR;
$rsIncludes  = dirname(CUERCODE_FUNCTIONS_DIR) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR;

// ==============================================================================
// 1️⃣ Session cookie names
// ==============================================================================
assertEquals('CUERCODE_SID', siteCopySessionCookieName('live', true), 'live keeps its cookie name over HTTPS (members stay signed in)');
assertEquals('CUERCODE_SID', siteCopySessionCookieName('live', false), 'live keeps its cookie name without HTTPS too');
assertEquals('__Host-CUERCODE_SID_ALPHA', siteCopySessionCookieName('alpha', true), 'alpha has its own cookie, locked to its own address over HTTPS');
assertEquals('CUERCODE_SID_BETA', siteCopySessionCookieName('beta', false), 'beta has its own cookie (no "__Host-" without HTTPS: browsers would refuse it)');
assertEquals('__Host-CUERCODE_SID_RC', siteCopySessionCookieName('rc', true), 'release-candidate has its own cookie');
assertEquals('__Host-CUERCODE_SID_UNKNOWN', siteCopySessionCookieName('unknown', true), 'an unknown copy never uses live\'s cookie');
assertEquals('__Host-CUERCODE_SID_UNKNOWN', siteCopySessionCookieName('gamma', true), 'anything else counts as unknown');
$rsNames = [];
foreach (['live', 'alpha', 'beta', 'rc', 'unknown'] as $rsCopy) {
    $rsNames[] = siteCopySessionCookieName($rsCopy, true);
}
assertEquals(5, count(array_unique($rsNames)), 'no two copies share a cookie name');
$rsBootstrap = (string) file_get_contents($rsIncludes . 'bootstrap.php');
assertContains('session_name(siteCopySessionCookieName($sessionCopy, $isSecure));', $rsBootstrap, 'the start-up file names the session by copy');
assertFalse(str_contains($rsBootstrap, "    session_name('CUERCODE_SID');\n\n"), 'the fixed name is only the fallback when the copy code is missing');

// ==============================================================================
// 2️⃣ Human-check health per copy
// ==============================================================================
assertEquals('health:turnstile', humanCheckHealthKey('turnstile', 'live'), 'live keeps its health record name');
assertEquals('alpha:health:turnstile', humanCheckHealthKey('turnstile', 'alpha'), 'alpha remembers its own result');
assertEquals('rc:health:hcaptcha', humanCheckHealthKey('hcaptcha', 'rc'), 'release-candidate remembers its own result');
$rsSeen = [];
$rsReader = static function (string $key) use (&$rsSeen): ?array {
    $rsSeen[] = $key;
    if ($key === 'health:turnstile') {
        return ['value' => 'down', 'ageSeconds' => 1];
    }
    return null;
};
siteCopyValuesPretend('live');
assertTrue(humanCheckFreshlyDown($rsReader, 'turnstile'), 'live reads live\'s record ("down" there)');
$rsLiveLock = humanCheckProbeLockName('turnstile');
siteCopyValuesPretend('alpha');
assertFalse(humanCheckFreshlyDown($rsReader, 'turnstile'), 'alpha never reads live\'s "down" record');
assertEquals('alpha:health:turnstile', end($rsSeen), 'alpha asked for its own record');
$rsAlphaLock = humanCheckProbeLockName('turnstile');
siteCopyValuesPretend(null);
$rsDbName = '';
if (defined('DB_NAME')) {
    $rsDbName = (string) DB_NAME;
}
assertEquals('cuercode_hc:' . substr(hash('sha256', $rsDbName . '|turnstile'), 0, 40), $rsLiveLock, 'live\'s test lock name is exactly as before');
assertTrue($rsAlphaLock !== $rsLiveLock && strlen($rsAlphaLock) <= 64, 'alpha tests its keys under its own lock (within the 64-character limit)');
$rsHumanSource = (string) file_get_contents($rsFunctions . 'fn_human_check.php');
assertEquals(1, substr_count($rsHumanSource, "'health:' . \$provider"), 'every health record name is made in one place (humanCheckHealthKey())');

// ==============================================================================
// 3️⃣ Email only to testers (decision 0075)
// ==============================================================================
$rsParsed = emailTesterListParse(" Tester@Example.com, b@example.org;\nb@example.org\tc@example.net ");
assertTrue($rsParsed['ok'], 'a typed list is read');
assertEquals(['tester@example.com', 'b@example.org', 'c@example.net'], $rsParsed['entries'], 'addresses are tidied to lower case, each once, separated by commas, semicolons, spaces or new lines');
$rsBad = emailTesterListParse('a@example.com, not-an-address, x@');
assertTrue(!$rsBad['ok'] && str_contains($rsBad['error'], 'not-an-address') && str_contains($rsBad['error'], 'x@'), 'entries that are not addresses are refused by name');
assertTrue(emailTesterListParse('')['ok'] && emailTesterListParse('')['entries'] === [], 'an empty list is allowed (and means nobody)');
$rsMany = [];
for ($rsI = 0; $rsI <= CUERCODE_EMAIL_TESTERS_MAX; $rsI++) {
    $rsMany[] = 't' . $rsI . '@example.com';
}
assertFalse(emailTesterListParse(implode(',', $rsMany))['ok'], 'more than ' . CUERCODE_EMAIL_TESTERS_MAX . ' addresses are refused');

assertEquals('', emailCopyRefusal('live'), 'live may email (unchanged)');
assertEquals('', emailCopyRecipientRefusal('anyone@example.com', 'live'), 'live may email anyone (unchanged)');
foreach (['alpha', 'beta', 'rc'] as $rsCopy) {
    assertContains('no tester is listed yet', emailCopyRefusal($rsCopy, []), $rsCopy . ' with nobody listed sends nothing');
    assertEquals('', emailCopyRefusal($rsCopy, ['t@example.com']), $rsCopy . ' with a tester listed may send');
    assertEquals('', emailCopyRecipientRefusal(' T@Example.com ', $rsCopy, ['t@example.com']), $rsCopy . ' may email a listed tester (capitals and spaces do not matter)');
    assertContains('not on it (decision 0075)', emailCopyRecipientRefusal('member@example.com', $rsCopy, ['t@example.com']), $rsCopy . ' skips a real member, saying why');
    assertContains('no tester is listed yet', emailCopyRecipientRefusal('t@example.com', $rsCopy, []), $rsCopy . ' with nobody listed emails nobody');
}
assertContains('cannot tell which copy it is', emailCopyRecipientRefusal('t@example.com', 'unknown', ['t@example.com']), 'an unknown copy emails nobody, even a tester (decision 0085)');

assertEquals('Confirm your email', emailCopySubject('Confirm your email', 'live'), 'live\'s subjects are unchanged');
assertEquals('[ALPHA] Confirm your email', emailCopySubject('Confirm your email', 'alpha'), 'alpha\'s subjects start [ALPHA]');
assertEquals('[BETA] Hi', emailCopySubject('Hi', 'beta'), 'beta\'s start [BETA]');
assertEquals('[RC] Hi', emailCopySubject('Hi', 'rc'), 'release-candidate\'s start [RC]');
assertEquals('[ALPHA] Hi', emailCopySubject('[ALPHA] Hi', 'alpha'), 'the start is never added twice (queued, then sent)');

// 📤 The real functions as a test site with nobody listed (no settings here).
siteCopyValuesPretend('beta');
assertEquals([], emailTesterList(), 'no settings code here: beta has nobody listed');
assertEquals(false, queueEmail('t@example.com', 'verification', ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A']), 'beta with nobody listed queues nothing');
$rsSent = sendEmailNow('t@example.com', 'Subject', '<p>Body</p>');
assertTrue($rsSent[0] === false && str_contains((string) $rsSent[1], 'no tester is listed yet'), 'beta with nobody listed sends nothing');
siteCopyValuesPretend(null);

// 📬 The queue runner skips a queued email to someone not (or no longer) listed.
$rsStore = ['skipped' => [], 'sent' => []];
$rsRows  = [
    1 => ['emailID' => 1, 'toAddress' => 'member@example.com', 'toName' => null, 'templateKey' => 'verification', 'subject' => '[ALPHA] Confirm', 'paramsJSON' => '{"verificationUrl":"https://example.invalid/v","displayName":"A"}', 'attempts' => 0, 'maxAttempts' => 5, 'ageSeconds' => 5],
];
$rsGateway = [];
foreach (CUERCODE_EMAIL_QUEUE_GATEWAY_KEYS as $rsKey) {
    $rsGateway[$rsKey] = static function (mixed ...$rsArgs): mixed {
        return 0;
    };
}
$rsGateway['lock']        = static fn (): bool => true;
$rsGateway['unlock']      = static fn (): bool => true;
$rsGateway['findStuck']   = static fn (mixed ...$a): array => [];
$rsGateway['findDue']     = static fn (mixed ...$a): array => [1];
$rsGateway['claim']       = static fn (int $id): bool => true;
$rsGateway['load']        = static fn (int $id): ?array => $rsRows[$id] ?? null;
$rsGateway['countByStatus'] = static fn (): array => [];
$rsGateway['markSkipped'] = static function (int $id, string $reason) use (&$rsStore): bool {
    $rsStore['skipped'][$id] = $reason;
    return true;
};
$rsSender = static function (string $to, string $subject, string $body, ?string $name) use (&$rsStore): array {
    $rsStore['sent'][] = $to;
    return [true, null];
};
siteCopyValuesPretend('alpha');
runEmailQueueBatch($rsGateway, $rsSender, ['limit' => 5]);
siteCopyValuesPretend(null);
assertEquals([], $rsStore['sent'], 'alpha\'s runner sends nothing to an address not on its list');
assertTrue(str_starts_with((string) ($rsStore['skipped'][1] ?? ''), 'Not sent: ') && str_contains((string) $rsStore['skipped'][1], 'decision 0075'), 'alpha\'s runner marks it skipped for good, with the reason (here: nobody is listed)');
$rsStore = ['skipped' => [], 'sent' => []];
siteCopyValuesPretend('live');
runEmailQueueBatch($rsGateway, $rsSender, ['limit' => 5]);
siteCopyValuesPretend(null);
assertEquals(['member@example.com'], $rsStore['sent'], 'live\'s runner sends the same email as before');
assertEquals([], $rsStore['skipped'], 'live\'s runner skips nobody');

// ⚙️ The list is a test site's own setting, on a test site's screen only.
assertEquals('own', siteCopySettingGroup('test_site_email_testers'), 'each test site keeps its own list (never borrowed from live)');
siteCopyValuesPretend('live');
assertFalse(isset(adminSettingsRegistry()['test_site_email_testers']), 'live\'s settings screen does not show the list (live is unchanged)');
siteCopyValuesPretend('alpha');
$rsRegistry = adminSettingsRegistry();
siteCopyValuesPretend(null);
assertTrue(isset($rsRegistry['test_site_email_testers']) && $rsRegistry['test_site_email_testers']['section'] === 'email' && $rsRegistry['test_site_email_testers']['kind'] === 'email_list', 'a test site\'s Email section has "Testers this test site may email"');
$rsField = $rsRegistry['test_site_email_testers'];
$rsValid = adminSettingsValidateValue($rsField, "A@Example.com\nb@example.org, a@example.com");
assertTrue($rsValid['ok'] && $rsValid['value'] === 'a@example.com, b@example.org', 'the box accepts addresses on several lines and stores them tidied');
assertFalse(adminSettingsValidateValue($rsField, 'a@example.com, nope')['ok'], 'the box refuses something that is not an address');
assertTrue(adminSettingsValidateValue($rsField, '')['ok'], 'the box may be emptied (nobody is emailed then)');
assertContains('<textarea', adminSettingsRenderField($rsField, ['state' => ['exists' => false, 'hasValue' => false, 'value' => '', 'updatedAt' => null], 'error' => '']), 'it is a multi-line box');

// ==============================================================================
// 4️⃣ Job time limits are Global Admin settings (decision 0087 item 6)
// ==============================================================================
$rsFacts = siteCopyJobLimitFacts();
assertEquals(['minuteMinutes' => 10, 'dailyHours' => 26, 'takeoverHours' => 48], array_map(static fn (array $f): int => $f['default'], $rsFacts), 'the defaults are the numbers used before (10 minutes, 26 hours, 48 hours)');
assertEquals(['minuteMinutes' => 10, 'dailyHours' => 26, 'takeoverHours' => 48], siteCopyJobLimits(), 'with nothing saved the defaults apply');
assertEquals(15, siteCopyJobLimitFrom('15', $rsFacts['minuteMinutes']), 'a saved number in range applies');
assertEquals(10, siteCopyJobLimitFrom('0', $rsFacts['minuteMinutes']), 'a number out of range falls back to the default');
assertEquals(26, siteCopyJobLimitFrom('abc', $rsFacts['dailyHours']), 'a damaged value falls back to the default');
assertEquals(48, siteCopyJobLimitFrom(null, $rsFacts['takeoverHours']), 'no row: the default');
foreach ($rsFacts as $rsFact) {
    assertEquals('shared', siteCopySettingGroup($rsFact['key']), $rsFact['key'] . ' is shared: set on live, so a test site cannot loosen its own gate');
    assertTrue(isset(adminSettingsRegistry()[$rsFact['key']]) && adminSettingsRegistry()[$rsFact['key']]['default'] === $rsFact['default'], $rsFact['key'] . ' is on the settings screen with its default');
}
$rsLimits = ['minuteMinutes' => 30, 'dailyHours' => 48, 'takeoverHours' => 72];
assertEquals('', siteCopyJobsRunningFrom('alpha', 29 * 60, 47 * 3600, $rsLimits), 'with longer limits saved, jobs 29 minutes and 47 hours ago count as running');
assertContains('every-minute job', siteCopyJobsRunningFrom('alpha', 11 * 60, 3600), 'with the defaults, 11 minutes ago is too long (as before)');
$rsTakedown = (string) file_get_contents($rsFunctions . 'fn_dynamic_qr_takedown.php');
assertContains("'params' => ['live', siteCopyJobLimits()['takeoverHours']]", $rsTakedown, 'live\'s re-check takeover uses the setting');
assertFalse(str_contains($rsTakedown, '[CUERCODE_JOB_MINUTE_FRESH_MINUTES]'), 'live\'s watch on the test sites uses the setting');
