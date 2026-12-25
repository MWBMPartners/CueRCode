<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0071: every address a suspension blocks
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0071_blocked_addresses.php
 *
 * WHAT IT DOES (plain English):
 *   The owner of a dynamic code can change where it leads after somebody has
 *   reported it. Upgrade 0067 keeps one fingerprint for a suspended code: that of
 *   the address it leads to at that moment, which may then be a harmless one,
 *   while the reported address stays free to use. This adds a small table with
 *   the fingerprint of EVERY address a suspension blocks:
 *     - "reported": the code led there when somebody reported it;
 *     - "current":  the code led there when it was suspended, and that address
 *       is blocked as well (it was reported too, an admin said it is harmful, or
 *       nobody had reported anything).
 *   When the suspension is lifted, the fingerprints are emptied and the date is
 *   noted; the records stay (decision 0120). No address can be worked out from a
 *   fingerprint.
 *
 * NO EXISTING RECORD IS CHANGED. It only ADDS a table (decision 0074), so a test
 * site may apply it. Until it is applied, a suspension blocks the address the
 * code leads to at that moment, as before.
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
 * @since       2026-12-25 (web-link short links, #225 third review)
 * @see         ../../../_functions/fn_web_links.php
 */

return [
    'key'         => '0071_blocked_addresses',
    'description' => 'Block the address that was reported, also when the code\'s owner has changed it since',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblSuspendedAddresses',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblSuspendedAddresses` ('
                . ' `suspendedAddressID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `redirectID` BIGINT UNSIGNED NOT NULL COMMENT \'🔗 The suspended code (tblQRRedirects)\','
                . ' `reportID` BIGINT UNSIGNED NULL COMMENT \'📣 The first report that named this address (NULL = none)\','
                . ' `addressKind` ENUM(\'reported\', \'current\') NOT NULL COMMENT \'🎯 reported = it led there when it was reported; current = when it was suspended\','
                . ' `blockedAddressHash` CHAR(73) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔐 Which key, then a keyed fingerprint of the address (NULL = emptied)\','
                . ' `createdAt` DATETIME NOT NULL COMMENT \'📅 When the code was suspended. UTC\','
                . ' `liftedAt` DATETIME NULL COMMENT \'↩️ When the suspension was lifted (NULL = the address is still blocked). UTC\','
                . ' PRIMARY KEY (`suspendedAddressID`),'
                . ' KEY `idx_suspended_address_hash` (`blockedAddressHash`),'
                . ' KEY `idx_suspended_address_code` (`redirectID`, `liftedAt`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🚫 #225 decision 0135: the addresses that suspended codes block for new codes, only as fingerprints\'',
        ],
    ],
];
