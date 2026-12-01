<?php
/**
 * ==============================================================================
 * 🚀 CueRCode - Master Bootstrap / Initialisation File
 * ==============================================================================
 *
 * Path: _includes/bootstrap.php
 *
 * This file is the single entry point for initialising the CueRCode application.
 * It loads all required components in the correct order: autoloader, database,
 * functions, error handlers, and configuration.
 *
 * Every PHP entry point (index.php, API router, etc.) should include this file
 * first via: require_once __DIR__ . '/../_includes/bootstrap.php';
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 1
 * @see         https://www.php.net/manual/en/function.require-once.php
 */

// ==============================================================================
// 🚫 Direct access protection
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

// ==============================================================================
// ⏱️ Record request start time for performance monitoring
// ==============================================================================
if (!defined('CUERCODE_REQUEST_START')) {
    if (isset($_SERVER['REQUEST_TIME_FLOAT'])) {
        $requestStart = $_SERVER['REQUEST_TIME_FLOAT'];
    } else {
        $requestStart = microtime(true);
    }
    define('CUERCODE_REQUEST_START', $requestStart);
}

// ==============================================================================
// 📂 Define Path Constants
// ==============================================================================
// All paths use DIRECTORY_SEPARATOR for platform neutrality.
// @see https://www.php.net/manual/en/language.constants.predefined.php
// ==============================================================================

/** @var string Directory separator shorthand */
$ds = DIRECTORY_SEPARATOR;

/**
 * @var string CueRCode site root directory
 * This file is at: CueRCode/_includes/bootstrap.php
 * Site root is:     CueRCode/
 */
if (!defined('CUERCODE_SITE_ROOT')) {
    define('CUERCODE_SITE_ROOT', dirname(__DIR__) . $ds);
}

/**
 * @var string Server-wide root directory (parent of CueRCode/)
 */
if (!defined('CUERCODE_SERVER_ROOT')) {
    define('CUERCODE_SERVER_ROOT', dirname(__DIR__, 2) . $ds);
}

/**
 * @var string Public HTML root directory
 */
if (!defined('CUERCODE_PUBLIC_ROOT')) {
    define('CUERCODE_PUBLIC_ROOT', CUERCODE_SITE_ROOT . 'public_html' . $ds);
}

/**
 * @var string Site-specific includes directory
 */
if (!defined('CUERCODE_INCLUDES_DIR')) {
    define('CUERCODE_INCLUDES_DIR', CUERCODE_SITE_ROOT . '_includes' . $ds);
}

/**
 * @var string Site-specific functions directory
 */
if (!defined('CUERCODE_FUNCTIONS_DIR')) {
    define('CUERCODE_FUNCTIONS_DIR', CUERCODE_SITE_ROOT . '_functions' . $ds);
}

/**
 * @var string Site-specific libraries directory
 */
if (!defined('CUERCODE_LIBRARIES_DIR')) {
    define('CUERCODE_LIBRARIES_DIR', CUERCODE_SITE_ROOT . '_libraries' . $ds);
}

/**
 * @var string The stored-pictures folder (decision 0080, #210): on the server
 *             the ONE folder every copy shares, <service folder>/_uploads/;
 *             elsewhere (a developer's checkout) the site's own _uploads/, as
 *             before. Worked out by uploadsRootFor() (_functions/fn_uploads.php,
 *             pure on loading), never from anything in the request.
 */
require_once CUERCODE_FUNCTIONS_DIR . 'fn_uploads.php';
if (!defined('CUERCODE_UPLOADS_DIR')) {
    define('CUERCODE_UPLOADS_DIR', uploadsRootFor(CUERCODE_SITE_ROOT));
}

// ==============================================================================
// 📦 Step 1: Load Third-Party Library Autoloader
// ==============================================================================
// The custom PSR-4 autoloader replaces Composer's vendor/autoload.php.
// This must be loaded FIRST so that library classes are available to all functions.
// @see https://www.php-fig.org/psr/psr-4/
// ==============================================================================

$autoloaderPath = CUERCODE_LIBRARIES_DIR . 'autoload.php';

if (file_exists($autoloaderPath)) {
    require_once $autoloaderPath;
} else {
    // ⚠️ Autoloader not found - log warning but continue
    // (the application can still function for basic operations without QR libraries)
    error_log(
        'CueRCode WARNING: Library autoloader not found at: ' . $autoloaderPath
        . '. QR code generation will not be available.'
    );
}

// ==============================================================================
// 🗄️ Step 2: Load Database Connection
// ==============================================================================
// Provides getDB() and dbQuery() functions for all database operations.
// @see https://www.php.net/manual/en/book.mysqli.php
// ==============================================================================

$dbConnectPath = CUERCODE_INCLUDES_DIR . 'db_connect.php';

if (file_exists($dbConnectPath)) {
    require_once $dbConnectPath;
} else {
    error_log('CueRCode CRITICAL: Database connection file not found at: ' . $dbConnectPath);
    // Cannot proceed without database connection capabilities
    if (php_sapi_name() !== 'cli') {
        header('HTTP/1.1 503 Service Unavailable');

        // 🛟 Show the small self-contained fallback page (inline CSS only, no
        // database or config needed). The real reason is in the error_log()
        // line above, never on screen. If the helper cannot load, a minimal
        // inline page is printed instead.
        $fallbackHelper = CUERCODE_INCLUDES_DIR . 'fallback_page.php';
        if (is_file($fallbackHelper)) {
            require_once $fallbackHelper;
        }

        if (function_exists('cuercodeFallbackPageHtml')) {
            echo cuercodeFallbackPageHtml(
                'Technical problem',
                'We\'re having a technical problem',
                'Please try again in a few minutes.'
            );
        } else {
            echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>Technical problem | CueRCode</title></head>'
                . '<body><h1>We\'re having a technical problem</h1>'
                . '<p>Please try again in a few minutes.</p>'
                . '<p><a href="/">Go to the CueRCode home page</a></p>'
                . '<p>If this keeps happening, email <a href="mailto:hello@cuercode.net">hello@cuercode.net</a>.</p>'
                . '</body></html>';
        }
    }
    exit(1);
}

// ==============================================================================
// ⚙️ Step 3: Load Function Files
// ==============================================================================
// Functions are loaded in dependency order:
// 0. Log masking (no dependencies - #126)
// 1. Encryption (needed by config)
// 2. Config (needed by most other functions)
// 3. Error handler (needs config for debug mode check)
// 4. Activity log, debug, validation, response, CSRF (independent)
// @see https://www.php.net/manual/en/function.require-once.php
// ==============================================================================

// 📋 Function files to load (in dependency order)
$functionFiles = [
    // 🙈 #126: hides email addresses in text before it is written to PHP's
    //    error log. It has no dependencies, so it loads first. fn_error_handler.php,
    //    fn_activity_log.php and fn_email.php ALSO require_once it themselves,
    //    because each can be loaded without this file (the cron runner loads
    //    fn_email.php before bootstrap; the tests load single files). require_once
    //    resolves the real path, so the repeat loads do nothing.
    'fn_log_mask.php',
    // 🔀 #151: cuercodeClampInt() and other version helpers. No dependencies, so it
    //    loads early; the files that use it also require_once it themselves.
    'fn_compat.php',
    // 🏷️ #206 M1: cuercodeAssetUrl() (versioned addresses for the site's own
    //    scripts and styles) and the inline "scripts run" mark. No dependencies.
    'fn_assets.php',
    // 📧 Fourth-round review, Medium 1: emailExactMatchSql(), the one rule for
    //    finding an email address in the database exactly. No dependencies;
    //    the files that use it also require_once it themselves.
    'fn_email_match.php',
    // 🌍 Decision 0014: getClientIP() - the visitor's address, trusting
    //    Cloudflare's header only from Cloudflare's own ranges and other
    //    forwarders only when listed in trusted_proxy_ips. Loaded on EVERY page
    //    (it used to live only in the API's fn_api_auth.php, so sign-in,
    //    forgot password and the logs silently used REMOTE_ADDR). No
    //    dependencies at load time; it reads the setting only when called.
    'fn_client_ip.php',
    // 🏷️ #210 P1: siteCopyCurrent() - which copy of the site this is (live,
    //    alpha, beta, rc or unknown), from the copy's folder name or marker
    //    file, never from the request. No dependencies; loaded before the
    //    email functions because the page-shutdown sending asks it.
    'fn_site_copy.php',
    'fn_encryption.php',     // 🔐 Encryption utilities (no dependencies)
    'fn_config.php',         // ⚙️ Configuration manager (depends on encryption)
    'fn_error_handler.php',  // 🚨 Error/exception handling (depends on config for debug mode)
    'fn_activity_log.php',   // 📊 Activity logging
    'fn_debug.php',          // 🐛 Debug mode utilities
    'fn_validation.php',     // ✅ Input validation
    'fn_response.php',       // 📤 Response formatting
    'fn_csrf.php',           // 🛡️ CSRF protection
    // 🔐 Epic E3 stage 2b (#52/#12/#14/#23/#24): the auth engine is promoted
    //    from "API-router-only" to a GLOBAL bootstrap include so that EVERY
    //    page - not just the JSON API - can call currentUser()/requireAuth()
    //    for the site-wide navbar user indicator (header.php, §11.4) without
    //    each page having to remember its own require_once boilerplate. The
    //    API router's own $apiFunctionFiles list still requires these three
    //    explicitly too; require_once de-duplicates by resolved path, so that
    //    is a harmless no-op, not a double-include.
    'fn_password.php',      // 🔑 Argon2id hashing (fn_auth.php depends on this)
    // 📧 queueEmail() - fn_auth.php's registerUser()/requestPasswordReset()
    // both call queueEmail() (function_exists()-guarded, fails open if
    // absent). This MUST be loaded globally (not just by the API router)
    // because register/index.php and forgot-password/index.php's own no-JS
    // <form> POST handling calls those SAME engine functions directly - a
    // bug caught during this stage's scratch-DB verification: without this,
    // the no-JS registration path silently created the account but never
    // queued a verification email (queueEmail() was undefined on that page).
    // It also provides the email queue runner functions (#112) used by
    // _includes/cron/process_email_queue.php and by Step 7 below.
    'fn_email.php',
    'fn_auth.php',           // 🔐 currentUser()/requireAuth()/session engine (Epic E3)
    'fn_features.php',       // 💳 planForUser()/limitFor()/featureEnabled() (Epic E4 framework, used by the account dashboard + generator "Save" gating)
    // 🔐 Epic E2 (#55/#19/#20/#28): the OIDC/OAuth2 SSO client engine is a
    // GLOBAL bootstrap include (not just an API-router file) so that
    // login/index.php, register/index.php, and account/index.php can all
    // call ssoProviderIsUsable()/ssoProviderUiMeta() to decide whether to
    // render a provider's "Sign in with ..." button - every provider is
    // INERT by default (sso_enabled + sso_<provider>_enabled both seed 0),
    // so loading this file globally attempts zero outbound network calls.
    'fn_oauth.php',
    // 🤖 #163 (decision 0024): the human check (Turnstile, reCAPTCHA or
    // hCaptcha) for the sign-up, sign-in, forgot-password and new-link forms,
    // and the privacy page's "which provider" wording. Loaded after
    // fn_oauth.php (it reuses oauthApplyCurlSafety()). Off until a Global
    // Admin enters a provider's keys, so loading it makes no outbound call.
    'fn_human_check.php',
    // ✉️ #163 (decision 0038): the email-confirmed route for visitors without
    // JavaScript (strict limits; the email sign-in link). Loaded after
    // fn_human_check.php and fn_auth.php, whose functions it uses.
    'fn_no_script_route.php',
    // 🧪 #210 P8: test accounts, testers and the test-site gate (Step 4b).
    //    Pure on loading; fn_site_copy_values.php loads it too.
    'fn_site_copy_accounts.php',
];

foreach ($functionFiles as $functionFile) {
    $filePath = CUERCODE_FUNCTIONS_DIR . $functionFile;

    if (file_exists($filePath)) {
        require_once $filePath;
    } else {
        // ⚠️ Log missing function file but continue
        // Some functions may not be critical for all operations
        error_log('CueRCode WARNING: Function file not found: ' . $filePath);
    }
}

// ==============================================================================
// 🍪 Step 4: Configure Session
// ==============================================================================
// Start PHP session with secure settings.
// Session must be started before CSRF token generation and user authentication.
// @see https://www.php.net/manual/en/session.security.ini.php
// @see https://www.php.net/manual/en/function.session-start.php
// ==============================================================================

// 🧰 #216: the set-up wizard (public_html/install/index.php) loads the
//    application only once the database it set up exists, and keeps its OWN
//    session (its own cookie name, path and lifetime, setupWizardStartSession(),
//    fn_setup_wizard.php) and its own access rules (the one-time setup key).
//    It defines CUERCODE_SETUP_WIZARD before loading this file, so the site's
//    session, the test-site gate and the page-end email sending are left to
//    it. No other file defines that constant (a test checks this).
$bootstrapForSetupWizard = defined('CUERCODE_SETUP_WIZARD');

if (session_status() === PHP_SESSION_NONE && php_sapi_name() !== 'cli' && !$bootstrapForSetupWizard) {
    // 🔧 Configure session parameters before starting
    // @see https://www.php.net/manual/en/function.session-set-cookie-params.php
    $sessionLifetime = 3600; // Default 1 hour

    // Try to get session lifetime from config (if config is loaded)
    if (function_exists('getConfig')) {
        try {
            $configLifetime = getConfig('session_lifetime', 3600);
            if (is_numeric($configLifetime) && (int) $configLifetime > 0) {
                $sessionLifetime = (int) $configLifetime;
            }
        } catch (\Throwable $e) {
            // Config not yet available (e.g., during installation) - use default
        }
    }

    // 🔒 Strict session mode + cookies-only sessions, set in PHP itself (#151).
    //    PHP 8.6 turns strict mode on by default; 8.4 and 8.5 do not. The
    //    `php_value` lines in public_html/.htaccess are skipped when PHP runs
    //    under FastCGI (the usual Dreamhost set-up), so the .htaccess copy alone
    //    cannot be relied on. ini_set() must run BEFORE session_start().
    //    - use_strict_mode: PHP refuses a session ID it did not issue, which
    //      blocks session fixation.
    //    - use_only_cookies: the session ID is never accepted from the URL.
    // @see https://www.php.net/manual/en/session.configuration.php
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    // 🍪 Set session cookie parameters
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $isSecure = true;
    } else {
        $isSecure = false;
    }
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'domain'   => '',       // Current domain
        'secure'   => $isSecure,
        'httponly'  => true,     // Prevent JavaScript access to session cookie
        'samesite' => 'Lax',    // CSRF protection: Lax allows top-level GET navigations
    ]);

    // 🔑 Set session name (avoid default PHPSESSID which reveals PHP usage).
    //    #210 P6: each copy of the site has its own name - live keeps
    //    CUERCODE_SID exactly as before; a test site uses CUERCODE_SID_ALPHA
    //    (and so on, with "__Host-" in front over HTTPS), so the copies' sign-ins
    //    never mix (siteCopySessionCookieName(), fn_site_copy.php).
    $sessionCopy = 'unknown';
    if (function_exists('siteCopyCurrent')) {
        $sessionCopy = siteCopyCurrent();
    }
    if (function_exists('siteCopySessionCookieName')) {
        session_name(siteCopySessionCookieName($sessionCopy, $isSecure));
    } else {
        session_name('CUERCODE_SID');
    }

    // 🚫 Fourth-round review, Medium 2: every page is sent with "Cache-Control:
    //    no-store" (PHP's "nocache" setting), so no browser, and not the
    //    offline worker (sw.js mayKeepCopy()), keeps a copy of a page that can
    //    hold a signed-in person's details or a one-time security token. It is
    //    PHP's own default, set here so a host's php.ini cannot change it.
    // @see https://www.php.net/manual/en/function.session-cache-limiter.php
    session_cache_limiter('nocache');

    // ▶️ Start the session
    session_start();
}

// ==============================================================================
// 🚪 Step 4b: the test-site gate (#210 P8, decisions 0073 and 0077)
// ==============================================================================
// On a test copy (alpha, beta, rc) only Global Admins and the people ticked
// for that test site get past this point; anyone else sees the sign-in pages
// only. Every page, the API, downloads, the report page and redirects load
// this file, so all of them are covered. It does nothing on live, on an
// unknown copy (decisions 0085, 0086) and on the command line, except that
// an unknown copy showing any sign of being a test copy is closed to
// everyone. It fails closed (siteCopyTesterGate(), fn_site_copy_accounts.php).
// The upload lets visitors reach a test copy's PHP pages only because of
// this gate (tools/deploy/sftp-deploy.sh checks the program has it).
// ==============================================================================
if (php_sapi_name() !== 'cli' && function_exists('siteCopyTesterGate') && !$bootstrapForSetupWizard) {
    siteCopyTesterGate();
}

// ==============================================================================
// 🌍 Step 5: Set Timezone
// ==============================================================================
// Load timezone from configuration or default to UTC.
// @see https://www.php.net/manual/en/function.date-default-timezone-set.php
// @see https://www.php.net/manual/en/timezones.php
// ==============================================================================

$timezone = 'UTC';

if (function_exists('getConfig')) {
    try {
        $configTimezone = getConfig('site_timezone', 'UTC');
        if (!empty($configTimezone)) {
            $timezone = $configTimezone;
        }
    } catch (\Throwable $e) {
        // Config not available - use default UTC
    }
}

date_default_timezone_set($timezone);

// ==============================================================================
// 🐘 Step 6: Configure PHP Error Reporting
// ==============================================================================
// In debug mode: show all errors. In production: log only, don't display.
// The custom error handler (fn_error_handler.php) logs everything to tblErrorLog.
// @see https://www.php.net/manual/en/function.error-reporting.php
// ==============================================================================

// 📊 Always report all errors (the handler decides what to display vs log)
error_reporting(E_ALL);

// 🐛 Check debug mode and set display_errors accordingly
if (function_exists('isDebugMode') && isDebugMode()) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// 📝 Always enable error logging
ini_set('log_errors', '1');

// ==============================================================================
// 📬 Step 7: Optional page-shutdown email sending (OFF by default, #112)
// ==============================================================================
// The dependable way to send queued emails is the command-line runner
// _includes/cron/process_email_queue.php, run by a DreamHost cron job every
// minute. This hook is a FALLBACK for hosts without cron: when the owner sets
// BOTH `email_queue_autoprocess` and `email_enabled` to 1, it sends up to 2
// queued emails at the end of a page request.
//
// 🔌 WHY it is wired in here: before #112 nothing called it, so setting
//    email_queue_autoprocess to 1 silently did nothing - a documented switch
//    that does nothing is the worst kind of failure.
// 🚫 WHY it is still OFF by default: it adds work to ordinary page visits,
//    only runs when people visit (so retries stall on a quiet site), and on a
//    server without fastcgi_finish_request() the visitor waits while emails
//    send. When off it costs one cached settings read per request.
// 🌐 WHY web requests only: command-line scripts (including the cron runner
//    itself) must never pick up extra work from a shutdown hook.
// It is safe alongside cron: both use the same locked, duplicate-proof batch.
// @see fn_email.php - maybeProcessEmailQueueOnShutdown()
// ==============================================================================

if (php_sapi_name() !== 'cli' && function_exists('maybeProcessEmailQueueOnShutdown') && !$bootstrapForSetupWizard) {
    maybeProcessEmailQueueOnShutdown();
}

// ==============================================================================
// ✅ Bootstrap Complete
// ==============================================================================
// The application is now fully initialised with:
//   - Library autoloader registered (chillerlan/php-qrcode, FPDF)
//   - Database connection available via getDB() and dbQuery()
//   - All function files loaded (config, encryption, error handling, etc.)
//   - Session started with secure settings
//   - Timezone configured
//   - Error reporting configured
//   - Optional page-shutdown email sending registered (only when switched on, #112)
//
// Entry points can now use any function or class from the application.
// ==============================================================================
