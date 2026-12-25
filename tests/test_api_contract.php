<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - API contract: the code and openapi.json say the same thing
 * ==============================================================================
 *
 * Path: tests/test_api_contract.php
 *
 * Plan item 1.8 (#230). Fails when the API's code and its published
 * description (public_html/api/v1/openapi.json) drift apart:
 *
 *   1. Routes and methods (the router's own $routes table).
 *   2. Error statuses: those the router gives for a route's flags, and those
 *      written in its handler or in anything the handler calls.
 *   3. The field names of the answers that carry records.
 *   4. Dates: declared "date-time", and sent as RFC 3339.
 *   5. A dynamic code's possible states.
 *   6. The published text: no internal decision or issue numbers.
 *
 * WHAT IT CANNOT SEE: a status held in a variable or a constant, a field
 * added to an answer this file does not list, and anything only a real
 * database can show. tests/integration/api_contract_real_mysql.php calls the
 * routes and checks the real answers.
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

requireFn('fn_api_dates.php');
requireFn('fn_api_redirects.php');
requireFn('fn_api_account.php');

$ctDs       = DIRECTORY_SEPARATOR;
$ctApiDir   = CUERCODE_SITE_ROOT . 'public_html' . $ctDs . 'api' . $ctDs . 'v1' . $ctDs;
$ctSpecText = (string) file_get_contents($ctApiDir . 'openapi.json');
$ctSpec     = json_decode($ctSpecText, true);
$ctRouter   = (string) file_get_contents($ctApiDir . 'index.php');

assertTrue(is_array($ctSpec), 'contract: openapi.json is valid JSON');

// ==============================================================================
// 🧰 Reading PHP source as PHP reads it (tokens, not text searches)
// ==============================================================================

/**
 * 🧰 Every function of the _functions folder: name => its source, comments
 *    left out.
 *
 * @return array<string, string>
 */
$ctFunctions = static function (): array {
    $functions = [];

    foreach (glob(CUERCODE_FUNCTIONS_DIR . '*.php') as $file) {
        $tokens = token_get_all((string) file_get_contents($file));
        $count  = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $j = $i + 1;
            while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue; // 📌 A closure has no name.
            }

            $name  = $tokens[$j][1];
            $depth = 0;
            $body  = '';
            for ($k = $j; $k < $count; $k++) {
                $token = $tokens[$k];
                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $text = $token[1];
                } else {
                    $text = $token;
                }
                $body .= $text;

                if ($text === '{' || (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
                    $depth++;
                }
                if ($text === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            $functions[$name] = $body;
        }
    }

    return $functions;
};

/**
 * 🧰 Every [...] in a piece of source that has string keys: key => the source
 *    of its value.
 *
 * @param string $source A function's source
 * @return array<int, array<string, string>>
 */
$ctArrays = static function (string $source): array {
    $tokens = token_get_all('<?php ' . $source);
    $stack  = [];
    $found  = [];

    foreach ($tokens as $token) {
        if (is_array($token)) {
            $text = $token[1];
        } else {
            $text = $token;
        }
        $top = count($stack) - 1;

        // 📌 A comma at an array's own level ends the current value.
        if ($text === ',' && $top >= 0 && $stack[$top]['open'] === '[') {
            $stack[$top]['key']  = null;
            $stack[$top]['last'] = null;
            continue;
        }

        if ($text === ']' || $text === ')' || $text === '}') {
            $frame = array_pop($stack);
            if ($frame !== null && $frame['open'] === '[' && $frame['items'] !== []) {
                $found[] = $frame['items'];
            }
        }

        // 📌 Everything inside a value belongs to every value around it.
        foreach ($stack as $index => $frame) {
            if ($frame['key'] !== null) {
                $stack[$index]['items'][$frame['key']] .= $text;
            }
        }

        if ($text === '[' || $text === '(' || $text === '{' || $text === '${') {
            $stack[] = ['open' => $text, 'items' => [], 'key' => null, 'last' => null];
            continue;
        }

        $top = count($stack) - 1;
        if ($top < 0) {
            continue;
        }
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $stack[$top]['key'] === null) {
            $stack[$top]['last'] = trim($text, "'\"");
        } elseif (is_array($token) && $token[0] === T_DOUBLE_ARROW && $stack[$top]['last'] !== null) {
            $stack[$top]['key'] = $stack[$top]['last'];
            $stack[$top]['items'][$stack[$top]['key']] = '';
            $stack[$top]['last'] = null;
        }
    }

    return $found;
};

$ctSource = $ctFunctions();

// ==============================================================================
// 1. Routes and methods
// ==============================================================================
// 📌 The $routes table is plain literal values, so it can be read on its own
//    without running the router (which would send headers and exit).

$ctStart = strpos($ctRouter, '$routes = [');
$ctEnd   = strpos($ctRouter, PHP_EOL . '];', (int) $ctStart);
assertTrue($ctStart !== false && $ctEnd !== false, 'contract: the router\'s route table was found');
$ctRoutes = eval('return ' . substr($ctRouter, $ctStart + strlen('$routes = '), $ctEnd - $ctStart - strlen('$routes = ') + strlen(PHP_EOL . ']')) . ';');

// 🌐 Browser sign-in pages: documented, but not routes of the JSON API.
$ctNotRoutes = ['/auth/{provider}', '/auth/callback/{provider}'];

$ctCodeRoutes = [];
foreach ($ctRoutes as $ctRoute) {
    foreach ($ctRoute['methods'] as $ctMethod) {
        $ctCodeRoutes[] = $ctMethod . ' /' . $ctRoute['pattern'];
    }
}
$ctSpecRoutes = [];
foreach ($ctSpec['paths'] as $ctPath => $ctItem) {
    if (in_array($ctPath, $ctNotRoutes, true)) {
        continue;
    }
    foreach (['get', 'post', 'put', 'patch', 'delete'] as $ctVerb) {
        if (isset($ctItem[$ctVerb])) {
            $ctSpecRoutes[] = strtoupper($ctVerb) . ' ' . $ctPath;
        }
    }
}
assertEquals([], array_values(array_diff($ctCodeRoutes, $ctSpecRoutes)), 'contract: every route in the code is in openapi.json');
assertEquals([], array_values(array_diff($ctSpecRoutes, $ctCodeRoutes)), 'contract: every route in openapi.json is in the code');

// ==============================================================================
// 2. Error statuses
// ==============================================================================

// 🔀 Three handlers only choose by method; each method is checked against
//    the function it is really sent to.
$ctPerMethod = [
    'handleQrCodeItem'        => ['GET' => 'handleGetQRCode', 'PATCH' => 'handlePatchQRCode', 'DELETE' => 'handleDeleteQRCode'],
    'handleQrDestinationItem' => ['GET' => 'handleGetRedirectDestination', 'PATCH' => 'handlePatchRedirectDestination'],
    'handleApiKeysCollection' => ['GET' => 'handleListApiKeys', 'POST' => 'handleCreateApiKey'],
];

/**
 * 🧰 Every literal error status a function, or anything it calls, can send.
 *
 * @return array<int, int>
 */
$ctStatuses = static function (string $start) use ($ctSource): array {
    $seen     = [];
    $queue    = [$start];
    $statuses = [];

    while ($queue !== []) {
        $name = array_pop($queue);
        if (isset($seen[$name]) || !isset($ctSource[$name])) {
            continue;
        }
        $seen[$name] = true;
        $body        = $ctSource[$name];

        // 📌 The three answer functions themselves hold no route's statuses.
        if ($name === 'errorResponse' || $name === 'successResponse' || $name === 'jsonResponse') {
            continue;
        }

        preg_match_all("/'httpCode'\\s*=>\\s*([45][0-9][0-9])/", $body, $inArrays);
        preg_match_all('/errorResponse\\((?:[^;]|;(?=[^\\n]*\'))*?,\\s*([45][0-9][0-9])\\s*[,)]/s', $body, $inCalls);
        foreach (array_merge($inArrays[1], $inCalls[1]) as $status) {
            $statuses[(int) $status] = true;
        }

        preg_match_all('/\\b([a-zA-Z_][a-zA-Z0-9_]*)\\s*\\(/', $body, $calls);
        foreach (array_unique($calls[1]) as $called) {
            $queue[] = $called;
        }
    }

    return array_keys($statuses);
};

foreach ($ctRoutes as $ctRoute) {
    $ctPath = '/' . $ctRoute['pattern'];

    foreach ($ctRoute['methods'] as $ctMethod) {
        $ctOperation = $ctSpec['paths'][$ctPath][strtolower($ctMethod)] ?? null;
        if ($ctOperation === null) {
            continue; // 📌 Already failed above.
        }
        $ctDocumented = array_map('intval', array_keys($ctOperation['responses']));

        $ctHandler = $ctRoute['handler'];
        if (isset($ctPerMethod[$ctHandler])) {
            $ctHandler = $ctPerMethod[$ctHandler][$ctMethod];
        }
        assertTrue(isset($ctSource[$ctHandler]), 'contract: the handler ' . $ctHandler . '() exists');
        $ctNeeded = $ctStatuses($ctHandler);

        // 🚦 What the router itself sends, from the route's flags.
        $ctScope = $ctRoute['requiredScope'];
        if (is_array($ctScope)) {
            $ctScope = $ctScope[$ctMethod] ?? null;
        }
        $ctRefusesKey = $ctRoute['auth'] === true || ($ctRoute['refuseBadKey'] ?? false) === true;
        if ($ctRefusesKey) {
            $ctNeeded[] = 401;
        }
        // 🛠️ A key that is sent is checked, and one that cannot be checked
        //    (database outage) answers 503.
        if ($ctRefusesKey || str_starts_with($ctRoute['pattern'], 'auth/')) {
            $ctNeeded[] = 503;
        }
        if ($ctScope !== null) {
            $ctNeeded[] = 403;
        }
        if ($ctRoute['requiredFeature'] !== null) {
            $ctNeeded[] = 402;
        }
        if ($ctRoute['rateLimit'] === true) {
            $ctNeeded[] = 429;
        }
        if ($ctMethod === 'POST' || $ctMethod === 'PATCH') {
            // 📦 A body too large, not JSON, or not valid JSON.
            array_push($ctNeeded, 400, 413, 415);
        }

        $ctMissing = array_values(array_unique(array_diff($ctNeeded, $ctDocumented)));
        sort($ctMissing);
        assertEquals([], $ctMissing, 'contract: openapi.json documents every error status of ' . $ctMethod . ' ' . $ctPath);
    }
}

// 🔑 Only /health (and the account routes, which check for themselves) may
//    carry on past a wrong key on a route anyone may use.
foreach ($ctRoutes as $ctRoute) {
    if ($ctRoute['auth'] === false && !str_starts_with($ctRoute['pattern'], 'auth/') && $ctRoute['pattern'] !== 'health') {
        assertTrue(($ctRoute['refuseBadKey'] ?? false) === true, 'contract: /' . $ctRoute['pattern'] . ' refuses a wrong key with 401');
    }
}
assertContains('$auth[\'method\'] === \'api_key\';', $ctRouter, 'contract: the router acts on refuseBadKey only when a key was sent');
assertContains('($matchedRoute[\'auth\'] === true || $badKeyRefused) && $auth[\'authenticated\'] === false', $ctRouter, 'contract: ...and refuses it');

// ==============================================================================
// 3. Field names
// ==============================================================================

$ctSchemas = $ctSpec['components']['schemas'];

/**
 * 🧰 The one list of fields a function builds that holds $marker.
 *
 * @return array<int, string>
 */
$ctBuilt = static function (string $function, string $marker) use ($ctSource, $ctArrays): array {
    foreach ($ctArrays($ctSource[$function] ?? '') as $items) {
        if (array_key_exists($marker, $items)) {
            $names = array_keys($items);
            sort($names);
            return $names;
        }
    }

    return [];
};

$ctDeclared = static function (array $schema): array {
    $names = array_keys($schema['properties'] ?? []);
    sort($names);
    return $names;
};

$ctFieldChecks = [
    ['listApiKeysForUser', 'prefix', $ctSchemas['ApiKeyInfo']],
    ['createApiKeyForUser', 'api_key', $ctSchemas['ApiKeySecretResponse']['properties']['data']],
    ['rotateApiKeyForUser', 'api_key', $ctSchemas['ApiKeyRotateResponse']['properties']['data']],
    ['listUserSessions', 'masked_id', $ctSchemas['SessionInfo']],
    ['qrCodeListAnswer', 'download_url', $ctSchemas['QrCodeSummary']],
    ['handleGetQRCode', 'download_url', $ctSchemas['QrCodeSummary']],
    ['handlePatchQRCode', 'updated_at', $ctSchemas['PatchQrCodeResponse']['properties']['data']],
    ['eraseUserAccount', 'erased_at', $ctSchemas['AccountEraseResponse']['properties']['data']],
    ['handleHealthCheck', 'php_version', $ctSchemas['HealthResponse']['properties']['data']],
    ['accountExportParts', 'has_custom_avatar', $ctSchemas['AccountExportProfile']],
    ['accountExportParts', 'input_data', $ctSchemas['AccountExportSavedQrCode']],
    ['accountExportUnsavedCodesEach', 'payload', $ctSchemas['AccountExportUnsavedQrCode']],
    ['accountExportParts', 'masked_id', $ctSchemas['AccountExportSession']],
    ['accountExportParts', 'provider_txn_ref', $ctSchemas['AccountExportPayment']],
    ['accountExportParts', 'plan_key', $ctSchemas['AccountExportSubscription']],
    ['accountExportParts', 'masked_subject', $ctSchemas['AccountExportLinkedSsoProvider']],
    ['webLinkMemberExportEach', 'ended_reason', $ctSchemas['AccountDataExportResponse']['properties']['data']['properties']['web_link_codes']['items']],
    ['linkReviewFlagsForExport', 'raised_at', $ctSchemas['AccountDataExportResponse']['properties']['data']['properties']['dynamic_qr_review_flags']['items']],
];
foreach ($ctFieldChecks as [$ctFunction, $ctMarker, $ctSchema]) {
    assertEquals($ctDeclared($ctSchema), $ctBuilt($ctFunction, $ctMarker), 'contract: the fields ' . $ctFunction . '() builds are the ones openapi.json lists');
}

// 📤 The parts of "Download my data".
$ctExportParts = array_keys(accountExportParts(1, false));
sort($ctExportParts);
assertEquals($ctDeclared($ctSchemas['AccountDataExportResponse']['properties']['data']), $ctExportParts, 'contract: the parts of the data download are the ones openapi.json lists');

// 🔗 A dynamic code, built by the real function from a made-up stored row.
$ctRow = [
    'redirectID' => 1, 'redirectUUID' => '123e4567-e89b-42d3-a456-426614174000', 'syncState' => 'active', 'isActive' => 1,
    'shortCode' => 'Ab3dE9x', 'destinationURL' => 'https://example.com/menu', 'previousDestinationURL' => null,
    'destinationUpdatedAt' => '2026-12-23 10:00:00', 'disabledReason' => null, 'createdAt' => '2026-12-23 10:00:00',
    'updatedAt' => '2026-12-23 10:00:00', 'suspendedAt' => null,
];
$ctWaiting = ['queueID' => 1, 'destinationURL' => 'https://example.com/new', 'occasion' => 'change', 'wantActive' => null, 'queuedAt' => '2026-12-23 10:00:00'];
$ctView    = dynamicQrPublicView($ctRow, $ctWaiting, '2026-12-30 10:00:00');
$ctNames   = array_keys($ctView);
sort($ctNames);
assertEquals($ctDeclared($ctSchemas['DynamicCode']), $ctNames, 'contract: a dynamic code has the fields openapi.json lists');
$ctNames = array_keys($ctView['pending_check']);
sort($ctNames);
assertEquals($ctDeclared($ctSchemas['DynamicCode']['properties']['pending_check']), $ctNames, 'contract: ...and so does pending_check');

// 📤 What the data download adds to each dynamic code.
preg_match_all('/\\$view\\[\'([a-z_]+)\'\\]\\s*=[^=]/', $ctSource['dynamicQrMemberExportCodesEach'] ?? '', $ctAdded);
$ctExtra = array_values(array_unique($ctAdded[1]));
sort($ctExtra);
assertEquals($ctDeclared($ctSchemas['AccountDataExportResponse']['properties']['data']['properties']['dynamic_qr_codes']['items']['allOf'][1]), $ctExtra, 'contract: the extra fields of a dynamic code in the data download are the ones openapi.json lists');

// ==============================================================================
// 4. Dates
// ==============================================================================

assertEquals('2026-12-23T10:00:00+00:00', apiDateTime('2026-12-23 10:00:00'), 'contract: a stored UTC time is sent as RFC 3339');
assertEquals('2026-12-23T10:00:00+00:00', apiDateTime('2026-12-23 10:00:00.123456'), 'contract: ...without a fraction of a second');
assertEquals('2026-12-23T10:00:00+00:00', apiDateTime('2026-12-23T10:00:00+00:00'), 'contract: ...and is not changed twice');
assertEquals(null, apiDateTime(null), 'contract: no date stays null');

$ctRfc3339 = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\\+00:00$/';
foreach ([$ctView['destination_updated_at'], $ctView['created_at'], $ctView['updated_at'], $ctView['changes_locked_until'], $ctView['pending_check']['queued_at']] as $ctValue) {
    assertMatches($ctRfc3339, (string) $ctValue, 'contract: every date of a dynamic code is RFC 3339');
}

// 🏷️ A field whose name says it is a time is declared one.
$ctDateName = '/_(at|until|since|start|end)$/';
$ctUndeclared = [];
$ctWalk = static function (mixed $node, string $where) use (&$ctWalk, &$ctUndeclared, $ctDateName): void {
    if (!is_array($node)) {
        return;
    }
    foreach ($node['properties'] ?? [] as $name => $property) {
        if (preg_match($ctDateName, (string) $name) === 1 && ($property['format'] ?? '') !== 'date-time') {
            $ctUndeclared[] = $where . '.' . $name;
        }
    }
    foreach ($node as $key => $child) {
        $ctWalk($child, $where . '/' . $key);
    }
};
$ctWalk($ctSpec, '');
assertEquals([], $ctUndeclared, 'contract: every date field in openapi.json is declared "date-time"');
assertTrue(preg_match('/[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}/', $ctSpecText) !== 1, 'contract: openapi.json shows no date in the database\'s own shape');

// 🔎 Every date field the API's functions build from a stored value goes
//    through apiDateTime(). The three below are also read by the account
//    page, so their API handlers convert them instead.
$ctSharedWithPages = ['listUserSessions', 'listApiKeysForUser', 'createApiKeyForUser'];
$ctAnswering = ['accountExportParts', 'accountExportUnsavedCodesEach', 'webLinkMemberExportEach', 'eraseUserAccount', 'qrCodeListAnswer', 'handleGetQRCode', 'handlePatchQRCode', 'dynamicQrPublicView'];
foreach ($ctAnswering as $ctFunction) {
    $ctRaw = [];
    foreach ($ctArrays($ctSource[$ctFunction] ?? '') as $ctItems) {
        foreach ($ctItems as $ctName => $ctValue) {
            if (preg_match($ctDateName, $ctName) === 1 && str_contains($ctValue, '$') && !str_contains($ctValue, 'apiDateTime(')) {
                $ctRaw[] = $ctName;
            }
        }
    }
    assertEquals([], $ctRaw, 'contract: ' . $ctFunction . '() sends its dates as RFC 3339');
}
assertContains('apiDateFields($session', $ctSource['handleAccountSessionsList'] ?? '', 'contract: GET /account/sessions converts its dates');
assertContains('apiDateFields($key', $ctSource['handleListApiKeys'] ?? '', 'contract: GET /keys converts its dates');
assertContains('apiDateFields($result', $ctSource['handleCreateApiKey'] ?? '', 'contract: POST /keys converts its dates');
assertContains('apiDateFields($result', $ctSource['handleRotateApiKey'] ?? '', 'contract: POST /keys/{id}/rotate converts its dates');
assertContains('apiDateFields($apiKeyRow', $ctSource['accountExportParts'] ?? '', 'contract: the data download converts its keys\' dates');
assertContains('apiDateFields($reviewFlag', $ctSource['accountExportParts'] ?? '', 'contract: ...and its review flags\' dates');
foreach (['suspendedAt', 'scanTotalAt', 'scanTotalSince', 'erasureSwitchOffDueAt'] as $ctColumn) {
    assertContains('apiDateTime($row[\'' . $ctColumn . '\'])', $ctSource['dynamicQrMemberExportCodesEach'] ?? '', 'contract: the data download converts ' . $ctColumn);
}

// ==============================================================================
// 5. A dynamic code's states
// ==============================================================================

preg_match_all('/\\$state\\s*=\\s*\'([a-z_]+)\';/', $ctSource['dynamicQrPublicView'] ?? '', $ctStateMatches);
$ctStates = array_values(array_unique($ctStateMatches[1]));
sort($ctStates);
$ctListed = $ctSchemas['DynamicCode']['properties']['state']['enum'];
sort($ctListed);
assertEquals($ctStates, $ctListed, 'contract: openapi.json lists exactly the states the code can give');

// ==============================================================================
// 6. The published text and server addresses
// ==============================================================================

preg_match_all('/#[0-9]{2,3}\\b|[Dd]ecisions? [0-9]|\\bWP[0-9]|\\bupgrade [0-9]{4}\\b/', $ctSpecText, $ctNotes);
assertEquals([], $ctNotes[0], 'contract: openapi.json carries no internal decision, issue or upgrade numbers');
assertEquals(['/api/v1', 'https://cuercode.net/api/v1'], array_column($ctSpec['servers'], 'url'), 'contract: the server list has this site and the live site\'s full address');
