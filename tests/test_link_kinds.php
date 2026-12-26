<?php
/**
 * ==============================================================================
 * 🧪 CueRCode Tests - Every query says which kind of link it means
 * ==============================================================================
 *
 * Path: tests/test_link_kinds.php
 *
 * tblQRRedirects holds dynamic codes ("editable") and the short links of
 * ordinary web-link codes ("automatic") since upgrade 0065. A query that
 * forgets that would, for example, count a visitor's web links as a member's
 * dynamic codes. So every query on the table either uses linkKindSql(), or
 * says in a comment that any kind (or which kind, for a new row) is meant.
 * Also: an address may only be written through linkAddressStore() (decision
 * 0132). The real-database half is link_address_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

/**
 * 🔎 The queries on tblQRRedirects in this PHP text that do not say which
 *    kind of link they mean. A query is one PHP statement; comments in the
 *    PHP (not in the SQL) do not count.
 *
 * @param string $lkText
 * @return array<int, string>
 */
function lkUnsaidQueries(string $lkText): array
{
    $lkStatement = '';
    $lkBad       = [];
    foreach (PhpToken::tokenize($lkText) as $lkToken) {
        if ($lkToken->is([T_COMMENT, T_DOC_COMMENT])) {
            continue;
        }
        if ($lkToken->text !== ';' && $lkToken->text !== '{' && $lkToken->text !== '}') {
            $lkStatement .= $lkToken->text;
            continue;
        }
        if ($lkToken->text !== ';' && substr_count($lkStatement, '(') > substr_count($lkStatement, ')')) {
            // 🧩 A closure inside a call: still the same statement.
            $lkStatement .= $lkToken->text;
            continue;
        }
        $lkUses = preg_match_all('/\b(?:FROM|JOIN|UPDATE|INTO)\s+`?tblQRRedirects`?/i', $lkStatement);
        $lkSaid = substr_count($lkStatement, 'linkKindSql(')
            + preg_match_all('~`?tblQRRedirects`? /\* (?:any kind of link|an editable link|an automatic link) \*/~', $lkStatement);
        if ($lkUses > $lkSaid) {
            $lkBad[] = substr(trim((string) preg_replace('/\s+/', ' ', $lkStatement)), 0, 160);
        }
        $lkStatement = '';
    }
    return $lkBad;
}

// 🧪 The search itself: it finds a query that says nothing, and passes one that does.
assertEquals(1, count(lkUnsaidQueries("<?php \$a = dbQuery('SELECT 1 FROM `tblQRRedirects` WHERE `qrID` = ?', 'i', [1]);")), 'a query that names no kind is found');
assertEquals(1, count(lkUnsaidQueries("<?php \$a = dbQuery('UPDATE `tblQRRedirects` SET `isActive` = 0'); // any kind of link")), '...and a PHP comment does not excuse it');
assertEquals(0, count(lkUnsaidQueries("<?php \$a = dbQuery('SELECT 1 FROM `tblQRRedirects` WHERE ' . linkKindSql('editable'));")), 'a query with linkKindSql() passes');
assertEquals(0, count(lkUnsaidQueries("<?php \$a = dbQuery('SELECT 1 FROM `tblQRRedirects` /* any kind of link */ WHERE 1');")), 'a query that says "any kind of link" passes');

$lkSite  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$lkFiles = 0;
$lkBad   = [];
foreach (['_functions', '_includes', 'public_html'] as $lkFolder) {
    $lkWalk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lkSite . $lkFolder, FilesystemIterator::SKIP_DOTS));
    foreach ($lkWalk as $lkFile) {
        $lkPath = str_replace('\\', '/', (string) $lkFile);
        if (!str_ends_with($lkPath, '.php') || str_contains($lkPath, '/sql/migrations/')) {
            continue;
        }
        $lkFiles++;
        foreach (lkUnsaidQueries((string) file_get_contents((string) $lkFile)) as $lkQuery) {
            $lkBad[] = basename($lkPath) . ': ' . $lkQuery;
        }
    }
}
assertTrue($lkFiles > 100, 'the site\'s PHP files were read');
assertEquals([], $lkBad, 'every query on tblQRRedirects says which kind of link it means');

// ==============================================================================
// 🔐 Addresses
// ==============================================================================
requireFn('fn_link_address.php');
assertTrue(linkAddressIsReference('la1:0b8f2c66-3f0c-4a53-9d1e-1f2a3b4c5d6e'), 'a reference is recognised');
assertFalse(linkAddressIsReference('https://example.com/la1:0b8f2c66-3f0c-4a53-9d1e-1f2a3b4c5d6e'), 'a web address is never taken for one');
assertFalse(linkAddressIsReference("la1:0b8f2c66-3f0c-4a53-9d1e-1f2a3b4c5d6e\n"), '...nor a reference with anything after it');
assertEquals('1 = 1', linkKindSql('editable'), 'before the upgrade every link is editable');
assertEquals('1 = 0', linkKindSql('automatic'), '...and none is automatic');
assertEquals('https://example.com/', linkAddressStore('https://example.com/', 'link', null, null), 'before the upgrade an address is kept as it is today');

// 🚫 Nothing writes an address to a column directly.
$lkDirect = [];
foreach (glob($lkSite . '_functions' . DIRECTORY_SEPARATOR . 'fn_*.php') as $lkPath) {
    $lkText = (string) file_get_contents($lkPath);
    if (preg_match('/INSERT INTO `tbl(?:LinkCheckQueue|LinkReviewFlags|LinkSafetyHits)`/', $lkText) === 1 && !str_contains($lkText, 'linkAddressStore')) {
        $lkDirect[] = basename($lkPath);
    }
}
assertEquals([], $lkDirect, 'the check queue, review flags and harmful addresses are written through linkAddressStore()');
requireFn('fn_migrations.php');
foreach (['0065_web_links', '0066_web_link_visitors', '0067_suspended_address_hash', '0068_reported_address_and_refused_ends', '0069_kept_record_indexes', '0070_removed_records', '0071_blocked_addresses', '0072_second_sign_in_step'] as $lkUpgrade) {
    assertEquals([], migrationAddOnlyProblems(require $lkSite . '_includes/sql/migrations/' . $lkUpgrade . '.php'), $lkUpgrade . ' only adds');
}
