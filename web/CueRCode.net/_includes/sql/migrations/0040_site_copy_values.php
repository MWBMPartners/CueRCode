<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0040: each test copy's own settings (#210 P3)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0040_site_copy_values.php
 *
 * WHAT IT DOES (plain English):
 *   The live site and the test sites (alpha, beta and release-candidate "rc")
 *   are separate copies of the program that share ONE database (decisions
 *   0071, 0072). A test site must be able to keep settings of its own without
 *   touching live's (decisions 0073 and 0083), so this upgrade adds:
 *
 *   1. tblSiteCopyValues - one row for each setting a test copy has given its
 *      own value. A test copy reads its own row first and otherwise follows
 *      the live value (Go2My.Link's D-070). The live copy never reads this
 *      table. A secret is stored encrypted, the same way as in tblSettings.
 *      The dataKind column says what kind of value a row is ('setting' for
 *      now); plans, prices and limits will use it too.
 *
 *   2. tblGo2MyLinkCalls.paceKey - which Go2My.Link API key a pacing row
 *      belongs to (round-twenty-one check, L7). Go2My.Link counts calls per
 *      key, so a test copy with its own key keeps its own count and its own
 *      "wait" (429) instead of using up, or pausing, live's. Live's rows keep
 *      the empty value, so live counts exactly as before.
 *
 * Both steps only ADD (decision 0074): a new table and a column with a
 * default, so a test copy may apply this upgrade. Nothing switches anything
 * on. Until it is applied, the live site works exactly as before, and a test
 * site shows live's values (never live's keys, addresses or switches - those
 * stay unset there), saves nothing and shows a red banner to its admins.
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one. Earlier upgrades are not
 * edited. The numbers 0028 to 0039 are left for other work in progress.)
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
 * @since       2026-11-30 (#210 P3)
 * @see         ../../../_functions/fn_site_copy_values.php - the reader and writer
 * @see         ../../../_functions/fn_go2mylink.php - go2mylinkPaceTake()
 * @see         docs/decisions/0083-settings-groups-for-test-sites.md
 */

return [
    'key'         => '0040_site_copy_values',
    'description' => 'Test sites keep their own settings, and each Go2My.Link key is paced on its own (#210)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblSiteCopyValues',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblSiteCopyValues` ('
                . ' `siteCopyValueID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `siteCopy` ENUM(\'alpha\',\'beta\',\'rc\') NOT NULL COMMENT \'🧪 The test copy this value belongs to (never live)\','
                . ' `dataKind` VARCHAR(30) NOT NULL COMMENT \'📂 What kind of value: setting (plans, prices and limits later)\','
                . ' `rowKey` VARCHAR(255) NOT NULL COMMENT \'🏷️ The live row it stands in for, for example the settingKey\','
                . ' `valueText` MEDIUMTEXT NULL COMMENT \'💾 This copy\'\'s value (encrypted when isEncrypted = 1)\','
                . ' `valueType` VARCHAR(20) NOT NULL DEFAULT \'string\' COMMENT \'📝 How to read it when live has no such row (string, integer, boolean, json...)\','
                . ' `isEncrypted` TINYINT(1) NOT NULL DEFAULT 0 COMMENT \'🔐 1 = a secret: valueText, when not empty, is encrypted (AES-256-GCM, its own salt)\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 When this copy first got its own value\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'📅 When it last changed\','
                . ' PRIMARY KEY (`siteCopyValueID`),'
                . ' UNIQUE KEY `uq_site_copy_value` (`siteCopy`, `dataKind`, `rowKey`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🧪 #210: what each test copy has set for itself; the live copy never reads it\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblGo2MyLinkCalls',
            'name'  => 'paceKey',
            'sql'   => 'ALTER TABLE `tblGo2MyLinkCalls` ADD COLUMN `paceKey` CHAR(16) NOT NULL DEFAULT \'\''
                . ' COMMENT \'🔑 Whose count: empty = the live copy; otherwise a short one-way code of a test copy\'\'s Go2My.Link address and key\'',
        ],
    ],
];
