<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0019: records of made pictures forget uploaded logos (#195 M1)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0019_forget_uploaded_logo_pictures.php
 *
 * WHAT IT DOES (plain English):
 *   Every picture the generator makes is recorded in tblQRCodes with the
 *   choices it was made with (qrOptions). Until #195, when the person had
 *   uploaded their own logo, that record also kept the logo's picture - twice
 *   (as the logo itself and as logo_data), up to about 5.3 MB a record, and
 *   still after the picture was set aside or the account was deleted. The
 *   privacy notice (sections 2.3 and 7.2) says an uploaded logo is not kept.
 *
 *   New records no longer keep it (qrOptionsForStorage(), fn_qr_generate.php).
 *   This upgrade cleans the records made before: in each one the uploaded
 *   logo's picture is replaced by the word "upload" (so the record still says
 *   an uploaded logo was used), and the second copy (logo_data) is removed.
 *   Logos of the site's own (a number) and emoji are not touched, and nothing
 *   else in the record changes.
 *
 * Both steps only match records that still hold an uploaded logo, so the
 * upgrade is safe to run again (a second run changes nothing). Works on
 * MySQL 8.0.13+ and MariaDB 10.6+ (decision 0012): JSON_EXTRACT, JSON_TYPE,
 * JSON_UNQUOTE, JSON_SET, JSON_REMOVE and JSON_CONTAINS_PATH exist on both.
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
 * @since       2026-11-29 (#195 M1)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_qr_generate.php - qrOptionsForStorage()
 */

return [
    'key'         => '0019_forget_uploaded_logo_pictures',
    'description' => 'Records of made pictures forget the picture of an uploaded logo (#195 M1, privacy notice 2.3 and 7.2)',
    'steps'       => [

        // ======================================================================
        // 🖼️ 1. The logo itself was the picture: it becomes the word "upload",
        //       and the second copy goes in the same change.
        // ======================================================================
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblQRCodes',
            'label' => 'uploaded logo pictures become the word upload',
            'sql'   => 'UPDATE `tblQRCodes` SET `qrOptions` = JSON_REMOVE(JSON_SET(`qrOptions`, \'$.logo\', \'upload\'), \'$.logo_data\')'
                . ' WHERE JSON_TYPE(JSON_EXTRACT(`qrOptions`, \'$.logo\')) = \'STRING\''
                . ' AND JSON_UNQUOTE(JSON_EXTRACT(`qrOptions`, \'$.logo\')) LIKE \'data:%\'',
        ],

        // ======================================================================
        // 🧹 2. Any second copy left (logo_data) goes too.
        // ======================================================================
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblQRCodes',
            'label' => 'second copies of uploaded logos removed',
            'sql'   => 'UPDATE `tblQRCodes` SET `qrOptions` = JSON_REMOVE(`qrOptions`, \'$.logo_data\')'
                . ' WHERE JSON_CONTAINS_PATH(`qrOptions`, \'one\', \'$.logo_data\') = 1',
        ],
    ],
];
