<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Who owns a code (#228), without a database
 * ==============================================================================
 *
 * Path: tests/test_qr_code_owner.php
 *
 * The download rule and who a request is recorded as. The whole flow over real
 * HTTP and a real database is tests/integration/qr_code_owner_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#228)
 */

requireFn('fn_request_actor.php');
requireFn('fn_api_qrcodes.php');

// 📥 Download: owner, public flag, caller, maker.
assertTrue(qrCodeIsDownloadableBy(null, false, 2), '#228: an anonymously made code stays downloadable');
assertTrue(qrCodeIsDownloadableBy(null, false, 1, 1), '#228: the maker downloads an unsaved code');
assertFalse(qrCodeIsDownloadableBy(null, false, 2, 1), '#228: another account does not');
assertFalse(qrCodeIsDownloadableBy(null, false, null, 1), '#228: an unknown caller does not');
assertTrue(qrCodeIsDownloadableBy(1, false, 1, 1), '#228: a saved code: its owner');
assertFalse(qrCodeIsDownloadableBy(1, false, 2, 1), '#228: a saved code: nobody else');
assertTrue(qrCodeIsDownloadableBy(1, true, 2, 1), '#228: a public saved code: anybody signed in');

// 👤 Who an API request is recorded as.
$qcoWorkingKey = ['authenticated' => true, 'method' => 'api_key', 'apiKeyId' => 7, 'apiKeyUserId' => 3];
requestActorApiAuth($qcoWorkingKey);
assertEquals(['userID' => 3, 'apiKeyID' => 7], requestActor(), '#228: a working key: its account and the key');

requestActorApiAuth(null, true);
requestActorApiAuth(['authenticated' => false, 'method' => 'api_key', 'apiKeyId' => null]);
assertEquals(['userID' => null, 'apiKeyID' => null], requestActor(), '#228: a wrong key: nobody');

requestActorApiAuth(null, true);
requestActorApiAuth(['authenticated' => false, 'method' => 'anonymous', 'apiKeyId' => null]);
assertEquals(['userID' => null, 'apiKeyID' => null], requestActor(), '#228: no credentials on the API: nobody');

requestActorApiAuth(null, true);
assertEquals(['userID' => null, 'apiKeyID' => null], requestActor(), '#228: a page with nobody signed in: nobody');

// 🙅 The end-of-request email job records nobody, even during a key's request.
requestActorApiAuth($qcoWorkingKey);
requestActorSetNobody();
assertEquals(['userID' => null, 'apiKeyID' => null], requestActor(), '#228: the site\'s own work: not the key\'s account');
requestActorApiAuth(null, true);
$qcoEmail = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_email.php');
assertTrue(preg_match('/requestActorSetNobody\(\);\s+processEmailQueue\(CUERCODE_EMAIL_QUEUE_SHUTDOWN_BATCH\);/', $qcoEmail) === 1, '#228: the end-of-request email job does that before sending');

// 👤 The maker: recorded, else the key's account (needs a database), else none.
assertEquals(5, qrCodeMakerUserId(['madeByUserID' => '5', 'apiKeyID' => 9]), '#228: the recorded maker');
assertEquals(null, qrCodeMakerUserId(['madeByUserID' => null, 'apiKeyID' => null]), '#228: anonymous: no maker');
