<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0022: harmful answers are found again under looser spellings of the same page (#203 L1)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0022_link_safety_hits_page_fingerprint.php
 *
 * WHAT IT DOES (plain English):
 *   tblLinkSafetyHits keeps every "harmful" answer from the link-safety
 *   service, and is also the short record Google asks for. Upgrade 0020 let
 *   an answer be found under another spelling of the same address (its
 *   canonical form). Round sixteen (L1) found spellings that form still
 *   missed: a doubled slash ("//login") and the long spelling of an IPv6
 *   address, so a harmful page could go live again, spelt that way, for a
 *   trusted member while the day's checks were used up.
 *
 *   This upgrade adds one column, pageHash: the fingerprint of the address
 *   in the looser "same harmful page" form (dynamicQrHarmfulPageAddress(),
 *   fn_redirects.php: repeated slashes merged, one IPv6 spelling, %XX in
 *   the path decoded completely), and an index to find it. Every answer
 *   recorded from now on fills it. A database upgrade can only run SQL, and
 *   that form cannot be worked out in SQL, so rows recorded before are
 *   filled in by the code the first time they are needed
 *   (urlReputationFillPageHashes(), fn_url_reputation.php): every answer not
 *   yet run out before an address is looked up, and a member's answers
 *   before their failed links are counted. Until then they are still found
 *   by their canonical or exact fingerprint.
 *
 *   The other two fingerprints (urlHash, canonicalHash) are kept as they
 *   were; the undo limit (decision 0059) keeps its stricter form.
 *
 * Nothing switches anything on. Every step checks the live database first,
 * so the upgrade is safe to run again and to finish after stopping half-way.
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
 * @since       2026-11-30 (#203 L1)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_url_reputation.php - urlReputationRecordHit(), urlReputationCachedHit()
 * @see         ../../../_functions/fn_redirects.php - dynamicQrHarmfulPageAddress()
 */

return [
    'key'         => '0022_link_safety_hits_page_fingerprint',
    'description' => 'Harmful answers are found again under looser spellings of the same page (#203 L1)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'pageHash',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD COLUMN `pageHash` CHAR(64) NULL'
                . ' COMMENT \'🚩 SHA-256 of the address in its "same harmful page" form (#203); NULL = recorded before upgrade 0022 and not filled in yet\''
                . ' AFTER `canonicalHash`',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'idx_safety_hit_page',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD INDEX `idx_safety_hit_page` (`pageHash`, `expiresAt`)',
        ],
    ],
];
