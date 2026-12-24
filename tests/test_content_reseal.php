<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Encrypting older codes and changing keys, without a database (#232)
 * ==============================================================================
 *
 * Path: tests/test_content_reseal.php
 *
 * The job itself is tested against a real database in
 * tests/integration/content_reseal_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

requireFn('fn_content_reseal.php');

// 🧭 A copy that cannot tell which it is does nothing, before asking anything.
assertEquals('copy_unknown', contentResealRun('unknown')['skipped'], 'an unknown copy does nothing');
assertContains('1 = 0', contentResealOwnStylesSql('unknown')['sql'], 'and no dynamic code is its own');
assertEquals('', contentResealOwnStylesSql('live')['sql'], 'live acts for every copy');

// 🚦 The gate: off, and unreadable, never go on to the keys.
assertEquals(['off', null], [contentResealGate('live', false)['skipped'], contentResealGate('live', false)['write']], 'switched off: nothing');
assertEquals(['switch', null], [contentResealGate('live', null)['skipped'], contentResealGate('live', null)['write']], 'switch not readable: nothing');

// ⚖️ Do the copies agree?
$ceCopy = static function (string $ceName, string $ceCurrent, int $ceAgo, array $ceHeld): array {
    return ['copy' => $ceName, 'current' => $ceCurrent, 'at' => '2026-12-23 10:00:00', 'ago' => $ceAgo, 'held' => $ceHeld];
};
$ceLive  = $ceCopy('live', 'new', 5, ['new' => 'same', 'old' => 'same']);
$ceCases = [
    'only live'                                     => [true, []],
    'both write with the new key'                   => [true, [$ceCopy('alpha', 'new', 60, ['new' => 'same'])]],
    'a test copy still writes with the old key'     => [false, [$ceCopy('alpha', 'old', 60, ['new' => 'same', 'old' => 'same'])]],
    'a test copy has no key'                        => [false, [$ceCopy('beta', CUERCODE_CONTENT_KEY_NONE, 60, [])]],
    'a test copy has a different key, same name'    => [false, [$ceCopy('beta', 'new', 60, ['new' => 'other'])]],
    'a test copy has not compared its key yet'       => [false, [$ceCopy('beta', 'new', 60, ['new' => 'unchecked'])]],
    'its note says something unknown'               => [false, [$ceCopy('beta', 'new', 60, ['new' => 'maybe'])]],
    'its note does not say it holds it'             => [false, [$ceCopy('beta', 'new', 60, [])]],
    'a copy last heard from two days ago'           => [true, [$ceCopy('rc', 'old', 172800, ['old' => 'same'])]],
    'a copy heard from exactly a day ago counts'    => [false, [$ceCopy('rc', 'old', CUERCODE_CONTENT_COPY_HEARD, ['old' => 'same'])]],
];
foreach ($ceCases as $ceWhat => $ceCase) {
    assertEquals($ceCase[0], contentResealCopiesProblem(array_merge([$ceLive], $ceCase[1]), 'new') === '', 'may codes be moved: ' . $ceWhat);
}
assertTrue(preg_match('/^[A-Za-z0-9_-]{1,32}$/D', CUERCODE_CONTENT_KEY_NONE) === 0, 'the word for "no key" can never be a key\'s name');
assertTrue(strlen(siteCopyScopedName(CUERCODE_JOB_CONTENT_HELD_KEY . str_repeat('k', 32), 'alpha')) <= 64, 'the longest note name fits its column');

// 🗝️ No message about a missing or wrong key leaves out keeping the old one.
foreach ([['alpha', 'old', ['old' => 'same']], ['alpha', 'new', ['new' => 'other']], ['alpha', 'new', []]] as $ceSaid) {
    assertContains(CUERCODE_CONTENT_KEEP_KEYS, contentResealCopiesProblem([$ceCopy($ceSaid[0], $ceSaid[1], 60, $ceSaid[2])], 'new'), 'the message says to keep the old key');
}
assertContains('keeping a safe copy of the old one', CUERCODE_CONTENT_KEEP_KEYS, 'in those words');

// 🔗 The usual file name is used when a record names none.
assertEquals('qrcodes/AB.png', contentResealStoredPath(['qrUUID' => 'AB', 'qrFilePath' => null, 'qrOutputFormat' => ' PNG ']), 'no stored path: the usual name');
assertEquals('qrcodes/x.svg', contentResealStoredPath(['qrUUID' => 'AB', 'qrFilePath' => 'qrcodes/x.svg', 'qrOutputFormat' => 'png']), 'else the stored one');
assertEquals(intdiv(CUERCODE_CONTENT_RESEAL_MAX_FILE * 7, 5), CUERCODE_CONTENT_RESEAL_MAX_SEALED, 'an encrypted file may be 1.4 times as large');
assertTrue(CUERCODE_CONTENT_RESEAL_MAX_SEALED > (CUERCODE_CONTENT_RESEAL_MAX_FILE + 1000) * 4 / 3, 'which holds the largest picture encrypted');

// 🚦 "Finished" is not said plainly while something is wrong.
$ceRan = ['lastRun' => ['value' => 'done'], 'unopened' => 0, 'damaged' => 0, 'missing' => ['finished' => true, 'total' => 0]];
assertEquals('done', contentResealRunState($ceRan), 'finished');
foreach ([['unopened' => 1], ['damaged' => 1], ['missing' => ['finished' => false, 'total' => 2]]] as $ceWrong) {
    assertEquals('gaps', contentResealRunState(array_merge($ceRan, $ceWrong)), 'not plainly finished: ' . json_encode($ceWrong));
}
assertEquals('off', contentResealRunState(array_merge($ceRan, ['lastRun' => ['value' => 'off'], 'unopened' => 1])), 'any other state is shown as it is');

// 🔎 What is picked.
assertContains('`contentKeyID` IS NULL AND `tblQRCodes`.`contentSealed` IS NULL', contentResealWaitingSql(), 'a half-encrypted record is not picked as a readable one');
assertContains('`deletedAt` IS NULL', contentResealWaitingSql(), 'nor a deleted one');
assertEquals('cs1:key\\_1:%', contentResealStylePrefix('key_1'), 'a "_" in a key\'s name is not a wildcard');
foreach (['`userID` IS NULL', '`madeByUserID` IS NULL', '`apiKeyID` IS NULL', '`keepUntil` IS NULL', "`typeName` = 'dynamic_url'", 'NOT EXISTS (SELECT 1 FROM `tblQRRedirects`'] as $cePart) {
    assertContains($cePart, codeRetentionUndatedSql(), 'an old code gets a last day only when: ' . $cePart);
}
assertEquals(7, CUERCODE_CODE_OLD_GRACE_DAYS, 'never less than 7 days');

// 🏷️ The key a picture file needs.
$ceFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_ce_' . bin2hex(random_bytes(6));
mkdir($ceFolder, 0700);
$ceFiles = ['a.png' => ['PNG', ''], 'b.png.sealed' => ["key_1\nxxxx", 'key_1'], 'c.png.sealed' => ['no first line', null], 'd.png.sealed' => ['', null]];
foreach ($ceFiles as $ceName => $ceFile) {
    file_put_contents($ceFolder . DIRECTORY_SEPARATOR . $ceName, $ceFile[0]);
    assertEquals($ceFile[1], contentStorePictureFileKey($ceFolder . DIRECTORY_SEPARATOR . $ceName), 'the key of ' . $ceName);
    unlink($ceFolder . DIRECTORY_SEPARATOR . $ceName);
}
assertEquals(null, contentStorePictureFileKey($ceFolder . DIRECTORY_SEPARATOR . 'gone.png.sealed'), 'a file that is not there: cannot be told');
rmdir($ceFolder);

// 🗝️ What the admin page says about a key.
$ceUse    = ['codes' => 0, 'styles' => 0, 'files' => 0];
$ceStatus = ['current' => 'new', 'copies' => [$ceLive], 'files' => ['finished' => true, 'unknown' => 0], 'keys' => ['new' => $ceUse, 'old' => $ceUse]];
assertEquals('current', contentResealKeyWords($ceStatus, 'new')['state'], 'the key in use');
assertEquals('unused', contentResealKeyWords($ceStatus, 'old')['state'], 'an old key nothing needs');
foreach (['codes', 'styles', 'files'] as $ceKind) {
    $ceNeeded = $ceStatus;
    $ceNeeded['keys']['old'][$ceKind] = 1;
    assertEquals('needed', contentResealKeyWords($ceNeeded, 'old')['state'], 'one of its ' . $ceKind . ' left: still needed');
}
$ceOther           = $ceStatus;
$ceOther['copies'] = [$ceLive, $ceCopy('alpha', 'old', 900000, ['old' => 'same'])];
assertEquals('needed', contentResealKeyWords($ceOther, 'old')['state'], 'a copy that last said it writes with it: still needed, however long ago');
foreach ([null, ['finished' => false, 'unknown' => 0], ['finished' => true, 'unknown' => 1]] as $ceSeen) {
    $ceUnsure          = $ceStatus;
    $ceUnsure['files'] = $ceSeen;
    assertEquals('unsure', contentResealKeyWords($ceUnsure, 'old')['state'], 'not every file could be checked: never "not needed"');
}

// 🗣️ What the job says.
$ceZero = ['ok' => true, 'skipped' => '', 'why' => '', 'codes' => 0, 'noPicture' => 0, 'styles' => 0, 'cleared' => 0, 'dated' => 0, 'stuck' => 0, 'left' => 0, 'pictureLeft' => 0, 'unopened' => 0, 'clockGap' => 0];
assertEquals(['lines' => [], 'problems' => []], contentResealLines($ceZero), 'nothing done, nothing said');
foreach (['off', 'busy', 'upgrade'] as $ceSkipped) {
    assertEquals(['lines' => [], 'problems' => []], contentResealLines(array_merge($ceZero, ['skipped' => $ceSkipped])), $ceSkipped . ' is not a problem');
}
foreach (['copy_unknown', 'clock', 'switch', 'key', 'copies', 'folder'] as $ceSkipped) {
    assertContains('nothing was', implode(' ', contentResealLines(array_merge($ceZero, ['skipped' => $ceSkipped]))['problems']), $ceSkipped . ' is reported, and that nothing was changed');
}
assertContains('3 stored code(s) encrypted with the current key (1 of them have no picture file).', implode(' ', contentResealLines(array_merge($ceZero, ['codes' => 3, 'noPicture' => 1]))['lines']), 'codes are counted');
assertContains('left as they are', implode(' ', contentResealLines(array_merge($ceZero, ['stuck' => 2]))['problems']), 'what cannot be opened is a problem');

assertContains('left as it was', implode(' ', contentResealLines(array_merge($ceZero, ['pictureLeft' => 1]))['problems']), 'so is a picture that cannot be used');
assertContains('cannot be opened', implode(' ', contentResealLines(array_merge($ceZero, ['unopened' => 1]))['problems']), 'and a finished code that no longer opens');

// 🔐 The order of the steps, and the page.
$ceSource = php_strip_whitespace(CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php');
assertTrue(!str_contains($ceSource, 'getConfig('), 'no setting is read through getConfig(), which answers a failed read with a default');
$ceOnce = substr($ceSource, (int) strpos($ceSource, 'function contentResealCodeOnce('));
$ceOnce = substr($ceOnce, 0, (int) strpos($ceOnce, 'function contentResealClear('));
$ceSteps = ['contentStoreWritePicture(', 'contentStoreReadPicture($newPath', 'begin_transaction()', 'contentResealReadRow($qrID, $copy, true) === $row', 'UPDATE `tblQRCodes`', '->commit()', "!@unlink(\$picture['path'])"];
$ceAt    = -1;
foreach ($ceSteps as $ceStep) {
    $ceNext = strpos($ceOnce, $ceStep);
    assertTrue($ceNext !== false && $ceNext > $ceAt, 'in this order: ' . $ceStep);
    $ceAt = (int) $ceNext;
}
assertEquals(1, substr_count($ceOnce, "unlink(\$picture['path'])"), 'the old picture is removed in one place only');
$cePage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'code-encryption' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(!str_contains($cePage, '<form') && !str_contains($cePage, 'dbQuery('), 'the admin page only shows things');
assertTrue(!str_contains($cePage, 'contentStoreKeys(') && !str_contains($cePage, "['key']"), 'and never touches a key itself');
$ceCron = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
assertTrue(strpos($ceCron, 'codeRetentionRun()') < strpos($ceCron, 'contentResealRun('), 'the every-minute job runs it, after the deletions');
