<?php
/**
 * ==============================================================================
 * 📊 CueRCode - The daily dynamic-code monitoring email (WP4g, #170)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_monitor.php
 *
 * WHAT THIS IS (plain English):
 *   Once a day (_includes/cron/dynamic_qr_daily.php) the Global Admins and
 *   the abuse mailbox get one email about the last 24 hours of dynamic codes,
 *   so a person notices abuse even when nobody reports it:
 *     1. new codes and changed destinations (each with its account number);
 *     2. the busiest codes, by their total scans on Go2My.Link;
 *     3. link-safety hits (destinations Google Web Risk listed), codes that
 *        could not be checked, and the daily re-check's result;
 *     4. new abuse reports, how many were counted, the most reported codes
 *        and how many are still open;
 *     5. suspensions, and takedowns Go2My.Link has not confirmed yet;
 *     6. differences between CueRCode and Go2My.Link (lead choice L5): a
 *        link pointing somewhere other than CueRCode's record says, a link
 *        switched off or missing on Go2My.Link. A SUSPENDED code that
 *        Go2My.Link points elsewhere is also marked so the every-minute job
 *        sends its takedown again.
 *   It is sent even when nothing happened ("nothing to report"), so silence
 *   always means the job did not run. At most one email per 20 hours, so a
 *   cron job run twice does not send two (--force sends anyway).
 *
 *   Harmful-looking addresses are written "defanged" (https[:]//example[.]com)
 *   so a mail program does not turn them into links. Owners are named by
 *   account number only, never by email address.
 *
 *   Go2My.Link is only called when this copy of the site knows which copy
 *   it is (siteCopyCurrent(), #210 P1); otherwise the email says the comparison was
 *   skipped and why.
 *
 *   #209 Medium: the comparison is done A FEW CODES AT A TIME - at most
 *   "dynamic_compare_per_run" (10) each minute by the email job and once by
 *   the daily job, within "dynamic_compare_per_day" (500) a day, each run
 *   stopping after 20 seconds - and every call is paced with everything else
 *   (go2mylinkPaceTake(), fn_go2mylink.php), so members are never starved
 *   and no run comes near shared hosting's time limits. Each code keeps what
 *   its comparison found (upgrade 0024), and the daily email reports the
 *   codes compared in the last 24 hours.
 *
 * House rules: full multi-line PHP; MySQLi prepared statements; every SQL
 * name back-quoted. Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4g, #170)
 * @see         _functions/fn_dynamic_qr_takedown.php - the notices, the cron copy rule
 * @see         _includes/cron/dynamic_qr_daily.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $monitorScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $monitorScriptFilename = '';
}
if (basename($monitorScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($monitorScriptFilename);

if (!function_exists('dynamicQrSuspend')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
}
if (!function_exists('abuseReportCategories')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
}
// 📊 WP4d (#167): the comparison keeps each code's scan total for the member page.
if (!function_exists('dynamicQrNoteScanTotal')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
}
// 🧑‍🔧 #209: the codes held for an admin (listed until each is settled).
if (!function_exists('dynamicQrHeldList')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_held.php';
}

// ==============================================================================
// 🔧 Constants
// ==============================================================================

// 📌 #209: CUERCODE_MONITOR_COMPARE_CAP (codes a day, 500), CUERCODE_MONITOR_COMPARE_PER_RUN
//    (codes a run, 10) and their setting keys live in fn_go2mylink.php, so the
//    settings page can name them without loading this file.

/** @var int Seconds one comparison run may take at most (well inside a cron minute on shared hosting). */
if (!defined('CUERCODE_MONITOR_COMPARE_SECONDS')) {
    define('CUERCODE_MONITOR_COMPARE_SECONDS', 20);
}

/** @var int A code is compared again once its last comparison is this many hours old. */
if (!defined('CUERCODE_MONITOR_COMPARE_AGAIN_HOURS')) {
    define('CUERCODE_MONITOR_COMPARE_AGAIN_HOURS', 20);
}

/** @var int The comparison stops after this many look-ups in a row that could not answer. */
if (!defined('CUERCODE_MONITOR_COMPARE_STOP_AFTER')) {
    define('CUERCODE_MONITOR_COMPARE_STOP_AFTER', 3);
}

/** @var int Most lines listed in one section of the email (the rest are counted). */
if (!defined('CUERCODE_MONITOR_SECTION_LINES')) {
    define('CUERCODE_MONITOR_SECTION_LINES', 50);
}

/** @var int Seconds before another daily email may be sent (20 hours). */
if (!defined('CUERCODE_MONITOR_EMAIL_GAP_SECONDS')) {
    define('CUERCODE_MONITOR_EMAIL_GAP_SECONDS', 72000);
}

// ==============================================================================
// 🧠 PURE: what Go2My.Link should show
// ==============================================================================

/**
 * 🎯 Where Go2My.Link should send a code's scans, from CueRCode's record:
 *    the neutral page while it is suspended or switched off, otherwise its
 *    destination. PURE.
 *
 * @param array<string, mixed> $row         tblQRRedirects
 * @param string               $neutralPage dynamicQrUnavailablePageUrl() for this code
 * @return string
 */
function dynamicQrExpectedRemote(array $row, string $neutralPage): string
{
    if (dynamicQrRowIsSuspended($row)) {
        return $neutralPage;
    }
    if ((int) $row['isActive'] !== 1) {
        return $neutralPage;
    }

    return (string) $row['destinationURL'];
}

/**
 * 🔍 Is Go2My.Link's link different from CueRCode's record? '' when they
 *    agree, otherwise the difference in plain words. PURE.
 *
 * @param string $expected dynamicQrExpectedRemote()
 * @param array  $remote   go2mylinkLookupLink()'s data: destinationUrl, isActive
 * @return string
 */
function dynamicQrRemoteDifference(string $expected, array $remote): string
{
    if (isset($remote['isActive']) && $remote['isActive'] === false) {
        return 'switched off on Go2My.Link';
    }
    if (!isset($remote['destinationUrl']) || (string) $remote['destinationUrl'] !== $expected) {
        return 'Go2My.Link sends scans somewhere else';
    }

    return '';
}

/**
 * 🏷️ The word kept on a code (tblQRRedirects.monitorDifference, upgrade
 *    0024) for dynamicQrRemoteDifference()'s words, and back. PURE.
 *
 * @param string $words '' | 'switched off on Go2My.Link' | 'Go2My.Link sends scans somewhere else' | 'missing on Go2My.Link'
 * @return string|null  null (the same) | switched_off | elsewhere | missing
 */
function dynamicQrDifferenceCode(string $words): ?string
{
    $codes = ['switched off on Go2My.Link' => 'switched_off', 'Go2My.Link sends scans somewhere else' => 'elsewhere', 'missing on Go2My.Link' => 'missing'];
    if (isset($codes[$words])) {
        return $codes[$words];
    }

    return null;
}

/**
 * 🗣️ The plain words for a kept difference word. PURE.
 *
 * @param string $code switched_off | elsewhere | missing
 * @return string
 */
function dynamicQrDifferenceWords(string $code): string
{
    $words = ['switched_off' => 'switched off on Go2My.Link', 'elsewhere' => 'Go2My.Link sends scans somewhere else', 'missing' => 'missing on Go2My.Link'];
    if (isset($words[$code])) {
        return $words[$code];
    }

    return 'different on Go2My.Link';
}

/**
 * ⚙️ The two comparison numbers (#209): codes a day and codes a run.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests); null = the site's
 * @return array{perDay: int, perRun: int}
 */
function dynamicQrCompareSettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    $perDay = CUERCODE_MONITOR_COMPARE_CAP;
    $raw = trim(humanCheckText($configGetter(CUERCODE_SETTING_COMPARE_PER_DAY, (string) CUERCODE_MONITOR_COMPARE_CAP)));
    if (preg_match('/^[0-9]{1,6}$/D', $raw) === 1 && (int) $raw <= 100000) {
        $perDay = (int) $raw;
    }
    $perRun = CUERCODE_MONITOR_COMPARE_PER_RUN;
    $raw = trim(humanCheckText($configGetter(CUERCODE_SETTING_COMPARE_PER_RUN, (string) CUERCODE_MONITOR_COMPARE_PER_RUN)));
    if (preg_match('/^[0-9]{1,3}$/D', $raw) === 1 && (int) $raw >= 1 && (int) $raw <= 100) {
        $perRun = (int) $raw;
    }

    return ['perDay' => $perDay, 'perRun' => $perRun];
}

// ==============================================================================
// 🌐 Comparing with Go2My.Link (lead choice L5) and the scan totals
// ==============================================================================

/**
 * 🌐 One comparison run (#209: a few codes at a time): look working and
 *    suspended codes up on Go2My.Link - those not compared in the last 20
 *    hours, the ones compared longest ago first (#183 Low 5) - at most
 *    "dynamic_compare_per_run" (10) a run and "dynamic_compare_per_day"
 *    (500) in any 24 hours, for at most 20 seconds. For each: note what it
 *    found on the code (upgrade 0024), keep its scan total, and mark a
 *    suspended code that Go2My.Link points elsewhere so its takedown is sent
 *    again. Stops after three look-ups in a row that could not answer, and
 *    at once when the calls to Go2My.Link this minute are used up ("paced").
 *    The email job runs it every minute; the daily job once, before its email.
 *
 * @param array<string, mixed> $options 'go2mylink', 'siteCopy' (tests), 'cap' (codes this run), 'timeBudget' (seconds)
 * @return array{ok: bool, skipped: string, compared: int, notCompared: int, stoppedEarly: bool, reason: string,
 *               differences: array<int, array<string, mixed>>, totals: array<int, array<string, mixed>>, resent: int,
 *               paced: bool, timeUp: bool, dayDone: bool}
 */
function dynamicQrCompareWithGo2MyLink(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'compared' => 0, 'notCompared' => 0, 'stoppedEarly' => false, 'reason' => '', 'differences' => [], 'totals' => [], 'resent' => 0,
                'paced' => false, 'timeUp' => false, 'dayDone' => false];

    if (!function_exists('dbQuery')) {
        return $summary;
    }
    if (!dynamicQrUpgrade0008Ready() || !dynamicQrUpgrade0009Ready() || !dynamicQrUpgrade0024Ready()) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }

    $numbers = dynamicQrCompareSettings();
    $cap = $numbers['perRun'];
    if (isset($options['cap']) && is_int($options['cap']) && $options['cap'] > 0) {
        $cap = $options['cap'];
    }
    $budget = CUERCODE_MONITOR_COMPARE_SECONDS;
    if (isset($options['timeBudget']) && is_int($options['timeBudget']) && $options['timeBudget'] > 0) {
        $budget = $options['timeBudget'];
    }

    // 🏷️ #210 P5: this copy's codes only (each copy compares its own, with
    //    its own Go2My.Link details, within its own day's number).
    $ownCopy = siteCopyRowOwnSql();

    try {
        $countStmt = dbQuery(
            "SELECT COUNT(*) AS `total`, COALESCE(SUM(`monitorComparedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)), 0) AS `today` FROM `tblQRRedirects` WHERE `syncState` = 'active' AND " . linkKindSql('editable') . $ownCopy['sql'],
            $ownCopy['types'],
            $ownCopy['params']
        );
        $counts = $countStmt->get_result()->fetch_assoc();
        $countStmt->close();
        $total = (int) $counts['total'];
        $today = (int) $counts['today'];

        // 🔗 #27: the short links of web-link codes are compared as well, but
        //    only with what is left once every dynamic code has had its turn.
        $linksToday = 0;
        if (linkAddressReady()) {
            $linksStmt = dbQuery(
                'SELECT COUNT(*) AS `today` FROM `tblQRRedirects` WHERE `monitorComparedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND ' . linkKindSql('automatic') . $ownCopy['sql'],
                $ownCopy['types'],
                $ownCopy['params']
            );
            $linksToday = (int) $linksStmt->get_result()->fetch_assoc()['today'];
            $linksStmt->close();
        }

        // 🔢 The day's number: what is left of it in the last 24 hours.
        $room = $numbers['perDay'] - $today - $linksToday;
        if ($room < $cap) {
            $cap = $room;
        }
        $rows = [];
        if ($cap > 0) {
            $stmt = dbQuery(
                // 🔍 #183 Low 5: the codes compared longest ago (never: first).
                'SELECT ' . dynamicQrTakedownRowColumns() . " FROM `tblQRRedirects` WHERE `syncState` = 'active' AND " . linkKindSql('editable') . ' '
                . 'AND (`monitorComparedAt` IS NULL OR `monitorComparedAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR))' . $ownCopy['sql'] . ' '
                . 'ORDER BY `monitorComparedAt`, `redirectID` LIMIT ?',
                'i' . $ownCopy['types'] . 'i',
                array_merge([CUERCODE_MONITOR_COMPARE_AGAIN_HOURS], $ownCopy['params'], [$cap])
            );
            $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
            $stmt->close();
        }
        if ($cap > count($rows) && linkAddressReady()) {
            $stmt = dbQuery(
                'SELECT ' . dynamicQrTakedownRowColumns() . " FROM `tblQRRedirects` WHERE `syncState` = 'active' AND `endedAt` IS NULL AND " . linkKindSql('automatic') . ' '
                . 'AND (`monitorComparedAt` IS NULL OR `monitorComparedAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR))' . $ownCopy['sql'] . ' '
                . 'ORDER BY `monitorComparedAt`, `redirectID` LIMIT ?',
                'i' . $ownCopy['types'] . 'i',
                array_merge([CUERCODE_MONITOR_COMPARE_AGAIN_HOURS], $ownCopy['params'], [$cap - count($rows)])
            );
            $rows = array_merge($rows, linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true));
            $stmt->close();
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The comparison with Go2My.Link could not read the codes', get_class($e));
        }
        return $summary;
    }

    $summary['ok']          = true;
    $summary['notCompared'] = max(0, $total - $today);
    $summary['dayDone']     = ($cap <= 0 && $total > $today);
    if ($rows === []) {
        return $summary;
    }

    $copyProblem = dynamicQrCronCopyProblem($options);
    if ($copyProblem !== '') {
        $summary['skipped'] = $copyProblem;
        return $summary;
    }
    $go2Options = dynamicQrGo2Options($options);
    $settings   = go2mylinkSettingsFromOptions($go2Options);
    if ($settings['problem'] !== '') {
        $summary['skipped'] = (string) $settings['problem'];
        return $summary;
    }

    $siteUrl  = (string) humanCheckText(humanCheckSiteConfig('site_url', ''));
    $deadline = microtime(true) + $budget;
    $unansweredInARow = 0;
    $dynamicCompared  = 0;
    foreach ($rows as $index => $row) {
        // ⏱️ #209: never longer than the run's time.
        if ($index > 0 && microtime(true) > $deadline) {
            $summary['timeUp'] = true;
            break;
        }
        // 🔑 Its address cannot be opened here, so there is nothing to compare
        //    with (the error log says so). Dated, so that it waits its turn.
        if (isset($row['addressUnreadable'])) {
            dynamicQrMonitorNoteCompared((int) $row['redirectID']);
            continue;
        }
        $shortCode = (string) $row['shortCode'];
        $lookup    = go2mylinkLookupLink($shortCode, $go2Options);

        if ($lookup['ok'] !== true && $lookup['reason'] !== 'not_found') {
            $summary['reason'] = (string) $lookup['reason'];
            // ⏳ #209: this minute's calls are used up: the rest wait.
            if ($lookup['reason'] === 'paced' || $lookup['reason'] === 'rate_limited') {
                $summary['paced'] = true;
                break;
            }
            $unansweredInARow++;
            if ($unansweredInARow >= CUERCODE_MONITOR_COMPARE_STOP_AFTER) {
                $summary['stoppedEarly'] = true;
                break;
            }
            continue;
        }
        $unansweredInARow = 0;
        $summary['compared']++;
        if (!linkRowIsAutomatic($row)) {
            $dynamicCompared++;
        }

        $difference = 'missing on Go2My.Link';
        $actual     = '';
        if ($lookup['ok'] === true) {
            $actual     = (string) $lookup['data']['destinationUrl'];
            $difference = dynamicQrRemoteDifference(dynamicQrExpectedRemote($row, dynamicQrUnavailablePageUrl($siteUrl, $shortCode)), $lookup['data']);
            // 📊 #212 Info: with the first day a windowed total counts from.
            $summary['totals'][] = ['row' => $row, 'total' => (int) $lookup['data']['clickCount'], 'since' => (string) $lookup['data']['clickCountSince']];
            // 📊 WP4d (#167): kept for "My dynamic codes" (decision 0033).
            dynamicQrNoteScanTotal((int) $row['redirectID'], (int) $lookup['data']['clickCount'], (string) $lookup['data']['clickCountSince']);
        }
        $remote = null;
        if ($difference === 'Go2My.Link sends scans somewhere else') {
            $remote = substr($actual, 0, 2048);
        }
        dynamicQrMonitorNoteCompared((int) $row['redirectID'], dynamicQrDifferenceCode($difference), $remote);

        if ($difference !== '') {
            $summary['differences'][] = ['row' => $row, 'difference' => $difference, 'actual' => $actual];
            // 🔁 A suspended code Go2My.Link points elsewhere: send it again.
            if ($lookup['ok'] === true && $row['suspendedAt'] !== null) {
                dynamicQrMarkSuspensionUnapplied((int) $row['redirectID']);
                $summary['resent']++;
            }
        }
    }

    $summary['notCompared'] = max(0, $total - $today - $dynamicCompared);

    // 📈 The busiest codes first.
    usort($summary['totals'], static function (array $left, array $right): int {
        return $right['total'] <=> $left['total'];
    });
    $summary['totals'] = array_slice($summary['totals'], 0, 10);

    return $summary;
}

/**
 * 🕒 Note that the comparison has just looked a code up (monitorComparedAt,
 *    upgrade 0009; #183 Low 5) and what it found (upgrade 0024; #209).
 *    Best effort.
 *
 * @param int         $redirectId
 * @param string|null $difference null (the same) | switched_off | elsewhere | missing
 * @param string|null $remote     Where Go2My.Link sends scans, when elsewhere
 * @return void
 */
function dynamicQrMonitorNoteCompared(int $redirectId, ?string $difference = null, ?string $remote = null): void
{
    try {
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `monitorComparedAt` = UTC_TIMESTAMP(), `monitorDifference` = ?, `monitorRemoteURL` = ? WHERE `redirectID` = ?',
            'ssi',
            [$difference, linkAddressStoreQuietly($remote, 'compare', $redirectId, null), $redirectId]
        );
        $stmt->close();
        linkAddressForgetUnusedQuietly($redirectId);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A comparison time could not be noted', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🗒️ One comparison run's summary as plain lines for the cron output
 *    (counts and reason words only). PURE.
 *
 * @param array<string, mixed> $summary From dynamicQrCompareWithGo2MyLink()
 * @return array{lines: array<int, string>, problems: array<int, string>}
 */
function dynamicQrCompareLines(array $summary): array
{
    $answer = ['lines' => [], 'problems' => []];

    if ($summary['ok'] !== true) {
        $answer['problems'][] = 'Go2My.Link comparison: the codes could not be read (database problem, see the error log).';
        return $answer;
    }
    if ($summary['skipped'] === 'copy_unknown') {
        $answer['problems'][] = 'Go2My.Link comparison: NOT run, because ' . siteCopyUnknownAdvice();
        return $answer;
    }
    if ($summary['skipped'] !== '' && $summary['skipped'] !== 'upgrade_waiting') {
        $answer['lines'][] = 'Go2My.Link comparison: not run (' . $summary['skipped'] . ').';
        return $answer;
    }
    if ($summary['compared'] > 0 || $summary['differences'] !== []) {
        $answer['lines'][] = 'Go2My.Link comparison: compared ' . (int) $summary['compared'] . ' code(s), ' . count($summary['differences']) . ' difference(s).';
    }
    if ($summary['stoppedEarly'] === true) {
        $answer['problems'][] = 'Go2My.Link comparison: stopped early - Go2My.Link could not answer ' . CUERCODE_MONITOR_COMPARE_STOP_AFTER . ' times in a row (' . (string) $summary['reason'] . ').';
    }
    if ($summary['paced'] === true) {
        $answer['lines'][] = 'Go2My.Link comparison: stopped for now - this minute\'s calls to Go2My.Link are used up (or it asked CueRCode to wait); the rest are compared on later runs.';
    }

    return $answer;
}

// ==============================================================================
// 🗄️ The last 24 hours
// ==============================================================================

/**
 * 🗄️ Rows for one section of the report (an empty list when it cannot be read).
 *
 * @param string $sql
 * @param string $types
 * @param array  $params
 * @return array<int, array<string, mixed>>|null Null on a database problem
 */
function dynamicQrMonitorRows(string $sql, string $types = '', array $params = []): ?array
{
    try {
        $stmt = dbQuery($sql, $types, $params);
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL', 'previousDestinationURL', 'monitorRemoteURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The daily dynamic-code report could not read a section', get_class($e));
        }
        return null;
    }

    return $rows;
}

/**
 * ✂️ At most CUERCODE_MONITOR_SECTION_LINES lines, and a last line counting
 *    the rest. PURE.
 *
 * @param array<int, string|array<string, mixed>> $lines
 * @return array<int, string|array<string, mixed>>
 */
function dynamicQrMonitorTrim(array $lines): array
{
    if (count($lines) <= CUERCODE_MONITOR_SECTION_LINES) {
        return $lines;
    }

    $shown   = array_slice($lines, 0, CUERCODE_MONITOR_SECTION_LINES);
    $shown[] = '... and ' . (count($lines) - CUERCODE_MONITOR_SECTION_LINES) . ' more (see /admin/abuse/ and the database).';

    return $shown;
}

/**
 * 🏷️ The daily email's subject, naming the copy of the site (eighth-round
 *    review, Info 3, #183): a test copy's email goes to the same abuse
 *    mailbox by default, so it must never look like live's. PURE.
 *
 * @param string $siteCopy siteCopyCurrent(): live, alpha, beta, rc, or 'unknown' (#210 P1)
 * @param int    $now      Unix time
 * @return string
 */
function dynamicQrMonitorSubject(string $siteCopy, int $now): string
{
    $copyWords = 'copy NOT known';
    if (siteCopyIsKnown($siteCopy)) {
        $copyWords = $siteCopy . ' copy';
    }

    return 'CueRCode daily dynamic-code report - ' . $copyWords . ' (' . gmdate('j M Y', $now) . ')';
}

/**
 * 📊 Everything the daily email says, as sections of lines. #225: a line that
 *    shows a web address holds only a record's number (dynamicQrAddressLine());
 *    emailLinkLineText() turns it into words when the email is made.
 *
 * @param array<string, mixed> $runs 'recheck' (dynamicQrRecheckAllDue()), 'compare'
 *                                   (dynamicQrCompareWithGo2MyLink()), 'copy' ('' or 'copy_unknown'),
 *                                   'siteCopy' (tests; otherwise read from the cron line)
 * @return array{ok: bool, subject: string, lines: array<int, string>, sections: array<int, array{title: string, lines: array<int, string|array<string, mixed>>}>}
 */
function dynamicQrMonitorReport(array $runs): array
{
    $ok = true;
    $sections = [];

    // 🆕 1. New codes and changed destinations.
    $new = dynamicQrMonitorRows(
        'SELECT `redirectID`, `shortCode`, `ownerUserID`, `syncState` FROM `tblQRRedirects` '
        . "WHERE `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND `syncState` <> 'failed' AND " . linkKindSql('editable') . ' ORDER BY `redirectID`'
    );
    $lines = [];
    if ($new === null) {
        $ok = false;
        $lines[] = 'Could not be read (see the error log).';
    } else {
        foreach ($new as $row) {
            $lines[] = dynamicQrDestinationLine($row, dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . ', ' . (string) $row['syncState'] . '): ');
        }
    }
    $sections[] = ['title' => 'New dynamic codes in the last 24 hours (' . count((array) $new) . ')', 'lines' => dynamicQrMonitorTrim($lines)];

    $changed = dynamicQrMonitorRows(
        'SELECT `redirectID`, `shortCode`, `ownerUserID` FROM `tblQRRedirects` '
        . 'WHERE `destinationUpdatedAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND ' . linkKindSql('editable') . ' ORDER BY `destinationUpdatedAt`'
    );
    $lines = [];
    if ($changed === null) {
        $ok = false;
        $lines[] = 'Could not be read (see the error log).';
    } else {
        foreach ($changed as $row) {
            $lines[] = dynamicQrAddressLine(dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . '): from ', ['code_before', (int) $row['redirectID']], ' to ', ['code', (int) $row['redirectID']]);
        }
    }
    $sections[] = ['title' => 'Destinations changed in the last 24 hours (' . count((array) $changed) . ')', 'lines' => dynamicQrMonitorTrim($lines)];

    // 🔗 #27: web-link codes are counted, not listed: there can be hundreds.
    if (linkAddressReady()) {
        $links = dynamicQrMonitorRows(
            "SELECT COUNT(*) AS `made`, COALESCE(SUM(`ownerUserID` IS NULL), 0) AS `byVisitors`, "
            . "(SELECT COUNT(*) FROM `tblQRRedirects` WHERE `syncState` = 'active' AND `endedAt` IS NULL AND " . linkKindSql('automatic') . ') AS `working`, '
            . '(SELECT COUNT(*) FROM `tblQRRedirects` WHERE `endedAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND ' . linkKindSql('automatic') . ') AS `ended`, '
            . '(SELECT COUNT(*) FROM `tblQRRedirects` WHERE `endedAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) AND `endAppliedAt` IS NULL AND ' . linkKindSql('automatic') . ') AS `stuck` '
            . "FROM `tblQRRedirects` WHERE `createdAt` >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND `syncState` = 'active' AND " . linkKindSql('automatic')
        );
        if ($links === null) {
            $ok = false;
            $sections[] = ['title' => 'Short links of web-link codes', 'lines' => ['Could not be read (see the error log).']];
        } elseif ((int) $links[0]['working'] + (int) $links[0]['made'] + (int) $links[0]['ended'] + (int) $links[0]['stuck'] > 0) {
            $lines = [
                (int) $links[0]['made'] . ' made in the last 24 hours, ' . (int) $links[0]['byVisitors'] . ' of them by visitors without an account; ' . (int) $links[0]['ended'] . ' ended.',
                number_format((int) $links[0]['working']) . ' work now.',
            ];
            if ((int) $links[0]['stuck'] > 0) {
                $lines[] = (int) $links[0]['stuck'] . ' ended more than a day ago but Go2My.Link has not confirmed it, so they may still lead to their address. They are tried again by themselves; look at the error log if this number does not go down.';
            }
            $sections[] = ['title' => 'Short links of web-link codes', 'lines' => $lines];
        }
    }

    // 📈 2. The busiest codes (Go2My.Link's totals). #209: the comparison
    //    now runs a few codes each minute, so the totals kept on the codes
    //    are read here (upgrade 0010), not only this run's.
    $compare = $runs['compare'];
    $lines = [];
    $busiest = null;
    if (dynamicQrUpgrade0010Ready()) {
        $sinceColumn = 'NULL AS `scanTotalSince`';
        if (dynamicQrUpgrade0025Ready()) {
            $sinceColumn = '`scanTotalSince`';
        }
        $busiest = dynamicQrMonitorRows(
            'SELECT `shortCode`, `ownerUserID`, `scanTotal`, ' . $sinceColumn . " FROM `tblQRRedirects` WHERE `syncState` = 'active' AND `scanTotal` IS NOT NULL AND " . linkKindSql('editable') . ' '
            . 'ORDER BY `scanTotal` DESC, `redirectID` LIMIT 10'
        );
    }
    if ($busiest === null) {
        $busiest = [];
        foreach ($compare['totals'] as $item) {
            // 📊 #212 Info: a windowed total read just now keeps its first day
            //    (it was shown as an all-time total).
            $since = null;
            if (isset($item['since']) && $item['since'] !== '') {
                $since = $item['since'];
            }
            $busiest[] = ['shortCode' => $item['row']['shortCode'], 'ownerUserID' => $item['row']['ownerUserID'], 'scanTotal' => $item['total'], 'scanTotalSince' => $since];
        }
    }
    $windowed = 0;
    foreach ($busiest as $item) {
        // 📊 #209 M2: a windowed total says which days it counts.
        $span = ' scans in all';
        if (isset($item['scanTotalSince']) && $item['scanTotalSince'] !== null && (string) $item['scanTotalSince'] !== '') {
            $span = ' scans since ' . substr((string) $item['scanTotalSince'], 0, 10) . ' (Go2My.Link counts only that window)';
            $windowed++;
        }
        $lines[] = dynamicQrPrintedAddress($item) . ' (' . linkRowOwnerWords($item) . '): ' . number_format((int) $item['scanTotal']) . $span;
    }
    // 📊 #212 Info: totals over different spans are listed together, so say
    //    that the order is only a rough guide when they are mixed.
    if ($windowed > 0 && $windowed < count($busiest)) {
        $lines[] = 'Some totals above count only recent scans ("since") and others every scan, so they are not counted over the same days: the order is only a rough guide.';
    }
    $sections[] = ['title' => 'Busiest codes (scans counted by Go2My.Link)', 'lines' => $lines];

    // 🛡️ 3. Link safety.
    $hits = dynamicQrMonitorRows(
        'SELECT `h`.`hitID`, `h`.`threatTypes`, `h`.`occasion`, `h`.`userID`, `r`.`shortCode` FROM `tblLinkSafetyHits` AS `h` '
        . 'LEFT JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `h`.`redirectID` WHERE `h`.`createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) ORDER BY `h`.`hitID`'
    );
    $unchecked = dynamicQrMonitorRows(
        "SELECT COUNT(*) AS `c` FROM `tblQRRedirects` /* any kind of link */ WHERE `syncState` = 'active' AND `isActive` = 1 AND `suspendedAt` IS NULL AND (`safetyVerdict` IS NULL OR `safetyVerdict` = 'unchecked')"
    );
    $lines = [];
    if (!urlReputationHasUsableProvider(urlReputationReadSettings())) {
        $lines[] = 'WARNING: no link-safety provider has a key saved, so destinations are NOT being checked. Enter the Google Web Risk key on /admin/settings/.';
    }
    if ($hits === null || $unchecked === null) {
        $ok = false;
        $lines[] = 'Could not be read (see the error log).';
    } else {
        foreach ($hits as $hit) {
            $where = 'a new code that was refused';
            if ($hit['shortCode'] !== null) {
                $where = 'code ' . (string) $hit['shortCode'];
            }
            $account = 'no account';
            if ($hit['userID'] !== null) {
                $account = 'account ' . (int) $hit['userID'];
            }
            $lines[] = dynamicQrAddressLine((string) $hit['occasion'] . ', ' . $where . ' (' . $account . '): ', ['hit', (int) $hit['hitID']], ' listed for ' . dynamicQrThreatWords(explode(',', (string) $hit['threatTypes'])));
        }
        $lines[] = (int) $unchecked[0]['c'] . ' code(s) in use could not be checked yet (they are checked again daily).';
    }
    foreach (dynamicQrRecheckLines($runs['recheck']) as $recheckLine) {
        $lines[] = $recheckLine;
    }
    // 🔢 #185: today's use of the daily cap (decision 0052) and what waits.
    if (!function_exists('linkCheckStatusLines')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }
    foreach (linkCheckStatusLines() as $statusLine) {
        $lines[] = $statusLine;
    }
    $sections[] = ['title' => 'Link-safety check (' . count((array) $hits) . ' harmful destination(s) found)', 'lines' => $lines];

    // 📣 4. Abuse reports.
    $reports = dynamicQrMonitorRows(
        'SELECT COUNT(*) AS `total`, COALESCE(SUM(`countedForSuspension`), 0) AS `counted`, COUNT(DISTINCT `shortCode`) AS `codes` FROM `tblAbuseReports` '
        . 'WHERE `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)'
    );
    $mostReported = dynamicQrMonitorRows(
        'SELECT `shortCode`, COUNT(*) AS `reports` FROM `tblAbuseReports` WHERE `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) '
        . 'GROUP BY `shortCode` ORDER BY `reports` DESC, `shortCode` LIMIT 10'
    );
    $open = dynamicQrMonitorRows("SELECT COUNT(*) AS `open` FROM `tblAbuseReports` WHERE `status` IN ('new', 'reviewing')");
    $lines = [];
    if ($reports === null || $mostReported === null || $open === null) {
        $ok = false;
        $lines[] = 'Could not be read (see the error log).';
    } else {
        $lines[] = (int) $reports[0]['total'] . ' report(s) about ' . (int) $reports[0]['codes'] . ' code(s); ' . (int) $reports[0]['counted'] . ' passed the human check (counted), '
            . ((int) $reports[0]['total'] - (int) $reports[0]['counted']) . ' did not (read by a person, not counted).';
        foreach ($mostReported as $row) {
            $lines[] = 'Code ' . (string) $row['shortCode'] . ': ' . (int) $row['reports'] . ' report(s).';
        }
        $lines[] = (int) $open[0]['open'] . ' report(s) are still open on /admin/abuse/. ' . dynamicQrTakedownPromise();
    }
    $sections[] = ['title' => 'Abuse reports in the last 24 hours', 'lines' => $lines];

    // 🚫 5. Suspensions. #209 L7: read from the admin change log, where
    //    every suspension and lift is written, so one lifted the same day is
    //    still reported (the code's own columns are cleared by the lift).
    $suspended = dynamicQrMonitorRows(
        'SELECT `a`.`action`, `a`.`actorType`, `a`.`actorLabel`, `a`.`reason`, `r`.`shortCode`, `r`.`ownerUserID`, `r`.`suspendedAt` FROM `tblAdminAuditLog` AS `a` '
        . 'LEFT JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectUUID` = `a`.`entityKey` '
        . "WHERE `a`.`action` IN ('dynamic_code.suspend', 'dynamic_code.restore') AND `a`.`outcome` = 'success' AND `a`.`createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) "
        . 'ORDER BY `a`.`auditID`'
    );
    $waiting = dynamicQrMonitorRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` /* any kind of link */ WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL');
    $lines = [];
    $suspendedCount = 0;
    if ($suspended === null || $waiting === null) {
        $ok = false;
        $lines[] = 'Could not be read (see the error log).';
    } else {
        foreach ($suspended as $row) {
            if ($row['shortCode'] === null) {
                continue;
            }
            if ((string) $row['action'] === 'dynamic_code.restore') {
                $lines[] = dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . '): suspension LIFTED by ' . (string) $row['actorLabel'] . ': ' . (string) $row['reason'];
                continue;
            }
            $suspendedCount++;
            $by = 'automatically';
            if ((string) $row['actorType'] === 'admin') {
                $by = 'by ' . (string) $row['actorLabel'];
            }
            $still = '';
            if ($row['suspendedAt'] === null) {
                $still = ' (since lifted)';
            }
            $lines[] = dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . '), ' . $by . $still . ': ' . (string) $row['reason'];
        }
        if ((int) $waiting[0]['c'] > 0) {
            $lines[] = (int) $waiting[0]['c'] . ' suspended code(s) are NOT yet confirmed on Go2My.Link (the every-minute job keeps sending them; check its cron line and Go2My.Link).';
        }
    }
    $sections[] = ['title' => 'Suspensions in the last 24 hours (' . $suspendedCount . ')', 'lines' => $lines];

    // 🔍 6. Differences with Go2My.Link (L5).
    $lines = [];

    // 🧭 Round-seven review, Low 4 (#182): codes whose change Go2My.Link
    //    confirmed but this database did not save, whatever state they are in.
    $outOfStep = dynamicQrMonitorRows(
        'SELECT `shortCode`, `ownerUserID`, `lastSyncError` FROM `tblQRRedirects` /* any kind of link */ WHERE `lastSyncError` IN (?, ?) ORDER BY `redirectID`',
        'ss',
        [CUERCODE_DYNAMIC_OUT_OF_STEP, CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED]
    );
    if ($outOfStep === null) {
        $ok = false;
        $lines[] = 'The codes marked out of step could not be read (see the error log).';
    } else {
        foreach ($outOfStep as $row) {
            if ($row['lastSyncError'] === CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED) {
                $lines[] = dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . '): OUT OF STEP - a change was sent to Go2My.Link but its answer was lost, so it may be live (the address is in the activity log, "dynamic_code_change_unconfirmed").';
                continue;
            }
            $lines[] = dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . '): OUT OF STEP - Go2My.Link took a change that CueRCode could not save (the address it now uses is in the activity log, "dynamic_code_out_of_step").';
        }
    }

    if ($compare['ok'] !== true) {
        $ok = false;
        $lines[] = 'The comparison could not read the codes (see the error log).';
    } elseif ($compare['skipped'] === 'copy_unknown') {
        $lines[] = 'NOT compared, because ' . siteCopyUnknownAdvice();
    } elseif ($compare['skipped'] !== '' && $compare['skipped'] !== 'upgrade_waiting') {
        $lines[] = 'NOT compared: Go2My.Link is not ready (' . $compare['skipped'] . ').';
    } elseif (!dynamicQrUpgrade0024Ready()) {
        $lines[] = 'NOT compared: database upgrade 0024 is waiting (apply it on /admin/upgrades/).';
    } else {
        // 🔍 #209: every code compared in the last 24 hours, a few at a time.
        $found = dynamicQrMonitorRows(
            'SELECT `redirectID`, `shortCode`, `ownerUserID`, `monitorDifference`, `monitorRemoteURL`, `suspendedAt` FROM `tblQRRedirects` /* any kind of link */ '
            . "WHERE `syncState` = 'active' AND `monitorComparedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) AND `monitorDifference` IS NOT NULL ORDER BY `redirectID`"
        );
        $tally = dynamicQrMonitorRows(
            "SELECT COUNT(*) AS `total`, COALESCE(SUM(`monitorComparedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)), 0) AS `compared` FROM `tblQRRedirects` WHERE `syncState` = 'active' AND " . linkKindSql('editable')
        );
        if ($found === null || $tally === null) {
            $ok = false;
            $lines[] = 'The comparison results could not be read (see the error log).';
        } else {
            $resent = 0;
            $differenceLines = [];
            foreach ($found as $item) {
                $difference = dynamicQrPrintedAddress($item) . ' (' . linkRowOwnerWords($item) . '): ' . dynamicQrDifferenceWords((string) $item['monitorDifference']);
                if ($item['monitorRemoteURL'] !== null && (string) $item['monitorRemoteURL'] !== '') {
                    $difference = dynamicQrAddressLine($difference . ' (now: ', ['code_found', (int) $item['redirectID']], ')');
                }
                $differenceLines[] = $difference;
                if ($item['suspendedAt'] !== null && (string) $item['monitorDifference'] === 'elsewhere') {
                    $resent++;
                }
            }
            foreach (dynamicQrMonitorTrim($differenceLines) as $differenceLine) {
                $lines[] = $differenceLine;
            }
            $compared = (int) $tally[0]['compared'];
            $lines[] = 'Compared ' . $compared . ' code(s) in the last 24 hours (a few each minute, by the email job); ' . count($found) . ' difference(s); '
                . max(0, (int) $tally[0]['total'] - $compared) . ' not compared in that time.';
            if ($resent > 0) {
                $lines[] = $resent . ' suspended code(s) were pointed elsewhere on Go2My.Link: their takedown is being sent again.';
            }
            if ($compared === 0 && (int) $tally[0]['total'] > 0) {
                $lines[] = 'No code was compared in the last 24 hours: check that the email job (every minute) runs on the live copy, and that Go2My.Link is set up.';
            }
        }
        if ($compare['stoppedEarly'] === true) {
            $lines[] = 'Stopped early: Go2My.Link could not answer ' . CUERCODE_MONITOR_COMPARE_STOP_AFTER . ' times in a row (' . (string) $compare['reason'] . ').';
        }
    }
    $sections[] = ['title' => 'Differences between CueRCode and Go2My.Link', 'lines' => $lines];

    // 🧑‍🔧 6b. #209: codes held for an admin, until each is settled on
    //    /admin/held-codes/ (confirmed or marked as not made): a settled
    //    code is no longer listed, so the email stops asking about it.
    $heldSection = dynamicQrMonitorHeldSection();
    if ($heldSection !== null) {
        if ($heldSection['ok'] !== true) {
            $ok = false;
        }
        $sections[] = ['title' => $heldSection['title'], 'lines' => $heldSection['lines']];
    }

    // 🗑️ 7. Round-eleven review, Low 3 (#190): codes of deleted accounts
    //    whose switch-off is overdue (decision 0050) - above all the held
    //    ones not proved CueRCode's, which only a person can deal with.
    $erasureSection = dynamicQrMonitorErasureSection();
    if ($erasureSection !== null) {
        if ($erasureSection['ok'] !== true) {
            $ok = false;
        }
        $sections[] = ['title' => $erasureSection['title'], 'lines' => $erasureSection['lines']];
    }

    $intro = ['What happened to dynamic QR codes in the last 24 hours. This email is sent every day, even when nothing happened: if it stops arriving, the daily job is not running.'];
    if (isset($runs['copy']) && $runs['copy'] === 'copy_unknown') {
        $intro[] = 'WARNING: nothing was sent to Google or Go2My.Link today, because ' . siteCopyUnknownAdvice();
    }
    if (!$ok) {
        $intro[] = 'Part of this report could not be read from the database (see the error log).';
    }

    $siteCopy = siteCopyCurrent();
    if (isset($runs['siteCopy']) && is_string($runs['siteCopy'])) {
        $siteCopy = $runs['siteCopy'];
    }

    return [
        'ok'       => $ok,
        'subject'  => dynamicQrMonitorSubject($siteCopy, time()),
        'lines'    => $intro,
        'sections' => $sections,
    ];
}

/**
 * 🧑‍🔧 The daily email's part about codes held for an admin (#209): each
 *    held code, why, and where to deal with it. A code stops being listed
 *    the moment it is confirmed or marked as not made on /admin/held-codes/,
 *    so the email stops asking. Null when nothing is held.
 *
 * @return array{ok: bool, title: string, lines: array<int, string>}|null
 */
function dynamicQrMonitorHeldSection(): ?array
{
    $rows = dynamicQrHeldList();
    if ($rows === null) {
        return ['ok' => false, 'title' => 'Codes held for an admin', 'lines' => ['Could not be read (see the error log).']];
    }
    if ($rows === []) {
        return null;
    }

    $count = dynamicQrHeldCount();
    if ($count === null) {
        $count = count($rows);
    }

    $lines = [];
    foreach ($rows as $row) {
        $why = (string) $row['lastSyncError'];
        if ($why === '') {
            $why = 'no reason recorded';
        }
        $lines[] = 'Code ' . (string) $row['shortCode'] . ' (' . linkRowOwnerWords($row) . ', QR id ' . (string) $row['redirectUUID'] . ', made ' . (string) $row['createdAt'] . ' UTC): ' . $why . '.';
    }
    $lines = dynamicQrMonitorTrim($lines);
    $lines[] = 'Each counts against its member until it is settled, and none is printed. Check again, confirm or mark as not made on /admin/held-codes/.';

    return ['ok' => true, 'title' => 'Codes held for an admin (' . $count . ')', 'lines' => $lines];
}

/**
 * 🗑️ The daily email's part about codes of deleted accounts that should
 *    have been switched off more than an hour ago and are not (decision 0050;
 *    #190 Low 3), each with what is holding it up in plain words. Null before
 *    upgrade 0011 (no deletion can be recorded).
 *
 * @return array{ok: bool, title: string, lines: array<int, string>}|null
 */
function dynamicQrMonitorErasureSection(): ?array
{
    if (!dynamicQrUpgrade0011Ready()) {
        return null;
    }

    $title = 'Codes of deleted accounts still to switch off';
    $rows  = dynamicQrMonitorRows(
        'SELECT `shortCode`, `redirectUUID`, `ownerUserID`, `syncState`, `lastSyncError`, `suspendedAt`, `disabledReason`, `erasureSwitchOffDueAt` FROM `tblQRRedirects` /* any kind of link */ '
        . 'WHERE `erasureSwitchOffDueAt` IS NOT NULL AND `erasureSwitchOffDueAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) AND `erasureSwitchedOffAt` IS NULL '
        . 'ORDER BY `erasureSwitchOffDueAt`, `redirectID`'
    );
    if ($rows === null) {
        return ['ok' => false, 'title' => $title, 'lines' => ['Could not be read (see the error log).']];
    }

    $lines = [];
    foreach ($rows as $row) {
        $reason = 'none noted';
        if ($row['lastSyncError'] !== null && (string) $row['lastSyncError'] !== '') {
            $reason = (string) $row['lastSyncError'];
        }
        $why  = 'Go2My.Link has not taken the switch-off yet (last reason: ' . $reason . '); it is tried again every minute.';
        $held = dynamicQrHeldLinkNote($row);
        if ($held !== '') {
            $why = 'ACTION NEEDED: ' . $held . ' Then switch the link off on Go2My.Link (its owner has deleted their account) and mark the code as not made on /admin/held-codes/.';
        } elseif ((string) $row['syncState'] === 'pending') {
            $why = 'Still being set up: the tidy step settles it first, then it is switched off.';
        }
        $lines[] = dynamicQrPrintedAddress($row) . ' (' . linkRowOwnerWords($row) . ', due ' . (string) $row['erasureSwitchOffDueAt'] . ' UTC): ' . $why;
    }
    if ($lines === []) {
        $lines[] = 'None: every code of a deleted account that is due has been switched off.';
    }

    return ['ok' => true, 'title' => $title . ' (' . count($rows) . ')', 'lines' => dynamicQrMonitorTrim($lines)];
}

/**
 * 📮 Every active Global Admin's email address, each once, keyed by its
 *    lower-case form.
 *
 * @return array<string, string>
 */
function dynamicQrGlobalAdminEmails(): array
{
    $recipients = [];

    $admins = adminCliListAdmins();
    if (is_array($admins)) {
        foreach ($admins as $admin) {
            if ((string) $admin['status'] === 'active' && filter_var((string) $admin['email'], FILTER_VALIDATE_EMAIL) !== false) {
                $recipients[strtolower((string) $admin['email'])] = (string) $admin['email'];
            }
        }
    }

    return $recipients;
}

/**
 * 📮 Who gets the daily email: every active Global Admin and the abuse
 *    mailbox, each once.
 *
 * @return array<int, string>
 */
function dynamicQrMonitorRecipients(): array
{
    $recipients = dynamicQrGlobalAdminEmails();

    $mailbox = dynamicQrAbuseMailbox();
    if ($mailbox !== '') {
        $recipients[strtolower($mailbox)] = $mailbox;
    }

    return array_values($recipients);
}

/**
 * 🚨 #212 M1: tell every Global Admin when calls to Go2My.Link are held up
 *    for long - Go2My.Link asked for a wait of at least
 *    "go2mylink_pause_alert_minutes" (15 by default), or the day's calls for
 *    members and the jobs are used up - at most once every 6 hours
 *    (humanCheckStateLogDue()). Run by the every-minute email job. Until it
 *    ends, members cannot make or change dynamic codes and the jobs wait;
 *    takedowns are still tried every few minutes.
 *
 * @param array<string, mixed> $options 'state' (go2mylinkPaceState()'s shape), 'due' (a stand-in
 *                                      for humanCheckStateLogDue()) and 'alertMinutes' (tests)
 * @return array{sent: int, why: string} why: '' (nothing to say) | pause | day | both
 */
function dynamicQrGo2MyLinkPauseAlert(array $options = []): array
{
    $state = null;
    if (isset($options['state']) && is_array($options['state'])) {
        $state = $options['state'];
    } else {
        $state = go2mylinkPaceState();
    }
    $minutes = go2mylinkPaceNumber('humanCheckSiteConfig', CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT, CUERCODE_GO2MYLINK_PAUSE_ALERT_DEFAULT, 1, 1440);
    if (isset($options['alertMinutes']) && is_int($options['alertMinutes'])) {
        $minutes = $options['alertMinutes'];
    }
    $due = 'humanCheckStateLogDue';
    if (isset($options['due']) && is_callable($options['due'])) {
        $due = $options['due'];
    }

    $longPause = ((int) $state['pauseLeft'] > 0 && (int) $state['pauseLength'] >= $minutes * 60);
    $dayUsed   = ($state['dayUsed'] !== null && (int) $state['dayUsed'] >= (int) $state['dayStop']);
    if (!$longPause && !$dayUsed) {
        return ['sent' => 0, 'why' => ''];
    }
    $why = 'both';
    if (!$dayUsed) {
        $why = 'pause';
    } elseif (!$longPause) {
        $why = 'day';
    }

    if ($due('log:go2mylink_long_pause', CUERCODE_GO2MYLINK_PAUSE_ALERT_GAP_SECONDS) !== true) {
        return ['sent' => 0, 'why' => $why];
    }

    $lines = [];
    if ($longPause) {
        $lines[] = 'Go2My.Link answered "too many calls" and asked CueRCode to wait ' . (int) ceil((int) $state['pauseLength'] / 60) . ' minutes, until ' . (string) $state['pauseUntil'] . ' UTC.';
    }
    if ($dayUsed) {
        $lines[] = 'CueRCode has made ' . number_format((int) $state['dayUsed']) . ' calls to Go2My.Link in the last 24 hours. Members and the scheduled jobs stop at ' . number_format((int) $state['dayStop']) . ' ("Most calls to Go2My.Link a day" less the calls kept for takedowns and for codes people have stopped), so the rest of the day is kept for those.';
    }
    $lines[] = 'Until this ends, members cannot make or change dynamic codes (they are told the link service is busy), and settling codes, the waiting link checks and the comparison wait. Codes already printed keep working: Go2My.Link answers the scans.';
    $lines[] = 'Takedowns are NOT held up: a suspended code is still sent to Go2My.Link every few minutes, gently, until it is confirmed.';
    $lines[] = 'What to check: the daily and per-minute numbers Go2My.Link allows the CueRCode organisation and key (on Go2My.Link), and "Most calls to Go2My.Link a minute" and "a day" on /admin/settings/ (Dynamic QR codes). You are emailed about this at most once every 6 hours.';

    $sent = 0;
    foreach (dynamicQrGlobalAdminEmails() as $recipient) {
        if (dynamicQrQueueNotice($recipient, 'CueRCode: calls to Go2My.Link are held up', $lines, [], dynamicQrSitePage('/admin/settings/'), 'Open the settings')) {
            $sent++;
        }
    }

    return ['sent' => $sent, 'why' => $why];
}

/**
 * ✉️ Queue the daily email, at most once per 20 hours (unless forced).
 *
 * @param array<string, mixed> $report From dynamicQrMonitorReport()
 * @param bool                 $force  Send even if one went in the last 20 hours
 * @param callable|null        $due    Stand-in for humanCheckStateLogDue() (tests)
 * @return array{sent: int, skipped: string}
 */
function dynamicQrMonitorSend(array $report, bool $force = false, ?callable $due = null): array
{
    if ($due === null) {
        $due = 'humanCheckStateLogDue';
    }

    $recipients = dynamicQrMonitorRecipients();
    if ($recipients === []) {
        return ['sent' => 0, 'skipped' => 'no_recipients'];
    }

    // ⏱️ One a day: the same bounded-log record the link-safety lines use.
    if (!$force && $due('log:dynamic_qr_daily_email', CUERCODE_MONITOR_EMAIL_GAP_SECONDS) !== true) {
        return ['sent' => 0, 'skipped' => 'sent_recently'];
    }

    $sent = 0;
    foreach ($recipients as $recipient) {
        if (dynamicQrQueueNotice($recipient, $report['subject'], $report['lines'], $report['sections'], dynamicQrSitePage('/admin/abuse/'), 'Open the abuse screen')) {
            $sent++;
        }
    }

    return ['sent' => $sent, 'skipped' => ''];
}
