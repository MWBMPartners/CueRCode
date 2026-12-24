<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0061: labels that make repeating an API call safe (#236)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0061_api_retry_labels.php
 *
 * WHAT IT DOES (plain English):
 *   When the answer to "make a code" is lost on the way, an app cannot tell
 *   whether the code was made. If it asks again it may get a second one. An app
 *   may now send its own label with the request (the `Idempotency-Key`
 *   header): the same label and request give back the same code. This adds one
 *   table that remembers, for each label, which code it made.
 *
 * WHAT IS NOT KEPT: the label itself, the request, the answer and the contents
 * (decision 0106). The label is kept scrambled, and the request only as a keyed
 * fingerprint, which is emptied when the label's time is up.
 *
 * Records stay (decision 0120): a label that has ended keeps its row, with when
 * and why. `activeLabel` is filled only while the label counts, and may be there
 * only once; it is emptied when the label ends, so the same label can be used
 * again later.
 *
 * It only ADDS a table (decision 0074), so a test site may apply it. Until it is
 * applied the header is ignored, as it always was.
 *
 * ⚠️ This file is DATA, not code: it only returns an array. It is read by
 *    _functions/fn_migrations.php, which checks every step before it runs.
 *    Never edit it after it has been applied anywhere - put new work in a new
 *    numbered file.
 *
 * @package     CueRCode
 * @subpackage  Database
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         ../../../_functions/fn_api_retry.php
 */

return [
    'key'         => '0061_api_retry_labels',
    'description' => 'API: an app may label a request, so that sending it again gives back the same code (#236)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblAPIRetryLabels',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblAPIRetryLabels` ('
                . ' `retryLabelID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `userID` INT UNSIGNED NULL COMMENT \'👤 The account the label belongs to (NULL = an API key with no account)\','
                . ' `apiKeyID` INT UNSIGNED NULL COMMENT \'🔑 The key it was first sent with (NULL = the website)\','
                . ' `siteCopy` VARCHAR(20) NOT NULL COMMENT \'🏷️ The copy of the site it was sent to; each copy has its own labels\','
                . ' `labelHash` CHAR(64) NULL COMMENT \'🔐 The label, scrambled with a key (emptied when the account is erased)\','
                . ' `activeLabel` CHAR(64) NULL COMMENT \'🚦 The same, only while the label counts (NULL = it has ended)\','
                . ' `requestHash` CHAR(64) NULL COMMENT \'🔏 Keyed fingerprint of the request (emptied when the label ends)\','
                . ' `qrID` BIGINT UNSIGNED NULL COMMENT \'🔗 The code that was made (NULL = none yet, or none)\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 First sent\','
                . ' `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP COMMENT \'🔄 Last change\','
                . ' `completedAt` DATETIME NULL COMMENT \'✅ When its code was finished (NULL = not finished)\','
                . ' `expiresAt` DATETIME NOT NULL COMMENT \'⏳ When the label stops counting\','
                . ' `endedAt` DATETIME NULL COMMENT \'🚫 When it was ended (NULL = it counts)\','
                . ' `endedReason` VARCHAR(30) NULL COMMENT \'❓ expired, failed, interrupted, not_kept, account_erased or account_expired\','
                . ' PRIMARY KEY (`retryLabelID`),'
                . ' UNIQUE KEY `uq_retry_active_label` (`activeLabel`),'
                . ' KEY `idx_retry_user` (`userID`),'
                . ' KEY `idx_retry_code` (`qrID`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔁 #236: the code made for each label an app sent with a request, so a repeated request makes no second one\'',
        ],
    ],
];
