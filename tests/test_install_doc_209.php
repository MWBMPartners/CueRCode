<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - docs/INSTALL.md and the installer after the dynamic-QR review (#209)
 * ==============================================================================
 *
 * Path: tests/test_install_doc_209.php
 *
 *   1. The owner-only list names the Go2My.Link side, the Web Risk key, the
 *      abuse mailbox, the daily cron job, held codes and the plan wording.
 *   2. No upgrade number is written that can go stale ("at the time of
 *      writing"); section 7c sends the owner to migrate.php --status instead.
 *   3. Section 7d is a plain checklist of the Go2My.Link side, and 7e says
 *      how to settle held codes.
 *   4. The installer checks the recommended intl extension, as a warning
 *      that never stops the install.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 */

requireFn('fn_install_checks.php');

$idDoc = (string) file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'INSTALL.md');
$idOwner = substr($idDoc, (int) strpos($idDoc, '> **Owner-only steps.**'), (int) strpos($idDoc, '## 0.') - (int) strpos($idDoc, '> **Owner-only steps.**'));

// ✅ 1. The owner-only list
foreach (['Go2My.Link side' => 'section 7d', 'Google Web Risk key' => 'billing', 'abuse mailbox' => 'abuse@cuercode.net', 'daily dynamic-code cron job' => 'CUERCODE_SITE_COPY=live', 'held code' => '/admin/held-codes/', 'coming soon' => '/admin/plans/'] as $idItem => $idDetail) {
    assertTrue(str_contains($idOwner, $idItem) && str_contains($idOwner, $idDetail), 'owner-only list names: ' . $idItem);
}

// ✅ 2. No upgrade number that can go stale
assertFalse(preg_match('/`00[0-9]{2}`? at the time of writing/', $idDoc) === 1, 'no "upgrade 00NN at the time of writing" that goes stale');
$id7c = substr($idDoc, (int) strpos($idDoc, '### 7c.'), 2500);
assertTrue(str_contains($id7c, 'migrate.php --status') && str_contains($id7c, 'highest-numbered file'), '7c sends the owner to migrate.php --status, not to a written number');

// ✅ 3. The Go2My.Link checklist and held codes
$id7d = substr($idDoc, (int) strpos($idDoc, '### 7d.'), (int) strpos($idDoc, '### 7e.') - (int) strpos($idDoc, '### 7d.'));
foreach (['plan with API access', 'never deleted', 'default short domain', 'cuercode.integration_enabled', 'cuercode.allow_external_shortcode', 'qr:link', '#276', 'api.default_per_minute', '#327', '#259'] as $idNeedle) {
    assertContains($idNeedle, $id7d, '7d checklist: ' . $idNeedle);
}
assertTrue(substr_count($id7d, '- [ ]') >= 9, '7d is a tick-list');
$id7e = substr($idDoc, (int) strpos($idDoc, '### 7e.'), 3000);
foreach (['Check again now', 'Confirm it exists', 'Mark as not made', 'nothing is sent to Go2My.Link'] as $idNeedle) {
    assertContains($idNeedle, $id7e, '7e: ' . $idNeedle);
}
assertFalse(str_contains($idDoc, 'An alpha test database sets the short-link address'), 'the wrong alpha guidance is gone (test copies share the live database, decisions 0071-0072; #210)');

// ✅ 4. The installer's intl check
$idRecommended = installRecommendedExtensions();
assertTrue(isset($idRecommended['intl']), 'intl is a recommended extension');
assertTrue(!isset(installRequiredExtensions()['intl']), '...and not a required one (the install never stops for it)');
$idMissing = installRecommendedExtensionChecks(['mysqli']);
assertTrue($idMissing[0]['ok'] === false && str_contains($idMissing[0]['message'], 'Recommended, not required'), 'missing intl: a plain "recommended, not required" message');
assertTrue(installRecommendedExtensionChecks(['INTL'])[0]['ok'] === true, 'intl loaded (any capitals): fine');
$idInstaller = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(str_contains($idInstaller, 'installRecommendedExtensionChecks(get_loaded_extensions())') && str_contains($idInstaller, "'ok' => true,\n        'warning' => !\$extCheck['ok'],"), 'the installer shows it as a warning row that never blocks');
assertContains('intl', $idDoc, 'INSTALL.md mentions intl');
