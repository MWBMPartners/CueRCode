<?php
/**
 * ==============================================================================
 * 🔖 CueRCode - An app's own reference on a code
 * ==============================================================================
 *
 * Path: _functions/fn_app_reference.php
 *
 * An app that makes codes may give each one its own reference ("link:123") in
 * the field `external_ref`, and find the code by it later. That saves the app
 * from having to store CueRCode's id for every code.
 *
 * THE RULES (.claude/plans/app-integration-plan.md, 3.1)
 *   - 1 to 100 characters: letters, digits and . _ : / - only. No spaces and no
 *     @, so that nobody puts a name or an email address in it. Capitals matter.
 *   - Not unique. Lists give the newest first.
 *   - Kept readable, because it has to be searched. Shown only to the account
 *     that made or saved the code, also when the code is public.
 *   - Emptied when the code is deleted, expires or its account is erased.
 *   - REFUSED, never quietly ignored, whenever it cannot be kept: an app that
 *     sends a reference will rely on finding the code by it.
 *   - Never written to a log. The search address is masked there
 *     (fn_log_mask.php), because log lines outlive the code.
 *   - The copies of the site share one database. A search finds only codes made
 *     on the copy that is asked, so a test of an app can never pick up (and
 *     delete) the real code with the same reference.
 *
 * Until upgrade 0064 is applied there is nowhere to keep one: a request with a
 * reference is refused and everything else works as before.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (app integration, stage 1)
 * @see         ../_includes/sql/migrations/0064_app_reference.php
 * @see         fn_api_generate.php - handleGenerate(), handleBarcodeGenerate()
 * @see         fn_api_qrcodes.php  - handleListQRCodes(), handlePatchQRCode()
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

/** @var int The longest reference (tblQRCodes.externalRef). */
const CUERCODE_APP_REFERENCE_LENGTH = 100;

/** @var string The rule, for the messages that refuse one. */
const CUERCODE_APP_REFERENCE_RULE = '1 to 100 characters: letters, digits and . _ : / - only, with no spaces. For example "link:123". Do not put a name or an email address in it.';

// ==============================================================================
// 🧠 The rule and the upgrade
// ==============================================================================

/**
 * ✅ May this text be a reference? PURE.
 *
 * @param string $reference
 * @return bool
 */
function appReferenceIsValid(#[\SensitiveParameter] string $reference): bool
{
    return preg_match('~\A[A-Za-z0-9._:/-]{1,' . CUERCODE_APP_REFERENCE_LENGTH . '}\z~', $reference) === 1;
}

/**
 * 🧱 Has upgrade 0064 been applied?
 *
 * @return bool|null Null when it cannot be told
 */
function appReferenceReady(): ?bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

    return recordColumnReady('tblQRCodes', 'externalRef');
}

/**
 * 🔎 The column for a SELECT on tblQRCodes, ending in ", ". Before the upgrade
 *    no code has a reference. When that cannot be told the column is asked for,
 *    so a passing fault gives an error and never a false "no reference".
 *
 * @param string $alias The table's name or alias in that SELECT
 * @return string
 */
function appReferenceSelectSql(string $alias): string
{
    if (appReferenceReady() === false) {
        return 'NULL AS `externalRef`, ';
    }

    return '`' . $alias . '`.`externalRef`, ';
}

/**
 * 🧽 The piece of an UPDATE's SET list that empties it, ending in ", ". When it
 *    cannot be told whether the column is there it is named all the same: the
 *    statement then fails and is tried again, rather than leaving one behind.
 *
 * @return string
 */
function appReferenceBlankSql(): string
{
    if (appReferenceReady() === false) {
        return '';
    }

    return '`externalRef` = NULL, ';
}

// ==============================================================================
// 🚦 Reading it from a request, or refusing the request
// ==============================================================================

/**
 * 🚦 The reference in a request to make a code. Sends the refusal itself (and
 *    ends) when the reference is wrong or could not be kept. Asked before
 *    anything is made and before a repeat label is taken.
 *
 * @param array<string, mixed> $request The decoded JSON body
 * @param bool                 $store   False: the request asks to keep nothing
 * @param bool                 $dynamic A dynamic code is being asked for
 * @return string|null Null when the request has none (null counts as none)
 */
function appReferenceOrRefuse(#[\SensitiveParameter] array $request, bool $store, bool $dynamic): ?string
{
    if (!isset($request['external_ref'])) {
        return null;
    }
    $reference = $request['external_ref'];
    if (!is_string($reference) || !appReferenceIsValid($reference)) {
        errorResponse('Field "external_ref" must be ' . CUERCODE_APP_REFERENCE_RULE . ' No code was made.', 400, 'INVALID_EXTERNAL_REF');
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if ($dynamic) {
        errorResponse('"external_ref" cannot be used with type "dynamic_url" yet. No dynamic code was made. Keep the id in the answer to find the code again.', 400, 'EXTERNAL_REF_NOT_POSSIBLE');
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if (!$store) {
        errorResponse('"external_ref" cannot be used with "store": false, which keeps nothing to find again. No code was made.', 400, 'EXTERNAL_REF_NOT_POSSIBLE');
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    // 👤 Without an account there is nobody who could look it up.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $actor = requestActor();
    if ($actor['userID'] === null) {
        errorResponse('"external_ref" needs an account. Sign in, or use an API key that belongs to one. No code was made.', 401, 'AUTH_REQUIRED');
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if (!appReferenceUsable()) {
        appReferenceSendUnavailable('No code was made.');
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    return $reference;
}

/**
 * 🧱 Can references be kept and searched just now? The upgrades that record who
 *    made a code and on which copy (0046, 0047) come first.
 *
 * @return bool
 */
function appReferenceUsable(): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';

    return appReferenceReady() === true && qrMadeByColumnReady() && qrSiteCopyColumnReady();
}

/**
 * 📤 The answer when they cannot.
 *
 * @param string $what What did not happen
 * @return void
 */
function appReferenceSendUnavailable(string $what): void
{
    errorResponse('"external_ref" cannot be used just now. ' . $what . ' Please try again later, or send the request without it.', 503, 'SERVICE_UNAVAILABLE');
}

/**
 * 🛑 The code was drawn but could not be kept, so its reference was not kept
 *    either: refuse, rather than hand over a code that can never be found.
 *
 * @return void
 */
function appReferenceSendNotKept(): void
{
    errorResponse('The code could not be kept, so its "external_ref" would not find it. Nothing was kept. Please send the same request again shortly.', 503, 'SERVICE_UNAVAILABLE');
}

/**
 * 🚫 Refuse the field where nothing could keep it (a preview, bulk making, a
 *    save).
 *
 * @param array<string, mixed> $request The decoded JSON body
 * @param string               $why     A sentence saying what to do instead
 * @return void
 */
function appReferenceRefuseHere(#[\SensitiveParameter] array $request, string $why): void
{
    if (isset($request['external_ref'])) {
        errorResponse('"external_ref" cannot be used here. ' . $why, 400, 'EXTERNAL_REF_NOT_POSSIBLE');
    }
}

// ==============================================================================
// 🔎 Finding codes by it
// ==============================================================================

/**
 * 🔎 The condition "has this reference and was made on this copy of the site",
 *    to go after an account's own condition.
 *
 * (A code made before copies were recorded counts as the live site's: upgrade
 * 0047 gave the column that default.)
 *
 * @param string $reference
 * @return array{sql: string, types: string, params: array<int, string>}
 */
function appReferenceSearchSql(#[\SensitiveParameter] string $reference): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
    $copy = siteCopyRowValue(siteCopyValuesCopy());

    return ['sql' => ' AND `tblQRCodes`.`externalRef` = ? AND `tblQRCodes`.`siteCopy` = ?', 'types' => 'ss', 'params' => [$reference, $copy]];
}

// ==============================================================================
// ✏️ Changing it on a code that is not saved
// ==============================================================================

/**
 * ✏️ Set or empty the reference of a code this account made and did not save.
 *    The statement itself checks whose code it is.
 *
 * @param int         $qrID
 * @param int         $userID
 * @param string|null $reference Null: empty it
 * @return void
 */
function appReferenceSetOnUnsaved(int $qrID, int $userID, #[\SensitiveParameter] ?string $reference): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    $whose = codeUnsavedMadeBySql($userID);
    $stmt  = dbQuery(
        'UPDATE `tblQRCodes` SET `externalRef` = ?, `updatedAt` = NOW() WHERE `tblQRCodes`.`qrID` = ? AND ' . $whose['sql'],
        'si' . $whose['types'],
        array_merge([$reference, $qrID], $whose['params'])
    );
    $stmt->close();
}

// ==============================================================================
// 🧹 One left behind on a deleted code
// ==============================================================================

/**
 * 🧹 Empty references still held by deleted codes, a batch at a time. Only a
 *    copy of the site running an older program (which does not know the column)
 *    can leave one. Part of the once-a-day clean-up on the live copy
 *    (recordKeepingRun()).
 *
 * @param float $stopAt microtime(true) at which to stop
 * @param int   $batch
 * @return array{done: int, more: bool}
 */
function appReferenceClearDeleted(float $stopAt, int $batch): array
{
    $done = 0;
    if (appReferenceReady() !== true) {
        return ['done' => 0, 'more' => false];
    }
    while (true) {
        if (microtime(true) >= $stopAt) {
            return ['done' => $done, 'more' => true];
        }
        // 📌 Found first without a lock, then changed by number.
        $stmt = dbQuery('SELECT `qrID` AS `id` FROM `tblQRCodes` WHERE `externalRef` IS NOT NULL AND `deletedAt` IS NOT NULL LIMIT ?', 'i', [$batch]);
        $ids  = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
        if ($ids === []) {
            return ['done' => $done, 'more' => false];
        }
        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `externalRef` = NULL, `updatedAt` = `updatedAt` WHERE `deletedAt` IS NOT NULL AND `externalRef` IS NOT NULL AND `qrID` IN ('
            . implode(', ', array_fill(0, count($ids), '?')) . ')',
            str_repeat('i', count($ids)),
            $ids
        );
        $changed = (int) $stmt->affected_rows;
        $stmt->close();
        $done   += max(0, $changed);
        // 🛑 Found but nothing changed: never go round for ever.
        if ($changed < 1 || count($ids) < $batch) {
            return ['done' => $done, 'more' => false];
        }
    }
}
