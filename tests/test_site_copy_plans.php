<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: each test copy's own plans and prices (#210 package B)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_plans.php
 *
 * Decision 0073 (Go2My.Link D-056, D-070, D-086): a test site keeps its own
 * plans and prices, follows live for what it has not changed, and the
 * stricter of its limits and live's applies when something is made or
 * counted. The parts that need no database are here: laying a copy's
 * changes over live's rows, keeping only what differs from live, the
 * stricter plan, every plan limit classified, and the refusals. The real
 * screens, the pricing list and "live's rows never change" are section P of
 * tests/integration/site_copy_values_real_mysql.php.
 *
 * NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 package B)
 */

requireFn('fn_site_copy_plans.php');

// ==============================================================================
// 🧠 Laying the changes over live's row, and keeping only differences
// ==============================================================================
$scpLive = ['planID' => 5, 'planKey' => 'pro', 'planName' => 'Pro', 'sortOrder' => 20, 'isActive' => 1, 'maxSales' => null, 'limitsJSON' => '{"dynamic_codes": 25}'];
assertEquals($scpLive, siteCopyOverlayRow($scpLive, null, siteCopyPlanColumns()), 'no changes: live\'s row as it is');
$scpOver = siteCopyOverlayRow($scpLive, ['planName' => 'Pro (alpha)', 'planKey' => 'hacked', 'isActive' => '0'], siteCopyPlanColumns());
assertEquals('Pro (alpha)', $scpOver['planName'], 'a changed column is the copy\'s');
assertEquals('pro', $scpOver['planKey'], 'the plan key is never taken from the copy\'s row');
assertEquals('0', $scpOver['isActive'], 'off sale on the copy');
assertEquals(20, $scpOver['sortOrder'], 'an unchanged column follows live');
assertEquals(['planName' => 'Pro (alpha)'], siteCopyOverlayMerge($scpLive, [], ['planName' => 'Pro (alpha)', 'sortOrder' => 20], siteCopyPlanColumns()), 'only what differs from live is kept');
assertEquals(['sortOrder' => '30'], siteCopyOverlayMerge($scpLive, ['planName' => 'Pro (alpha)', 'sortOrder' => '30'], ['planName' => 'Pro'], siteCopyPlanColumns()), 'set back to live\'s value: that column follows live again; earlier changes are kept');
assertEquals([], siteCopyOverlayMerge($scpLive, [], ['planKey' => 'other', 'planID' => 9], siteCopyPlanColumns()), 'identity columns are never kept');
assertEquals(['maxSales' => '10'], siteCopyOverlayMerge($scpLive, [], ['maxSales' => 10], siteCopyPlanColumns()), 'empty on live, a number on the copy: kept');
assertEquals(['amount' => '3.99'], siteCopyOverlayMerge(['amount' => '4.990', 'currency' => 'GBP'], [], ['amount' => '3.99', 'currency' => 'USD'], siteCopyPriceColumns()), 'a price: the amount only, never its currency');
// 🔑 Round 27 M1: a price is kept under "<planID>:<priceKey>" - a price key is unique only within its plan.
$scpRows = siteCopyOverlayList([7 => ['planID' => 2, 'priceKey' => 'm_gbp', 'amount' => '4.99'], 8 => ['planID' => 2, 'priceKey' => 'y_gbp', 'amount' => '49.99'], 9 => ['planID' => 3, 'priceKey' => 'm_gbp', 'amount' => '9.99']], CUERCODE_SITE_COPY_KIND_PRICE, ['2:m_gbp' => ['amount' => '1.00']]);
assertTrue($scpRows[7]['amount'] === '1.00' && $scpRows[8]['amount'] === '49.99', 'a list of prices: each by its plan and key, the list\'s own keys kept');
assertEquals('9.99', $scpRows[9]['amount'], 'round 27 M1: another plan\'s price with the same key is not changed');
assertEquals('3:m_gbp', siteCopyPriceRowKey(['planID' => '3', 'priceKey' => 'm_gbp']), 'round 27 M1: the key names the plan and the price');
assertEquals('', siteCopyPriceRowKey(['priceKey' => 'm_gbp']), 'round 27 M1: no plan, no key (never a plan-less key)');
$scpOld = siteCopyOverlayList([7 => ['planID' => 2, 'priceKey' => 'm_gbp', 'amount' => '4.99']], CUERCODE_SITE_COPY_KIND_PRICE, ['m_gbp' => ['amount' => '1.00']]);
assertEquals('4.99', $scpOld[7]['amount'], 'round 27 M1: a change kept under the old plan-less key is no longer applied to every plan');

// ==============================================================================
// ⚖️ The stricter limit (D-086)
// ==============================================================================
assertEquals(10, siteCopyStricterLimit('dynamic_codes', 25, 10), 'a lower number on the copy applies');
assertEquals(25, siteCopyStricterLimit('dynamic_codes', 25, 100), 'a higher number on the copy cannot raise live\'s');
assertEquals(25, siteCopyStricterLimit('dynamic_codes', -1, 25), 'live unlimited, copy 25: 25');
assertEquals(25, siteCopyStricterLimit('dynamic_codes', 25, -1), 'copy unlimited cannot lift live\'s 25');
assertEquals(-1, siteCopyStricterLimit('dynamic_codes', -1, -1), 'unlimited only when both are');
// 🗓️ #232: how long unsaved codes are kept is always live's; none on live is
//    none here (the site-wide time), never 0 days.
assertEquals(90, siteCopyStricterLimit('code_keep_longest_days', 90, 7), 'the keeping limit is live\'s, though the copy\'s is lower');
assertEquals(0, siteCopyStricterLimit('a_new_limit', 5, 0), 'a limit not listed counts as an allowance (lower is stricter)');

$scpPlan = ['planKey' => 'pro', 'planName' => 'Pro', 'features' => ['dynamic_qr' => true, 'webhooks' => true, 'csv_export' => false], 'limits' => ['dynamic_codes' => 25, 'api_keys' => 3, 'saved_codes' => -1]];
assertEquals($scpPlan + ['liveLimits' => $scpPlan['limits']], siteCopyStricterPlan($scpPlan, []), 'no changes: live\'s plan (live\'s numbers also kept as liveLimits)');
$scpKeep = static function (array $scpLiveLimits, string $scpCopyLimits) use ($scpPlan): array {
    return siteCopyStricterPlan(array_merge($scpPlan, ['limits' => $scpLiveLimits]), ['limitsJSON' => $scpCopyLimits])['limits'];
};
assertEquals(90, $scpKeep(['code_keep_longest_days' => 90], '{"api_keys": 1}')['code_keep_longest_days'], 'a copy that leaves the keeping limit out has live\'s');
assertFalse(array_key_exists('code_keep_longest_days', $scpKeep(['api_keys' => 3], '{"api_keys": 1, "code_keep_longest_days": 5}')), 'and one live does not have stays missing, so the site-wide time applies');
$scpStrict = siteCopyStricterPlan($scpPlan, [
    'planName'     => 'Pro test',
    'featuresJSON' => '{"dynamic_qr": false, "webhooks": true, "csv_export": true, "brand_new": true}',
    'limitsJSON'   => '{"dynamic_codes": 100, "api_keys": 1, "saved_codes": 50}',
]);
assertEquals('Pro test', $scpStrict['planName'], 'the copy\'s name is shown');
assertFalse($scpStrict['features']['dynamic_qr'], 'a feature off on the copy is off');
assertTrue($scpStrict['features']['webhooks'], 'on in both: on');
assertFalse($scpStrict['features']['csv_export'], 'on only on the copy: off (cannot exceed live)');
assertFalse($scpStrict['features']['brand_new'], 'a feature live does not have: off');
assertEquals(25, $scpStrict['limits']['dynamic_codes'], 'copy 100, live 25: 25');
assertEquals(1, $scpStrict['limits']['api_keys'], 'copy 1, live 3: 1');
assertEquals(50, $scpStrict['limits']['saved_codes'], 'live unlimited, copy 50: 50');
assertEquals(25, $scpStrict['liveLimits']['dynamic_codes'], 'live\'s own numbers are kept beside');
assertEquals(0, siteCopyStricterPlan($scpPlan, ['limitsJSON' => '{"dynamic_codes": 5}'])['limits']['api_keys'], 'a limit the copy\'s list leaves out counts as 0 there (as limitFor() treats a missing key)');
assertEquals(0, siteCopyStricterPlan($scpPlan, ['limitsJSON' => 'not json'])['limits']['dynamic_codes'], 'damaged copy limits: nothing allowed, never more');

// 🧱 Every plan limit in the seed data and the upgrades is classified, so a
//    new limit is decided on purpose (not just assumed to be an allowance).
$scpSql = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'seed_data.sql');
foreach (glob(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '*.php') as $scpFile) {
    $scpSql .= (string) file_get_contents($scpFile);
}
$scpLimitKeys = [];
if (preg_match_all('/\{(?:\s*\\\\?"[a-z_]+\\\\?"\s*:\s*-?[0-9]+\s*,?)+\s*\}/', $scpSql, $scpObjects) > 0) {
    foreach ($scpObjects[0] as $scpObject) {
        $scpDecoded = json_decode(str_replace('\\"', '"', $scpObject), true);
        if (is_array($scpDecoded)) {
            $scpLimitKeys = array_merge($scpLimitKeys, array_keys($scpDecoded));
        }
    }
}
$scpLimitKeys = array_unique($scpLimitKeys);
assertTrue(in_array('dynamic_codes', $scpLimitKeys, true) && in_array('saved_codes', $scpLimitKeys, true), 'the plan limits were found in the seed data (' . count($scpLimitKeys) . ')');
foreach ($scpLimitKeys as $scpLimitKey) {
    assertTrue(isset(siteCopyPlanLimitDirections()[$scpLimitKey]), 'the plan limit ' . $scpLimitKey . ' says which way is stricter');
}

// ==============================================================================
// 🚦 What a test copy may do
// ==============================================================================
assertEquals('', siteCopyPlansLiveOnlyRefusal('create a plan', 'live'), 'live creates plans as before');
foreach (['alpha', 'beta', 'rc'] as $scpCopy) {
    assertContains('only be done on the live site', siteCopyPlansLiveOnlyRefusal('create a plan', $scpCopy), $scpCopy . ': creating a plan is for live');
    assertContains('decision 0078', siteCopyMemberLimitRefusal($scpCopy), $scpCopy . ': one person\'s own limit is refused (no test accounts yet)');
}
assertEquals('', siteCopyMemberLimitRefusal('live'), 'live sets people\'s limits as before');
assertContains('cannot tell which copy it is', siteCopyMemberLimitRefusal('unknown'), 'an unknown copy saves nothing');
assertContains('cannot tell which copy it is', siteCopyPlansSaveRefusal('unknown'), 'an unknown copy saves no plans');
assertEquals('', siteCopyPlansSaveRefusal('live'), 'live saves plans as before');
assertEquals('sandbox', siteCopySettingForcedValue('paypal_mode'), 'payments on a test copy are always practice money');

// 🧾 The admin screens: the same refusal on every live-only plan action
$scpAdmin = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_plans.php');
foreach (['adminPlansCreate', 'adminPlansDelete', 'adminPlansNewVersion', 'adminPricesRetire', 'adminPricesDelete'] as $scpFunction) {
    $scpStart = strpos($scpAdmin, 'function ' . $scpFunction . '(');
    $scpBody  = substr($scpAdmin, (int) $scpStart, 600);
    assertContains('siteCopyPlansLiveOnlyRefusal(', $scpBody, $scpFunction . '() refuses on a test copy before anything else');
}
assertContains('$entityType, siteCopyAuditKey($entityKey)', $scpAdmin, 'the change log names the copy for every plan and price change');

// ==============================================================================
// 🔑 Round 27 L2: API key rate limits on rows every copy shares
// ==============================================================================
$scpAuth     = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php');
$scpKeys     = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_keys.php');
$scpFeatures = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_features.php');
assertContains('apiKeyRateLimitsNow((int) $row[\'userID\']', $scpAuth, 'plan 1.4: a key\'s limits are the account\'s limits now');
assertContains('return apiKeyCopyRateLimits($userID, $now[0], $now[1]);', $scpFeatures, 'round 27 L2: a key\'s limits are held to the test copy\'s stricter own when it is used');
assertContains("\$perMin = liveLimitFor('api_rate_limit_per_min', \$userId);", $scpKeys, 'round 27 L2: a new key is stored with live\'s numbers, on any copy');
$scpSync = substr($scpFeatures, (int) strpos($scpFeatures, 'function syncApiKeyLimitsForUser('), 1500);
assertContains('$planLimits = apiKeyPlanRateLimits($userID);', $scpSync, 'plan 1.4: a re-sync uses the same rule as a call');
$scpSync = substr($scpFeatures, (int) strpos($scpFeatures, 'function apiKeyPlanRateLimits('), 700);
assertContains("\$perMin = liveLimitFor('api_rate_limit_per_min', \$userID);", $scpSync, 'round 27 L2: a re-sync writes live\'s numbers, on any copy');
