<?php

/**
 * ==============================================================================
 * 🪪 CueRCode - GET /api/v1/me: what is this API key, and what may it still do?
 * ==============================================================================
 *
 * Path: _functions/fn_api_me.php
 *
 * For an app's "Test connection" button: it proves that the key works without
 * making a code, and says which key it is, when it ends, how much of its
 * allowance is left and which copy of the site answered.
 *
 * 🔒 Never the email address, the account number, another key, or the key
 *    itself. The database numbers of the key and the account are not given
 *    either.
 *
 * ⏳ It is an ordinary call: it uses one of the calls it counts, and it is a
 *    use of the key, so it moves the date the key would end when unused
 *    (decision 0107). An app must not call it on a timer: a key nobody needs
 *    any more would then never end.
 *
 * 📅 Every number uses the same rule as the place that enforces it: the calls
 *    checkRateLimit(), the saved codes countSavedQrCodesForUser() and
 *    limitFor(), the keeping times codeKeepLimitsFor(), the key's end
 *    apiKeyEndSql(). When one of them cannot be read the answer is 503, never
 *    a guess.
 *
 * @package     CueRCode
 * @subpackage  Functions
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         .claude/plans/app-integration-plan.md - stage 2
 * @see         public_html/developers/integration/ - what an app is told
 */

// 🛡️ Direct access guard
if (basename($_SERVER['PHP_SELF']) === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * 🔑 The key that was sent: its name, first characters, permissions, whether it
 *    is the old secret of a replaced key, and when it ends. A database problem
 *    throws.
 *
 * It reads the row of the secret that was SENT. The router's $auth names the
 * key that took over instead, because the two share one allowance.
 *
 * @param string $apiKey The key as it was sent
 * @return array{name: string|null, prefix: string, scopes: array<int, string>, is_old_secret: bool, expires_at: string|null}
 */
function apiMeKey(#[\SensitiveParameter] string $apiKey): array
{
    $upgraded = apiKeyExpiryReady();
    if ($upgraded === null) {
        throw new \RuntimeException('It could not be told whether upgrade 0060 is in place.');
    }

    // 🧱 Before upgrade 0060 there are no old secrets, and a key ends only on
    //    a date somebody chose.
    $columns = '`expiresAt` AS `endsAt`, NULL AS `replacedByKeyID`';
    if ($upgraded) {
        $columns = apiKeyEndSql('', apiKeyUnusedMonths()) . ' AS `endsAt`, `replacedByKeyID`';
    }

    $stmt = dbQuery(
        'SELECT `apiKeyName`, `apiKeyPrefix`, `permissions`, ' . $columns . ' FROM `tblAPIKeys` WHERE `apiKeyHash` = ? LIMIT 1',
        's',
        [hashAPIKey($apiKey)]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        throw new \RuntimeException('The key of this request is not there any more.');
    }

    // 🏷️ Only text entries, like the list of keys.
    $scopes = [];
    $stored = json_decode((string) $row['permissions'], true);
    if (is_array($stored)) {
        foreach ($stored as $scope) {
            if (is_string($scope)) {
                $scopes[] = $scope;
            }
        }
    }

    return [
        'name'          => $row['apiKeyName'],
        'prefix'        => (string) $row['apiKeyPrefix'],
        'scopes'        => $scopes,
        'is_old_secret' => ($row['replacedByKeyID'] !== null),
        'expires_at'    => apiDateTime($row['endsAt']),
    ];
}

/**
 * ⏱️ The calls allowed and left, this one already taken off. The windows are
 *    those of checkRateLimit(): the last 60 seconds and the last 24 hours. A
 *    database problem throws.
 *
 * @param int                             $apiKeyID The key that took over, if this one was replaced
 * @param array{perMin: int, perDay: int} $limits   From the router
 * @return array{per_minute: array{allowed: int, left: int}, per_day: array{allowed: int, left: int}}
 */
function apiMeCalls(int $apiKeyID, array $limits): array
{
    $stmt = dbQuery(
        'SELECT COUNT(*) AS `lastDay`, COALESCE(SUM(`requestedAt` >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)), 0) AS `lastMinute` '
        . 'FROM `tblAPIRateLog` WHERE `apiKeyID` = ? AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
        'i',
        [$apiKeyID]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return [
        'per_minute' => ['allowed' => (int) $limits['perMin'], 'left' => max(0, (int) $limits['perMin'] - (int) $row['lastMinute'])],
        'per_day'    => ['allowed' => (int) $limits['perDay'], 'left' => max(0, (int) $limits['perDay'] - (int) $row['lastDay'])],
    ];
}

/**
 * 📚 The saved codes the account has and may have. A database problem throws.
 *
 * @param int|null $userID Null: a key that belongs to no account, which cannot save
 * @return array{used: int, allowed: int|null} "allowed" null: no limit
 */
function apiMeSavedCodes(?int $userID): array
{
    if ($userID === null) {
        return ['used' => 0, 'allowed' => 0];
    }

    // 🔢 Asked here, because countSavedQrCodesForUser() gives 0 when it cannot count.
    $stmt = dbQuery('SELECT COUNT(*) AS `savedCount` FROM `tblQRCodes` WHERE `userID` = ? AND `deletedAt` IS NULL', 'i', [$userID]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $allowed = limitFor('saved_codes', $userID);
    if ($allowed === -1) {
        $allowed = null;
    }

    return ['used' => (int) $row['savedCount'], 'allowed' => $allowed];
}

/**
 * 🪪 Handle GET /api/v1/me. Any permission will do; API keys only.
 *
 * @param array $auth The router's authentication context
 * @return void (ends with errorResponse() or successResponse())
 */
function handleGetMe(array $auth): void
{
    if (!isset($auth['method']) || $auth['method'] !== 'api_key') {
        errorResponse('This address tells an app about its own API key. Send the key in the X-API-Key header.', 403, 'API_KEY_REQUIRED');
        return;
    }

    try {
        $userID = null;
        if (isset($auth['apiKeyUserId'])) {
            $userID = (int) $auth['apiKeyUserId'];
        }

        $key   = apiMeKey((string) $_SERVER['HTTP_X_API_KEY']);
        $calls = apiMeCalls((int) $auth['apiKeyId'], $auth['rateLimits']);
        $saved = apiMeSavedCodes($userID);
        $keep  = codeKeepLimitsFor($userID);
        if ($keep === null || featuresReadFailed()) {
            throw new \RuntimeException('The limits of the plan could not be read.');
        }
    } catch (\Throwable $e) {
        // 🤐 The kind of problem only: a database message can hold values.
        if (function_exists('logError')) {
            logError('error', 'GET /me could not be answered', logErrorKind($e));
        }
        errorResponse('This cannot be answered just now. Please try again in a few minutes.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    successResponse(
        [
            'key'              => $key,
            'calls'            => $calls,
            'saved_codes'      => $saved,
            'keeping_time'     => [
                'shortest_days' => $keep['shortest'],
                'longest_days'  => $keep['longest'],
                'until_deleted' => $keep['untilDeleted'],
            ],
            'dynamic_codes_on' => dynamicQrMasterSwitchOn(),
            'site_copy'        => siteCopyCurrent(),
        ],
        'This API key works.'
    );
}
