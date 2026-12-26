<?php
/**
 * ==============================================================================
 * ⚙️ CueRCode - Admin settings editor (task 7n Phase 1C)
 * ==============================================================================
 *
 * Path: _functions/fn_admin_settings.php
 *
 * Everything behind /admin/settings/: the owner can type in the Microsoft 365
 * email details, the retention periods, the VAT switch, the free-trial switch
 * and the other settings listed in plan §7.2 - without a secret ever being
 * shown, logged or written to the change log.
 *
 *   1. 📋 The REGISTRY (adminSettingsRegistry()). One entry per setting the
 *      screen may touch: its words, its kind (secret / text / email / ...),
 *      its limits and the row it belongs to. Nothing outside the registry can
 *      be saved from this screen, so a hand-made form cannot reach any other
 *      setting.
 *   2. ✅ VALIDATORS (pure, no database): adminSettingsValidateValue(),
 *      adminSettingsSecretIntent(), adminSettingsProcessSection().
 *   3. 💾 adminSaveSetting() (plan §6.6): refuses locked and non-editable
 *      keys, saves through setConfig() and writes the audit row IN THE SAME
 *      TRANSACTION, so a change never exists without its audit row.
 *   4. 🔌 Two actions: "Check Microsoft connection" and "Send me a test
 *      email" (each audited).
 *   5. 🧱 Small HTML builders for the settings forms (the page owns the
 *      <form> tags and the CSRF field; these build what is inside).
 *
 * 🤫 SECRETS (plan §7.2): a secret box is ALWAYS drawn empty. An empty box
 *    means "keep what is stored". A separate "Remove" tick clears it. The
 *    stored value is never read into the page: only "Set" / "Not set" and the
 *    last-changed time. The audit log records only "set", "replaced" or
 *    "cleared". Error messages never repeat what was typed.
 *
 * 🔒 LOCKED: the three charging switches, every "*_cache" row and the rows
 *    marked not-editable can never be changed from here, even by a hand-made
 *    request (adminSettingsKeyIsLocked()).
 *
 * 🔗 dynamic_qr_enabled (WP4c, #166) is on this screen, off by default, and
 *    can only be switched ON after "Test connection" has passed in the last
 *    hour with no change to the Go2My.Link settings since
 *    (adminSettingsDynamicSwitchOnProblem(), checked inside adminSaveSetting()
 *    so no save path can skip it). Switching it off is always allowed.
 *
 * House rules kept here: full multi-line PHP (no ??, ternaries, arrow
 * functions, match or first-class callables), MySQLi prepared statements only
 * (through dbQuery()), back-quoted SQL identifiers, #[\SensitiveParameter] on
 * every parameter that can hold a secret.
 *
 * 📦 LOADING: not loaded by bootstrap.php. /admin/settings/ loads it after the
 *    gate. Loading defines constants and functions only (no database call, no
 *    output) - the tests rely on that.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-25 (task 7n Phase 1C, #31)
 * @see         .claude/plans/7n-admin-commerce-plan.md §6.6, §6.7, §7.1, §7.2, §9 Phase 1C
 * @see         _functions/fn_admin.php - the gate, re-confirmation, audit trail and HTML helpers used here
 * @see         _functions/fn_config.php - setConfig() / getConfig()
 * @see         public_html/admin/settings/index.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $adminSettingsScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $adminSettingsScriptFilename = '';
}
if (basename($adminSettingsScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// 📦 The admin functions this file builds on (audit helpers, HTML helpers).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
// 🏷️ #210 P1: siteCopyCurrent() - which copy of the site this is. #210 P3:
//    siteCopySettingSaveRefusal(), siteCopyAuditKey() and the rest of the
//    per-copy settings layer (pure on loading; fn_config.php loads it too).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
// ⏱️ #210 P6: siteCopyJobLimitFacts() - the test sites' job time limits.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
// 🔐 #225: the "encrypt stored codes" switch and its switch-on check.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
// 🗓️ #232: how long codes are kept (pure on loading).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php'; // ⌛ #237: the number of days for unconfirmed accounts
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_key_expiry.php'; // ⏳ #236: when an API key ends
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_key_reminders.php'; // 📧 #236: who is told before it does
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php'; // 🔗 #27: short links for web-link codes
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php'; // 🔁 #236: how long an app may repeat a request safely
// 🚦 The API limits (apiLimitSettings()).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_auth.php';

// 📏 The sizes of the "emailed link" limits live in ONE place (fn_auth.php), so
//    this editor and the code that enforces them cannot disagree. The site's
//    start-up loads fn_auth.php already; this only matters for a test or tool
//    that loads this file alone.
if (!function_exists('authLinkRequestLimitBounds')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_auth.php';
}

// 🌍 The trusted-forwarding-server range reader (decision 0015) is used for
//    the trusted_proxy_ips box. Never copied here.
if (!function_exists('clientIpParseRangeList')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_client_ip.php';
}

// 🤖 The human-check waiting-time limits, outage rules and form limit (#163)
//    live in ONE place, so this editor and the code that uses them cannot
//    disagree. Pure on loading.
if (!defined('CUERCODE_HUMAN_CHECK_MIN_TIMEOUT')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_human_check.php';
}

// ✉️ The no-JavaScript route's limits (decision 0038), from ONE place. Pure on loading.
if (!function_exists('noScriptRouteBounds')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_no_script_route.php';
}

// 💷 Currency facts and the currency-list reader (billing_currencies, task 7n
//    Phase 2). Pure: loading it defines functions only.
if (!function_exists('moneyParseCurrencyList')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_money.php';
}

// 🔗 #165: the Go2My.Link waiting-time limits and the "Test connection"
//    check live in ONE place. Pure on loading.
if (!function_exists('go2mylinkTestConnection')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_go2mylink.php';
}

// 🛡️ #168: the link-safety providers, their waiting-time limits and the
//    keeping period of the link-safety records. Pure on loading.
if (!function_exists('urlReputationParseProviderList')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_url_reputation.php';
}

// 🔗 Decision 0049 (#183): the refused short-link services' list reader. Pure on loading.
if (!function_exists('dynamicQrParseRefusedHostList')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
}

// 📣 #169: the abuse-report limits' setting names. Pure on loading.
if (!function_exists('abuseReportSettings')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
}

// 🗑️ #179 and decision 0046: the error-log, visitor-details and abuse-report
//    periods' defaults (CUERCODE_ERROR_LOG_RETENTION_DAYS_DEFAULT and friends) live in
//    fn_email.php with the clean-up that uses them. That file defines
//    constants and functions only on loading.
if (!defined('CUERCODE_ERROR_LOG_RETENTION_DAYS_DEFAULT')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email.php';
}

// 📏 Decision 0068: the logo picture size limit's name, default and bounds
//    live with the logo code that applies them. Pure on loading.
if (!defined('CUERCODE_SETTING_LOGO_MAX_SIDE')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_logo.php';
}

// 📐 Decision 0070 (#207): the picture-size cap's name, default and bounds
//    live with the code that applies them. Pure on loading.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_limits.php';

// 🔢 #185: the daily link-check cap and the trust settings' names and
//    defaults. Pure on loading.
if (!defined('CUERCODE_SETTING_LINK_CHECK_DAILY_CAP')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
}
// ↩️ Decision 0059: the change limits' names and defaults. Pure on loading.
if (!defined('CUERCODE_DYNAMIC_CHANGE_LIMIT_SETTINGS')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
}
// 🖼️ #195 L3: the hourly picture limit's name and default. Pure on loading.
if (!defined('CUERCODE_SETTING_PICTURES_PER_HOUR')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
}

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var int Longest secret accepted, in characters (plan §7.2). */
if (!defined('CUERCODE_ADMIN_SECRET_MAX_LENGTH')) {
    define('CUERCODE_ADMIN_SECRET_MAX_LENGTH', 2048);
}

/** @var int Test emails allowed per window (plan §7.1). */
if (!defined('CUERCODE_ADMIN_TEST_EMAIL_MAX')) {
    define('CUERCODE_ADMIN_TEST_EMAIL_MAX', 5);
}

/** @var int The test-email window, in seconds (10 minutes). */
if (!defined('CUERCODE_ADMIN_TEST_EMAIL_WINDOW_SECONDS')) {
    define('CUERCODE_ADMIN_TEST_EMAIL_WINDOW_SECONDS', 600);
}

/** @var int "Check Microsoft connection" attempts allowed per window, per admin (counted from the audit log). */
if (!defined('CUERCODE_ADMIN_TEST_GRAPH_MAX')) {
    define('CUERCODE_ADMIN_TEST_GRAPH_MAX', 10);
}

/** @var int Go2My.Link "Test connection" attempts allowed per window, per admin (counted from the audit log, #165). */
if (!defined('CUERCODE_ADMIN_TEST_GO2MYLINK_MAX')) {
    define('CUERCODE_ADMIN_TEST_GO2MYLINK_MAX', 10);
}

/**
 * @var string The reason text on the audit row written BEFORE a test runs.
 *             The limits count these rows (one per attempt); the row written
 *             afterwards carries CUERCODE_ADMIN_TEST_RESULT_REASON instead.
 */
if (!defined('CUERCODE_ADMIN_TEST_ATTEMPT_REASON')) {
    define('CUERCODE_ADMIN_TEST_ATTEMPT_REASON', 'Test started (the result is in the next entry)');
}

/** @var string The reason text on the audit row that records how a test ended. */
if (!defined('CUERCODE_ADMIN_TEST_RESULT_REASON')) {
    define('CUERCODE_ADMIN_TEST_RESULT_REASON', 'Test finished');
}

/** @var string The reason text on the audit row of a test refused by the limit (final review N-1). */
if (!defined('CUERCODE_ADMIN_TEST_LIMITED_REASON')) {
    define('CUERCODE_ADMIN_TEST_LIMITED_REASON', 'Refused: too many tests in 10 minutes (the test was not run)');
}

/**
 * @var string Added to a test's action name on the row written BEFORE it runs
 *             (final review N-2): "setting.test_graph.started". The row's
 *             outcome column can only say success, refused or failed - the
 *             database upgrade tool only ever adds, and widening that list
 *             would mean rewriting the column - so the action name is what
 *             says "started".
 */
if (!defined('CUERCODE_ADMIN_TEST_STARTED_SUFFIX')) {
    define('CUERCODE_ADMIN_TEST_STARTED_SUFFIX', '.started');
}

/** @var int Minutes a passing Go2My.Link "Test connection" lets dynamic codes be switched on (WP4c, #166). */
if (!defined('CUERCODE_ADMIN_DYNAMIC_SWITCH_TEST_MINUTES')) {
    define('CUERCODE_ADMIN_DYNAMIC_SWITCH_TEST_MINUTES', 60);
}

/** @var array<int, string> The settings a passing connection test vouches for: a change to any of them after the test means testing again. */
if (!defined('CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS')) {
    define('CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS', ['go2mylink_api_base_url', 'go2mylink_api_key', 'go2mylink_timeout_seconds', 'dynamic_redirect_base_url', 'site_url']);
}

/** @var string $_SESSION key holding the times of recent test emails. */
if (!defined('CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY')) {
    define('CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY', 'cuercode_admin_test_email_times');
}

// ==============================================================================
// 🧠 PURE: locked keys (plan §6.6 step 2)
// ==============================================================================

/**
 * 🔒 The settings nobody can change from the admin screens, by name.
 *
 * @return array<int, string>
 */
function adminSettingsLockedKeys(): array
{
    return [
        'billing_price_points_enabled',
        'billing_discounts_enabled',
        'billing_payg_enabled',
        'graph_token_cache',
        'app_version',
        'app_phase',
        'api_version',
        'encryption_algorithm',
    ];
}

/**
 * 🔒 Is this setting locked? True for the names above and for every key that
 *    ends in "_cache" (runtime caches nobody should hand-edit). PURE.
 *
 * @param string $key Setting key
 * @return bool
 */
function adminSettingsKeyIsLocked(string $key): bool
{
    if (in_array($key, adminSettingsLockedKeys(), true)) {
        return true;
    }

    if (str_ends_with($key, '_cache')) {
        return true;
    }

    return false;
}

/**
 * 💳 The charging switches shown "Off (locked)" on the prices section.
 *
 * @return array<string, string> key => plain label
 */
function adminSettingsChargingSwitches(): array
{
    return [
        'billing_price_points_enabled' => 'Prices from the price list',
        'billing_discounts_enabled'    => 'Discount codes',
        'billing_payg_enabled'         => 'Pay-as-you-go credits',
    ];
}

// ==============================================================================
// 📋 PURE: the sections and the registry (plan §7.2)
// ==============================================================================

/**
 * 📑 The sections, in page order.
 *
 * @return array<string, array{saveLabel: string, title: string, icon: string, intro: string}> saveLabel = the words on the section's own Save button
 */
function adminSettingsSections(): array
{
    return [
        'website' => [
            'saveLabel' => 'Save website address',
            'title' => 'Website address',
            'icon'  => 'fa-solid fa-globe',
            'intro' => 'The address people use to reach the site. Links in emails (verify your email, reset your password), the sign-in callback addresses below, the main-address and share-preview tags of every page and the example addresses on the developer pages are all built from it, so set it BEFORE you turn email on. On the live site this is the live address. Each test site keeps its own (decision 0083): set it on the test site itself, and the live value is not changed. If Microsoft or Google sign-in is switched on, register the new callback addresses with them first, or sign-in will stop working; sign-ins in progress during the change also fail.',
        ],
        'email' => [
            'saveLabel' => 'Save email settings',
            'title' => 'Email (Microsoft 365)',
            'icon'  => 'fa-solid fa-envelope',
            'intro' => 'The site sends its emails (account verification, password resets) through a Microsoft 365 mailbox. Fill in the details from your Microsoft Entra app registration, use "Check Microsoft connection", then turn email on. Also make sure the cron job that sends queued emails is set up (see the install notes).',
        ],
        'email-records' => [
            'saveLabel' => 'Save record periods',
            'title' => 'Email records and logs',
            'icon'  => 'fa-solid fa-broom',
            'intro' => 'After how many days the personal details are removed from old records: from the record of each sent or given-up email (the same two periods apply to the email activity-log entries, which name the recipient), from error-log entries and from activity entries. The bare records stay, with their dates, so that problems can still be traced. Whole days, 1 to 3650. The scheduled email queue job does the clean-up. The privacy page shows the periods set here.',
        ],
        'signin' => [
            'saveLabel' => 'Save sign-in provider settings',
            'title' => 'Sign in with Microsoft or Google',
            'icon'  => 'fa-solid fa-right-to-bracket',
            'intro' => 'Lets people sign in with a Microsoft or Google account. Everything stays off until the main switch and the provider switch are both on and the client ID and secret are set.',
        ],
        'bot' => [
            'saveLabel' => 'Save human check settings',
            'title' => 'Human check (bot protection)',
            'icon'  => 'fa-solid fa-robot',
            'intro' => 'A short check that a visitor is a person, on the forms to create an account, sign in, reset a password and ask for a new verification link (and the same JSON routes). It stays off until a provider\'s site key AND secret key are both entered. On "Automatic", every provider with both keys is used, in the order Cloudflare Turnstile, Google reCAPTCHA, hCaptcha: the next one takes over while one is down. Get the keys from the provider\'s own dashboard and add this site\'s address there. The privacy page names the providers in use. If the check ever locks everyone out (including you), run php _includes/cli/human_check.php off on the server.',
        ],
        'dynamic' => [
            'saveLabel' => 'Save dynamic QR settings',
            'title' => 'Dynamic QR codes (Go2My.Link)',
            'icon'  => 'fa-solid fa-arrows-rotate',
            'intro' => 'A dynamic code prints a short address on QRmy.Link, and Go2My.Link (the sister link service) sends each scan on to the code\'s destination. Enter the Go2My.Link API address and key, save, then use "Test connection": it creates and changes no link on Go2My.Link (Go2My.Link still records the calls in its request log and counts them towards the key\'s request limit). Dynamic codes stay switched off until you switch them on below, which is only possible within an hour of a passing "Test connection" with no change to these settings since, and once the Google Web Risk key is saved (the link-safety check, decision 0029). Once on, members make and manage their codes on My dynamic codes and from the generator, as well as through the API; codes the link service could not confirm are settled on the "Held dynamic codes" screen.',
        ],
        'abuse' => [
            'saveLabel' => 'Save abuse report settings',
            'title' => 'Abuse reports and takedowns',
            'icon'  => 'fa-solid fa-flag',
            'intro' => 'Anyone can report a dynamic QR code that leads somewhere harmful on the public /report/ page. Every report is emailed to the abuse mailbox (up to the hourly number below) and listed on /admin/abuse/, where you suspend a code, lift a suspension with a written reason, or mark a report as dealt with. A code is suspended automatically when enough different people report it within the window below (decision 0034); only reports that passed the human check count (none count while it is switched off, decision 0048), and the reporters must come from different addresses and different networks. The takedown promise is shown on the report page, the suspended-code page and in the emails.',
        ],
        'paypal' => [
            'saveLabel' => 'Save PayPal settings',
            'title' => 'PayPal',
            'icon'  => 'fa-brands fa-paypal',
            'intro' => 'Stored safely now; used when checkout is built (task #26). Charging stays off.',
        ],
        'prices' => [
            'saveLabel' => 'Save prices, VAT and refunds',
            'title' => 'Prices, VAT and refunds',
            'icon'  => 'fa-solid fa-sterling-sign',
            'intro' => 'How prices are described on the pricing page, the money-back period, which currencies prices can be set in, and the price promise for existing customers. The Terms page must say the same refund period (task #38). The prices themselves are set on the Plans screen.',
        ],
        'trials' => [
            'saveLabel' => 'Save free trial settings',
            'title' => 'Free trials',
            'icon'  => 'fa-solid fa-gift',
            'intro' => 'Saved now; nothing changes for visitors until the trial sign-up flow is built.',
        ],
        'generator' => [
            'saveLabel' => 'Save generator settings',
            'title' => 'QR code generator',
            'icon'  => 'fa-solid fa-qrcode',
            'intro' => 'Limits on what visitors may put into a QR code and get out of it (decisions 0068 and 0070), and whether what codes contain is stored encrypted (decision 0106).',
        ],
        'api' => [
            'saveLabel' => 'Save API limits',
            'title' => 'API',
            'icon'  => 'fa-solid fa-plug',
            'intro' => 'How often the API may be called without a working API key, counted for each visitor address, and how long an app may repeat a request safely. The limits of an API key are not here: they come from the plan of the account it belongs to (Plans and prices), or from a higher number for one person (People\'s own limits). A change applies from the next call. On a test site the lower of the live value and its own applies to the call limits; the time for repeating a request is changed on the live site only.',
        ],
        // ⏳ #236 (decision 0107)
        'api-keys' => [
            'saveLabel' => 'Save API key settings',
            'title' => 'API keys',
            'icon'  => 'fa-solid fa-key',
            'intro' => 'When an API key ends by itself, how long the old one works after a key is replaced (decision 0107), and who is emailed before a key ends (decision 0117). The keys themselves are on the API keys screen. An ended key is kept and marked, never deleted, and never works again by itself. Reminders are sent by the live site\'s scheduled email job, and only while email is switched on. These apply to every copy of the site, so they are changed on the live site only. Until database upgrade 0060 is applied, keys do not end by themselves and replacing one stops the old key at once.',
        ],
        'code-keeping' => [
            'saveLabel' => 'Save keeping times',
            'title' => 'How long QR codes are kept',
            'icon'  => 'fa-solid fa-calendar-days',
            'intro' => 'Codes that nobody saved are deleted, with their pictures, when their time has passed (decisions 0108 and 0109). An account may choose its own time, within the limits below, on its account page, and an app may ask for a time with each code (keep_days). The scheduled email queue job does it every minute; the admin home page shows how it is going. Deleting cannot be undone. A saved code is kept until its owner deletes it (unless it was saved with a time asked for), and the picture of a dynamic code is never deleted by this. A new code gets its last day when it is made, so these numbers affect new codes, with one exception given below. Codes made before this was added have no last day and are left alone, except that those with no known maker are given one once stored codes are encrypted (at least 7 days ahead, whatever these numbers say). Changing these never shortens the time of a code that is already made, apart from that exception. The privacy page shows these numbers.',
        ],
        'admin-security' => [
            'saveLabel' => 'Save admin security settings',
            'title' => 'Admin security',
            'icon'  => 'fa-solid fa-user-shield',
            'intro' => 'How long "confirm your password" lasts in the admin area, the time zone used to show dates, which forwarding servers the site trusts when working out a visitor\'s address, and how often someone may ask for a new verification link or a password-reset link.',
        ],
    ];
}

/**
 * 🧱 One registry entry, with every optional piece given its default. PURE.
 *
 * @param array<string, mixed> $field The pieces that differ from the defaults
 * @return array<string, mixed>
 */
function adminSettingsField(array $field): array
{
    $defaults = [
        'key'          => '',
        'section'      => '',
        'subgroup'     => '',
        'label'        => '',
        'help'         => '',
        'kind'         => 'text',
        'group'        => 'general',
        'type'         => 'string',
        'description'  => '',
        'min'          => null,
        'max'          => null,
        'maxLength'    => 255,
        'options'      => [],
        'secretFormat' => '',
        'allowEmpty'   => true,
        'afterSave'    => '',
        'confirmText'  => '',
        'rowOptional'  => false,
        // 🈳 #232: a number that may be left blank, or blanked again, because
        //    blank has a meaning of its own ("not known").
        'mayBeBlank'   => false,
        // 📌 Final review M-3: for a 'rowOptional' setting, the value the
        //    code uses while no row is saved (shown to the admin, never saved
        //    unless they type it). Null = none to show.
        'default'      => null,
    ];

    return array_merge($defaults, $field);
}

/**
 * 📋 The registry: every setting the screen may change (plan §7.2). The ORDER
 *    here is the order on the page. Keyed by setting key.
 *
 * "group", "type" and "description" must match the seeded row (a test checks
 * this against seed_data.sql and migration 0002); they are used only when the
 * row is missing.
 *
 * @return array<string, array<string, mixed>>
 */
function adminSettingsRegistry(): array
{
    $fields = [];

    // ------------------------------------------------------ 0. Website address
    $fields[] = adminSettingsField([
        'key' => 'site_url', 'section' => 'website', 'kind' => 'site_url', 'group' => 'general', 'type' => 'url',
        'label' => 'Website address used in emailed links',
        'help' => 'Start with https:// and give only the website name, for example https://www.example.com. No page path, no port, no IP number and no localhost; a trailing slash is removed for you. Emailed links, the Microsoft and Google callback addresses, the main-address and share-preview tags of every page, and the example addresses on the developer pages are all built from this.',
        'allowEmpty' => false, 'maxLength' => 253,
        'description' => 'The base URL of the website',
    ]);

    // ------------------------------------------- 0a. API limits (plan 1.6, #236)
    $apiLimitWords = [
        'api_rate_limit_anonymous'   => ['Without a key', 'Calls that send no key, for example to the list of code types or the bulk generator.'],
        'api_rate_limit_csrf'        => ['The website\'s own pages', 'Previews and codes made on this website, with or without JavaScript. A preview counts as a call, so a low number makes the generator stop answering while somebody is designing a code.'],
        'api_rate_limit_refused_key' => ['Keys that do not work', 'Calls with a wrong, ended or switched-off key. They are counted apart, so they use up nobody else\'s calls, and a working key from the same address is never held back.'],
    ];
    foreach (apiLimitSettings() as $apiLimitKey => $apiLimitFacts) {
        if (str_ends_with($apiLimitKey, '_per_min')) {
            $apiLimitPeriod = 'a minute';
        } else {
            $apiLimitPeriod = 'a day';
        }
        [$apiLimitName, $apiLimitHelp] = $apiLimitWords[substr($apiLimitKey, 0, -strlen('_per_min'))];
        $fields[] = adminSettingsField([
            'key' => $apiLimitKey, 'section' => 'api', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
            'label' => $apiLimitName . ': most calls ' . $apiLimitPeriod . ' from one address',
            'help' => $apiLimitHelp . ' Whole number, 1 to ' . number_format($apiLimitFacts['max']) . '. The default is ' . number_format($apiLimitFacts['default']) . '.',
            // 🌱 Only the two anonymous limits have a row in seed_data.sql.
            'min' => 1, 'max' => $apiLimitFacts['max'], 'rowOptional' => !str_starts_with($apiLimitKey, 'api_rate_limit_anonymous'), 'default' => $apiLimitFacts['default'],
            'description' => 'API: ' . $apiLimitName . ', most calls ' . $apiLimitPeriod . ' from one address. Anything but a whole number from 1 to ' . $apiLimitFacts['max'] . ' means the default of ' . $apiLimitFacts['default'] . '.',
        ]);
    }

    // 🔁 Sending a request again without making a second code (plan 1.9, #236).
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_RETRY_LABEL_HOURS, 'section' => 'api', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
        'label' => 'An app may repeat a request safely for (hours)',
        'help' => 'Whole hours, ' . CUERCODE_API_RETRY_LABEL_HOURS_MIN . ' to ' . CUERCODE_API_RETRY_LABEL_HOURS_MAX . '. The default is ' . CUERCODE_API_RETRY_LABEL_HOURS_DEFAULT . '. An app can label its request (the Idempotency-Key header); the same label and request in this time give back the same code instead of a second one. A change affects labels sent for the first time from now on.',
        'min' => CUERCODE_API_RETRY_LABEL_HOURS_MIN, 'max' => CUERCODE_API_RETRY_LABEL_HOURS_MAX, 'rowOptional' => true, 'default' => CUERCODE_API_RETRY_LABEL_HOURS_DEFAULT,
        'description' => 'Hours an app may repeat a labelled API request and get the same code',
    ]);

    // ------------------------------------------- 0a. API keys (decision 0107, #236)
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_UNUSED_MONTHS, 'section' => 'api-keys', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
        'label' => 'An API key ends when it has not been used for (months)',
        'help' => 'Whole months, ' . CUERCODE_API_KEY_UNUSED_MONTHS_MIN . ' to ' . CUERCODE_API_KEY_UNUSED_MONTHS_MAX . '. The default is ' . CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT . '. Counted from the last use; for a key that has never been used, from when it was made or last replaced. A change gives every working key a new end date at once. Making this SHORTER ends the keys that have already been unused for longer, straight away. Making it longer never brings back a key that has ended.',
        'min' => CUERCODE_API_KEY_UNUSED_MONTHS_MIN, 'max' => CUERCODE_API_KEY_UNUSED_MONTHS_MAX, 'rowOptional' => true, 'default' => CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT,
        'afterSave' => 'api_key_end_dates',
        'confirmText' => 'I understand that keys already unused for longer than a shorter time stop working at once.',
        'description' => 'Months an API key may go unused before it ends (decision 0107)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_OVERLAP_DAYS, 'section' => 'api-keys', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
        'label' => 'After a key is replaced, the old one keeps working for (days)',
        'help' => 'Whole days, 0 to ' . CUERCODE_API_KEY_OVERLAP_DAYS_MAX . '. The default is ' . CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT . '; 0 stops the old key at once. The account holder can always choose to stop it at once. A change affects keys replaced from now on.',
        'min' => 0, 'max' => CUERCODE_API_KEY_OVERLAP_DAYS_MAX, 'rowOptional' => true, 'default' => CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT,
        'description' => 'Days the old secret of a replaced API key keeps working, 0 = none (decision 0107)',
    ]);
    // 📧 Decision 0117: who is told before a key ends, and when.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_REMINDER_DAYS, 'section' => 'api-keys', 'kind' => 'day_list', 'group' => 'api', 'type' => 'string', 'maxLength' => 100,
        'label' => 'Send a reminder this many days before a key ends',
        'help' => 'Whole days from 0 to ' . CUERCODE_API_KEY_REMINDER_DAYS_MAX . ', separated by commas, at most ' . CUERCODE_API_KEY_REMINDER_COUNT_MAX . '. The default is ' . CUERCODE_API_KEY_REMINDER_DAYS_DEFAULT . '. 0 means "when it has ended". Type ' . CUERCODE_API_KEY_REMINDER_NONE . ' to send none. Each goes once; using the key cancels the rest until next time. A reminder longer than about half the time a key may go unused is left out, or a key in regular use would set it off again and again.',
        'rowOptional' => true, 'default' => CUERCODE_API_KEY_REMINDER_DAYS_DEFAULT,
        'description' => 'Days before an API key ends to send a reminder, 0 = when it has ended, none = never (decision 0117)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_OVERLAP_REMINDER_DAYS, 'section' => 'api-keys', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
        'label' => 'Remind about a replaced key this many days before the old one stops',
        'help' => 'Whole days, 0 to ' . CUERCODE_API_KEY_OVERLAP_DAYS_MAX . '. The default is ' . CUERCODE_API_KEY_OVERLAP_REMINDER_DAYS_DEFAULT . '; 0 sends none. It goes once, and only when a program has used the old key since it was replaced and in the last ' . CUERCODE_API_KEY_OVERLAP_USED_DAYS . ' days.',
        'min' => 0, 'max' => CUERCODE_API_KEY_OVERLAP_DAYS_MAX, 'rowOptional' => true, 'default' => CUERCODE_API_KEY_OVERLAP_REMINDER_DAYS_DEFAULT,
        'description' => 'Days before the old secret of a replaced API key stops to send a reminder, 0 = none (decision 0117)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_REMIND_OWNER, 'section' => 'api-keys', 'kind' => 'bool', 'group' => 'api', 'type' => 'boolean',
        'label' => 'Email these reminders to the account the key belongs to',
        'help' => 'On by default. Goes to the account\'s own email address and names the key by its name and first characters, never the whole key. Nothing goes to a suspended or deleted account.',
        'rowOptional' => true, 'default' => '1',
        'description' => 'Email API key reminders to the account owner (decision 0117)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_REMIND_ADMINS, 'section' => 'api-keys', 'kind' => 'bool', 'group' => 'api', 'type' => 'boolean',
        'label' => 'Email these reminders to every Global Admin',
        'help' => 'On by default. One email about all the keys, by account number only.',
        'rowOptional' => true, 'default' => '1',
        'description' => 'Email API key reminders to the Global Admins (decision 0117)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_API_KEY_REMINDER_ADMIN_HOURS, 'section' => 'api-keys', 'kind' => 'int', 'group' => 'api', 'type' => 'integer',
        'label' => 'Hours between two of these emails to the Global Admins',
        'help' => 'Whole hours, 1 to ' . CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_MAX . '. The default is ' . CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_DEFAULT . '. Keys that reach a reminder in between wait for the next one.',
        'min' => 1, 'max' => CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_MAX, 'rowOptional' => true, 'default' => CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_DEFAULT,
        'description' => 'Least hours between two API key emails to the Global Admins (decision 0117)',
    ]);

    // ------------------------------------------- 0b. Generator (decision 0068)
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LOGO_MAX_SIDE, 'section' => 'generator', 'kind' => 'int', 'group' => 'qr_defaults', 'type' => 'integer',
        'label' => 'Largest logo picture (pixels on its longer side)',
        'help' => 'Whole number, ' . CUERCODE_LOGO_MAX_SIDE_MIN . ' to ' . CUERCODE_LOGO_MAX_SIDE_MAX . '. The default is ' . CUERCODE_LOGO_MAX_SIDE_DEFAULT . '. A PNG, JPEG, GIF or WebP logo wider or taller than this is made smaller in the visitor\'s browser before it is sent (keeping its shape and see-through parts); without JavaScript, and through the API, it is refused with a plain message. SVG logos are not limited by it. Above 2000 a large code with a large logo may need more memory than shared hosting gives one request (#205).',
        'min' => CUERCODE_LOGO_MAX_SIDE_MIN, 'max' => CUERCODE_LOGO_MAX_SIDE_MAX, 'rowOptional' => true, 'default' => CUERCODE_LOGO_MAX_SIDE_DEFAULT,
        'description' => 'Largest uploaded logo picture, in pixels on its longer side (decision 0068)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_PICTURE_MAX_SIZE, 'section' => 'generator', 'kind' => 'int', 'group' => 'qr_defaults', 'type' => 'integer',
        'label' => 'Largest PNG, JPEG, GIF or WebP code (pixels)',
        'help' => 'Whole number, ' . CUERCODE_PICTURE_MAX_SIZE_MIN . ' to ' . CUERCODE_PICTURE_MAX_SIZE_MAX . '. The default is ' . number_format(CUERCODE_PICTURE_MAX_SIZE_DEFAULT) . ' (decision 0070). A code asked for larger in one of these picture formats is made at this size, with a note suggesting SVG or PDF, which can always be up to ' . number_format(CUERCODE_PICTURE_MAX_SIZE_MAX) . ' pixels. A picture is held in memory dot by dot while it is made: on shared hosting with 128 MB a 4,000-pixel PNG does not fit (#207), so raise this only if your web host gives more memory.',
        'min' => CUERCODE_PICTURE_MAX_SIZE_MIN, 'max' => CUERCODE_PICTURE_MAX_SIZE_MAX, 'rowOptional' => true, 'default' => CUERCODE_PICTURE_MAX_SIZE_DEFAULT,
        'description' => 'Largest PNG, JPEG, GIF or WebP code, in pixels (decision 0070)',
    ]);

    // 🔐 #225: off by default. See CUERCODE_SETTING_CONTENT_ENCRYPT.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CONTENT_ENCRYPT, 'section' => 'generator', 'kind' => 'bool', 'group' => 'qr_defaults', 'type' => 'boolean',
        'label' => 'Encrypt stored codes (every copy of the site is ready)',
        'help' => 'Off by default. While it is on, what a new or redrawn code contains, its style and its picture are stored encrypted, and so is the style kept with each new dynamic code (including its frame wording and uploaded logo; its destination address is not). Turn it on ONLY when every copy of the site that shares this database (live and every test site) runs the current program, has database upgrade 0047 and has the same content key in auth_creds.php (Code encryption in the admin menu must say "Same key" for each). A copy still running an older program would send out the encrypted file instead of the picture, redraw encrypted codes as empty ones and not clear them when an account is deleted. While it is on, a copy without the right key stores nothing: the code is made and shown, but not saved, and dynamic codes cannot be made. Turning it off later does not decrypt anything, so do not go back to an older program after encrypting. Codes stored before are then encrypted by the scheduled job: see Code encryption in the admin menu. Back up the database and the stored pictures first. Set on the live site only.',
        'default' => '0', 'rowOptional' => true,
        'confirmText' => 'I have checked that every copy of the site runs the current program and holds the same content key.',
        'description' => 'Store new code contents and pictures encrypted (every copy is ready)',
    ]);

    // ------------------------------------ 0c. Keeping codes (#232, 0108, 0109)
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS, 'section' => 'code-keeping', 'kind' => 'int', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Keep a code made without an account for (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . '. The default is ' . CUERCODE_CODE_KEEP_ANONYMOUS_DAYS_DEFAULT . ' (decision 0108). Making this SHORTER also shortens the time of codes already made, so codes older than the new number are deleted within minutes and cannot be brought back. Making it longer affects new codes only.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'default' => CUERCODE_CODE_KEEP_ANONYMOUS_DAYS_DEFAULT,
        'confirmText' => 'I understand that codes already older than a shorter time are deleted for good within minutes.',
        'description' => 'Days a code made without an account is kept (decision 0108)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS, 'section' => 'code-keeping', 'kind' => 'keep_days', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Keep an account\'s unsaved code for (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . ', or -1 to keep them until deleted. The default is ' . CUERCODE_CODE_KEEP_ACCOUNT_DAYS_DEFAULT . ' (decision 0109). For codes made while signed in or with an API key and not saved, when the account has not chosen its own time. Changing it affects new codes only.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'default' => CUERCODE_CODE_KEEP_ACCOUNT_DAYS_DEFAULT,
        'description' => 'Days an account\'s unsaved code is kept, -1 = until deleted (decision 0109)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS, 'section' => 'code-keeping', 'kind' => 'int', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Shortest time an account may choose (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . '. The default is ' . CUERCODE_CODE_KEEP_SHORTEST_DAYS_DEFAULT . '. Used on the account page and for keep_days in the API.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'default' => CUERCODE_CODE_KEEP_SHORTEST_DAYS_DEFAULT,
        'description' => 'Shortest keeping time an account may choose for unsaved codes, in days (decision 0108)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS, 'section' => 'code-keeping', 'kind' => 'int', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Longest time an account may choose (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . '. The default is ' . CUERCODE_CODE_KEEP_LONGEST_DAYS_DEFAULT . '. Used like the shortest time. A subscription plan can have its own longest time ("' . CUERCODE_PLAN_LIMIT_CODE_KEEP_DAYS . '" in the plan\'s limits); a plan without one follows this number.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'default' => CUERCODE_CODE_KEEP_LONGEST_DAYS_DEFAULT,
        'description' => 'Longest keeping time an account may choose for unsaved codes, in days (decision 0108)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED, 'section' => 'code-keeping', 'kind' => 'bool', 'group' => 'retention', 'type' => 'boolean',
        'label' => 'Accounts may choose to keep unsaved codes until deleted',
        'help' => 'On by default (decision 0108). A plan with its own longest time in days does not allow it, whatever this says.',
        'default' => (string) CUERCODE_CODE_KEEP_UNTIL_DELETED_DEFAULT, 'rowOptional' => true,
        'description' => 'Accounts may keep unsaved codes until deleted (decision 0108)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_BACKUP_KEEP_DAYS, 'section' => 'code-keeping', 'kind' => 'int', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Database backups are kept for (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . ', or blank while you do not know (decision 0114). Ask the hosting company (DreamHost) how long it keeps database backups, count any copies you keep yourself, and type the longest. Once it is filled in, the privacy page tells visitors that deleted codes may remain in backups for up to this long; while it is blank the page says nothing about it. It does not change how long any backup is really kept.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'mayBeBlank' => true,
        'description' => 'Days database backups are kept, shown on the privacy page; blank = not known (decision 0114)',
    ]);

    // ---------------------------------------------------------------- 1. Email
    $fields[] = adminSettingsField([
        'key' => 'email_enabled', 'section' => 'email', 'kind' => 'bool', 'group' => 'email', 'type' => 'boolean',
        'label' => 'Send emails',
        'help' => 'The main on/off switch for email. While it is off, nobody can verify a new account.',
        'description' => 'Master kill-switch for the email subsystem',
        'confirmText' => 'I understand that any emails already waiting will start sending as soon as this is on.',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'graph_tenant_id', 'section' => 'email', 'kind' => 'secret', 'group' => 'email', 'type' => 'string',
        'label' => 'Microsoft 365 tenant ID',
        'help' => 'From your Entra app registration: the "Directory (tenant) ID" (letters and numbers with dashes), or your domain name such as example.com.',
        'secretFormat' => 'guid_or_domain', 'afterSave' => 'graph_token_cache',
        'description' => 'Microsoft Entra ID tenant ID',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'graph_client_id', 'section' => 'email', 'kind' => 'secret', 'group' => 'email', 'type' => 'string',
        'label' => 'App (client) ID',
        'help' => 'From your Entra app registration: the "Application (client) ID" (letters and numbers with dashes).',
        'secretFormat' => 'guid', 'afterSave' => 'graph_token_cache',
        'description' => 'Microsoft Entra ID app registration client ID',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'graph_client_secret', 'section' => 'email', 'kind' => 'secret', 'group' => 'email', 'type' => 'string',
        'label' => 'App secret',
        'help' => 'The secret VALUE (not the secret ID) from "Certificates and secrets". It is stored encrypted and is never shown again.',
        'afterSave' => 'graph_token_cache',
        'description' => 'Microsoft Entra ID app registration client secret value',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'graph_sender_mailbox', 'section' => 'email', 'kind' => 'email', 'group' => 'email', 'type' => 'string',
        'label' => 'Sending mailbox',
        'help' => 'The email address emails are sent from (a shared mailbox the app is allowed to send as).',
        'afterSave' => 'graph_token_cache',
        'description' => 'Microsoft 365 mailbox used as the sender',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'email_from_name', 'section' => 'email', 'kind' => 'text', 'group' => 'email', 'type' => 'string',
        'label' => 'Sender name',
        'help' => 'The name people see on the email, for example "CueRCode Notifications". Up to 100 characters.',
        'maxLength' => 100,
        'description' => 'Display name used as the From name on outgoing email',
    ]);
    // 🧪 #210 P6 (decision 0075): on a TEST site only, the testers it may
    //    email. It is never on live's screen (live emails everyone as
    //    before), and each test site keeps its own list (an 'own' setting).
    if (siteCopyIsTest(siteCopyValuesCopy())) {
        $fields[] = adminSettingsField([
            'key' => 'test_site_email_testers', 'section' => 'email', 'kind' => 'email_list', 'group' => 'email', 'type' => 'string',
            'label' => 'Testers this test site may email',
            'help' => 'Email addresses separated by commas, spaces or new lines (up to 100). This test site shares the live database, so it could otherwise email real members: it emails ONLY the addresses listed here, with [' . strtoupper(siteCopyValuesCopy()) . '] at the start of the subject, and skips every other address (the reason is kept in the email log). With nobody listed it sends no email at all (decision 0075).',
            'maxLength' => 4000, 'rowOptional' => true,
            'description' => 'Test site only: the testers it may email (decision 0075)',
        ]);
    }
    $fields[] = adminSettingsField([
        'key' => 'email_queue_autoprocess', 'section' => 'email', 'kind' => 'bool', 'group' => 'email', 'type' => 'boolean',
        'label' => 'Also send queued emails when someone visits a page',
        'help' => 'Recommended OFF. Use the cron job instead (it sends emails on time without slowing page visits).',
        'description' => 'Page-visit fallback for sending queued email',
    ]);

    // -------------------------------------------------------- 2. Email records
    $fields[] = adminSettingsField([
        'key' => 'email_queue_retention_days', 'section' => 'email-records', 'kind' => 'int', 'group' => 'email', 'type' => 'integer',
        'label' => 'Remove personal details from sent and skipped email records after (days)',
        'help' => 'Whole days, 1 to 3650. The default is 30. The address, name, subject and error text go; which email it was, how it ended and its dates stay. Also covers activity-log entries for queued, sent and skipped emails.',
        'min' => 1, 'max' => 3650,
        'description' => 'Days a sent or skipped email record keeps its personal details',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'email_queue_failed_retention_days', 'section' => 'email-records', 'kind' => 'int', 'group' => 'email', 'type' => 'integer',
        'label' => 'Remove personal details from given-up (failed) email records after (days)',
        'help' => 'Whole days, 1 to 3650. The default is 90. Longer, because support is asked about these. Also covers activity-log entries for failed emails.',
        'min' => 1, 'max' => 3650,
        'description' => 'Days a given-up email record keeps its personal details',
    ]);
    // 🗑️ #179: the error log, and the visitor details of activity entries.
    //    No seeded rows: the code uses the default until an admin saves one.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ERROR_LOG_RETENTION_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'security', 'type' => 'integer',
        'label' => 'Remove personal details from error-log entries after (days)',
        'help' => 'Whole days, 1 to 3650. The default is ' . CUERCODE_ERROR_LOG_RETENTION_DAYS_DEFAULT . '. Each entry holds the full message, the page address, the visitor\'s internet address and browser name; after this many days they are removed. When it happened, how serious it was, its title and the place in the program stay. Email addresses are never stored in it (they are replaced with [address]).',
        'min' => 1, 'max' => 3650, 'rowOptional' => true, 'default' => CUERCODE_ERROR_LOG_RETENTION_DAYS_DEFAULT,
        'description' => 'Days an error-log entry keeps its personal details (#179)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ACTIVITY_VISITOR_DETAILS_RETENTION_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'security', 'type' => 'integer',
        'label' => 'Keep visitor address and browser name in activity entries for (days)',
        'help' => 'Whole days, 1 to 3650. The default is ' . CUERCODE_ACTIVITY_VISITOR_DETAILS_RETENTION_DAYS_DEFAULT . '. After this many days the internet address and browser name are removed from activity-log entries; the entries themselves (what happened, and when) are kept. The same goes for sign-in sessions and password-reset links, counted from when they ended. The admin change log keeps its own record.',
        'min' => 1, 'max' => 3650, 'rowOptional' => true, 'default' => CUERCODE_ACTIVITY_VISITOR_DETAILS_RETENTION_DAYS_DEFAULT,
        'description' => 'Days activity entries keep the visitor address and browser name (#179)',
    ]);
    // ⌛ #237, decision 0122: accounts that never confirmed their address.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_UNCONFIRMED_ACCOUNT_KEEP_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'retention', 'type' => 'integer',
        'label' => 'Empty accounts whose email address was never confirmed after (days)',
        'help' => 'Whole days, ' . CUERCODE_CODE_KEEP_MIN_DAYS . ' to ' . CUERCODE_CODE_KEEP_MAX_DAYS . ', counted from when the person signed up. The default is ' . CUERCODE_UNCONFIRMED_ACCOUNT_KEEP_DAYS_DEFAULT . ' (decision 0122). The email address, names and password are then removed and the account can no longer be confirmed; a bare record, marked as expired, is kept. The person can sign up again. Needs upgrade 0062 and the cron job on the live site, which does this once a day.',
        'min' => CUERCODE_CODE_KEEP_MIN_DAYS, 'max' => CUERCODE_CODE_KEEP_MAX_DAYS, 'rowOptional' => true, 'default' => CUERCODE_UNCONFIRMED_ACCOUNT_KEEP_DAYS_DEFAULT,
        'confirmText' => 'I understand that unconfirmed accounts already older than a shorter time are emptied for good within a day.',
        'description' => 'Days an account may stay unconfirmed before it is emptied (decision 0122)',
    ]);
    // 📣 Decision 0046: dealt-with abuse reports keep their personal details
    //    for 12 months (365 days), then the cron clean-up removes them.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ABUSE_REPORT_RETENTION_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Keep the personal details of dealt-with abuse reports for (days)',
        'help' => 'Whole days, 1 to 3650. The default is ' . CUERCODE_ABUSE_REPORT_RETENTION_DAYS_DEFAULT . ' (the 12 months the owner chose, decision 0046). This many days after a report about a dynamic code is dealt with, the reporter\'s email address, what they wrote and the fingerprint of their internet address are removed; a bare record that a report happened is kept. Needs the cron job.',
        'min' => 1, 'max' => 3650, 'rowOptional' => true, 'default' => CUERCODE_ABUSE_REPORT_RETENTION_DAYS_DEFAULT,
        'description' => 'Days a dealt-with abuse report keeps the reporter email, description and address fingerprint (decision 0046)',
    ]);
    // 📣 Decision 0051 (#185): reports about codes that do not exist here.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ABUSE_REPORT_UNKNOWN_RETENTION_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Keep the personal details of reports about unknown codes for (days)',
        'help' => 'Whole days, 1 to 3650. The default is ' . CUERCODE_ABUSE_REPORT_UNKNOWN_RETENTION_DAYS_DEFAULT . ' (the owner\'s choice, decision 0051). This many days after a report about a code that does not exist here ARRIVES, the reporter\'s email address, what they wrote and the fingerprints of their internet address are removed, whether or not anyone has dealt with it; a bare record that a report happened is kept. Needs the cron job.',
        'min' => 1, 'max' => 3650, 'rowOptional' => true, 'default' => CUERCODE_ABUSE_REPORT_UNKNOWN_RETENTION_DAYS_DEFAULT,
        'description' => 'Days a report about a code that does not exist here keeps the reporter email, description and fingerprints, from when it arrived (decision 0051)',
    ]);
    // 🛡️ #168: the record of every "unsafe" answer from a link-safety provider.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_SAFETY_HITS_RETENTION_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Remove the address from the record of destinations found harmful after (days)',
        'help' => 'Whole days, 1 to 3650. The default is ' . CUERCODE_URL_REPUTATION_HITS_RETENTION_DAYS_DEFAULT . '. Each time the link-safety check finds a destination harmful, the address, the account that asked and the time are kept for the admins; the daily dynamic-code job removes the address and the account after this many days (that a check found something harmful, and when, stays), but never sooner than the days a member\'s failed links are counted over (decision 0053), because they are counted from this record.',
        'min' => 1, 'max' => 3650, 'rowOptional' => true, 'default' => CUERCODE_URL_REPUTATION_HITS_RETENTION_DAYS_DEFAULT,
        'description' => 'Days a record of a destination found harmful keeps its address and account (#168)',
    ]);
    // 🧹 #193 L4: the link-check waiting list keeps addresses only while they wait.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_CHECK_QUEUE_KEEP_DAYS, 'section' => 'email-records', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Remove the address from a finished link-check waiting entry after (days)',
        'help' => 'Whole days, 1 to 365. The default is ' . CUERCODE_LINK_CHECK_QUEUE_KEEP_DAYS_DEFAULT . '. While a new or changed destination waits for its link-safety check, its address is kept on the waiting list; once it has been checked (or replaced, refused or cancelled) the daily dynamic-code job removes the address after this many days - at once when the code\'s owner has deleted their account. The privacy notice states this number.',
        'min' => 1, 'max' => 365, 'rowOptional' => true, 'default' => CUERCODE_LINK_CHECK_QUEUE_KEEP_DAYS_DEFAULT,
        'description' => 'Days a finished link-check waiting entry keeps its address (#193)',
    ]);

    // ------------------------------------------------------------ 3. Sign in
    $fields[] = adminSettingsField([
        'key' => 'sso_enabled', 'section' => 'signin', 'kind' => 'bool', 'group' => 'sso', 'type' => 'boolean',
        'label' => 'Main switch for signing in with Microsoft or Google',
        'help' => 'Off means no provider works, whatever its own switch says.',
        'description' => 'Master kill-switch for the SSO subsystem',
    ]);
    foreach (['microsoft' => 'Microsoft', 'google' => 'Google'] as $provider => $providerName) {
        $fields[] = adminSettingsField([
            'key' => 'sso_' . $provider . '_enabled', 'section' => 'signin', 'subgroup' => $providerName, 'kind' => 'bool', 'group' => 'sso', 'type' => 'boolean',
            'label' => 'Show "Sign in with ' . $providerName . '"',
            'help' => 'Needs the main switch, a client ID and a client secret as well.',
            'description' => 'Enable Sign in with ' . $providerName,
        ]);
        $fields[] = adminSettingsField([
            'key' => 'sso_' . $provider . '_client_id', 'section' => 'signin', 'subgroup' => $providerName, 'kind' => 'secret', 'group' => 'sso', 'type' => 'string',
            'label' => $providerName . ' client ID',
            'help' => 'From the ' . $providerName . ' app registration.',
            'description' => $providerName . ' client ID',
        ]);
        $fields[] = adminSettingsField([
            'key' => 'sso_' . $provider . '_client_secret', 'section' => 'signin', 'subgroup' => $providerName, 'kind' => 'secret', 'group' => 'sso', 'type' => 'string',
            'label' => $providerName . ' client secret',
            'help' => 'Stored encrypted and never shown again.',
            'description' => $providerName . ' client secret',
        ]);
        $fields[] = adminSettingsField([
            'key' => 'sso_' . $provider . '_discovery_url', 'section' => 'signin', 'subgroup' => $providerName, 'kind' => 'https_url', 'group' => 'sso', 'type' => 'url',
            'label' => $providerName . ' discovery address',
            'help' => 'Must start with https://. Changing it makes the site forget what it learned from the old address.',
            'allowEmpty' => false, 'maxLength' => 500, 'afterSave' => 'sso_discovery:' . $provider,
            'description' => $providerName . ' OIDC discovery document URL',
        ]);
        $fields[] = adminSettingsField([
            'key' => 'sso_' . $provider . '_scopes', 'section' => 'signin', 'subgroup' => $providerName, 'kind' => 'scopes', 'group' => 'sso', 'type' => 'string',
            'label' => $providerName . ' scopes',
            'help' => 'Separated by spaces. Must include openid. Letters, numbers and . : / _ - only.',
            'allowEmpty' => false, 'maxLength' => 500,
            'description' => 'Space-separated OIDC scopes requested from ' . $providerName,
        ]);
    }

    // ------------------------------------------------------- 4. Bot protection
    $fields[] = adminSettingsField([
        'key' => 'bot_protection_provider', 'section' => 'bot', 'kind' => 'choice', 'group' => 'security', 'type' => 'string',
        'label' => 'Which provider to use',
        'help' => 'Automatic is recommended. Choosing a provider tries it first; the others with both keys follow if it cannot be reached (decision 0037). Off switches the check off whatever keys are saved.',
        'options' => [
            'auto'      => 'Automatic (the first with both keys: Turnstile, then reCAPTCHA, then hCaptcha)',
            'turnstile' => 'Cloudflare Turnstile first',
            'recaptcha' => 'Google reCAPTCHA first (version 2, the "I\'m not a robot" box)',
            'hcaptcha'  => 'hCaptcha first',
            'none'      => 'Off (no human check)',
        ],
        'description' => 'Human check provider: auto (the first with both keys, in the order turnstile, recaptcha, hcaptcha), turnstile, recaptcha or hcaptcha (tried first, the others with keys follow), or none (off)',
    ]);
    // 🚦 Second Codex review: there is no "if every provider cannot be
    //    reached" choice any more. Decision 0037 is the only rule (the status
    //    box above describes it); the old "refuse" choice could refuse
    //    sign-in, which 0037 rules out. Upgrade 0005's row is left in place
    //    and is not read.
    $fields[] = adminSettingsField([
        'key' => 'bot_protection_timeout_seconds', 'section' => 'bot', 'kind' => 'int', 'group' => 'security', 'type' => 'integer',
        'label' => 'How long to wait for the provider (seconds)',
        'help' => 'Whole seconds, ' . CUERCODE_HUMAN_CHECK_MIN_TIMEOUT . ' to ' . CUERCODE_HUMAN_CHECK_MAX_TIMEOUT . '. The default is ' . CUERCODE_HUMAN_CHECK_DEFAULT_TIMEOUT . '. After this the provider counts as "cannot be reached".',
        'min' => CUERCODE_HUMAN_CHECK_MIN_TIMEOUT, 'max' => CUERCODE_HUMAN_CHECK_MAX_TIMEOUT,
        'description' => 'Human check: seconds to wait for the provider before treating it as unreachable. Whole number 2-15; anything else means the default of 5 is used.',
    ]);
    $botKeys = [
        'turnstile_site_key'   => 'Turnstile site key',
        'turnstile_secret_key' => 'Turnstile secret key',
        'recaptcha_site_key'   => 'reCAPTCHA site key',
        'recaptcha_secret_key' => 'reCAPTCHA secret key',
        'hcaptcha_site_key'    => 'hCaptcha site key',
        'hcaptcha_secret_key'  => 'hCaptcha secret key',
    ];
    foreach ($botKeys as $botKey => $botLabel) {
        $fields[] = adminSettingsField([
            'key' => $botKey, 'section' => 'bot', 'kind' => 'secret', 'group' => 'security', 'type' => 'string',
            'label' => $botLabel,
            'help' => 'From the provider\'s dashboard. Stored encrypted and never shown again.',
            'description' => $botLabel,
        ]);
    }

    // ⏱️ #163: the limits that go with the human check (after the keys; the
    //    no-JavaScript route's limits are the last group of the section).
    $formLimitBounds = humanCheckFormLimitBounds();
    $fields[] = adminSettingsField([
        'key' => 'human_check_form_ip_per_hour', 'section' => 'bot', 'kind' => 'int', 'group' => 'security', 'type' => 'integer',
        'label' => 'Most form sends with a human check from one visitor address in an hour',
        'help' => 'Counted before the provider is asked, across the four account forms, so a script cannot make this server call the provider without limit. Whole numbers, ' . $formLimitBounds['min'] . ' to ' . $formLimitBounds['max'] . '. The default is ' . $formLimitBounds['default'] . '.',
        'min' => $formLimitBounds['min'], 'max' => $formLimitBounds['max'],
        'description' => 'Human check: the most times one visitor address may send the four account forms with a token in an hour, before the provider is asked. Whole number 1-1000; anything else means the default of 30.',
    ]);
    $noScriptBounds = noScriptRouteBounds();
    $noScriptWords  = [
        'ip_per_hour'   => ['Most uses from one visitor address in an hour', 'Whatever the email address, all four forms together, counted before any password is looked at. An IPv6 address counts as its whole /64 network.'],
        'email_per_day' => ['Most emails to one mailbox in 24 hours', 'Whoever asks, so nobody can fill one person\'s inbox. "+tag" spellings (and, for Gmail, dots) count as the same mailbox. A wrong password or an address with no account uses up nothing.'],
        'site_per_hour' => ['Most emails each form sends in an hour, for the whole site', 'A ceiling on the emails this route can cause, counted for each of the four forms separately, so a flood on one form cannot block another (for example a real person\'s sign-in).'],
        'password_per_day' => ['Most wrong passwords checked for one account in 24 hours', 'Wrong passwords typed through this route never lock the account, so this number bounds guessing instead. Past it the route stops checking passwords for that account until the day is over, with the same answer as always. The normal form is not affected, but a person who cannot use JavaScript has only this route, so a stranger who uses up this number keeps them out of it for the day (an accepted risk, decision 0044).'],
    ];
    foreach ($noScriptWords as $noScriptSuffix => $noScriptText) {
        $noScriptBound = $noScriptBounds[$noScriptSuffix];
        // 📌 Third-round review, Medium 1: the per-account number of password
        //    checks came after upgrade 0005, so it has no seeded row; the code
        //    uses its default until an admin saves one (like the link limits).
        $noScriptRowOptional = ($noScriptSuffix === 'password_per_day');
        $noScriptDefault     = null;
        if ($noScriptRowOptional) {
            $noScriptDefault = $noScriptBound['default'];
        }
        $fields[] = adminSettingsField([
            'key' => 'no_script_route_' . $noScriptSuffix, 'section' => 'bot', 'subgroup' => 'Without JavaScript: the email-confirmed route (decision 0038)',
            'kind' => 'int', 'group' => 'security', 'type' => 'integer',
            'label' => $noScriptText[0],
            'help' => $noScriptText[1] . ' Visitors without JavaScript cannot see the human check, so they confirm by email instead; these limits stop that from being used to send unlimited email or try passwords. Whole numbers, ' . $noScriptBound['min'] . ' to ' . $noScriptBound['max'] . '. The default is ' . $noScriptBound['default'] . '. A smaller number is stricter.',
            'min' => $noScriptBound['min'], 'max' => $noScriptBound['max'], 'rowOptional' => $noScriptRowOptional, 'default' => $noScriptDefault,
            'description' => 'No-JavaScript email route (decision 0038): ' . strtolower($noScriptText[0]) . '.',
        ]);
    }

    // ------------------------------------- 4b. Dynamic QR codes (Go2My.Link, #165)
    $fields[] = adminSettingsField([
        'key' => 'go2mylink_api_base_url', 'section' => 'dynamic', 'kind' => 'https_url', 'group' => 'redirects', 'type' => 'url',
        'label' => 'Go2My.Link API address',
        'help' => 'Normally https://go2my.link/api/v1. Each test site keeps its own (decision 0083): a test site that uses a different Go2My.Link sets that address on its own settings page. Must start with https://.',
        'allowEmpty' => false, 'maxLength' => 255,
        'description' => 'Go2My.Link API address used for dynamic codes (production by default; an alpha test database sets its own, decision 0030)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'go2mylink_api_key', 'section' => 'dynamic', 'kind' => 'secret', 'group' => 'redirects', 'type' => 'string',
        'label' => 'Go2My.Link API key',
        'help' => 'Made on the Go2My.Link dashboard for the CueRCode organisation, with the permissions qr:link, urls:read, urls:write and, for the short links of ordinary web-link codes, urls:erase (urls:delete and analytics:read are planned; account:read lets "Test connection" list them). It starts with g2ml_. Stored encrypted and never shown again.',
        'secretFormat' => 'go2mylink_key',
        'description' => 'Go2My.Link API key (scopes qr:link, urls:read, urls:write) - stored encrypted and never shown back',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'go2mylink_timeout_seconds', 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'How long to wait for Go2My.Link (seconds)',
        'help' => 'Whole seconds, ' . CUERCODE_GO2MYLINK_MIN_TIMEOUT . ' to ' . CUERCODE_GO2MYLINK_MAX_TIMEOUT . '. The default is ' . CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT . '. After this a new code or a change is refused with "try again later"; scans are not affected (Go2My.Link answers them).',
        'min' => CUERCODE_GO2MYLINK_MIN_TIMEOUT, 'max' => CUERCODE_GO2MYLINK_MAX_TIMEOUT,
        'description' => 'Go2My.Link: seconds to wait for an answer. Whole number 2-15; anything else means the default of 5.',
    ]);
    // ⏳ #209 Medium: pacing every call to Go2My.Link, and the comparison's numbers.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_PER_MINUTE, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Most calls to Go2My.Link a minute',
        'help' => 'Whole number, 1 to ' . CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_MINUTE . ', safely under the 60 a minute Go2My.Link allows each API key by default; set it below whatever Go2My.Link allows the CueRCode key. Counted over any 60 seconds for every call this site makes - members, admins and the scheduled jobs together, on every copy of the site that uses this database. A call past it is not sent: a member is told the link service is busy and to try again shortly; a scheduled job carries on next minute. When Go2My.Link says "too many" and asks for a wait, nothing is sent until the wait is over.',
        'min' => 1, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_MINUTE,
        'description' => 'Go2My.Link: the most calls a minute, everyone together (#209)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_MEMBER_RESERVE, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Of those, calls a minute kept for members and admins',
        'help' => 'Whole number, 0 to ' . CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_MEMBER_RESERVE . '. The scheduled jobs (settling codes, switch-offs of deleted accounts\' codes, waiting link checks and the comparison) only call while at least this many calls of the minute are still free besides the ones kept for takedowns (below), so a member making or changing a code is never starved by them. It is always at least one fewer than what the takedowns leave.',
        'min' => 0, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_MEMBER_RESERVE,
        'description' => 'Go2My.Link: calls a minute the scheduled jobs leave for members and admins (#209)',
    ]);
    // 🚨 #212 H1: the calls of each minute only takedowns may use.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Of those, calls a minute kept for takedowns',
        'help' => 'Whole number, 0 to ' . CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_RESERVE . '. Only a takedown (a suspended code pointed at the "not available" page, whoever or whatever suspended it) may use these calls of the minute: members, admins and the scheduled jobs stop while only this many are left, so a takedown always gets through however busy the minute is. It is always at least one fewer than "Most calls to Go2My.Link a minute"; the members\' share above comes out of what is left.',
        'min' => 0, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_RESERVE,
        'description' => 'Go2My.Link: calls a minute only takedowns may use (#212)',
    ]);
    // 🛑 #225 M2: the few calls kept for links a person has stopped.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_STOP_RESERVE, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Calls a minute kept for codes people have stopped',
        'help' => 'Whole number, 0 to ' . CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_RESERVE . '. When somebody stops a web-link code, it may go on working until Go2My.Link has been told. These calls are kept for that, besides the ones kept for takedowns, so a busy minute does not hold it up.',
        'min' => 0, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_RESERVE,
        'description' => 'Go2My.Link: calls a minute kept for links a person has stopped (#225)',
    ]);
    // 📅 #212 M1: the day's number, the takedowns' share of it, their longest wait, and the alert.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_PER_DAY, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Most calls to Go2My.Link a day',
        'help' => 'Whole number, 100 to ' . number_format(CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY) . '. The default is ' . number_format(CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_DAY) . ', under the 5,000 calls a day Go2My.Link allows an organisation by default; set it below whatever Go2My.Link allows the CueRCode organisation. Counted over the last 24 hours (by the hour, so it can count up to an hour more), for every call this site makes, on every copy of the site that uses this database. Past it (less the calls kept for takedowns, below) members are told the link service is busy and the scheduled jobs wait; staying under Go2My.Link\'s own number means it never asks CueRCode to wait a whole day.',
        'min' => 100, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_DAY,
        'description' => 'Go2My.Link: the most calls in any 24 hours, everyone together (#212)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Of those, calls a day kept for takedowns',
        'help' => 'Whole number, 0 to ' . number_format(CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY) . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_PER_DAY . '. Members and the scheduled jobs stop while only this many of the day\'s calls are left, so takedowns can always be sent. Takedowns themselves are never stopped by the day\'s number. It is always at least one fewer than the number above.',
        'min' => 0, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_PER_DAY,
        'description' => 'Go2My.Link: calls in any 24 hours only takedowns may use (#212)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_STOP_PER_DAY, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Calls a day kept for codes people have stopped',
        'help' => 'Whole number, 0 to ' . number_format(CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY) . '. The default is ' . CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_PER_DAY . '. Members and the other scheduled jobs leave this many of the day\'s calls, besides the ones kept for takedowns, so that a web-link code somebody stops is switched off on Go2My.Link even on a very busy day.',
        'min' => 0, 'max' => CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_PER_DAY,
        'description' => 'Go2My.Link: calls in any 24 hours kept for links a person has stopped (#225)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Longest a takedown waits when Go2My.Link asks for a wait (minutes)',
        'help' => 'Whole minutes, 1 to 60. The default is ' . CUERCODE_GO2MYLINK_TAKEDOWN_MAX_WAIT_DEFAULT . '. When Go2My.Link answers "too many calls" it says how long to wait - a whole day once its daily number is reached. Members and the scheduled jobs wait all of it; a takedown is tried again after this many minutes, then at most the calls a minute kept for takedowns, and each new "wait" answer starts this time again, so Go2My.Link is never flooded.',
        'min' => 1, 'max' => 60, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_TAKEDOWN_MAX_WAIT_DEFAULT,
        'description' => 'Go2My.Link: minutes a takedown waits at most after a "too many calls" answer (#212)',
    ]);
    // ⏸️ Web-link plan: do not make everybody wait for a service that is down.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_FAILURES, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Failed calls in a row before new web-link codes stop asking Go2My.Link',
        'help' => 'Whole number, 0 to 20. The default is ' . CUERCODE_GO2MYLINK_FAILURES_DEFAULT . '; 0 means never stop. When Go2My.Link did not answer this many times in a row, web-link codes hold their address directly for the time below, so that nobody waits for a service that is down. Takedowns, dynamic codes and the scheduled jobs carry on trying.',
        'min' => 0, 'max' => 20, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_FAILURES_DEFAULT,
        'description' => 'Go2My.Link: failed calls in a row before new automatic short links pause',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_FAILURE_PAUSE, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'How long they then stop asking (seconds)',
        'help' => 'Whole seconds, 10 to 600. The default is ' . CUERCODE_GO2MYLINK_FAILURE_PAUSE_DEFAULT . '. Afterwards one call is tried: a proper answer ends the pause, another failure starts it again.',
        'min' => 10, 'max' => 600, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_FAILURE_PAUSE_DEFAULT,
        'description' => 'Go2My.Link: seconds new automatic short links pause after failures in a row',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Email the Global Admins when Go2My.Link asks for a wait this long (minutes)',
        'help' => 'Whole minutes, 1 to 1440. The default is ' . CUERCODE_GO2MYLINK_PAUSE_ALERT_DEFAULT . '. Every Global Admin is emailed when Go2My.Link asks CueRCode to wait at least this long, or when the day\'s calls for members and the jobs are used up - at most once every 6 hours - because until it ends members cannot make or change dynamic codes. The email job (every minute) sends it.',
        'min' => 1, 'max' => 1440, 'rowOptional' => true, 'default' => CUERCODE_GO2MYLINK_PAUSE_ALERT_DEFAULT,
        'description' => 'Go2My.Link: the wait, in minutes, that emails every Global Admin (#212)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_TAKEDOWN_STUCK_ALERT, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Email the Global Admins when a takedown is still not confirmed after (minutes)',
        'help' => 'Whole minutes, 5 to 1440. The default is ' . CUERCODE_TAKEDOWN_STUCK_ALERT_DEFAULT . '. A suspended code keeps sending people to its destination until Go2My.Link confirms the takedown. A takedown Go2My.Link keeps refusing is tried again after 1, 2, 4 and more minutes, up to once an hour; when any has waited this long, every Global Admin is emailed (at most once every 6 hours) to sort it out on Go2My.Link.',
        'min' => 5, 'max' => 1440, 'rowOptional' => true, 'default' => CUERCODE_TAKEDOWN_STUCK_ALERT_DEFAULT,
        'description' => 'Takedowns: minutes unconfirmed before every Global Admin is emailed (#212 round 23)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_COMPARE_PER_DAY, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Codes compared with Go2My.Link a day',
        'help' => 'Whole number, 0 to 100000. The default is ' . CUERCODE_MONITOR_COMPARE_CAP . '. Each working or suspended code is looked up on Go2My.Link at most once in 20 hours, the ones compared longest ago first, to catch a difference (a link pointing somewhere else, switched off or missing) and to count its scans; the daily email reports what was found. 0 stops the comparison. Each look-up uses one call to Go2My.Link (and one of its daily number for the CueRCode organisation).',
        'min' => 0, 'max' => 100000, 'rowOptional' => true, 'default' => CUERCODE_MONITOR_COMPARE_CAP,
        'description' => 'Codes compared with Go2My.Link in any 24 hours (#209)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_COMPARE_PER_RUN, 'section' => 'dynamic', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Codes compared each minute',
        'help' => 'Whole number, 1 to 100. The default is ' . CUERCODE_MONITOR_COMPARE_PER_RUN . '. The email job (every minute) compares at most this many codes a run, for at most 20 seconds, so the day\'s number is reached over the day without any run coming near the hosting time limits (10 a minute covers 500 codes in under an hour).',
        'min' => 1, 'max' => 100, 'rowOptional' => true, 'default' => CUERCODE_MONITOR_COMPARE_PER_RUN,
        'description' => 'Codes compared with Go2My.Link in one run of the every-minute job (#209)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'dynamic_redirect_base_url', 'section' => 'dynamic', 'kind' => 'site_url', 'group' => 'redirects', 'type' => 'url',
        'label' => 'Short-link address printed in dynamic codes',
        'help' => 'https://QRmy.Link for real codes on the live site; each test site keeps its own, for example https://alpha.QRmy.Link on alpha (decisions 0030 and 0083). A test site (known from its own folder) refuses to make codes on the live https://QRmy.Link. It must be the CueRCode organisation\'s default short domain on Go2My.Link: a link Go2My.Link makes on any other domain, or one whose domain cannot be confirmed, is held and never printed. Only the website name, no path.',
        'allowEmpty' => false, 'maxLength' => 253,
        'description' => 'The short-link address printed in dynamic codes ({address}/{short code}); must be the CueRCode organisation\'s default short domain on Go2My.Link',
    ]);
    // 🔗 WP4c (#166): the master switch. AFTER the connection settings, so a
    //    save that changes them is recorded first and the switch-on check
    //    (adminSettingsDynamicSwitchOnProblem()) sees it.
    $fields[] = adminSettingsField([
        'key' => 'dynamic_qr_enabled', 'section' => 'dynamic', 'kind' => 'bool', 'group' => 'redirects', 'type' => 'boolean',
        'label' => 'Dynamic codes switched on',
        'help' => 'Off by default. While on, signed-in members with a confirmed email can make dynamic codes (up to their plan\'s limit, or their own raised number) and change, switch off and switch on their own. It can only be switched on within ' . CUERCODE_ADMIN_DYNAMIC_SWITCH_TEST_MINUTES . ' minutes of a passing "Test connection", with no change to the Go2My.Link settings or the website address since, with the Google Web Risk key saved (decision 0029) and with the human check on (decision 0048: if it is switched off later, reports are still kept and emailed but never suspend a code automatically). Switching it off stops members making new codes and changing, switching off or switching on their codes, at once. It does not stop codes already printed: they keep working (Go2My.Link answers the scans), their owners can still download the pictures of working codes, and the scheduled jobs carry on settling codes whose first answer was lost, sending takedowns and running the daily checks.',
        'confirmText' => 'I understand that members can then make dynamic codes that print a short address on the address above.',
        'description' => 'Master switch for dynamic QR codes (WP4c, #166): 0 = no code can be made or changed; can only be switched on after a passing Go2My.Link connection test',
    ]);
    // 🔗 #27 (decisions 0127 to 0132): short links for ordinary web-link codes.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_WEB_LINKS, 'section' => 'dynamic', 'subgroup' => 'Short links for web-link codes', 'kind' => 'bool', 'group' => 'redirects', 'type' => 'boolean',
        'label' => 'Web-link codes use a short link',
        'help' => 'Off by default; while off, web-link codes hold the web address itself, as before. While on, a new code for an ordinary web address holds a short Go2My.Link address instead, made at that moment, so its scans can be counted and it can be switched off if it turns out to be harmful. Google checks each address before a short link is made for it, and an address listed as harmful gets no code. A code made without a short link may hold an address that was not checked, for example when Google cannot be reached or the day\'s number of checks is used up. Product, WhatsApp and Zoom codes, and anything else that is not an ordinary web address, stay as they are (decision 0131). When no short link can be made, the code holds the address itself and says so (decision 0128). It can be switched on under the same conditions as dynamic codes, and only while Code encryption is on, because our copy of each address is kept for as long as its link works (decisions 0129 and 0132). Switching it off stops new links at once; codes already printed keep working. Codes made before are never changed.',
        'confirmText' => 'I understand that the web address of each new web-link code is then sent to Google and Go2My.Link, and that the printed codes depend on the short-link address above for as long as they are in use.',
        'default' => '0', 'rowOptional' => true,
        'description' => 'Short links for ordinary web-link codes (#27): 0 = codes hold the address itself; can only be switched on after a passing Go2My.Link connection test and with encryption on',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_WEB_LINK_BULK_MAX, 'section' => 'dynamic', 'subgroup' => 'Short links for web-link codes', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
        'label' => 'Most short links in one bulk request',
        'help' => 'Whole number, 0 to ' . CUERCODE_WEB_LINK_BULK_MAX_CEILING . '. The default is ' . CUERCODE_WEB_LINK_BULK_MAX_DEFAULT . '. Links are made one at a time, and each can take a few seconds. A bulk request with more web links than this gets codes that hold the addresses themselves, and its list says so. 0 = bulk codes never get a short link.',
        'min' => 0, 'max' => CUERCODE_WEB_LINK_BULK_MAX_CEILING, 'rowOptional' => true, 'default' => CUERCODE_WEB_LINK_BULK_MAX_DEFAULT,
        'description' => 'Most short links made for one bulk request (#27); more than this and its codes hold the addresses themselves',
    ]);
    // 🔗 Decision 0049 (#183 Low 2): other companies' short links are refused.
    $fields[] = adminSettingsField([
        'key' => 'dynamic_refused_link_hosts', 'section' => 'dynamic', 'kind' => 'host_list', 'group' => 'redirects', 'type' => 'string',
        'label' => 'Other short-link services a destination may not be on',
        'help' => 'Website names such as bit.ly, or name/path such as google.com/url, separated by commas. A destination on one of these names or any name under it (www.bit.ly), or under that path, is refused: a short link there hides where it really leads, so the link-safety check would only see the first step. Capitals, a trailing dot and international spellings are matched the way a browser reads them. CueRCode never visits a destination to follow it (decision 0049). The list starts with the common services; at least one is needed.',
        'allowEmpty' => false, 'maxLength' => 4000,
        'description' => 'Dynamic codes (decision 0049): other short-link services and redirect addresses a destination may not be on (the name itself and every name under it; name/path refuses only that path), separated by commas.',
    ]);
    // 🛡️ #168 (decisions 0029, 0035): the link-safety check. Dynamic codes
    //    can only be switched on once a provider in the list has a key.
    $fields[] = adminSettingsField([
        'key' => 'link_safety_providers', 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'provider_list', 'group' => 'link_safety', 'type' => 'string',
        'label' => 'Link-safety providers to ask, in order',
        'help' => 'Known so far: webrisk (Google Web Risk). A second paid provider is to be added later (decision 0035); names are separated by commas. A provider without a key is skipped. Every destination is checked when a code is made, changed or switched back on, and every code in use is checked again each day: one that is listed as harmful is refused, or suspended. When the provider cannot answer just now (or the day\'s checks are used up), the destination is NOT let through: it waits in a queue and is checked as soon as it can be, and only then made or changed (decisions 0052, 0053); a trusted member\'s goes live first and is checked as soon as it can be. The problem is logged. With no working key (none saved, one that cannot be read, or one Google refuses), or for an address Google refuses as not valid, new and changed destinations are refused (decision 0029).',
        'allowEmpty' => false, 'maxLength' => 100,
        'description' => 'Link-safety check: the providers asked about a destination, in order, separated by commas. Known so far: webrisk (Google Web Risk). A second paid provider is to be added later (decisions 0029 and 0035). A provider with no key is skipped.',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'link_safety_webrisk_api_key', 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'secret', 'group' => 'link_safety', 'type' => 'string',
        'label' => 'Google Web Risk API key',
        'help' => 'From a Google Cloud project with billing and the Web Risk API switched on; restrict the key to that API. Only the web address of each destination is sent to Google, never anything about the visitor. Stored encrypted, sent only in a request header, and never shown again. Dynamic codes cannot be switched on without it, and it cannot be removed while they are on (decision 0029).',
        'description' => 'Google Web Risk API key (restricted to the Web Risk API) - stored encrypted and never shown back',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_SAFETY_TIMEOUT, 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'How long to wait for the link-safety provider (seconds)',
        'help' => 'Whole seconds, ' . CUERCODE_URL_REPUTATION_MIN_TIMEOUT . ' to ' . CUERCODE_URL_REPUTATION_MAX_TIMEOUT . '. The default is ' . CUERCODE_URL_REPUTATION_DEFAULT_TIMEOUT . '. After this the destination waits in the queue and is checked when the provider answers again; a trusted member\'s goes live first (decisions 0052, 0053).',
        'min' => CUERCODE_URL_REPUTATION_MIN_TIMEOUT, 'max' => CUERCODE_URL_REPUTATION_MAX_TIMEOUT, 'rowOptional' => true, 'default' => CUERCODE_URL_REPUTATION_DEFAULT_TIMEOUT,
        'description' => 'Link-safety check: seconds to wait for a provider. Whole number 2-15; anything else means the default of 5. (#168)',
    ]);
    // 🔢 Decision 0052 (#185): the daily cap, in two shares.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_CHECK_DAILY_CAP, 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Most link-safety checks a day',
        'help' => 'Whole number, 10 to 999999. The default is ' . number_format(CUERCODE_LINK_CHECK_DAILY_CAP_DEFAULT) . ' (decision 0052), counted per day in UTC. Past it nothing is sent to Google: new and changed destinations wait in a queue and are checked as soon as checks are free again (after midnight UTC, when the count starts again), so every one is checked - later when very many are waiting; a trusted member\'s goes live first. The daily re-check of codes in use has its own share (below), so neither can use up the other\'s.',
        'min' => 10, 'max' => 999999, 'rowOptional' => true, 'default' => CUERCODE_LINK_CHECK_DAILY_CAP_DEFAULT,
        'description' => 'Link-safety checks a day, both shares together (decision 0052)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_CHECK_RECHECK_SHARE, 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'The daily re-check\'s share of those checks (per cent)',
        'help' => 'Whole number, 10 to 90. The default is ' . CUERCODE_LINK_CHECK_RECHECK_SHARE_DEFAULT . '. The daily re-check of codes in use may use this share of the daily number; new and changed destinations the rest. When the re-check\'s share is used up, the codes left are checked first the next day.',
        'min' => 10, 'max' => 90, 'rowOptional' => true, 'default' => CUERCODE_LINK_CHECK_RECHECK_SHARE_DEFAULT,
        'description' => 'Per cent of the daily link-check cap the daily re-check may use (#185)',
    ]);
    // 🧪 Decision 0088 (#210): the test sites' share of those checks.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE, 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'The test sites\' share of those checks, all test sites together (per cent)',
        'help' => 'Whole number, 0 to 50. The default is ' . CUERCODE_LINK_CHECK_TEST_SITES_SHARE_DEFAULT . ' (decision 0088). The alpha, beta and release-candidate test sites together may use at most this part of the daily number (new links and re-checks alike); the rest is always kept for the live site. When it is used up, a test site\'s links wait until the next day. 0 gives the test sites no checks. It can be changed on the live site only.',
        'min' => 0, 'max' => 50, 'rowOptional' => true, 'default' => CUERCODE_LINK_CHECK_TEST_SITES_SHARE_DEFAULT,
        'description' => 'Per cent of the daily link-check cap the test sites may use together (decision 0088)',
    ]);
    // 👤 #193 M2 (round-twelve review): one member cannot use up the day.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_CHECK_QUEUE_RESERVE, 'section' => 'dynamic', 'subgroup' => 'Link-safety check (Google Web Risk)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Room kept for links already waiting (per cent of the new-link checks)',
        'help' => 'Whole number, 0 to 90. The default is ' . CUERCODE_LINK_CHECK_QUEUE_RESERVE_DEFAULT . '. Checks made straight away (a new or changed link) may not use this part of the day\'s checks for new and changed links; only links already waiting in the queue may. So the queue always moves, even on a busy day. 0 keeps no room.',
        'min' => 0, 'max' => 90, 'rowOptional' => true, 'default' => CUERCODE_LINK_CHECK_QUEUE_RESERVE_DEFAULT,
        'description' => 'Per cent of the new-link checks kept for the waiting queue (#193)',
    ]);
    // 👤 Decision 0057: each person's own daily allowance, by kind.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_ALLOWANCE_TRUSTED, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Link-safety checks a trusted member may use a day',
        'help' => 'Whole number, 1 to 100000. The default is ' . CUERCODE_LINK_ALLOWANCE_TRUSTED_DEFAULT . ' (decision 0057; "verified" members are the ones a Global Admin trusts on /admin/trust/). Counted per day in UTC, for the member\'s own new and changed links (including those checked from the queue, and each link that goes live before its check). Past it at most the "extra links" number below go live first and are checked later (decisions 0061, 0067), within the "live and still waiting" limit below; after that their links wait for the next day. Links already live are always checked.',
        'min' => 1, 'max' => 100000, 'rowOptional' => true, 'default' => CUERCODE_LINK_ALLOWANCE_TRUSTED_DEFAULT,
        'description' => 'Link-safety checks a trusted member may use a day (decision 0057)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_ALLOWANCE_MEMBER, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Link-safety checks any other member may use a day',
        'help' => 'Whole number, 1 to 100000. The default is ' . CUERCODE_LINK_ALLOWANCE_MEMBER_DEFAULT . ' (decision 0057). For every signed-in member with a confirmed email who is not trusted (only they can make or change dynamic codes). Past it their links wait for the next day, so one account cannot use up everybody\'s checks.',
        'min' => 1, 'max' => 100000, 'rowOptional' => true, 'default' => CUERCODE_LINK_ALLOWANCE_MEMBER_DEFAULT,
        'description' => 'Link-safety checks any other member may use a day (decision 0057)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_ALLOWANCE_VISITOR, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Short links a visitor without an account may make a day',
        'help' => 'Whole number, 1 to 100000. The default is ' . CUERCODE_LINK_ALLOWANCE_VISITOR_DEFAULT . ' (decision 0057). Only matters while web-link codes use a short link. Counted for each internet address, per day in UTC. Past it their web-link codes hold the address itself. The address is not stored: only a fingerprint of it, for that day.',
        'min' => 1, 'max' => 100000, 'rowOptional' => true, 'default' => CUERCODE_LINK_ALLOWANCE_VISITOR_DEFAULT,
        'description' => 'Short links a visitor without an account may make a day (decision 0057)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_CHANGES_PER_DAY, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Times one code may be changed a day',
        'help' => 'Whole number, 1 to 1000. The default is ' . CUERCODE_CHANGES_PER_DAY_DEFAULT . ' (decision 0059). Counted per code, per day in UTC: each new destination and each switch-on, before the new destination is checked. Past it the member is told to try again after midnight (UTC). Switching a code off is never limited.',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => CUERCODE_CHANGES_PER_DAY_DEFAULT,
        'description' => 'Times one dynamic code may be changed a day (decision 0059)',
    ]);
    // 🖼️ #195 L3: new pictures of their dynamic codes a member may make an hour.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_PICTURES_PER_HOUR, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'New pictures of their dynamic codes a member may make an hour',
        'help' => 'Whole number, 1 to 1000. The default is ' . CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT . '. Counted over the last hour, for "Make a new picture" on My dynamic codes (each picture is drawn and stored on the server). The first picture of a new code does not count. Past it the member is told to try later; their codes keep working and pictures already made can still be downloaded.',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT,
        'description' => 'New pictures of their dynamic codes a member may make an hour (#195)',
    ]);
    // 📊 #212 H1: scan totals one member may ask Go2My.Link for an hour.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR, 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Scan totals a member may update an hour',
        'help' => 'Whole number, 1 to 10000. The default is ' . CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR . '. Each code counted by "Update scan totals" on My dynamic codes is one call to Go2My.Link, from the calls every member shares; a press counts at most 25 codes. Counted per member per hour (UTC). Past it the member is told how many were not counted and that the number starts again at the beginning of the next hour; the daily comparison still keeps every total up to date.',
        'min' => 1, 'max' => 10000, 'rowOptional' => true, 'default' => CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR,
        'description' => 'Scan totals one member may ask Go2My.Link for in an hour (#212)',
    ]);
    // ↩️ Decision 0059: changing a code back and forth, and the cooling-off.
    $changeLimitHelp = [
        'undosPerDay'        => ['Times a day one code may be changed back', 'An "undo" is going back to an address the code used within the hours below, or switching it on again within those hours after switching it off. Past this number a second undo that day is refused until midnight (UTC).', 'Undos a day per dynamic code (decision 0059)'],
        'undoWindowHours'    => ['Hours an earlier address counts for an undo', 'Going back to an address the code left within this many hours (or switching it on within this many hours of switching it off) is an undo.', 'Hours an earlier address or a switch-off counts for an undo (decision 0059)'],
        'undosForCoolingOff' => ['Undos that start a cooling-off', 'When a code has been changed back this many times within the days below, that change is made and the code then has a cooling-off: it keeps working exactly as it is, but it cannot be changed or switched on (switching it off still works). End one early on /admin/trust/.', 'Undos within the counting days that start a cooling-off (decision 0059)'],
        'undoCountDays'      => ['Days undos are counted over', 'Undos before a Global Admin last ended a cooling-off early do not count.', 'Days a code\'s undos are counted over (decision 0059)'],
        'coolingOffDays'     => ['Days a cooling-off lasts', 'The code keeps working as it is all that time. Account deletion, suspensions and lifts still act as usual.', 'Days a dynamic code\'s cooling-off lasts (decision 0059)'],
    ];
    foreach (CUERCODE_DYNAMIC_CHANGE_LIMIT_SETTINGS as $limitName => $limitFacts) {
        $fields[] = adminSettingsField([
            'key' => $limitFacts['key'], 'section' => 'dynamic', 'subgroup' => 'Limits on one member (decisions 0057, 0059)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
            'label' => $changeLimitHelp[$limitName][0],
            'help' => 'Whole number, ' . $limitFacts['min'] . ' to ' . $limitFacts['max'] . '. The default is ' . $limitFacts['default'] . ' (decision 0059). ' . $changeLimitHelp[$limitName][1],
            'min' => $limitFacts['min'], 'max' => $limitFacts['max'], 'rowOptional' => true, 'default' => $limitFacts['default'],
            'description' => $changeLimitHelp[$limitName][2],
        ]);
    }
    // 🤝 Decision 0053 (#185): trusted members.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_TRUST_FAILURE_LIMIT, 'section' => 'dynamic', 'subgroup' => 'Trusted members (decision 0053)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Failed links that pause a member\'s trust',
        'help' => 'Whole number, 1 to 100. The default is ' . CUERCODE_LINK_TRUST_FAILURE_LIMIT_DEFAULT . '. When this many different destinations of a trusted member are listed as harmful by the link-safety check within the days below, their trust is paused until a Global Admin reviews it on /admin/trust/.',
        'min' => 1, 'max' => 100, 'rowOptional' => true, 'default' => CUERCODE_LINK_TRUST_FAILURE_LIMIT_DEFAULT,
        'description' => 'Failed links within the window that pause a member\'s trust (decision 0053)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_TRUST_FAILURE_WINDOW_DAYS, 'section' => 'dynamic', 'subgroup' => 'Trusted members (decision 0053)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Days failed links are counted over',
        'help' => 'Whole days, 1 to 365. The default is ' . CUERCODE_LINK_TRUST_FAILURE_WINDOW_DEFAULT . '. Failed links from before an admin last granted trust do not count.',
        'min' => 1, 'max' => 365, 'rowOptional' => true, 'default' => CUERCODE_LINK_TRUST_FAILURE_WINDOW_DEFAULT,
        'description' => 'Days a member\'s failed links are counted over (decision 0053)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_TRUST_WAITING_MAX, 'section' => 'dynamic', 'subgroup' => 'Trusted members (decision 0053)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Links a trusted member may have live and still waiting for their check',
        'help' => 'Whole number, 1 to 1000. The default is ' . CUERCODE_LINK_TRUST_WAITING_MAX_DEFAULT . '. Past this, a trusted member\'s new and changed destinations wait for their check like everyone\'s, so one account cannot fill the queue with links that are already live.',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => CUERCODE_LINK_TRUST_WAITING_MAX_DEFAULT,
        'description' => 'A trusted member\'s links live and still waiting at once (#185)',
    ]);
    // 🤝 Decision 0067 (#203): a day's extra go-live-first links past the allowance.
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_LINK_TRUST_EXTRA_LIVE_PER_DAY, 'section' => 'dynamic', 'subgroup' => 'Trusted members (decision 0053)', 'kind' => 'int', 'group' => 'link_safety', 'type' => 'integer',
        'label' => 'Extra links a trusted member may put live before their check a day',
        'help' => 'Whole number, 0 to 1000. The default is ' . CUERCODE_LINK_TRUST_EXTRA_LIVE_PER_DAY_DEFAULT . ' (decision 0067). Each link of a trusted member that goes live before its check uses one of their own daily link-safety checks (the check it needs later comes from everybody\'s share). When their own checks are used up, at most this many more a day (UTC) may go live first; after that their new and changed destinations wait for their check like everyone\'s, until the next day. 0 means none. The limit above on links live and still waiting at once applies as well.',
        'min' => 0, 'max' => 1000, 'rowOptional' => true, 'default' => CUERCODE_LINK_TRUST_EXTRA_LIVE_PER_DAY_DEFAULT,
        'description' => 'Extra links a day a trusted member may put live before their check, past their own allowance (decision 0067)',
    ]);
    // ⏱️ #210 P6 (decision 0087 item 6): the test sites' timed jobs. Shared
    //    settings: changed on the live site only (siteCopySettingSharedKeys()).
    $jobLimitFacts = siteCopyJobLimitFacts();
    $jobLimitWords = [
        'minuteMinutes' => [
            'label' => 'A test site\'s every-minute job counts as running when it ran within (minutes)',
            'help'  => 'Whole minutes, %min% to %max%. The default is %default%. A test site (alpha, beta or release-candidate) refuses to make a dynamic code, give one a new destination or switch one on unless its own every-minute job ran this recently, because only that job can take its codes down or switch them off (decision 0087). Switching a code off always works. Set on the live site; every test site uses it.',
            'description' => 'Test sites: minutes within which the every-minute job must have run (decision 0087)',
        ],
        'dailyHours' => [
            'label' => 'A test site\'s daily job counts as running when it finished within (hours)',
            'help'  => 'Whole hours, %min% to %max%. The default is %default%. As above, for the daily job that re-checks every working code for danger (decision 0087). Set on the live site; every test site uses it.',
            'description' => 'Test sites: hours within which the daily job must have finished (decision 0087)',
        ],
        'takeoverHours' => [
            'label' => 'Live re-checks a test site\'s code once its own re-check is overdue by (hours)',
            'help'  => 'Whole hours, %min% to %max%. The default is %default%. When a test site\'s daily job has stopped, the live site\'s daily job re-checks that site\'s working codes for danger once they are this many hours overdue, and suspends a harmful one; only the test site itself can then take the link down (decision 0087).',
            'description' => 'Test sites: hours overdue before the live daily job re-checks their codes (decision 0087)',
        ],
    ];
    foreach ($jobLimitWords as $jobLimitName => $jobLimitText) {
        $jobLimitFact = $jobLimitFacts[$jobLimitName];
        $fields[] = adminSettingsField([
            'key' => $jobLimitFact['key'], 'section' => 'dynamic', 'subgroup' => 'Test sites\' timed jobs (decision 0087)', 'kind' => 'int', 'group' => 'redirects', 'type' => 'integer',
            'label' => $jobLimitText['label'],
            'help' => str_replace(['%min%', '%max%', '%default%'], [(string) $jobLimitFact['min'], (string) $jobLimitFact['max'], (string) $jobLimitFact['default']], $jobLimitText['help']),
            'min' => $jobLimitFact['min'], 'max' => $jobLimitFact['max'], 'rowOptional' => true, 'default' => $jobLimitFact['default'],
            'description' => $jobLimitText['description'],
        ]);
    }

    // ------------------------------------------- 4c. Abuse reports and takedowns (#169)
    $fields[] = adminSettingsField([
        'key' => 'abuse_mailbox', 'section' => 'abuse', 'kind' => 'email', 'group' => 'abuse', 'type' => 'email',
        'label' => 'Abuse mailbox',
        'help' => 'Every report about a dynamic code and every suspension is emailed here (decision 0034: abuse@cuercode.net, with abuse@qrmy.link forwarding to it). It is also shown on the report page as another way to tell us.',
        'allowEmpty' => false, 'maxLength' => 254,
        'description' => 'Abuse: the mailbox that receives every report and takedown notice (decision 0034; abuse@qrmy.link forwards to it)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'abuse_takedown_promise', 'section' => 'abuse', 'kind' => 'text', 'group' => 'abuse', 'type' => 'string',
        'label' => 'Takedown promise',
        'help' => 'One sentence, shown on the report page, on the page a suspended code shows, and in the emails (decision 0034: "We act on reports within one working day."). Up to 200 characters.',
        'allowEmpty' => false, 'maxLength' => 200,
        'description' => 'Abuse: the takedown promise shown on the report page, the suspended page and in the terms (decision 0034)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'abuse_auto_suspend_reports', 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Reports from different people that suspend a code automatically',
        'help' => 'Whole number, 1 to 100. The default is 3 (decision 0034). Only reports that passed the human check count, and they must come from this many different internet addresses AND this many different networks, so one person with many addresses counts once.',
        'min' => 1, 'max' => 100,
        'description' => 'Abuse: reports from different people (an IPv6 address counts as its /64) within the window below that suspend a dynamic code automatically. Whole number 1-100; anything else means the default of 3.',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'abuse_auto_suspend_window_hours', 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Within how many hours (the window)',
        'help' => 'Whole number of hours, 1 to 720. The default is 24 (decision 0034).',
        'min' => 1, 'max' => 720,
        'description' => 'Abuse: the window, in hours, in which those reports are counted. Whole number 1-720; anything else means the default of 24.',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ABUSE_REPORT_IP_PER_HOUR, 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Most reports from one visitor address in an hour',
        'help' => 'Whole number, 1 to 100. The default is 5. Counted before the human check is asked; an IPv6 address counts as its whole /64 network, as on every other form.',
        'min' => 1, 'max' => 100, 'rowOptional' => true, 'default' => 5,
        'description' => 'Abuse reports: the most one visitor address (IPv6 as its /64) may send in an hour (#169)',
    ]);
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ABUSE_REPORT_EMAILS_PER_HOUR, 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Most emails an hour about reports that do not count',
        'help' => 'Whole number, 1 to 1000. The default is 30. Every report that passed the human check about a real code is always emailed. Reports that did not pass it, or name no code here, are emailed one by one only up to this number an hour; past it they are still kept, listed on /admin/abuse/ and counted in the daily email (#183), so a flood of them cannot bury the real ones.',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => 30,
        'description' => 'Abuse reports: the most report emails sent to the abuse mailbox in an hour (#169)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'abuse_report_network_per_hour', 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Most reports from one network in an hour',
        'help' => 'Whole number, 1 to 1000. The default is 10. A network is an IPv4 /24 or an IPv6 /48 (one person on one connection can hold thousands of IPv6 /64s), counted before the human check is asked (#183).',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => 10,
        'description' => 'Abuse reports: the most stored from one wider network (IPv4 /24, IPv6 /48) in an hour (#183)',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'abuse_report_uncounted_per_hour', 'section' => 'abuse', 'kind' => 'int', 'group' => 'abuse', 'type' => 'integer',
        'label' => 'Most reports about codes that do not exist here, for the whole site, in an hour',
        'help' => 'Whole number, 1 to 1000. The default is 30. Reports that name no dynamic code here are kept only up to this number an hour for the whole site; past it the reporter sees the same thank-you but the report is not kept (#183). Every report about a REAL code is always kept, whether or not it passed the human check (#186), and is shown on the abuse screen and in the daily email.',
        'min' => 1, 'max' => 1000, 'rowOptional' => true, 'default' => 30,
        'description' => 'Abuse reports: the most kept site-wide in an hour about codes that do not exist here (#183, #186)',
    ]);

    // ----------------------------------------------------------------- 5. PayPal
    $fields[] = adminSettingsField([
        'key' => 'paypal_mode', 'section' => 'paypal', 'kind' => 'choice', 'group' => 'paypal', 'type' => 'string',
        'label' => 'PayPal mode',
        'help' => 'Sandbox is for testing with no real money. Charging stays off either way.',
        'options' => ['sandbox' => 'Sandbox (testing)', 'live' => 'Live'],
        'description' => 'PayPal environment',
    ]);
    $paypalKeys = [
        'paypal_client_id'     => 'PayPal client ID',
        'paypal_client_secret' => 'PayPal client secret',
        'paypal_webhook_id'    => 'PayPal webhook ID',
    ];
    foreach ($paypalKeys as $paypalKey => $paypalLabel) {
        $fields[] = adminSettingsField([
            'key' => $paypalKey, 'section' => 'paypal', 'kind' => 'secret', 'group' => 'paypal', 'type' => 'string',
            'label' => $paypalLabel,
            'help' => 'Stored encrypted and never shown again.',
            'description' => $paypalLabel,
        ]);
    }

    // -------------------------------------------------- 6. Prices, VAT, refunds
    $fields[] = adminSettingsField([
        'key' => 'billing_vat_mode', 'section' => 'prices', 'kind' => 'choice', 'group' => 'billing', 'type' => 'string',
        'label' => 'How prices are described',
        'help' => 'Changes the wording on the pricing page straight away.',
        'options' => [
            'inclusive' => 'Prices include VAT',
            'exclusive' => 'Prices exclude VAT',
            'none'      => 'Not VAT-registered (no VAT wording)',
        ],
        'description' => 'How prices are shown: inclusive, exclusive or none',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_vat_rate_percent', 'section' => 'prices', 'kind' => 'decimal', 'group' => 'billing', 'type' => 'float',
        'label' => 'VAT rate (percent)',
        'help' => '0 to 100, up to two decimal places. For example 20 for the UK standard rate.',
        'min' => 0, 'max' => 100,
        'description' => 'VAT rate in percent',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_refund_window_days', 'section' => 'prices', 'kind' => 'int', 'group' => 'billing', 'type' => 'integer',
        'label' => 'Money-back period (days)',
        'help' => '0 to 365. The Terms page must say the same (task #38).',
        'min' => 0, 'max' => 365,
        'description' => 'Money-back period in days',
    ]);

    // 💱 Task 7n Phase 2 (migration 0004): currencies, the price promise and
    //    whether the pricing page shows prices. Group and type match the
    //    migration's rows (tests/test_admin_settings.php checks this).
    // 🌍 Codex finding 1.1: every current ISO 4217 currency whose prices the
    //    database can hold exactly - since upgrade 0006 (decision 0042) that is
    //    all of them, the three-decimal ones such as KWD included.
    $currencyChoices = [];
    foreach (moneyCurrencyInfo() as $currencyCode => $currencyFacts) {
        if (moneyCurrencyCanBeOffered($currencyCode)) {
            $currencyChoices[$currencyCode] = $currencyCode . ' - ' . $currencyFacts['name'];
        }
    }
    $fields[] = adminSettingsField([
        'key' => 'billing_currencies', 'section' => 'prices', 'subgroup' => 'Currencies, price promise and the pricing page', 'kind' => 'currency_list', 'group' => 'billing', 'type' => 'string',
        'label' => 'Currencies prices can be set in',
        'help' => 'Three-letter ISO 4217 codes separated by commas, for example GBP,USD,EUR,CAD. Any current currency can be used, including those with three decimal places (such as KWD) and none (such as JPY). The plan price screen shows one box for each. Removing a currency hides its boxes; prices already saved in it are kept.',
        'allowEmpty' => false, 'maxLength' => 100,
        'description' => 'Currencies prices can be set in: three-letter codes separated by commas, for example GBP,USD,EUR',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_default_currency', 'section' => 'prices', 'subgroup' => 'Currencies, price promise and the pricing page', 'kind' => 'choice', 'group' => 'billing', 'type' => 'string',
        'label' => 'Main currency',
        'help' => 'Must be one of the currencies above. While charging is off, the pricing page shows each plan\'s monthly and yearly prices in this currency. Changing it copies those prices across straight away.',
        'options' => $currencyChoices, 'afterSave' => 'legacy_price_mirror',
        'description' => 'The main currency (a three-letter code such as GBP). Its prices are the ones the public pricing page shows while charging is off',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_price_promise_default_mode', 'section' => 'prices', 'subgroup' => 'Currencies, price promise and the pricing page', 'kind' => 'choice', 'group' => 'billing', 'type' => 'string',
        'label' => 'Price promise for plans that do not set their own',
        'help' => 'How long existing customers keep the price they signed up at when a price goes up. Each plan can choose its own on the Plans screen.',
        'options' => [
            'while_subscribed' => 'For as long as they stay subscribed',
            'fixed_months'     => 'For a set number of months (below)',
            'none'             => 'No promise (a price change applies at their next payment)',
        ],
        'description' => 'Price promise for plans that do not set their own: while_subscribed (customers keep their price for as long as they stay subscribed), fixed_months (for a set number of months) or none',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_price_promise_default_months', 'section' => 'prices', 'subgroup' => 'Currencies, price promise and the pricing page', 'kind' => 'int', 'group' => 'billing', 'type' => 'integer',
        'label' => 'Months the price is kept (for "a set number of months")',
        'help' => '1 to 120. Used only when the promise is "for a set number of months". The default is 12.',
        'min' => 1, 'max' => 120,
        'description' => 'How many months customers keep their price when the price promise is fixed_months',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'pricing_show_prices', 'section' => 'prices', 'subgroup' => 'Currencies, price promise and the pricing page', 'kind' => 'bool', 'group' => 'billing', 'type' => 'boolean',
        'label' => 'Show prices on the pricing page',
        'help' => 'Off hides the price figures; the plans and what they include still show.',
        'description' => 'Pricing page: 1 = show the prices, 0 = hide the price figures (the plans and what they include still show)',
    ]);

    // ------------------------------------------------------------ 7. Free trials
    $fields[] = adminSettingsField([
        'key' => 'billing_trials_enabled', 'section' => 'trials', 'kind' => 'bool', 'group' => 'billing', 'type' => 'boolean',
        'label' => 'Offer free trials',
        'help' => 'Saved now; nothing changes for visitors until the trial sign-up flow is built.',
        'description' => 'Free-trial switch',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_trial_plan_key', 'section' => 'trials', 'kind' => 'plan_key', 'group' => 'billing', 'type' => 'string',
        'label' => 'Plan a trial gives',
        'help' => 'Only paid plans on sale are listed, and only those with no sale dates, no sales cap, a display order above 0 and their own buy button (the plan chosen here must stay on the pricing page).',
        'description' => 'Which plan a free trial gives',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_trial_days', 'section' => 'trials', 'kind' => 'int', 'group' => 'billing', 'type' => 'integer',
        'label' => 'Trial length (days)',
        'help' => '1 to 90.',
        'min' => 1, 'max' => 90,
        'description' => 'Length of a free trial in days',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'billing_trial_requires_card', 'section' => 'trials', 'kind' => 'bool', 'group' => 'billing', 'type' => 'boolean',
        'label' => 'A payment card is needed to start a trial',
        'help' => 'Off means no card is needed.',
        'description' => 'Free trial needs a payment card',
    ]);

    // ------------------------------------------------------- 8. Admin security
    $fields[] = adminSettingsField([
        'key' => CUERCODE_SETTING_ADMIN_SECOND_STEP, 'section' => 'admin-security', 'kind' => 'bool', 'group' => 'security', 'type' => 'boolean',
        'label' => 'Global Admins must have the second sign-in step',
        'help' => 'On: no admin page opens for a Global Admin until they have turned on an app or a passkey for their account. It must be on before the public launch. You can switch it on once your own account has the step and unused recovery codes. Who has it is under "Second sign-in step" in the admin menu. Set on the live site only.',
        'default' => '0', 'rowOptional' => true,
        'confirmText' => 'I have checked that every copy of the site runs the current program (an older one would sign people in without the step).',
        'description' => 'Global Admins must have the second sign-in step',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'admin_reauth_idle_minutes', 'section' => 'admin-security', 'kind' => 'int', 'group' => 'admin', 'type' => 'integer',
        'label' => 'Ask for the password again after (minutes without a change)',
        'help' => '5 to 60. The default is 15.',
        'min' => 5, 'max' => 60,
        'description' => 'Admin password confirmation idle limit in minutes',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'admin_reauth_max_minutes', 'section' => 'admin-security', 'kind' => 'int', 'group' => 'admin', 'type' => 'integer',
        'label' => 'The longest a password confirmation lasts (minutes)',
        'help' => '15 to 480, and never shorter than the number above. The default is 60.',
        'min' => 15, 'max' => 480,
        'description' => 'Admin password confirmation absolute limit in minutes',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'admin_display_timezone', 'section' => 'admin-security', 'kind' => 'timezone', 'group' => 'admin', 'type' => 'string',
        'label' => 'Time zone for dates in the admin area',
        'help' => 'For example Europe/London. Stored times stay in UTC.',
        'allowEmpty' => false,
        'description' => 'Time zone for dates shown in the admin area',
    ]);
    $fields[] = adminSettingsField([
        'key' => 'trusted_proxy_ips', 'section' => 'admin-security', 'subgroup' => 'Visitor address', 'kind' => 'ip_ranges', 'group' => 'security', 'type' => 'string',
        'label' => 'Trusted forwarding servers (addresses or ranges)',
        'help' => 'Leave empty unless your host puts its own forwarding server in front of the site. Exact addresses or ranges such as 10.0.0.0/8, separated by commas, spaces or new lines. See "Visitor address check" on the overview page.',
        'maxLength' => 2000, 'rowOptional' => true,
        'description' => 'Forwarding servers trusted to report the visitor address (addresses or CIDR ranges)',
    ]);

    // The two "send me an emailed link" forms share three limits each. The
    // allowed range and the starting value come from fn_auth.php (the same
    // numbers the code enforces), so the editor and the code cannot disagree.
    // The rows are not seeded: with no row the code uses its default, and the
    // first save from this screen creates the row.
    $linkBounds = authLinkRequestLimitBounds();
    $linkForms = [
        'verification_resend'    => 'Asking for a new verification link',
        'password_reset_request' => 'Forgot password',
    ];
    $linkLimitWords = [
        'min_gap_seconds' => [
            'label' => 'Shortest wait between two links to the same account (seconds)',
            'what'  => 'The shortest time, in whole seconds, before the same account can be sent another link.',
            'text'  => 'Seconds between links to the same account',
        ],
        'daily_cap' => [
            'label' => 'Most links one account can be sent in 24 hours',
            'what'  => 'The most links one account can be sent in 24 hours.',
            'text'  => 'Most links per account in 24 hours',
        ],
        'ip_per_hour' => [
            'label' => 'Most requests from one visitor address in an hour',
            'what'  => 'The most requests one visitor address can make in an hour, whoever the account is.',
            'text'  => 'Most requests per visitor address per hour',
        ],
    ];
    foreach ($linkForms as $linkPrefix => $linkFormName) {
        foreach ($linkLimitWords as $linkSuffix => $linkWords) {
            $linkBound = $linkBounds[$linkSuffix];
            $fields[] = adminSettingsField([
                'key' => $linkPrefix . '_' . $linkSuffix, 'section' => 'admin-security', 'subgroup' => $linkFormName,
                'kind' => 'int', 'group' => 'security', 'type' => 'integer',
                'label' => $linkWords['label'],
                'help' => $linkWords['what'] . ' Whole numbers, ' . $linkBound['min'] . ' to ' . $linkBound['max'] . '. The default is ' . $linkBound['default'] . '. A bigger gap or a smaller number is stricter.',
                'min' => $linkBound['min'], 'max' => $linkBound['max'], 'rowOptional' => true, 'default' => $linkBound['default'],
                'description' => $linkFormName . ': ' . $linkWords['text'],
            ]);
        }
    }

    $registry = [];
    foreach ($fields as $field) {
        $registry[$field['key']] = $field;
    }

    return $registry;
}

/**
 * 📑 The registry entries of one section, in page order. PURE.
 *
 * @param string $sectionId One of adminSettingsSections()'s keys
 * @return array<string, array<string, mixed>> Empty for an unknown section
 */
function adminSettingsFieldsForSection(string $sectionId): array
{
    $found = [];

    foreach (adminSettingsRegistry() as $key => $field) {
        if ($field['section'] === $sectionId) {
            $found[$key] = $field;
        }
    }

    return $found;
}

/**
 * 🤫 Does this registry entry hold a secret? PURE.
 *
 * @param array<string, mixed> $field A registry entry
 * @return bool
 */
function adminSettingsFieldIsSecret(array $field): bool
{
    return isset($field['kind']) && $field['kind'] === 'secret';
}

// ==============================================================================
// ✅ PURE: validators (plan §7.2)
// ==============================================================================

/**
 * 🔎 Is this text a GUID (8-4-4-4-12 hexadecimal)? PURE.
 *
 * @param string $text Text to test
 * @return bool
 */
function adminSettingsIsGuid(#[\SensitiveParameter] string $text): bool
{
    return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $text) === 1;
}

/**
 * 🔎 Is this text a domain name such as example.com? PURE.
 *
 * @param string $text Text to test
 * @return bool
 */
function adminSettingsIsDomainName(#[\SensitiveParameter] string $text): bool
{
    if (strlen($text) > 253) {
        return false;
    }

    return preg_match('/^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/', $text) === 1;
}

/**
 * 🙈 Does this text hold a hidden character? PURE. "Hidden" means a control
 *    character (so a line break or tab too), an invisible formatting
 *    character (zero-width space, direction marks, the byte-order mark) or
 *    the Unicode line and paragraph separators. The text must already be
 *    valid UTF-8 (the callers check that first); invalid text counts as
 *    hidden-character trouble too, so it is never let through.
 *
 * @param string $text            Text to test
 * @param bool   $allowLineBreaks True to let ordinary tab, line feed and carriage return through
 * @return bool
 */
function adminSettingsHasHiddenCharacter(#[\SensitiveParameter] string $text, bool $allowLineBreaks): bool
{
    if ($allowLineBreaks) {
        $text = str_replace(["\t", "\n", "\r"], ' ', $text);
    }

    $found = preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $text);

    // preg_match() gives false for invalid UTF-8: treat that as a problem.
    return ($found !== 0);
}

/**
 * 🤫 Check a secret VALUE and tidy it (trim). PURE. Error messages never
 *    repeat the value.
 *
 * @param string $typed  What was typed (may be empty)
 * @param string $format '', 'guid' or 'guid_or_domain'
 * @return array{ok: bool, value: string, error: string}
 */
function adminSettingsCheckSecretValue(#[\SensitiveParameter] string $typed, string $format): array
{
    $value = trim($typed);

    if ($value === '') {
        return ['ok' => true, 'value' => '', 'error' => ''];
    }

    // 🔤 Invalid UTF-8 is refused first (the pattern below needs valid text).
    if (preg_match('//u', $value) !== 1) {
        return ['ok' => false, 'value' => '', 'error' => 'That contains characters that are not valid text. Copy and paste it again.'];
    }

    // 🚫 Control characters (so line breaks and tabs), invisible formatting
    //    characters (zero-width spaces, direction marks) and the Unicode line
    //    and paragraph separators inside the value.
    if (adminSettingsHasHiddenCharacter($value, false)) {
        return ['ok' => false, 'value' => '', 'error' => 'That contains a line break or another hidden character. Copy and paste it again, without anything around it.'];
    }

    if (mb_strlen($value, 'UTF-8') > CUERCODE_ADMIN_SECRET_MAX_LENGTH) {
        return ['ok' => false, 'value' => '', 'error' => 'That is too long (the limit is ' . CUERCODE_ADMIN_SECRET_MAX_LENGTH . ' characters).'];
    }

    if ($format === 'guid') {
        if (!adminSettingsIsGuid($value)) {
            return ['ok' => false, 'value' => '', 'error' => 'That does not look right. It should be letters and numbers in groups separated by dashes (8-4-4-4-12).'];
        }
    } elseif ($format === 'guid_or_domain') {
        if (!adminSettingsIsGuid($value) && !adminSettingsIsDomainName($value)) {
            return ['ok' => false, 'value' => '', 'error' => 'That does not look right. It should be the tenant ID (letters and numbers in groups separated by dashes) or a domain name such as example.com.'];
        }
    } elseif ($format === 'go2mylink_key') {
        // 🔗 #165: Go2My.Link's key shape (g2ml_apiGenerateKey(): "g2ml_",
        //    8 characters, "_", 43 characters, all letters, digits, - or _).
        if (preg_match('/^g2ml_[A-Za-z0-9_-]{8}_[A-Za-z0-9_-]{43}$/D', $value) !== 1) {
            return ['ok' => false, 'value' => '', 'error' => 'That does not look like a Go2My.Link API key. It starts with g2ml_ and is 57 characters long. Copy it again from the Go2My.Link dashboard.'];
        }
    }

    return ['ok' => true, 'value' => $value, 'error' => ''];
}

/**
 * 🤫 What should happen to a secret, from its box and its "Remove" tick.
 *    PURE.
 *
 *   - tick + typed text  → refused (which one was meant?);
 *   - tick               → 'clear';
 *   - empty box          → 'keep' (the stored value stays);
 *   - typed text         → 'set' (after checks) or 'invalid'.
 *
 * @param string $typed  The box
 * @param bool   $remove The "Remove" tick
 * @param string $format '', 'guid' or 'guid_or_domain'
 * @return array{action: string, value: string, error: string}
 */
function adminSettingsSecretIntent(#[\SensitiveParameter] string $typed, bool $remove, string $format): array
{
    if ($remove && trim($typed) !== '') {
        return ['action' => 'invalid', 'value' => '', 'error' => 'Either type a new value or tick "Remove", not both.'];
    }

    if ($remove) {
        return ['action' => 'clear', 'value' => '', 'error' => ''];
    }

    if (trim($typed) === '') {
        return ['action' => 'keep', 'value' => '', 'error' => ''];
    }

    $checked = adminSettingsCheckSecretValue($typed, $format);
    if (!$checked['ok']) {
        return ['action' => 'invalid', 'value' => '', 'error' => $checked['error']];
    }

    return ['action' => 'set', 'value' => $checked['value'], 'error' => ''];
}

/**
 * 🌐 Check a discovery address (an https web address the site will fetch from
 *    the server). PURE. Because the SITE visits this address, it is kept
 *    narrow: https only; a website NAME (never an IP number, written plainly
 *    or in square brackets, and never "localhost"); no port except the
 *    standard 443; no user name or password; and ASCII only (an international
 *    name must be written in its "xn--" form).
 *
 * 🧹 Final review N-3 (2026-11-25): also refused - a name with only one part
 *    ("intranet"), and names that only ever point inside a network or are
 *    made to point anywhere: *.localhost, *.local, *.internal, *.localdomain,
 *    *.home.arpa, and the "address inside the name" services *.nip.io,
 *    *.sslip.io and *.xip.io (where 10.0.0.1.nip.io means 10.0.0.1).
 *
 *    ⚠️ This is HYGIENE, not protection against the site being tricked into
 *    calling something private: any public name can be pointed at a private
 *    address by whoever controls it, and no list of names can stop that. The
 *    real controls are in fn_oauth.php's fetches: the certificate must be
 *    valid for the name (TLS checks on), redirects are never followed, and
 *    only https is spoken. This list just stops obvious mistakes and makes a
 *    plainly wrong address fail here, with a clear message, rather than later.
 *
 * @param string $text The trimmed address
 * @return array{ok: bool, value: string, error: string}
 */
function adminSettingsValidateHttpsAddress(string $text): array
{
    $refuse = static function (string $message): array {
        return ['ok' => false, 'value' => '', 'error' => $message];
    };

    if (preg_match('/\s/', $text) === 1) {
        return $refuse('An address cannot contain spaces.');
    }

    // A backslash is read differently by browsers and servers: never allowed.
    if (str_contains($text, '\\')) {
        return $refuse('Type a web address that starts with https:// (use / and not \\).');
    }

    // Split off the part between "https://" and the first / ? or #.
    if (preg_match('~^https://([^/?#]*)~i', $text, $match) !== 1 || $match[1] === '') {
        return $refuse('Type a web address that starts with https:// followed by a website name.');
    }
    $authority = $match[1];

    if (str_contains($authority, '@')) {
        return $refuse('Type a web address with no user name or password in it.');
    }

    if (str_starts_with($authority, '[')) {
        return $refuse('The address must name a website (such as login.example.com), not an IP number.');
    }

    $host = $authority;
    $colon = strpos($authority, ':');
    if ($colon !== false) {
        $host = substr($authority, 0, $colon);
        if (substr($authority, $colon + 1) !== '443') {
            return $refuse('Leave the port out (or use :443). No other port is allowed.');
        }
    }

    if (preg_match('/^[\x21-\x7E]+$/', $host) !== 1) {
        return $refuse('Write the website name with letters, numbers and dashes only. An international name must be written in its "xn--" form.');
    }

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $refuse('The address must name a website (such as login.example.com), not an IP number.');
    }

    // Labels of letters, numbers and dashes, at least two of them, and a last
    // label that starts with a letter (so "127.1" and "0x7f.1" never pass).
    if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host) !== 1) {
        return $refuse('The address must name a website with a proper domain, such as login.example.com.');
    }

    // 🧹 N-3: names that only work inside a network, or that turn any
    //    address into a name (hygiene - see the docblock).
    $lowerHost = strtolower($host);
    foreach (adminSettingsRefusedHostSuffixes() as $suffix) {
        if ($lowerHost === $suffix || str_ends_with($lowerHost, '.' . $suffix)) {
            return $refuse('The address must be a public website name, such as login.example.com. Names ending in .' . $suffix . ' are not accepted.');
        }
    }

    if (parse_url($text) === false) {
        return $refuse('That does not look like a web address.');
    }

    return ['ok' => true, 'value' => $text, 'error' => ''];
}

/**
 * 🧹 The name endings a discovery address may not have (final review N-3).
 *    PURE. Names that only ever point inside a network (localhost, local,
 *    internal, localdomain, home.arpa) and services that turn an address
 *    written into the name into that address (nip.io, sslip.io, xip.io).
 *    Hygiene only - see adminSettingsValidateHttpsAddress(). The ONE list is
 *    CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES (fn_redirects.php), which every
 *    dynamic-code destination check uses too (round-seven review, Low 2).
 *
 * @return array<int, string> Lower-case endings, without the leading dot
 */
function adminSettingsRefusedHostSuffixes(): array
{
    if (!defined('CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
    }

    return CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES;
}

/**
 * 🏠 Check the website's own address (the "site_url" setting). PURE.
 *
 *    It is the discovery-address check (https only, a proper public website
 *    name, no IP number, no localhost or internal names, no user name or
 *    password, no odd port) PLUS: nothing after the website name. A path, a
 *    query, a "#" part or a doubled slash is refused, because the code adds
 *    its own path ("/verify-email?token=..."). One trailing slash is accepted
 *    and removed, ":443" is removed, and the scheme and name are written in
 *    lower case, so the saved value is always the one plain form
 *    "https://name.example".
 *
 * @param string $text The trimmed address
 * @return array{ok: bool, value: string, error: string}
 */
function adminSettingsValidateSiteAddress(string $text): array
{
    // 1. The shared rules first (https, public-looking name, no IP, no port but 443 ...).
    $shared = adminSettingsValidateHttpsAddress($text);
    if ($shared['ok'] !== true) {
        return $shared;
    }

    // 2. Split the name from whatever follows it. The shared check proved the
    //    text starts with "https://" and a non-empty name.
    if (preg_match('~^https://([^/?#]*)(.*)$~is', $text, $parts) !== 1) {
        return ['ok' => false, 'value' => '', 'error' => 'That does not look like a web address.'];
    }
    $authority = strtolower($parts[1]);
    $rest      = $parts[2];

    // 3. Only a single "/" may follow (a trailing slash, which is removed).
    if ($rest !== '' && $rest !== '/') {
        return ['ok' => false, 'value' => '', 'error' => 'Give only the website name, for example https://alpha.example.com. Leave out any page path, "?" part or "#" part.'];
    }

    // 4. ":443" is the normal HTTPS port: drop it so the value is written one way.
    if (str_ends_with($authority, ':443')) {
        $authority = substr($authority, 0, -4);
    }

    return ['ok' => true, 'value' => 'https://' . $authority, 'error' => ''];
}

/**
 * ✅ Validate and tidy ONE non-secret value for its registry entry (and, for
 *    secrets, the value mode: '' means "clear"). PURE.
 *
 * @param array<string, mixed> $field   A registry entry
 * @param string               $raw     What was submitted
 * @param array<string, mixed> $context Extra facts: 'planKeys' (list of plan keys a trial may use)
 * @return array{ok: bool, value: string, error: string} value is the text to store
 */
function adminSettingsValidateValue(array $field, #[\SensitiveParameter] string $raw, array $context = []): array
{
    $kind = (string) $field['kind'];

    if ($kind === 'secret') {
        return adminSettingsCheckSecretValue($raw, (string) $field['secretFormat']);
    }

    $text = trim($raw);

    // 🔤 Invalid UTF-8 is refused first (the hidden-character test needs valid text).
    if (preg_match('//u', $text) !== 1) {
        return ['ok' => false, 'value' => '', 'error' => 'That contains characters that are not valid text.'];
    }

    // 🚫 No control characters, line breaks, invisible formatting characters
    //    or Unicode line separators in any single-line value. The list of
    //    trusted forwarding servers is a multi-line box, so ordinary line
    //    breaks and tabs are fine there (and only there).
    if ($kind !== 'ip_ranges' && $kind !== 'host_list' && $kind !== 'email_list') {
        if (adminSettingsHasHiddenCharacter($text, false)) {
            return ['ok' => false, 'value' => '', 'error' => 'That contains a line break or another hidden character.'];
        }
    } elseif (adminSettingsHasHiddenCharacter($text, true)) {
        return ['ok' => false, 'value' => '', 'error' => 'That contains a hidden character.'];
    }

    $maxLength = (int) $field['maxLength'];
    if (mb_strlen($text, 'UTF-8') > $maxLength) {
        return ['ok' => false, 'value' => '', 'error' => 'That is too long (the limit is ' . $maxLength . ' characters).'];
    }

    // 🈳 Empty is allowed for some entries and refused for others.
    if ($text === '' && $kind !== 'bool') {
        // Only free-text style entries may be empty; a number (unless its
        // blank means something), a choice, a time zone and so on must always
        // have a value.
        if ($field['mayBeBlank'] === true) {
            return ['ok' => true, 'value' => '', 'error' => ''];
        }
        if ($field['allowEmpty'] === true && in_array($kind, ['text', 'email', 'ip_ranges', 'email_list'], true)) {
            return ['ok' => true, 'value' => '', 'error' => ''];
        }
        return ['ok' => false, 'value' => '', 'error' => 'This cannot be empty.'];
    }

    if ($kind === 'bool') {
        if ($text === '1') {
            return ['ok' => true, 'value' => '1', 'error' => ''];
        }
        if ($text === '' || $text === '0') {
            return ['ok' => true, 'value' => '0', 'error' => ''];
        }
        return ['ok' => false, 'value' => '', 'error' => 'Choose on or off.'];
    }

    if ($kind === 'keep_days') {
        // 🗓️ #232: whole days, or -1 for "until deleted".
        if ($text === (string) CUERCODE_CODE_KEEP_UNTIL_DELETED) {
            return ['ok' => true, 'value' => $text, 'error' => ''];
        }
        if (!adminSettingsNumberTextIsCanonical('int', $text) || (int) $text < (int) $field['min'] || (int) $text > (int) $field['max']) {
            return ['ok' => false, 'value' => '', 'error' => 'Type a whole number from ' . (int) $field['min'] . ' to ' . (int) $field['max'] . ', or -1 for "until deleted".'];
        }
        return ['ok' => true, 'value' => $text, 'error' => ''];
    }

    if ($kind === 'int') {
        // 🔢 Digits only: no sign, no decimal point, no "1e3" - and no leading
        //    zero ("01" and "000030" are refused the same way, so a number is
        //    only ever written one way).
        // 📣 Final review M-4: the message names the allowed range (and only
        //    mentions a leading zero when there is one), because a value like
        //    "-5", "30.0" or "1e3" may have been stored by hand rather than
        //    typed by the admin now.
        if (!adminSettingsNumberTextIsCanonical('int', $text)) {
            $intRange = 'Type a whole number from ' . (int) $field['min'] . ' to ' . (int) $field['max'];
            if (preg_match('/^0[0-9]+$/', $text) === 1) {
                return ['ok' => false, 'value' => '', 'error' => $intRange . ', with no zero at the start.'];
            }
            return ['ok' => false, 'value' => '', 'error' => $intRange . '.'];
        }
        $number = (int) $text;
        if ($number < (int) $field['min'] || $number > (int) $field['max']) {
            return ['ok' => false, 'value' => '', 'error' => 'Type a whole number from ' . (int) $field['min'] . ' to ' . (int) $field['max'] . '.'];
        }
        // 🛡️ The email clean-up periods are also checked by the rule the
        //    clean-up job itself uses, so the two can never disagree.
        if (str_starts_with((string) $field['key'], 'email_queue_') && function_exists('parseEmailQueueRetentionDays')) {
            if (parseEmailQueueRetentionDays($text) === null) {
                return ['ok' => false, 'value' => '', 'error' => 'Type a whole number from 1 to 3650.'];
            }
        }
        return ['ok' => true, 'value' => (string) $number, 'error' => ''];
    }

    if ($kind === 'decimal') {
        if (!adminSettingsNumberTextIsCanonical('decimal', $text)) {
            $decimalRange = 'Type a number from ' . (int) $field['min'] . ' to ' . (int) $field['max'] . ' with up to two decimal places';
            if (preg_match('/^0[0-9]/', $text) === 1) {
                return ['ok' => false, 'value' => '', 'error' => $decimalRange . ' and no zero at the start, for example 20 or 17.5.'];
            }
            return ['ok' => false, 'value' => '', 'error' => $decimalRange . ', for example 20 or 17.5.'];
        }
        $number = (float) $text;
        if ($number < (float) $field['min'] || $number > (float) $field['max']) {
            return ['ok' => false, 'value' => '', 'error' => 'Type a number from ' . (int) $field['min'] . ' to ' . (int) $field['max'] . '.'];
        }
        return ['ok' => true, 'value' => number_format($number, 2, '.', ''), 'error' => ''];
    }

    if ($kind === 'choice') {
        if (!array_key_exists($text, $field['options'])) {
            return ['ok' => false, 'value' => '', 'error' => 'Choose one of the options listed.'];
        }
        return ['ok' => true, 'value' => $text, 'error' => ''];
    }

    if ($kind === 'email') {
        if (preg_match('/\s/', $text) === 1 || strlen($text) > 254 || filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'value' => '', 'error' => 'Type a full email address, for example notifications@example.com.'];
        }
        // 🚫 PHP accepts "a@[127.0.0.1]" (an address written with an IP number
        //    in square brackets). A mailbox is never given that way.
        if (preg_match('/@\[/', $text) === 1) {
            return ['ok' => false, 'value' => '', 'error' => 'Type an email address that ends in a domain name such as example.com, not in an IP number.'];
        }
        return ['ok' => true, 'value' => $text, 'error' => ''];
    }

    if ($kind === 'https_url') {
        return adminSettingsValidateHttpsAddress($text);
    }

    if ($kind === 'site_url') {
        return adminSettingsValidateSiteAddress($text);
    }

    if ($kind === 'scopes') {
        $tokens = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens) || $tokens === []) {
            return ['ok' => false, 'value' => '', 'error' => 'Type the scopes, separated by spaces. They must include openid.'];
        }
        $clean = [];
        foreach ($tokens as $token) {
            if (preg_match('/^[a-z0-9.:\/_-]+$/', $token) !== 1) {
                return ['ok' => false, 'value' => '', 'error' => 'Scopes can only use lower-case letters, numbers and . : / _ - characters.'];
            }
            if (!in_array($token, $clean, true)) {
                $clean[] = $token;
            }
        }
        if (!in_array('openid', $clean, true)) {
            return ['ok' => false, 'value' => '', 'error' => 'The scopes must include openid.'];
        }
        return ['ok' => true, 'value' => implode(' ', $clean), 'error' => ''];
    }

    if ($kind === 'timezone') {
        if (!in_array($text, \DateTimeZone::listIdentifiers(), true)) {
            return ['ok' => false, 'value' => '', 'error' => 'Type a time zone name such as Europe/London.'];
        }
        return ['ok' => true, 'value' => $text, 'error' => ''];
    }

    if ($kind === 'plan_key') {
        $planKeys = [];
        if (isset($context['planKeys']) && is_array($context['planKeys'])) {
            $planKeys = $context['planKeys'];
        }
        if (!in_array($text, $planKeys, true)) {
            return ['ok' => false, 'value' => '', 'error' => 'Choose one of the plans listed.'];
        }
        return ['ok' => true, 'value' => $text, 'error' => ''];
    }

    if ($kind === 'ip_ranges') {
        if (!function_exists('clientIpParseRangeList')) {
            return ['ok' => false, 'value' => '', 'error' => 'The address checker is not available, so this cannot be saved.'];
        }
        $entries = preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($entries)) {
            $entries = [];
        }
        $parsed = clientIpParseRangeList(implode(' ', $entries));
        if ($parsed['invalid'] !== []) {
            // 📏 Decision 0015: say WHY each entry is refused (not an address,
            //    a "/024"-style number, or a range wider than /8 or /32). The
            //    first three reasons are shown so the message stays readable.
            $reasons = [];
            if (isset($parsed['problems']) && is_array($parsed['problems'])) {
                $reasons = array_slice($parsed['problems'], 0, 3);
            }
            if ($reasons === []) {
                return ['ok' => false, 'value' => '', 'error' => 'These are not valid addresses or ranges: ' . implode(', ', array_slice($parsed['invalid'], 0, 3)) . '.'];
            }
            $more = '';
            if (count($parsed['invalid']) > 3) {
                $more = ' (' . (count($parsed['invalid']) - 3) . ' more entries have problems too.)';
            }
            return ['ok' => false, 'value' => '', 'error' => implode(' ', $reasons) . $more];
        }
        return ['ok' => true, 'value' => implode(', ', $entries), 'error' => ''];
    }

    if ($kind === 'email_list') {
        // 📧 #210 P6 (decision 0075): a test site's testers - email
        //    addresses, tidied, each once, stored as "a@x.com, b@y.org".
        if (!function_exists('emailTesterListParse')) {
            return ['ok' => false, 'value' => '', 'error' => 'The address checker is not available, so this cannot be saved.'];
        }
        $parsed = emailTesterListParse($text);
        if (!$parsed['ok']) {
            return ['ok' => false, 'value' => '', 'error' => $parsed['error']];
        }
        return ['ok' => true, 'value' => implode(', ', $parsed['entries']), 'error' => ''];
    }

    if ($kind === 'host_list') {
        // 🔗 Decision 0049: dynamic_refused_link_hosts - website names or
        //    name/path entries, tidied, each once, stored as "bit.ly, t.co".
        //    At least one: decision 0049 rules out accepting them all.
        $parsed = dynamicQrParseRefusedHostList($text);
        if (!$parsed['ok']) {
            return ['ok' => false, 'value' => '', 'error' => $parsed['error']];
        }
        if ($parsed['entries'] === []) {
            return ['ok' => false, 'value' => '', 'error' => 'Name at least one short-link service (decision 0049 rules out accepting them all).'];
        }
        return ['ok' => true, 'value' => implode(', ', $parsed['entries']), 'error' => ''];
    }

    if ($kind === 'day_list') {
        // 📧 Decision 0117: days before an API key ends, stored as "30, 7, 1, 0" or "none".
        $parsed = apiKeyReminderParseDays($text);
        if (!$parsed['ok']) {
            return ['ok' => false, 'value' => '', 'error' => $parsed['error']];
        }
        return ['ok' => true, 'value' => apiKeyReminderDaysText($parsed['days']), 'error' => ''];
    }

    if ($kind === 'provider_list') {
        // 🛡️ #168: link_safety_providers - known providers only, each once,
        //    stored as "webrisk" or "webrisk,other" (lower case, commas).
        $parsed = urlReputationParseProviderList($text);
        if (!$parsed['ok']) {
            return ['ok' => false, 'value' => '', 'error' => $parsed['error']];
        }
        return ['ok' => true, 'value' => implode(',', $parsed['providers']), 'error' => ''];
    }

    if ($kind === 'currency_list') {
        // 💱 billing_currencies: known codes only, each once, stored as
        //    "GBP,USD,EUR" (upper case, commas, no spaces).
        $parsed = moneyParseCurrencyList($text);
        if (!$parsed['ok']) {
            return ['ok' => false, 'value' => '', 'error' => $parsed['error']];
        }
        return ['ok' => true, 'value' => implode(',', $parsed['codes']), 'error' => ''];
    }

    // 🔤 'text': plain text.
    return ['ok' => true, 'value' => $text, 'error' => ''];
}

/**
 * 🔢 Is this number written in the one allowed way? PURE. A whole number is
 *    "0" or digits that do not start with 0 (up to 6); a decimal is the same
 *    (up to 3 digits) with an optional "." and one or two more digits. So
 *    "01", "000030", "+5", "1e3" and ".5" are all refused, and "30" and
 *    "030" can never be treated differently.
 *
 * @param string $kind 'int' or 'decimal'
 * @param string $text The (already trimmed) text
 * @return bool
 */
function adminSettingsNumberTextIsCanonical(string $kind, string $text): bool
{
    if ($kind === 'int') {
        return preg_match('/^(?:0|[1-9][0-9]{0,5})$/', $text) === 1;
    }

    if ($kind === 'keep_days') {
        return $text === '-1' || preg_match('/^(?:0|[1-9][0-9]{0,5})$/', $text) === 1;
    }

    if ($kind === 'decimal') {
        return preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?$/', $text) === 1;
    }

    return false;
}

/**
 * 🔄 A stored value in the same shape the validator produces, so "unchanged"
 *    can be told reliably (the database keeps '1' for on, '30' for 30 and so
 *    on, but may hold older spellings). PURE.
 *
 * @param array<string, mixed> $field A registry entry
 * @param string|null          $raw   What the row holds
 * @return string
 */
function adminSettingsCanonicalCurrent(array $field, ?string $raw): string
{
    if ($raw === null) {
        $raw = '';
    }

    $kind = (string) $field['kind'];

    if ($kind === 'bool') {
        if (filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
            return '1';
        }
        return '0';
    }

    if ($kind === 'int') {
        if (preg_match('/^\s*[0-9]+\s*$/', $raw) === 1) {
            return (string) ((int) trim($raw));
        }
        return trim($raw);
    }

    if ($kind === 'decimal') {
        if (is_numeric(trim($raw))) {
            return number_format((float) trim($raw), 2, '.', '');
        }
        return trim($raw);
    }

    if ($kind === 'ip_ranges') {
        $entries = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($entries)) {
            return implode(', ', $entries);
        }
    }

    if ($kind === 'currency_list') {
        $parsed = moneyParseCurrencyList($raw);
        if ($parsed['ok']) {
            return implode(',', $parsed['codes']);
        }
    }

    if ($kind === 'day_list') {
        $parsed = apiKeyReminderParseDays($raw);
        if ($parsed['ok']) {
            return apiKeyReminderDaysText($parsed['days']);
        }
    }

    if ($kind === 'provider_list') {
        $parsed = urlReputationParseProviderList($raw);
        if ($parsed['ok']) {
            return implode(',', $parsed['providers']);
        }
    }

    if ($kind === 'host_list') {
        $parsed = dynamicQrParseRefusedHostList($raw);
        if ($parsed['ok']) {
            return implode(', ', $parsed['entries']);
        }
    }

    if ($kind === 'email_list' && function_exists('emailTesterListParse')) {
        $parsed = emailTesterListParse($raw);
        if ($parsed['ok']) {
            return implode(', ', $parsed['entries']);
        }
    }

    return trim($raw);
}

/**
 * 🧮 Work out what a submitted section would change, and what is wrong with
 *    it. PURE (no database): the caller passes the current state and the
 *    plan keys. Reads only the registry entries of THIS section, so a field
 *    from another section - or a locked key - in a hand-made request is never
 *    even looked at.
 *
 * Form field names: f[<key>] for every box; rm[<key>] for a secret's "Remove"
 * tick; confirm[<key>] for a "confirm" tick. A box that is missing from the
 * request is left alone.
 *
 * @param string                                  $sectionId Section id
 * @param array<string, mixed>                    $post      The $_POST array
 * @param array<string, array<string, mixed>>     $current   key => state from adminSettingsStateFromRow()
 * @param array<string, mixed>                    $context   'planKeys' => list
 * @return array{unknownSection: bool, errors: array<string, string>, changes: array<int, array<string, mixed>>}
 */
function adminSettingsProcessSection(string $sectionId, #[\SensitiveParameter] array $post, array $current, array $context = []): array
{
    $outcome = ['unknownSection' => false, 'errors' => [], 'changes' => []];

    $fields = adminSettingsFieldsForSection($sectionId);
    if ($fields === []) {
        $outcome['unknownSection'] = true;
        return $outcome;
    }

    $posted = [];
    if (isset($post['f']) && is_array($post['f'])) {
        $posted = $post['f'];
    }
    $removeTicks = [];
    if (isset($post['rm']) && is_array($post['rm'])) {
        $removeTicks = $post['rm'];
    }
    $confirmTicks = [];
    if (isset($post['confirm']) && is_array($post['confirm'])) {
        $confirmTicks = $post['confirm'];
    }

    // 📌 What each box will hold after saving (for the idle/max rule below).
    $newCanonical = [];

    foreach ($fields as $key => $field) {
        $state = ['exists' => false, 'hasValue' => false, 'value' => null];
        if (isset($current[$key]) && is_array($current[$key])) {
            $state = array_merge($state, $current[$key]);
        }

        // 🤝 #210 P3: a setting every copy shares is only shown on a test
        //    copy, never changed there (decision 0083).
        if (isset($state['readOnlyHere']) && $state['readOnlyHere'] === true) {
            continue;
        }

        // ---------------------------------------------------------------- secret
        if (adminSettingsFieldIsSecret($field)) {
            $typed = '';
            if (isset($posted[$key])) {
                if (!is_string($posted[$key])) {
                    $outcome['errors'][$key] = 'That was not understood.';
                    continue;
                }
                $typed = $posted[$key];
            }
            $remove = (isset($removeTicks[$key]) && $removeTicks[$key] === '1');

            $intent = adminSettingsSecretIntent($typed, $remove, (string) $field['secretFormat']);
            // 🧹 The typed copy is not needed any more.
            $typed = '';

            if ($intent['action'] === 'invalid') {
                $outcome['errors'][$key] = $intent['error'];
                continue;
            }
            if ($intent['action'] === 'keep') {
                continue;
            }
            if ($intent['action'] === 'clear' && !$state['hasValue']) {
                // Nothing stored, nothing to remove.
                continue;
            }
            $outcome['changes'][] = [
                'key'    => $key,
                'action' => $intent['action'],
                'value'  => $intent['value'],
            ];
            continue;
        }

        // ------------------------------------------------------------ not a secret
        if (!array_key_exists($key, $posted)) {
            continue;
        }
        if (!is_string($posted[$key])) {
            $outcome['errors'][$key] = 'That was not understood.';
            continue;
        }

        $currentCanonical = adminSettingsCanonicalCurrent($field, $state['value']);
        // 📌 #232: a switch that is ON while nothing is saved, or it could
        //    never be turned off (off would look like "no change").
        if ($field['kind'] === 'bool' && $state['exists'] !== true && $field['default'] === '1') {
            $currentCanonical = '1';
        }
        $newCanonical[$key] = $currentCanonical;

        // ➖ Same as what is stored: nothing to check, nothing to save. A
        //    number only counts as "the same" when it is written the one
        //    allowed way (so "030" is refused like "000030", never waved
        //    through because it happens to equal the stored 30).
        $postedTrimmed = trim($posted[$key]);

        // ➖ Final review M-4: exactly what is stored, sent back untouched -
        //    skip it, even when the stored text is not written the allowed
        //    way (a value such as "-5", "30.0" or "1e3" put in the database
        //    by hand). The form draws the stored value as it is, so saving
        //    the section untouched must never fail because of it. (A row
        //    must exist for this: an empty box for a missing row is handled
        //    just below.)
        if ($state['exists'] === true && $postedTrimmed === $currentCanonical) {
            continue;
        }

        // 📌 Final review M-3: a setting that is allowed to have no row (the
        //    code then uses its own default) and has none: an empty box means
        //    "keep using the default" - nothing to save, nothing to refuse.
        if ($field['rowOptional'] === true && $state['exists'] !== true && $postedTrimmed === '') {
            continue;
        }

        $writtenProperly = true;
        if ($field['kind'] === 'int' || $field['kind'] === 'decimal' || $field['kind'] === 'keep_days') {
            $writtenProperly = adminSettingsNumberTextIsCanonical((string) $field['kind'], $postedTrimmed);
        }
        if ($writtenProperly && adminSettingsCanonicalCurrent($field, $posted[$key]) === $currentCanonical) {
            continue;
        }

        $checked = adminSettingsValidateValue($field, $posted[$key], $context);
        if (!$checked['ok']) {
            $outcome['errors'][$key] = $checked['error'];
            continue;
        }

        $newCanonical[$key] = $checked['value'];

        if ($checked['value'] === $currentCanonical) {
            continue;
        }

        // ✋ "Are you sure?" ticks that the server checks itself (works with JavaScript off).
        //    A switch asks when it is turned on; the keeping times of codes made
        //    without an account (#232) and of accounts never confirmed (#237)
        //    ask when they are made shorter, because that empties records
        //    already made.
        $needsConfirm = ($field['kind'] === 'bool' && $checked['value'] === '1');
        if ($key === CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS || $key === CUERCODE_SETTING_UNCONFIRMED_ACCOUNT_KEEP_DAYS) {
            // 📌 No answer (null) means nothing is being emptied now, so any
            //    number that makes sense starts it: ask.
            $daysNow = codeKeepParseDays($currentCanonical);
            if ($state['exists'] !== true) {
                $daysNow = (int) $field['default'];
            }
            $needsConfirm = ($daysNow === null || (int) $checked['value'] < $daysNow);
        }
        // ⏳ #236: fewer months can end keys that people are using.
        $keysEnding = '';
        if ($key === CUERCODE_SETTING_API_KEY_UNUSED_MONTHS) {
            $monthsNow = apiKeySettingNumber($currentCanonical, CUERCODE_API_KEY_UNUSED_MONTHS_MIN, CUERCODE_API_KEY_UNUSED_MONTHS_MAX);
            if ($monthsNow === null) {
                // 🔢 Nothing sensible is stored, so the default is in use.
                $monthsNow = CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT;
            }
            $needsConfirm = ((int) $checked['value'] < $monthsNow);
            if ($needsConfirm) {
                $keysEnding = adminSettingsKeysEndingWords(apiKeyCountEndingAt((int) $checked['value']));
            }
            // 🕰️ Checked again when it is saved; asked here to say why.
            $monthsRefusal = apiKeyMonthsChangeRefusal();
            if ($monthsRefusal !== '') {
                $outcome['errors'][$key] = $monthsRefusal;
                continue;
            }
        }
        if ($field['confirmText'] !== '' && $needsConfirm) {
            if (!isset($confirmTicks[$key]) || $confirmTicks[$key] !== '1') {
                $outcome['errors'][$key] = $keysEnding . 'Tick the box to confirm: ' . $field['confirmText'];
                continue;
            }
        }

        $outcome['changes'][] = [
            'key'    => $key,
            'action' => 'update',
            'value'  => $checked['value'],
        ];
    }

    // 🔗 WP4c (#166): dynamic codes are switched on in a save of their own,
    //    after the connection settings have been saved AND tested.
    foreach (['dynamic_qr_enabled', CUERCODE_SETTING_WEB_LINKS] as $switchKey) {
        if ($sectionId === 'dynamic' && !isset($outcome['errors'][$switchKey])) {
            $switchProblem = adminSettingsDynamicSwitchSameSaveProblem($outcome['changes'], $switchKey);
            if ($switchProblem !== '') {
                $outcome['errors'][$switchKey] = $switchProblem;
            }
        }
    }

    // 🛡️ #183 Medium 3 (decision 0029): the link-safety key cannot be
    //    removed while dynamic codes stay on.
    if ($sectionId === 'dynamic' && !isset($outcome['errors']['link_safety_webrisk_api_key'])) {
        $safetyKeyProblem = adminSettingsLinkSafetyKeyRemovalProblem($outcome['changes'], $current);
        if ($safetyKeyProblem !== '') {
            $outcome['errors']['link_safety_webrisk_api_key'] = $safetyKeyProblem;
        }
    }

    // 🔑 Review M2 (#165): the saved Go2My.Link key is never sent to a
    //    website it was not entered for. Moving the API address to another
    //    website while a key is saved needs the key typed again (or removed)
    //    in the same save.
    if ($sectionId === 'dynamic' && !isset($outcome['errors']['go2mylink_api_key'])) {
        $keyProblem = adminSettingsGo2MyLinkKeyMustBeRetyped($outcome['changes'], $current);
        if ($keyProblem !== '') {
            $outcome['errors']['go2mylink_api_key'] = $keyProblem;
        }
    }

    // ⏱️ The two password-confirmation limits must make sense together,
    //    counting the saved value for a box that was not in the request.
    if ($sectionId === 'admin-security') {
        foreach (['admin_reauth_idle_minutes', 'admin_reauth_max_minutes'] as $limitKey) {
            if (!isset($newCanonical[$limitKey]) && isset($current[$limitKey]['value'])) {
                $newCanonical[$limitKey] = adminSettingsCanonicalCurrent($fields[$limitKey], (string) $current[$limitKey]['value']);
            }
        }
        $idleRaw = CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT;
        $maxRaw  = CUERCODE_ADMIN_REAUTH_MAX_DEFAULT;
        if (isset($newCanonical['admin_reauth_idle_minutes']) && ctype_digit($newCanonical['admin_reauth_idle_minutes'])) {
            $idleRaw = (int) $newCanonical['admin_reauth_idle_minutes'];
        }
        if (isset($newCanonical['admin_reauth_max_minutes']) && ctype_digit($newCanonical['admin_reauth_max_minutes'])) {
            $maxRaw = (int) $newCanonical['admin_reauth_max_minutes'];
        }
        if (!isset($outcome['errors']['admin_reauth_max_minutes']) && !isset($outcome['errors']['admin_reauth_idle_minutes']) && $maxRaw < $idleRaw) {
            $outcome['errors']['admin_reauth_max_minutes'] = 'This cannot be shorter than the "without a change" time above (' . $idleRaw . ' minutes).';
        }
    }

    // 🗓️ #232: the keeping times must make sense together, counting the saved
    //    value (or the default) for a box that was not in the request.
    if ($sectionId === 'code-keeping') {
        $keepNow = [];
        foreach ($fields as $keepKey => $keepField) {
            $keepNow[$keepKey] = (string) $keepField['default'];
            if (isset($newCanonical[$keepKey]) && $newCanonical[$keepKey] !== '') {
                $keepNow[$keepKey] = $newCanonical[$keepKey];
            } elseif (isset($current[$keepKey]['exists'], $current[$keepKey]['value']) && $current[$keepKey]['exists'] === true) {
                $keepNow[$keepKey] = adminSettingsCanonicalCurrent($keepField, (string) $current[$keepKey]['value']);
            }
        }
        $keepShortest = (int) $keepNow[CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS];
        $keepLongest  = (int) $keepNow[CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS];
        $keepAccount  = (int) $keepNow[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS];
        if ($outcome['errors'] === [] && $outcome['changes'] !== []) {
            if ($keepLongest < $keepShortest) {
                $outcome['errors'][CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS] = 'This cannot be shorter than the shortest time above (' . $keepShortest . ' days).';
            } elseif ($keepAccount === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
                if ($keepNow[CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED] !== '1') {
                    $outcome['errors'][CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS] = 'This cannot be -1 (until deleted) while the switch below does not allow it.';
                }
            } elseif ($keepAccount < $keepShortest || $keepAccount > $keepLongest) {
                $outcome['errors'][CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS] = 'This must be between the shortest and longest times below (' . $keepShortest . ' to ' . $keepLongest . ' days).';
            }
        }
    }

    // 💱 The main currency must be one of the offered currencies, counting
    //    the saved value for a box that was not in the request. Checked only
    //    when both are known (a request about something else in this section
    //    is not refused because of them).
    if ($sectionId === 'prices') {
        foreach (['billing_currencies', 'billing_default_currency'] as $currencyKey) {
            if (!isset($newCanonical[$currencyKey]) && isset($current[$currencyKey]['value']) && is_string($current[$currencyKey]['value'])) {
                $newCanonical[$currencyKey] = adminSettingsCanonicalCurrent($fields[$currencyKey], $current[$currencyKey]['value']);
            }
        }
        if (
            isset($newCanonical['billing_currencies'], $newCanonical['billing_default_currency'])
            && !isset($outcome['errors']['billing_currencies'])
            && !isset($outcome['errors']['billing_default_currency'])
            && $newCanonical['billing_default_currency'] !== ''
        ) {
            $offeredCheck = moneyParseCurrencyList($newCanonical['billing_currencies']);
            if ($offeredCheck['ok'] && !in_array($newCanonical['billing_default_currency'], $offeredCheck['codes'], true)) {
                $outcome['errors']['billing_default_currency'] = 'The main currency must be one of the currencies prices can be set in (' . implode(', ', $offeredCheck['codes']) . ').';
            }
        }
    }

    return $outcome;
}

/**
 * 🔑 Review M2 (#165): does this save move the Go2My.Link API address to
 *    another WEBSITE while the saved key would stay? Then the key must be
 *    typed again (or removed) in the same save, so a key is only ever sent
 *    to the website it was entered for - otherwise an admin session could
 *    point the address at its own server, press "Test connection" and read
 *    the key from the Authorization header. A new path on the same website
 *    is fine. PURE.
 *
 * @param array<int, array<string, mixed>>    $changes From adminSettingsProcessSection()
 * @param array<string, array<string, mixed>> $current The saved states
 * @return string '' when fine, otherwise the message for the key box
 */
function adminSettingsGo2MyLinkKeyMustBeRetyped(#[\SensitiveParameter] array $changes, array $current): string
{
    $newAddress = null;
    $keyChanged = false;
    foreach ($changes as $change) {
        if ($change['key'] === 'go2mylink_api_base_url' && $change['action'] === 'update') {
            $newAddress = (string) $change['value'];
        }
        if ($change['key'] === 'go2mylink_api_key' && in_array($change['action'], ['set', 'clear'], true)) {
            $keyChanged = true;
        }
    }

    $keySaved = (isset($current['go2mylink_api_key']['hasValue']) && $current['go2mylink_api_key']['hasValue'] === true);
    if ($newAddress === null || $keyChanged || !$keySaved) {
        return '';
    }

    // 📌 No saved row: the code's own production address applies.
    $oldAddress = CUERCODE_GO2MYLINK_DEFAULT_API_URL;
    if (isset($current['go2mylink_api_base_url']['value']) && is_string($current['go2mylink_api_base_url']['value']) && trim($current['go2mylink_api_base_url']['value']) !== '') {
        $oldAddress = $current['go2mylink_api_base_url']['value'];
    }

    $newHost = go2mylinkHostOf($newAddress);
    if ($newHost === go2mylinkHostOf($oldAddress)) {
        return '';
    }

    return 'The API address now points at a different website (' . $newHost . '). So that the saved key is never sent there, type the API key for that website here, or tick "Remove", in the same save.';
}

/**
 * 🤖 Decision 0048 (eighth-round review, Medium 7, #183): may dynamic codes
 *    be switched on as far as the human check goes? Only while it is ON (a
 *    provider with both keys saved and readable). Off, not set up, or keys
 *    that cannot be read: refused, because three reports from a script
 *    could otherwise suspend any code. (If it is switched off later,
 *    reports are still kept and emailed but never suspend anything:
 *    abuseReportCheckOutcome().) PURE given the settings.
 *
 *    Round-ten review, Low 2 (#186): a provider in use with its PUBLISHED
 *    test keys (they pass every token) is not a real check either, so it is
 *    refused too - except on a test copy (alpha, beta or rc; decision 0030: test codes
 *    there), where testing with test keys is expected. Wherever test keys
 *    are used, a pass made with them never counts towards an automatic
 *    suspension (abuseReportPassUsedTestKey()).
 *
 * @param array  $settings From humanCheckReadSettings()
 * @param string $testCopy 'alpha', 'beta', 'rc' (a test copy, siteCopyIsTest()) or '' (live, or not known)
 * @return string '' when fine, otherwise the message for the switch
 */
function adminSettingsHumanCheckSwitchProblem(#[\SensitiveParameter] array $settings, string $testCopy = ''): string
{
    $plan = humanCheckPlan($settings);
    if ($plan['state'] !== 'on') {
        return 'Dynamic codes need the human check (decision 0048): set up a provider and its keys under "Human check (bot protection)" on this page first, so that only reports from real people can suspend a code. Then switch dynamic codes on.';
    }

    if (siteCopyIsTest($testCopy)) {
        return '';
    }

    foreach ($plan['providers'] as $provider) {
        $facts = humanCheckProviderFacts($settings, $provider);
        if ($facts['isTestKey'] || $facts['siteKeyIsTest']) {
            return 'Dynamic codes need a real human check (decision 0048), but ' . $facts['name'] . ' is set up with its published test keys, which let every visitor (and every script) pass. Enter the real keys under "Human check (bot protection)" on this page first, then switch dynamic codes on.';
        }
    }

    return '';
}

/**
 * 🛡️ Eighth-round review, Medium 3 (#183; decision 0029 rules out dynamic
 *    codes with no automatic check): does this save remove the Google Web
 *    Risk key while dynamic codes stay switched on? Then it is refused, so
 *    one wrong tick cannot turn the check off with codes running. Switching
 *    dynamic codes off in the same save, or removing it while they are off,
 *    is fine. (A key that stops working later refuses new and changed
 *    destinations instead: fn_url_reputation.php.) PURE.
 *
 * @param array<int, array<string, mixed>>    $changes From adminSettingsProcessSection()
 * @param array<string, array<string, mixed>> $current The saved states
 * @return string '' when fine, otherwise the message for the key box
 */
function adminSettingsLinkSafetyKeyRemovalProblem(#[\SensitiveParameter] array $changes, array $current): string
{
    $removing    = false;
    $switchedOff = [];
    foreach ($changes as $change) {
        if ($change['key'] === 'link_safety_webrisk_api_key' && $change['action'] === 'clear') {
            $removing = true;
        }
        if ($change['action'] === 'update' && $change['value'] === '0') {
            $switchedOff[] = $change['key'];
        }
    }

    // 🔗 Both kinds of link need the check: dynamic codes and web-link codes.
    $stillOn = [];
    foreach (['dynamic_qr_enabled', CUERCODE_SETTING_WEB_LINKS] as $switchKey) {
        if (isset($current[$switchKey]['value']) && adminSettingsCanonicalCurrent(['kind' => 'bool'], (string) $current[$switchKey]['value']) === '1' && !in_array($switchKey, $switchedOff, true)) {
            $stillOn[] = $switchKey;
        }
    }
    if (!$removing || $stillOn === []) {
        return '';
    }
    if (!in_array('dynamic_qr_enabled', $stillOn, true)) {
        return 'Short links for web-link codes are switched on, and they may not be made without the link-safety check (decision 0029). Switch them off in the same save (or first), then remove the key. To change the key, type the new one instead.';
    }

    return 'Dynamic codes are switched on, and they may not run without the link-safety check (decision 0029). Switch dynamic codes off in the same save (or first), then remove the key. To change the key, type the new one instead.';
}

/**
 * 🔎 Is dynamic_qr_enabled (or the other switch asked for) on in the database right now (read fresh, never
 *    from the request cache, so a change earlier in the same transaction is
 *    seen)? A value that cannot be read counts as on: the safe answer for
 *    the one caller, which then refuses to remove the link-safety key.
 *
 * @param string $switchKey dynamic_qr_enabled or web_links_enabled
 * @return bool
 */
function adminSettingsDynamicSwitchedOnNow(string $switchKey = 'dynamic_qr_enabled'): bool
{
    if (!function_exists('dbQuery')) {
        return true;
    }

    // 🧪 #210 P3: THIS copy's switch (a test copy's own value, never live's).
    $read = null;
    if (function_exists('configReadRows')) {
        $read = configReadRows([$switchKey]);
    }
    if ($read === null) {
        return true;
    }

    $row = $read['rows'][$switchKey]['effective'];
    if (!is_array($row)) {
        return false;
    }

    return adminSettingsCanonicalCurrent(['kind' => 'bool'], (string) $row['settingValue']) === '1';
}

/**
 * 🔗 WP4c (#166): does this save switch dynamic codes ON while also changing
 *    a setting the connection test vouches for? Then it is refused: the
 *    test passed for the OLD settings. PURE.
 *
 * @param array<int, array<string, mixed>> $changes   From adminSettingsProcessSection()
 * @param string                           $switchKey dynamic_qr_enabled or web_links_enabled
 * @return string '' when fine, otherwise the message for the switch
 */
function adminSettingsDynamicSwitchSameSaveProblem(#[\SensitiveParameter] array $changes, string $switchKey = 'dynamic_qr_enabled'): string
{
    $switchingOn = false;
    $watchedChanged = false;
    foreach ($changes as $change) {
        if ($change['key'] === $switchKey && $change['action'] === 'update' && $change['value'] === '1') {
            $switchingOn = true;
        }
        if (in_array($change['key'], CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS, true)) {
            $watchedChanged = true;
        }
    }

    if ($switchingOn && $watchedChanged && $switchKey === CUERCODE_SETTING_WEB_LINKS) {
        return 'Save the Go2My.Link settings first, press "Test connection", and switch short links on in a separate save once it has passed.';
    }
    if ($switchingOn && $watchedChanged) {
        return 'Save the Go2My.Link settings first, press "Test connection", and switch dynamic codes on in a separate save once it has passed.';
    }

    return '';
}

/**
 * 🔗 WP4c (#166): may dynamic codes be switched on now? PURE: decided from
 *    the latest connection test's result and what changed after it.
 *
 * @param array|null $lastTest       ['outcome' => 'success'|'failed', 'ageMinutes' => int], or null when never run
 * @param int        $changedSince   Watched settings changed after that test
 * @param int        $maxAgeMinutes  How recent the test must be
 * @return string '' when allowed, otherwise the reason, in plain words
 */
function adminSettingsDynamicSwitchDecision(?array $lastTest, int $changedSince, int $maxAgeMinutes = CUERCODE_ADMIN_DYNAMIC_SWITCH_TEST_MINUTES): string
{
    if ($lastTest === null) {
        return 'Dynamic codes can only be switched on after "Test connection" has passed. Press it first.';
    }

    if (!isset($lastTest['outcome']) || $lastTest['outcome'] !== 'success') {
        return 'The last "Test connection" did not pass, so dynamic codes stay off. Fix the Go2My.Link settings and test again.';
    }

    if (!isset($lastTest['ageMinutes']) || !is_int($lastTest['ageMinutes']) || $lastTest['ageMinutes'] < 0 || $lastTest['ageMinutes'] > $maxAgeMinutes) {
        return 'The last passing "Test connection" is more than ' . $maxAgeMinutes . ' minutes old. Press it again, then switch dynamic codes on.';
    }

    if ($changedSince > 0) {
        return 'The Go2My.Link settings or the website address changed after the last "Test connection". Press it again, then switch dynamic codes on.';
    }

    return '';
}

/**
 * 🧱 #212 round 23 L1: may dynamic codes be switched on, as far as the
 *    database upgrades go? Only when the upgrade status could be read and
 *    no upgrade (or table it makes) is waiting. PURE.
 *
 * @param array<string, mixed> $overview adminUpgradeOverview()'s answer (ok, pending, missingTables)
 * @return string '' when allowed, otherwise the reason
 */
function adminSettingsDynamicUpgradeProblem(array $overview): string
{
    if (!isset($overview['ok']) || $overview['ok'] !== true) {
        return 'The database upgrade status could not be read, so dynamic codes stay off. Open /admin/upgrades/ and try again.';
    }

    $waiting = 0;
    foreach (['pending', 'missingTables'] as $part) {
        if (isset($overview[$part]) && is_array($overview[$part])) {
            $waiting += count($overview[$part]);
        }
    }
    if ($waiting > 0) {
        return 'Dynamic codes stay off while ' . $waiting . ' database upgrade(s) are waiting: apply them on /admin/upgrades/ first, then switch dynamic codes on.';
    }

    return '';
}

/**
 * 🔗 WP4c (#166): the switch-on check, read from the admin change log: the
 *    latest finished Go2My.Link connection test (by any admin; refused and
 *    "started" rows do not count) must have passed in the last hour, no
 *    watched setting may have been changed after it, and the watched
 *    settings must still match the fingerprint the test kept when it started
 *    (round-seven review, Low 3: a save while the test ran). Called by
 *    adminSaveSetting() inside its transaction, so a change saved earlier in
 *    the same section save is seen.
 *
 * @return string '' when allowed, otherwise the reason
 */
function adminSettingsDynamicSwitchOnProblem(): string
{
    if (!function_exists('dbQuery')) {
        return 'The admin change log could not be read, so dynamic codes stay off.';
    }

    // 🧱 #212 round 23 L1: never switched on while a database upgrade waits
    //    (the dynamic-code steps rely on every upgrade's tables and columns).
    $overview = ['ok' => false, 'pending' => [], 'missingTables' => []];
    if (function_exists('adminUpgradeOverview')) {
        $overview = adminUpgradeOverview();
    }
    $upgradeProblem = adminSettingsDynamicUpgradeProblem($overview);
    if ($upgradeProblem !== '') {
        return $upgradeProblem;
    }

    try {
        // 🧪 #210 P3: only THIS copy's own tests count ("alpha:..." on alpha).
        $testStmt = dbQuery(
            "SELECT `auditID`, `outcome`, `changesJSON`, TIMESTAMPDIFF(MINUTE, `createdAt`, NOW()) AS `ageMinutes` FROM `tblAdminAuditLog` "
            . "WHERE `action` = 'setting.test_go2mylink' AND `entityKey` = ? AND `outcome` IN ('success', 'failed') ORDER BY `auditID` DESC LIMIT 1",
            's',
            [siteCopyAuditKey('go2mylink_connection')]
        );
        $testRow = $testStmt->get_result()->fetch_assoc();
        $testStmt->close();

        $lastTest = null;
        $changed  = 0;
        if (is_array($testRow)) {
            $lastTest = ['outcome' => (string) $testRow['outcome'], 'ageMinutes' => (int) $testRow['ageMinutes']];

            // 🧬 Round-seven review, Low 3 (#182): the settings must still be
            //    the ones the test read when it STARTED. A setting saved while
            //    the test was running is written before the result row, so the
            //    "changed after" count below cannot see it; the fingerprint
            //    can. No fingerprint (a row from before this check, or the
            //    settings could not be read) counts as changed.
            $tested = null;
            $testedChanges = json_decode((string) $testRow['changesJSON'], true);
            if (is_array($testedChanges) && isset($testedChanges['testedSettings']['new']) && is_string($testedChanges['testedSettings']['new'])) {
                $tested = $testedChanges['testedSettings']['new'];
            }
            $currentFingerprint = adminSettingsDynamicWatchedFingerprint();
            if ($tested === null || $tested === '' || $currentFingerprint === '' || !hash_equals($tested, $currentFingerprint)) {
                $changed++;
            }

            // 🧪 #210 P3: this copy's own changes ("alpha:<key>" on alpha).
            $watched = [];
            foreach (CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS as $watchedKey) {
                $watched[] = siteCopyAuditKey($watchedKey);
            }
            $placeholders = implode(', ', array_fill(0, count($watched), '?'));
            $changeStmt   = dbQuery(
                "SELECT COUNT(*) AS `changed` FROM `tblAdminAuditLog` WHERE `auditID` > ? AND `entityType` = 'setting' "
                . "AND `outcome` = 'success' AND `action` IN ('setting.update', 'setting.secret_set', 'setting.secret_replace', 'setting.secret_clear') "
                . 'AND `entityKey` IN (' . $placeholders . ')',
                'i' . str_repeat('s', count($watched)),
                array_merge([(int) $testRow['auditID']], $watched)
            );
            $changeRow = $changeStmt->get_result()->fetch_assoc();
            $changeStmt->close();
            $changed += (int) $changeRow['changed'];
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The dynamic-code switch check could not read the admin change log', get_class($e));
        }
        return 'The admin change log could not be read, so dynamic codes stay off. Please try again.';
    }

    $decision = adminSettingsDynamicSwitchDecision($lastTest, $changed);
    if ($decision !== '') {
        return $decision;
    }

    // 🛡️ Decision 0029 rules out dynamic codes with no automatic check: a
    //    provider in the list must have a key that can be read (#168).
    if (!urlReputationHasUsableProvider(urlReputationReadSettings())) {
        return 'Dynamic codes need the link-safety check (decision 0029): enter the Google Web Risk API key under "Link-safety check" on this page and save it first, then switch dynamic codes on.';
    }

    // 🤖 Decision 0048 (#183 Medium 7): reports suspend a code automatically
    //    only when people passed the human check, so it must be on first.
    //    #186 Low 2: published test keys count as no check, except on a
    //    test copy (#210 P1: siteCopyCurrent(), the copy's own folder or marker).
    $testCopy = '';
    if (siteCopyIsTest(siteCopyCurrent())) {
        $testCopy = siteCopyCurrent();
    }
    $humanCheckProblem = adminSettingsHumanCheckSwitchProblem(humanCheckReadSettings(), $testCopy);
    if ($humanCheckProblem !== '') {
        return $humanCheckProblem;
    }

    // 🔐 Decision 0132: no link of either kind goes live while our copy of its
    //    destination would be stored readable.
    if (linkAddressMode() !== 'sealed') {
        return 'Dynamic codes need Code encryption (decision 0132: our copy of each destination address is stored encrypted). Switch it on under "QR code generator" on this page first (see Code encryption in the admin menu), then switch dynamic codes on.';
    }

    return '';
}

/**
 * 🔗 May short links for web-link codes be switched on now? The conditions are
 *    those of dynamic codes: the same service, the same safety check.
 *
 * @return string '' when allowed, otherwise the reason
 */
function adminSettingsWebLinksSwitchOnProblem(): string
{
    return str_replace(
        ['Dynamic codes need', 'switch dynamic codes on', 'dynamic codes stay off'],
        ['Short links for web-link codes need', 'switch them on', 'short links stay off'],
        adminSettingsDynamicSwitchOnProblem()
    );
}

// ==============================================================================
// 🧠 PURE: the VAT note and the test-email limit
// ==============================================================================

/**
 * 📨 May another test email be sent? At most CUERCODE_ADMIN_TEST_EMAIL_MAX in
 *    CUERCODE_ADMIN_TEST_EMAIL_WINDOW_SECONDS. PURE.
 *
 * @param array<int, int> $times Unix times of earlier test emails in this session
 * @param int             $now   Now (Unix time)
 * @param int             $max   Most allowed in the window
 * @param int             $window Window length in seconds
 * @return array{allowed: bool, times: array<int, int>, waitSeconds: int} times = the ones still inside the window
 */
function adminSettingsTestEmailWindow(array $times, int $now, int $max = CUERCODE_ADMIN_TEST_EMAIL_MAX, int $window = CUERCODE_ADMIN_TEST_EMAIL_WINDOW_SECONDS): array
{
    $recent = [];
    foreach ($times as $time) {
        if (is_int($time) && $time <= $now && ($now - $time) < $window) {
            $recent[] = $time;
        }
    }
    sort($recent);

    if (count($recent) < $max) {
        return ['allowed' => true, 'times' => $recent, 'waitSeconds' => 0];
    }

    // The oldest one inside the window ends first; a place frees up then.
    $freesAt = $recent[count($recent) - $max] + $window;

    return ['allowed' => false, 'times' => $recent, 'waitSeconds' => max(1, $freesAt - $now)];
}

// ==============================================================================
// 🗄️ DATABASE: reading the rows
// ==============================================================================

/**
 * 🧱 Turn a tblSettings row into the state the page and the validators use.
 *    PURE. A sensitive row's value (the ciphertext) is DROPPED here: only
 *    "has a value" survives, so a secret can never reach the page by accident.
 *
 * @param array<string, mixed> $row A row with settingKey, settingType, isSensitive, isEditable, settingValue, updatedAt
 * @return array<string, mixed>
 */
function adminSettingsStateFromRow(#[\SensitiveParameter] array $row): array
{
    $isSensitive = ((int) $row['isSensitive'] === 1);

    $rawValue = null;
    if (isset($row['settingValue'])) {
        $rawValue = (string) $row['settingValue'];
    }

    $hasValue = ($rawValue !== null && trim($rawValue) !== '');

    $value = null;
    if (!$isSensitive) {
        $value = $rawValue;
    }

    $updatedAt = null;
    if (isset($row['updatedAt'])) {
        $updatedAt = (string) $row['updatedAt'];
    }

    // 🔖 A change marker for the lost-update check (plan §7.5): a short hash
    //    of the stored value (for a secret, of its ciphertext, which is new on
    //    every save) and the last-changed time. The value itself is dropped
    //    below; only this hash is kept, and it cannot be turned back into it.
    $marker = substr(hash('sha256', (string) $rawValue . "\x1f" . (string) $updatedAt), 0, 24);

    return [
        'exists'      => true,
        'marker'      => $marker,
        'type'        => (string) $row['settingType'],
        'isSensitive' => $isSensitive,
        'isEditable'  => ((int) $row['isEditable'] === 1),
        'hasValue'    => $hasValue,
        'value'       => $value,
        'updatedAt'   => $updatedAt,
    ];
}

/**
 * 🧾 The fingerprint of what one section's form showed (plan §7.5, lost-update
 *    protection). PURE. Every section form carries this in a hidden box; the
 *    save recomputes it from the database INSIDE its transaction (with the
 *    rows locked) and refuses when it differs, so a form opened earlier can
 *    never silently undo a newer change.
 *
 * What goes in: the section's name, then for each registry entry in the
 * section its key and either "set" / "not set" (a secret - never its value)
 * or its saved value, plus its change marker (a hash of the stored value and
 * its last-changed time; see adminSettingsStateFromRow()). The marker is why
 * a change within the same second, or a secret replaced by another secret,
 * still shows up. A row that does not exist yet counts as "missing", so the
 * first save of a row that the screen creates changes the fingerprint too.
 *
 * A plain hash is enough: the admin is already signed in and re-confirmed;
 * this guards against honest overlap, not against an attacker.
 *
 * @param string                               $sectionId Section id
 * @param array<string, array<string, mixed>>  $states    key => state from adminSettingsLoadRows()
 * @return string 64 hexadecimal characters
 */
function adminSettingsSectionFingerprint(string $sectionId, array $states): string
{
    $parts = [];

    foreach (adminSettingsFieldsForSection($sectionId) as $key => $field) {
        $state = ['exists' => false, 'hasValue' => false, 'value' => null, 'marker' => ''];
        if (isset($states[$key]) && is_array($states[$key])) {
            $state = array_merge($state, $states[$key]);
        }

        if ($state['exists'] !== true) {
            $parts[$key] = 'missing';
            continue;
        }

        if (adminSettingsFieldIsSecret($field)) {
            $shown = 'not-set';
            if ($state['hasValue']) {
                $shown = 'set';
            }
        } else {
            $shown = adminSettingsCanonicalCurrent($field, $state['value']);
        }

        $parts[$key] = [$shown, (string) $state['marker']];
    }

    $encoded = json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        $encoded = '';
    }

    return hash('sha256', 'cuercode-settings-form-v1' . "\n" . $sectionId . "\n" . $encoded);
}

/**
 * 💬 What the admin is told when a form turned out to be out of date. Plain
 *    English, and it says nothing was saved. PURE.
 *
 * @return string
 */
function adminSettingsStaleMessage(): string
{
    return 'Someone changed these settings while you were editing. Nothing was saved. Reload the page and try again.';
}

/**
 * 📥 Read the rows for some setting keys in one query. A secret's value is
 *    not kept (see adminSettingsStateFromRow()).
 *
 * @param array<int, string> $keys      Setting keys
 * @param bool               $forUpdate True inside a transaction to LOCK the rows until it ends
 *                                      (a second save of the same rows waits, then sees the first
 *                                      one's result - used by the lost-update check and the
 *                                      "set or replaced" decision)
 * @return array<string, array<string, mixed>>|null key => state ('exists' false when missing); null when the database could not be read
 */
function adminSettingsLoadRows(array $keys, bool $forUpdate = false): ?array
{
    $states = [];
    foreach ($keys as $key) {
        $states[$key] = ['exists' => false, 'hasValue' => false, 'value' => null, 'updatedAt' => null, 'isSensitive' => false, 'isEditable' => true, 'type' => 'string', 'marker' => ''];
    }

    if ($keys === []) {
        return $states;
    }

    // 🧪 #210 P3: read through the per-copy layer (fn_config.php). On live it
    //    is the one SELECT ... FOR UPDATE this function always ran; on a test
    //    copy the copy's own rows are locked instead (live's are never locked
    //    or written from a test copy).
    $lock = '';
    if ($forUpdate) {
        $lock = 'FOR UPDATE';
    }
    $read = null;
    if (function_exists('configReadRows')) {
        $read = configReadRows(array_values($keys), $lock);
    }
    if ($read === null) {
        if (function_exists('logError')) {
            logError('error', 'Admin settings could not be read', '');
        }
        return null;
    }

    $copy   = siteCopyValuesCopy();
    $isTest = siteCopyIsTest($copy);

    foreach ($read['rows'] as $key => $found) {
        // 🔒 #210 round 25 M2: for a 'stricter' setting the box shows what the
        //    test site saved; its line says which value applies.
        $shown = $found['effective'];
        if (isset($found['own']) && is_array($found['own'])) {
            $shown = $found['own'];
        }
        if (is_array($shown)) {
            $states[$key] = adminSettingsStateFromRow(array_merge(['settingKey' => $key, 'isEditable' => 1, 'updatedAt' => null], $shown));
        }

        if (!$isTest) {
            continue;
        }

        // 🧪 What a test copy's screen also needs: where the value comes from
        //    and live's value beside it (a secret: only "set" or not).
        $liveState = ['exists' => false, 'hasValue' => false, 'value' => null, 'isSensitive' => false];
        if (is_array($found['live'])) {
            $liveState = adminSettingsStateFromRow(array_merge(['settingKey' => $key, 'updatedAt' => null], $found['live']));
        }
        $states[$key]['siteCopy'] = [
            'copy'      => $copy,
            'group'     => $found['group'],
            'source'    => $found['source'],
            'copyState' => $read['copyState'],
            'live'      => $liveState,
            // 🔒 Round 25 M2: whether the test site has a value of its own
            //    (for a 'stricter' setting it may not be the one that applies).
            'hasOwn'    => ($found['source'] === 'copy' || (isset($found['own']) && is_array($found['own']))),
        ];
        // 🔖 Where the value comes from is part of what the form showed.
        $states[$key]['marker'] = substr(hash('sha256', (string) $states[$key]['marker'] . "\x1f" . $found['source']), 0, 24);
        // 🤝 A shared setting can only be changed on live (decision 0083).
        $states[$key]['readOnlyHere'] = ($found['group'] === 'shared');
        unset($found);
    }

    return $states;
}

/**
 * 📋 The plan keys a free trial may give: paid ordinary plans on sale that
 *    can stay on the pricing page with their own button (recheck finding 2 of
 *    the 7n Phase 2 review - the rule is adminPlansTrialPlanChoices(), shared
 *    with the plan form's protection rules). Used both to list the choices
 *    and to check a save.
 *
 * Every column is read (`SELECT *`), so this works before upgrade 0004 adds
 * the sale-date, button and cap columns as well as after.
 *
 * @return array<int, string>|null null when they could not be read
 */
function adminSettingsTrialPlanKeys(): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    // 📦 The shared rule lives with the other plan rules (loads functions only).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin_plans.php';

    try {
        $stmt = dbQuery(
            'SELECT * FROM `tblSubscriptionPlans` WHERE `isActive` = 1 ORDER BY `sortOrder`, `planKey`',
            '',
            []
        );
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        $keys = adminPlansTrialPlanChoices($rows);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin settings could not read the plan list', get_class($e));
        }
        return null;
    }

    return $keys;
}

// ==============================================================================
// 💾 DATABASE: saving (plan §6.6)
// ==============================================================================

/**
 * 🧹 Empty a runtime cache setting (graph_token_cache, sso_<provider>_
 *    discovery_cache / _jwks_cache). Only names ending in "_cache" are
 *    accepted. A missing row is fine (nothing to clear).
 *
 * @param string $key Cache setting key
 * @return bool True when cleared (or nothing to clear)
 */
function adminSettingsClearCache(string $key): bool
{
    if (!str_ends_with($key, '_cache') || !function_exists('dbQuery')) {
        return false;
    }

    // 🧪 #210 P3: a test copy forgets ITS OWN saved token (a "_cache"
    //    setting is always its own, never live's).
    if (siteCopyIsTest(siteCopyValuesCopy())) {
        return siteCopySettingRemove($key);
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblSettings` SET `settingValue` = '', `encryptionSalt` = NULL WHERE `settingKey` = ?",
            's',
            [$key]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin settings could not clear a cache', 'key: ' . $key . ' | ' . get_class($e));
        }
        return false;
    }

    if (function_exists('clearConfigCache')) {
        clearConfigCache($key);
    }

    return true;
}

/**
 * ⏳ How many API keys a shorter time would end now, in words (#236). PURE.
 *
 * @param int|null $keysEnding apiKeyCountEndingAt()
 * @return string Ends in a space
 */
function adminSettingsKeysEndingWords(?int $keysEnding): string
{
    if ($keysEnding === null) {
        return 'How many keys this would end now could not be counted. ';
    }
    if ($keysEnding === 0) {
        return 'No key would end now, but keys will end sooner. ';
    }
    if ($keysEnding === 1) {
        return '1 working key would end now. ';
    }

    return number_format($keysEnding) . ' working keys would end now. ';
}

/**
 * 🔁 Run a registry entry's "afterSave" action (plan §6.6 step 5).
 *
 *   graph_token_cache     → forget the saved Microsoft access token;
 *   sso_discovery:<name>  → forget that provider's discovery and key caches;
 *   legacy_price_mirror   → the main currency changed: copy every plan's
 *                           prices in it into the columns the pricing page
 *                           reads (fn_admin_plans.php, task 7n Phase 2);
 *   api_key_end_dates     → store every working API key's new end date (#236).
 *
 * 🔒 Independent review (Codex C4 finding 1, 2026-11-25): this now runs
 *    INSIDE the save's transaction, before the commit, and says whether it
 *    worked. Before, it ran after the commit and a failure was ignored, so a
 *    new Microsoft secret could be "saved" while the old access token stayed
 *    in use. A save whose cache cannot be cleared is now refused, with
 *    nothing changed.
 *
 * @param string               $name  The entry's afterSave text
 * @param array<string, mixed> $admin The admin saving (needed by legacy_price_mirror, which writes audit rows)
 * @return bool True when every cache it names was cleared (or had nothing in it), or the copy worked
 */
function adminSettingsRunAfterSave(string $name, array $admin = []): bool
{
    // 🪞 Task 7n Phase 2: the main currency changed, so copy every plan's
    //    monthly and yearly prices in the NEW main currency into the older
    //    columns the pricing page reads while charging is off. Runs inside the
    //    save's transaction (like the cache clearing), reads the new value
    //    from the database (this transaction sees its own change), and writes
    //    its own audit rows for the admin who saved. Any failure refuses the
    //    whole save.
    if ($name === 'legacy_price_mirror') {
        // 🧪 #210 P3: the copy writes the shared PLAN rows, which a test site
        //    never changes (decision 0073); its own main currency is kept for
        //    it alone, and its pricing page reads the price list (with its
        //    own amounts, fn_site_copy_plans.php), not these older columns.
        if (siteCopyIsTest(siteCopyValuesCopy())) {
            return true;
        }
        if (!isset($admin['userID'], $admin['email'])) {
            return false;
        }
        $currencyRows = adminSettingsLoadRows(['billing_default_currency']);
        if ($currencyRows === null || !is_string($currencyRows['billing_default_currency']['value'])) {
            return false;
        }
        $mainCurrency = strtoupper(trim($currencyRows['billing_default_currency']['value']));
        if (!moneyCurrencyCanBeOffered($mainCurrency)) {
            return false;
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin_plans.php';
        try {
            adminMirrorAllLegacyPlanPrices($admin, $mainCurrency);
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'Admin settings: the pricing page prices could not be copied after the main currency changed', get_class($e));
            }
            return false;
        }
        return true;
    }

    if ($name === 'api_key_end_dates') {
        try {
            return apiKeyRestateEnds();
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'Admin settings: the end dates of API keys could not be stored', get_class($e));
            }
            return false;
        }
    }

    if ($name === 'graph_token_cache') {
        return adminSettingsClearCache('graph_token_cache');
    }

    if (str_starts_with($name, 'sso_discovery:')) {
        $provider = substr($name, strlen('sso_discovery:'));
        if (preg_match('/^[a-z0-9]{1,30}$/', $provider) !== 1) {
            return false;
        }
        $discoveryCleared = adminSettingsClearCache('sso_' . $provider . '_discovery_cache');
        $keysCleared      = adminSettingsClearCache('sso_' . $provider . '_jwks_cache');
        return $discoveryCleared && $keysCleared;
    }

    // An unknown action name is a registry mistake: refuse rather than guess.
    return false;
}

/**
 * 💾 Save ONE registry setting, with its audit row (plan §6.6).
 *
 * Refuses when: the audit table is missing; the key is locked; the key is not
 * in the registry; the stored row is marked not editable or its "secret" flag
 * does not match the registry (a secret must never be stored as plain text);
 * the value fails validation. Otherwise setConfig() and the audit row are
 * written in ONE transaction (unless the caller already opened one), and a
 * failure of either rolls both back.
 *
 * The value of a secret is never put in the result, the audit row or any log.
 *
 * @param array<string, mixed> $spec     At least ['key' => ...]; everything else comes from the registry
 * @param mixed                $newValue The new value as text ('' on a secret means "remove it")
 * @param array<string, mixed> $admin    From requireGlobalAdminPage()
 * @param string|null          $reason   Optional reason for the audit row
 * @param bool                 $ownTransaction False when the caller has already started a transaction (and will commit it and run afterSave)
 * @return array{ok: bool, outcome: string, message: string, afterSave: string, auditAction: string} outcome: saved | unchanged | refused | failed
 */
function adminSaveSetting(array $spec, #[\SensitiveParameter] mixed $newValue, array $admin, ?string $reason = null, bool $ownTransaction = true): array
{
    // 🔓 Set to true while THIS call has a transaction open and has not ended it.
    $transactionOpen = false;

    // 🚪 Every early exit goes through here, so an open transaction (and the
    //    row lock it holds) is always ended.
    $leave = function (array $result) use (&$transactionOpen): array {
        if ($transactionOpen) {
            adminRollbackQuietly(getDB());
            $transactionOpen = false;
        }
        return $result;
    };

    $refuse = function (string $message) use ($leave): array {
        return $leave(['ok' => false, 'outcome' => 'refused', 'message' => $message, 'afterSave' => '', 'auditAction' => '']);
    };

    $key = '';
    if (isset($spec['key']) && is_string($spec['key'])) {
        $key = $spec['key'];
    }

    // 🏷️ 0. #210 P1: a copy that cannot tell which copy it is saves nothing.
    //       #210 P3: a test copy saves its OWN value (never live's), but not
    //       a setting every copy shares, nor while its own settings cannot be
    //       read (siteCopySettingSaveRefusal()).
    $copyRefusal = siteCopySettingSaveRefusal($key);
    if ($copyRefusal !== '') {
        return $refuse($copyRefusal);
    }

    // 🔒 1. Locked keys: never, whatever the request says.
    if ($key === '' || adminSettingsKeyIsLocked($key)) {
        return $refuse('That setting is locked and cannot be changed here.');
    }

    // 📋 2. Only registry keys. Everything else about the setting comes from
    //       the registry, never from the $spec the caller passed.
    $registry = adminSettingsRegistry();
    if (!isset($registry[$key])) {
        return $refuse('That setting cannot be changed from this screen.');
    }
    $field = $registry[$key];
    $isSecret = adminSettingsFieldIsSecret($field);

    // 🔐 2b. #225: turning encryption on is checked here, before this call
    //        opens its transaction (it reads the key and stored records).
    //        Live's key is recorded here too, so that every test copy is
    //        compared with it before anything is encrypted.
    $contentSwitchProblem = '';
    if ($key === CUERCODE_SETTING_CONTENT_ENCRYPT && filter_var($newValue, FILTER_VALIDATE_BOOLEAN)) {
        $contentSwitchProblem = contentStoreSwitchOnProblem(null, true);
    }

    // 🧾 3. No change without its audit row: the audit table must exist.
    if (!function_exists('adminTableExists') || !adminTableExists('tblAdminAuditLog')) {
        return $refuse('Database upgrades are waiting, so nothing can be saved yet.');
    }

    // 🔐 4. When this call owns the transaction, open it BEFORE reading the
    //       row, and read the row with a lock (FOR UPDATE). Two saves of the
    //       same setting then queue up, so "set" or "replaced" (and the audit
    //       row that says which) is decided from the row as it really is.
    if ($ownTransaction) {
        try {
            getDB()->begin_transaction();
            $transactionOpen = true;
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'Admin setting could not start a save', 'key: ' . $key . ' | ' . get_class($e));
            }
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not saved. Nothing was changed. Please try again.', 'afterSave' => '', 'auditAction' => ''];
        }
    }

    // 📥 5. The stored row (locked).
    $rows = adminSettingsLoadRows([$key], true);
    if ($rows === null) {
        return $leave(['ok' => false, 'outcome' => 'failed', 'message' => 'The setting could not be read, so nothing was saved.', 'afterSave' => '', 'auditAction' => '']);
    }
    $state = $rows[$key];

    if ($state['exists']) {
        if (!$state['isEditable']) {
            return $refuse('That setting is marked as not editable.');
        }
        if ($state['isSensitive'] !== $isSecret) {
            // A secret must never be saved as plain text (setConfig() trusts the row's own flag).
            return $refuse('That setting is not stored the way this screen expects, so it was not changed.');
        }
    }

    // ✅ 6. Validate again, whatever the page did.
    $text = '';
    if (is_string($newValue)) {
        $text = $newValue;
    } elseif (is_bool($newValue) || is_int($newValue) || is_float($newValue)) {
        $text = (string) ((int) $newValue);
        if (is_float($newValue)) {
            $text = (string) $newValue;
        }
    } else {
        return $refuse('That value was not understood.');
    }

    $planKeys = [];
    if ($field['kind'] === 'plan_key') {
        $loadedPlanKeys = adminSettingsTrialPlanKeys();
        if ($loadedPlanKeys !== null) {
            $planKeys = $loadedPlanKeys;
        }
    }
    $checked = adminSettingsValidateValue($field, $text, ['planKeys' => $planKeys]);
    $text = '';
    if (!$checked['ok']) {
        return $refuse($checked['error']);
    }
    $value = $checked['value'];

    // 💳 6b. #210 P3 (decision 0083): a test copy always uses practice money.
    if (!$isSecret) {
        $forcedRefusal = siteCopySettingSaveRefusal($key, $value);
        if ($forcedRefusal !== '') {
            return $refuse($forcedRefusal);
        }
    }

    // ➖ 7. Nothing to do?
    $oldCanonical = '';
    if (!$isSecret) {
        $oldCanonical = adminSettingsCanonicalCurrent($field, $state['value']);
        // 📌 #232: as adminSettingsProcessSection(), so the audit entry says on -> off.
        if ($field['kind'] === 'bool' && $state['exists'] !== true && $field['default'] === '1') {
            $oldCanonical = '1';
        }
        if ($state['exists'] && $oldCanonical === $value) {
            return $leave(['ok' => true, 'outcome' => 'unchanged', 'message' => '', 'afterSave' => '', 'auditAction' => '']);
        }
    } elseif ($value === '' && !$state['hasValue']) {
        return $leave(['ok' => true, 'outcome' => 'unchanged', 'message' => '', 'afterSave' => '', 'auditAction' => '']);
    }

    // 🔗 7b. WP4c (#166): dynamic codes are switched ON only after a passing
    //      connection test (whatever page or tool asks; off is always fine).
    if ($key === 'dynamic_qr_enabled' && $value === '1') {
        $switchProblem = adminSettingsDynamicSwitchOnProblem();
        if ($switchProblem !== '') {
            return $refuse($switchProblem);
        }
    }
    // 🔗 #27: so are short links for web-link codes.
    if ($key === CUERCODE_SETTING_WEB_LINKS && $value === '1') {
        $webLinksProblem = adminSettingsWebLinksSwitchOnProblem();
        if ($webLinksProblem !== '') {
            return $refuse($webLinksProblem);
        }
    }

    // 🔐 #238: required only by an admin who has it, so nobody is locked out.
    if ($key === CUERCODE_SETTING_ADMIN_SECOND_STEP && $value === '1') {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin_second_step.php';
        $stepSwitchProblem = adminSecondStepSwitchOnProblem((int) $admin['userID']);
        if ($stepSwitchProblem !== '') {
            return $refuse($stepSwitchProblem);
        }
    }

    // 🔐 #225: encryption is turned on only from a copy that can do it.
    if ($contentSwitchProblem !== '' && $value === '1') {
        return $refuse($contentSwitchProblem);
    }

    // 🛡️ 7c. Eighth-round review, Medium 3 (#183; decision 0029): the
    //      link-safety key is never removed while dynamic codes are on
    //      (whatever page or tool asks). Read fresh inside this transaction,
    //      so a section save that switches them off first is seen.
    if ($key === 'link_safety_webrisk_api_key' && $value === '' && adminSettingsDynamicSwitchedOnNow()) {
        return $refuse(adminSettingsLinkSafetyKeyRemovalProblem([['key' => $key, 'action' => 'clear', 'value' => '']], ['dynamic_qr_enabled' => ['value' => '1']]));
    }
    if ($key === 'link_safety_webrisk_api_key' && $value === '' && adminSettingsDynamicSwitchedOnNow(CUERCODE_SETTING_WEB_LINKS)) {
        return $refuse(adminSettingsLinkSafetyKeyRemovalProblem([['key' => $key, 'action' => 'clear', 'value' => '']], [CUERCODE_SETTING_WEB_LINKS => ['value' => '1']]));
    }

    // 🧾 8. The audit entry (what changed, with secrets reduced to a marker).
    $auditAction = 'setting.update';
    $changes = [];
    if ($isSecret) {
        // Stand-in words only: the real values never go near the audit code.
        $beforeMarker = '';
        if ($state['hasValue']) {
            $beforeMarker = 'was-set';
        }
        $afterMarker = '';
        if ($value !== '') {
            $afterMarker = 'is-set';
            if ($state['hasValue']) {
                $afterMarker = 'is-replaced';
            }
        }
        $changes = adminAuditChanges([$key => $beforeMarker], [$key => $afterMarker], [$key]);
        if ($value === '') {
            $auditAction = 'setting.secret_clear';
        } elseif ($state['hasValue']) {
            $auditAction = 'setting.secret_replace';
        } else {
            $auditAction = 'setting.secret_set';
        }
    } else {
        $changes = adminAuditChanges([$key => $oldCanonical], [$key => $value], []);
    }

    // 🧾 #210 P3: on a test copy the row names the copy ("alpha:<key>").
    $entry = adminAuditEntryForAdmin($admin, $auditAction, 'setting', siteCopyAuditKey($key), 'success', $changes, $reason);

    // 💾 9. The setting AND its audit row, in the one transaction.
    $options = [
        'group'       => (string) $field['group'],
        'type'        => (string) $field['type'],
        'isSensitive' => $isSecret,
        'description' => (string) $field['description'],
    ];
    if ($state['exists']) {
        $options['type'] = (string) $state['type'];
    }

    $failed = false;

    // 🔁 10 (moved before the commit, Codex C4 finding 1): when this call owns
    //    the transaction, its cache clearing is part of it; otherwise the
    //    caller (adminSettingsSaveSection()) runs it inside its own.
    $afterSave = (string) $field['afterSave'];

    try {
        // ⏳ #236: a key that has ended under the OLD number is marked first, so
        //    a longer time can never wake it.
        if ($key === CUERCODE_SETTING_API_KEY_UNUSED_MONTHS && !apiKeyMarkEndedBeforeChange()) {
            $failed = true;
        } elseif (!setConfig($key, $value, $options)) {
            $failed = true;
        } elseif (!adminAuditWrite($entry)) {
            $failed = true;
        } elseif ($ownTransaction && $afterSave !== '' && !adminSettingsRunAfterSave($afterSave, $admin)) {
            $failed = true;
        }

        if ($failed) {
            if ($transactionOpen) {
                adminRollbackQuietly(getDB());
                $transactionOpen = false;
            }
        } elseif ($transactionOpen) {
            getDB()->commit();
            $transactionOpen = false;
        }
    } catch (\Throwable $e) {
        $failed = true;
        if ($transactionOpen) {
            adminRollbackQuietly(getDB());
            $transactionOpen = false;
        }
        // 🤫 Only the kind of problem is logged - never a message that could hold a value.
        if (function_exists('logError')) {
            logError('error', 'Admin setting could not be saved', 'key: ' . $key . ' | ' . get_class($e));
        }
    }

    $value = '';

    if ($failed) {
        if (function_exists('clearConfigCache')) {
            clearConfigCache($key);
        }
        return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not saved. Nothing was changed. Please try again.', 'afterSave' => '', 'auditAction' => $auditAction];
    }

    // 🔁 Already done inside the transaction when this call owned it.
    if ($ownTransaction) {
        $afterSave = '';
    }

    return ['ok' => true, 'outcome' => 'saved', 'message' => '', 'afterSave' => $afterSave, 'auditAction' => $auditAction];
}

/**
 * 💾 Save every change of one section in ONE transaction: all of them (with
 *    their audit rows) or none. The "afterSave" cache clearing runs once per
 *    action, inside the same transaction, before the commit (Codex C4-1).
 *
 * 🧾 Lost-update protection (plan §7.5): the section's rows are locked first
 *    and their fingerprint is recomputed from the database. If it is not the
 *    one the form carried, the form was out of date: NOTHING is saved and
 *    'stale' is true. A missing fingerprint counts as out of date.
 *
 * @param array<string, mixed>              $admin              From requireGlobalAdminPage()
 * @param string                            $sectionId          Section id
 * @param string                            $postedFingerprint  The form's hidden fingerprint ('' when absent)
 * @param array<int, array<string, mixed>>  $changes            From adminSettingsProcessSection()
 * @param string|null                       $reason             Optional reason
 * @return array{ok: bool, saved: int, stale: bool, message: string}
 */
function adminSettingsSaveSection(array $admin, string $sectionId, string $postedFingerprint, #[\SensitiveParameter] array $changes, ?string $reason = null): array
{
    if ($changes === []) {
        return ['ok' => true, 'saved' => 0, 'stale' => false, 'message' => ''];
    }

    // 🏷️ #210 P1: an unknown copy saves nothing. #210 P3: a test copy saves
    //    its own values, unless they cannot be read (each setting is checked
    //    again by adminSaveSetting(), shared ones are refused there).
    $copyRefusal = siteCopySettingSaveRefusal();
    if ($copyRefusal !== '') {
        return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => $copyRefusal];
    }

    $sectionKeys = array_keys(adminSettingsFieldsForSection($sectionId));
    if ($sectionKeys === []) {
        return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => 'That section was not recognised, so nothing was saved.'];
    }

    $afterSaves = [];
    $saved = 0;

    try {
        getDB()->begin_transaction();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin settings could not start a save', get_class($e));
        }
        return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    // 🔐 Lock the section's rows, then compare what is there NOW with what the
    //    form showed.
    $lockedStates = adminSettingsLoadRows($sectionKeys, true);
    if ($lockedStates === null) {
        adminRollbackQuietly(getDB());
        return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => 'The saved settings could not be read, so nothing was saved. Please try again.'];
    }
    $fingerprintNow = adminSettingsSectionFingerprint($sectionId, $lockedStates);
    if ($postedFingerprint === '' || !hash_equals($fingerprintNow, $postedFingerprint)) {
        adminRollbackQuietly(getDB());
        return ['ok' => false, 'saved' => 0, 'stale' => true, 'message' => adminSettingsStaleMessage()];
    }

    foreach ($changes as $change) {
        $result = adminSaveSetting(['key' => (string) $change['key']], (string) $change['value'], $admin, $reason, false);

        if (!$result['ok']) {
            adminRollbackQuietly(getDB());
            foreach ($changes as $undone) {
                if (function_exists('clearConfigCache')) {
                    clearConfigCache((string) $undone['key']);
                }
            }
            $message = $result['message'];
            if ($message === '') {
                $message = 'Not saved. Nothing was changed.';
            }
            return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => $message . ' None of this section\'s changes were saved.'];
        }

        if ($result['outcome'] === 'saved') {
            $saved++;
            if ($result['afterSave'] !== '' && !in_array($result['afterSave'], $afterSaves, true)) {
                $afterSaves[] = $result['afterSave'];
            }
        }
    }

    // 🔁 Codex C4 finding 1: the caches are cleared INSIDE the transaction;
    //    if one cannot be, nothing in the section is saved.
    foreach ($afterSaves as $afterSave) {
        if (!adminSettingsRunAfterSave($afterSave, $admin)) {
            adminRollbackQuietly(getDB());
            foreach ($changes as $undone) {
                if (function_exists('clearConfigCache')) {
                    clearConfigCache((string) $undone['key']);
                }
            }
            return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
        }
    }

    try {
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'Admin settings could not finish a save', get_class($e));
        }
        return ['ok' => false, 'saved' => 0, 'stale' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    return ['ok' => true, 'saved' => $saved, 'stale' => false, 'message' => ''];
}

/**
 * ↩️ #210 P3: "Use live value" on a test site - drop this test site's own
 *    value for one setting, so it follows the live value again (Go2My.Link
 *    D-070). With its audit row ("setting.use_live", naming the copy), in ONE
 *    transaction; the setting's after-save step (forgetting a saved token)
 *    runs inside it too.
 *
 * Refused: on live and on an unknown copy; for a setting a test site must
 * have its own value for (decision 0083 group 'own': never borrowed - clear
 * or replace it instead) or that every copy shares; for a locked or unknown
 * setting; while the copy's own settings cannot be read.
 *
 * @param array<string, mixed> $admin From requireGlobalAdminPage()
 * @param string               $key   Setting key
 * @return array{ok: bool, changed: bool, message: string}
 */
function adminSettingsUseLiveValue(array $admin, string $key): array
{
    $registry = adminSettingsRegistry();
    if (!isset($registry[$key]) || adminSettingsKeyIsLocked($key)) {
        return ['ok' => false, 'changed' => false, 'message' => 'That setting cannot be changed from this screen.'];
    }
    $field = $registry[$key];

    if (!siteCopyIsTest(siteCopyValuesCopy())) {
        return ['ok' => false, 'changed' => false, 'message' => 'Only a test site can go back to the live value.'];
    }

    $refusal = siteCopySettingSaveRefusal($key);
    if ($refusal !== '') {
        return ['ok' => false, 'changed' => false, 'message' => $refusal];
    }

    if (!in_array(siteCopySettingGroup($key), ['follow', 'stricter'], true)) {
        return ['ok' => false, 'changed' => false, 'message' => 'A test site must have its own value for this setting and never uses live\'s (decision 0083). Change or remove it instead.'];
    }

    if (!function_exists('adminTableExists') || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'changed' => false, 'message' => 'Database upgrades are waiting, so nothing can be saved yet.'];
    }

    $failed = ['ok' => false, 'changed' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];

    try {
        getDB()->begin_transaction();
    } catch (\Throwable $e) {
        return $failed;
    }

    try {
        // 🔐 This copy's row, locked; live's row is only read.
        $lockedRows = adminSettingsLoadRows([$key], true);
        if ($lockedRows === null) {
            adminRollbackQuietly(getDB());
            return $failed;
        }
        $state = $lockedRows[$key];
        if (!isset($state['siteCopy']['hasOwn']) || $state['siteCopy']['hasOwn'] !== true) {
            getDB()->commit();
            return ['ok' => true, 'changed' => false, 'message' => 'This setting already follows the live value.'];
        }

        // 🧾 What changed, a secret reduced to a marker as everywhere else.
        $isSecret = adminSettingsFieldIsSecret($field);
        $live     = $state['siteCopy']['live'];
        if ($isSecret) {
            $before = '';
            if ($state['hasValue']) {
                $before = 'was-set';
            }
            $after = '';
            if ($live['hasValue']) {
                $after = 'is-live';
            }
            $changes = adminAuditChanges([$key => $before], [$key => $after], [$key]);
        } else {
            $changes = adminAuditChanges([$key => adminSettingsCanonicalCurrent($field, $state['value'])], [$key => adminSettingsCanonicalCurrent($field, $live['value'])], []);
        }
        $entry = adminAuditEntryForAdmin($admin, 'setting.use_live', 'setting', siteCopyAuditKey($key), 'success', $changes, 'Follows the live value again');

        $afterSave = (string) $field['afterSave'];
        if (!siteCopySettingRemove($key) || !adminAuditWrite($entry) || ($afterSave !== '' && !adminSettingsRunAfterSave($afterSave, $admin))) {
            adminRollbackQuietly(getDB());
            clearConfigCache($key);
            return $failed;
        }

        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        clearConfigCache($key);
        if (function_exists('logError')) {
            logError('error', 'Admin setting could not go back to the live value', 'key: ' . $key . ' | ' . get_class($e));
        }
        return $failed;
    }

    siteCopyValuesLoad(true);
    clearConfigCache($key);

    return ['ok' => true, 'changed' => true, 'message' => '"' . $field['label'] . '" follows the live value again on this test site (recorded in the admin change log).'];
}

/**
 * 📋 #210 P3: the settings a test site must have its own value for (decision
 *    0083 group 'own') that it has not set, so what they control is off
 *    there. Labels in page order; [] on live, and when nothing is missing.
 *
 * @param array<string, array<string, mixed>> $states From adminSettingsLoadRows()
 * @return array<int, string>
 */
function adminSettingsCopyUnsetOwnLabels(array $states): array
{
    $labels = [];
    foreach (adminSettingsRegistry() as $key => $field) {
        if (!isset($states[$key]['siteCopy']) || $states[$key]['siteCopy']['group'] !== 'own') {
            continue;
        }
        if ($states[$key]['siteCopy']['source'] === 'unset' || ($states[$key]['siteCopy']['source'] === 'copy' && $states[$key]['hasValue'] !== true)) {
            $labels[] = (string) $field['label'];
        }
    }

    return $labels;
}

// ==============================================================================
// 🔌 The two test actions (plan §7.1)
// ==============================================================================

/**
 * 🔢 When did this admin last START the given test? (From the admin's own
 *    audit rows, so the limit holds across browsers, tabs and sessions - a
 *    session-only count could be dodged by signing in again.) Only the rows
 *    written BEFORE a test runs are counted: one per attempt, whether or not
 *    the test worked - and, since final review N-1, whether or not the limit
 *    then refused it (every press counts, so pressing again while refused
 *    keeps it refused). Those rows are named ACTION + ".started" (N-2); rows
 *    written before that change (the plain action with the "Test started"
 *    reason) still count, so the limit carries on across the upgrade.
 *
 * @param int    $userID        The admin's user id
 * @param string $action        'setting.test_graph' or 'setting.test_email'
 * @param int    $now           Now (Unix time)
 * @param int    $windowSeconds How far back to look
 * @return array<int, int>|null Unix times, oldest first; null when the log could not be read
 */
function adminSettingsRecentAttemptTimes(int $userID, string $action, int $now, int $windowSeconds): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    $times = [];

    try {
        // The age is worked out by the database itself (both ends of the
        // sum are in the database's own clock), so no time-zone maths here.
        $stmt = dbQuery(
            'SELECT TIMESTAMPDIFF(SECOND, `createdAt`, NOW()) AS `ageSeconds` FROM `tblAdminAuditLog` '
            . 'WHERE `actorUserID` = ? AND `createdAt` >= DATE_SUB(NOW(), INTERVAL ? SECOND) '
            . 'AND (`action` = ? OR (`action` = ? AND `reason` = ?)) '
            . 'ORDER BY `auditID`',
            'iisss',
            [$userID, $windowSeconds, $action . CUERCODE_ADMIN_TEST_STARTED_SUFFIX, $action, CUERCODE_ADMIN_TEST_ATTEMPT_REASON]
        );
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $age = (int) $row['ageSeconds'];
            if ($age < 0) {
                $age = 0;
            }
            $times[] = $now - $age;
        }
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin test limit could not be read', get_class($e));
        }
        return null;
    }

    sort($times);

    return $times;
}

/**
 * 🧾 Write the audit row that says a test is ABOUT to run. Written first, so a
 *    test that cannot be recorded is not run at all, and BEFORE the limit is
 *    counted (final review N-1), so two presses at the same moment both see
 *    each other. It counts toward the limit. Its action is ACTION + ".started"
 *    (final review N-2); the outcome column says "failed" because it cannot
 *    say "started" (see CUERCODE_ADMIN_TEST_STARTED_SUFFIX) - the next row
 *    says how the test really ended.
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param string               $action 'setting.test_graph' or 'setting.test_email'
 * @param string               $entity The entity key for the row
 * @return bool True when the row was written
 */
function adminSettingsWriteTestAttempt(array $admin, string $action, string $entity): bool
{
    // 🧾 #210 P3: a test copy's row names the copy (siteCopyAuditKey()).
    return adminAuditWrite(adminAuditEntryForAdmin($admin, $action . CUERCODE_ADMIN_TEST_STARTED_SUFFIX, 'setting', siteCopyAuditKey($entity), 'failed', [], CUERCODE_ADMIN_TEST_ATTEMPT_REASON));
}

/**
 * 🚦 After the attempt row is written: is this attempt within the limit?
 *    The count INCLUDES this attempt (final review N-1). When it is over the
 *    limit, a "refused" row is written to say the test did not run.
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param string               $action 'setting.test_graph' or 'setting.test_email'
 * @param string               $entity The entity key for the rows
 * @param int                  $now    Now (Unix time)
 * @param int                  $max    Attempts allowed in the window
 * @return array{allowed: bool, unreadable: bool, waitSeconds: int}
 */
function adminSettingsAttemptWithinLimit(array $admin, string $action, string $entity, int $now, int $max): array
{
    $times = adminSettingsRecentAttemptTimes((int) $admin['userID'], $action, $now, CUERCODE_ADMIN_TEST_EMAIL_WINDOW_SECONDS);

    if ($times === null) {
        adminAuditWrite(adminAuditEntryForAdmin($admin, $action, 'setting', siteCopyAuditKey($entity), 'refused', [], CUERCODE_ADMIN_TEST_LIMITED_REASON));
        return ['allowed' => false, 'unreadable' => true, 'waitSeconds' => 0];
    }

    // 📌 This attempt is already among $times, so "allowed" means at most
    //    $max in the window (one more than the window helper's own test).
    $including = adminSettingsTestEmailWindow($times, $now, $max + 1);
    if ($including['allowed']) {
        return ['allowed' => true, 'unreadable' => false, 'waitSeconds' => 0];
    }

    // ⏱️ When will a NEW press (which adds itself) fit? When enough of these
    //    have left the window: exactly the window helper's answer for $max.
    $wait = adminSettingsTestEmailWindow($times, $now, $max)['waitSeconds'];

    adminAuditWrite(adminAuditEntryForAdmin($admin, $action, 'setting', siteCopyAuditKey($entity), 'refused', [], CUERCODE_ADMIN_TEST_LIMITED_REASON));

    return ['allowed' => false, 'unreadable' => false, 'waitSeconds' => max(1, (int) $wait)];
}

/**
 * 🧾 Write the audit row that says how a test ended.
 *
 * @param array<string, mixed> $admin   From requireGlobalAdminPage()
 * @param string               $action  'setting.test_graph' or 'setting.test_email'
 * @param string               $entity  The entity key for the row
 * @param bool                 $success Did it work?
 * @return bool True when the row was written
 */
function adminSettingsWriteTestResult(array $admin, string $action, string $entity, bool $success, array $changes = []): bool
{
    $outcome = 'failed';
    if ($success) {
        $outcome = 'success';
    }

    // 🧾 #210 P3: a test copy's row names the copy (siteCopyAuditKey()).
    return adminAuditWrite(adminAuditEntryForAdmin($admin, $action, 'setting', siteCopyAuditKey($entity), $outcome, $changes, CUERCODE_ADMIN_TEST_RESULT_REASON));
}

/**
 * 🧬 A fingerprint of the saved settings the Go2My.Link connection test
 *    vouches for (CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS), read straight
 *    from tblSettings (round-seven review, Low 3, #182). The test result row
 *    keeps the fingerprint taken just BEFORE the test read its settings, and
 *    switching dynamic codes on needs the settings to still match it - so a
 *    setting saved while a test was running (two admins, or two tabs) can
 *    never ride on that test's pass. A SHA-256 of the stored text, which for
 *    the API key is its encrypted form: nothing secret can be read from it.
 *
 * @return string 64 hex characters, or '' when the settings cannot be read
 */
function adminSettingsDynamicWatchedFingerprint(): string
{
    if (!function_exists('dbQuery')) {
        return '';
    }

    // 🧪 #210 P3: the values THIS copy uses (a test copy's own ones).
    $watched = CUERCODE_ADMIN_DYNAMIC_SWITCH_WATCHED_KEYS;
    $read    = null;
    if (function_exists('configReadRows')) {
        $read = configReadRows($watched);
    }
    if ($read === null) {
        return '';
    }

    // 📋 In key order, a missing row left out (as the old SELECT did).
    $sorted = $watched;
    sort($sorted, SORT_STRING);
    $values = [];
    foreach ($sorted as $key) {
        if (is_array($read['rows'][$key]['effective'])) {
            $values[$key] = $read['rows'][$key]['effective']['settingValue'];
        }
    }

    return hash('sha256', (string) json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * 🔌 "Check Microsoft connection": forget the saved token, ask Microsoft for a
 *    new one, and say Connected or Could not connect. NEVER returns the token
 *    or any error text from Microsoft.
 *
 * Audit (setting.test_graph): a row is written BEFORE the check (if it cannot
 * be written the check is not run), and a second row says how it ended. At
 * most CUERCODE_ADMIN_TEST_GRAPH_MAX attempts per 10 minutes per admin,
 * counted from the first kind of row.
 *
 * @param array<string, mixed> $admin        From requireGlobalAdminPage()
 * @param callable|null        $tokenFetcher Stand-in for getGraphAccessToken() (tests); null = the real one
 * @param int|null             $now          Stand-in clock (tests); null = now
 * @return array{ok: bool, message: string}
 */
function adminSettingsTestGraph(array $admin, ?callable $tokenFetcher = null, ?int $now = null): array
{
    if (!adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be checked yet.'];
    }

    if ($now === null) {
        $now = time();
    }

    if ($tokenFetcher === null) {
        if (!function_exists('getGraphAccessToken')) {
            return ['ok' => false, 'message' => 'The email code is not available, so this cannot be checked.'];
        }
        $tokenFetcher = 'getGraphAccessToken';
    }

    // 🧾 Record the attempt FIRST: no record, no check. (Final review N-1:
    //    before the limit is counted, so the count includes this attempt.)
    if (!adminSettingsWriteTestAttempt($admin, 'setting.test_graph', 'graph_connection')) {
        return ['ok' => false, 'message' => 'This check could not be recorded in the admin change log, so it was not run. Please try again.'];
    }

    // 🚦 At most 10 in 10 minutes for this admin, counted from the audit log.
    $limit = adminSettingsAttemptWithinLimit($admin, 'setting.test_graph', 'graph_connection', $now, CUERCODE_ADMIN_TEST_GRAPH_MAX);
    if ($limit['unreadable']) {
        return ['ok' => false, 'message' => 'The limit on checks could not be read, so nothing was checked. Please try again.'];
    }
    if (!$limit['allowed']) {
        $minutes = (int) ceil($limit['waitSeconds'] / 60);
        return ['ok' => false, 'message' => 'Too many connection checks just now (the limit is ' . CUERCODE_ADMIN_TEST_GRAPH_MAX . ' in 10 minutes). Try again in about ' . $minutes . ' minute(s).'];
    }

    $allThreeSet = (adminSettingHasValue('graph_tenant_id') && adminSettingHasValue('graph_client_id') && adminSettingHasValue('graph_client_secret'));

    adminSettingsClearCache('graph_token_cache');

    $connected = false;
    try {
        $token = $tokenFetcher();
        if (is_string($token) && $token !== '') {
            $connected = true;
        }
        // 🧹 The token is not kept or shown.
        $token = null;
    } catch (\Throwable $e) {
        $connected = false;
        if (function_exists('logError')) {
            logError('error', 'Microsoft connection check threw', get_class($e));
        }
    }

    $recorded = adminSettingsWriteTestResult($admin, 'setting.test_graph', 'graph_connection', $connected);
    $recordNote = '';
    if (!$recorded) {
        $recordNote = ' (The result could not be written to the admin change log.)';
    }

    if ($connected) {
        return ['ok' => true, 'message' => 'Connected. Microsoft accepted the tenant ID, app ID and app secret.' . $recordNote];
    }

    if (!$allThreeSet) {
        return ['ok' => false, 'message' => 'Could not connect: the tenant ID, app ID and app secret are not all filled in yet.' . $recordNote];
    }

    return ['ok' => false, 'message' => 'Could not connect. Check the tenant ID, app ID and app secret (and that the secret has not expired). More detail is in the activity log (the "email failed" entries).' . $recordNote];
}

/**
 * 🔗 "Test connection" for Go2My.Link (#165): runs go2mylinkTestConnection(),
 *    which only reads (and tries to change a code that cannot exist), so no
 *    link is created or changed on Go2My.Link (its request log and the key's
 *    request count still move, review L7). Never returns the key or Go2My.Link's
 *    own wording.
 *
 * Audit (setting.test_go2mylink): a row is written BEFORE the check (if it
 * cannot be written the check is not run), and a second row says how it
 * ended. At most CUERCODE_ADMIN_TEST_GO2MYLINK_MAX attempts per 10 minutes
 * per admin, counted from the first kind of row - the same rules as the
 * Microsoft check.
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param callable|null        $tester Stand-in for go2mylinkTestConnection() (tests); null = the real one
 * @param int|null             $now    Stand-in clock (tests); null = now
 * @return array{ok: bool, message: string}
 */
function adminSettingsTestGo2MyLink(array $admin, ?callable $tester = null, ?int $now = null): array
{
    if (!adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be checked yet.'];
    }

    if ($now === null) {
        $now = time();
    }

    if ($tester === null) {
        $tester = 'go2mylinkTestConnection';
    }

    // 🧾 Record the attempt FIRST: no record, no check.
    if (!adminSettingsWriteTestAttempt($admin, 'setting.test_go2mylink', 'go2mylink_connection')) {
        return ['ok' => false, 'message' => 'This check could not be recorded in the admin change log, so it was not run. Please try again.'];
    }

    // 🚦 At most 10 in 10 minutes for this admin, counted from the audit log.
    $limit = adminSettingsAttemptWithinLimit($admin, 'setting.test_go2mylink', 'go2mylink_connection', $now, CUERCODE_ADMIN_TEST_GO2MYLINK_MAX);
    if ($limit['unreadable']) {
        return ['ok' => false, 'message' => 'The limit on checks could not be read, so nothing was checked. Please try again.'];
    }
    if (!$limit['allowed']) {
        $minutes = (int) ceil($limit['waitSeconds'] / 60);
        return ['ok' => false, 'message' => 'Too many connection checks just now (the limit is ' . CUERCODE_ADMIN_TEST_GO2MYLINK_MAX . ' in 10 minutes). Try again in about ' . $minutes . ' minute(s).'];
    }

    // 🧬 Round-seven review, Low 3: what is being tested, taken BEFORE the
    //    test reads the settings (see adminSettingsDynamicWatchedFingerprint()).
    $testedFingerprint = adminSettingsDynamicWatchedFingerprint();

    $passed = false;
    $lines  = [];
    try {
        $answer = $tester();
        if (is_array($answer)) {
            if (isset($answer['ok']) && $answer['ok'] === true) {
                $passed = true;
            }
            if (isset($answer['lines']) && is_array($answer['lines'])) {
                foreach ($answer['lines'] as $line) {
                    if (is_string($line)) {
                        $lines[] = $line;
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $passed = false;
        if (function_exists('logError')) {
            logError('error', 'Go2My.Link connection check threw', get_class($e));
        }
    }

    $recorded   = adminSettingsWriteTestResult($admin, 'setting.test_go2mylink', 'go2mylink_connection', $passed, ['testedSettings' => ['old' => null, 'new' => $testedFingerprint]]);
    $recordNote = '';
    if (!$recorded) {
        $recordNote = ' (The result could not be written to the admin change log.)';
    }

    $summary = 'Could not connect to Go2My.Link.';
    if ($passed) {
        $summary = 'Connected to Go2My.Link.';
    }
    if ($lines === []) {
        $lines[] = 'The check could not be completed. More detail is in the error log.';
    }

    return ['ok' => $passed, 'message' => $summary . ' ' . implode(' ', $lines) . $recordNote];
}

/**
 * ✉️ "Send me a test email": one fixed message to the SIGNED-IN admin's own
 *    address, only while email is on, at most 5 per 10 minutes. Never shows an
 *    error from Microsoft.
 *
 * The limit counts BOTH this browser session and the admin's own audit rows
 * (so signing in again does not reset it). Audit (setting.test_email): a row
 * is written BEFORE the email is sent (if it cannot be written, nothing is
 * sent), and a second row says how it ended.
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param callable|null        $sender Stand-in for sendEmailNow() (tests); null = the real one
 * @param int|null             $now    Stand-in clock (tests); null = now
 * @return array{ok: bool, message: string}
 */
function adminSettingsSendTestEmail(array $admin, ?callable $sender = null, ?int $now = null): array
{
    if (!adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be done yet.'];
    }

    if ($now === null) {
        $now = time();
    }

    if ($sender === null) {
        if (!function_exists('sendEmailNow')) {
            return ['ok' => false, 'message' => 'The email code is not available, so a test email cannot be sent.'];
        }
        $sender = 'sendEmailNow';
    }

    if (!function_exists('getConfig') || (int) getConfig('email_enabled', 0) !== 1) {
        return ['ok' => false, 'message' => 'Email is switched off, so no test email was sent. Turn on "Send emails" and save first.'];
    }

    // 🚦 At most 5 in 10 minutes: for this browser session AND for this admin
    //    as counted in the audit log (the stricter of the two applies).
    $earlier = [];
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION[CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY]) && is_array($_SESSION[CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY])) {
        $earlier = $_SESSION[CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY];
    }
    $window = adminSettingsTestEmailWindow($earlier, $now);
    $tooManyMessage = 'Too many test emails just now (the limit is ' . CUERCODE_ADMIN_TEST_EMAIL_MAX . ' in 10 minutes). Try again in about ';

    // 🍪 This browser's own count first: nothing is written when it alone says no.
    if (!$window['allowed']) {
        return ['ok' => false, 'message' => $tooManyMessage . (int) ceil($window['waitSeconds'] / 60) . ' minute(s).'];
    }

    // 🧾 Record the attempt FIRST: no record, no email. (Final review N-1:
    //    before the audit-log limit is counted, so the count includes it.)
    if (!adminSettingsWriteTestAttempt($admin, 'setting.test_email', 'email_enabled')) {
        return ['ok' => false, 'message' => 'This test could not be recorded in the admin change log, so no email was sent. Please try again.'];
    }

    $limit = adminSettingsAttemptWithinLimit($admin, 'setting.test_email', 'email_enabled', $now, CUERCODE_ADMIN_TEST_EMAIL_MAX);
    if ($limit['unreadable']) {
        return ['ok' => false, 'message' => 'The limit on test emails could not be read, so none was sent. Please try again.'];
    }
    if (!$limit['allowed']) {
        return ['ok' => false, 'message' => $tooManyMessage . (int) ceil($limit['waitSeconds'] / 60) . ' minute(s).'];
    }

    // The attempt counts whether or not it works.
    $window['times'][] = $now;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION[CUERCODE_ADMIN_TEST_EMAIL_SESSION_KEY] = $window['times'];
    }

    $address = (string) $admin['email'];
    $body = '<p>This is a test email from the CueRCode admin area.</p>'
        . '<p>If you can read this, email sending is working. You do not need to reply.</p>';

    $sent = false;
    try {
        $answer = $sender($address, 'CueRCode test email', $body, null);
        if (is_array($answer) && isset($answer[0]) && $answer[0] === true) {
            $sent = true;
        }
    } catch (\Throwable $e) {
        $sent = false;
        if (function_exists('logError')) {
            logError('error', 'Test email threw', get_class($e));
        }
    }

    $recorded = adminSettingsWriteTestResult($admin, 'setting.test_email', 'email_enabled', $sent);
    $recordNote = '';
    if (!$recorded) {
        $recordNote = ' (The result could not be written to the admin change log.)';
    }

    if ($sent) {
        return ['ok' => true, 'message' => 'A test email was sent to your own address (' . adminMaskEmail($address) . '). It can take a minute to arrive.' . $recordNote];
    }

    return ['ok' => false, 'message' => 'The test email could not be sent. Check the connection first. More detail is in the activity log (the "email failed" entries).' . $recordNote];
}

// ==============================================================================
// 🧱 PURE: HTML for the settings forms (the page owns <form> and the CSRF field)
// ==============================================================================

/**
 * ❗ Must this box have a value? PURE. True for numbers, choices, the time
 *    zone, the plan, web addresses and scopes (the validator refuses an empty
 *    one), and for any text box whose registry entry says it cannot be empty.
 *    False for switches (always on or off), secrets (empty means "keep what
 *    is saved") and the free-text boxes that may be left empty.
 *
 * 📌 Final review M-3: also false for a 'rowOptional' setting that has no
 *    row yet (pass its $state): an empty box then means "keep using the
 *    default", which the save accepts.
 *
 * @param array<string, mixed>      $field A registry entry
 * @param array<string, mixed>|null $state From adminSettingsStateFromRow() (null = not known)
 * @return bool
 */
function adminSettingsFieldIsRequired(array $field, ?array $state = null): bool
{
    $kind = (string) $field['kind'];

    if ($field['rowOptional'] === true && is_array($state) && (!isset($state['exists']) || $state['exists'] !== true)) {
        return false;
    }

    if ($field['mayBeBlank'] === true) {
        return false;
    }

    if (in_array($kind, ['int', 'keep_days', 'decimal', 'choice', 'timezone', 'plan_key', 'https_url', 'site_url', 'scopes', 'currency_list', 'host_list'], true)) {
        return true;
    }

    if (in_array($kind, ['text', 'email', 'ip_ranges'], true) && $field['allowEmpty'] === false) {
        return true;
    }

    return false;
}

/**
 * 🧱 One settings box with its label, help text and any error. PURE.
 *
 * ⚠️ A secret box is ALWAYS drawn empty: its value is never available here
 *    (the state only says "has a value" and when it changed).
 *
 * @param array<string, mixed> $field A registry entry
 * @param array<string, mixed> $view  Keys: state (from adminSettingsStateFromRow()),
 *                                    posted (what was typed, non-secret only), error (text),
 *                                    planChoices (list of plan keys), timezone (for the "last changed" time)
 * @return string HTML
 */
function adminSettingsRenderField(array $field, array $view): string
{
    $html = adminSettingsRenderFieldBox($field, $view);

    $state = [];
    if (isset($view['state']) && is_array($view['state'])) {
        $state = $view['state'];
    }
    if (!isset($state['siteCopy']) || !is_array($state['siteCopy'])) {
        return $html;
    }

    // 🧪 #210 P3: on a test site, where the value comes from and live's value
    //    beside it, inside the box's own block (before its closing tag).
    $note = adminSettingsCopyNoteHtml($field, $state);
    if (str_ends_with($html, '</div>')) {
        $html = substr($html, 0, -strlen('</div>')) . $note . '</div>';
    }

    // 🤝 Shared by every copy: shown, never changed here (decision 0083).
    if (isset($state['readOnlyHere']) && $state['readOnlyHere'] === true) {
        $html = '<fieldset disabled>' . $html . '</fieldset>';
    }

    return $html;
}

/**
 * ↩️ The "Use live value" button for one setting (#210 P3). PURE.
 *
 * @param string $key Setting key
 * @return string HTML
 */
function adminSettingsUseLiveButtonHtml(string $key): string
{
    return ' <button type="submit" class="btn btn-sm btn-outline-secondary ms-1" name="use_live" value="' . adminEscape($key) . '">'
        . '<i class="fa-solid fa-rotate-left me-1" aria-hidden="true"></i>Use live value</button>';
}

/**
 * 🧪 #210 P3: the "this test site / live" line under one box, and the "Use
 *    live value" button where the test site has its own value for a setting
 *    that follows live. The button submits the section's own form with
 *    use_live=<key> (the page handles it apart from a normal save). PURE.
 *
 * @param array<string, mixed> $field A registry entry
 * @param array<string, mixed> $state From adminSettingsLoadRows() on a test copy
 * @return string HTML
 */
function adminSettingsCopyNoteHtml(array $field, array $state): string
{
    $copyInfo = $state['siteCopy'];
    $key      = (string) $field['key'];
    $site     = siteCopyLabel((string) $copyInfo['copy']) . ' test site';

    // 👀 Live's value as the page may show it: a secret only "set" or not.
    $live = $copyInfo['live'];
    if (adminSettingsFieldIsSecret($field)) {
        $liveText = 'not set';
        if (isset($live['hasValue']) && $live['hasValue'] === true) {
            $liveText = 'set';
        }
    } elseif (!isset($live['exists']) || $live['exists'] !== true) {
        $liveText = 'nothing saved (the default is used)';
    } else {
        $liveText = adminSettingsCanonicalCurrent($field, $live['value']);
        if ($liveText === '') {
            $liveText = '(empty)';
        }
        if (mb_strlen($liveText) > 120) {
            $liveText = mb_substr($liveText, 0, 120) . '...';
        }
    }

    $button = '';
    $group  = (string) $copyInfo['group'];
    $source = (string) $copyInfo['source'];
    if ($source === 'forced') {
        $text = 'On the ' . $site . ' this is always PayPal\'s practice money (sandbox), whatever is saved.';
    } elseif ($group === 'shared') {
        $text = 'Shared by the live site and every test site, so it can only be changed on the live site.';
    } elseif ($group === 'own') {
        if ($source === 'copy' && $state['hasValue'] === true) {
            $text = 'The ' . $site . '\'s own value. Live\'s value is never used here.';
        } else {
            $text = 'Not set on the ' . $site . ', so what it controls is off here. Live\'s value is never used here: enter this site\'s own.';
        }
    } elseif ($group === 'stricter') {
        // 🔒 #210 round 25 M2: the stricter of the two values applies.
        $hasOwn = (isset($copyInfo['hasOwn']) && $copyInfo['hasOwn'] === true);
        $which  = 'a lower number';
        if (isset(siteCopySettingStricterKeys()[$key]) && siteCopySettingStricterKeys()[$key] === 'higher') {
            $which = 'a higher number';
        }
        if (!$hasOwn) {
            $text = 'The same as live. This limit protects real accounts and codes, so the ' . $site . ' may set a stricter value (' . $which . ') but never a looser one.';
        } elseif ($source === 'copy') {
            $text = 'The ' . $site . '\'s own value applies: it is stricter than live\'s (' . $liveText . '). The stricter of the two (' . $which . ') always applies here.';
        } else {
            $text = 'Not used: live\'s value (' . $liveText . ') is stricter, or live has no saved value, so live\'s applies here. The stricter of the two (' . $which . ') always applies.';
        }
        if ($hasOwn) {
            $button = adminSettingsUseLiveButtonHtml($key);
        }
    } elseif ($source === 'copy') {
        $text = 'The ' . $site . '\'s own value. Live: ' . $liveText . '.';
        $button = adminSettingsUseLiveButtonHtml($key);
    } else {
        $text = 'The same as live (it follows live until it is changed on the ' . $site . ').';
    }

    // ✉️ #210 round 25 M1, P6: whatever the switch says, a test site emails
    //    only the testers on its own list (decision 0075).
    if ($key === 'email_enabled') {
        $text .= ' Whatever this switch says, the ' . $site . ' emails only the testers listed in "Testers this test site may email" below, and nobody at all while that list is empty (decision 0075).';
    }

    return '<p class="small text-body-secondary mt-1 mb-0" id="copy-' . adminEscape($key) . '">'
        . '<i class="fa-solid fa-flask me-1" aria-hidden="true"></i>' . adminEscape($text) . $button . '</p>';
}

/**
 * 🧱 One settings box with its label, help text and any error, as on every
 *    copy (adminSettingsRenderField() adds the test-site line). PURE.
 *
 * @param array<string, mixed> $field A registry entry
 * @param array<string, mixed> $view  See adminSettingsRenderField()
 * @return string HTML
 */
function adminSettingsRenderFieldBox(array $field, array $view): string
{
    $key = (string) $field['key'];
    $id = 'f-' . $key;
    $helpId = 'help-' . $key;
    $errorId = 'err-' . $key;
    $kind = (string) $field['kind'];

    $state = ['exists' => false, 'hasValue' => false, 'value' => null, 'updatedAt' => null];
    if (isset($view['state']) && is_array($view['state'])) {
        $state = array_merge($state, $view['state']);
    }

    $error = '';
    if (isset($view['error']) && is_string($view['error'])) {
        $error = $view['error'];
    }

    $describedBy = $helpId;
    $invalidAttributes = '';
    $invalidClass = '';
    if ($error !== '') {
        $describedBy .= ' ' . $errorId;
        $invalidAttributes = ' aria-invalid="true"';
        $invalidClass = ' is-invalid';
    }

    $errorHtml = '';
    if ($error !== '') {
        $errorHtml = '<div class="invalid-feedback d-block" id="' . adminEscape($errorId) . '"><i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>' . adminEscape($error) . '</div>';
    }

    // 📌 Final review M-3: a 'rowOptional' setting with no row is using the
    //    code's default. Say so (and which number it is), and do not call the
    //    box "required": leaving it empty keeps the default.
    $usingDefault = ($field['rowOptional'] === true && $state['exists'] !== true);
    $helpText = (string) $field['help'];
    // 📌 A switch has no box to leave empty; its help says how it starts.
    if ($usingDefault && $field['default'] !== null && $field['kind'] !== 'bool') {
        $helpText .= ' Nothing is saved yet, so the default (' . (string) $field['default'] . ') is in use. Leave the box empty to keep it.';
    }
    $helpHtml = '<div class="form-text" id="' . adminEscape($helpId) . '">' . adminEscape($helpText) . '</div>';
    // ❗ A box that cannot be left empty says so in its label (and to screen
    //    readers via aria-required), not only by refusing the save.
    $required = adminSettingsFieldIsRequired($field, $state);
    $requiredWords = '';
    $requiredAttribute = '';
    if ($required) {
        $requiredWords = ' <span class="text-body-secondary fw-normal">(required)</span>';
        $requiredAttribute = ' aria-required="true"';
    }
    $labelHtml = '<label for="' . adminEscape($id) . '" class="form-label">' . adminEscape($field['label']) . $requiredWords . '</label>';
    $name = 'f[' . $key . ']';

    // 🔀 What the box shows: what was typed (after a mistake) or what is saved.
    $shown = '';
    if (isset($view['posted']) && is_string($view['posted'])) {
        $shown = $view['posted'];
    } elseif (is_string($state['value'])) {
        $shown = $state['value'];
        // A number is drawn the one allowed way ("30", not an older "030"), so
        // saving the form untouched never trips the leading-zero rule. A
        // stored value that cannot be written that way ("-5", "30.0", "1e3")
        // is shown exactly as stored (trimmed), and the save skips it while
        // it is untouched (final review M-4).
        if ($kind === 'int' || $kind === 'decimal') {
            $shown = adminSettingsCanonicalCurrent($field, $shown);
        }
    }

    // ------------------------------------------------------------------ secret
    if ($kind === 'secret') {
        $timezone = CUERCODE_ADMIN_DEFAULT_TIMEZONE;
        if (isset($view['timezone']) && is_string($view['timezone']) && adminTimezoneIsValid($view['timezone'])) {
            $timezone = $view['timezone'];
        }

        if ($state['hasValue']) {
            $changed = '';
            if (is_string($state['updatedAt'])) {
                $changed = adminFormatUtcForDisplay($state['updatedAt'], $timezone);
            }
            $statusText = 'Set';
            if ($changed !== '') {
                $statusText = 'Set - last changed ' . $changed . ' (' . adminTimezoneLabel($timezone) . ')';
            }
            $statusHtml = adminStatusHtml('good', $statusText);
        } else {
            $statusHtml = adminStatusHtml('bad', 'Not set');
        }

        $removeHtml = '';
        if ($state['hasValue']) {
            $removeId = 'rm-' . $key;
            $removeHtml = '<div class="form-check mt-2">'
                . '<input class="form-check-input" type="checkbox" id="' . adminEscape($removeId) . '" name="rm[' . adminEscape($key) . ']" value="1" data-admin-confirm-check="Remove this stored secret?">'
                . '<label class="form-check-label" for="' . adminEscape($removeId) . '">Remove this secret (the setting will be empty)</label>'
                . '</div>';
        }

        $statusId = 'status-' . $key;

        return '<div class="mb-4">'
            . $labelHtml
            . '<p class="mb-1" id="' . adminEscape($statusId) . '">' . $statusHtml . '</p>'
            . '<div class="input-group">'
            . '<input type="password" class="form-control' . $invalidClass . '" id="' . adminEscape($id) . '" name="' . adminEscape($name) . '"'
            . ' value="" autocomplete="new-password" spellcheck="false" autocapitalize="off" data-lpignore="true" data-1p-ignore'
            . ' maxlength="' . (int) CUERCODE_ADMIN_SECRET_MAX_LENGTH . '"' . $invalidAttributes
            . ' aria-describedby="' . adminEscape($statusId . ' ' . $describedBy) . '" placeholder="Leave empty to keep what is saved">'
            . '<button type="button" class="btn btn-outline-secondary" data-admin-reveal="' . adminEscape($id) . '" hidden>Show what I typed</button>'
            . '</div>'
            . $helpHtml
            . $errorHtml
            . $removeHtml
            . '</div>';
    }

    // -------------------------------------------------------------------- bool
    if ($kind === 'bool') {
        $checked = '';
        if (isset($view['posted']) && is_string($view['posted'])) {
            if ($view['posted'] === '1') {
                $checked = ' checked';
            }
        } elseif (adminSettingsCanonicalCurrent($field, $state['value']) === '1') {
            $checked = ' checked';
        } elseif ($usingDefault && $field['default'] === '1') {
            // 📌 Nothing is saved and the code treats it as on.
            $checked = ' checked';
        }

        $confirmHtml = '';
        if ($field['confirmText'] !== '') {
            $confirmId = 'confirm-' . $key;
            $confirmChecked = '';
            if (isset($view['confirmed']) && $view['confirmed'] === true) {
                $confirmChecked = ' checked';
            }
            $confirmHtml = '<div class="form-check mt-2">'
                . '<input class="form-check-input" type="checkbox" id="' . adminEscape($confirmId) . '" name="confirm[' . adminEscape($key) . ']" value="1"' . $confirmChecked . '>'
                . '<label class="form-check-label" for="' . adminEscape($confirmId) . '">' . adminEscape($field['confirmText']) . ' (needed only when turning it on)</label>'
                . '</div>';
        }

        return '<div class="mb-4">'
            . '<div class="form-check form-switch">'
            . '<input type="hidden" name="' . adminEscape($name) . '" value="0">'
            . '<input class="form-check-input' . $invalidClass . '" type="checkbox" role="switch" id="' . adminEscape($id) . '" name="' . adminEscape($name) . '" value="1"' . $checked . $invalidAttributes
            . ' aria-describedby="' . adminEscape($describedBy) . '">'
            . '<label class="form-check-label" for="' . adminEscape($id) . '">' . adminEscape($field['label']) . '</label>'
            . '</div>'
            . $helpHtml
            . $errorHtml
            . $confirmHtml
            . '</div>';
    }

    // ----------------------------------------------------------------- choices
    if ($kind === 'choice' || $kind === 'plan_key') {
        $options = [];
        if ($kind === 'choice') {
            $options = $field['options'];
        } elseif (isset($view['planChoices']) && is_array($view['planChoices'])) {
            foreach ($view['planChoices'] as $planKey) {
                $options[(string) $planKey] = (string) $planKey;
            }
        }
        $currentChoice = adminSettingsCanonicalCurrent($field, $shown);

        // The saved value may not be on the list (an older plan that is no
        // longer active, or a value set by hand): still show it, selected, so
        // saving the form does not silently change it. A saved value that IS
        // on the list is drawn normally.
        if ($currentChoice !== '' && !array_key_exists($currentChoice, $options)) {
            if ($kind === 'plan_key') {
                $options = [$currentChoice => $currentChoice . ' (not an active paid plan)'] + $options;
            } else {
                $options = [$currentChoice => 'Current value (not in list): ' . $currentChoice] + $options;
            }
        }

        // Nothing saved and empty is not allowed: lead with "Choose...", so
        // the box does not look as if the first real option were already saved.
        if ($currentChoice === '' && adminSettingsFieldIsRequired($field)) {
            $options = ['' => 'Choose...'] + $options;
        }

        $optionHtml = '';
        foreach ($options as $optionValue => $optionLabel) {
            $selected = '';
            if ((string) $optionValue === $currentChoice) {
                $selected = ' selected';
            }
            $optionHtml .= '<option value="' . adminEscape((string) $optionValue) . '"' . $selected . '>' . adminEscape($optionLabel) . '</option>';
        }

        return '<div class="mb-4">'
            . $labelHtml
            . '<select class="form-select' . $invalidClass . '" id="' . adminEscape($id) . '" name="' . adminEscape($name) . '"' . $invalidAttributes . $requiredAttribute
            . ' aria-describedby="' . adminEscape($describedBy) . '">' . $optionHtml . '</select>'
            . $helpHtml
            . $errorHtml
            . '</div>';
    }

    // ------------------------------------------------------- text-like entries
    $inputType = 'text';
    $extra = '';
    if ($kind === 'email') {
        $inputType = 'email';
        $extra = ' autocomplete="off" spellcheck="false"';
    } elseif ($kind === 'https_url' || $kind === 'site_url') {
        $inputType = 'url';
        $extra = ' autocomplete="off" spellcheck="false"';
    } elseif ($kind === 'int') {
        $extra = ' inputmode="numeric" autocomplete="off"';
    } elseif ($kind === 'decimal') {
        $extra = ' inputmode="decimal" autocomplete="off"';
    } elseif ($kind === 'scopes') {
        $extra = ' autocomplete="off" spellcheck="false" autocapitalize="off"';
    } elseif ($kind === 'timezone') {
        $extra = ' autocomplete="off" spellcheck="false" list="timezone-list"';
    } elseif ($kind === 'currency_list') {
        $extra = ' autocomplete="off" spellcheck="false" autocapitalize="characters"';
    } elseif ($kind === 'day_list') {
        $extra = ' autocomplete="off" spellcheck="false" autocapitalize="off"';
    } elseif ($kind === 'provider_list') {
        $extra = ' autocomplete="off" spellcheck="false" autocapitalize="off"';
    }

    if ($kind === 'ip_ranges' || $kind === 'host_list' || $kind === 'email_list') {
        return '<div class="mb-4">'
            . $labelHtml
            . '<textarea class="form-control' . $invalidClass . '" id="' . adminEscape($id) . '" name="' . adminEscape($name) . '" rows="3" spellcheck="false" autocomplete="off"'
            . ' maxlength="' . (int) $field['maxLength'] . '"' . $invalidAttributes . $requiredAttribute . ' aria-describedby="' . adminEscape($describedBy) . '">' . adminEscape($shown) . '</textarea>'
            . $helpHtml
            . $errorHtml
            . '</div>';
    }

    // 📌 Final review M-3: the default shows faintly inside the empty box.
    $placeholder = '';
    if ($usingDefault && $field['default'] !== null) {
        $placeholder = ' placeholder="' . adminEscape((string) $field['default'] . ' (the default)') . '"';
    }

    // ✋ #232: a number that asks for a tick when it is made shorter.
    $confirmHtml = '';
    if ($field['confirmText'] !== '') {
        $confirmId      = 'confirm-' . $key;
        $confirmChecked = '';
        if (isset($view['confirmed']) && $view['confirmed'] === true) {
            $confirmChecked = ' checked';
        }
        $confirmHtml = '<div class="form-check mt-2">'
            . '<input class="form-check-input" type="checkbox" id="' . adminEscape($confirmId) . '" name="confirm[' . adminEscape($key) . ']" value="1"' . $confirmChecked . '>'
            . '<label class="form-check-label" for="' . adminEscape($confirmId) . '">' . adminEscape($field['confirmText']) . ' (needed only when making it shorter)</label>'
            . '</div>';
    }

    return '<div class="mb-4">'
        . $labelHtml
        . '<input type="' . $inputType . '" class="form-control' . $invalidClass . '" id="' . adminEscape($id) . '" name="' . adminEscape($name) . '" value="' . adminEscape($shown) . '"'
        . ' maxlength="' . (int) $field['maxLength'] . '"' . $extra . $placeholder . $invalidAttributes . $requiredAttribute . ' aria-describedby="' . adminEscape($describedBy) . '">'
        . $helpHtml
        . $errorHtml
        . $confirmHtml
        . '</div>';
}
