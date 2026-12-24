<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - The limits a Global Admin can set, and unreadable plans (#236)
 * ==============================================================================
 *
 * Path: tests/test_person_limits_list.php
 *
 * The parts with no database: the list and names of the limits, and the note
 * that a plan could not be read (so a key keeps its stored limits). The same
 * over real HTTP: tests/integration/api_limits_real_mysql.php. Named so that it
 * runs after test_api_keys.php, which needs fn_features.php NOT loaded.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 */

requireFn('fn_features.php');
requireFn('fn_admin_limits.php');

// 📋 The list comes from the plans: known names first, others by name.
$llKeys = adminLimitsKeysFrom(['{"zebra_seats": 1, "dynamic_codes": 3}', '{"api_keys": 1, "aardvarks2": 5, "Bad Name": 1}', 'null', null, 'broken']);
assertEquals(['api_keys', 'dynamic_codes', 'aardvarks2', 'zebra_seats'], $llKeys, 'every limit any plan has, once, in a steady order; a name that could not be saved is left out');
assertEquals([], adminLimitsKeysFrom([]), 'no plans: no limits');

// 🏷️ Names.
assertEquals('Saved codes', adminLimitsDescribe('saved_codes')['name'], 'a known limit has a plain name');
assertEquals('Team seats', adminLimitsDescribe('team_seats')['name'], 'a new limit gets a name from its key');

// 🌱 Every limit the starting plans have has a plain name of its own.
$llSeed = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'seed_data.sql');
preg_match_all('/^ \'(\{"saved_codes".*\})\',?$/m', $llSeed, $llFound);
assertEquals(4, count($llFound[1]), 'the four starting plans were found');
assertEquals([], array_values(array_diff(adminLimitsKeysFrom($llFound[1]), array_keys(adminLimitsNames()))), 'every starting limit has a plain name');

// ✅ What may be typed.
assertTrue(adminUserLimitOverrideCheck('level2_items', '5', 'Pilot')['ok'], 'a limit name may hold digits');
assertFalse(adminUserLimitOverrideCheck('dynamic_codes', '0', 'Pilot')['ok'], '0 cannot be set: it marks a removed number');
assertEquals(0, CUERCODE_ADMIN_LIMIT_REMOVED, 'a removed number is kept as 0');
assertEquals(30, resolveLimitWithOverride(30, CUERCODE_ADMIN_LIMIT_REMOVED), '...which leaves the plan\'s number in an older program too');

// 🧾 Not readable: a key keeps its stored numbers.
assertEquals([77, 7700], apiKeyRateLimitsNow(1, 77, 7700), 'without a database a key keeps the limits stored on it');
featuresCacheStore('clear', 'read_failed');
assertFalse(featuresReadFailed(), 'nothing failed yet');
featuresReadFailureNote();
assertTrue(featuresReadFailed(), 'a failed read is remembered for the request');
featuresCacheStore('clear', 'read_failed');
