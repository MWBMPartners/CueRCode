<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0041: when a takedown started waiting again (#214)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0041_takedown_waiting_since.php
 *
 * WHAT IT DOES (plain English):
 *   A takedown that Go2My.Link keeps refusing is tried again with growing
 *   gaps: 1, 2, 4 ... minutes, then once an hour (#212 round 23 M2). The gap
 *   was measured from the moment the code was SUSPENDED. A takedown that
 *   must be sent again much later (an owner's change landed after it, or the
 *   daily comparison found the link pointing elsewhere) therefore waited a
 *   whole hour after a single failed try, because the suspension was days
 *   old (round-twenty-four check, M2).
 *
 *   This upgrade adds one empty column to tblQRRedirects,
 *   suspensionWaitingSince: when the takedown last started waiting for
 *   Go2My.Link again. The gaps, and the "takedown not confirmed" email to the
 *   Global Admins, count from it (or from the suspension when it is empty).
 *
 * It only ADDS an empty column (decision 0074), so a test copy may apply it.
 * Until it is applied everything works as before (the gaps count from the
 * suspension).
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
 * @since       2026-11-30 (#214 M2)
 * @see         ../../../_functions/fn_dynamic_qr_takedown.php - dynamicQrTakedownClockSql()
 */

return [
    'key'         => '0041_takedown_waiting_since',
    'description' => 'A takedown sent again later backs off from when it started waiting again, not from the suspension (#214)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'suspensionWaitingSince',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `suspensionWaitingSince` DATETIME NULL'
                . ' COMMENT \'⏱️ When the takedown last started waiting for Go2My.Link again (empty = since the suspension)\'',
        ],
    ],
];
