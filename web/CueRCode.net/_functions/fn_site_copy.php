<?php
/**
 * ==============================================================================
 * 🏷️ CueRCode - Which copy of the site is this? (#210 P1)
 * ==============================================================================
 *
 * Path: _functions/fn_site_copy.php
 *
 * The live site and the test sites (alpha, beta and release-candidate "rc")
 * are separate full copies of the program on the server, side by side in one
 * service folder (decisions 0071 and 0081), and they share the live database
 * (decision 0072). Anything that must behave differently on a test copy asks
 * this file which copy it is running in. There are five answers:
 *
 *   'live', 'alpha', 'beta', 'rc'  - a copy that knows what it is;
 *   'unknown'                      - it cannot tell, so it acts as safely as
 *                                    it can (decision 0085): it shows pages
 *                                    with live's values, but uses none of
 *                                    live's own addresses, keys or switches,
 *                                    sends no email, takes no payments,
 *                                    calls no outside service, runs no
 *                                    timed jobs and saves no settings.
 *
 * 🧭 HOW THE ANSWER IS WORKED OUT (in this order):
 *   1. The copy's folder name. Each copy is uploaded into a folder named after
 *      it (<service folder>/live/, /alpha/, /beta/, /rc/), and this file sits
 *      at <copy>/CueRCode.net/_functions/, so the copy folder is two levels up.
 *   2. Otherwise the marker file <copy>/.cuercode-copy, whose first line is the
 *      copy's name. The upload writes it into every copy, so it also helps if a
 *      copy folder is ever renamed.
 *   3. Otherwise (a developer's own checkout, whose folder is called "web"),
 *      the environment variable CUERCODE_DEV_SITE_COPY, but ONLY for PHP's
 *      command line and its built-in development web server (php -S). The
 *      test runners set it to 'live'. DreamHost never runs PHP that way for a
 *      web page, so it can never decide a server copy's identity.
 *   Nothing found means 'unknown'.
 *
 * 🔍 CROSS-CHECKS that turn any answer into 'unknown':
 *   - the folder name and the marker file name different copies;
 *   - the marker file exists but does not hold a copy name (round 27 L1:
 *     capitals and a byte-order mark do not matter, and an EMPTY marker is
 *     ignored when the folder name is a copy name);
 *   - a cron line starts with CUERCODE_SITE_COPY=<copy> (command line only)
 *     naming a different copy, or something that is not a copy name;
 *   - the credentials file (_auth_keys/auth_creds.php) defines the constant
 *     CUERCODE_SITE_COPY naming a different copy, or not a copy name.
 *   Both declarations are optional. Where present they catch a cron line or a
 *   credentials file pointed at the wrong copy.
 *
 * 🚫 NEVER FROM THE REQUEST: no part of a web request (headers, address,
 *    host name, query) is ever read. A visitor must not be able to choose
 *    which copy the code believes it is.
 *
 * 🧪 Tests call siteCopyWorkOut() with a throwaway folder and their own
 *    declarations, and pass 'siteCopy' to the functions that ask.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P1)
 * @see         .claude/plans/test-copies-plan.md
 * @see         docs/decisions/0071-alpha-and-beta-get-full-separate-program-copies.md
 * @see         docs/decisions/0072-test-copies-share-the-live-database.md
 * @see         docs/decisions/0073-test-sites-keep-own-values-as-go2my-link-does.md
 * @see         tools/deploy/sftp-deploy.sh - writes the marker file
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

// ==============================================================================
// 📌 Constants
// ==============================================================================

/** 🏷️ The answer when a copy cannot tell which copy it is. */
if (!defined('CUERCODE_SITE_COPY_UNKNOWN')) {
    define('CUERCODE_SITE_COPY_UNKNOWN', 'unknown');
}

/** 📄 The marker file's name, in the copy folder (written by the upload). */
if (!defined('CUERCODE_SITE_COPY_MARKER_FILE')) {
    define('CUERCODE_SITE_COPY_MARKER_FILE', '.cuercode-copy');
}

/** 📏 The most of the marker file that is ever read (it holds one short word). */
if (!defined('CUERCODE_SITE_COPY_MARKER_MAX_BYTES')) {
    define('CUERCODE_SITE_COPY_MARKER_MAX_BYTES', 64);
}

/**
 * 📋 Every copy name (also the folder names on the server).
 *
 * @return array<int, string>
 */
function siteCopyNames(): array
{
    return ['live', 'alpha', 'beta', 'rc'];
}

/**
 * ✅ Is this text exactly one of the copy names? (Lower case, no spaces: the
 *    folders and the marker are written by the upload in exactly that form.)
 *
 * @param string $name The text to check
 * @return bool
 */
function siteCopyNameIsValid(string $name): bool
{
    return in_array($name, siteCopyNames(), true);
}

/**
 * 📄 Read the marker file in a copy folder. Only the first line counts, with
 *    spaces and line endings around it removed. Round 27 L1: a byte-order
 *    mark at the start (some editors add one) is ignored, and capitals do
 *    not matter ("Live" means live), the same as the cron line.
 *
 * @param string $copyRoot The copy folder (with or without a trailing separator)
 * @return array{state: string, name: string} state: 'absent' (no file),
 *         'empty' (a file with nothing on its first line), 'valid' (name is
 *         a copy name) or 'invalid' (unreadable or not a copy name)
 */
function siteCopyReadMarker(string $copyRoot): array
{
    $path = rtrim($copyRoot, '/\\') . DIRECTORY_SEPARATOR . CUERCODE_SITE_COPY_MARKER_FILE;

    // 🔍 A missing file is the normal case in a developer's checkout.
    if (!file_exists($path)) {
        return ['state' => 'absent', 'name' => ''];
    }

    // 🧱 A folder or anything else that is not a readable file is a mistake.
    if (!is_file($path) || !is_readable($path)) {
        return ['state' => 'invalid', 'name' => ''];
    }

    $text = @file_get_contents($path, false, null, 0, CUERCODE_SITE_COPY_MARKER_MAX_BYTES);
    if (!is_string($text)) {
        return ['state' => 'invalid', 'name' => ''];
    }

    $lines = preg_split('/\r\n|\r|\n/', $text);
    $first = '';
    if (is_array($lines) && isset($lines[0])) {
        // 🧾 Round 27 L1: without a UTF-8 byte-order mark, in lower case.
        $first = strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $lines[0])));
    }

    if ($first === '') {
        return ['state' => 'empty', 'name' => ''];
    }

    if (siteCopyNameIsValid($first)) {
        return ['state' => 'valid', 'name' => $first];
    }

    return ['state' => 'invalid', 'name' => ''];
}

/**
 * 🧾 The optional declarations this run makes about its copy.
 *
 *   'cron'        - the environment variable CUERCODE_SITE_COPY, read ONLY on
 *                   the command line (a cron line starting
 *                   CUERCODE_SITE_COPY=live ...). Never read for a web page.
 *   'credentials' - the constant CUERCODE_SITE_COPY, if the credentials file
 *                   defines one.
 * A declaration that is not set is left out. Values are passed on trimmed
 * and in lower case (round 22 L3: a cron line written CUERCODE_SITE_COPY=Live
 * means the live copy, not "unknown"); siteCopyWorkOut() decides whether
 * they agree.
 *
 * @param bool $commandLine True when PHP runs on the command line
 * @return array<string, string>
 */
function siteCopyDeclarations(bool $commandLine): array
{
    $declared = [];

    if ($commandLine) {
        $fromCron = getenv('CUERCODE_SITE_COPY');
        if (is_string($fromCron) && trim($fromCron) !== '') {
            $declared['cron'] = strtolower(trim($fromCron));
        }
    }

    if (defined('CUERCODE_SITE_COPY')) {
        $fromCredentials = constant('CUERCODE_SITE_COPY');
        if (is_string($fromCredentials)) {
            // 📭 An empty value counts as not set, the same as the cron line.
            if (trim($fromCredentials) !== '') {
                $declared['credentials'] = strtolower(trim($fromCredentials));
            }
        } else {
            // 🧱 A number, true/false or a list is never a copy name.
            $declared['credentials'] = '(not text)';
        }
    }

    return $declared;
}

/**
 * 🧠 Work out which copy a folder is. Reads only the marker file in
 *    $copyRoot; everything else is handed in, so tests can try every case.
 *
 * @param string                $copyRoot     The copy folder (on the server <service>/<copy>/; in a checkout, web/)
 * @param array<string, string> $declared     From siteCopyDeclarations()
 * @param string                $devOverride  CUERCODE_DEV_SITE_COPY, or '' when not set or not allowed here
 * @return array{copy: string, reason: string}
 *         reason: 'folder', 'marker', 'developer' (how a known copy was found), or why it is
 *         unknown: 'nothing', 'marker_not_a_copy', 'marker_disagrees', 'developer_not_a_copy',
 *         'cron_disagrees', 'credentials_disagree'
 */
function siteCopyWorkOut(string $copyRoot, array $declared, string $devOverride = ''): array
{
    $unknown = static function (string $reason): array {
        return ['copy' => CUERCODE_SITE_COPY_UNKNOWN, 'reason' => $reason];
    };

    $folderName = basename(rtrim($copyRoot, '/\\'));
    $marker     = siteCopyReadMarker($copyRoot);

    // 🧱 A marker that does not name a copy is a mistake, whatever else says.
    if ($marker['state'] === 'invalid') {
        return $unknown('marker_not_a_copy');
    }

    // 📭 Round 27 L1: an EMPTY marker says nothing, so a correctly named
    //    folder still decides. With no copy folder name it is a mistake.
    if ($marker['state'] === 'empty' && !siteCopyNameIsValid($folderName)) {
        return $unknown('marker_not_a_copy');
    }

    $copy   = '';
    $reason = '';
    if (siteCopyNameIsValid($folderName)) {
        $copy   = $folderName;
        $reason = 'folder';
        // 🔍 The folder and the marker must agree.
        if ($marker['state'] === 'valid' && $marker['name'] !== $folderName) {
            return $unknown('marker_disagrees');
        }
    } elseif ($marker['state'] === 'valid') {
        $copy   = $marker['name'];
        $reason = 'marker';
    } elseif ($devOverride !== '') {
        if (!siteCopyNameIsValid($devOverride)) {
            return $unknown('developer_not_a_copy');
        }
        $copy   = $devOverride;
        $reason = 'developer';
    } else {
        return $unknown('nothing');
    }

    // 🔍 Each optional declaration must name the same copy.
    $words = ['cron' => 'cron_disagrees', 'credentials' => 'credentials_disagree'];
    foreach ($words as $source => $disagreement) {
        if (isset($declared[$source]) && $declared[$source] !== $copy) {
            return $unknown($disagreement);
        }
    }

    return ['copy' => $copy, 'reason' => $reason];
}

/** 🔒 Words the upload writes at the top of a TEST copy's public_html/.htaccess (tools/deploy/sftp-deploy.sh); never in live's. */
if (!defined('CUERCODE_TEST_COPY_LOCK_WORDS')) {
    define('CUERCODE_TEST_COPY_LOCK_WORDS', 'TEST COPY LOCK');
}

/**
 * 🧪 Signs that a copy which cannot tell which copy it is may be a TEST copy
 *    (#210 P8): a test copy that is unsure must stay closed to everyone,
 *    because it shares the live database and its gate cannot tell whose
 *    ticks apply (siteCopyTesterGate(), fn_site_copy_accounts.php). Reads
 *    only files in $copyRoot. Any one sign is enough:
 *
 *   'folder'      - the copy folder is named alpha, beta or rc;
 *   'marker'      - the .cuercode-copy file names a test copy (even one that
 *                   disagrees with the folder);
 *   'cron', 'credentials' - a declaration names a test copy;
 *   'lock'        - the web folder's .htaccess starts with the test-copy
 *                   lock the upload writes into every test copy (so a test
 *                   folder that was renamed AND lost its marker still counts).
 *
 *    A live copy with a broken marker shows none of these and keeps its
 *    pages (decisions 0085 and 0086), and so does a developer's checkout.
 *
 *    🟢 Round 30 M1 (#210): a folder named live shows NO sign, whatever its
 *    marker, a cron line, its credentials file or its .htaccess say. The
 *    owner points the live address at the live folder, so closing it as a
 *    "test site" would take the real site dark and call it a test site, for
 *    nothing more than a copied credentials file or marker. Such a copy is
 *    simply unsure, as decisions 0085 and 0086 describe: its pages show,
 *    the forms that need the human check stay closed, it sends and saves
 *    nothing, and a signed-in Global Admin sees the red warning.
 *
 * @param string                $copyRoot The copy folder (on the server <service>/<copy>/)
 * @param array<string, string> $declared From siteCopyDeclarations()
 * @return array<int, string> The signs found (empty = none)
 */
function siteCopyTestHints(string $copyRoot, array $declared): array
{
    $hints      = [];
    $folderName = basename(rtrim($copyRoot, '/\\'));
    $folder     = strtolower($folderName);

    // 🟢 Round 30 M1: the live folder is never a test copy.
    // 🔠 Round 31 L2 (#217): "the live folder" means exactly the name
    //    siteCopyWorkOut() accepts as live (lower case, as the upload makes
    //    it). The server's file system tells capitals apart, so a folder
    //    named "Live" is not the live folder: it is judged like any other
    //    unsure copy and closes on any sign below. Before, this test ignored
    //    capitals while copy identity did not, so "Live" with a test copy's
    //    declarations was neither known nor closed.
    if ($folderName === 'live') {
        return $hints;
    }

    if (siteCopyIsTest($folder)) {
        $hints[] = 'folder';
    }

    $marker = siteCopyReadMarker($copyRoot);
    if ($marker['state'] === 'valid' && siteCopyIsTest($marker['name'])) {
        $hints[] = 'marker';
    }

    foreach (['cron', 'credentials'] as $source) {
        if (isset($declared[$source]) && siteCopyIsTest($declared[$source])) {
            $hints[] = $source;
        }
    }

    // 🔒 Only the start of the file is read: the upload puts the lock first.
    $htaccess = rtrim($copyRoot, '/\\') . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_file($htaccess) && is_readable($htaccess)) {
        $start = @file_get_contents($htaccess, false, null, 0, 4096);
        if (is_string($start) && str_contains($start, CUERCODE_TEST_COPY_LOCK_WORDS)) {
            $hints[] = 'lock';
        }
    }

    return $hints;
}

/**
 * 🧪 This run's siteCopyTestHints() when the copy cannot tell which copy it
 *    is; always empty for a copy that knows. Worked out once per run.
 *
 * @return array<int, string>
 */
function siteCopyUnknownTestHints(): array
{
    static $hints = null;

    if (is_array($hints)) {
        return $hints;
    }

    $hints = [];
    if (!siteCopyIsKnown(siteCopyCurrent())) {
        $hints = siteCopyTestHints(dirname(__DIR__, 2), siteCopyDeclarations(PHP_SAPI === 'cli'));
    }

    return $hints;
}

/**
 * 🏷️ This copy's identity and how it was found, worked out once per run.
 *
 * @return array{copy: string, reason: string}
 */
function siteCopyDetails(): array
{
    static $details = null;

    if (is_array($details)) {
        return $details;
    }

    // 🖥️ The command line (cron jobs, scripts, tests) and PHP's own
    //    development web server are the only places the developer variable
    //    is read. DreamHost runs web pages through FastCGI, never these.
    $sapi        = PHP_SAPI;
    $commandLine = ($sapi === 'cli');
    $devOverride = '';
    if ($sapi === 'cli' || $sapi === 'cli-server') {
        $fromDeveloper = getenv('CUERCODE_DEV_SITE_COPY');
        if (is_string($fromDeveloper)) {
            $devOverride = trim($fromDeveloper);
        }
    }

    // 📂 This file is <copy>/CueRCode.net/_functions/fn_site_copy.php.
    $details = siteCopyWorkOut(dirname(__DIR__, 2), siteCopyDeclarations($commandLine), $devOverride);

    return $details;
}

/**
 * 🏷️ This copy: 'live', 'alpha', 'beta', 'rc' or 'unknown'.
 *
 * @return string
 */
function siteCopyCurrent(): string
{
    return siteCopyDetails()['copy'];
}

/**
 * ✅ Does this copy know what it is?
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return bool
 */
function siteCopyIsKnown(string $copy): bool
{
    return siteCopyNameIsValid($copy);
}

/**
 * 🧪 Is this one of the test copies (alpha, beta or release-candidate)?
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return bool
 */
function siteCopyIsTest(string $copy): bool
{
    return in_array($copy, ['alpha', 'beta', 'rc'], true);
}

/**
 * ⏱️ May this copy run timed jobs (the cron jobs and the email sending at the
 *    end of a page)? Every copy that knows which copy it is (#210 P5): each
 *    acts only on its OWN rows (upgrade 0042), with its own locks, and only
 *    the live copy runs the jobs that act on everybody's rows (deletions,
 *    keeping-period clean-ups, the monitoring email and the alerts,
 *    siteCopyRunsSharedJobs()). A test copy also needs upgrade 0042 before
 *    it runs anything (siteCopyJobDatabaseRefusal(), fn_site_copy_rows.php,
 *    asked once the database is open). An unknown copy never runs one.
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return bool
 */
function siteCopyMayRunJobs(string $copy): bool
{
    return siteCopyIsKnown($copy);
}

/**
 * 🤝 Does this copy run the jobs that act on EVERY copy's rows: deleting
 *    old records (the keeping periods are shared, decision 0083), the daily
 *    monitoring email and the alerts to the Global Admins, including the
 *    watch on the test copies' own jobs? Only live (#210 P5).
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return bool
 */
function siteCopyRunsSharedJobs(string $copy): bool
{
    return ($copy === 'live');
}

/**
 * 🏷️ A name kept per copy (a lock, a job's "last ran" note, a human-check
 *    health note): the name itself on live, exactly as before, and
 *    "<copy>:<name>" on any other copy, so the copies never share one
 *    (#210 P5, P6). PURE.
 *
 * @param string $name The live name
 * @param string $copy The copy
 * @return string
 */
function siteCopyScopedName(string $name, string $copy): string
{
    if ($copy === 'live') {
        return $name;
    }
    if (!siteCopyIsKnown($copy)) {
        return CUERCODE_SITE_COPY_UNKNOWN . ':' . $name;
    }

    return $copy . ':' . $name;
}

/**
 * 🍪 The name of the session cookie for a copy (#210 P6, plan §D). PURE.
 *
 *   live    → 'CUERCODE_SID', exactly as before (members stay signed in,
 *             and nothing about live's cookie changes);
 *   alpha, beta, rc → 'CUERCODE_SID_ALPHA' and so on, so a test site's
 *             sign-in can never be mistaken for live's, or another test
 *             site's, even if a cookie ever reaches the wrong address;
 *   unknown → 'CUERCODE_SID_UNKNOWN' (never live's).
 *
 *   On a test copy or an unknown copy served over HTTPS the name starts
 *   with "__Host-": browsers then accept the cookie only when it was set by
 *   this exact address, over HTTPS, for the whole site, so no other address
 *   (live's included) can plant one for it. Live keeps its name without the
 *   prefix (changing it would sign every member out).
 *
 * @param string $copy   From siteCopyCurrent() (or a test's value)
 * @param bool   $secure True when the page is served over HTTPS
 * @return string
 */
function siteCopySessionCookieName(string $copy, bool $secure): string
{
    if ($copy === 'live') {
        return 'CUERCODE_SID';
    }

    $suffix = strtoupper(CUERCODE_SITE_COPY_UNKNOWN);
    if (siteCopyIsTest($copy)) {
        $suffix = strtoupper($copy);
    }

    $prefix = '';
    if ($secure) {
        $prefix = '__Host-';
    }

    return $prefix . 'CUERCODE_SID_' . $suffix;
}

/**
 * ⏱️ Why a timed job may not run on this copy: '' = it may, otherwise one
 *    plain sentence for the cron email (see siteCopyMayRunJobs()).
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return string
 */
function siteCopyJobRefusal(string $copy): string
{
    if (siteCopyMayRunJobs($copy)) {
        return '';
    }

    return 'Nothing was run, because ' . siteCopyUnknownAdvice();
}

/**
 * 💾 The notice about saving on this copy: '' on live, otherwise the plain
 *    words the admin pages show (_includes/admin_nav.php). The rules
 *    themselves: settings, siteCopySettingSaveRefusal(); plans and prices,
 *    siteCopyPlansSaveRefusal() and siteCopyPlansLiveOnlyRefusal(); one
 *    person's own limit, siteCopyMemberLimitRefusal() (#210 package B).
 *
 *   - An unknown copy never saves (it cannot tell whose values it would write).
 *   - A test copy saves its own settings, plans and prices (never live's
 *     rows, decision 0073); creating or deleting plans and prices, and
 *     people's own limits (decision 0078), are done on live.
 *
 * @param string|null $copy From siteCopyCurrent(); null = this copy
 * @return string
 */
function siteCopySaveRefusal(?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyCurrent();
    }

    if (!siteCopyIsKnown($copy)) {
        return 'Saving is switched off here: ' . siteCopyUnknownAdvice();
    }

    if (siteCopyIsTest($copy)) {
        return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database. Settings, plans and prices saved here apply to this test site only '
            . '(live\'s are never changed from here), and the stricter of this site\'s limits and live\'s applies. Creating or deleting plans and prices, '
            . 'and one person\'s own limits, are done on the live site (decisions 0073 and 0078).';
    }

    return '';
}

/**
 * 📣 What to do when a copy cannot tell which copy it is, in plain words. It
 *    names CUERCODE_SITE_COPY=live because cron emails and older notes use it.
 *    It is shown in red on every admin page (and to a signed-in Global Admin
 *    at the top of every page, _includes/header.php), in cron emails and in
 *    the logs.
 *
 * @return string
 */
function siteCopyUnknownAdvice(): string
{
    return 'this copy of the site cannot tell which copy it is (live, alpha, beta or rc), so it saves no settings, runs no timed jobs, sends no email, '
        . 'takes no payments and calls no outside service (Go2My.Link, Google, the human check, sign-in providers, PayPal, Microsoft), '
        . 'and the forms that need the human check (signing in, signing up, password reset, abuse reports) are refused unless the human check is switched off (decision 0085). '
        . 'Its folder on the server must be named live, alpha, beta or rc (or hold a .cuercode-copy file naming the copy). '
        . 'A cron line starting CUERCODE_SITE_COPY=live (or alpha, beta, rc), and a define(\'CUERCODE_SITE_COPY\', ...) line in the copy\'s '
        . 'credentials file (_auth_keys/auth_creds.php), must each name that same copy, or be left out. See docs/INSTALL.md, section 1.';
}

/**
 * 📖 Round 30 L5 (#210): the address the API documentation reads the API
 *    description from. PURE.
 *
 *   live (and an unsure copy) - '/api/v1/openapi.json', the file itself,
 *                               exactly as before;
 *   alpha, beta, rc           - '/api/docs/openapi.php', a PHP page that
 *                               sends the same file. A test copy's web
 *                               server refuses every file that is not a
 *                               PHP page or a design file (the testers-only
 *                               lock, tools/deploy/sftp-deploy.sh), so the
 *                               file itself is refused there and the docs
 *                               page was blank; the PHP page runs the
 *                               testers-only gate first, like every page.
 *
 * @param string $copy From siteCopyCurrent() (or a test's value)
 * @return string
 */
function siteCopyApiSpecUrl(string $copy): string
{
    if (siteCopyIsTest($copy)) {
        return '/api/docs/openapi.php';
    }

    return '/api/v1/openapi.json';
}

/**
 * 🔤 A copy's name as people say it.
 *
 * @param string $copy A copy name or 'unknown'
 * @return string
 */
function siteCopyLabel(string $copy): string
{
    $labels = [
        'live'  => 'live',
        'alpha' => 'alpha',
        'beta'  => 'beta',
        'rc'    => 'release-candidate',
    ];

    if (isset($labels[$copy])) {
        return $labels[$copy];
    }

    return 'unknown';
}
