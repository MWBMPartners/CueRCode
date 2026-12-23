<?php
/**
 * ==============================================================================
 * 🕰️ CueRCode - Dates as the API sends them
 * ==============================================================================
 *
 * Path: _functions/fn_api_dates.php
 *
 * The database stores every date and time in UTC (db_connect.php sets the
 * connection's time_zone to '+00:00') and hands it back as
 * "YYYY-MM-DD HH:MM:SS". The website's own pages read that shape
 * (siteFormatDatabaseTime(), fn_auth.php), so it is left alone for them.
 *
 * The API says in openapi.json that its dates are "date-time", which means
 * RFC 3339. The functions here change a stored value into that shape, at the
 * point where it goes into an API answer:
 *
 *     2026-12-23 10:00:00   ->   2026-12-23T10:00:00+00:00
 *
 * The same "+00:00" ending as the "timestamp" every answer already carries.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @since       Plan item 1.8 (#230)
 * @see         https://www.rfc-editor.org/rfc/rfc3339
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilename = '';
}
if (basename($scriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

/**
 * 🕰️ One stored UTC date-time as RFC 3339. PURE.
 *
 * Anything that is not in the stored shape comes back unchanged: null stays
 * null, and a value already converted is not converted twice. The text is
 * rewritten, never read through PHP's clock, so the site's time-zone setting
 * cannot move it.
 *
 * @param mixed $stored "YYYY-MM-DD HH:MM:SS" (UTC), or null
 * @return mixed "YYYY-MM-DDTHH:MM:SS+00:00", or the value as given
 */
function apiDateTime(mixed $stored): mixed
{
    if (!is_string($stored)) {
        return $stored;
    }

    // 📌 A fraction of a second (a DATETIME(6) column) is dropped.
    if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}) ([0-9]{2}:[0-9]{2}:[0-9]{2})(\.[0-9]+)?$/', $stored, $parts) !== 1) {
        return $stored;
    }

    return $parts[1] . 'T' . $parts[2] . '+00:00';
}

/**
 * 🕰️ apiDateTime() for the named fields of one answer item. PURE.
 *
 * Only the named fields are touched, so nothing a member typed is ever
 * rewritten by accident. A field that is not there is not added.
 *
 * @param array<string, mixed> $item   One item of an API answer
 * @param array<int, string>   $fields The names of its date fields
 * @return array<string, mixed>
 */
function apiDateFields(array $item, array $fields): array
{
    foreach ($fields as $field) {
        if (array_key_exists($field, $item)) {
            $item[$field] = apiDateTime($item[$field]);
        }
    }

    return $item;
}
