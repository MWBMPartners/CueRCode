<?php
/**
 * ==============================================================================
 * 📣 CueRCode - Abuse reports: how a reporter is counted (WP4a, #164)
 * ==============================================================================
 *
 * Path: _functions/fn_abuse_reports.php
 *
 * WHAT THIS IS (plain English):
 *   A dynamic code is suspended automatically when 3 DIFFERENT people report
 *   it within 24 hours (owner answer O-4, decision 0034; both numbers are
 *   Global Admin settings). tblAbuseReports (upgrade 0007) never stores a
 *   reporter's internet address. It stores this keyed hash of it instead,
 *   so reports can be counted per person without keeping the address:
 *     - an IPv6 address counts as its whole /64 network (one home or phone
 *       connection is normally given a /64), and an IPv4 address written in
 *       IPv6 form counts as that IPv4 address - the same rule as every other
 *       per-visitor limit (clientAddressCountingKey(), #177);
 *     - the hash is keyed with a key made from ENCRYPTION_KEY, so someone who
 *       only has the database cannot check it against a list of addresses.
 *       Without ENCRYPTION_KEY it refuses to work (review L4): a fallback key
 *       written in this file would be public, and every IPv4 hash could then
 *       be reversed in minutes.
 *   Decision 0046: 12 months (a Global Admin setting) after a report is
 *   dealt with, its email, description and this hash are removed by the
 *   cron clean-up (clearOldAbuseReportDetails() in fn_email.php).
 *   The reporter's email, when given, is stored with the site's existing
 *   encryptValue() (AES-256-GCM, HKDF, its own salt) - nothing new here.
 *
 *   WP4f (#169) adds the rest, below: the public report form's checks, the
 *   wider-network fingerprint, the counting, the automatic suspension, the
 *   emails, and what the admin screen /admin/abuse/ needs.
 *
 * HOW "3 DIFFERENT PEOPLE IN 24 HOURS" IS COUNTED (decision 0034; both
 * numbers are Global Admin settings), and why it is hard for ONE person with
 * many internet addresses to do it alone:
 *   1. only a report that PASSED the human check counts; a report sent
 *      without it - no JavaScript, the provider unreachable, or the check
 *      switched off or not set up (decision 0048) - is kept, emailed and
 *      read by a person, but never counted (countedForSuspension, upgrade
 *      0008; abuseReportCheckOutcome());
 *   2. the reports must come from that many different addresses (an IPv6
 *      address counts as its /64) AND that many different wider networks
 *      (an IPv4 /24, an IPv6 /48), so addresses from one provider's block
 *      count once;
 *   3. each address may send only a few reports an hour (abuse_report_ip_per_hour,
 *      5 by default, counted per /64 like every other form, before the human
 *      check is asked);
 *   4. reports an admin has dismissed never count again, and when an admin
 *      lifts a suspension NO report made up to then counts again, whatever
 *      its status (tblQRRedirects.reportsCountAfterID, upgrade 0009; #183
 *      Medium 1) - so one repeat report can never undo the admin's decision.
 *      Reports that arrive while the lift is being made still count, and the
 *      code is counted again as soon as the lift is done (Medium 2).
 *   Nothing is counted more aggressively than decision 0034 says: the number
 *   and the window are the owner's (3 in 24 hours by default).
 *
 * WHAT THE REPORTER IS TOLD: always the same thank-you, after at least the
 * same time, whether or not the code exists, whatever it points at, and
 * whether or not it was suspended - the form never reveals a code's
 * existence or its destination.
 *
 * Loading this file defines functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.1.0
 * @since       2026-11-28 (WP4a, #164; WP4f, #169)
 * @see         _includes/sql/migrations/0007_dynamic_qr_go2mylink.php - tblAbuseReports
 * @see         _includes/sql/migrations/0008_link_safety_and_takedown.php - reporterNetworkHash, countedForSuspension
 * @see         _functions/fn_dynamic_qr_takedown.php - dynamicQrSuspend()
 * @see         public_html/report/index.php - the public form
 * @see         public_html/admin/abuse/index.php - the admin screen
 * @see         _functions/fn_client_ip.php - clientAddressCountingKey()
 * @see         _functions/fn_encryption.php - encryptValue()
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $abuseReportsScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $abuseReportsScriptFilename = '';
}
if (basename($abuseReportsScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($abuseReportsScriptFilename);

// 🏷️ #210 P4: siteCopyRowTag() - every report says which copy of the site it
//    was made on (upgrade 0042). Pure on loading.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
// 🔐 Decision 0132: kinds of link, and encrypted addresses (upgrade 0065).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';

// 🌍 The one counting rule for visitor addresses (pure on loading).
if (!function_exists('clientAddressCountingKey')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_client_ip.php';
}

/**
 * 🔑 The site's key for abuseReporterAddressHash(): made from ENCRYPTION_KEY
 *    with its own label, so it is different from every other keyed hash.
 *
 * @return string
 * @throws \RuntimeException When ENCRYPTION_KEY is missing or empty: no report
 *                           may be stored then (review L4)
 */
function abuseReporterHashKey(): string
{
    if (defined('ENCRYPTION_KEY') && is_string(ENCRYPTION_KEY) && ENCRYPTION_KEY !== '') {
        return hash_hmac('sha256', 'cuercode-abuse-reporter', ENCRYPTION_KEY);
    }

    throw new \RuntimeException('ENCRYPTION_KEY is not set, so an abuse report cannot be counted or stored.');
}

/**
 * 🔐 The keyed hash a reporter is counted under (tblAbuseReports.reporterAddressHash).
 *    PURE when $key is given.
 *
 * @param string $ip  getClientIP()
 * @param string $key '' = the site's own key
 * @return string 64 hex characters
 * @throws \RuntimeException When the site's own key is needed and ENCRYPTION_KEY is missing
 */
function abuseReporterAddressHash(string $ip, #[\SensitiveParameter] string $key = ''): string
{
    if ($key === '') {
        $key = abuseReporterHashKey();
    }

    return hash_hmac('sha256', clientAddressCountingKey($ip), $key);
}

// ==============================================================================
// 🔧 WP4f (#169): constants
// ==============================================================================

/** @var string The request-log endpoint name the per-address report limit counts under. */
if (!defined('CUERCODE_ABUSE_REPORT_ENDPOINT')) {
    define('CUERCODE_ABUSE_REPORT_ENDPOINT', 'abuse_report');
}

/** @var int Longest description a reporter may write. */
if (!defined('CUERCODE_ABUSE_DETAILS_MAX')) {
    define('CUERCODE_ABUSE_DETAILS_MAX', 2000);
}

/** @var int Microseconds every report answer takes at least (so timing never shows whether a code exists). */
if (!defined('CUERCODE_ABUSE_REPORT_MIN_MICROSECONDS')) {
    define('CUERCODE_ABUSE_REPORT_MIN_MICROSECONDS', 400000);
}

/** @var string tblSettings key - reports one visitor address may send in an hour (no seeded row). */
if (!defined('CUERCODE_SETTING_ABUSE_REPORT_IP_PER_HOUR')) {
    define('CUERCODE_SETTING_ABUSE_REPORT_IP_PER_HOUR', 'abuse_report_ip_per_hour');
}

/** @var string tblSettings key - report emails the abuse mailbox gets in an hour at most (no seeded row). */
if (!defined('CUERCODE_SETTING_ABUSE_REPORT_EMAILS_PER_HOUR')) {
    define('CUERCODE_SETTING_ABUSE_REPORT_EMAILS_PER_HOUR', 'abuse_report_emails_per_hour');
}

/** @var string tblSettings key - reports stored from one wider network (IPv4 /24, IPv6 /48) in an hour (no seeded row; #183 Medium 6). */
if (!defined('CUERCODE_SETTING_ABUSE_REPORT_NETWORK_PER_HOUR')) {
    define('CUERCODE_SETTING_ABUSE_REPORT_NETWORK_PER_HOUR', 'abuse_report_network_per_hour');
}

/**
 * @var string tblSettings key (no seeded row; #183 Medium 6). Round-ten review,
 * Medium 1 (#186): it now caps only reports that name NO code here, stored
 * site-wide in an hour. A report about a real code is always kept, whether or
 * not it passed the human check. (The key keeps its first name so a value an
 * admin saved still applies.)
 */
if (!defined('CUERCODE_SETTING_ABUSE_REPORT_UNCOUNTED_PER_HOUR')) {
    define('CUERCODE_SETTING_ABUSE_REPORT_UNCOUNTED_PER_HOUR', 'abuse_report_uncounted_per_hour');
}

/** @var array<int, string> The words tblAbuseReports.status may hold. */
if (!defined('CUERCODE_ABUSE_STATUSES')) {
    define('CUERCODE_ABUSE_STATUSES', ['new', 'reviewing', 'actioned', 'dismissed']);
}

/** @var int How many reports of one code the admin screen opens the kept address of: the first half of this number and the last half (decision 0137). */
if (!defined('CUERCODE_ABUSE_ADDRESSES_PER_CODE')) {
    define('CUERCODE_ABUSE_ADDRESSES_PER_CODE', 500);
}

// ==============================================================================
// 🧠 PURE: the form, the fingerprints, the rule
// ==============================================================================

/**
 * 🏷️ The kinds of harm a reporter can choose, in plain words. PURE.
 *
 * @return array<string, string> word => words shown
 */
function abuseReportCategories(): array
{
    return [
        'phishing' => 'It asks for passwords, bank or card details (phishing)',
        'malware'  => 'It downloads or installs harmful software (malware)',
        'scam'     => 'It is a scam or a fraud',
        'illegal'  => 'It shows illegal content',
        'other'    => 'Something else',
    ];
}

/**
 * 🌐 The wider network a reporter's address belongs to: an IPv4 address's
 *    /24 ("198.51.100.0/24"), an IPv6 address's /48 ("2001:db8:1::/48").
 *    Addresses from one provider's block count as one network. PURE.
 *
 * @param string $ip getClientIP()
 * @return string
 */
function abuseReporterNetworkKey(string $ip): string
{
    $counted = clientAddressCountingKey($ip);

    if (filter_var($counted, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $parts = explode('.', $counted);
        return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
    }

    $address = $counted;
    if (str_ends_with($address, '/64')) {
        $address = substr($address, 0, -3);
    }
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $packed = inet_pton($address);
        if ($packed !== false && strlen($packed) === 16) {
            $network = inet_ntop(substr($packed, 0, 6) . str_repeat("\x00", 10));
            if ($network !== false) {
                return $network . '/48';
            }
        }
    }

    return 'other:' . $counted;
}

/**
 * 🔐 The keyed hash a reporter's wider network is counted under
 *    (tblAbuseReports.reporterNetworkHash). PURE when $key is given.
 *
 * @param string $ip
 * @param string $key '' = the site's own key
 * @return string 64 hex characters
 */
function abuseReporterNetworkHash(string $ip, #[\SensitiveParameter] string $key = ''): string
{
    if ($key === '') {
        $key = abuseReporterHashKey();
    }

    return hash_hmac('sha256', 'network|' . abuseReporterNetworkKey($ip), $key);
}

/**
 * 🧯 What a reporter wrote, with every web address in it written so a mail
 *    program does not turn it into a link ("defanged", #183 Info 2):
 *    https[:]//evil[.]example/login, www[.]bad-site[.]co[.]uk. For the
 *    abuse-mailbox email only; the stored text is unchanged. PURE.
 *
 * @param string $text
 * @return string
 */
function abuseReportDefangText(string $text): string
{
    $text = (string) preg_replace('~\b([a-z][a-z0-9+.\-]*)://~i', '$1[:]//', $text);

    $defang = static function (array $match): string {
        return str_replace('.', '[.]', $match[0]);
    };

    // 🔢 #186 Info 2: a bare IPv4 address ("1.2.3.4/x") too - some mail
    //    programs turn those into links as well. Four dotted numbers only, so
    //    "3.5 times" is left alone.
    $text = (string) preg_replace_callback('~\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b~', $defang, $text);

    return (string) preg_replace_callback(
        '~\b(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\b~i',
        $defang,
        $text
    );
}

/**
 * 🔤 The short code in what a reporter typed: the code alone ("Ab3dE9x"),
 *    or the printed address ("QRmy.Link/Ab3dE9x", "https://alpha.qrmy.link/Ab3dE9x").
 *    '' when it is neither. PURE.
 *
 * @param string $typed
 * @return string
 */
function abuseReportCodeFromText(string $typed): string
{
    $typed = trim($typed);
    if ($typed === '' || strlen($typed) > 300) {
        return '';
    }

    if (preg_match('/^[A-Za-z0-9_-]{3,50}$/D', $typed) === 1) {
        if (function_exists('go2mylinkCodeIsAllowed') && !go2mylinkCodeIsAllowed($typed)) {
            return '';
        }
        return $typed;
    }

    $address = $typed;
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) !== 1) {
        $address = 'https://' . $address;
    }
    $host = parse_url($address, PHP_URL_HOST);
    $path = parse_url($address, PHP_URL_PATH);
    if (!is_string($host) || !is_string($path)) {
        return '';
    }
    $host = strtolower(rtrim($host, '.'));
    if ($host !== 'qrmy.link' && !str_ends_with($host, '.qrmy.link')) {
        return '';
    }

    $code = trim($path, '/');

    return abuseReportCodeFromText($code);
}

/**
 * ✅ Check what a reporter sent. Shapes only - nothing here looks anything up,
 *    so an answer never depends on whether a code exists. PURE.
 *
 * @param array<string, mixed> $post $_POST
 * @return array{ok: bool, errors: array<string, string>, code: string, category: string, details: string, email: string}
 */
function abuseReportCheckInput(array $post): array
{
    $text = static function (string $name) use ($post): string {
        if (isset($post[$name]) && is_string($post[$name])) {
            return $post[$name];
        }
        return '';
    };

    $errors = [];

    $code = abuseReportCodeFromText($text('code'));
    if ($code === '') {
        $errors['code'] = 'Type the address printed with the QR code, for example QRmy.Link/Ab3dE9x, or just the code after the slash.';
    }

    $category = $text('category');
    if (!array_key_exists($category, abuseReportCategories())) {
        $errors['category'] = 'Choose what is wrong with the page the code leads to.';
        $category = '';
    }

    $details = trim(str_replace("\r\n", "\n", $text('details')));
    // 🔤 #183 Info 1: as for suspension notes, no invisible or text-reversing
    //    characters (for example U+202E), which could make what an admin
    //    reads differ from what was written. Line breaks are fine.
    if (preg_match('//u', $details) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $details) === 1 || preg_match('/[\p{Cf}\x{2028}\x{2029}]/u', $details) === 1) {
        $errors['details'] = 'The description contains characters that are not plain text.';
        $details = '';
    } elseif (mb_strlen($details, 'UTF-8') > CUERCODE_ABUSE_DETAILS_MAX) {
        $errors['details'] = 'Please keep the description to ' . number_format(CUERCODE_ABUSE_DETAILS_MAX) . ' characters.';
    } elseif ($category === 'other' && mb_strlen($details, 'UTF-8') < 10) {
        $errors['details'] = 'Please describe what is wrong (at least a few words) when you choose "Something else".';
    }

    $email = trim($text('email'));
    if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        $errors['email'] = 'Type a full email address, or leave it empty.';
    }

    return ['ok' => ($errors === []), 'errors' => $errors, 'code' => $code, 'category' => $category, 'details' => $details, 'email' => $email];
}

/**
 * 🧮 Do these reports suspend the code? Only when at least $threshold
 *    different addresses AND $threshold different wider networks sent a
 *    counted report within the window. PURE.
 *
 * @param int $addresses Different reporter addresses (IPv6 as its /64)
 * @param int $networks  Different wider networks (IPv4 /24, IPv6 /48)
 * @param int $threshold abuse_auto_suspend_reports (3 by default)
 * @return bool
 */
function abuseReportShouldSuspend(int $addresses, int $networks, int $threshold): bool
{
    if ($threshold < 1) {
        return false;
    }

    return $addresses >= $threshold && $networks >= $threshold;
}

/**
 * 🤖 What the human check's answer means for one report (decision 0048,
 *    eighth-round review Medium 7, #183). PURE.
 *
 *   - passed: kept, and it COUNTS towards automatic suspension;
 *   - the check switched off or never set up ("off"), or not working
 *     (unavailable, misconfigured, store_unavailable - for example the
 *     provider cannot be reached): kept, emailed and read by a person, but
 *     it NEVER counts. Without a working check a script could pretend to be
 *     three people;
 *   - anything else (failed, missing, expired, used twice, too many tries):
 *     refused with the check's own message, so the visitor can try again.
 *   Only a real pass counts; nothing else ever does.
 *   Round-ten review, Low 2 (#186): a pass made with a provider's PUBLISHED
 *   test keys (which pass every token, abuseReportPassUsedTestKey()) is kept
 *   but never counts either - a script could pass them as often as it likes.
 *
 * @param array{ok: bool, reason: string, message: string} $check   From humanCheckVerifyRequest()
 * @param bool                                             $testKey The pass was made with a published test key
 * @return array{accepted: bool, counted: bool, message: string}
 */
function abuseReportCheckOutcome(array $check, bool $testKey = false): array
{
    $reason = '';
    if (isset($check['reason']) && is_string($check['reason'])) {
        $reason = $check['reason'];
    }

    if ($reason === 'passed' && isset($check['ok']) && $check['ok'] === true) {
        if ($testKey) {
            return ['accepted' => true, 'counted' => false, 'message' => ''];
        }
        return ['accepted' => true, 'counted' => true, 'message' => ''];
    }

    if (in_array($reason, ['off', 'outage_signin', 'unavailable', 'misconfigured', 'store_unavailable'], true)) {
        return ['accepted' => true, 'counted' => false, 'message' => ''];
    }

    $message = 'The human check did not pass. Please try it again.';
    if (isset($check['message']) && is_string($check['message']) && $check['message'] !== '') {
        $message = $check['message'];
    }

    return ['accepted' => false, 'counted' => false, 'message' => $message];
}

/**
 * 🧪 Was this human-check answer given by a provider whose saved secret or
 *    site key is one of its PUBLISHED test keys (round-ten review, Low 2,
 *    #186)? Those pass every token (Cloudflare documents its test secret
 *    "1x0000000000000000000000000000000AA" as always passing), so a pass made
 *    with them proves nothing about a real person. Anything that cannot be
 *    read counts as "test key" (the safe direction: the report is still
 *    kept, it only does not count).
 *
 * @param array<string, mixed> $check    From humanCheckVerifyRequest() (its 'provider')
 * @param array|null           $settings humanCheckReadSettings() (tests); null = the site's
 * @return bool
 */
function abuseReportPassUsedTestKey(array $check, #[\SensitiveParameter] ?array $settings = null): bool
{
    $provider = '';
    if (isset($check['provider']) && is_string($check['provider'])) {
        $provider = $check['provider'];
    }
    if ($provider === '' || !function_exists('humanCheckProviderFacts') || !array_key_exists($provider, humanCheckProviders())) {
        return true;
    }

    try {
        if ($settings === null) {
            $settings = humanCheckReadSettings();
        }
        $facts = humanCheckProviderFacts($settings, $provider);
    } catch (\Throwable $e) {
        return true;
    }

    return ($facts['isTestKey'] === true || $facts['siteKeyIsTest'] === true);
}

/**
 * ⚙️ A whole-number setting within its bounds, otherwise its default.
 *
 * @param callable $configGetter
 * @param string   $key
 * @param int      $default
 * @param int      $min
 * @param int      $max
 * @return int
 */
function abuseReportNumberSetting(callable $configGetter, string $key, int $default, int $min, int $max): int
{
    $raw = trim(humanCheckText($configGetter($key, (string) $default)));
    if (preg_match('/^[0-9]{1,6}$/D', $raw) === 1) {
        $number = (int) $raw;
        if ($number >= $min && $number <= $max) {
            return $number;
        }
    }

    return $default;
}

/**
 * ⚙️ The abuse settings (Global Admin settings, /admin/settings/, "Abuse
 *    reports and takedowns"), each within its bounds or its default.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests)
 * @return array{autoSuspendReports: int, windowHours: int, ipPerHour: int, emailsPerHour: int, networkPerHour: int, uncountedPerHour: int}
 */
function abuseReportSettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    return [
        'autoSuspendReports' => abuseReportNumberSetting($configGetter, 'abuse_auto_suspend_reports', 3, 1, 100),
        'windowHours'        => abuseReportNumberSetting($configGetter, 'abuse_auto_suspend_window_hours', 24, 1, 720),
        'ipPerHour'          => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_ABUSE_REPORT_IP_PER_HOUR, 5, 1, 100),
        'emailsPerHour'      => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_ABUSE_REPORT_EMAILS_PER_HOUR, 30, 1, 1000),
        'networkPerHour'     => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_ABUSE_REPORT_NETWORK_PER_HOUR, 10, 1, 1000),
        'uncountedPerHour'   => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_ABUSE_REPORT_UNCOUNTED_PER_HOUR, 30, 1, 1000),
    ];
}

// ==============================================================================
// 👁️ Is the report page shown yet?
// ==============================================================================

/**
 * 👁️ Is /report/ shown? (Eighth-round review, #183.) Not until dynamic codes
 *    have been switched on at least once: before that no code can exist that
 *    anyone could report, so the page answers "not found" and the footer,
 *    terms and privacy pages do not link to it. Once dynamic codes are on,
 *    or ANY dynamic code exists (so also after they are switched off again:
 *    codes already printed must stay reportable), it is shown. When the
 *    database cannot be asked it is shown too (the safe direction for
 *    someone trying to report a harmful code). Remembered for the request.
 *
 * @param bool $forget True to ask again (tests)
 * @return bool
 */
function abuseReportPageAvailable(bool $forget = false): bool
{
    static $known = null;

    if ($forget) {
        $known = null;
    }
    if ($known !== null) {
        return $known;
    }
    if (!function_exists('dbQuery') || !function_exists('getConfig')) {
        $known = false;
        return $known;
    }

    $switch = getConfig('dynamic_qr_enabled', false);
    // 🔗 #27: short links for web-link codes can be reported as well.
    $webLinks = getConfig('web_links_enabled', false);
    if (in_array($switch, [true, 1, '1'], true) || in_array($webLinks, [true, 1, '1'], true)) {
        $known = true;
        return $known;
    }

    try {
        $stmt = dbQuery('SELECT EXISTS(SELECT 1 FROM `tblQRRedirects` /* any kind of link */) AS `any`', '', []);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $known = (is_array($row) && (int) $row['any'] === 1);
    } catch (\Throwable $e) {
        $known = true;
    }

    return $known;
}

// ==============================================================================
// 🗄️ Receiving a report
// ==============================================================================

/**
 * ⏱️ Is this visitor address within its hourly number of reports? Recorded
 *    THEN counted, under a lock (the helper every emailed-link form uses), so
 *    requests at the same moment are counted exactly; an IPv6 address counts
 *    as its /64.
 *
 * @param string $ip
 * @param int    $limit
 * @return bool
 */
function abuseReportRateAllowed(string $ip, int $limit): bool
{
    if (!function_exists('authRecordThenCountLinkRequest')) {
        return false;
    }
    if (!function_exists('recordAPIRequest')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_auth.php';
    }

    return authRecordThenCountLinkRequest($ip, CUERCODE_ABUSE_REPORT_ENDPOINT) <= $limit;
}

/**
 * 🌐 May one more report be stored from this visitor's WIDER network (an
 *    IPv4 /24, an IPv6 /48) this hour? Eighth-round review, Medium 6 (#183):
 *    the per-address limit counts an IPv6 address as its /64, and one
 *    ordinary /48 holds 65,536 of them, so the reports already stored from
 *    the network in the last hour are counted too (by the keyed network
 *    fingerprint; the address itself is never kept). Asked before the human
 *    check. A count that cannot be read refuses (the safe direction).
 *
 * @param string $ip
 * @param int    $limit abuse_report_network_per_hour (10 by default)
 * @return bool
 */
function abuseReportNetworkRateAllowed(string $ip, int $limit): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `recent` FROM `tblAbuseReports` WHERE `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) AND `reporterNetworkHash` = ?',
            's',
            [abuseReporterNetworkHash($ip)]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    return is_array($row) && (int) $row['recent'] < $limit;
}

/**
 * 🧮 Reports stored site-wide in the last hour that did not pass the human
 *    check or name no code here ("uncounted"), or PHP_INT_MAX when that
 *    cannot be read (so the email cap then holds). Uses the createdAt index
 *    (upgrade 0009). Used ONLY for the abuse-mailbox email cap: what is
 *    stored is capped by abuseReportUnknownCodeLastHour() instead.
 *
 * @return int
 */
function abuseReportUncountedLastHour(): int
{
    return abuseReportCountLastHour('(`countedForSuspension` = 0 OR `redirectID` IS NULL)');
}

/**
 * 🧮 Reports stored site-wide in the last hour that name NO code here, or
 *    PHP_INT_MAX when that cannot be read (so the storage cap then holds).
 *    Round-ten review, Medium 1 (#186): only these are capped when stored. A
 *    report about a real code is always stored - with no JavaScript, during
 *    a human-check outage, or while the check is switched off (decision 0048:
 *    "reports are still received") - so one person filling the cap with junk
 *    can no longer silence the reports about real codes. Such reports are
 *    still limited per address (abuseReportRateAllowed()) and per wider
 *    network (abuseReportNetworkRateAllowed()), and the admin screen groups
 *    them by code, so they cannot bury other codes.
 *
 * @return int
 */
function abuseReportUnknownCodeLastHour(): int
{
    return abuseReportCountLastHour('`redirectID` IS NULL');
}

/**
 * 🧮 Reports stored in the last hour that match one fixed condition, or
 *    PHP_INT_MAX when that cannot be read.
 *
 * @param string $condition Fixed SQL text written in this file (never anything from outside)
 * @return int
 */
function abuseReportCountLastHour(string $condition): int
{
    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `recent` FROM `tblAbuseReports` WHERE `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) AND ' . $condition,
            '',
            []
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return PHP_INT_MAX;
    }

    if (!is_array($row)) {
        return PHP_INT_MAX;
    }

    return (int) $row['recent'];
}

/**
 * 🧪 #210 P8 (decision 0078): may a report about this code be made on this
 *    copy? '' = yes, otherwise the plain reason (shown on the report page,
 *    which only testers reach on a test site). Live and an unknown copy: ''
 *    (unchanged; an unknown copy's report is refused when it is stored).
 *    A test site: only a code that exists and that the test site may act on
 *    (siteCopyCodeActionRefusal(): a test account's code, or one made on
 *    that test site, round 28 L2). Anything that cannot be read: refused.
 *
 * @param string      $code The short code reported
 * @param string|null $copy null = this copy
 * @return string
 */
function abuseReportCopyRefusal(string $code, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = 'live';
        if (function_exists('siteCopyValuesCopy')) {
            $copy = siteCopyValuesCopy();
        } elseif (function_exists('siteCopyCurrent')) {
            $copy = siteCopyCurrent();
        }
    }
    if (!function_exists('siteCopyIsTest') || !siteCopyIsTest($copy)) {
        return '';
    }

    $refusal = 'This is a test copy of CueRCode, which shares the live database, so a report made here can only be about a test account\'s code '
        . 'or a code made on this test site (decision 0078). Please report this code on the live site, cuercode.net, or email us (the address is below).';

    $redirectId = null;
    if (function_exists('dbQuery')) {
        try {
            $stmt = dbQuery('SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `shortCode` = ? LIMIT 1', 's', [$code]);
            $row  = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($row)) {
                $redirectId = (int) $row['redirectID'];
            }
        } catch (\Throwable $e) {
            $redirectId = null;
        }
    }
    if ($redirectId === null || !function_exists('siteCopyCodeActionRefusal') || siteCopyCodeActionRefusal($redirectId, $copy) !== '') {
        return $refusal;
    }

    return '';
}

/**
 * 📣 Store one report, count it, suspend the code when the rule says so, and
 *    tell the abuse mailbox and (once per window) the code's owner. The
 *    caller always gives the reporter the same answer, whatever this returns.
 *
 * @param array{code: string, category: string, details: string, email: string} $report From abuseReportCheckInput()
 * @param array<string, mixed> $context 'ip' (getClientIP()), 'counted' (passed the human check,
 *                                      abuseReportCheckOutcome()), 'settings' (abuseReportSettings(), tests),
 *                                      and 'takedown' (options for dynamicQrSuspend(), tests)
 * @return array{stored: bool, reportID: int, known: bool, suspended: bool, addressKept?: bool} addressKept: the address as reported is kept with the report
 */
function abuseReportSubmit(array $report, #[\SensitiveParameter] array $context): array
{
    $result = ['stored' => false, 'reportID' => 0, 'known' => false, 'suspended' => false];

    if (!function_exists('dynamicQrSuspend')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }
    // 👥 #210 (decision 0078): on a test site, only a report about a test
    //    account's code or a code made on that test site (abuseReportCopyRefusal());
    //    a report about a real member's code would count towards suspending it.
    if (abuseReportCopyRefusal($report['code']) !== '') {
        return $result;
    }
    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready() || !dynamicQrUpgrade0009Ready()) {
        if (function_exists('logError')) {
            logError('error', 'An abuse report could not be stored: database upgrades are waiting', '');
        }
        return $result;
    }
    // 🏷️ #210 P4: the report says which copy it was made on (upgrade 0042).
    //    A copy that cannot tell which copy it is stores none (decision 0085:
    //    it would count towards suspending a real code), and is logged so the
    //    administrators see it next to the red warning.
    $copyTag = siteCopyRowTag('tblAbuseReports');
    if ($copyTag['refusal'] !== '') {
        if (function_exists('logError')) {
            logError('error', 'An abuse report could not be stored on this copy of the site', $copyTag['refusal']);
        }
        return $result;
    }

    $ip = '';
    if (isset($context['ip']) && is_string($context['ip'])) {
        $ip = $context['ip'];
    }
    $counted = (isset($context['counted']) && $context['counted'] === true);
    $settings = abuseReportSettings();
    if (isset($context['settings']) && is_array($context['settings'])) {
        $settings = array_merge($settings, $context['settings']);
    }

    // 🔎 Which code (if any). A short code is unique without regard to capitals.
    $row = null;
    try {
        $stmt = dbQuery('SELECT `redirectID`, `redirectUUID`, `shortCode`, `ownerUserID`, `suspendedAt`, `destinationURL`, ' . linkKindColumnSql() . ' FROM `tblQRRedirects` /* any kind of link */ WHERE `shortCode` = ? LIMIT 1', 's', [$report['code']]);
        $found = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($found)) {
            // 🚨 A report is taken even when the address cannot be opened.
            $row = linkAddressOpenRow($found, ['destinationURL'], true);
        }
    } catch (\Throwable $e) {
        $row = null;
    }
    $result['known'] = ($row !== null);

    // 🌊 #183 Medium 6, round-ten review Medium 1 (#186): a report that
    //    names NO code here is stored only within a site-wide hourly number,
    //    so a flood of junk cannot keep personal details without end. A
    //    report about a REAL code is always stored, counted or not: the cap
    //    must never drop reports from visitors without JavaScript, during a
    //    human-check outage, or while the check is off (decision 0048).
    if ($row === null && abuseReportUnknownCodeLastHour() >= (int) $settings['uncountedPerHour']) {
        if (function_exists('humanCheckLogBounded') && function_exists('humanCheckStateLogDue')) {
            humanCheckLogBounded(['logDue' => 'humanCheckStateLogDue'], 'log:abuse:uncounted_cap', 'warning', 'Abuse reports: the hourly number of reports about codes that do not exist here was reached; more such reports are not stored this hour (reports about real codes are always stored)', 'limit: ' . (int) $settings['uncountedPerHour']);
        }
        return $result;
    }

    // 💾 The report: the email encrypted, the address only as two keyed hashes.
    try {
        $encryptedEmail = null;
        if ($report['email'] !== '') {
            $encryptedEmail = encryptValue($report['email']);
        }
        $details = null;
        if ($report['details'] !== '') {
            $details = $report['details'];
        }
        $redirectId = null;
        if ($row !== null) {
            $redirectId = (int) $row['redirectID'];
        }
        $countedFlag = 0;
        if ($counted) {
            $countedFlag = 1;
        }

        // 🔐 #225 M3: the address as it is NOW, encrypted. Its owner may change
        //    it before our team looks (upgrade 0068).
        $addressColumn = '';
        $addressMark   = '';
        $addressTypes  = '';
        $addressValue  = [];
        if ($row !== null && (string) $row['destinationURL'] !== '' && recordColumnReady('tblAbuseReports', 'reportedAddress') === true) {
            $kept = linkAddressStoreQuietly((string) $row['destinationURL'], 'report', $redirectId, dynamicQrOwnerOf($row));
            if (linkAddressIsReference($kept)) {
                $addressColumn = '`reportedAddress`, ';
                $addressMark   = '?, ';
                $addressTypes  = 's';
                $addressValue  = [$kept];
                $result['addressKept'] = true;
            }
        }

        $insert = dbQuery(
            'INSERT INTO `tblAbuseReports` (' . $copyTag['column'] . $addressColumn . '`redirectID`, `shortCode`, `category`, `details`, `reporterEmailEncrypted`, `reporterAddressHash`, `reporterNetworkHash`, `countedForSuspension`, `status`, `createdAt`) '
            . 'VALUES (' . $copyTag['mark'] . $addressMark . "?, ?, ?, ?, ?, ?, ?, ?, 'new', UTC_TIMESTAMP())",
            $copyTag['types'] . $addressTypes . 'issssssi',
            array_merge($copyTag['params'], $addressValue, [$redirectId, substr($report['code'], 0, 50), $report['category'], $details, $encryptedEmail, abuseReporterAddressHash($ip), abuseReporterNetworkHash($ip), $countedFlag])
        );
        $result['reportID'] = (int) $insert->insert_id;
        $insert->close();
        $result['stored'] = true;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'An abuse report could not be stored', get_class($e));
        }
        return $result;
    }

    // 🧮 Counting, and the automatic suspension (decision 0034). Decision
    //    0048: only a report that passed the human check can tip a code
    //    into an automatic suspension.
    $reportsInWindow = 0;
    if ($row !== null) {
        $takedownOptions = [];
        if (isset($context['takedown']) && is_array($context['takedown'])) {
            $takedownOptions = $context['takedown'];
        }
        // ⏱️ Go2My.Link is told by the every-minute cron job, not here, so
        //    this answer takes the same time as any other report.
        $evaluation = abuseReportEvaluate((int) $row['redirectID'], $counted, $settings, array_merge($takedownOptions, ['applyNow' => false]));
        $reportsInWindow     = $evaluation['reports'];
        $result['suspended'] = $evaluation['suspended'];
    }

    abuseReportNotify($report, $row, $result, $counted, $reportsInWindow, $settings);

    return $result;
}

/**
 * 🧮 Count a code's reports and suspend it when the rule says so (decision
 *    0034). Only reports in the window, not dismissed, and made AFTER the
 *    code's last lift count (tblQRRedirects.reportsCountAfterID, upgrade
 *    0009; eighth-round review Medium 1, #183: an admin's lift can never be
 *    undone by one repeat report). Used when a report arrives and again
 *    straight after a lift (Medium 2: reports sent during the lift still
 *    count). Never throws.
 *
 * @param int                  $redirectId
 * @param bool                 $mayCount        False = count only, never suspend (the new report did not pass the human check)
 * @param array<string, mixed> $settings        abuseReportSettings()
 * @param array<string, mixed> $takedownOptions Options for dynamicQrSuspend() ('applyNow', tests' 'go2mylink')
 * @return array{reports: int, people: int, networks: int, suspended: bool}
 */
function abuseReportEvaluate(int $redirectId, bool $mayCount, array $settings, #[\SensitiveParameter] array $takedownOptions = []): array
{
    $evaluation = ['reports' => 0, 'people' => 0, 'networks' => 0, 'suspended' => false];

    try {
        $countStmt = dbQuery(
            'SELECT COUNT(`a`.`reportID`) AS `reports`, '
            . 'COUNT(DISTINCT CASE WHEN `a`.`countedForSuspension` = 1 THEN `a`.`reporterAddressHash` END) AS `people`, '
            . 'COUNT(DISTINCT CASE WHEN `a`.`countedForSuspension` = 1 THEN `a`.`reporterNetworkHash` END) AS `networks`, '
            . 'MAX(`r`.`suspendedAt`) AS `suspendedAt` '
            . 'FROM `tblQRRedirects` /* any kind of link */ AS `r` LEFT JOIN `tblAbuseReports` AS `a` ON `a`.`redirectID` = `r`.`redirectID` '
            . "AND `a`.`status` <> 'dismissed' AND `a`.`createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR) "
            . 'AND `a`.`reportID` > COALESCE(`r`.`reportsCountAfterID`, 0) '
            . 'WHERE `r`.`redirectID` = ?',
            'ii',
            [(int) $settings['windowHours'], $redirectId]
        );
        $counts = $countStmt->get_result()->fetch_assoc();
        $countStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Abuse reports could not be counted', get_class($e));
        }
        return $evaluation;
    }
    if (!is_array($counts)) {
        return $evaluation;
    }

    $evaluation['reports']  = (int) $counts['reports'];
    $evaluation['people']   = (int) $counts['people'];
    $evaluation['networks'] = (int) $counts['networks'];

    if (!$mayCount || $counts['suspendedAt'] !== null || !abuseReportShouldSuspend($evaluation['people'], $evaluation['networks'], (int) $settings['autoSuspendReports'])) {
        return $evaluation;
    }

    // 👥 "Different people": the smaller of the two counts.
    $people = min($evaluation['people'], $evaluation['networks']);
    if (!function_exists('dynamicQrSuspend')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }
    $suspension = dynamicQrSuspend(
        $redirectId,
        ['type' => 'system', 'label' => 'abuse reports'],
        'Suspended automatically: ' . $people . ' reports from different people within ' . (int) $settings['windowHours'] . ' hours (decision 0034).',
        array_merge($takedownOptions, ['source' => 'reports', 'facts' => ['reports' => $people, 'hours' => (int) $settings['windowHours']]])
    );
    $evaluation['suspended'] = ($suspension['outcome'] === 'suspended');

    return $evaluation;
}

/**
 * ✉️ The emails about one report: to the abuse mailbox, and to the
 *    code's owner for the FIRST report in the window only (never who sent it
 *    or what they wrote). Nothing is sent to the reporter, so the form can
 *    never be used to send email to someone else.
 *
 * @param array      $report
 * @param array|null $row             The code, when one matched
 * @param array      $result          From abuseReportSubmit()
 * @param bool       $counted
 * @param int        $reportsInWindow Reports about the code in the window, this one included
 *
 * The abuse mailbox gets EVERY report that passed the human check about a
 * real code. Reports that did not pass it, or name no code here, are emailed
 * only while fewer than abuse_report_emails_per_hour of them came in the
 * last hour (eighth-round review, Medium 6, #183: a flood of them can no
 * longer silence the real ones); every stored report is still on
 * /admin/abuse/ and in the daily email.
 *
 * @param array      $settings
 * @return void
 */
function abuseReportNotify(array $report, ?array $row, array $result, bool $counted, int $reportsInWindow, array $settings): void
{
    if (!function_exists('dynamicQrQueueNotice')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }

    $categories = abuseReportCategories();
    $categoryText = $categories[$report['category']];

    // 📮 The abuse mailbox: every counted report about a real code; the
    //    others within their hourly number (this one included).
    $mayEmail = ($counted && $row !== null);
    if (!$mayEmail) {
        $mayEmail = (abuseReportUncountedLastHour() <= (int) $settings['emailsPerHour']);
    }

    $mailbox = dynamicQrAbuseMailbox();
    if ($mailbox !== '' && $mayEmail) {
        $lines = ['A report about the code "' . $report['code'] . '": ' . $categoryText . '.'];
        if ($row !== null) {
            $lines[] = 'It matches the ' . linkRowWord($row) . ' ' . dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . ').';
            if (isset($result['addressKept']) && $result['addressKept'] === true) {
                // 📌 #225 M3: where it led when it was reported, whatever it leads to by now.
                $lines[] = dynamicQrAddressLine('Destination when it was reported (written so it is not a link): ', ['report', (int) $result['reportID']]);
            } else {
                $lines[] = dynamicQrDestinationLine($row, 'Destination (written so it is not a link): ');
            }
        } else {
            $lines[] = 'No code here has that short code (it may be mistyped, or not one of ours).';
        }
        if ($counted) {
            $lines[] = 'The reporter passed the human check, so the report counts towards automatic suspension.';
        } else {
            $lines[] = 'The reporter did NOT pass the human check (no JavaScript, the check could not be reached, or it is switched off), so the report is not counted towards automatic suspension.';
        }
        if ($result['suspended']) {
            $lines[] = 'With this report the code reached the limit for automatic suspension and has been suspended.';
        }
        if ($report['details'] !== '') {
            // 🧯 #183 Info 2: any address in it is written so it is not a link.
            $lines[] = 'What they wrote (addresses written so they are not links): ' . abuseReportDefangText($report['details']);
        }
        if ($report['email'] !== '') {
            $lines[] = 'Their email address, if you need to reply: ' . $report['email'];
        } else {
            $lines[] = 'They gave no email address.';
        }
        $lines[] = 'Deal with it on the admin screen; its personal details are removed 12 months (an admin setting) after it is dealt with (decision 0046).';
        dynamicQrQueueNotice($mailbox, 'CueRCode: a report about a QR code (#' . (int) $result['reportID'] . ')', $lines, [], dynamicQrSitePage('/admin/abuse/'), 'Open the abuse screen');
    }

    // 👤 The owner, for the first report in the window only.
    //    A visitor's web-link code (#27) has nobody to write to.
    if ($row !== null && isset($row['ownerUserID']) && !isset($row['endedAt']) && $reportsInWindow === 1 && $row['suspendedAt'] === null && !$result['suspended']) {
        $whatToDo = 'If your code leads somewhere it should not, change its destination now. If you think the report is a mistake, there is nothing you need to do.';
        if (linkRowIsAutomatic($row)) {
            $whatToDo = 'If you think the report is a mistake, there is nothing you need to do.';
        }
        $ownerLines = [
            'Someone reported your ' . linkRowOwnerWord($row) . ' ' . dynamicQrPrintedAddress($row) . ' as: ' . $categoryText . '.',
            'We look at every report. ' . dynamicQrTakedownPromise(),
            'If ' . (int) $settings['autoSuspendReports'] . ' different people report it within ' . (int) $settings['windowHours'] . ' hours, it is suspended automatically until we have looked.',
            $whatToDo,
        ];
        dynamicQrQueueNotice(dynamicQrAccountEmail((int) $row['ownerUserID']), 'Your CueRCode ' . linkRowOwnerWord($row) . ' was reported', $ownerLines);
    }
}

/**
 * 🧹 #225 M3: empty the reported address of every report that has been dealt
 *    with, unless the code is suspended: while a suspension stands, the address
 *    is kept, so that an admin can look at it again when the owner appeals
 *    (decision 0137). Called in the same transaction as the change of a
 *    report's status, and in the one that lifts a suspension, AFTER the code is
 *    marked as not suspended; the daily job calls it again for any that were
 *    missed. The records stay. Nothing before upgrade 0068. Throws on a
 *    database problem.
 *
 * @param int|null $redirectID Only reports about this code
 * @return int How many were emptied
 */
function abuseReportForgetSettledAddresses(?int $redirectID = null): int
{
    if (recordColumnReady('tblAbuseReports', 'reportedAddress') !== true) {
        return 0;
    }
    $only   = '';
    $types  = '';
    $values = [];
    if ($redirectID !== null) {
        $only   = ' AND `redirectID` = ?';
        $types  = 'i';
        $values = [$redirectID];
    }

    $emptied = 0;
    do {
        $stmt = dbQuery("SELECT `reportID`, `reportedAddress` FROM `tblAbuseReports` WHERE `reportedAddress` IS NOT NULL AND `status` IN ('actioned', 'dismissed') "
            . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `r` WHERE `r`.`redirectID` = `tblAbuseReports`.`redirectID` AND `r`.`suspendedAt` IS NOT NULL)'
            . $only . ' ORDER BY `reportID` LIMIT 200', $types, $values);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if ($rows === []) {
            break;
        }
        $references = [];
        foreach ($rows as $row) {
            if (linkAddressIsReference($row['reportedAddress'])) {
                $references[] = substr((string) $row['reportedAddress'], strlen(CUERCODE_LINK_ADDRESS_PREFIX));
            }
        }
        linkAddressEmpty($references);
        $stmt = dbQuery(
            'UPDATE `tblAbuseReports` SET `reportedAddress` = NULL WHERE `reportID` IN (' . implode(', ', array_fill(0, count($rows), '?')) . ')',
            str_repeat('i', count($rows)),
            array_map('intval', array_column($rows, 'reportID'))
        );
        $emptied += (int) $stmt->affected_rows;
        $stmt->close();
    } while (count($rows) === 200);

    return $emptied;
}

// ==============================================================================
// 🧑‍💼 The admin screen (/admin/abuse/)
// ==============================================================================

/**
 * 📋 Reports for the admin screen: those still open ("new" or "reviewing"),
 *    or those dealt with (newest first). Eighth-round review, Medium 6
 *    (#183): the OPEN ones list reports about real codes first, each code's
 *    reports together (the code with most open reports first, openForCode),
 *    newest first within a code, and reports about no code here last, so a
 *    flood of junk can never push a real report out of sight; with paging.
 *    The reporter's email is decrypted for the admin (it may be needed to
 *    reply); a removed one is empty.
 *
 * @param bool $open   True = still open; false = dealt with
 * @param int  $limit
 * @param int  $offset For paging (open reports)
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function abuseReportList(bool $open, int $limit, int $offset = 0): ?array
{
    $statusSql = "`a`.`status` IN ('new', 'reviewing')";
    $groupSql  = '';
    $orderSql  = '`a`.`createdAt` DESC, `a`.`reportID` DESC';
    if (!$open) {
        $statusSql = "`a`.`status` IN ('actioned', 'dismissed')";
    } else {
        $groupSql = "LEFT JOIN (SELECT `redirectID`, COUNT(*) AS `openForCode` FROM `tblAbuseReports` WHERE `status` IN ('new', 'reviewing') AND `redirectID` IS NOT NULL GROUP BY `redirectID`) AS `g` ON `g`.`redirectID` = `a`.`redirectID` ";
        $orderSql = '`a`.`redirectID` IS NULL, `g`.`openForCode` DESC, `a`.`redirectID`, `a`.`createdAt` DESC, `a`.`reportID` DESC';
    }
    $reportedSql = 'NULL AS `reportedAddress`';
    if (recordColumnReady('tblAbuseReports', 'reportedAddress') === true) {
        $reportedSql = '`a`.`reportedAddress`';
    }
    $openForCodeSql = '0 AS `openForCode`';
    if ($open) {
        $openForCodeSql = 'COALESCE(`g`.`openForCode`, 0) AS `openForCode`';
    }

    try {
        $stmt = dbQuery(
            'SELECT `a`.`reportID`, `a`.`redirectID`, `a`.`shortCode`, `a`.`category`, `a`.`details`, `a`.`reporterEmailEncrypted`, `a`.`countedForSuspension`, '
            . '`a`.`status`, `a`.`handledAt`, `a`.`personalDetailsRemovedAt`, `a`.`createdAt`, `h`.`email` AS `handledByEmail`, '
            . '`r`.`redirectUUID`, `r`.`shortCode` AS `matchedCode`, `r`.`ownerUserID`, `r`.`destinationURL`, `r`.`suspendedAt`, ' . linkKindColumnSql('r') . ', ' . $reportedSql . ', ' . $openForCodeSql . ' '
            . 'FROM `tblAbuseReports` AS `a` LEFT JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `a`.`redirectID` '
            . 'LEFT JOIN `tblUsers` AS `h` ON `h`.`userID` = `a`.`handledByUserID` ' . $groupSql
            . 'WHERE ' . $statusSql . ' ORDER BY ' . $orderSql . ' LIMIT ? OFFSET ?',
            'ii',
            [$limit, max(0, $offset)]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL', 'reportedAddress'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    foreach ($rows as $index => $row) {
        $email = '';
        if ($row['reporterEmailEncrypted'] !== null && function_exists('decryptValue')) {
            try {
                $email = decryptValue((string) $row['reporterEmailEncrypted']);
            } catch (\Throwable $e) {
                $email = '';
            }
        }
        unset($rows[$index]['reporterEmailEncrypted']);
        $rows[$index]['reporterEmail'] = $email;
    }

    return $rows;
}

/**
 * 🔢 How many reports are open, and how many of those name no code here
 *    (for the admin screen's paging and its "dismiss them all" button).
 *
 * @return array{total: int, unknown: int}|null Null when it cannot be read
 */
function abuseReportOpenCounts(): ?array
{
    try {
        $stmt = dbQuery(
            "SELECT COUNT(*) AS `total`, COALESCE(SUM(CASE WHEN `redirectID` IS NULL THEN 1 ELSE 0 END), 0) AS `unknown` FROM `tblAbuseReports` WHERE `status` IN ('new', 'reviewing')",
            '',
            []
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return ['total' => (int) $row['total'], 'unknown' => (int) $row['unknown']];
}

/**
 * 🧹 Dismiss EVERY open report that names no code here, in one go (an
 *    admin, with a fresh password, checked by the page; eighth-round review,
 *    Medium 6, #183): a flood of junk is cleared with one press. Each gets
 *    its handled date (decision 0046: its personal details go 12 months
 *    later). One row in the admin change log, with the number, in the same
 *    transaction.
 *
 * @param array<string, mixed> $admin From requireGlobalAdminPage()
 * @return array{ok: bool, message: string, count: int}
 */
function abuseReportDismissUnknown(array $admin): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyMemberActionRefusal();
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal, 'count' => 0];
    }

    if (!adminTableExists('tblAbuseReports') || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so nothing was changed.', 'count' => 0];
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can change reports, so nothing was changed.', 'count' => 0];
    }

    try {
        getDB()->begin_transaction();
        $update = dbQuery(
            "UPDATE `tblAbuseReports` SET `status` = 'dismissed', `handledByUserID` = ?, `handledAt` = UTC_TIMESTAMP() WHERE `redirectID` IS NULL AND `status` IN ('new', 'reviewing')",
            'i',
            [$adminUserId]
        );
        $count = (int) $update->affected_rows;
        $update->close();

        if ($count === 0) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'There were no open reports about unknown codes, so nothing was changed.', 'count' => 0];
        }
        if (!adminAuditWrite(adminAuditEntryForAdmin($admin, 'abuse.report_bulk_dismiss', 'abuse_report', 'unknown_codes', 'success', ['dismissed' => ['old' => 0, 'new' => $count]]))) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was changed.', 'count' => 0];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'Reports about unknown codes could not be dismissed', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not changed. Please try again.', 'count' => 0];
    }

    return ['ok' => true, 'message' => $count . ' open report(s) about codes that do not exist here were dismissed.', 'count' => $count];
}

/**
 * 🏷️ Set a report's status (an admin, with a fresh password, checked by the
 *    page). "actioned" and "dismissed" set the handled date (decision 0046:
 *    the 12 months start then); "new" and "reviewing" clear it. Written to
 *    the admin change log in the same transaction.
 *
 *    #225: "actioned" is refused for a code that is NOT suspended and leads
 *    elsewhere by now: the reported address would be emptied, and nothing would
 *    ever block it. Suspend the code first, or dismiss the report. And when a
 *    report is dismissed while the code stays suspended, the block of its address
 *    ends, unless another report still names it (webLinkUnblockDismissed()).
 *
 * @param array<string, mixed> $admin    From requireGlobalAdminPage()
 * @param int                  $reportId
 * @param string               $status   new, reviewing, actioned or dismissed
 * @return array{ok: bool, message: string}
 */
function abuseReportSetStatus(array $admin, int $reportId, string $status): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyCodeActionRefusal(siteCopyRedirectOfReport($reportId));
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }

    if (!in_array($status, CUERCODE_ABUSE_STATUSES, true)) {
        return ['ok' => false, 'message' => 'That status was not recognised, so nothing was changed.'];
    }
    if (!adminTableExists('tblAbuseReports') || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so nothing was changed.'];
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can change a report, so nothing was changed.'];
    }

    // 🔎 Read before the transaction: what is read inside it must be as new as
    //    the lock below.
    $about = siteCopyRedirectOfReport($reportId);
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $code      = null;
    $unblocked = ['ended' => false, 'unsure' => false];

    try {
        getDB()->begin_transaction();
        if ($about !== null) {
            // 🔒 Decision 0137: whether the address is kept depends on the code
            //    being suspended, so nobody may suspend it or lift that now. The
            //    code first, then the report: the order those two use as well.
            $codeStmt = dbQuery('SELECT `redirectID`, `suspendedAt`, `destinationURL` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? FOR UPDATE', 'i', [$about]);
            $code     = $codeStmt->get_result()->fetch_assoc();
            $codeStmt->close();
        }
        $oldStmt = dbQuery('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` = ? FOR UPDATE', 'i', [$reportId]);
        $old = $oldStmt->get_result()->fetch_assoc();
        $oldStmt->close();
        if (!is_array($old)) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That report was not found.'];
        }
        if ((string) $old['status'] === $status) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'Nothing was different, so nothing was changed.'];
        }
        if ($status === 'actioned' && is_array($code) && $code['suspendedAt'] === null) {
            // 🔒 #225: read under the lock above, so another admin's lift, or a
            //    change by the owner, is either seen here or waits for us.
            $refusal = abuseReportActionedRefusal($reportId, $code);
            if ($refusal !== '') {
                adminRollbackQuietly(getDB());
                return ['ok' => false, 'message' => $refusal];
            }
        }

        if ($status === 'actioned' || $status === 'dismissed') {
            $update = dbQuery('UPDATE `tblAbuseReports` SET `status` = ?, `handledByUserID` = ?, `handledAt` = UTC_TIMESTAMP() WHERE `reportID` = ?', 'sii', [$status, $adminUserId, $reportId]);
        } else {
            $update = dbQuery('UPDATE `tblAbuseReports` SET `status` = ?, `handledByUserID` = NULL, `handledAt` = NULL WHERE `reportID` = ?', 'si', [$status, $reportId]);
        }
        $update->close();
        if ($status === 'actioned' || $status === 'dismissed') {
            // 🧹 Emptied at once, unless the code is suspended (decision 0137).
            abuseReportForgetSettledAddresses($about);
        }
        $changes = ['status' => ['old' => (string) $old['status'], 'new' => $status]];
        if ($status === 'dismissed' && is_array($code) && $code['suspendedAt'] !== null) {
            // ↩️ #225: a harmless address does not stay blocked for this report.
            $unblocked = webLinkUnblockDismissed((int) $code['redirectID'], $reportId);
            if ($unblocked['ended']) {
                $changes['addressBlocked'] = ['old' => true, 'new' => false];
            }
        }

        if (!adminAuditWrite(adminAuditEntryForAdmin($admin, 'abuse.report_update', 'abuse_report', (string) $reportId, 'success', $changes))) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was changed.'];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'An abuse report could not be changed', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not changed. Please try again.'];
    }

    // 🧹 #225: the address of an ended link was kept for this report; when it
    //    was the last one open, it is emptied now (or by the every-minute job).
    try {
        if ($about !== null) {
            webLinkForgetSettledAddress($about);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'The address of an ended link could not be emptied yet', 'reportID: ' . $reportId . ' | ' . get_class($e));
        }
    }

    $said = 'Report #' . $reportId . ' is now "' . $status . '".';
    if ($unblocked['ended']) {
        $said .= ' No other report names its address, so that address is not blocked any more. The code stays suspended.';
    } elseif ($unblocked['unsure']) {
        $said .= ' Its address stays blocked: the address of another report cannot be opened here, so it cannot be told whether that names it too.';
    }

    return ['ok' => true, 'message' => $said];
}

/**
 * 🛑 #225: why a report about a code that is not suspended may not be marked as
 *    dealt with: the code leads elsewhere by now. Call it with the code's row
 *    locked. Throws on a database problem.
 *
 * @param int                  $reportId
 * @param array<string, mixed> $code     redirectID and destinationURL, as stored
 * @return string '' = it may
 */
function abuseReportActionedRefusal(int $reportId, array $code): string
{
    if (recordColumnReady('tblAbuseReports', 'reportedAddress') !== true) {
        return '';
    }
    $stmt = dbQuery('SELECT `reportedAddress` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$reportId]);
    $kept = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($kept) || $kept['reportedAddress'] === null || (string) $code['destinationURL'] === '') {
        // 🧹 Nothing is kept that could be lost, or the code leads nowhere any more.
        return '';
    }

    $kept    = linkAddressOpenRow($kept, ['reportedAddress'], true);
    $current = linkAddressOpenRow($code, ['destinationURL'], true);
    if (isset($kept['addressUnreadable']) || isset($current['addressUnreadable'])) {
        return 'Not changed: where the code leads now could not be compared with the reported address, because one of them cannot be opened here. Suspend the code first (that also deals with its reports), or dismiss the report.';
    }
    if ((string) $kept['reportedAddress'] === '' || (string) $current['destinationURL'] === '' || webLinkIsSameAddress((string) $kept['reportedAddress'], (string) $current['destinationURL'])) {
        return '';
    }

    return 'Not changed: the code leads to another address than the reported one by now, and the reported address would be free to use again. Suspend the code first (that also deals with its reports), or dismiss the report.';
}

/**
 * 🚫 Every suspended code, newest suspension first, for the admin screen:
 *    who owns it, when and by whom it was suspended, why, whether
 *    Go2My.Link has confirmed the takedown yet, and the newest report about
 *    it (lastReportID: the lift form sends it, so a lift dismisses only the
 *    reports the admin could see, #183 Medium 2), the addresses kept with its
 *    reports (reportedAddresses, abuseReportedAddressesOf()), and for each
 *    address whether the suspension blocks it ('blocked'; for the one it leads
 *    to now currentBlocked and its fingerprint currentHash; null = cannot be told).
 *
 * @param int $limit
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function abuseSuspendedList(int $limit): ?array
{
    try {
        $stmt = dbQuery(
            'SELECT `r`.`redirectID`, `r`.`redirectUUID`, `r`.`shortCode`, `r`.`ownerUserID`, `r`.`destinationURL`, `r`.`isActive`, `r`.`disabledReason`, `r`.`syncState`, `r`.`lastSyncError`, '
            . '`r`.`suspendedAt`, `r`.`suspensionNote`, `r`.`suspensionAppliedAt`, `r`.`suspendedByUserID`, `s`.`email` AS `suspendedByEmail`, `o`.`email` AS `ownerEmail`, '
            . linkKindColumnSql('r') . ', (SELECT COALESCE(MAX(`x`.`reportID`), 0) FROM `tblAbuseReports` AS `x` WHERE `x`.`redirectID` = `r`.`redirectID`) AS `lastReportID` '
            . 'FROM `tblQRRedirects` /* any kind of link */ AS `r` LEFT JOIN `tblUsers` AS `s` ON `s`.`userID` = `r`.`suspendedByUserID` '
            . 'LEFT JOIN `tblUsers` AS `o` ON `o`.`userID` = `r`.`ownerUserID` '
            . 'WHERE `r`.`suspendedAt` IS NOT NULL ORDER BY `r`.`suspendedAt` DESC, `r`.`redirectID` DESC LIMIT ?',
            'i',
            [$limit]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    // ⚖️ Decision 0137: what was reported, for when the owner appeals.
    $reported = abuseReportedAddressesOf(array_map('intval', array_column($rows, 'redirectID')));
    foreach ($rows as $index => $row) {
        $rows[$index]['reportedAddresses'] = null;
        if ($reported !== null) {
            $rows[$index]['reportedAddresses'] = ['list' => [], 'notLookedAt' => 0];
            if (isset($reported[(int) $row['redirectID']])) {
                $rows[$index]['reportedAddresses'] = $reported[(int) $row['redirectID']];
            }
        }
        $rows[$index] = abuseMarkBlocked($rows[$index]);
    }

    return $rows;
}

/**
 * 🚫 #225: note with each address of a suspended code whether its suspension
 *    blocks it for new codes. For abuseSuspendedList().
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function abuseMarkBlocked(array $row): array
{
    $row['currentHash']    = '';
    $row['currentBlocked'] = null;
    $hashes                = null;
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    try {
        if ((string) $row['destinationURL'] !== '') {
            $row['currentHash'] = webLinkAddressFingerprint((string) $row['destinationURL']);
        }
        if (recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') === true) {
            $stmt   = dbQuery('SELECT `blockedAddressHash` FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND `liftedAt` IS NULL AND `blockedAddressHash` IS NOT NULL', 'i', [(int) $row['redirectID']]);
            $hashes = array_fill_keys(array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'blockedAddressHash'), true);
            $stmt->close();
            if ($row['currentHash'] !== '') {
                // 🔐 Its own fingerprint is made again after a change of the key.
                $row['currentBlocked'] = (isset($hashes[$row['currentHash']]) || webLinkCurrentAddressBlocked((int) $row['redirectID']));
                if ($row['currentBlocked']) {
                    $hashes[$row['currentHash']] = true;
                }
            }
        }
    } catch (\Throwable $e) {
        $hashes                = null;
        $row['currentBlocked'] = null;
    }

    if (is_array($row['reportedAddresses'])) {
        foreach ($row['reportedAddresses']['list'] as $place => $kept) {
            $row['reportedAddresses']['list'][$place]['blocked'] = null;
            if ($hashes !== null && $kept['hash'] !== '') {
                $row['reportedAddresses']['list'][$place]['blocked'] = isset($hashes[$kept['hash']]);
            }
        }
    }

    return $row;
}

/**
 * 🌐 Of the addresses kept with a code's reports, those that count for "the same
 *    website": readable, and named by a report that was not dismissed. PURE.
 *
 * @param array<int, array<string, mixed>> $list From abuseReportedAddressesOf()
 * @return array<int, string>
 */
function abuseReportedWebsites(array $list): array
{
    $websites = [];
    foreach ($list as $kept) {
        if (!$kept['unreadable'] && $kept['notDismissed'] > 0) {
            $websites[] = (string) $kept['address'];
        }
    }

    return $websites;
}

/**
 * ☑️ #225: what the suspend form shows about one code before it is suspended:
 *    where it leads now, and each address its open reports name, so that the
 *    admin can leave out a harmless one. Two spellings of one address are one
 *    choice, because they are blocked as one.
 *
 * @param int $redirectId
 * @return array{redirectID: int, shortCode: string, suspended: bool, now: string, nowUnreadable: bool, unreadable: int, notLookedAt: int,
 *               list: array<int, array{reportID: int, address: string, reports: int, counted: int}>}|null
 *         reportID: the first report that names it; counted: how many passed the human check. Null when it cannot be read
 */
function abuseSuspendChoices(int $redirectId): ?array
{
    try {
        $stmt = dbQuery('SELECT `redirectID`, `shortCode`, `destinationURL`, `suspendedAt` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ?', 'i', [$redirectId]);
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    $kept = abuseReportedAddressesOf([$redirectId], true);
    if ($rows === [] || $kept === null) {
        return null;
    }

    $choices = [
        'redirectID'    => $redirectId,
        'shortCode'     => (string) $rows[0]['shortCode'],
        'suspended'     => ($rows[0]['suspendedAt'] !== null),
        'now'           => (string) $rows[0]['destinationURL'],
        'nowUnreadable' => isset($rows[0]['addressUnreadable']),
        'unreadable'    => 0,
        'notLookedAt'   => 0,
        'list'          => [],
    ];
    if (!isset($kept[$redirectId])) {
        return $choices;
    }
    $choices['notLookedAt'] = $kept[$redirectId]['notLookedAt'];
    $byHash = [];
    foreach ($kept[$redirectId]['list'] as $one) {
        if ($one['unreadable']) {
            $choices['unreadable'] += $one['reports'];
            continue;
        }
        $same = 'hash:' . $one['hash'];
        if ($one['hash'] === '') {
            $same = 'address:' . $one['address'];
        }
        if (!isset($byHash[$same])) {
            $byHash[$same] = ['reportID' => $one['reportID'], 'address' => $one['address'], 'reports' => 0, 'counted' => 0];
        }
        $byHash[$same]['reports'] += $one['reports'];
        $byHash[$same]['counted'] += $one['counted'];
    }
    $choices['list'] = array_values($byHash);

    return $choices;
}

/**
 * ⚖️ The web addresses kept with the reports about these codes, opened for the
 *    admin screen (decision 0137): each different address once, the one
 *    reported first at the top, with how many reports named it. Reports dealt
 *    with count too: their address is kept while the code is suspended. Of a
 *    code with very many reports only the first and the last ones are opened, half
 *    of CUERCODE_ABUSE_ADDRESSES_PER_CODE each: a flood of reports can then hide
 *    neither what was reported first nor what came last (#225).
 *
 * @param array<int, int> $redirectIds
 * @param bool            $openOnly Only reports nobody has dealt with
 * @return array<int, array{list: array<int, array{address: string, unreadable: bool, hash: string, reportID: int, reports: int, counted: int, notDismissed: int, firstAt: string}>, notLookedAt: int}>|null
 *         By the code's number, only codes with any; address is '' when it cannot be opened here; hash: its
 *         fingerprint ('' = none); reportID: the first report that names it; counted: how many of its reports
 *         passed the human check; notLookedAt: the reports in between. Null when it cannot be read
 */
function abuseReportedAddressesOf(array $redirectIds, bool $openOnly = false): ?array
{
    if ($redirectIds === []) {
        return [];
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $openSql = '';
    if ($openOnly) {
        $openSql = " AND `status` IN ('new', 'reviewing')";
    }
    $half  = intdiv(CUERCODE_ABUSE_ADDRESSES_PER_CODE, 2);
    $found = [];
    try {
        $ready = recordColumnReady('tblAbuseReports', 'reportedAddress');
        if ($ready === null) {
            return null;
        }
        if (!$ready) {
            return [];
        }
        $stmt = dbQuery(
            'SELECT `k`.`redirectID`, `k`.`reportID`, `k`.`reportedAddress`, `k`.`status`, `k`.`countedForSuspension`, `k`.`createdAt`, `k`.`total` FROM ('
            . 'SELECT `redirectID`, `reportID`, `reportedAddress`, `status`, `countedForSuspension`, `createdAt`, COUNT(*) OVER (PARTITION BY `redirectID`) AS `total`, '
            . 'ROW_NUMBER() OVER (PARTITION BY `redirectID` ORDER BY `reportID`) AS `place` FROM `tblAbuseReports` '
            . 'WHERE `reportedAddress` IS NOT NULL AND `redirectID` IN (' . implode(', ', array_fill(0, count($redirectIds), '?')) . ')' . $openSql
            . ') AS `k` WHERE `k`.`place` <= ? OR `k`.`place` + ? > `k`.`total` ORDER BY `k`.`reportID`',
            str_repeat('i', count($redirectIds) + 2),
            array_merge(array_values($redirectIds), [$half, $half])
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['reportedAddress'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    foreach ($rows as $row) {
        $code       = (int) $row['redirectID'];
        $address    = (string) $row['reportedAddress'];
        $unreadable = isset($row['addressUnreadable']);
        if ($address === '' && !$unreadable) {
            // 🧹 Emptied: nothing is kept any more.
            continue;
        }
        if (!isset($found[$code])) {
            $found[$code] = ['list' => [], 'notLookedAt' => max(0, (int) $row['total'] - 2 * $half)];
        }
        // 🔁 Many reports of one address are one line; so are all that cannot be opened.
        $same = 'address:' . $address;
        if (!isset($found[$code]['list'][$same])) {
            $hash = '';
            if (!$unreadable) {
                try {
                    $hash = webLinkAddressFingerprint($address);
                } catch (\Throwable $e) {
                    // 🔑 No encryption key: it is shown, but cannot be compared.
                    $hash = '';
                }
            }
            $found[$code]['list'][$same] = ['address' => $address, 'unreadable' => $unreadable, 'hash' => $hash, 'reportID' => (int) $row['reportID'], 'reports' => 0, 'counted' => 0, 'notDismissed' => 0, 'firstAt' => (string) $row['createdAt']];
        }
        $found[$code]['list'][$same]['reports']++;
        if ((int) $row['countedForSuspension'] === 1) {
            $found[$code]['list'][$same]['counted']++;
        }
        if ((string) $row['status'] !== 'dismissed') {
            $found[$code]['list'][$same]['notDismissed']++;
        }
    }
    foreach ($found as $code => $facts) {
        $found[$code]['list'] = array_values($facts['list']);
    }

    return $found;
}

/**
 * 🔎 The code an admin typed (the code, or the printed address), or null.
 *
 * @param string $typed
 * @return int|null tblQRRedirects.redirectID
 */
function abuseFindRedirectIdByCode(string $typed): ?int
{
    $code = abuseReportCodeFromText($typed);
    if ($code === '') {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `shortCode` = ? LIMIT 1', 's', [$code]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['redirectID'];
}
