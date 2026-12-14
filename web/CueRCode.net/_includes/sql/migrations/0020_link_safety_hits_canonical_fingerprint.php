<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0020: harmful answers are found again under any spelling of the address (#196 M2)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0020_link_safety_hits_canonical_fingerprint.php
 *
 * WHAT IT DOES (plain English):
 *   tblLinkSafetyHits (upgrade 0008) keeps every "harmful" answer from the
 *   link-safety service, and is also the short record Google asks for: an
 *   address listed as harmful stays harmful, without asking again, until
 *   the time Google gave. It found an answer again only by the EXACT text of
 *   the address, so the same page spelt differently ("/page/" for "/page",
 *   ":443", "#part", "%61" for "a", "/./") was not recognised (round
 *   fourteen, M2 and M3, #196).
 *
 *   This upgrade adds one column, canonicalHash: the fingerprint of the
 *   address in its one canonical form (dynamicQrCanonicalAddress(),
 *   fn_redirects.php), and an index to find it. Every answer recorded from
 *   now on fills it. Answers recorded before have it empty; the code still
 *   finds those by their exact text, and also compares the canonical form
 *   of each one that has not yet run out (Google lets an answer be kept for
 *   at most a day here, CUERCODE_URL_REPUTATION_MAX_CACHE_SECONDS), so no
 *   older answer is missed. (A database upgrade can only run SQL, and the
 *   canonical form cannot be worked out in SQL, so older rows are not
 *   filled in here.)
 *
 *   The exact-text fingerprint (urlHash) is kept as it was.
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
 * @since       2026-11-29 (#196 M2)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_url_reputation.php - urlReputationRecordHit() and urlReputationCachedHit()
 * @see         ../../../_functions/fn_redirects.php - dynamicQrCanonicalAddress()
 */

return [
    'key'         => '0020_link_safety_hits_canonical_fingerprint',
    'description' => 'Harmful answers are found again under any spelling of the same address (#196 M2)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'canonicalHash',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD COLUMN `canonicalHash` CHAR(64) NULL'
                . ' COMMENT \'🧬 SHA-256 of the address in its canonical form (any spelling of the same page); NULL = recorded before upgrade 0020\''
                . ' AFTER `urlHash`',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'idx_safety_hit_canonical',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD INDEX `idx_safety_hit_canonical` (`canonicalHash`, `expiresAt`)',
        ],
    ],
];
