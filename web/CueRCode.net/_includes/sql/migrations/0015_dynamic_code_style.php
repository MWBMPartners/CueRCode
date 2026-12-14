<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0015: each dynamic code keeps the style chosen for it (decision 0054, #167)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0015_dynamic_code_style.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0054: a dynamic code made on the generator page uses the
 *   colours, logo and frame chosen there. Its picture is not always drawn at
 *   once (it may wait for its link-safety check, and the member can make a
 *   new picture at any time), so the style is kept with the code:
 *     - styleJSON: the chosen style, as text (the generator's own style
 *       fields only; an uploaded logo is kept inside it, at most about 3 MB);
 *       checked again every time it is used. NULL = the plain style.
 *   It is removed when the owner deletes their account.
 *
 * Nothing switches anything on, and existing codes keep the plain style.
 * Every step checks the live database first, so the upgrade is safe to run
 * again and to finish after stopping half-way.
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
 * @since       2026-11-29 (decision 0054, #167)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_style.php - how the style is checked, kept and used
 * @see         docs/decisions/0054
 */

return [
    'key'         => '0015_dynamic_code_style',
    'description' => 'Each dynamic code keeps the picture style (colours, logo, frame) chosen when it was made (decision 0054)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'styleJSON',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `styleJSON` MEDIUMTEXT NULL'
                . ' COMMENT \'🎨 The picture style chosen when the code was made (decision 0054): the generator style fields as JSON text, checked again on every use; NULL = the plain style\''
                . ' AFTER `qrID`',
        ],
    ],
];
