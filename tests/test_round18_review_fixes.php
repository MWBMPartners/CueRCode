<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-eighteen check findings, fixed (#203)
 * ==============================================================================
 *
 * Path: tests/test_round18_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), for Low 2 of the independent check of
 * c41df6a..1b85870 (.claude/plans/launch-round18-review-report.md): a trusted
 * member's go-live-first count (decision 0067: their own daily checks first,
 * then up to 20 extra links a day) is never lost, and never given back
 * wrongly, when the database has a problem part-way.
 *
 *   (a) linkTrustTakeLiveFirstPlace(): once one of today's extra links has
 *       been counted, a failure to READ how many are now used (only needed
 *       for the sentence the member is told) no longer turns the answer into
 *       "wait". Before, the place was used up with nothing going live, and
 *       never given back. Proved here with a stand-in database in a
 *       separate PHP process that refuses that one read.
 *
 *   (b) dynamicQrReserveRow(): the count is made inside the transaction that
 *       saves the new code and its place in the queue, so a code that is not
 *       saved is never counted (before, a separate "give back" was needed,
 *       which the same database problem usually stopped too).
 *
 *   (c) The create failure path: a code the link service refused gives its
 *       place back only when its waiting check was really closed; a check
 *       still waiting (closing it failed) is still made from the shared
 *       checks, so its place stays counted.
 *
 *   (b) and (c) are proved on a real database, with forced failures, in
 *   tests/integration/link_checks_real_mysql.php section Z5; this file keeps
 *   the shape of the code that those runs rely on.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#203)
 * @see         .claude/plans/launch-round18-review-report.md
 * @see         docs/decisions/0067-twenty-extra-go-live-links-a-day-for-trusted-members.md
 */

requireFn('fn_link_checks.php');

// ==============================================================================
// (a) A failed read after counting does not lose the place
// ==============================================================================

/**
 * 🧪 Run linkTrustTakeLiveFirstPlace() three times in a separate PHP, on a
 *    stand-in database: a trusted member, their 1 own check already used,
 *    2 extra go-live-first links a day. The first time, the read of "how
 *    many extra links are used" is refused (a forced database failure).
 *
 * @return array<string, mixed> What the child said (or a note when it said nothing useful)
 */
function r18RunTakePlace(): array
{
    $r18File = testTempPath('cuercode_r18_', '.php');
    file_put_contents($r18File, '<?php' . PHP_EOL . <<<'PHPCHILD'
// 🗄️ The stand-in database: one member's count for today.
$GLOBALS['r18Usage']   = ['checks' => 1, 'extraLiveFirst' => 0];
$GLOBALS['r18FailRead'] = true;
$GLOBALS['r18Logged']  = [];
function logError($level, $message, $detail = '')
{
    $GLOBALS['r18Logged'][] = $message;
}
function dbQuery(string $sql, string $types = '', array $params = [])
{
    $usage = &$GLOBALS['r18Usage'];
    $row = null;
    $affected = 0;
    if (str_contains($sql, '`INFORMATION_SCHEMA`.`TABLES`')) {
        $row = ['found' => count($params)];
    } elseif (str_contains($sql, '`INFORMATION_SCHEMA`.`COLUMNS`')) {
        $row = ['found' => 1];
    } elseif (str_contains($sql, 'FROM `tblLinkTrust`')) {
        $row = ['trustID' => 1, 'subjectType' => 'user', 'subjectID' => 7, 'status' => 'trusted', 'source' => 'admin', 'reason' => '', 'changedByUserID' => 1, 'grantedAt' => '2026-11-01 00:00:00', 'pausedAt' => null, 'failuresCountAfter' => null, 'updatedAt' => '2026-11-01 00:00:00', 'changedByEmail' => ''];
    } elseif (str_contains($sql, 'AS `live`')) {
        $row = ['live' => 0];
    } elseif (str_contains($sql, 'AS `today`')) {
        $row = ['today' => '2026-11-30'];
    } elseif (str_contains($sql, 'SET `checks` = `checks` + 1') && $usage['checks'] < $params[2]) {
        $usage['checks']++;
        $affected = 1;
    } elseif (str_contains($sql, 'SET `extraLiveFirst` = `extraLiveFirst` + 1') && $usage['extraLiveFirst'] < $params[2]) {
        $usage['extraLiveFirst']++;
        $affected = 1;
    } elseif (str_starts_with($sql, 'SELECT `extraLiveFirst`')) {
        if ($GLOBALS['r18FailRead']) {
            throw new \RuntimeException('forced failure for the test');
        }
        $row = ['extraLiveFirst' => $usage['extraLiveFirst']];
    }
    return new class ($row, $affected) {
        public int $affected_rows;
        public function __construct(private ?array $row, int $affected)
        {
            $this->affected_rows = $affected;
        }
        public function get_result()
        {
            return new class ($this->row) {
                public function __construct(private ?array $row)
                {
                }
                public function fetch_assoc()
                {
                    return $this->row;
                }
            };
        }
        public function close()
        {
        }
    };
}
PHPCHILD
        . PHP_EOL . 'require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php', true) . ';' . PHP_EOL
        . '$settings = ["waitingMax" => 20, "allowanceTrusted" => 1, "extraLivePerDay" => 2];' . PHP_EOL
        . '$places = [];' . PHP_EOL
        . '$places[] = linkTrustTakeLiveFirstPlace(7, $settings);' . PHP_EOL
        . '$afterFirst = $GLOBALS["r18Usage"];' . PHP_EOL
        . '$GLOBALS["r18FailRead"] = false;' . PHP_EOL
        . '$places[] = linkTrustTakeLiveFirstPlace(7, $settings);' . PHP_EOL
        . '$places[] = linkTrustTakeLiveFirstPlace(7, $settings);' . PHP_EOL
        . 'echo json_encode(["places" => $places, "afterFirst" => $afterFirst, "usage" => $GLOBALS["r18Usage"], "logged" => $GLOBALS["r18Logged"]]);' . PHP_EOL);
    $r18Out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r18File) . ' 2>&1');
    @unlink($r18File);
    $r18Decoded = json_decode($r18Out, true);
    if (!is_array($r18Decoded)) {
        return ['problem' => 'child said: ' . substr($r18Out, 0, 300)];
    }
    return $r18Decoded;
}

$r18Take = r18RunTakePlace();
assertTrue(isset($r18Take['places']) && count($r18Take['places']) === 3, 'Low 2 (a) set-up: the stand-in run answered (' . json_encode($r18Take['problem'] ?? '') . ')');
if (isset($r18Take['places']) && count($r18Take['places']) === 3) {
    $r18First = $r18Take['places'][0];
    assertEquals(['checks' => 1, 'extraLiveFirst' => 1], $r18Take['afterFirst'], 'Low 2 (a): the first extra link is counted (1 of 2) before the forced failure');
    assertTrue($r18First['ok'] === true && $r18First['kind'] === 'extra' && $r18First['day'] === '2026-11-30', 'Low 2 (a): ...and, although reading the count back then fails, the link still goes live first on that counted place (it used to wait, with the place used up and never given back: ' . json_encode($r18First) . ')');
    assertEquals(2, $r18First['extraUsed'], 'Low 2 (a): ...the member is told none are left when the count cannot be read (never more than there are)');
    assertTrue(in_array('A trusted member\'s extra go-live-first links used today could not be read (the link still goes live; it is counted)', $r18Take['logged'], true), 'Low 2 (a): ...and the failed read is logged');
    assertTrue($r18Take['places'][1]['ok'] === true && $r18Take['places'][1]['kind'] === 'extra' && $r18Take['places'][1]['extraUsed'] === 2, 'Low 2 (a): the second extra link of the day goes live first as usual (2 of 2 used)');
    assertTrue($r18Take['places'][2]['ok'] === false && $r18Take['places'][2]['reason'] === CUERCODE_LINK_TRUST_EXTRA_LIVE_USED, 'Low 2 (a): the third waits like anyone\'s');
    assertEquals(['checks' => 1, 'extraLiveFirst' => 2], $r18Take['usage'], 'Low 2 (a): exactly the 2 links that went live first are counted - none lost, none extra');
}

// ==============================================================================
// (b) and (c) The shape the real-database runs rely on
// ==============================================================================
$r18Api = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');

/**
 * ✂️ One function's text from a source file ('' when it is missing).
 *
 * @param string $r18Source
 * @param string $r18Name
 * @return string
 */
function r18FunctionBody(string $r18Source, string $r18Name): string
{
    $r18Start = strpos($r18Source, 'function ' . $r18Name . '(');
    if ($r18Start === false) {
        return '';
    }
    $r18Text = substr($r18Source, $r18Start);
    $r18End  = strpos($r18Text, "\n}\n");
    if ($r18End === false) {
        return $r18Text;
    }
    return substr($r18Text, 0, $r18End);
}

$r18Reserve = r18FunctionBody($r18Api, 'dynamicQrReserveRow');
$r18Begin   = strpos($r18Reserve, 'getDB()->begin_transaction();');
$r18TakeAt  = strpos($r18Reserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)');
$r18Commit  = strpos($r18Reserve, 'getDB()->commit();');
assertTrue($r18Begin !== false && $r18TakeAt !== false && $r18Commit !== false && $r18Begin < $r18TakeAt && $r18TakeAt < $r18Commit, 'Low 2 (b): the go-live-first place is counted between the start and the end of the transaction that saves the code and its place in the queue');
assertContains("getDB()->rollback();\n                } catch (\\Throwable \$rollbackError) {\n                    // 📌 Nothing was committed; the connection ends the transaction anyway.\n                }\n                // ↩️ Low 2 (b)", $r18Reserve, 'Low 2 (b): ...a code that is not saved is rolled back with its count, and reported as nothing counted');
assertFalse(str_contains($r18Reserve, 'linkTrustGiveBackLiveFirstPlace('), 'Low 2 (b): ...so the reserve step has no separate give-back (which a database fault could stop, or which could give back a place whose live check is already queued)');

$r18Create = r18FunctionBody($r18Api, 'createDynamicRedirectForOwner');
assertContains("if (dynamicQrCancelLiveFirstCheck((int) \$row['redirectID'])) {\n                linkTrustGiveBackLiveFirstPlace(\$ownerUserId, \$place);", $r18Create, 'Low 2 (c): a refused new code gives its place back only when its waiting check was really closed');
$r18Cancel = r18FunctionBody($r18Api, 'dynamicQrCancelLiveFirstCheck');
assertTrue(str_contains($r18Cancel, 'function dynamicQrCancelLiveFirstCheck(int $redirectId): bool') && str_contains($r18Cancel, '$closed = ((int) $stmt->affected_rows > 0);') && str_contains($r18Cancel, 'return false;'), 'Low 2 (c): ...which it says only when it closed one (not when closing failed, nor when the queue job had already made the check)');
