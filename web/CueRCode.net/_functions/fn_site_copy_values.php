<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Each test copy's own settings (#210 P3)
 * ==============================================================================
 *
 * Path: _functions/fn_site_copy_values.php
 *
 * The live site and the test sites (alpha, beta, release-candidate "rc") are
 * separate copies of the program that share ONE database (decisions 0071,
 * 0072). A test site keeps the settings it changes in tblSiteCopyValues
 * (upgrade 0040), one row per setting, and follows live for everything else
 * (decision 0073, Go2My.Link D-070). Decision 0083 puts every setting in one
 * of three groups:
 *
 *   'own'    - must be set on each test site and is NEVER borrowed from live:
 *              its web address, short-link address, keys for outside
 *              services, payment mode (always practice money), whether email
 *              and dynamic codes are on, and (plan §A) trusted forwarding
 *              servers, the API's allowed origins, debug mode and the
 *              services' saved tokens ("_cache" settings). Not set on a test
 *              site = not set: what it controls stays off there, and the
 *              admin screens say so.
 *   'shared' - always the same on every copy, and refused on a test site:
 *              the daily link-safety check limits and shares, and how long
 *              records are kept (plus the jobs' own bookkeeping rows); since
 *              round 25 M2 also what decides about real codes or switches a
 *              protection off, and the Go2My.Link pacing numbers.
 *   'stricter' - #210 round 25 M2: a limit that protects the shared data
 *              (real accounts, real codes, the shared server). A test site
 *              may set its own, but the STRICTER of its value and live's
 *              applies: siteCopySettingStricterKeys() says, per setting,
 *              whether the lower or the higher number is stricter.
 *   'follow' - everything else: the live value until changed on the test site.
 *
 * 🔒 THE LIVE COPY NEVER READS tblSiteCopyValues. Every function here answers
 *    straight away for live (and for a copy that cannot tell which copy it
 *    is), so the live site behaves exactly as before, with or without
 *    upgrade 0040.
 *
 * ❓ A COPY THAT CANNOT TELL WHICH COPY IT IS ('unknown', decision 0085)
 *    shows live's 'follow', 'shared' and 'stricter' values, but uses NONE of
 *    the 'own' group: its addresses, keys, payment mode and on/off switches
 *    are all off, exactly as on a test copy that has not set them. So it
 *    sends no email, takes no payments and calls no outside service (and
 *    siteCopyOutsideCallRefusal() refuses every such call as well). It saves
 *    nothing and runs no timed jobs (#210 P1).
 *
 * 🧱 When the table is missing (upgrade 0040 not applied) or cannot be read,
 *    a test site shows live's values for the 'follow' and 'shared' settings,
 *    keeps its 'own' ones unset (so it never uses live's keys or switches),
 *    refuses every save, and its admin pages show a red banner (Go2My.Link
 *    D-071).
 *
 * 🔐 A secret is stored encrypted exactly as in tblSettings (encryptValue(),
 *    a fresh salt each time); this file never decrypts anything. fn_config.php
 *    reads through here and decrypts only the value it hands back.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P3)
 * @see         _functions/fn_config.php - getConfig()/setConfig() read and write through here
 * @see         _includes/sql/migrations/0040_site_copy_values.php - the table
 * @see         docs/decisions/0073-test-sites-keep-own-values-as-go2my-link-does.md
 * @see         docs/decisions/0083-settings-groups-for-test-sites.md
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilename = '';
}
if (basename($scriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// 🏷️ Which copy this is (pure on loading).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';

// ==============================================================================
// 📌 Constants
// ==============================================================================

/** @var string What the key of a value that was taken away starts with (#237). No setting, plan or price key does. */
const CUERCODE_SITE_COPY_ENDED_PREFIX = 'ended:';

/** @var string The kind of row a setting is in tblSiteCopyValues.dataKind. */
if (!defined('CUERCODE_SITE_COPY_KIND_SETTING')) {
    define('CUERCODE_SITE_COPY_KIND_SETTING', 'setting');
}

/** @var string The payment mode every test copy uses, whatever is stored (decision 0083). */
if (!defined('CUERCODE_SITE_COPY_PAYMENT_MODE')) {
    define('CUERCODE_SITE_COPY_PAYMENT_MODE', 'sandbox');
}

// ==============================================================================
// 🧠 PURE: the three groups (decision 0083)
// ==============================================================================

/**
 * 🔑 Group 'own': each test copy must have its own; never borrowed from live.
 *    (Also every key ending in "_cache" and every sso_<provider>_client_id /
 *    _client_secret, see siteCopySettingGroup().)
 *
 * @return array<int, string>
 */
function siteCopySettingOwnKeys(): array
{
    return [
        // 🌍 Addresses
        'site_url', 'dynamic_redirect_base_url', 'go2mylink_api_base_url',
        // 🔑 Keys for outside services
        'go2mylink_api_key', 'graph_tenant_id', 'graph_client_id', 'graph_client_secret',
        'turnstile_site_key', 'turnstile_secret_key', 'recaptcha_site_key', 'recaptcha_secret_key',
        'hcaptcha_site_key', 'hcaptcha_secret_key', 'link_safety_webrisk_api_key',
        'paypal_client_id', 'paypal_client_secret', 'paypal_webhook_id',
        // 💳 Payment mode (always practice money on a test copy)
        'paypal_mode',
        // 🔌 Switches
        'email_enabled', 'dynamic_qr_enabled', 'web_links_enabled',
        // 📧 #210 P6 (decision 0075): the testers this test site may email
        'test_site_email_testers',
        // 🧱 Plan §A: what the server trusts, who may call the API, debug output
        'trusted_proxy_ips', 'api_cors_allowed_origins', 'debug_mode',
    ];
}

/**
 * 🤝 Group 'shared': the same on every copy, refused on a test copy. The
 *    daily link-safety check limits and shares (the counts are shared too),
 *    the keeping periods (the clean-up runs once, on live), and the jobs'
 *    own bookkeeping rows.
 *
 * @return array<int, string>
 */
function siteCopySettingSharedKeys(): array
{
    return [
        // 🔐 #225: says every copy can read encrypted records; only live says so.
        'content_encryption_every_copy_ready',
        // 🔐 #238: must Global Admins have the second sign-in step? The accounts
        //    are shared, so a test site may not loosen it.
        'admin_second_step_required',
        // 🔢 The daily link-safety checks (decisions 0052, 0057)
        'link_check_cap_per_day', 'link_check_recheck_share_percent', 'link_check_queue_reserve_percent',
        // 🧪 Decision 0088: the test sites' share (changed on live only)
        'link_check_test_sites_share_percent',
        'link_check_allowance_trusted_per_day', 'link_check_allowance_member_per_day', 'link_check_allowance_visitor_per_day',
        // 🗑️ How long records are kept
        'email_queue_retention_days', 'email_queue_failed_retention_days', 'error_log_retention_days',
        'activity_visitor_details_retention_days', 'abuse_report_retention_days', 'abuse_report_unknown_code_retention_days',
        'link_safety_hits_retention_days', 'link_check_queue_keep_days',
        // ⏳ #236: when an API key ends, and an old one after a replacement
        'api_key_unused_months', 'api_key_overlap_days',
        // 📧 ...and who is reminded before it does, and when (only live sends these)
        'api_key_reminder_days', 'api_key_overlap_reminder_days', 'api_key_reminder_to_owner',
        'api_key_reminder_to_admins', 'api_key_reminder_admin_hours',
        // 🔁 ...and how long an app's own label for a request counts
        'api_retry_label_hours',
        // 🗓️ #232: how long codes are kept (decisions 0108 and 0109)
        'code_keep_anonymous_days', 'code_keep_account_days', 'code_keep_shortest_days',
        'code_keep_longest_days', 'code_keep_until_deleted_allowed',
        // ⌛ ...and accounts whose address was never confirmed (decision 0122)
        'unconfirmed_account_keep_days',
        // 💾 ...and their database backups (decision 0114)
        'backup_keep_days',
        // 📒 Bookkeeping written by the live jobs and the installer
        'activity_visitor_details_cleared_to', 'activity_log_scrubbed_to', 'error_log_scrubbed_to', 'seed_data_loaded',
        'activity_email_details_cleared_to', 'error_log_details_cleared_to',
        // 🚫 #210 round 25 M2: what decides that a REAL code is suspended or
        //    refused, or that a check is skipped. (Test sites cannot suspend
        //    real codes at all - decision 0078 - but these must not be
        //    loosened there either.)
        'abuse_auto_suspend_reports', 'abuse_auto_suspend_window_hours',
        'dynamic_refused_link_hosts', 'link_safety_providers',
        // 🔒 #210 round 25 M2: which human check protects the shared accounts
        //    ("none" would switch it off for sign-in and sign-up on a test site).
        'bot_protection_provider',
        // ⏳ #210 round 25 M2: the pacing of calls to Go2My.Link, which a test
        //    site using live's key shares with live.
        'go2mylink_calls_per_minute', 'go2mylink_member_reserve_per_minute', 'go2mylink_priority_reserve_per_minute',
        'go2mylink_calls_per_day', 'go2mylink_priority_reserve_per_day', 'go2mylink_stop_reserve_per_minute', 'go2mylink_stop_reserve_per_day',
        // ⏱️ #210 P6 (decision 0087 item 6): when a test site's timed jobs
        //    count as running, and when live re-checks its codes instead.
        //    Set on live, so a test site cannot loosen its own safety gate.
        'test_site_job_minute_minutes', 'test_site_job_daily_hours', 'test_site_recheck_takeover_hours',
    ];
}

/**
 * 🔒 #210 round 25 M2: group 'stricter' - limits that protect the shared
 *    data. A test site may set its own value, but the stricter of its value
 *    and live's applies. 'lower' = a lower number is stricter (most things
 *    allowed in a time); 'higher' = a higher number is stricter (waits,
 *    windows, lengths). Every limit-type setting on the settings screen is in
 *    this list, 'shared' or 'own', or named in
 *    tests/test_round25_review_fixes.php as not a limit (so a new limit
 *    cannot be forgotten).
 *
 * @return array<string, string> key => 'lower' or 'higher'
 */
function siteCopySettingStricterKeys(): array
{
    return [
        // 🤖 Human check and the no-JavaScript route (shared accounts)
        'human_check_form_ip_per_hour'          => 'lower',
        'no_script_route_ip_per_hour'           => 'lower',
        'no_script_route_email_per_day'         => 'lower',
        'no_script_route_site_per_hour'         => 'lower',
        'no_script_route_password_per_day'      => 'lower',
        // 🔑 Accounts (shared): sign-in, passwords, emailed links, admin
        'max_login_attempts'                    => 'lower',
        'lockout_duration'                      => 'higher',
        'password_min_length'                   => 'higher',
        'verification_resend_min_gap_seconds'   => 'higher',
        'verification_resend_daily_cap'         => 'lower',
        'verification_resend_ip_per_hour'       => 'lower',
        'password_reset_request_min_gap_seconds' => 'higher',
        'password_reset_request_daily_cap'      => 'lower',
        'password_reset_request_ip_per_hour'    => 'lower',
        'admin_reauth_idle_minutes'             => 'lower',
        'admin_reauth_max_minutes'              => 'lower',
        // 🔗 Dynamic codes (real codes, shared)
        'dynamic_code_changes_per_day'          => 'lower',
        'dynamic_code_pictures_per_hour'        => 'lower',
        'dynamic_scan_totals_per_hour'          => 'lower',
        'web_link_bulk_max_items'               => 'lower',
        'dynamic_code_undos_per_day'            => 'lower',
        'dynamic_code_undo_window_hours'        => 'higher',
        'dynamic_code_undos_before_cooling_off' => 'lower',
        'dynamic_code_undo_count_days'          => 'higher',
        'dynamic_code_cooling_off_days'         => 'higher',
        'dynamic_compare_per_day'               => 'lower',
        'dynamic_compare_per_run'               => 'lower',
        // 🤝 Trusted members (real members, shared)
        'link_trust_failure_limit'              => 'lower',
        'link_trust_failure_window_days'        => 'higher',
        'link_trust_waiting_max'                => 'lower',
        'link_trust_extra_live_per_day'         => 'lower',
        // 🚩 Abuse reports (shared reports table)
        'abuse_report_ip_per_hour'              => 'lower',
        'abuse_report_emails_per_hour'          => 'lower',
        'abuse_report_network_per_hour'         => 'lower',
        'abuse_report_uncounted_per_hour'       => 'lower',
        // 🖼️ Pictures (the shared server's memory and the shared upload folder)
        'logo_max_side_px'                      => 'lower',
        'picture_max_size_px'                   => 'lower',
        // 🚦 API calls without a working key (the request log is shared)
        'api_rate_limit_anonymous_per_min'      => 'lower',
        'api_rate_limit_anonymous_per_day'      => 'lower',
        'api_rate_limit_csrf_per_min'           => 'lower',
        'api_rate_limit_csrf_per_day'           => 'lower',
        'api_rate_limit_refused_key_per_min'    => 'lower',
        'api_rate_limit_refused_key_per_day'    => 'lower',
    ];
}

/**
 * 🔒 Which of two values of a 'stricter' setting applies: 'copy' or 'live'.
 *    Live wins whenever the two cannot be compared as numbers, and when live
 *    has no saved value (its code default then applies on the test site
 *    too: the test site's value cannot be compared with it here). PURE.
 *
 * @param string      $direction 'lower' or 'higher'
 * @param string|null $live      Live's stored value (null = no row)
 * @param string|null $own       The test copy's stored value
 * @return string
 */
function siteCopyStricterPick(string $direction, ?string $live, ?string $own): string
{
    if ($live === null || $own === null || !is_numeric(trim($live)) || !is_numeric(trim($own))) {
        return 'live';
    }

    $liveNumber = (float) trim($live);
    $ownNumber  = (float) trim($own);
    if ($direction === 'higher') {
        if ($ownNumber > $liveNumber) {
            return 'copy';
        }
        return 'live';
    }
    if ($ownNumber < $liveNumber) {
        return 'copy';
    }

    return 'live';
}

/**
 * 🔤 #210 round 25 Info: is this a setting key a test copy may store? Lower
 *    case letters, digits and underscores only, as every real key is. The
 *    database compares keys without regard to capitals, so "SITE_URL" would
 *    stand in for site_url while the groups (exact text) would call it a
 *    'follow' setting. PURE.
 *
 * @param string $key
 * @return bool
 */
function siteCopySettingKeyIsValid(string $key): bool
{
    return preg_match('/^[a-z][a-z0-9_]{0,99}$/D', $key) === 1;
}

/**
 * 🗂️ Which group a setting is in: 'own', 'shared' or 'follow'. PURE.
 *
 * @param string $key Setting key
 * @return string
 */
function siteCopySettingGroup(string $key): string
{
    if (in_array($key, siteCopySettingSharedKeys(), true)) {
        return 'shared';
    }

    if (isset(siteCopySettingStricterKeys()[$key])) {
        return 'stricter';
    }

    if (
        in_array($key, siteCopySettingOwnKeys(), true)
        || str_ends_with($key, '_cache')
        || preg_match('/^sso_[a-z0-9]{1,30}_client_(?:id|secret)$/D', $key) === 1
    ) {
        return 'own';
    }

    return 'follow';
}

/**
 * 💳 A value a test copy always uses, whatever is stored: the payment mode
 *    is always practice money (decision 0083). Null = none. PURE.
 *
 * @param string $key Setting key
 * @return string|null
 */
function siteCopySettingForcedValue(string $key): ?string
{
    if ($key === 'paypal_mode') {
        return CUERCODE_SITE_COPY_PAYMENT_MODE;
    }

    return null;
}

/**
 * 🧾 The key an admin change-log row carries: the setting key itself on live
 *    (exactly as before), "<copy>:<key>" on a test copy. So the log names the
 *    copy, and a test copy's "Test connection" or change never counts for
 *    live's dynamic-code switch (or the other way round). PURE.
 *
 * @param string      $key  Setting key, or a test's name such as go2mylink_connection
 * @param string|null $copy null = this copy
 * @return string
 */
function siteCopyAuditKey(string $key, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (siteCopyIsTest($copy)) {
        return $copy . ':' . $key;
    }

    return $key;
}

/**
 * 🔌 #210 part 2: does this copy use "off" for this setting instead of the
 *    caller's default? True on a test copy, and on a copy that cannot tell
 *    which copy it is (decision 0085), for an 'own' setting. A code
 *    default is live's (the production Go2My.Link address, the live short
 *    domain, the live website address, CORS "*" ...), and an 'own' setting is
 *    never borrowed from live, so on a test copy an own setting it has not
 *    set (or cannot read) is off: empty text, 0, false or an empty list.
 *
 * @param string      $key  Setting key
 * @param string|null $copy null = this copy
 * @return bool
 */
function siteCopySettingDefaultIsOff(string $key, ?string $copy = null): bool
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    // ❓ Decision 0085: a copy that cannot tell which copy it is uses no
    //    own setting either (only the live copy uses live's own settings).
    return $copy !== 'live' && siteCopySettingGroup($key) === 'own';
}

/**
 * 🔌 #210 part 2: a live address the code falls back to when a setting is
 *    empty: the address itself on live only; '' on a test copy and on a
 *    copy that cannot tell which copy it is (decision 0085: it uses none of
 *    live's own addresses) - so no code default ever points anything but the
 *    live copy at the production site or service.
 *
 * @param string      $liveDefault The address live falls back to
 * @param string|null $copy        null = this copy
 * @return string
 */
function siteCopyLiveFallback(string $liveDefault, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if ($copy !== 'live') {
        return '';
    }

    return $liveDefault;
}

/**
 * 🌐 Decision 0085: may this copy call an outside service (Go2My.Link,
 *    Google, a human-check provider, a sign-in provider, PayPal, Microsoft)?
 *    '' = yes; otherwise one plain sentence for the logs and admin screens.
 *
 *    Only a copy that cannot tell which copy it is is refused: it calls
 *    nothing until its marker is fixed. (Its 'own' settings - every key and
 *    address - are already off, see siteCopySettingDefaultIsOff(); this is
 *    the second lock, checked by every function that opens a connection.
 *    tests/test_site_copy_unknown.php fails when a function in _functions/
 *    opens one without asking here, so a future payment call cannot forget.)
 *
 * @param string      $service The service, as people say it ("Go2My.Link", "Microsoft"...)
 * @param string|null $copy    null = this copy
 * @return string
 */
function siteCopyOutsideCallRefusal(string $service, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (siteCopyIsKnown($copy)) {
        return '';
    }

    return 'Nothing was sent to ' . $service . ', because ' . siteCopyUnknownAdvice();
}

// ==============================================================================
// 🏷️ Which copy this layer acts for
// ==============================================================================

/**
 * 🧪 Tests only: act as another copy for the rest of this run (null = stop).
 *    Ignored anywhere but PHP's command line, so a web request can never use
 *    it; the site's own code never calls it.
 *
 * @param string|null $copy 'live', 'alpha', 'beta', 'rc', 'unknown' or null
 * @return void
 */
function siteCopyValuesPretend(?string $copy): void
{
    if (PHP_SAPI !== 'cli') {
        return;
    }

    siteCopyValuesPretendStore('set', $copy);
}

/**
 * 🗃️ The one place the pretend copy is kept (see siteCopyValuesPretend()).
 *
 * @param string      $op   'get' or 'set'
 * @param string|null $copy For 'set'
 * @return string|null
 */
function siteCopyValuesPretendStore(string $op, ?string $copy = null): ?string
{
    static $pretend = null;

    if ($op === 'set') {
        $pretend = $copy;
    }

    return $pretend;
}

/**
 * 🏷️ The copy settings are read and written for: siteCopyCurrent(), unless
 *    a command-line test pretends otherwise.
 *
 * @return string
 */
function siteCopyValuesCopy(): string
{
    $pretend = siteCopyValuesPretendStore('get');
    if (PHP_SAPI === 'cli' && is_string($pretend)) {
        return $pretend;
    }

    return siteCopyCurrent();
}

// ==============================================================================
// 🗄️ DATABASE: reading a test copy's rows
// ==============================================================================

/**
 * 🩺 What a failed read means: 'missing' (error 1146, the table is not there:
 *    upgrade 0040 not applied) or 'unreadable' (anything else). PURE apart
 *    from the log.
 *
 * @param \Throwable $error
 * @return string
 */
function siteCopyValuesErrorState(\Throwable $error): string
{
    if ($error instanceof \mysqli_sql_exception && (int) $error->getCode() === 1146) {
        return 'missing';
    }

    if (function_exists('logError')) {
        logError('error', 'A test copy could not read its own settings (tblSiteCopyValues)', get_class($error));
    }

    return 'unreadable';
}

/**
 * 📥 Read a test copy's rows of one kind from the database, fresh.
 *
 * @param string             $copy      A test copy ('alpha', 'beta' or 'rc')
 * @param array<int, string> $keys      Only these keys ([] = all of them)
 * @param bool               $forUpdate Lock the rows (inside a transaction)
 * @param string             $kind      dataKind: 'setting' (the default), or
 *                                      'plan' / 'price' (fn_site_copy_plans.php)
 * @return array{state: string, rows: array<string, array<string, mixed>>}
 *         state: 'ready', 'missing' or 'unreadable'; rows: key => valueText, valueType, isEncrypted, updatedAt
 */
function siteCopyValuesReadRows(string $copy, array $keys = [], bool $forUpdate = false, string $kind = CUERCODE_SITE_COPY_KIND_SETTING): array
{
    if (!siteCopyIsTest($copy) || !function_exists('dbQuery')) {
        return ['state' => 'unreadable', 'rows' => []];
    }

    // 🚫 #237: values that were taken away again are kept under another key.
    $sql    = 'SELECT `rowKey`, `valueText`, `valueType`, `isEncrypted`, `updatedAt` FROM `tblSiteCopyValues` WHERE `siteCopy` = ? AND `dataKind` = ?'
        . " AND `rowKey` NOT LIKE '" . CUERCODE_SITE_COPY_ENDED_PREFIX . "%'";
    $types  = 'ss';
    $params = [$copy, $kind];
    if ($keys !== []) {
        // The placeholder list is built from the NUMBER of keys only.
        $sql   .= ' AND `rowKey` IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')';
        $types .= str_repeat('s', count($keys));
        $params = array_merge($params, array_values($keys));
    }
    // 🔒 Fixed text, never built from input.
    $sql .= ' ORDER BY `rowKey`';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $rows = [];
    try {
        $stmt   = dbQuery($sql, $types, $params);
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $rows[(string) $row['rowKey']] = [
                'valueText'   => $row['valueText'],
                'valueType'   => (string) $row['valueType'],
                'isEncrypted' => (int) $row['isEncrypted'],
                'updatedAt'   => $row['updatedAt'],
            ];
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return ['state' => siteCopyValuesErrorState($e), 'rows' => []];
    }

    return ['state' => 'ready', 'rows' => $rows];
}

/**
 * 📥 This copy's setting rows, read once per request ($forget drops what was
 *    read, after a save). Live and unknown copies never query anything.
 *
 * @param bool $forget True to read again next time
 * @return array{state: string, rows: array<string, array<string, mixed>>} state: 'not_test', 'ready', 'missing' or 'unreadable'
 */
function siteCopyValuesLoad(bool $forget = false): array
{
    static $loaded = [];

    if ($forget) {
        $loaded = [];
        return ['state' => 'not_test', 'rows' => []];
    }

    $copy = siteCopyValuesCopy();
    if (!siteCopyIsTest($copy)) {
        return ['state' => 'not_test', 'rows' => []];
    }

    if (!isset($loaded[$copy])) {
        $loaded[$copy] = siteCopyValuesReadRows($copy);
    }

    return $loaded[$copy];
}

/**
 * 🩺 On a test copy: '' when its own settings can be read, otherwise
 *    'missing' or 'unreadable'. Always '' on live and unknown copies.
 *
 * @return string
 */
function siteCopyValuesProblem(): string
{
    $state = siteCopyValuesLoad()['state'];
    if ($state === 'missing' || $state === 'unreadable') {
        return $state;
    }

    return '';
}

/**
 * 📣 The red banner for a test copy's admins when its own settings cannot be
 *    read (Go2My.Link D-071). '' when there is nothing to say.
 *
 * @return string
 */
function siteCopyValuesBanner(): string
{
    $problem = siteCopyValuesProblem();
    if ($problem === '') {
        return '';
    }

    $why = 'its settings table could not be read just now (details are in the error log)';
    if ($problem === 'missing') {
        $why = 'database upgrade 0040 (test sites keep their own settings) has not been applied yet';
    }

    return 'This ' . siteCopyLabel(siteCopyValuesCopy()) . ' test site cannot read its own settings: ' . $why . '. '
        . 'It is showing the live site\'s settings, except its own addresses, keys, payment mode and on/off switches, which stay unset (so email, '
        . 'dynamic codes and the outside services are off here), and nothing can be saved on this test site until this is fixed.';
}

// ==============================================================================
// 🧠 PURE: which value a copy uses
// ==============================================================================

/**
 * 🧠 The row a copy uses for one setting. PURE: the live row and this copy's
 *    rows are handed in.
 *
 *   live                    → the live row ('live');
 *   unknown copy, 'own'     → nothing ('unset': decision 0085, none of
 *                             live's addresses, keys or switches);
 *   unknown copy, any other → the live row ('live');
 *   'shared'                → the live row ('live');
 *   payment mode            → practice money ('forced');
 *   this copy has a value   → its value ('copy'): encrypted when it says so;
 *                             read as the live row's type when live has one;
 *   'own', no value here    → nothing ('unset': never borrowed);
 *   'follow', no value here → the live row ('live').
 *
 * @param string                $key      Setting key
 * @param array<string, mixed>|null $liveRow  The tblSettings row (settingValue, settingType, isSensitive...) or null
 * @param string                $copy     The copy asking
 * @param array<string, array<string, mixed>> $copyRows This copy's rows (siteCopyValuesReadRows()['rows'])
 * @return array{source: string, group: string, row: array<string, mixed>|null}
 */
function siteCopySettingResolve(string $key, ?array $liveRow, string $copy, array $copyRows): array
{
    $group = siteCopySettingGroup($key);

    // ❓ Decision 0085: an unknown copy uses no 'own' setting (never live's).
    if ($copy !== 'live' && !siteCopyIsTest($copy) && $group === 'own') {
        return ['source' => 'unset', 'group' => $group, 'row' => null];
    }

    if (!siteCopyIsTest($copy) || $group === 'shared') {
        return ['source' => 'live', 'group' => $group, 'row' => $liveRow];
    }

    $liveType = '';
    if (is_array($liveRow) && isset($liveRow['settingType'])) {
        $liveType = (string) $liveRow['settingType'];
    }

    $forced = siteCopySettingForcedValue($key);
    if ($forced !== null) {
        $type = 'string';
        if ($liveType !== '') {
            $type = $liveType;
        }
        return [
            'source' => 'forced',
            'group'  => $group,
            'row'    => ['settingValue' => $forced, 'settingType' => $type, 'isSensitive' => 0, 'isEditable' => 1, 'updatedAt' => null],
        ];
    }

    if (isset($copyRows[$key])) {
        $own  = $copyRows[$key];
        $type = (string) $own['valueType'];
        if ($liveType !== '') {
            $type = $liveType;
        }
        $isEditable = 1;
        if (is_array($liveRow) && isset($liveRow['isEditable'])) {
            $isEditable = (int) $liveRow['isEditable'];
        }
        $ownRow = [
            'settingValue' => $own['valueText'],
            'settingType'  => $type,
            'isSensitive'  => (int) $own['isEncrypted'],
            'isEditable'   => $isEditable,
            'updatedAt'    => $own['updatedAt'],
        ];

        // 🔒 #210 round 25 M2: a protecting limit - the stricter value applies.
        //    'ownRow' tells the settings screen what the test site saved.
        if ($group === 'stricter') {
            $liveValue = null;
            if (is_array($liveRow) && isset($liveRow['settingValue'])) {
                $liveValue = (string) $liveRow['settingValue'];
            }
            $ownValue = null;
            if ($own['valueText'] !== null) {
                $ownValue = (string) $own['valueText'];
            }
            if (siteCopyStricterPick(siteCopySettingStricterKeys()[$key], $liveValue, $ownValue) === 'copy') {
                return ['source' => 'copy', 'group' => $group, 'row' => $ownRow, 'ownRow' => $ownRow];
            }
            return ['source' => 'live', 'group' => $group, 'row' => $liveRow, 'ownRow' => $ownRow];
        }

        return [
            'source' => 'copy',
            'group'  => $group,
            'row'    => $ownRow,
        ];
    }

    if ($group === 'own') {
        return ['source' => 'unset', 'group' => $group, 'row' => null];
    }

    return ['source' => 'live', 'group' => $group, 'row' => $liveRow];
}

/**
 * 🔁 siteCopySettingResolve() for the copy this request runs as, with its
 *    rows read once per request. On live it returns the live row at once;
 *    an unknown copy reads nothing either (its 'own' settings are unset,
 *    decision 0085).
 *
 * @param string                    $key
 * @param array<string, mixed>|null $liveRow
 * @return array{source: string, group: string, row: array<string, mixed>|null}
 */
function siteCopySettingEffective(string $key, ?array $liveRow): array
{
    $copy = siteCopyValuesCopy();
    if ($copy === 'live') {
        return ['source' => 'live', 'group' => siteCopySettingGroup($key), 'row' => $liveRow];
    }
    if (!siteCopyIsTest($copy)) {
        return siteCopySettingResolve($key, $liveRow, $copy, []);
    }

    return siteCopySettingResolve($key, $liveRow, $copy, siteCopyValuesLoad()['rows']);
}

// ==============================================================================
// 👥 Actions on real members' codes, reports and trust (decision 0078)
// ==============================================================================

/**
 * 👥 #210 round 25 M2, P8: may this copy act on this member's codes,
 *    abuse reports, trust or limits? '' = yes (live, and a copy that cannot
 *    tell which copy it is, whose saves are refused elsewhere); otherwise the
 *    plain reason.
 *
 *    Decision 0078: on a test site these actions work only for accounts a
 *    Global Admin has marked as test accounts (upgrade 0043, set on live):
 *    suspending or lifting a code, settling an abuse report, granting or
 *    removing trust, closing a review flag, ending a cooling-off, the
 *    held-code actions and one person's own limit. With no member named (or
 *    one that cannot be read) a test site refuses.
 *
 * @param string|null $copy         null = this copy
 * @param int|null    $targetUserID The member acted on (null = none known)
 * @return string
 */
function siteCopyMemberActionRefusal(?string $copy = null, ?int $targetUserID = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    $target = null;
    if ($targetUserID !== null) {
        $target = siteCopyAccountFacts($targetUserID);
    }

    return siteCopyMemberActionRefusalFor($copy, $target);
}

// ==============================================================================
// 💾 Saving on a test copy
// ==============================================================================

/**
 * 🚦 May this copy save this setting? '' = yes, otherwise the plain reason.
 *
 *   - unknown copy: never (siteCopySaveRefusal());
 *   - live: always (as before);
 *   - test copy: not while its own settings cannot be read; never a 'shared'
 *     setting; the payment mode only as practice money.
 *
 * @param string      $key   Setting key ('' = only the copy-wide checks)
 * @param string|null $value The value about to be saved (for the payment mode), null = not known
 * @param string|null $copy  null = this copy
 * @return string
 */
function siteCopySettingSaveRefusal(string $key = '', ?string $value = null, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (!siteCopyIsKnown($copy)) {
        return siteCopySaveRefusal($copy);
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    if (siteCopyValuesProblem() !== '') {
        return 'Nothing was saved: ' . siteCopyValuesBanner();
    }

    if ($key !== '' && siteCopySettingGroup($key) === 'shared') {
        return 'This setting is shared by the live site and every test site, so it can only be changed on the live site (decision 0083).';
    }

    $forced = siteCopySettingForcedValue($key);
    if ($forced !== null && $value !== null && $value !== $forced) {
        return 'A test site always uses PayPal\'s practice money ("' . $forced . '"), so nothing was saved (decision 0083).';
    }

    return '';
}

/**
 * 💾 Store a test copy's own value for one setting (called by setConfig()).
 *    The value arrives ready to store: a secret's ($encrypted) is already
 *    encrypted, unless it is empty (removed).
 *    Uses the request's database connection, so inside an admin save's
 *    transaction it is part of that transaction.
 *
 * @param string      $key        Setting key
 * @param string|null $storeValue What to store (ciphertext when $encrypted)
 * @param string      $type       How to read it (string, integer, boolean, json...)
 * @param bool        $encrypted  Whether this is a secret (its value, when not empty, is encrypted)
 * @return bool False when refused or not saved
 */
function siteCopySettingWrite(string $key, #[\SensitiveParameter] ?string $storeValue, string $type, bool $encrypted): bool
{
    $copy = siteCopyValuesCopy();
    if (!siteCopyIsTest($copy) || !siteCopySettingKeyIsValid($key) || !function_exists('dbQuery')) {
        return false;
    }

    // 🚦 Shared settings, the payment mode and an unreadable table are refused
    //    here too, whatever called (a value is never checked when encrypted).
    $checkValue = null;
    if (!$encrypted) {
        $checkValue = $storeValue;
    }
    if (siteCopySettingSaveRefusal($key, $checkValue, $copy) !== '') {
        return false;
    }

    $isEncrypted = 0;
    if ($encrypted) {
        $isEncrypted = 1;
    }

    try {
        $stmt = dbQuery(
            'INSERT INTO `tblSiteCopyValues` (`siteCopy`, `dataKind`, `rowKey`, `valueText`, `valueType`, `isEncrypted`) VALUES (?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `valueText` = ?, `valueType` = ?, `isEncrypted` = ?',
            'sssssissi',
            [$copy, CUERCODE_SITE_COPY_KIND_SETTING, $key, $storeValue, $type, $isEncrypted, $storeValue, $type, $isEncrypted]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        siteCopyValuesErrorState($e);
        return false;
    } finally {
        siteCopyValuesLoad(true);
    }

    return true;
}

/**
 * ↩️ Take away one of a test copy's own values. The record stays under another
 *    key ("ended:<number>:<key>"), which no reader asks for, so the copy
 *    follows live again (#237); a secret in it is emptied. A missing one is
 *    fine. A database error throws.
 *
 * @param string $copy
 * @param string $kind   dataKind: a setting, plan or price
 * @param string $rowKey
 * @return void
 */
function siteCopyValueEnd(string $copy, string $kind, string $rowKey): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
    $date = '';
    if (recordColumnReady('tblSiteCopyValues', 'removedAt') === true) {
        $date = '`removedAt` = NOW(), ';
    }

    $stmt = dbQuery(
        'UPDATE `tblSiteCopyValues` SET ' . $date . '`valueText` = CASE WHEN `isEncrypted` = 1 THEN NULL ELSE `valueText` END, '
        . "`rowKey` = CONCAT('" . CUERCODE_SITE_COPY_ENDED_PREFIX . "', `siteCopyValueID`, ':', LEFT(`rowKey`, 200)) "
        . 'WHERE `siteCopy` = ? AND `dataKind` = ? AND `rowKey` = ?',
        'sss',
        [$copy, $kind, $rowKey]
    );
    $stmt->close();
}

/**
 * ↩️ Remove a test copy's own value, so it follows live again (or, for an
 *    'own' setting, is unset again). A missing row is fine.
 *
 * @param string $key Setting key
 * @return bool
 */
function siteCopySettingRemove(string $key): bool
{
    $copy = siteCopyValuesCopy();
    if (!siteCopyIsTest($copy) || !siteCopySettingKeyIsValid($key) || !function_exists('dbQuery')) {
        return false;
    }

    try {
        siteCopyValueEnd($copy, CUERCODE_SITE_COPY_KIND_SETTING, $key);
    } catch (\Throwable $e) {
        siteCopyValuesErrorState($e);
        return false;
    } finally {
        siteCopyValuesLoad(true);
    }

    if (function_exists('clearConfigCache')) {
        clearConfigCache($key);
    }

    return true;
}

// 🧪 #210 P8: test accounts and testers (siteCopyAccountFacts(), the rules).
//    Loaded last: it needs only fn_site_copy.php, and is pure on loading.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_accounts.php';
