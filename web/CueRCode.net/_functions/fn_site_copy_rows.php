<?php
/**
 * ==============================================================================
 * 🏷️ CueRCode - Which copy of the site wrote each row (#210 P4)
 * ==============================================================================
 *
 * Path: _functions/fn_site_copy_rows.php
 *
 * The live site and the test sites (alpha, beta, release-candidate "rc") are
 * separate copies of the program that share ONE database (decisions 0071,
 * 0072). Upgrade 0042 adds a siteCopy column to six tables, so every row says
 * which copy wrote it (plan §B):
 *
 *   tblEmailQueue, tblQRRedirects, tblAbuseReports  - "acting" rows: a job
 *       sends, changes or counts them, so a copy must never act on another
 *       copy's row (a test site's email sent by live's job, live's job taking
 *       down a code alpha made with live's Go2My.Link details ...);
 *   tblActivityLog, tblErrorLog, tblAdminAuditLog   - log lines: the tag
 *       only says where they came from.
 *
 * 🧾 EVERY INSERT INTO THESE TABLES NAMES THE COPY. It asks siteCopyRowTag()
 *    for the column, the placeholder, the type letter and the value, and
 *    tests/test_site_copy_rows.php fails when an INSERT into one of the
 *    tables does not (so a new one cannot forget).
 *
 * 🔒 LIVE IS UNCHANGED BEFORE THE UPGRADE: until upgrade 0042 is applied the
 *    tag is left out on live (the exact INSERT as before). Once applied, live
 *    names 'live' (the same as the column's default). On a test copy, and on
 *    a copy that cannot tell which copy it is, an "acting" row is REFUSED
 *    before the upgrade (it would look like live's), while a log line is
 *    written as before (losing an error report, or refusing an admin's own
 *    upgrade because its change-log row cannot be tagged, would be worse; a
 *    log line is never acted on).
 *
 * 🧭 Rows read back: siteCopyRowCopyOf() says whose a row is ('live' when the
 *    column is not there yet, because every row was live's then), and
 *    siteCopyRowForeignRefusal() refuses to change or draw another copy's
 *    code. siteCopyRowOwnSql() limits a query to this copy's rows.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P4)
 * @see         _includes/sql/migrations/0042_site_copy_row_tags.php - the columns
 * @see         _functions/fn_site_copy_values.php - siteCopyValuesCopy(), the copy this request acts for
 * @see         .claude/plans/test-copies-plan.md - design B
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

// 🏷️ Which copy this request acts for (pure on loading).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';

// ==============================================================================
// 🧠 PURE: the tables and the tag
// ==============================================================================

/**
 * 📋 Every table whose rows say which copy wrote them (upgrade 0042).
 *
 * @return array<int, string>
 */
function siteCopyRowTables(): array
{
    return ['tblEmailQueue', 'tblQRRedirects', 'tblAbuseReports', 'tblActivityLog', 'tblErrorLog', 'tblAdminAuditLog'];
}

/**
 * 🎬 The tables whose rows are ACTED on (sent, changed, counted). A test copy
 *    or an unknown copy writes none of these until upgrade 0042 is applied.
 *
 * @return array<int, string>
 */
function siteCopyRowActingTables(): array
{
    return ['tblEmailQueue', 'tblQRRedirects', 'tblAbuseReports'];
}

/**
 * 🏷️ The value a copy writes in the siteCopy column: its name, or 'unknown'
 *    for a copy that cannot tell which copy it is. PURE.
 *
 * @param string $copy
 * @return string
 */
function siteCopyRowValue(string $copy): string
{
    if (siteCopyIsKnown($copy)) {
        return $copy;
    }

    return CUERCODE_SITE_COPY_UNKNOWN;
}

/**
 * 🧠 How an INSERT into $table names the copy. PURE: the copy and whether
 *    upgrade 0042 is applied are handed in.
 *
 *    The caller puts 'column' straight after the opening bracket of its
 *    column list and 'mark' straight after the opening bracket of VALUES,
 *    adds 'types' in front of its type letters and 'params' in front of its
 *    values. Both are '' / [] when the tag is left out.
 *
 *    'refusal' (not '' = write nothing, say this instead):
 *      - an acting table on any copy but live before the upgrade;
 *      - an acting table on a copy that cannot tell which copy it is (it
 *        sends, makes and reports nothing, decision 0085);
 *      - a table not in siteCopyRowTables() (a programming mistake).
 *
 * @param string $table A siteCopyRowTables() name
 * @param string $copy  The copy writing
 * @param bool   $ready Upgrade 0042 applied
 * @return array{refusal: string, column: string, mark: string, types: string, params: array<int, string>}
 */
function siteCopyRowTagFor(string $table, string $copy, bool $ready): array
{
    $tag = ['refusal' => '', 'column' => '', 'mark' => '', 'types' => '', 'params' => []];

    if (!in_array($table, siteCopyRowTables(), true)) {
        $tag['refusal'] = 'Nothing was written: ' . $table . ' does not record which copy of the site wrote a row.';
        return $tag;
    }

    $acting = in_array($table, siteCopyRowActingTables(), true);

    // ❓ Decision 0085: an unsure copy sends, makes and reports nothing.
    if ($acting && !siteCopyIsKnown($copy)) {
        $tag['refusal'] = 'Nothing was written, because ' . siteCopyUnknownAdvice();
        return $tag;
    }

    if ($ready) {
        $tag['column'] = '`siteCopy`, ';
        $tag['mark']   = '?, ';
        $tag['types']  = 's';
        $tag['params'] = [siteCopyRowValue($copy)];
        return $tag;
    }

    // 🧱 Before upgrade 0042: live (and every log line) writes as before.
    if ($acting && $copy !== 'live') {
        $tag['refusal'] = 'Nothing was written: this is the ' . siteCopyLabel($copy) . ' test site, which shares the live database, and database upgrade 0042 '
            . '(each row says which copy of the site wrote it) has not been applied yet, so its emails, dynamic codes and reports would look like the live site\'s. '
            . 'A Global Admin can apply it at /admin/upgrades/ (decision 0074).';
    }

    return $tag;
}

/**
 * 🔤 Whose a row is: its siteCopy value, or 'live' when it has none (read
 *    before upgrade 0042, when every row was live's). PURE.
 *
 * @param array<string, mixed> $row
 * @return string 'live', 'alpha', 'beta', 'rc' or 'unknown'
 */
function siteCopyRowCopyOf(array $row): string
{
    if (!array_key_exists('siteCopy', $row) || $row['siteCopy'] === null) {
        return 'live';
    }

    $value = (string) $row['siteCopy'];
    if (siteCopyNameIsValid($value)) {
        return $value;
    }

    return CUERCODE_SITE_COPY_UNKNOWN;
}

/**
 * 🚧 May this copy change or draw this row? '' = yes (it is this copy's);
 *    otherwise the plain reason. A copy that cannot tell which copy it is
 *    owns nothing. PURE apart from working out this copy.
 *
 * @param array<string, mixed> $row  A row read with its siteCopy column
 * @param string|null          $copy null = this copy
 * @return string
 */
function siteCopyRowForeignRefusal(array $row, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    $rowCopy = siteCopyRowCopyOf($row);
    if (siteCopyIsKnown($copy) && $rowCopy === $copy) {
        return '';
    }

    if (!siteCopyIsKnown($copy)) {
        return 'Nothing was changed, because ' . siteCopyUnknownAdvice();
    }

    return 'This code was made on ' . siteCopyRowMadeOnPlace($rowCopy) . ', so it can only be changed, or its picture made, there. Nothing was changed.';
}

/**
 * 🗺️ Where a row was made, as people say it: "the live site", "the alpha
 *    test site" ... PURE.
 *
 * @param string $rowCopy From siteCopyRowCopyOf()
 * @return string
 */
function siteCopyRowMadeOnPlace(string $rowCopy): string
{
    if ($rowCopy === 'live') {
        return 'the live site';
    }

    if (siteCopyIsTest($rowCopy)) {
        return 'the ' . siteCopyLabel($rowCopy) . ' test site';
    }

    return 'a copy of the site that could not tell which copy it was';
}

/**
 * 👀 Does the member's list show where this code was made? On a test site
 *    always (it holds live's codes too); on live only for a code made on a
 *    test site, so a member who only uses live sees nothing new. PURE.
 *
 * @param string      $rowCopy From siteCopyRowCopyOf()
 * @param string|null $copy    null = this copy
 * @return bool
 */
function siteCopyRowShowMadeOn(string $rowCopy, ?string $copy = null): bool
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    return $copy !== 'live' || $rowCopy !== 'live';
}

/**
 * 🧠 The condition that limits a query to one copy's rows. PURE.
 *
 *   ready    → " AND <alias>`siteCopy` = ?" with this copy's value;
 *   not yet  → "" on live (every row is live's then), and " AND 1 = 0" on
 *              any other copy (none of its rows can be told apart yet).
 *
 * @param string $copy  The copy
 * @param bool   $ready Upgrade 0042 applied
 * @param string $alias Table alias ('' = none)
 * @return array{sql: string, types: string, params: array<int, string>}
 */
function siteCopyRowOwnSqlFor(string $copy, bool $ready, string $alias = ''): array
{
    $prefix = '';
    if ($alias !== '') {
        $prefix = '`' . str_replace('`', '', $alias) . '`.';
    }

    if ($ready) {
        return ['sql' => ' AND ' . $prefix . '`siteCopy` = ?', 'types' => 's', 'params' => [siteCopyRowValue($copy)]];
    }

    if ($copy === 'live') {
        return ['sql' => '', 'types' => '', 'params' => []];
    }

    return ['sql' => ' AND 1 = 0', 'types' => '', 'params' => []];
}

// ==============================================================================
// 🗄️ DATABASE: is upgrade 0042 applied?
// ==============================================================================

/**
 * 🔎 Has upgrade 0042 been applied (every siteCopy column, and
 *    tblQRRedirects.shortLinkBase)? Asked once per run with ONE question;
 *    "yes" is remembered, "no" until $forget. A failed question counts as
 *    "no" and is not remembered: live then writes exactly as before (the
 *    column's default is 'live'), and a test copy writes no acting row.
 *    Nothing is logged here: the error and activity logs ask this
 *    themselves, so a log call here could loop.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function siteCopyRowsReady(bool $forget = false): bool
{
    static $known = null;

    if ($forget) {
        $known = null;
        return false;
    }
    if (is_bool($known)) {
        return $known;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    $tables = siteCopyRowTables();
    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND ('
            . '(`COLUMN_NAME` = ? AND `TABLE_NAME` IN (' . implode(', ', array_fill(0, count($tables), '?')) . ')) '
            . 'OR (`COLUMN_NAME` = ? AND `TABLE_NAME` = ?))',
            str_repeat('s', count($tables) + 3),
            array_merge(['siteCopy'], $tables, ['shortLinkBase', 'tblQRRedirects'])
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $known = (is_array($row) && (int) $row['found'] === count($tables) + 1);

    return $known;
}

/**
 * 🏷️ siteCopyRowTagFor() for the copy this request acts for.
 *
 * @param string $table A siteCopyRowTables() name
 * @return array{refusal: string, column: string, mark: string, types: string, params: array<int, string>}
 */
function siteCopyRowTag(string $table): array
{
    return siteCopyRowTagFor($table, siteCopyValuesCopy(), siteCopyRowsReady());
}

/**
 * 🧭 siteCopyRowOwnSqlFor() for the copy this request acts for.
 *
 * @param string $alias Table alias ('' = none)
 * @return array{sql: string, types: string, params: array<int, string>}
 */
function siteCopyRowOwnSql(string $alias = ''): array
{
    return siteCopyRowOwnSqlFor(siteCopyValuesCopy(), siteCopyRowsReady(), $alias);
}

/**
 * 📋 The two tagged columns of tblQRRedirects for a SELECT: the real ones
 *    after upgrade 0042, stand-ins before it ('live' and no stored address,
 *    as every code was then).
 *
 * @param string $alias Table alias ('' = none)
 * @return string
 */
function siteCopyRowRedirectColumns(string $alias = ''): string
{
    if (siteCopyRowsReady()) {
        $prefix = '';
        if ($alias !== '') {
            $prefix = '`' . str_replace('`', '', $alias) . '`.';
        }
        return $prefix . '`siteCopy`, ' . $prefix . '`shortLinkBase`';
    }

    return '\'live\' AS `siteCopy`, NULL AS `shortLinkBase`';
}
