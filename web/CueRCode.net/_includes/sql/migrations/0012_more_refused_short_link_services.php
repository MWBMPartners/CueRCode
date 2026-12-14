<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0012: three more refused short-link services (decision 0049, #186)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0012_more_refused_short_link_services.php
 *
 * WHAT IT DOES (plain English) - round-ten review, Low 3 (#186):
 *   Decision 0049 refuses a dynamic code's destination on another company's
 *   short-link service or "redirect" address (the list is the Global Admin
 *   setting dynamic_refused_link_hosts, seeded by upgrade 0009). The review
 *   measured three well-known ones still accepted, so they are added:
 *     - j.mp                - Bitly's second short name;
 *     - facebook.com/l.php  - Facebook's link redirect on its main name;
 *     - google.* /url       - (written without the space) Google's redirect
 *                             page in EVERY country (google.co.uk/url,
 *                             google.de/url, ...): the new "any country"
 *                             form, where "google.*" means google followed by
 *                             any one or two last parts
 *                             (dynamicQrHostMatchesRefusedName(),
 *                             fn_redirects.php).
 *   Each entry is ADDED to the end of whatever list is saved - the starting
 *   list or one an admin edited - only when it is not in the list already.
 *   Nothing else in the list is changed, so an admin's own entries and
 *   removals stay as they are. A list that is missing is not created (the
 *   code then uses its starting list, which already has these three).
 *
 * Every step checks the live database first (its WHERE matches only a list
 * that does not hold the entry yet), so the upgrade is safe to run again and
 * to finish after stopping half-way.
 *
 * (Upgrade 0009 is not edited: it has been applied, so new work goes here.)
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
 * @since       2026-11-29 (round-ten review, #186)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_redirects.php - the refused short-link services (decision 0049)
 * @see         docs/decisions/0049
 */

return [
    'key'         => '0012_more_refused_short_link_services',
    'description' => 'Three more refused short-link services added to the saved list (j.mp, facebook.com/l.php, Google\'s redirect in every country)',
    'steps'       => [

        // ======================================================================
        // 🔗 j.mp (Bitly's second short name)
        // ======================================================================
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblSettings',
            'label' => 'refused short links: add j.mp',
            'sql'   => 'UPDATE `tblSettings` SET `settingValue` = CONCAT(`settingValue`, \', j.mp\')'
                . ' WHERE `settingKey` = \'dynamic_refused_link_hosts\' AND `settingValue` IS NOT NULL'
                . ' AND `settingValue` NOT REGEXP \'(^|[[:space:],])j[.]mp([[:space:],]|$)\'',
        ],

        // ======================================================================
        // 🔗 facebook.com/l.php (Facebook's link redirect on its main name)
        // ======================================================================
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblSettings',
            'label' => 'refused short links: add facebook.com/l.php',
            'sql'   => 'UPDATE `tblSettings` SET `settingValue` = CONCAT(`settingValue`, \', facebook.com/l.php\')'
                . ' WHERE `settingKey` = \'dynamic_refused_link_hosts\' AND `settingValue` IS NOT NULL'
                . ' AND `settingValue` NOT REGEXP \'(^|[[:space:],])facebook[.]com/l[.]php([[:space:],]|$)\'',
        ],

        // ======================================================================
        // 🌍 Google's redirect page in every country (the "any country" form)
        // ======================================================================
        [
            'type'  => 'update_if_unchanged',
            'table' => 'tblSettings',
            'label' => 'refused short links: add Google redirect in every country',
            'sql'   => 'UPDATE `tblSettings` SET `settingValue` = CONCAT(`settingValue`, \', google.*/url\')'
                . ' WHERE `settingKey` = \'dynamic_refused_link_hosts\' AND `settingValue` IS NOT NULL'
                . ' AND `settingValue` NOT REGEXP \'(^|[[:space:],])google[.][*]/url([[:space:],]|$)\'',
        ],
    ],
];
