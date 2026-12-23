<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0045: the activity log forgets real session ids (#227)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0045_hash_activity_log_session_ids.php
 *
 * WHAT IT DOES (plain English):
 *   The activity log kept each visitor's real session id. Anyone who could
 *   read the database could have used one to take over a session that was
 *   still live. New lines now keep only the first 16 characters of the id's
 *   SHA-256 hash (logActivityChecked(), fn_activity_log.php). This upgrade
 *   changes the older lines the same way, so they can still be matched with
 *   each other and with the error log. No line is removed and no other value
 *   changes.
 *
 * Only values longer than 16 characters are touched: a real PHP session id is
 * always at least 22 characters, and a hashed reference is exactly 16. So a
 * second run changes nothing. SHA2() and LEFT() give the same answer as PHP's
 * substr(hash('sha256', ...), 0, 16) on MySQL 8.0.13+ and MariaDB 10.6+
 * (decision 0012).
 *
 * ⚠️ It changes existing rows, so a test site may NOT apply it: it waits for
 *    the live site, and so does every upgrade after it (decision 0074).
 * ⚠️ A copy of the site still running program code from before #227 goes on
 *    writing real ids into the shared database after this has run.
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one.)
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
 * @since       2026-12-23 (#227)
 * @see         ../../../_functions/fn_activity_log.php - logActivityChecked()
 */

return [
    'key'         => '0045_hash_activity_log_session_ids',
    'description' => 'The activity log replaces real session ids with a short one-way reference (#227)',
    'steps'       => [
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblActivityLog',
            'label' => 'session ids become one-way references',
            'sql'   => 'UPDATE `tblActivityLog` SET `sessionID` = LEFT(SHA2(`sessionID`, 256), 16)'
                . ' WHERE `sessionID` IS NOT NULL AND CHAR_LENGTH(`sessionID`) > 16',
        ],
    ],
];
