<?php
/**
 * ==============================================================================
 * 📖 CueRCode - The API description, sent by a page (#210 round 30 L5)
 * ==============================================================================
 *
 * Path: public_html/api/docs/openapi.php
 *
 * Sends the API description (public_html/api/v1/openapi.json) unchanged, as
 * JSON. It exists for the TEST copies (alpha, beta, rc): their web server
 * refuses every file that is not a PHP page or a design file (the
 * testers-only lock written by tools/deploy/sftp-deploy.sh), so the
 * description file itself is refused there and /api/docs/ stayed blank. This
 * page loads the start-up file first, so the testers-only gate runs: only
 * Global Admins and the testers ticked for that test site get the
 * description, the same people who can open /api/docs/.
 *
 * The live copy keeps reading /api/v1/openapi.json directly (the docs page
 * asks siteCopyApiSpecUrl(), _functions/fn_site_copy.php, which address to
 * use); this page works there too and sends the same file.
 *
 * Nothing from the request is used: the file is fixed.
 *
 * @package     CueRCode
 * @subpackage  API Documentation
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 round 30 L5)
 * @see         public_html/api/docs/index.php - the page that reads it
 * @see         public_html/api/v1/openapi.json - the description itself
 */

// ==============================================================================
// 📦 Load Bootstrap (two folders below public_html, so three '../' to the site
// root, the same as public_html/api/docs/index.php). The testers-only gate
// runs inside it on a test copy and stops anyone not let in.
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// 📄 The description file, beside the API router.
$apiDocsSpecPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json';

if (!is_file($apiDocsSpecPath) || !is_readable($apiDocsSpecPath)) {
    // 🛑 Not there: a plain "not found" in the API's usual shape.
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => false, 'message' => 'The API description could not be found.', 'data' => new \stdClass(), 'error_code' => 'NOT_FOUND'], JSON_UNESCAPED_SLASHES);
    exit;
}

// ✅ The file, exactly as it is. Not kept by browsers or shared caches: on a
//    test copy only the people let in may see it.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
readfile($apiDocsSpecPath);
exit;
