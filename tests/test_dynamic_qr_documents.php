<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Dynamic QR wording follows the switch (WP4i, #171)
 * ==============================================================================
 *
 * Path: tests/test_dynamic_qr_documents.php
 *
 * Decisions 0022 and 0028: dynamic QR codes are shown as available only while
 * they are switched on (dynamic_qr_enabled); otherwise "coming soon". Covers,
 * without a database:
 *   1. The pricing allow-list: "coming soon" while the switch cannot be read
 *      (as in this harness), and it follows the SAME master switch the flows use.
 *   2. Every page that describes dynamic codes reads the switch and shows a
 *      "coming soon" note only while it is off: terms, privacy, the developer
 *      recipe, the developer index, the integrations page.
 *   3. The in-app help on My dynamic codes, the terms and privacy sections and
 *      their contents links point at anchors that exist.
 *   4. openapi.json's overview and docs/INSTALL.md (which must name EVERY
 *      database upgrade file - it had fallen three behind).
 * The pages rendered for real, with the switch off and on, are section Q of
 * tests/integration/dynamic_qr_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (WP4i, #171)
 */

requireFn('fn_pricing.php');

$ddRead = static function (string $ddPath): string {
    return (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $ddPath));
};
$ddRepo = dirname(__DIR__) . DIRECTORY_SEPARATOR;

// ==============================================================================
// 1. Pricing
// ==============================================================================
$ddKeys = pricingAllowedDisplayKeys();
assertEquals('coming_soon', $ddKeys['dynamic_qr']['status'], 'pricing: dynamic QR is "coming soon" while the switch cannot be read (no settings here)');
assertEquals('coming_soon', $ddKeys['dynamic_codes']['status'], 'pricing: so is its limit');
assertFalse(pricingDynamicQrSwitchedOn(), 'pricing: the switch reads as off when it cannot be read');
$ddPricing = $ddRead('_functions/fn_pricing.php');
$ddHelper  = substr($ddPricing, (int) strpos($ddPricing, 'function pricingDynamicQrSwitchedOn('));
assertContains('return dynamicQrMasterSwitchOn();', substr($ddHelper, 0, 600), 'pricing: it follows the same master switch as the create and change flows');
assertContains("if (pricingDynamicQrSwitchedOn()) {\n        \$displayKeys['dynamic_qr']['status']    = 'available';\n        \$displayKeys['dynamic_codes']['status'] = 'available';", $ddPricing, 'pricing: only the two dynamic keys change, and only while switched on');
assertFalse(str_contains(substr($ddPricing, (int) strpos($ddPricing, 'function pricingAllowedDisplayKeys(')), "static \$displayKeys"), 'pricing: the switched status is never cached in a static (switching shows at once)');

// ==============================================================================
// 2. Each page reads the switch and says "coming soon" only while off
// ==============================================================================
$ddPages = [
    'public_html/terms.php'                      => ['$termsDynamicOn     = dynamicQrMasterSwitchOn();', '<?php if (!$termsDynamicOn) { ?>'],
    'public_html/privacy.php'                    => ['$privacyDynamicOn = dynamicQrMasterSwitchOn();', '<?php if (!$privacyDynamicOn) { ?>'],
    'public_html/developers/recipes/index.php'   => ['$developersDynamicOn = dynamicQrMasterSwitchOn();', '<?php if (!$developersDynamicOn) { ?>'],
    'public_html/developers/index.php'           => ['$developersDynamicOn = dynamicQrMasterSwitchOn();', '<?php if ($developersDynamicOn) { ?>'],
    'public_html/developers/partners/index.php'  => ['$developersDynamicOn = dynamicQrMasterSwitchOn();', '<?php if ($developersDynamicOn) { ?>'],
];
foreach ($ddPages as $ddPath => $ddNeedles) {
    $ddText = $ddRead($ddPath);
    assertContains($ddNeedles[0], $ddText, $ddPath . ': reads the dynamic-codes switch');
    assertContains($ddNeedles[1], $ddText, $ddPath . ': its dynamic wording depends on it');
}
$ddIndex = $ddRead('public_html/developers/index.php');
assertFalse(str_contains($ddIndex, 'and a "coming soon" dynamic QR recipe.</div>'), 'developer index: "coming soon" is never shown unconditionally');
$ddRecipe = $ddRead('public_html/developers/recipes/index.php');
assertContains('"type": "dynamic_url"', $ddRecipe, 'recipe: shows how to make a dynamic code (while switched on)');
assertContains('-d \'{"active": false}\'', $ddRecipe, 'recipe: ...and how to switch one off');
assertContains('needs the <code>dynamic</code> scope', $ddRecipe, 'recipe: says the API key needs the separate "dynamic" scope (decision 0047)');

// ==============================================================================
// 3. Help, sections and their links
// ==============================================================================
$ddMember = $ddRead('public_html/account/dynamic-codes/index.php');
assertContains('<details class="card shadow-sm mb-4" id="dynamic-help">', $ddMember, 'in-app help: a native <details> box on My dynamic codes (works without JavaScript)');
assertContains('<summary', $ddMember, 'in-app help: with a summary line to open it');
$ddTerms   = $ddRead('public_html/terms.php');
$ddPrivacy = $ddRead('public_html/privacy.php');
foreach (['#dynamic-codes' => $ddTerms, '#reporting' => $ddTerms] as $ddAnchor => $ddText) {
    assertContains('id="' . substr($ddAnchor, 1) . '"', $ddText, 'terms: the anchor exists: ' . $ddAnchor);
}
foreach (['#dynamic-scans', '#dynamic-codes-deleted', '#link-safety', '#abuse-reports'] as $ddAnchor) {
    assertContains('id="' . substr($ddAnchor, 1) . '"', $ddPrivacy, 'privacy: the anchor exists: ' . $ddAnchor);
    assertContains('href="' . $ddAnchor . '"', $ddPrivacy, 'privacy: the contents or a section links to it: ' . $ddAnchor);
}
assertContains('href="#dynamic-codes"', $ddTerms, 'terms: the contents links to section 4.2');
foreach (['/terms#dynamic-codes', '/privacy#dynamic-scans'] as $ddLink) {
    assertContains('href="' . $ddLink . '"', $ddMember, 'in-app help: links to ' . $ddLink);
}
assertContains('href="/privacy#dynamic-codes-deleted"', $ddRead('public_html/account/index.php'), 'the deletion choice links to privacy section 7.2');
foreach ([$ddTerms, $ddPrivacy] as $ddLegal) {
    assertFalse(str_contains($ddLegal, 'Cloudflare'), 'legal pages: Cloudflare is not named (an open owner question)');
}
assertContains('Factual wording only; the legal review (#38) checks it', $ddPrivacy, 'privacy: the new wording is flagged for the legal review (#38)');
assertContains('the legal review (#38) adds the rest.', substr($ddTerms, (int) strpos($ddTerms, '4.2 How dynamic QR codes work')), 'terms: section 4.2 is flagged for the legal review (#38)');

// ==============================================================================
// 4. openapi.json and docs/INSTALL.md
// ==============================================================================
$ddSpec = json_decode($ddRead('public_html/api/v1/openapi.json'), true);
assertContains('## Dynamic QR Codes', (string) $ddSpec['info']['description'], 'openapi.json: the overview has a dynamic-codes section');
assertContains('503 DYNAMIC_QR_UNAVAILABLE', (string) $ddSpec['info']['description'], 'openapi.json: ...saying what answers while they are switched off');

$ddInstall = (string) file_get_contents($ddRepo . 'docs' . DIRECTORY_SEPARATOR . 'INSTALL.md');
foreach ((array) glob(CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '[0-9][0-9][0-9][0-9]_*.php') as $ddMigration) {
    $ddNumber = substr(basename((string) $ddMigration), 0, 4);
    assertContains('`' . $ddNumber, $ddInstall, 'docs/INSTALL.md names every database upgrade: ' . basename((string) $ddMigration));
}
assertContains('### 7c. Switching dynamic codes on, in order', $ddInstall, 'docs/INSTALL.md: how to switch dynamic codes on, in order');
assertFalse(str_contains($ddInstall, 'The member screens (#167) are not built yet.'), 'docs/INSTALL.md: no longer says the member screens are not built');
$ddReadme = (string) file_get_contents($ddRepo . 'README.md');
assertFalse(str_contains($ddReadme, 'The member screens are next (#167).'), 'README: no longer says the member screens are next');
