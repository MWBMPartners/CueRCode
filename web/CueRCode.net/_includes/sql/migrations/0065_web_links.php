<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0065: short links for web-link codes, and encrypted
 *    addresses
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0065_web_links.php
 *
 * WHAT IT DOES (plain English):
 *   1. Two KINDS of link share tblQRRedirects from now on:
 *      - "editable": a dynamic code, made by a member who can change it;
 *      - "automatic": the short link made for an ordinary web-link QR code
 *        (decision 0127). Nobody edits it; it works until ended (0129).
 *      Every link that exists today is editable, which is what the column says
 *      by itself.
 *   2. A link can be ENDED: when, and why. The record is kept.
 *   3. Room for the stop code (shown once, only its fingerprint is stored) and
 *      for the note that Go2My.Link has erased its copy.
 *   4. tblLinkAddresses: where the addresses that links lead to are kept,
 *      ENCRYPTED (decision 0132). Every other column that used to hold an
 *      address holds a short reference to a row here instead. Addresses stay in
 *      their old columns until code encryption is switched on.
 *   5. A QR code remembers its automatic link, a retry label remembers the link
 *      it made, and an account can be marked "its addresses are already short".
 *
 * NO EXISTING RECORD IS CHANGED. It only ADDS things (decision 0074), so a test
 * site may apply it. Until it is applied, the site works as before.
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
 * @since       2026-12-24 (web-link short links, stage 1)
 * @see         ../../../_functions/fn_link_address.php
 * @see         ../../../_functions/fn_web_links.php
 */

return [
    'key'         => '0065_web_links',
    'description' => 'Short links for web-link codes, and encrypted storage for the addresses links lead to',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'linkKind',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `linkKind` ENUM('editable', 'automatic') NOT NULL DEFAULT 'editable' COMMENT 'editable = a dynamic code; automatic = the short link of a web-link code'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'endedAt',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `endedAt` DATETIME NULL COMMENT 'When the link was ended for good (NULL = not ended). UTC'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'endedReason',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `endedReason` VARCHAR(30) NULL COMMENT 'Why: unused, stop_code, code_deleted or account_erased'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'endTriedAt',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `endTriedAt` DATETIME NULL COMMENT 'Last try to tell Go2My.Link that the link has ended. UTC'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'endAppliedAt',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `endAppliedAt` DATETIME NULL COMMENT 'When Go2My.Link confirmed that the ended link no longer leads to its address. UTC'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'stopCodeHash',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `stopCodeHash` CHAR(64) NULL COMMENT 'Fingerprint of the stop code shown once to a visitor (emptied when used)'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'remoteErasedAt',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `remoteErasedAt` DATETIME NULL COMMENT 'When Go2My.Link confirmed it erased its copy and scan history. UTC'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'remoteEraseTriedAt',
            'sql'   => "ALTER TABLE `tblQRRedirects` ADD COLUMN `remoteEraseTriedAt` DATETIME NULL COMMENT 'Last try to have Go2My.Link erase it. UTC'",
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_kind_state',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_kind_state` (`linkKind`, `syncState`, `createdAt`)',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_kind_owner',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_kind_owner` (`ownerUserID`, `linkKind`, `createdAt`)',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_ended',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_ended` (`endedAt`, `endAppliedAt`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'webLinkID',
            'sql'   => "ALTER TABLE `tblQRCodes` ADD COLUMN `webLinkID` BIGINT UNSIGNED NULL COMMENT 'The automatic short link printed in this code (tblQRRedirects.redirectID). NULL = the code holds its content itself'",
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qrcodes_web_link',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qrcodes_web_link` (`webLinkID`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIRetryLabels',
            'name'  => 'redirectID',
            'sql'   => "ALTER TABLE `tblAPIRetryLabels` ADD COLUMN `redirectID` BIGINT UNSIGNED NULL COMMENT 'The automatic short link made for this request (NULL = none)'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'linksAlreadyShort',
            'sql'   => "ALTER TABLE `tblUsers` ADD COLUMN `linksAlreadyShort` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the addresses this account sends are already short, so they are never shortened again'",
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblGo2MyLinkCalls',
            'name'  => 'failed',
            'sql'   => "ALTER TABLE `tblGo2MyLinkCalls` ADD COLUMN `failed` TINYINT(1) NULL COMMENT '1 = no proper answer came, 0 = one did, NULL = not known (yet)'",
        ],
        [
            'type'  => 'create_table',
            'table' => 'tblLinkAddresses',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkAddresses` ('
                . ' `addressID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `addressRef` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT \'🔖 The reference other columns hold instead of the address\','
                . ' `addressText` TEXT NULL COMMENT \'🔐 The address, encrypted (NULL = emptied)\','
                . ' `contentKeyID` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔑 The name of the key it is encrypted with (NULL = emptied)\','
                . ' `redirectID` BIGINT UNSIGNED NULL COMMENT \'🔗 The link it belongs to (NULL = none, or not made yet)\','
                . ' `userID` INT UNSIGNED NULL COMMENT \'👤 Whose address it is (NULL = nobody signed in)\','
                . ' `purpose` VARCHAR(20) NOT NULL COMMENT \'🎯 link, check, flag, hit, compare or log\','
                . ' `siteCopy` VARCHAR(20) NULL COMMENT \'🏷️ The copy of the site that wrote it\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 First stored\','
                . ' `updatedAt` DATETIME NULL COMMENT \'🔄 Last change\','
                . ' `emptiedAt` DATETIME NULL COMMENT \'🧹 When the address was emptied (the record is kept). UTC\','
                . ' PRIMARY KEY (`addressID`),'
                . ' UNIQUE KEY `uq_link_address_ref` (`addressRef`),'
                . ' KEY `idx_link_address_link` (`redirectID`),'
                . ' KEY `idx_link_address_user` (`userID`),'
                . ' KEY `idx_link_address_key` (`contentKeyID`),'
                . ' KEY `idx_link_address_empty` (`emptiedAt`, `purpose`, `createdAt`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔐 #27 decision 0132: the addresses links lead to, encrypted. A link, its check, its flags and its log lines hold only a reference\'',
        ],
    ],
];
