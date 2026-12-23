<?php

/**
 * ==============================================================================
 * 👤 CueRCode - Who is making this request (#228, plan item 1.1)
 * ==============================================================================
 *
 * Path: _functions/fn_request_actor.php
 *
 * WHAT IT DOES (plain English):
 *   Answers one question in one place: which account, and which API key, is
 *   behind the current request? It is used to record who MADE each code
 *   (tblQRCodes.madeByUserID and apiKeyID) and who did each thing in the
 *   activity log. Before #228 both read a session value that nothing ever set,
 *   so every code and log line was anonymous.
 *
 * THE RULES:
 *   - An API request: only what that request itself proved. A working API key
 *     means the key's account and the key. A working page token means whoever
 *     is signed in (if anybody). No credentials, or wrong ones, means nobody -
 *     a sign-in cookie alone is never enough there.
 *   - A website page (the router has not spoken): whoever is signed in.
 *
 * ⚠️ "Maker" is not "saved". tblQRCodes.userID still means "kept in this
 *    person's saved codes" and is set only by POST /api/v1/save, so the
 *    saved-codes allowance and lists are unchanged.
 *
 * @package     CueRCode
 * @subpackage  Accounts
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#228)
 * @see         fn_api_auth.php - authenticateAPIRequest()
 * @see         fn_auth.php     - currentUser()
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

/**
 * 📥 The API router records how the request signed in (or a test forgets it).
 *
 * @param array<string, mixed>|null $auth   authenticateAPIRequest()'s answer
 * @param bool                      $forget True to go back to "no API request"
 * @return array<string, mixed>|null What is now recorded
 */
function requestActorApiAuth(?array $auth = null, bool $forget = false): ?array
{
    static $recorded = null;

    if ($forget) {
        $recorded = null;
    } elseif ($auth !== null) {
        $recorded = $auth;
        // 👤 A page-token request: note who is signed in NOW, before the
        //    slow work of drawing a code. If that account is erased while
        //    the request runs, the code is still attributed to it, and so is
        //    refused a record (saveQRCodeRecord()) instead of being kept as
        //    an anonymous one.
        if (!empty($auth['authenticated']) && isset($auth['method']) && $auth['method'] === 'csrf' && function_exists('currentUser')) {
            $user = currentUser(false);
            if ($user !== null && isset($user['userID'])) {
                $recorded['signedInUserID'] = (int) $user['userID'];
            }
        }
    }

    return $recorded;
}

/**
 * 👤 The account and API key behind the current request.
 *
 * The signed-in person is looked up when asked (so a sign-in that happens
 * during the request is seen), and the lookup does not update the session's
 * "last seen" time: asking who someone is must not write anything.
 *
 * @return array{userID: int|null, apiKeyID: int|null}
 */
function requestActor(): array
{
    $actor = [
        'userID'   => null,
        'apiKeyID' => null,
    ];

    $auth = requestActorApiAuth();

    if ($auth !== null) {
        if (empty($auth['authenticated'])) {
            return $actor;
        }
        $method = '';
        if (isset($auth['method'])) {
            $method = $auth['method'];
        }
        if ($method === 'api_key') {
            if (isset($auth['apiKeyId'])) {
                $actor['apiKeyID'] = (int) $auth['apiKeyId'];
            }
            // 🔑 Read when the key was checked, so no second question that
            //    could fail and leave the code with no owner.
            if (isset($auth['apiKeyUserId'])) {
                $actor['userID'] = (int) $auth['apiKeyUserId'];
            }
            return $actor;
        }
        if ($method !== 'csrf') {
            return $actor;
        }
    }

    if (function_exists('currentUser')) {
        $user = currentUser(false);
        if ($user !== null && isset($user['userID'])) {
            $actor['userID'] = (int) $user['userID'];
        }
    }

    if ($actor['userID'] === null && isset($auth['signedInUserID'])) {
        $actor['userID'] = (int) $auth['signedInUserID'];
    }

    return $actor;
}

/**
 * 🙅 From here on, this run records NOBODY: not the API key's account and not
 * whoever is signed in. For work that is the site's own, done at the end of
 * somebody's request (the optional email job).
 *
 * @return void
 */
function requestActorSetNobody(): void
{
    requestActorApiAuth(['authenticated' => false, 'method' => 'anonymous']);
}

/**
 * 🔑 The ids of an account's API keys (working or revoked). A failed read
 * throws, so a caller never mistakes it for "no keys".
 *
 * @param int $userID The account
 * @return array<int, int>
 */
function qrAccountApiKeyIds(int $userID): array
{
    $stmt = dbQuery('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE `userID` = ?', 'i', [$userID]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $ids = [];
    foreach ($rows as $row) {
        $ids[] = (int) $row['apiKeyID'];
    }

    return $ids;
}

/**
 * 👤 Who made a code that is not saved yet.
 *
 * Its recorded maker; failing that (a code made with a key before upgrade
 * 0046 was applied), the key's account.
 *
 * @param array<string, mixed> $row A tblQRCodes row (madeByUserID, apiKeyID)
 * @return int|null The account; null = nobody recorded (anonymous code);
 *                  0 = made with a key whose account cannot be found, so
 *                  nobody may have it
 */
function qrCodeMakerUserId(array $row): ?int
{
    if (isset($row['madeByUserID'])) {
        return (int) $row['madeByUserID'];
    }
    if (!isset($row['apiKeyID'])) {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `userID` FROM `tblAPIKeys` WHERE `apiKeyID` = ? LIMIT 1', 'i', [(int) $row['apiKeyID']]);
        $key  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }

    if (is_array($key) && isset($key['userID'])) {
        return (int) $key['userID'];
    }

    return 0;
}

/**
 * 🧱 Has database upgrade 0046 (tblQRCodes.madeByUserID) been applied?
 *
 * Until it has, codes keep the key that made them but no maker, and the
 * download and save rules are as they were. If the question itself cannot be
 * answered the column is assumed to be there, so the ownership rules are
 * never skipped by a passing database error (the query that follows fails
 * instead, and nothing is given out).
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function qrMadeByColumnReady(bool $forget = false): bool
{
    static $ready = null;

    if ($forget) {
        $ready = null;
        return false;
    }

    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            ['tblQRCodes', 'madeByUserID']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    $ready = (is_array($row) && isset($row['found']) && (int) $row['found'] === 1);

    return $ready;
}
