<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0027: the calls to Go2My.Link counted by the hour (#212 M1)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0027_go2mylink_calls_by_hour.php
 *
 * WHAT IT DOES (plain English):
 *   Go2My.Link counts each organisation's calls over the last 24 hours (5,000
 *   by default). Past that it answers "too many" with a wait of a whole day,
 *   and before #212 CueRCode then sent nothing at all for a day - takedowns
 *   included (round-twenty-one check, M1). This upgrade adds one small table
 *   so CueRCode can stay under its own daily number instead:
 *
 *   tblGo2MyLinkCallHours - for each hour (UTC), how many calls CueRCode made
 *   to Go2My.Link, everyone together, and how many of them were takedowns.
 *   Before a member's or a scheduled job's call, the hours that overlap the
 *   last 24 are added up; while only the takedowns' daily reserve is left,
 *   members and the jobs wait (takedowns never do). Hours older than two
 *   days are removed as new ones are written. No personal data: no address,
 *   code or account.
 *
 * Nothing switches anything on. The step checks the live database first, so
 * the upgrade is safe to run again. Until it is applied the day is not
 * counted (the minute still is).
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one. Earlier upgrades are not
 * edited.)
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
 * @since       2026-11-30 (#212)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_go2mylink.php - go2mylinkPaceTake(), go2mylinkPaceDayUsed()
 */

return [
    'key'         => '0027_go2mylink_calls_by_hour',
    'description' => 'The calls to Go2My.Link are counted by the hour, so CueRCode stays under its daily number and keeps some for takedowns (#212)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblGo2MyLinkCallHours',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblGo2MyLinkCallHours` ('
                . ' `callHour` DATETIME NOT NULL COMMENT \'🕐 The hour (UTC, minutes and seconds 0)\','
                . ' `calls` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔢 Calls made to Go2My.Link in that hour, everyone together\','
                . ' `priorityCalls` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🚨 Of those, calls made for takedowns\','
                . ' PRIMARY KEY (`callHour`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'📅 #212: the calls to Go2My.Link in each hour, so every process together stays under the daily number\'',
        ],
    ],
];
