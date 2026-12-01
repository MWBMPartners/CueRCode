<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - API pages: dark mode, layout and keyboard use (M8, M10, #219)
 * ==============================================================================
 *
 * Path: tests/test_api_pages_layout.php
 *
 * WHAT THIS PROVES (plain English, from the source; the real-browser run is
 * recorded on #219):
 *   - M8: the interactive explorer keeps a light panel in both colour modes
 *     and its servers drop-down is named;
 *   - M10: each endpoint on the reference page opens and closes without
 *     JavaScript, fields are full-width blocks, and examples keep their line
 *     breaks and can be scrolled with the keyboard.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */

requireFn('fn_openapi_render.php');

$apDs     = DIRECTORY_SEPARATOR;
$apPublic = CUERCODE_SITE_ROOT . 'public_html' . $apDs;
$apDocs   = (string) file_get_contents($apPublic . 'api' . $apDs . 'docs' . $apDs . 'index.php');
$apRef    = (string) file_get_contents($apPublic . 'developers' . $apDs . 'reference' . $apDs . 'index.php');

assertContains('<div id="swagger-ui" data-bs-theme="light"></div>', $apDocs, 'M8: the explorer is a light panel in both modes');
assertMatches('/#swagger-ui \\{\\s*background-color: #ffffff;/', $apDocs, 'M8: ...with its own white background');
assertContains("setAttribute('aria-label', 'API server address')", $apDocs, 'M8: the servers drop-down has a name');

assertContains('<details class="card mb-3 oapi-operation"', $apRef, 'M10: each endpoint is a block that opens and closes');
assertContains('<summary class="card-header">', $apRef, 'M10: ...with its method, address and summary showing');
assertFalse(str_contains($apRef, 'data-bs-toggle="collapse"'), 'M10: nothing on the page needs JavaScript to open');

$apHtml = oapiRenderSchemaProperties(['type' => 'object', 'properties' => ['outer' => ['type' => 'object', 'properties' => ['inner' => ['type' => 'string']]]]], []);
assertFalse(str_contains($apHtml, 'col-sm'), 'M10: nested fields are not squeezed into columns');
assertContains('oapi-nested', $apHtml, 'M10: ...they are indented blocks');
$apExample = oapiRenderExampleValue(['a' => 1]);
assertContains('tabindex="0"', $apExample, '#219: an example box can be reached with the keyboard');
assertFalse(str_contains($apExample, 'text-wrap'), '#219: ...and keeps its line breaks');

// 🧹 Free this file's variables (later tests measure the memory left).
unset($apDocs, $apDs, $apExample, $apHtml, $apPublic, $apRef);
