<?php
/**
 * ==============================================================================
 * 📖 CueRCode - Developer Portal: Live Endpoint Reference
 * ==============================================================================
 *
 * Path: public_html/developers/reference/index.php
 *
 * 🎯 ANTI-DRIFT PAGE: renders EVERY path in `api/v1/openapi.json` - method,
 * summary, description, authentication, parameters, request body schema
 * (including the full Customization schema with the accessibility params
 * `preset`/`scan_distance_cm`/`pdf_layout`), responses, error codes, and
 * per-endpoint rate-limit note - by loading and parsing the spec AT REQUEST
 * TIME. Nothing on this page is a hand-copied duplicate of the spec; if the
 * API surface changes, updating openapi.json is the only change needed and
 * this page follows automatically (DEV_NOTES.md §Architecture rule 7:
 * "openapi.json is the source of truth for the API surface").
 *
 * All rendering logic lives in `_functions/fn_openapi_render.php` (pure,
 * DB-independent helpers, unit-tested in `tests/test_openapi_render.php`) so
 * this file stays a thin view: load the spec, loop over it, call the render
 * helpers, echo their (already HTML-escaped) output.
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (E6 developer portal cycle, #50)
 * @see         web/CueRCode.net/_functions/fn_openapi_render.php - the render helpers used below
 * @see         public_html/api/v1/openapi.json - the spec this page renders
 * @see         tests/test_openapi_render.php - unit tests for the render helpers
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// ==============================================================================
// 📦 Load the OpenAPI render helpers
// ==============================================================================
// Not loaded by bootstrap.php since it is developer-portal specific.
// @see _functions/fn_openapi_render.php
// ==============================================================================
$openApiRenderFile = CUERCODE_FUNCTIONS_DIR . 'fn_openapi_render.php';
if (file_exists($openApiRenderFile)) {
    require_once $openApiRenderFile;
} else {
    error_log('CueRCode WARNING: fn_openapi_render.php not found at ' . $openApiRenderFile);
}

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
if (function_exists('getConfig')) {
    $result = getConfig('site_name', 'CueRCode');
    if (isset($result)) {
        $siteName = $result;
    } else {
        $siteName = 'CueRCode';
    }
} else {
    $siteName = 'CueRCode';
}

$pageTitle       = 'Endpoint Reference';
$pageDescription = 'Every ' . $siteName . ' API path, method, parameter, request/response schema, and '
    . 'error code - rendered live from openapi.json.';
$bodyClass       = 'page-developers page-developers-reference';
$pageCSS         = [];
// 📂 Opens the endpoint a contents link points at (M10, #219).
$pageJS          = ['/assets/js/cuercode-reference.js'];

$developersActive = 'reference';

// ==============================================================================
// 📂 Load + decode the OpenAPI specification (THE anti-drift step)
// ==============================================================================
// This file lives at public_html/developers/reference/index.php.
// The spec lives at   public_html/api/v1/openapi.json.
// @see https://www.php.net/manual/en/function.file-get-contents.php
// ==============================================================================
$openApiSpecPath = __DIR__ . '/../../api/v1/openapi.json';
$openApiSpec     = null;

// 📖 Round 30 L5 (#210): the address of the raw description for the links
//    below: the file itself on live, the gated page on a test copy (which
//    refuses the file). @see _functions/fn_site_copy.php - siteCopyApiSpecUrl()
$openApiSpecUrl = siteCopyApiSpecUrl(siteCopyCurrent());

if (function_exists('loadOpenApiSpecFromFile')) {
    $openApiSpec = loadOpenApiSpecFromFile($openApiSpecPath);
}

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'developers_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">
                        Endpoint Reference
                    </h1>

                    <?php if ($openApiSpec === null) { ?>
                    <?php /* ========================================================
                         ❌ Spec failed to load - fail visibly, not silently.
                         ======================================================== */ ?>
                    <div class="alert alert-danger" role="alert">
                        <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                        The endpoint reference is temporarily unavailable (the specification at
                        <code>/api/v1/openapi.json</code> could not be read). Please use the
                        <a href="/api/docs/" class="alert-link">interactive Swagger UI</a> or the
                        <a href="<?php echo htmlspecialchars($openApiSpecUrl, ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">raw specification file</a> instead.
                    </div>
                    <?php } else {
                        $specInfo    = (isset($openApiSpec['info']) && is_array($openApiSpec['info'])) ? $openApiSpec['info'] : [];
                        $specVersion = (isset($specInfo['version']) && is_string($specInfo['version'])) ? $specInfo['version'] : 'unknown';
                        $specPaths   = (isset($openApiSpec['paths']) && is_array($openApiSpec['paths'])) ? $openApiSpec['paths'] : [];
                        $pathCount   = count($specPaths);
                    ?>

                    <p class="text-body-secondary mb-3">
                        This reference is generated from the API specification at
                        <code>/api/v1/openapi.json</code> (OpenAPI
                        <?php echo htmlspecialchars((string) (isset($openApiSpec['openapi']) ? $openApiSpec['openapi'] : '3.0.3'), ENT_QUOTES, 'UTF-8'); ?>,
                        API version <?php echo htmlspecialchars($specVersion, ENT_QUOTES, 'UTF-8'); ?>,
                        <?php echo (int) $pathCount; ?> path<?php echo ($pathCount === 1) ? '' : 's'; ?>).
                        <a href="<?php echo htmlspecialchars($openApiSpecUrl, ENT_QUOTES, 'UTF-8'); ?>">View the raw spec</a> ·
                        <a href="/api/docs/">Open in Swagger UI</a>.
                    </p>

                    <?php
                        // ====================================================
                        // 📑 Collect the operations
                        // ====================================================
                        $operations = [];

                        foreach ($specPaths as $pathKey => $pathItem) {
                            if (!is_array($pathItem)) {
                                continue;
                            }

                            // 🔀 Epic E2 (#55/#19/#20/#28): a path CAN carry its own
                            // `servers` override (OpenAPI 3.0 §4.7.9.1) when it lives
                            // OUTSIDE the global `/api/v1` base - the SSO browser-
                            // redirect routes (/auth/{provider}, /auth/callback/
                            // {provider}) do exactly this so they render with their
                            // REAL site-root path instead of a misleading
                            // "/api/v1/auth/..." prefix.
                            if (isset($pathItem['servers'][0]['url']) && is_string($pathItem['servers'][0]['url'])) {
                                $pathBase = $pathItem['servers'][0]['url'];
                            } else {
                                $pathBase = '/api/v1';
                            }

                            foreach ($pathItem as $method => $operation) {
                                $methodLower = strtolower((string) $method);

                                if (!in_array($methodLower, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                                    continue;
                                }

                                if (!is_array($operation)) {
                                    continue;
                                }

                                $anchorId = 'op-' . $methodLower . '-'
                                    . preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $pathKey));
                                $anchorId = trim($anchorId, '-');

                                $operations[] = [
                                    'path'      => (string) $pathKey,
                                    'fullPath'  => $pathBase . (string) $pathKey,
                                    'method'    => $methodLower,
                                    'anchor'    => $anchorId,
                                    'operation' => $operation,
                                ];
                            }
                        }
                    ?>


                    <?php /* ============================================================
                         🔁 One block per operation, fully rendered from the spec.
                         M10 (#219): each is a <details>, closed to start with, so
                         the closed blocks are the page's contents list, the page
                         is short and it works without JavaScript. The script only
                         opens the one a link to the page (#op-...) points at.
                         ============================================================ */ ?>
                    <p class="small text-body-secondary">Choose an endpoint below to open its details.</p>
                    <?php foreach ($operations as $opEntry) {
                        $method    = $opEntry['method'];
                        $path      = $opEntry['path'];
                        $fullPath  = $opEntry['fullPath'];
                        $anchor    = $opEntry['anchor'];
                        $operation = $opEntry['operation'];

                        $summary     = (isset($operation['summary']) && is_string($operation['summary'])) ? $operation['summary'] : '';
                        $description = (isset($operation['description']) && is_string($operation['description'])) ? $operation['description'] : '';
                        $tags        = (isset($operation['tags']) && is_array($operation['tags'])) ? $operation['tags'] : [];
                        $security    = (isset($operation['security']) && is_array($operation['security'])) ? $operation['security'] : [];
                        $parameters  = (isset($operation['parameters']) && is_array($operation['parameters'])) ? $operation['parameters'] : [];
                        $responses   = (isset($operation['responses']) && is_array($operation['responses'])) ? $operation['responses'] : [];
                    ?>
                    <details class="card mb-3 oapi-operation" id="<?php echo htmlspecialchars($anchor, ENT_QUOTES, 'UTF-8'); ?>">
                        <summary class="card-header">
                            <span class="badge <?php echo htmlspecialchars(oapiMethodBadgeClass($method), ENT_QUOTES, 'UTF-8'); ?> me-2">
                                <?php echo htmlspecialchars(strtoupper($method), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <code class="fs-6 text-break"><?php echo htmlspecialchars($fullPath, ENT_QUOTES, 'UTF-8'); ?></code>
                            <?php foreach ($tags as $tag) { ?>
                                <span class="badge text-bg-light border ms-1"><?php echo htmlspecialchars((string) $tag, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php } ?>
                            <?php if ($summary !== '') { ?>
                                <span class="d-block small text-body-secondary mt-1"><?php echo htmlspecialchars($summary, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php } ?>
                        </summary>
                        <div class="card-body">

                            <?php if ($description !== '') { ?>
                            <div class="mb-3"><?php echo oapiFormatDescription($description); ?></div>
                            <?php } ?>

                            <h3 class="h6">
                                <i class="fa-solid fa-lock me-1" aria-hidden="true"></i>Authentication
                            </h3>
                            <p><?php echo htmlspecialchars(oapiRenderAuthSummary($security), ENT_QUOTES, 'UTF-8'); ?></p>

                            <h3 class="h6">
                                <i class="fa-solid fa-gauge-high me-1" aria-hidden="true"></i>Rate limiting
                            </h3>
                            <p>
                                <?php if (oapiOperationHasRateLimitHeaders($responses, $openApiSpec)) { ?>
                                    Rate limited - watch the <code>X-RateLimit-Limit</code>/
                                    <code>X-RateLimit-Remaining</code>/<code>X-RateLimit-Reset</code> response
                                    headers below, and <code>Retry-After</code> on a <code>429</code>. See
                                    <a href="/developers/errors/">Errors &amp; Rate Limits</a> for the default
                                    limits by authentication mode.
                                <?php } else { ?>
                                    No <code>X-RateLimit-*</code> response headers are declared for this
                                    endpoint in the spec (exempt in practice).
                                <?php } ?>
                            </p>

                            <?php if (count($parameters) > 0) { ?>
                            <h3 class="h6">
                                <i class="fa-solid fa-sliders me-1" aria-hidden="true"></i>Parameters
                            </h3>
                            <?php echo oapiRenderParameters($parameters); ?>
                            <?php } ?>

                            <?php if (isset($operation['requestBody']) && is_array($operation['requestBody'])) {
                                $requestBody     = $operation['requestBody'];
                                $requestRequired = isset($requestBody['required']) && $requestBody['required'] === true;
                                $jsonContent     = (isset($requestBody['content']['application/json']) && is_array($requestBody['content']['application/json']))
                                    ? $requestBody['content']['application/json']
                                    : [];
                                $bodySchema  = (isset($jsonContent['schema']) && is_array($jsonContent['schema'])) ? $jsonContent['schema'] : [];
                                $bodyExamples = (isset($jsonContent['examples']) && is_array($jsonContent['examples'])) ? $jsonContent['examples'] : [];
                            ?>
                            <h3 class="h6">
                                <i class="fa-solid fa-file-import me-1" aria-hidden="true"></i>Request Body
                                (<code>application/json</code>)
                                <?php if ($requestRequired) { ?>
                                    <span class="badge text-bg-danger">required</span>
                                <?php } ?>
                            </h3>
                            <?php if (count($bodySchema) > 0) { ?>
                                <?php echo oapiRenderSchemaProperties($bodySchema, $openApiSpec); ?>
                            <?php } ?>

                            <?php if (count($bodyExamples) > 0) { ?>
                            <h4 class="h6 mt-3 text-body-secondary">Examples</h4>
                            <?php /* 📂 #219: plain <details>, so examples open without JavaScript too */ ?>
                            <?php foreach ($bodyExamples as $exampleKey => $exampleDef) {
                                if (!is_array($exampleDef) || !array_key_exists('value', $exampleDef)) {
                                    continue;
                                }
                                $exampleSummary = (isset($exampleDef['summary']) && is_string($exampleDef['summary'])) ? $exampleDef['summary'] : (string) $exampleKey;
                            ?>
                            <details class="mb-2">
                                <summary><?php echo htmlspecialchars($exampleSummary, ENT_QUOTES, 'UTF-8'); ?></summary>
                                <div class="mt-2"><?php echo oapiRenderExampleValue($exampleDef['value']); ?></div>
                            </details>
                            <?php } ?>
                            <?php } ?>
                            <?php } ?>

                            <h3 class="h6 mt-3">
                                <i class="fa-solid fa-reply me-1" aria-hidden="true"></i>Responses
                            </h3>
                            <?php echo oapiRenderResponses($responses, $openApiSpec); ?>

                        </div>
                    </details>
                    <?php } ?>

                    <?php } // end else ($openApiSpec !== null) ?>

                </div>
            </div>
        </div>
    </section>

<?php
// ==============================================================================
// 📄 Load Footer Template
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
