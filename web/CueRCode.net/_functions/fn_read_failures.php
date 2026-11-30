<?php
/**
 * ==============================================================================
 * 🧾 CueRCode - A note that a database read failed (#208 M3)
 * ==============================================================================
 *
 * Path: _functions/fn_read_failures.php
 *
 * WHY (plain English). Many small readers answer "nothing" when the database
 * cannot be read (an empty list of sessions, API keys, linked accounts,
 * review flags, waiting checks...). That is right for a screen - it shows
 * what it can - but "Download my data" is a promise to hand over EVERYTHING:
 * a download built from those readers looked complete while parts were
 * silently missing (round-nineteen check, M3).
 *
 * Each of those readers now ALSO notes the failure here, in one counter for
 * this request. The data download compares the counter before and after it
 * is made, and answers with an error (500 EXPORT_FAILED, or the page's plain
 * message) when anything could not be read. Nothing else changes for the
 * screens that use the same readers.
 *
 * A table or column whose database upgrade has not been applied yet is not a
 * failed read (that part does not exist yet), so a site waiting for its
 * upgrades still gives members their download.
 *
 *   $before = readFailureCount();
 *   ... read everything ...
 *   if (readFailureCount() !== $before) { ... not complete ... }
 *
 * Loading this file defines functions only. Files that note a failure load
 * it themselves (require_once), so they work when loaded on their own (the
 * tests do that).
 *
 * @package     CueRCode
 * @subpackage  Database
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#208 M3)
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $readFailuresScript = $_SERVER['SCRIPT_FILENAME'];
} else {
    $readFailuresScript = '';
}
if (basename($readFailuresScript) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

if (!function_exists('readFailureCount')) {
    /**
     * 🔢 How many database reads have failed in this request so far, and,
     *    with $add, count one more first.
     *
     * @param bool $add Count one more failure first
     * @return int
     */
    function readFailureCount(bool $add = false): int
    {
        static $failures = 0;

        if ($add) {
            $failures++;
        }

        return $failures;
    }
}

if (!function_exists('readFailureNote')) {
    /**
     * 📝 Note that a database read failed (the caller still answers as it
     *    always did - for example with an empty list).
     *
     * A table or column that is not there yet (MySQL error 1146 "no such
     * table" or 1054 "unknown column": its database upgrade has not been
     * applied) is NOT a failed read - that part simply does not exist yet,
     * the same rule as SECURITY.md F-051. Any other error is.
     *
     * @param \Throwable|null $error What was caught (null: count it)
     * @return void
     */
    function readFailureNote(?\Throwable $error = null): void
    {
        if ($error instanceof \mysqli_sql_exception && in_array((int) $error->getCode(), [1054, 1146], true)) {
            return;
        }
        readFailureCount(true);
    }
}
