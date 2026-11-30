<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-five check findings (#210): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round25_review_fixes.php
 *
 *   M1  Only the live copy queues or sends email (emailCopyRefusal()): a
 *       test copy's email would go out from live's queue with live's
 *       account. The admin screens say so. (The real queue is checked in
 *       section K of tests/integration/site_copy_values_real_mysql.php.)
 *
 * NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 round twenty-five)
 * @see         .claude/plans/launch-round25-review-report.md
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_email.php');
requireFn('fn_admin_settings.php');

// ==============================================================================
// ✉️ M1: only the live copy queues or sends email
// ==============================================================================
assertEquals('', emailCopyRefusal('live'), 'M1: the live copy may send email');
foreach (['alpha', 'beta', 'rc'] as $r25Copy) {
    assertContains('sends no email until the list of testers', emailCopyRefusal($r25Copy), 'M1: the ' . $r25Copy . ' test copy sends no email (decision 0075 list not built)');
}
assertContains('cannot tell which copy it is', emailCopyRefusal('unknown'), 'M1: a copy that cannot tell which copy it is sends no email');

foreach (['alpha', 'unknown'] as $r25Copy) {
    siteCopyValuesPretend($r25Copy);
    assertEquals(false, queueEmail('someone@example.invalid', 'verification', ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A']), 'M1: queueEmail() as ' . $r25Copy . ' queues nothing');
    $r25Sent = sendEmailNow('someone@example.invalid', 'Subject', '<p>Body</p>');
    assertTrue($r25Sent[0] === false && str_contains((string) $r25Sent[1], 'skipped:') && str_contains((string) $r25Sent[1], 'email'), 'M1: sendEmailNow() as ' . $r25Copy . ' sends nothing (' . (string) $r25Sent[1] . ')');
}
siteCopyValuesPretend(null);

$r25Registry = adminSettingsRegistry();
$r25Note = adminSettingsRenderField($r25Registry['email_enabled'], ['state' => ['exists' => true, 'hasValue' => true, 'value' => '1', 'siteCopy' => ['copy' => 'alpha', 'group' => 'own', 'source' => 'copy', 'copyState' => 'ready', 'live' => ['exists' => true, 'hasValue' => true, 'value' => '1']]]]);
assertContains('sends no email at all until the list of testers', $r25Note, 'M1: the test site\'s email switch says no email is sent, whatever it says');
$r25LiveNote = adminSettingsRenderField($r25Registry['email_enabled'], ['state' => ['exists' => true, 'hasValue' => true, 'value' => '1']]);
assertFalse(str_contains($r25LiveNote, 'list of testers'), 'M1: the live switch is drawn as before');
$r25Index = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("adminStatusHtml('bad', 'Off: ' . \$adminEmailCopyRefusal . '.')", $r25Index, 'M1: the admin home page says email is off on a test copy, and why');
