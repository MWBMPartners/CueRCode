<?php
/**
 * ==============================================================================
 * 🔁 CueRCode - Repeating an API call without making a second code (#236)
 * ==============================================================================
 *
 * Path: _functions/fn_api_retry.php
 *
 * An app whose answer was lost on the way cannot tell whether its code was
 * made. It may send its own label with POST /generate and POST /barcode, in the
 * `Idempotency-Key` header. The same label with the same request gives back the
 * SAME code; nothing new is made.
 *
 * HOW IT WORKS
 *   1. apiRetryBegin() takes a database lock named after the label, so of
 *      several calls with one label only one works at a time and the others
 *      wait. Then it looks the label up in tblAPIRetryLabels (upgrade 0061).
 *   2. A new label gets a row. saveQRCodeRecord() writes the new code's number
 *      into that row in the SAME transaction as the code itself
 *      (apiRetryAttachCode()), so there is never a code that its label does not
 *      know about, even when the server stops half-way.
 *   3. apiRetryFinish() marks it finished. If the request ends any other way,
 *      apiRetryLetGo() frees the label, so the app can simply try again.
 *
 * WHAT IS KEPT (decision 0106): never the answer, the contents or the label
 * itself. Only two keyed fingerprints, the code's number and dates; the
 * picture is read from the stored code. A label counts for 24 hours (a Global
 * Admin setting). Afterwards the row stays, flagged with when and why it ended,
 * and its fingerprint of the request is emptied (decision 0120).
 *
 * WHOSE LABEL: the ACCOUNT's, not the key's, so a repeat still works after the
 * key was replaced. Each copy of the site has its own labels.
 *
 * Until upgrade 0061 is applied the header is ignored, as it always was.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         fn_api_generate.php - handleGenerate(), handleBarcodeGenerate()
 * @see         fn_qr_generate.php  - saveQRCodeRecord()
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

/** @var string The Global Admin setting: hours a label counts. */
const CUERCODE_SETTING_API_RETRY_LABEL_HOURS = 'api_retry_label_hours';

/** @var int ...unless a Global Admin has chosen another number. */
const CUERCODE_API_RETRY_LABEL_HOURS_DEFAULT = 24;

/** @var int The fewest and most hours that may be chosen. */
const CUERCODE_API_RETRY_LABEL_HOURS_MIN = 1;
const CUERCODE_API_RETRY_LABEL_HOURS_MAX = 168;

/** @var int The longest label an app may send. */
const CUERCODE_API_RETRY_LABEL_LENGTH = 255;

/** @var int Seconds a call waits for another one with the same label. */
const CUERCODE_API_RETRY_WAIT_SECONDS = 10;

/** @var string The start of the lock's name (at most 64 characters with the 40 that follow). */
const CUERCODE_API_RETRY_LOCK_PREFIX = 'cuercode_retry_';

/** @var array<int, string> Why a label stopped counting (endedReason). */
const CUERCODE_API_RETRY_END_REASONS = ['expired', 'failed', 'interrupted', 'not_kept', 'account_erased', 'account_expired'];

// ==============================================================================
// 🧠 The label and the request, as fingerprints
// ==============================================================================

/**
 * 🏷️ The label this request came with, or null when it sent none.
 *
 * @return string|null
 */
function apiRetryHeader(): ?string
{
    if (!isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) || !is_string($_SERVER['HTTP_IDEMPOTENCY_KEY'])) {
        return null;
    }

    return trim($_SERVER['HTTP_IDEMPOTENCY_KEY']);
}

/**
 * ✅ May this text be a label? 1 to 255 ordinary (printable ASCII)
 *    characters. PURE.
 *
 * @param string $label
 * @return bool
 */
function apiRetryLabelIsValid(string $label): bool
{
    return preg_match('/\A[\x20-\x7E]{1,' . CUERCODE_API_RETRY_LABEL_LENGTH . '}\z/', $label) === 1;
}

/**
 * 🔑 The key of these fingerprints: made from ENCRYPTION_KEY with its own label.
 *
 * @return string
 * @throws \RuntimeException When ENCRYPTION_KEY is missing
 */
function apiRetryHashKey(): string
{
    if (defined('ENCRYPTION_KEY') && is_string(ENCRYPTION_KEY) && ENCRYPTION_KEY !== '') {
        return hash_hmac('sha256', 'cuercode-api-retry', ENCRYPTION_KEY);
    }

    throw new \RuntimeException('ENCRYPTION_KEY is not set, so a repeat label cannot be used.');
}

/**
 * 🔐 The scrambled form of one owner's label on one copy of the site. PURE.
 *
 * @param array{userID: int|null, apiKeyID: int|null} $actor requestActor()
 * @param string $copy
 * @param string $label
 * @param string $key   apiRetryHashKey()
 * @return string 64 hex characters
 */
function apiRetryLabelHash(array $actor, string $copy, string $label, #[\SensitiveParameter] string $key): string
{
    // 👤 The account; an API key that has no account stands for itself.
    if ($actor['userID'] !== null) {
        $owner = 'account:' . $actor['userID'];
    } else {
        $owner = 'key:' . (string) $actor['apiKeyID'];
    }

    return hash_hmac('sha256', 'label|' . $copy . '|' . $owner . '|' . $label, $key);
}

/**
 * 🔏 The fingerprint of a request. PURE.
 *
 * The order of named fields makes no difference; the order of a list does.
 * Fed piece by piece, so an uploaded picture is not copied in memory.
 *
 * @param string               $labelHash apiRetryLabelHash(), so equal requests
 *                                        of two accounts never look alike
 * @param string               $endpoint  'generate' or 'barcode'
 * @param array<string, mixed> $request   The decoded JSON body
 * @param string               $key       apiRetryHashKey()
 * @return string 64 hex characters
 */
function apiRetryRequestHash(string $labelHash, string $endpoint, #[\SensitiveParameter] array $request, #[\SensitiveParameter] string $key): string
{
    $context = hash_init('sha256', HASH_HMAC, $key);
    hash_update($context, 'request|' . $labelHash . '|' . $endpoint . '|');
    apiRetryHashValue($context, $request);

    return hash_final($context);
}

/**
 * 🔏 Feed one value of the request to the fingerprint. Every value says its
 *    kind and length, so two different requests never give the same text.
 *
 * @param \HashContext $context
 * @param mixed        $value
 * @return void
 */
function apiRetryHashValue(\HashContext $context, #[\SensitiveParameter] mixed $value): void
{
    if (is_array($value)) {
        if (array_is_list($value)) {
            hash_update($context, 'list:' . count($value) . ':');
            foreach ($value as $item) {
                apiRetryHashValue($context, $item);
            }
            return;
        }
        ksort($value, SORT_STRING);
        hash_update($context, 'fields:' . count($value) . ':');
        foreach ($value as $name => $item) {
            apiRetryHashValue($context, (string) $name);
            apiRetryHashValue($context, $item);
        }
        return;
    }
    if (is_string($value)) {
        hash_update($context, 'text:' . strlen($value) . ':');
        hash_update($context, $value);
        return;
    }

    // 📌 A number, true, false or null.
    $text = var_export($value, true);
    hash_update($context, gettype($value) . ':' . strlen($text) . ':' . $text);
}

// ==============================================================================
// ⚙️ The upgrade, the setting and what this request is doing
// ==============================================================================

/**
 * 🧱 Has upgrade 0061 been applied?
 *
 * @return bool|null Null when it cannot be told
 */
function apiRetryReady(): ?bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

    return recordColumnReady('tblAPIRetryLabels', 'activeLabel');
}

/**
 * ⏳ Hours a new label counts. The default when nothing sensible is stored.
 *
 * @return int
 */
function apiRetryLabelHours(): int
{
    $hours = false;
    if (function_exists('getConfig')) {
        $hours = filter_var(
            getConfig(CUERCODE_SETTING_API_RETRY_LABEL_HOURS, CUERCODE_API_RETRY_LABEL_HOURS_DEFAULT),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => CUERCODE_API_RETRY_LABEL_HOURS_MIN, 'max_range' => CUERCODE_API_RETRY_LABEL_HOURS_MAX]]
        );
    }
    if (!is_int($hours)) {
        return CUERCODE_API_RETRY_LABEL_HOURS_DEFAULT;
    }

    return $hours;
}

/**
 * 📌 The label this request is working under, remembered for the request.
 *
 * @param array{labelID: int, lock: string, done: bool, earlierLinkID?: int|null, linkID?: int}|null $set
 * @param bool $forget True: from now on, none
 * @return array{labelID: int, lock: string, done: bool, earlierLinkID?: int|null, linkID?: int}|null labelID 0: only the
 *         lock is held; done: the label is settled, whatever happens next
 */
function apiRetryCurrent(?array $set = null, bool $forget = false): ?array
{
    static $current = null;

    if ($forget) {
        $current = null;
    } elseif ($set !== null) {
        $current = $set;
    }

    return $current;
}

/**
 * 🏷️ Is this request making a code under a label? (Asked by saveQRCodeRecord(),
 *    which then saves the code and the label's row together.)
 *
 * @return bool
 */
function apiRetryIsActive(): bool
{
    $current = apiRetryCurrent();

    return $current !== null && $current['labelID'] > 0 && $current['done'] === false;
}

/**
 * 🔗 The automatic short link an earlier try with this label already has, for
 *    fn_web_links.php to use again. Null when there is none.
 *
 * @return int|null
 */
function apiRetryEarlierLink(): ?int
{
    $current = apiRetryCurrent();
    if ($current === null || !isset($current['earlierLinkID']) || !apiRetryIsActive()) {
        return null;
    }

    return $current['earlierLinkID'];
}

/**
 * 🔁 Is this request using the short link an earlier try made?
 *
 * @return bool
 */
function apiRetryUsedEarlierLink(): bool
{
    $current = apiRetryCurrent();

    return apiRetryEarlierLink() !== null && isset($current['linkID']) && $current['linkID'] === $current['earlierLinkID'];
}

/**
 * 🔗 Note a short link in its label's row. Called inside the transaction that
 *    saves the link's record; throws when it cannot, so the record is undone.
 *
 * @param int $linkID
 * @return void
 */
function apiRetryAttachLink(int $linkID): void
{
    $current = apiRetryCurrent();
    if ($current === null || !apiRetryIsActive()) {
        return;
    }

    $stmt    = dbQuery('UPDATE `tblAPIRetryLabels` SET `redirectID` = ? WHERE `retryLabelID` = ? AND `activeLabel` IS NOT NULL', 'ii', [$linkID, $current['labelID']]);
    $changed = (int) $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        throw new \RuntimeException('The repeat label no longer counts, so its link was not kept.');
    }
    $current['linkID'] = $linkID;
    apiRetryCurrent($current);
}

// ==============================================================================
// 🚦 Start, attach, finish, let go
// ==============================================================================

/**
 * 🚦 Before a code is made: does this request carry a label, and has that label
 *    already made a code?
 *
 * Sends the answer itself (and ends) when the label cannot be used. Anything
 * that keeps the check from being made is a refusal (503): an app that sends a
 * label is relying on it.
 *
 * @param string               $endpoint 'generate' or 'barcode'
 * @param array<string, mixed> $request  The decoded JSON body
 * @param bool                 $store    False: nothing is kept, so there is
 *                                       nothing to repeat and no label is needed
 * @return array<string, mixed>|null The code to give back again (its number,
 *         id, format and stored path), or null: carry on and make one
 */
function apiRetryBegin(string $endpoint, #[\SensitiveParameter] array $request, bool $store): ?array
{
    $label = apiRetryHeader();
    if ($label === null || !$store) {
        return null;
    }
    $ready = apiRetryReady();
    if ($ready === false) {
        // 🧱 Before the upgrade: ignored, as it always was.
        return null;
    }
    if (!apiRetryLabelIsValid($label)) {
        errorResponse(
            'The Idempotency-Key header must be 1 to ' . CUERCODE_API_RETRY_LABEL_LENGTH . ' plain characters (letters, digits and signs). A random UUID is a good choice. No code was made.',
            400,
            'IDEMPOTENCY_KEY_INVALID'
        );
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
    $actor = requestActor();
    if ($actor['userID'] === null && $actor['apiKeyID'] === null) {
        errorResponse('The Idempotency-Key header needs an account. Sign in, or use an API key. No code was made.', 401, 'AUTH_REQUIRED');
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    $found = ['state' => 'fault'];
    try {
        if ($ready === true) {
            $found = apiRetryClaim($endpoint, $request, $label, $actor);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A repeat label could not be checked', get_class($e));
        }
    }

    if ($found['state'] === 'new') {
        return null;
    }
    if ($found['state'] === 'repeat') {
        return $found['code'];
    }
    if ($found['state'] === 'busy') {
        if (!headers_sent()) {
            header('Retry-After: 5');
        }
        errorResponse(
            'Another request with this Idempotency-Key is still being dealt with. Send the same request again in a few seconds.',
            409,
            'IDEMPOTENCY_IN_PROGRESS',
            [],
            true
        );
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if ($found['state'] === 'different') {
        errorResponse(
            'This Idempotency-Key was already used for a different request. Use a new one for each new code. No code was made.',
            409,
            'IDEMPOTENCY_KEY_REUSED'
        );
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if ($found['state'] === 'gone') {
        apiRetrySendGone();
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    errorResponse('The Idempotency-Key could not be checked just now, so no code was made. Please send the same request again shortly.', 503, 'SERVICE_UNAVAILABLE');
    return null; // @codeCoverageIgnore - errorResponse exits
}

/**
 * 🗑️ The answer when the label's code is not there to give back.
 *
 * @return void
 */
function apiRetrySendGone(): void
{
    // 🔁 #236 review: this is for the RECORD saying the code is gone (deleted,
    //    or another account's now) - never for a merely missing picture file,
    //    which is "try again" instead (apiRetryAnswer()'s own 503).
    errorResponse(
        'The code made with this Idempotency-Key has been deleted. No new code was made. To make one, send the request with a new Idempotency-Key.',
        410,
        'IDEMPOTENCY_CODE_DELETED',
        [],
        true
    );
}

/**
 * 🔒 Take the label's lock, look the label up and settle what this request
 *    does. A database problem throws.
 *
 * @param string               $endpoint
 * @param array<string, mixed> $request
 * @param string               $label
 * @param array{userID: int|null, apiKeyID: int|null} $actor
 * @return array{state: string, code?: array<string, mixed>} state: new, repeat,
 *         busy, different, gone or fault
 */
function apiRetryClaim(string $endpoint, #[\SensitiveParameter] array $request, #[\SensitiveParameter] string $label, array $actor): array
{
    $key         = apiRetryHashKey();
    $copy        = siteCopyRowValue(siteCopyValuesCopy());
    $labelHash   = apiRetryLabelHash($actor, $copy, $label, $key);
    $requestHash = apiRetryRequestHash($labelHash, $endpoint, $request, $key);

    // 🔒 Lock names are shared by the whole database server, so the name of the
    //    database is part of it. The lock belongs to this connection: if this
    //    program stops half-way the server lets it go by itself.
    $database = '';
    if (defined('DB_NAME')) {
        $database = (string) DB_NAME;
    }
    $lock = CUERCODE_API_RETRY_LOCK_PREFIX . substr(hash('sha256', $database . '|' . $labelHash), 0, 40);
    $stmt = dbQuery('SELECT GET_LOCK(?, ?) AS `lockResult`', 'si', [$lock, CUERCODE_API_RETRY_WAIT_SECONDS]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || $row['lockResult'] === null) {
        return ['state' => 'fault'];
    }
    if ((int) $row['lockResult'] !== 1) {
        return ['state' => 'busy'];
    }
    apiRetryCurrent(['labelID' => 0, 'lock' => $lock, 'done' => true]);
    register_shutdown_function('apiRetryLetGo');

    // 🔎 From here on nobody else is working with this label.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';
    // 🔗 The short link the label made (upgrade 0065).
    $linkColumn = 'NULL AS `linkID`, ';
    if (linkAddressReady()) {
        $linkColumn = '`l`.`redirectID` AS `linkID`, ';
    }
    $earlierLink = null;
    $stmt = dbQuery(
        'SELECT `l`.`retryLabelID`, `l`.`requestHash`, `l`.`qrID`, `l`.`completedAt`, (`l`.`expiresAt` <= NOW()) AS `isOver`, ' . $linkColumn
        . appReferenceSelectSql('q') . '`q`.`qrID` AS `codeID`, `q`.`qrUUID`, `q`.`qrOutputFormat`, `q`.`qrFilePath`, `q`.`userID` AS `codeOwner`, `q`.`deletedAt` '
        . 'FROM `tblAPIRetryLabels` AS `l` LEFT JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `l`.`qrID` WHERE `l`.`activeLabel` = ? LIMIT 1',
        's',
        [$labelHash]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (is_array($row)) {
        $settled = apiRetryJudge($row, $requestHash, $actor['userID']);
        if ($settled === 'repeat') {
            if ($row['completedAt'] === null) {
                apiRetryMarkCompleted((int) $row['retryLabelID']);
            }
            // 🔓 #236 review: this request is not making anything, so the
            //    label's lock is settled already - free it now rather than
            //    holding it until the whole request ends (building the
            //    answer, logging, and so on). The shutdown-function release
            //    stays registered as a safety net; it does nothing a second
            //    time once this has run.
            apiRetryLetGo();
            return ['state' => 'repeat', 'code' => $row];
        }
        if ($settled === 'different' || $settled === 'gone') {
            // 🔓 #236 review: likewise settled - nothing more to do with
            //    this label in this request.
            apiRetryLetGo();
            return ['state' => $settled];
        }

        // 🔗 A link it already made is used again, so one label never makes two.
        if (($settled === 'interrupted' || $settled === 'not_kept') && $row['linkID'] !== null) {
            $earlierLink = (int) $row['linkID'];
        }

        // ♻️ The label is free again: its time is up, or an earlier try stopped
        //    half-way. A code left without its picture is set aside first.
        if ($settled === 'interrupted' && $row['codeID'] !== null && $row['deletedAt'] === null) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
            qrDiscardUnkeptCode((int) $row['codeID']);
        }
        apiRetryEnd((int) $row['retryLabelID'], $settled);
    }

    // 🗑️ #236 review: a label is recorded for an account only while that
    //    account is active, checked by the SAME statement that records it -
    //    exactly like saveQRCodeRecord() (fn_qr_generate.php) - so an erasure
    //    either sees the new row or has finished first and nothing is added.
    //    A key with no account (it stands for itself) has no account row to
    //    check, so it keeps the plain INSERT.
    $insertSql    = 'INSERT INTO `tblAPIRetryLabels` (`userID`, `apiKeyID`, `siteCopy`, `labelHash`, `activeLabel`, `requestHash`, `expiresAt`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))';
    $insertTypes  = 'iissssi';
    $insertValues = [$actor['userID'], $actor['apiKeyID'], $copy, $labelHash, $labelHash, $requestHash, apiRetryLabelHours()];
    if ($actor['userID'] !== null) {
        $insertSql = 'INSERT INTO `tblAPIRetryLabels` (`userID`, `apiKeyID`, `siteCopy`, `labelHash`, `activeLabel`, `requestHash`, `expiresAt`) '
            . 'SELECT ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR) '
            . "FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LOCK IN SHARE MODE";
        $insertTypes   .= 'i';
        $insertValues[] = $actor['userID'];
    }

    try {
        $stmt = dbQuery($insertSql, $insertTypes, $insertValues);
        if ($actor['userID'] !== null && $stmt->affected_rows === 0) {
            // 🗑️ The account went (or was never active) between the request
            //    being let in and the label being recorded. No label is kept;
            //    the request carries on untracked, exactly as a request with
            //    no Idempotency-Key header would - saveQRCodeRecord() makes
            //    the SAME active-account check again when it tries to record
            //    the code, so nothing is recorded for a gone account either way.
            $stmt->close();
            apiRetryLetGo();
            return ['state' => 'new'];
        }
        $labelID = (int) $stmt->insert_id;
        $stmt->close();
    } catch (\Throwable $e) {
        // 🛡️ The lock should make this impossible; the table refuses a second
        //    row for one label all the same.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
        if (dynamicQrIsDuplicateKey($e)) {
            return ['state' => 'busy'];
        }
        throw $e;
    }
    apiRetryCurrent(['labelID' => $labelID, 'lock' => $lock, 'done' => false, 'earlierLinkID' => $earlierLink]);
    if ($earlierLink !== null) {
        // 🔁 Straight away, so that a try cut short again still leaves the link
        //    where the next one finds it.
        apiRetryAttachLink($earlierLink);
    }

    return ['state' => 'new'];
}

/**
 * ⚖️ What a label that still has a row means for this request. PURE.
 *
 * @param array<string, mixed> $row         The label's row with its code
 * @param string               $requestHash This request's fingerprint
 * @param int|null             $callerID    The account asking
 * @return string repeat | different | gone, or (the label is free) expired |
 *         interrupted | not_kept (a link was made, but no code was kept: the
 *         picture is drawn again for the same link)
 */
function apiRetryJudge(array $row, string $requestHash, ?int $callerID): string
{
    if ((int) $row['isOver'] === 1) {
        return 'expired';
    }
    if (!is_string($row['requestHash']) || !hash_equals($row['requestHash'], $requestHash)) {
        return 'different';
    }

    $hasCode = ($row['codeID'] !== null && $row['deletedAt'] === null);
    if ($row['completedAt'] === null) {
        // ⚡ The first try never finished. If its code and picture are both
        //    there, only the last step was lost. Otherwise nothing usable was
        //    made, or it was set aside because its picture could not be kept.
        if (!$hasCode || (string) $row['qrFilePath'] === '') {
            return 'interrupted';
        }
    }
    if (!$hasCode && !isset($row['qrID']) && isset($row['linkID'])) {
        return 'not_kept';
    }
    if (!$hasCode) {
        return 'gone';
    }
    // 🔐 A code that somebody else has saved since is not given out here.
    if ($row['codeOwner'] !== null && (int) $row['codeOwner'] !== $callerID) {
        return 'gone';
    }

    return 'repeat';
}

/**
 * 🔗 Note the new code in its label's row. Called by saveQRCodeRecord() inside
 *    the transaction that makes the code. Throws when it cannot, so the code is
 *    undone too.
 *
 * @param int $qrID
 * @return void
 */
function apiRetryAttachCode(int $qrID): void
{
    $current = apiRetryCurrent();
    if ($current === null || !apiRetryIsActive()) {
        return;
    }

    $stmt    = dbQuery('UPDATE `tblAPIRetryLabels` SET `qrID` = ? WHERE `retryLabelID` = ? AND `activeLabel` IS NOT NULL', 'ii', [$qrID, $current['labelID']]);
    $changed = (int) $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        throw new \RuntimeException('The repeat label no longer counts, so its code was not kept.');
    }
}

/**
 * ✅ The code was made and is about to be handed over.
 *
 * @param bool $kept False: it was made but not kept, so there is nothing to give
 *                   back later and the label is free again. When it has a short
 *                   link the label goes on counting, so that a repeat is given
 *                   the same link in a new picture
 * @param bool $usesLink True: the picture holds a short link
 * @return void
 */
function apiRetryFinish(bool $kept, bool $usesLink = false): void
{
    if (!apiRetryIsActive()) {
        return;
    }
    $current         = apiRetryCurrent();
    $current['done'] = true;
    apiRetryCurrent($current);

    try {
        if ($kept) {
            apiRetryMarkCompleted($current['labelID']);
        } elseif (isset($current['linkID']) && $usesLink) {
            $stmt = dbQuery('UPDATE `tblAPIRetryLabels` SET `qrID` = NULL WHERE `retryLabelID` = ?', 'i', [$current['labelID']]);
            $stmt->close();
            apiRetryMarkCompleted($current['labelID']);
        } else {
            apiRetryEnd($current['labelID'], 'not_kept');
        }
    } catch (\Throwable $e) {
        // 📌 Not fatal: the next request with this label finds the code and
        //    its picture, or that there is none (apiRetryJudge()).
        if (function_exists('logError')) {
            logError('warning', 'A repeat label could not be marked as finished', get_class($e));
        }
    }

    // 🔓 #236 review: the label is settled now (its code made, kept or not) -
    //    free the lock at once rather than holding it until the whole
    //    request ends (building and sending the answer, logging, and so
    //    on). The shutdown-function release registered in apiRetryClaim()
    //    stays as a safety net: $current is cleared already, so it does
    //    nothing a second time.
    apiRetryLetGo();
}

/**
 * ✅ Date a label's code as finished.
 *
 * @param int $labelID
 * @return void
 */
function apiRetryMarkCompleted(int $labelID): void
{
    $stmt = dbQuery('UPDATE `tblAPIRetryLabels` SET `completedAt` = NOW() WHERE `retryLabelID` = ? AND `completedAt` IS NULL', 'i', [$labelID]);
    $stmt->close();
}

/**
 * 🚫 End a label: the row stays, flagged; the label can be used again; the
 *    fingerprint of the request goes.
 *
 * @param int    $labelID
 * @param string $reason       One of CUERCODE_API_RETRY_END_REASONS
 * @param bool   $onlyWithout  True: only when no code was made
 * @return void
 */
function apiRetryEnd(int $labelID, string $reason, bool $onlyWithout = false): void
{
    if (!in_array($reason, CUERCODE_API_RETRY_END_REASONS, true)) {
        throw new \InvalidArgumentException('Not a reason for ending a repeat label.');
    }
    $sql = 'UPDATE `tblAPIRetryLabels` SET `endedAt` = NOW(), `endedReason` = ?, `activeLabel` = NULL, `requestHash` = NULL WHERE `retryLabelID` = ? AND `activeLabel` IS NOT NULL';
    if ($onlyWithout) {
        $sql .= ' AND `qrID` IS NULL';
    }
    $stmt = dbQuery($sql, 'si', [$reason, $labelID]);
    $stmt->close();
}

/**
 * 🔓 The request is over, however it ended: free a label whose try failed, then
 *    let its lock go. Runs by itself at the end of the request, so every
 *    refusal in between is covered.
 *
 * A code that WAS made keeps its label: the next try settles it.
 *
 * @return void
 */
function apiRetryLetGo(): void
{
    $current = apiRetryCurrent();
    apiRetryCurrent(null, true);
    if ($current === null) {
        return;
    }

    try {
        // 🔗 A try cut short after its link was saved keeps its label, so that
        //    the next try finds that link. (A refusal ends the link itself.)
        $cutShort = false;
        if (isset($current['linkID'])) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
            $linkRow  = fetchRedirectRowById($current['linkID']);
            $cutShort = ($linkRow !== null && $linkRow['endedAt'] === null);
        }
        if ($current['labelID'] > 0 && $current['done'] === false && !$cutShort) {
            apiRetryEnd($current['labelID'], 'failed', true);
        }
        $stmt = dbQuery('SELECT RELEASE_LOCK(?) AS `releaseResult`', 's', [$current['lock']]);
        $stmt->close();
    } catch (\Throwable $e) {
        // 📌 The connection is gone, and the lock with it. A label left without
        //    a code is freed by the next request that uses it.
        if (function_exists('logError')) {
            logError('warning', 'A repeat label could not be let go', get_class($e));
        }
    }
}

// ==============================================================================
// 🔁 The same code again
// ==============================================================================

/**
 * 🔁 The answer's fields for a code made earlier. Sends a refusal itself (and
 *    ends) when the picture is missing or cannot be opened.
 *
 * @param array<string, mixed> $code From apiRetryBegin()
 * @param bool $withReference True: the request had an external_ref, so the
 *             answer always says which one the code has now
 * @return array<string, mixed>
 */
function apiRetryAnswer(array $code, bool $withReference = false): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_download.php';

    $uuid   = (string) $code['qrUUID'];
    $format = strtolower(trim((string) $code['qrOutputFormat']));
    $path   = uploadsResolve((string) $code['qrFilePath'], 'qrcodes');
    if ($path === null) {
        // 🔁 #236 review: apiRetryJudge() only lets this function run when the
        //    RECORD says the code still exists (not deleted, not another
        //    account's) - a missing picture FILE is a different thing, and
        //    may be a passing storage problem, so this is "try again" (503),
        //    never "gone" (410) for good. 410 stays for apiRetrySendGone()'s
        //    own callers, where the record itself says the code is gone.
        if (function_exists('logError')) {
            logError('warning', 'QR code file not found in the uploads folder', 'UUID: ' . $uuid);
        }
        errorResponse('This QR code cannot be read at the moment. No new code was made. Please try again later.', 503, 'CONTENT_UNREADABLE');
        return []; // @codeCoverageIgnore - errorResponse exits
    }

    $picture = '';
    try {
        $picture = contentStoreReadPicture($path, $uuid);
    } catch (ContentStoreException $e) {
        if (function_exists('logError')) {
            logError('error', 'A stored code could not be decrypted', 'qrID: ' . (int) $code['codeID'] . ' | ' . logErrorKind($e));
        }
        errorResponse('This QR code cannot be read at the moment. No new code was made. Please try again later.', 503, 'CONTENT_UNREADABLE');
        return []; // @codeCoverageIgnore - errorResponse exits
    }

    // 🖼️ In the same form as when it was made: SVG as text, the rest as a data
    //    address.
    $mimeType = apiDownloadMimeType($format);
    if ($format === 'svg') {
        $image = $picture;
    } else {
        $image = 'data:' . $mimeType . ';base64,' . base64_encode($picture);
    }

    if (function_exists('logActivity')) {
        logActivity('api_repeat', 'API: a repeated request was given the code it made before', 'qr_code', (int) $code['codeID'], ['uuid' => $uuid, 'format' => $format]);
    }

    $answer = [
        'uuid'         => $uuid,
        'image'        => $image,
        'download_url' => '/api/v1/download/' . $uuid,
        'mime_type'    => $mimeType,
        'format'       => $format,
        'repeated'     => true,
    ];
    // 🔖 The reference as it is NOW: it may have been changed since.
    if ($withReference || $code['externalRef'] !== null) {
        $answer['external_ref'] = $code['externalRef'];
    }

    // 🔗 And its short link, if it has one.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $shortLink = webLinkAnswerForCode((int) $code['codeID']);
    if ($shortLink === null && webLinksSwitchOn()) {
        $shortLink = webLinkAnswer('', '');
    }
    if ($shortLink !== null) {
        $answer['short_link'] = $shortLink;
    }

    return apiWithKeepUntil($answer, $uuid);
}

// ==============================================================================
// 🧹 When a label's time is up, or its account goes
// ==============================================================================

/**
 * 🧹 End labels whose time is up, a batch at a time, until none is left or time
 *    is up. Part of the once-a-day clean-up on the live copy
 *    (recordKeepingRun()). A label is over at its date in any case; this
 *    flags its row and empties the request's fingerprint.
 *
 * @param float $stopAt microtime(true) at which to stop
 * @param int   $batch
 * @return array{done: int, more: bool}
 */
function apiRetryEndDue(float $stopAt, int $batch): array
{
    $done = 0;
    if (apiRetryReady() !== true) {
        return ['done' => 0, 'more' => false];
    }
    while (true) {
        if (microtime(true) >= $stopAt) {
            return ['done' => $done, 'more' => true];
        }
        // 📌 Found first without a lock, then changed by number.
        $stmt = dbQuery('SELECT `retryLabelID` AS `id` FROM `tblAPIRetryLabels` WHERE `activeLabel` IS NOT NULL AND `expiresAt` <= NOW() LIMIT ?', 'i', [$batch]);
        $ids  = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
        if ($ids === []) {
            return ['done' => $done, 'more' => false];
        }
        $stmt = dbQuery(
            "UPDATE `tblAPIRetryLabels` SET `endedAt` = NOW(), `endedReason` = 'expired', `activeLabel` = NULL, `requestHash` = NULL "
            . 'WHERE `activeLabel` IS NOT NULL AND `retryLabelID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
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

/**
 * 🧽 An account's details are being removed: end its labels and empty both
 *    fingerprints. The rows stay. Called inside the caller's transaction, which
 *    a database error undoes.
 *
 * @param int    $userID
 * @param string $reason 'account_erased' or 'account_expired'
 * @return void
 */
function apiRetryForgetAccount(int $userID, string $reason): void
{
    if (apiRetryReady() === false) {
        return;
    }
    // 📌 The dates come first: they look at activeLabel before it is emptied.
    $stmt = dbQuery(
        'UPDATE `tblAPIRetryLabels` SET `endedReason` = IF(`activeLabel` IS NULL, `endedReason`, ?), `endedAt` = IF(`activeLabel` IS NULL, `endedAt`, NOW()), '
        . '`activeLabel` = NULL, `requestHash` = NULL, `labelHash` = NULL WHERE `userID` = ?',
        'si',
        [$reason, $userID]
    );
    $stmt->close();
}
