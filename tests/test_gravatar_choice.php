<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Gravatar is off unless a member chooses it (decision 0100, #219)
 * ==============================================================================
 *
 * Path: tests/test_gravatar_choice.php
 *
 * WHAT THIS PROVES (plain English):
 *   - without the member's choice, no Gravatar address is ever made: they see
 *     their uploaded picture or an initial drawn by the site;
 *   - only one place in the whole site can make a Gravatar address;
 *   - before database upgrade 0060, and when the question cannot be asked,
 *     everyone counts as off, and switching it on is refused;
 *   - upgrade 0060 passes the rules and only adds (a test site may apply it);
 *   - the choice is in the data download, the API description and the
 *     privacy page, and the page's security policy is unchanged.
 * The real-browser run (no request to Gravatar while off) is recorded on #219.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 * @see         docs/decisions/0100-gravatar-is-off-unless-a-member-chooses-it.md
 */

requireFn('fn_auth.php');
requireFn('fn_migrations.php');
requireFn('fn_api_account.php');

$gcDs = DIRECTORY_SEPARATOR;

// 🔠 Off (the default): an initial, nothing outside the site.
$gcOff = resolveAvatarUrl(null, 'user@example.com', 40);
assertTrue(str_starts_with($gcOff, 'data:image/svg+xml;base64,'), '0100: by default the picture is drawn by the site');
assertFalse(str_contains($gcOff, 'gravatar'), '0100: ...and no Gravatar address is made');
assertContains('>U</text>', (string) base64_decode(substr($gcOff, 26)), '0100: it holds the initial of the email address');
assertContains('>É</text>', (string) base64_decode(substr(resolveAvatarUrl(null, 'user@example.com', 40, false, '  (élodie)'), 26)), '0100: the display name\'s first letter is used when there is one');
assertContains('>U</text>', (string) base64_decode(substr(avatarInitialUrl('<>&"', 'user@example.com'), 26)), '0100: a name with no letters falls back to the email');
assertEquals('', avatarInitialUrl('', ''), '0100: nothing to take a letter from');
assertEquals('/account/avatar/', resolveAvatarUrl('avatars/1.png', 'user@example.com', 40, true), '0100: an uploaded picture still comes first');
assertContains('https://www.gravatar.com/avatar/', resolveAvatarUrl(null, 'user@example.com', 40, true), '0100: chosen, Gravatar is used');

// 🔎 One place only can make a Gravatar address, and it is behind the choice.
$gcMakers = [];
$gcWalker = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CUERCODE_SITE_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($gcWalker as $gcFile) {
    $gcName = (string) $gcFile;
    if (preg_match('/\\.(php|js|css|html)$/', $gcName) !== 1 || str_contains($gcName, $gcDs . '_libraries' . $gcDs) || str_contains($gcName, $gcDs . 'vendor' . $gcDs)) {
        continue;
    }
    $gcCode = (string) file_get_contents($gcName);
    if (str_ends_with($gcName, '.php')) {
        $gcPlain = '';
        foreach (token_get_all($gcCode) as $gcToken) {
            if (!is_array($gcToken)) {
                $gcPlain .= $gcToken;
            } elseif ($gcToken[0] !== T_COMMENT && $gcToken[0] !== T_DOC_COMMENT) {
                $gcPlain .= $gcToken[1];
            }
        }
        $gcCode = $gcPlain;
    }
    if (str_contains($gcCode, 'gravatar.com/avatar')) {
        $gcMakers[] = basename($gcName);
    }
}
assertEquals(['fn_auth.php'], $gcMakers, '0100: only resolveAvatarUrl() holds a Gravatar picture address');
$gcHeader  = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . $gcDs . 'header.php');
$gcAccount = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $gcDs . 'account' . $gcDs . 'index.php');
assertContains('userGravatarChosen((int) $headerCurrentUser[\'userID\'])', $gcHeader, '0100: the top bar asks for the member\'s own choice');
assertContains('128, $gravatarChosen,', $gcAccount, '0100: so does the account page');
assertContains('name="use_gravatar"', $gcAccount, '0100: the account page has the switch');

// 🧱 No database to ask: off, and switching on is refused.
if (!userGravatarReady(true)) {
    assertFalse(userGravatarChosen(1), '0100: when the upgrade cannot be seen, the member counts as off');
    assertTrue(setUserGravatarChoice(1, false), '0100: ...switching off is already true');
    assertFalse(setUserGravatarChoice(1, true), '0100: ...and switching on is refused');
}

// 🧱 The upgrade.
$gcUpgrade = include CUERCODE_SITE_ROOT . '_includes' . $gcDs . 'sql' . $gcDs . 'migrations' . $gcDs . '0060_gravatar_choice.php';
assertEquals([], migrationValidateDefinition($gcUpgrade, '0060_gravatar_choice'), '0100: upgrade 0060 passes every rule');
assertEquals([], migrationAddOnlyProblems($gcUpgrade), '0100: it only adds, so a test site may apply it');
assertContains('NOT NULL DEFAULT 0', $gcUpgrade['steps'][0]['sql'], '0100: everyone starts with it off');

// 📄 Said where it should be.
$gcExport  = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
$gcPrivacy = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $gcDs . 'privacy.php');
$gcSpec    = json_decode((string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $gcDs . 'api' . $gcDs . 'v1' . $gcDs . 'openapi.json'), true);
assertContains('\'use_gravatar\'      => $usesGravatar,', $gcExport, '0100: the data download includes the choice');
assertTrue(isset($gcSpec['components']['schemas']['AccountProfileUpdateRequest']['properties']['use_gravatar']), '0100: the API description has the setting');
assertContains('id="gravatar"', $gcPrivacy, '0100: the privacy page has a Gravatar section');
assertContains('MD5', $gcPrivacy, '0100: ...saying what is sent');
assertContains("img-src 'self' data: https:;", (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $gcDs . '.htaccess'), '0100: the picture policy is unchanged');

// 🧹 Free this file's variables (later tests measure the memory left).
unset($gcAccount, $gcCode, $gcDs, $gcExport, $gcFile, $gcHeader, $gcMakers, $gcName, $gcOff, $gcPlain, $gcPrivacy, $gcSpec, $gcToken, $gcUpgrade, $gcWalker);
