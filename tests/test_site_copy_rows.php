<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Which copy of the site wrote each row (#210 P4)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_rows.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. Upgrade 0042 only ADDS (decision 0074): a siteCopy column with the
 *      default 'live' on the six tables, the stored short-link address and
 *      two indexes - nothing that changes a row.
 *   2. The tag: live before the upgrade writes exactly as before (no column);
 *      after it every copy names itself; a test copy or an unknown copy
 *      writes no email, code or abuse report before the upgrade, and an
 *      unknown copy never does; log lines are always written.
 *   3. Whose a row is ('live' when the column is not there yet), the refusal
 *      to change or draw another copy's code, where a code was made in
 *      words, and the condition that limits a query to one copy's rows.
 *   4. SOURCE: every INSERT into the six tables anywhere in the site names
 *      the copy through siteCopyRowTag() (a new one cannot forget); every
 *      read of a code includes its copy (dynamicQrRowColumns()); changing,
 *      drawing and looking up a code refuse another copy's; the picture is
 *      printed from the address stored with the code; the member's list
 *      says where each code was made.
 *
 *   NO DATABASE IS OPENED (tests/integration/site_copy_rows_real_mysql.php
 *   proves the same on a real server, before and after the upgrade).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P4)
 * @see         web/CueRCode.net/_functions/fn_site_copy_rows.php
 */

requireFn('fn_site_copy_rows.php');

$srFunctions = CUERCODE_FUNCTIONS_DIR;
$srWeb       = dirname(CUERCODE_FUNCTIONS_DIR);

// ==============================================================================
// 1️⃣ Upgrade 0042: additions only
// ==============================================================================
$srUpgradePath = $srWeb . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0042_site_copy_row_tags.php';
assertTrue(is_file($srUpgradePath), 'upgrade 0042 exists');
$srUpgrade = [];
if (is_file($srUpgradePath)) {
    $srUpgrade = require $srUpgradePath;
}
$srSteps = [];
if (isset($srUpgrade['steps']) && is_array($srUpgrade['steps'])) {
    $srSteps = $srUpgrade['steps'];
}
assertEquals('0042_site_copy_row_tags', $srUpgrade['key'] ?? '', 'upgrade 0042 has its key');
assertEquals(9, count($srSteps), 'upgrade 0042 has nine steps (six tags, the stored short-link address, two indexes)');
$srTagged = [];
foreach ($srSteps as $srStep) {
    assertTrue(in_array($srStep['type'], ['add_column', 'add_index'], true), 'upgrade 0042 only adds columns and indexes: ' . $srStep['table'] . '.' . $srStep['name']);
    if ($srStep['type'] === 'add_column' && $srStep['name'] === 'siteCopy') {
        $srTagged[] = $srStep['table'];
        assertContains("ENUM('live','alpha','beta','rc','unknown') NOT NULL DEFAULT 'live'", $srStep['sql'], $srStep['table'] . '.siteCopy starts as live for every row already there');
    }
    if ($srStep['type'] === 'add_column' && $srStep['name'] === 'shortLinkBase') {
        assertContains('VARCHAR(255) NULL', $srStep['sql'], 'the stored short-link address may be empty (codes made before it)');
    }
}
sort($srTagged);
$srExpectedTables = siteCopyRowTables();
sort($srExpectedTables);
assertEquals($srExpectedTables, $srTagged, 'upgrade 0042 tags exactly the tables the code tags');

// ==============================================================================
// 2️⃣ The tag
// ==============================================================================
$srEmpty = ['refusal' => '', 'column' => '', 'mark' => '', 'types' => '', 'params' => []];
foreach (siteCopyRowTables() as $srTable) {
    assertEquals($srEmpty, siteCopyRowTagFor($srTable, 'live', false), $srTable . ': live before upgrade 0042 writes exactly as before');
    $srLive = siteCopyRowTagFor($srTable, 'live', true);
    assertEquals(['`siteCopy`, ', '?, ', 's', ['live']], [$srLive['column'], $srLive['mark'], $srLive['types'], $srLive['params']], $srTable . ': live after the upgrade names itself');
    assertEquals('', $srLive['refusal'], $srTable . ': live is never refused');
    foreach (['alpha', 'beta', 'rc'] as $srCopy) {
        $srAfter = siteCopyRowTagFor($srTable, $srCopy, true);
        assertEquals([$srCopy], $srAfter['params'], $srTable . ': ' . $srCopy . ' names itself after the upgrade');
        assertEquals('', $srAfter['refusal'], $srTable . ': ' . $srCopy . ' may write after the upgrade');
    }
}
foreach (siteCopyRowActingTables() as $srTable) {
    $srBefore = siteCopyRowTagFor($srTable, 'beta', false);
    assertContains('upgrade 0042', $srBefore['refusal'], $srTable . ': a test copy writes nothing before the upgrade (it would look like live\'s)');
    assertContains('beta test site', $srBefore['refusal'], '...and says which test site');
    assertContains('decision 0085', siteCopyRowTagFor($srTable, 'unknown', true)['refusal'], $srTable . ': an unknown copy never writes one');
    assertContains('decision 0085', siteCopyRowTagFor($srTable, 'unknown', false)['refusal'], $srTable . ': ...before the upgrade either');
}
foreach (['tblActivityLog', 'tblErrorLog', 'tblAdminAuditLog'] as $srTable) {
    assertEquals($srEmpty, siteCopyRowTagFor($srTable, 'alpha', false), $srTable . ': a test copy still writes log lines before the upgrade (never acted on)');
    assertEquals(['unknown'], siteCopyRowTagFor($srTable, 'unknown', true)['params'], $srTable . ': an unknown copy\'s log lines say "unknown"');
    assertEquals('', siteCopyRowTagFor($srTable, 'unknown', true)['refusal'], $srTable . ': ...and are written');
}
assertContains('does not record', siteCopyRowTagFor('tblUsers', 'live', true)['refusal'], 'a table that is not tagged is refused (a programming mistake)');

// ==============================================================================
// 3️⃣ Whose a row is, and what another copy may do with it
// ==============================================================================
assertEquals('live', siteCopyRowCopyOf(['redirectID' => 1]), 'a row read before the upgrade is live\'s');
assertEquals('live', siteCopyRowCopyOf(['siteCopy' => null]), 'an empty tag is live\'s');
assertEquals('alpha', siteCopyRowCopyOf(['siteCopy' => 'alpha']), 'an alpha row is alpha\'s');
assertEquals('unknown', siteCopyRowCopyOf(['siteCopy' => 'unknown']), 'an unknown copy\'s row is "unknown"');
assertEquals('unknown', siteCopyRowCopyOf(['siteCopy' => 'gamma']), 'a value that is not a copy name is "unknown" (owned by nobody)');

assertEquals('', siteCopyRowForeignRefusal(['siteCopy' => 'live'], 'live'), 'live changes its own codes');
assertEquals('', siteCopyRowForeignRefusal(['redirectID' => 9], 'live'), '...including those read before the upgrade');
assertEquals('', siteCopyRowForeignRefusal(['siteCopy' => 'beta'], 'beta'), 'beta changes its own codes');
assertContains('the alpha test site', siteCopyRowForeignRefusal(['siteCopy' => 'alpha'], 'live'), 'live never changes or draws a code alpha made, and says where it was made');
assertContains('the live site', siteCopyRowForeignRefusal(['siteCopy' => 'live'], 'rc'), 'a test site never changes or draws a live code');
assertContains('the live site', siteCopyRowForeignRefusal(['redirectID' => 9], 'alpha'), '...including one read before the upgrade');
assertContains('the release-candidate test site', siteCopyRowForeignRefusal(['siteCopy' => 'rc'], 'beta'), 'beta never changes release-candidate\'s code');
assertContains('cannot tell which copy it is', siteCopyRowForeignRefusal(['siteCopy' => 'unknown'], 'unknown'), 'an unknown copy owns nothing, not even "unknown" rows');
assertContains('cannot tell which copy it is', siteCopyRowForeignRefusal(['siteCopy' => 'live'], 'unknown'), '...and changes no live code');

assertFalse(siteCopyRowShowMadeOn('live', 'live'), 'live\'s list says nothing new about live\'s own codes');
assertTrue(siteCopyRowShowMadeOn('alpha', 'live'), 'live\'s list says when a code was made on a test site');
assertTrue(siteCopyRowShowMadeOn('alpha', 'alpha'), 'a test site\'s list says where every code was made');
assertTrue(siteCopyRowShowMadeOn('live', 'beta'), '...including live\'s');
assertEquals('the beta test site', siteCopyRowMadeOnPlace('beta'), 'where a code was made, in words');

assertEquals(['sql' => '', 'types' => '', 'params' => []], siteCopyRowOwnSqlFor('live', false), 'live before the upgrade: every row is live\'s, nothing is added to a query');
assertEquals(['sql' => ' AND 1 = 0', 'types' => '', 'params' => []], siteCopyRowOwnSqlFor('alpha', false), 'a test copy before the upgrade finds none of its rows (none can be told apart)');
assertEquals(['sql' => ' AND `r`.`siteCopy` = ?', 'types' => 's', 'params' => ['beta']], siteCopyRowOwnSqlFor('beta', true, 'r'), 'after the upgrade a query keeps to this copy\'s rows');
assertEquals(['unknown'], siteCopyRowOwnSqlFor('unknown', true)['params'], 'an unknown copy looks only for "unknown" rows (there are no acting ones)');

// 🧪 Pretending to be alpha (command line only) changes the copy the request acts for.
siteCopyValuesPretend('alpha');
assertContains('upgrade 0042', siteCopyRowTag('tblEmailQueue')['refusal'], 'siteCopyRowTag() uses the copy this request acts for (alpha, without a database: not ready)');
siteCopyValuesPretend('live');
assertEquals($srEmpty, siteCopyRowTag('tblEmailQueue'), 'live without a database writes as before');
assertEquals("'live' AS `siteCopy`, NULL AS `shortLinkBase`", siteCopyRowRedirectColumns('r'), 'before the upgrade a code is read as live\'s, with no stored address');
siteCopyValuesPretend(null);

// ==============================================================================
// 4️⃣ SOURCE: every insert names the copy, and the gates are in place
// ==============================================================================
$srFiles = [];
$srIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srWeb, FilesystemIterator::SKIP_DOTS));
foreach ($srIterator as $srFile) {
    $srPath = (string) $srFile;
    if (substr($srPath, -4) !== '.php') {
        continue;
    }
    if (str_contains($srPath, DIRECTORY_SEPARATOR . '_libraries' . DIRECTORY_SEPARATOR) || str_contains($srPath, DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    $srFiles[] = $srPath;
}
assertTrue(count($srFiles) > 100, 'the source check reads the whole site (' . count($srFiles) . ' PHP files)');

$srInserts = 0;
foreach ($srFiles as $srPath) {
    $srText = (string) file_get_contents($srPath);
    foreach (siteCopyRowTables() as $srTable) {
        $srOffset = 0;
        $srNeedle = 'INSERT INTO `' . $srTable . '`';
        while (($srAt = strpos($srText, $srNeedle, $srOffset)) !== false) {
            $srOffset = $srAt + 1;
            $srInserts++;
            $srAfter  = substr($srText, $srAt, 400);
            $srBefore = substr($srText, max(0, $srAt - 4000), min($srAt, 4000));
            $srWhere  = basename($srPath) . ' (' . $srTable . ', at byte ' . $srAt . ')';
            assertContains("\$copyTag['column']", $srAfter, 'every INSERT names the copy in its columns: ' . $srWhere);
            assertContains("siteCopyRowTag('" . $srTable . "')", $srBefore, '...from siteCopyRowTag() for that same table: ' . $srWhere);
        }
    }
}
assertEquals(9, $srInserts, 'all nine INSERTs into the tagged tables were checked (one email queue, three codes, one report, one activity, one error, two admin change log)');

$srRedirects = (string) file_get_contents($srFunctions . 'fn_api_redirects.php');
$srMember    = (string) file_get_contents($srFunctions . 'fn_dynamic_qr_member.php');
$srHeld      = (string) file_get_contents($srFunctions . 'fn_dynamic_qr_held.php');
$srTakedown  = (string) file_get_contents($srFunctions . 'fn_dynamic_qr_takedown.php');
$srMonitor   = (string) file_get_contents($srFunctions . 'fn_dynamic_qr_monitor.php');
$srPayloads  = (string) file_get_contents($srFunctions . 'fn_qr_payloads.php');
$srPage      = (string) file_get_contents($srWeb . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'account' . DIRECTORY_SEPARATOR . 'dynamic-codes' . DIRECTORY_SEPARATOR . 'index.php');

foreach (['fn_api_redirects.php' => $srRedirects, 'fn_dynamic_qr_member.php' => $srMember, 'fn_dynamic_qr_held.php' => $srHeld, 'fn_dynamic_qr_takedown.php' => $srTakedown, 'fn_dynamic_qr_monitor.php' => $srMonitor] as $srName => $srText) {
    assertFalse((bool) preg_match('/SELECT \' \. CUERCODE_(?:DYNAMIC|TAKEDOWN)_ROW_COLUMNS/', $srText), $srName . ': no read of a code leaves out which copy made it (dynamicQrRowColumns())');
    assertFalse(str_contains($srText, "explode(',', CUERCODE_DYNAMIC_ROW_COLUMNS)") && $srName !== 'fn_api_redirects.php', $srName . ': no hand-built column list either');
}

/** 📄 The body of a function in a source text ('' when not found). */
$srBody = static function (string $text, string $name): string {
    $start = strpos($text, 'function ' . $name . '(');
    if ($start === false) {
        return '';
    }
    $next = strpos($text, "\nfunction ", $start + 10);
    if ($next === false) {
        return substr($text, $start);
    }
    return substr($text, $start, $next - $start);
};

$srChange = $srBody($srRedirects, 'dynamicQrChangeForOwner');
assertTrue(strpos($srChange, 'dynamicQrForeignCopyFacts($row)') !== false && strpos($srChange, 'dynamicQrForeignCopyFacts($row)') < strpos($srChange, 'dynamicQrApplyChange('), 'a change is refused for another copy\'s code before anything is changed');
$srDraw = $srBody($srMember, 'dynamicQrDrawPictureForOwner');
assertTrue(strpos($srDraw, 'dynamicQrForeignCopyFacts($row)') !== false && strpos($srDraw, 'dynamicQrForeignCopyFacts($row)') < strpos($srDraw, 'dynamicQrDrawPicture('), 'a picture is refused for another copy\'s code before it is drawn');
$srPayload = $srBody($srPayloads, 'buildPayload_dynamic_url');
assertTrue(strpos($srPayload, 'siteCopyRowForeignRefusal($row)') !== false && strpos($srPayload, 'siteCopyRowForeignRefusal($row)') < strpos($srPayload, 'return $baseUrl'), 'the picture\'s text itself refuses another copy\'s code (second lock)');
assertContains('$baseUrl = dynamicQrShortLinkBaseOf($row);', $srPayload, 'the picture is printed from the address stored with the code');
assertContains('dynamicQrShortLinkBaseOf($row)', $srBody($srRedirects, 'dynamicQrPublicView'), 'the short address the member and the API see is the stored one');
assertContains("\$row['shortLinkBase']", $srBody($srTakedown, 'dynamicQrPrintedAddress'), 'the takedown notice names the address really printed');
assertContains('siteCopyRowForeignRefusal($row)', $srBody($srHeld, 'dynamicQrHeldRun'), 'a held code another copy made is settled there, not here');
assertContains('siteCopyRowOwnSql()', $srBody($srMember, 'dynamicQrRefreshScanTotals'), 'scan totals are asked only for this copy\'s codes (with its own Go2My.Link details)');
$srCreate = $srBody($srRedirects, 'createDynamicRedirectForOwner');
assertTrue(strpos($srCreate, "siteCopyRowTag('tblQRRedirects')['refusal']") !== false && strpos($srCreate, "siteCopyRowTag('tblQRRedirects')['refusal']") < strpos($srCreate, 'dynamicQrCheckDestinationSafety('), 'a copy that cannot tag its code refuses before any link check or call');
$srReserve = $srBody($srRedirects, 'dynamicQrReserveRow');
assertContains("\$baseColumn = '`shortLinkBase`, ';", $srReserve, 'a new code keeps the short-link address it was made with');
assertContains('siteCopyRowShowMadeOn($codeMadeOn)', $srPage, 'the member\'s list says where each code was made');
assertContains('Made on <?php echo htmlspecialchars(siteCopyRowMadeOnPlace($codeMadeOn)', $srPage, '...in words');
assertContains('$codeCanAct = false;', $srPage, 'another copy\'s code shows no change or picture buttons');

// 🧱 The error code is catalogued for the API.
$srOpenApi = (string) file_get_contents($srWeb . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
assertContains('"MADE_ON_OTHER_SITE"', $srOpenApi, 'MADE_ON_OTHER_SITE is in the API description');
