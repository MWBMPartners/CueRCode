<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Each test copy's own plans and prices (#210 package B)
 * ==============================================================================
 *
 * Path: _functions/fn_site_copy_plans.php
 *
 * The live site and the test sites (alpha, beta, release-candidate "rc") are
 * separate copies of the program that share ONE database (decisions 0071,
 * 0072). Decision 0073 (Go2My.Link D-056, D-070, D-086): a test site keeps
 * its own plans, prices and limits, follows live for anything it has not
 * changed, and when something is created or counted the STRICTER of the test
 * site's limit and live's applies.
 *
 * 🗂️ HOW IT IS KEPT: a test copy never writes tblSubscriptionPlans or
 *    tblPlanPricePoints. What it changes is kept in tblSiteCopyValues
 *    (upgrade 0040, the same table as its settings), one row per plan
 *    (dataKind 'plan', rowKey = the plan key) and per price (dataKind
 *    'price', rowKey = the price key), holding ONLY the columns that differ
 *    from live, as a JSON object. They are laid over live's rows when read,
 *    so a test site follows live for every column it has not changed
 *    (Go2My.Link's tblTestCopyValues.changedColumns, its migration 053).
 *    "Use live values" removes the row.
 *
 * 🔒 THE LIVE COPY NEVER READS THESE ROWS. Every function here answers at
 *    once on live (and on a copy that cannot tell which copy it is, which
 *    saves nothing), so the live site behaves exactly as before.
 *
 * ⚖️ THE STRICTER LIMIT (D-086): what a member may do on a test site - make
 *    codes, use features - is decided from the plan with, for each feature,
 *    "on only if on in both", and for each limit the stricter number
 *    (siteCopyPlanLimitDirections() says, per limit, which way is stricter).
 *    What the pricing page and the plan screens SHOW is the test site's own.
 *
 * 🚫 WHAT A TEST SITE CANNOT DO HERE: create, copy (new version) or delete a
 *    plan, add, retire or delete a price, or set one person's own limit
 *    (decision 0078: only for test accounts, which do not exist yet). Each
 *    would add, remove or change a live row. Those are done on live.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 package B)
 * @see         _functions/fn_site_copy_values.php - the table, the copy, the settings
 * @see         _functions/fn_admin_plans.php - the plan screens read and write through here
 * @see         _functions/fn_features.php - planByKey() applies the stricter limit
 * @see         _functions/fn_pricing.php - the pricing page shows the test copy's values
 * @see         docs/decisions/0073-test-sites-keep-own-values-as-go2my-link-does.md
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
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

// 🏷️ The copy, the shared table and the save rules (pure on loading).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';

// ==============================================================================
// 📌 Constants
// ==============================================================================

/** @var string tblSiteCopyValues.dataKind of a test copy's plan changes (rowKey = planKey). */
if (!defined('CUERCODE_SITE_COPY_KIND_PLAN')) {
    define('CUERCODE_SITE_COPY_KIND_PLAN', 'plan');
}

/** @var string tblSiteCopyValues.dataKind of a test copy's price changes (rowKey = siteCopyPriceRowKey(): "<planID>:<priceKey>"). */
if (!defined('CUERCODE_SITE_COPY_KIND_PRICE')) {
    define('CUERCODE_SITE_COPY_KIND_PRICE', 'price');
}

// ==============================================================================
// 🧠 PURE: which columns, and laying the changes over live's row
// ==============================================================================

/**
 * 📋 The plan columns a test copy may have its own value for: what the plan
 *    form and "on sale" change, plus features and limits. Never the plan's
 *    identity (planID, planKey, planKind, basedOnPlanID) or dates kept by
 *    the database.
 *
 * @return array<int, string>
 */
function siteCopyPlanColumns(): array
{
    return [
        'planName', 'description', 'ctaMode', 'contactUrl', 'sortOrder',
        'availableFrom', 'availableUntil', 'maxSales', 'pricePromiseMode', 'pricePromiseMonths',
        'isActive', 'featuresJSON', 'limitsJSON',
    ];
}

/**
 * 📋 The price columns a test copy may have its own value for: the amount,
 *    the dates and "recommended" of a price live already has.
 *
 * @return array<int, string>
 */
function siteCopyPriceColumns(): array
{
    return ['amount', 'validFrom', 'validUntil', 'isDefault'];
}

/**
 * 🔑 Round 27 M1: the rowKey a test copy's change to one price is kept
 *    under: "<planID>:<priceKey>". A price key is unique only within its
 *    plan (Pro, Business and Enterprise each have a "monthly-gbp"), so the
 *    plan is part of the key: a change to one plan's price never reaches
 *    another plan's, and "Use live values" on one plan never removes
 *    another plan's change. '' when the row lacks either. PURE.
 *
 * @param array<string, mixed> $priceRow A tblPlanPricePoints row (planID, priceKey)
 * @return string
 */
function siteCopyPriceRowKey(array $priceRow): string
{
    if (!isset($priceRow['planID'], $priceRow['priceKey']) || (int) $priceRow['planID'] <= 0 || (string) $priceRow['priceKey'] === '') {
        return '';
    }

    return (int) $priceRow['planID'] . ':' . (string) $priceRow['priceKey'];
}

/**
 * 🔤 A column value as text for comparing (null stays null). PURE.
 *
 * @param mixed $value
 * @return string|null
 */
function siteCopyColumnText(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        if ($value) {
            return '1';
        }
        return '0';
    }
    if (is_scalar($value)) {
        return (string) $value;
    }

    return null;
}

/**
 * 🧠 Live's row with a test copy's changes laid over it. Only the allowed
 *    columns are taken from the changes; everything else is live's. PURE.
 *
 * @param array<string, mixed>      $liveRow The live row
 * @param array<string, mixed>|null $changes The copy's changed columns (null = none)
 * @param array<int, string>        $columns The allowed columns
 * @return array<string, mixed>
 */
function siteCopyOverlayRow(array $liveRow, ?array $changes, array $columns): array
{
    if ($changes === null) {
        return $liveRow;
    }

    foreach ($columns as $column) {
        if (array_key_exists($column, $changes) && array_key_exists($column, $liveRow)) {
            $liveRow[$column] = $changes[$column];
        }
    }

    return $liveRow;
}

/**
 * 🧠 The changes to keep after saving $wanted on a test copy: the earlier
 *    changes, updated by $wanted, without any column now EQUAL to live's
 *    (so it follows live again). Only the allowed columns. PURE.
 *
 * @param array<string, mixed> $liveRow  The live row
 * @param array<string, mixed> $existing The copy's changes so far
 * @param array<string, mixed> $wanted   column => the value the copy wants
 * @param array<int, string>   $columns  The allowed columns
 * @return array<string, mixed>
 */
function siteCopyOverlayMerge(array $liveRow, array $existing, array $wanted, array $columns): array
{
    $changes = [];
    foreach ($columns as $column) {
        if (array_key_exists($column, $wanted)) {
            $value = $wanted[$column];
        } elseif (array_key_exists($column, $existing)) {
            $value = $existing[$column];
        } else {
            continue;
        }
        $liveValue = null;
        if (array_key_exists($column, $liveRow)) {
            $liveValue = $liveRow[$column];
        }
        if (siteCopyColumnText($value) !== siteCopyColumnText($liveValue)) {
            $changes[$column] = siteCopyColumnText($value);
        }
    }

    return $changes;
}

// ==============================================================================
// ⚖️ PURE: the stricter of the test copy's plan and live's (D-086)
// ==============================================================================

/**
 * ⚖️ For each plan limit, which way is stricter. 'lower' = a lower number
 *    allows less (every limit today: how many codes, keys, rows, days or
 *    calls); -1 means "no limit", the least strict of all. A limit that is
 *    not listed is treated as 'lower' (an allowance), and
 *    tests/test_site_copy_plans.php fails when a limit in the seed data or
 *    the upgrades is missing here, so a new one is decided on purpose.
 *
 *    'live' = the number is always live's, and when live's plan has none there
 *    is none: a plan with no keeping limit follows the site (#232), and a
 *    smaller number would delete people's codes sooner. How long codes are
 *    kept can only be changed on the live site (decision 0083).
 *
 * @return array<string, string> limit key => 'lower', 'higher' or 'live'
 */
function siteCopyPlanLimitDirections(): array
{
    return [
        'saved_codes'            => 'lower',
        'bulk_batch_size'        => 'lower',
        'dynamic_codes'          => 'lower',
        'api_keys'               => 'lower',
        'analytics_days'         => 'lower',
        'api_rate_limit_per_min' => 'lower',
        'api_rate_limit_per_day' => 'lower',
        'code_keep_longest_days' => 'live',
    ];
}

/**
 * ⚖️ The stricter of two numbers for one limit (-1 = no limit). PURE.
 *
 * @param string $limitKey
 * @param int    $live
 * @param int    $copy
 * @return int
 */
function siteCopyStricterLimit(string $limitKey, int $live, int $copy): int
{
    $direction = 'lower';
    $directions = siteCopyPlanLimitDirections();
    if (isset($directions[$limitKey])) {
        $direction = $directions[$limitKey];
    }

    if ($direction === 'live') {
        return $live;
    }

    // ♾️ "No limit" is never stricter than a number.
    if ($live === -1) {
        return $copy;
    }
    if ($copy === -1) {
        return $live;
    }

    if ($direction === 'higher') {
        return max($live, $copy);
    }

    return min($live, $copy);
}

/**
 * ⚖️ A plan as planByKey() shapes it, made the stricter of live's and the
 *    test copy's for what a member may do: a feature is on only when it is
 *    on in both; each limit is siteCopyStricterLimit(); a limit or feature
 *    missing from one side counts as 0 / off there (as limitFor() and
 *    featureEnabled() already treat a missing key), except a limit that is
 *    always live's: that one stays exactly as live has it. The name shown is
 *    the test copy's. PURE.
 *
 * @param array<string, mixed> $livePlan From planByKey() (features, limits decoded)
 * @param array<string, mixed> $changes  The test copy's changed plan columns
 * @return array<string, mixed>
 */
function siteCopyStricterPlan(array $livePlan, array $changes): array
{
    $plan = $livePlan;
    $plan['liveLimits'] = $livePlan['limits'];

    if (isset($changes['planName']) && is_string($changes['planName']) && $changes['planName'] !== '') {
        $plan['planName'] = $changes['planName'];
    }

    if (array_key_exists('featuresJSON', $changes)) {
        $copyFeatures = json_decode((string) $changes['featuresJSON'], true);
        if (!is_array($copyFeatures)) {
            $copyFeatures = [];
        }
        $features = [];
        foreach (array_unique(array_merge(array_keys($livePlan['features']), array_keys($copyFeatures))) as $feature) {
            $features[$feature] = !empty($livePlan['features'][$feature]) && !empty($copyFeatures[$feature]);
        }
        $plan['features'] = $features;
    }

    if (array_key_exists('limitsJSON', $changes)) {
        $copyLimits = json_decode((string) $changes['limitsJSON'], true);
        if (!is_array($copyLimits)) {
            $copyLimits = [];
        }
        $limits     = [];
        $directions = siteCopyPlanLimitDirections();
        foreach (array_unique(array_merge(array_keys($livePlan['limits']), array_keys($copyLimits))) as $limit) {
            if (isset($directions[$limit]) && $directions[$limit] === 'live') {
                if (array_key_exists($limit, $livePlan['limits'])) {
                    $limits[$limit] = $livePlan['limits'][$limit];
                }
                continue;
            }
            $liveNumber = 0;
            if (isset($livePlan['limits'][$limit])) {
                $liveNumber = (int) $livePlan['limits'][$limit];
            }
            $copyNumber = 0;
            if (isset($copyLimits[$limit])) {
                $copyNumber = (int) $copyLimits[$limit];
            }
            $limits[$limit] = siteCopyStricterLimit((string) $limit, $liveNumber, $copyNumber);
        }
        $plan['limits'] = $limits;
    }

    return $plan;
}

// ==============================================================================
// 🗄️ DATABASE: a test copy's plan and price changes
// ==============================================================================

/**
 * 📥 A test copy's changes of one kind, fresh, as rowKey => changed columns.
 *
 * @param string             $copy      A test copy
 * @param string             $kind      CUERCODE_SITE_COPY_KIND_PLAN or _PRICE
 * @param array<int, string> $keys      Only these keys ([] = all)
 * @param bool               $forUpdate Lock the rows (inside a save's transaction)
 * @return array{state: string, rows: array<string, array<string, mixed>>} state: 'ready', 'missing' or 'unreadable'
 */
function siteCopyKindReadFresh(string $copy, string $kind, array $keys = [], bool $forUpdate = false): array
{
    $read = siteCopyValuesReadRows($copy, $keys, $forUpdate, $kind);
    $rows = [];
    foreach ($read['rows'] as $rowKey => $row) {
        $changes = json_decode((string) $row['valueText'], true);
        if (is_array($changes)) {
            $rows[(string) $rowKey] = $changes;
        }
    }

    return ['state' => $read['state'], 'rows' => $rows];
}

/**
 * 📥 This copy's changes of one kind, read once per request ($forget reads
 *    again next time). Live and unknown copies never read anything.
 *
 * @param string $kind   CUERCODE_SITE_COPY_KIND_PLAN or _PRICE
 * @param bool   $forget True to drop what was read (after a save)
 * @return array{state: string, rows: array<string, array<string, mixed>>} state: 'not_test', 'ready', 'missing' or 'unreadable'
 */
function siteCopyKindRows(string $kind, bool $forget = false): array
{
    static $loaded = [];

    if ($forget) {
        $loaded = [];
        return ['state' => 'not_test', 'rows' => []];
    }

    $copy = siteCopyValuesCopy();
    if (!siteCopyIsTest($copy)) {
        return ['state' => 'not_test', 'rows' => []];
    }

    if (!isset($loaded[$copy . '|' . $kind])) {
        $loaded[$copy . '|' . $kind] = siteCopyKindReadFresh($copy, $kind);
    }

    return $loaded[$copy . '|' . $kind];
}

/**
 * 💾 Keep a test copy's changes for one plan or price ([] = none: the row is
 *    removed, so it follows live again). Uses the request's connection, so
 *    inside an admin save's transaction it is part of that transaction.
 *    THROWS when it cannot be written (so the save is undone).
 *
 * @param string               $kind    CUERCODE_SITE_COPY_KIND_PLAN or _PRICE
 * @param string               $rowKey  The plan key or price key
 * @param array<string, mixed> $changes From siteCopyOverlayMerge()
 * @return void
 * @throws \RuntimeException When this is not a test copy, or the write fails
 */
function siteCopyKindSave(string $kind, string $rowKey, array $changes): void
{
    $copy = siteCopyValuesCopy();
    if (!siteCopyIsTest($copy) || $rowKey === '' || !function_exists('dbQuery')) {
        throw new \RuntimeException('Only a test copy keeps its own plans and prices.');
    }

    try {
        if ($changes === []) {
            $stmt = dbQuery(
                'DELETE FROM `tblSiteCopyValues` WHERE `siteCopy` = ? AND `dataKind` = ? AND `rowKey` = ?',
                'sss',
                [$copy, $kind, $rowKey]
            );
        } else {
            $json = (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $stmt = dbQuery(
                'INSERT INTO `tblSiteCopyValues` (`siteCopy`, `dataKind`, `rowKey`, `valueText`, `valueType`, `isEncrypted`) VALUES (?, ?, ?, ?, ?, 0) '
                . 'ON DUPLICATE KEY UPDATE `valueText` = ?, `valueType` = ?, `isEncrypted` = 0',
                'sssssss',
                [$copy, $kind, $rowKey, $json, 'json', $json, 'json']
            );
        }
        $stmt->close();
    } finally {
        siteCopyKindRows($kind, true);
    }
}

/**
 * 🧠 Lay this copy's changes over a list of live rows (plans keyed by
 *    planKey, prices by siteCopyPriceRowKey()). On live and unknown copies the list comes
 *    back unchanged without reading anything.
 *
 * @param array<int|string, array<string, mixed>> $rows      Live rows (keys kept)
 * @param string                                   $kind      CUERCODE_SITE_COPY_KIND_PLAN or _PRICE
 * @param array<string, array<string, mixed>>|null $changes   The changes to use (null = read this copy's)
 * @return array<int|string, array<string, mixed>>
 */
function siteCopyOverlayList(array $rows, string $kind, ?array $changes = null): array
{
    if ($changes === null) {
        if (!siteCopyIsTest(siteCopyValuesCopy())) {
            return $rows;
        }
        $changes = siteCopyKindRows($kind)['rows'];
    }

    $columns = siteCopyPlanColumns();
    if ($kind === CUERCODE_SITE_COPY_KIND_PRICE) {
        $columns = siteCopyPriceColumns();
    }

    foreach ($rows as $index => $row) {
        // 🔑 Round 27 M1: a price is found by its plan AND its key.
        $rowKey = '';
        if ($kind === CUERCODE_SITE_COPY_KIND_PRICE) {
            $rowKey = siteCopyPriceRowKey($row);
        } elseif (isset($row['planKey'])) {
            $rowKey = (string) $row['planKey'];
        }
        if ($rowKey !== '' && isset($changes[$rowKey])) {
            $rows[$index] = siteCopyOverlayRow($row, $changes[$rowKey], $columns);
        }
    }

    return $rows;
}

// ==============================================================================
// 🚦 What a test copy may save
// ==============================================================================

/**
 * 🚦 May this copy save plans and prices? '' = yes (live; a test copy, into
 *    its own rows), otherwise the plain reason: an unknown copy saves
 *    nothing; a test copy saves nothing while its own rows cannot be read
 *    (upgrade 0040 not applied).
 *
 * @param string|null $copy null = this copy
 * @return string
 */
function siteCopyPlansSaveRefusal(?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (!siteCopyIsKnown($copy)) {
        return siteCopySaveRefusal($copy);
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    $state = siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN)['state'];
    if ($state === 'missing' || $state === 'unreadable') {
        return 'Nothing was saved: this ' . siteCopyLabel($copy) . ' test site cannot read its own plans and prices just now '
            . '(is database upgrade 0040 applied?). It shows the live site\'s plans until this is fixed.';
    }

    return '';
}

/**
 * 🚫 A plan action a test copy cannot do, because it would add, remove or
 *    copy a LIVE row: '' on live (and on an unknown copy, which refuses
 *    every save anyway), otherwise the plain reason.
 *
 * @param string      $what What was asked, in plain words ("create a plan")
 * @param string|null $copy null = this copy
 * @return string
 */
function siteCopyPlansLiveOnlyRefusal(string $what, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database: to ' . $what . ' would change the live site\'s plan list, '
        . 'so it can only be done on the live site (decision 0073). Here you can change an existing plan\'s details, whether it is on sale, '
        . 'and the amounts and dates of its existing prices; "Use live values" puts them back. Nothing was changed.';
}

/**
 * 👥 May this copy set one person's own limit? '' = yes (live only).
 *    Decision 0078: on a test site only for test accounts, which do not
 *    exist yet, so a test site refuses; an unknown copy saves nothing.
 *
 * @param string|null $copy null = this copy
 * @return string
 */
function siteCopyMemberLimitRefusal(?string $copy = null, ?int $targetUserID = null): string
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    if (!siteCopyIsKnown($copy)) {
        return siteCopySaveRefusal($copy);
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    // 🧪 #210 P8 (decision 0078): a test account's own limit may be changed here.
    if ($targetUserID !== null && siteCopyMemberActionRefusal($copy, $targetUserID) === '') {
        return '';
    }

    return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database, so every account here is real. '
        . 'One person\'s own limit can be changed on a test site only for accounts marked as test accounts (on the live site, under Testers and test accounts), '
        . 'and this one is not: do this on the live site (decision 0078). '
        . 'Nothing was changed. The numbers shown here are the ones that apply on this test site: the stricter of its plan and live\'s.';
}
