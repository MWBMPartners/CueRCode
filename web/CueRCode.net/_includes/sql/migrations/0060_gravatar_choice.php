<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0060: a member's Gravatar choice (decision 0100, #219)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0060_gravatar_choice.php
 *
 * WHAT IT DOES (plain English):
 *   Gravatar is an outside service that keeps profile pictures against email
 *   addresses. The site used to ask it for every signed-in member's picture.
 *   The owner decided it is OFF unless a member switches it on in their account
 *   (decision 0100). This adds the column that remembers that choice. Everyone
 *   starts with it off. Until the upgrade is applied, everyone counts as off
 *   (fn_auth.php userGravatarChosen()).
 *
 * It only ADDS one column, with a default (decision 0074), so a test site may
 * apply it. Numbers 0045-0059 are left free for other work.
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
 * @since       2026-12-01 (decision 0100, #219)
 * @see         docs/decisions/0100-gravatar-is-off-unless-a-member-chooses-it.md
 */

return [
    'key'         => '0060_gravatar_choice',
    'description' => 'Members can choose to show their Gravatar picture; it is off unless they switch it on (#219)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'useGravatar',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `useGravatar` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0'
                . ' COMMENT \'🖼️ 1 = the member chose to show their Gravatar picture (decision 0100; off for everyone to start)\'',
        ],
    ],
];
