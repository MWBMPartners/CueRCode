<?php
/**
 * ==============================================================================
 * 🎯 CueRCode - API Generate & Preview Handlers
 * ==============================================================================
 *
 * Path: _functions/fn_api_generate.php
 *
 * Provides handler functions for the QR code generation and preview API
 * endpoints. These functions process incoming JSON request data, validate
 * inputs, delegate to the core QR generation pipeline, and return
 * structured API responses.
 *
 * Endpoints handled:
 *   - POST /api/v1/generate         -> handleGenerate()         Full QR code generation
 *   - POST /api/v1/preview          -> handlePreview()          Quick preview generation
 *   - POST /api/v1/barcode          -> handleBarcodeGenerate()  Full NON-QR barcode generation (#69)
 *   - POST /api/v1/barcode/preview  -> handleBarcodePreview()   Quick barcode preview (#69)
 *
 * The barcode handlers are the API-layer counterpart to
 * fn_barcode_generate.php's generateBarcode()/generateBarcodePreview() - this
 * file validates the HTTP request SHAPE (required fields, lengths, option
 * ranges) exactly like handleGenerate()/handlePreview() do for QR codes, then
 * delegates the actual symbology/checksum validation and rendering to that
 * file, matching the existing fn_api_generate.php <-> fn_qr_generate.php split.
 *
 * Both QR handlers expect a JSON request body with the following structure:
 *   {
 *       "type": "url",
 *       "input": { "url": "https://example.com" },
 *       "customization": { "format": "png", "size": 800, ... }
 *   }
 *
 * The generate endpoint saves QR codes to the database and filesystem,
 * returning a UUID for later download. The preview endpoint creates a
 * smaller, transient PNG that is not saved.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2
 * @see         fn_qr_generate.php - generateQRCode(), generatePreview()
 * @see         fn_qr_payloads.php - buildQRPayload()
 * @see         fn_qr_options.php - buildQROptions()
 * @see         https://www.php.net/manual/en/function.json-decode.php
 * @see         https://www.php.net/manual/en/function.file-get-contents.php
 */

// ==============================================================================
// 🚫 Direct access protection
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

// 🔀 #151: cuercodeClampInt() (PHP 8.6 clamp() where it exists, max(min()) otherwise).
//    Loaded here as well as by bootstrap.php so this file works when loaded on its
//    own (the tests and the cron runner do that). require_once does nothing twice.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_compat.php';

// ==============================================================================
// 📏 API request field-length limits (🔐 F-007)
// ==============================================================================
// Per-field maximum lengths (in characters/bytes) for user-supplied request
// fields. These bound the work done downstream (payload building, QR encoding,
// frame text rendering) and stop a caller from sending pathologically large
// individual values even when the overall body is under the router's size cap.
// A QR code's own data capacity tops out well under 3 KB, so these limits are
// generous for legitimate use while still defensive.
// @see https://www.qrcode.com/en/about/version.html (max ~2953 bytes binary)
// ==============================================================================

/**
 * @var int Maximum length of the 'type' field (a short type identifier slug).
 */
if (!defined('CUERCODE_API_MAX_TYPE_LEN')) {
    define('CUERCODE_API_MAX_TYPE_LEN', 64);
}

/**
 * @var int Maximum length of any single scalar value inside the 'input' object.
 * 4096 comfortably exceeds the QR data ceiling while bounding per-field size.
 */
if (!defined('CUERCODE_API_MAX_INPUT_FIELD_LEN')) {
    define('CUERCODE_API_MAX_INPUT_FIELD_LEN', 4096);
}

/**
 * @var int Maximum length of a frame label (short marketing text e.g. "SCAN ME").
 */
if (!defined('CUERCODE_API_MAX_FRAME_LABEL_LEN')) {
    define('CUERCODE_API_MAX_FRAME_LABEL_LEN', 120);
}

/**
 * @var int Maximum length of the barcode 'symbology' field (a short slug, e.g. "code128").
 */
if (!defined('CUERCODE_API_MAX_SYMBOLOGY_LEN')) {
    define('CUERCODE_API_MAX_SYMBOLOGY_LEN', 32);
}

// ==============================================================================
// 📏 validateRequestFieldLengths() - Enforce per-field max lengths (🔐 F-007)
// ==============================================================================

/**
 * 📏 Validate that user-supplied request fields are within length limits
 *
 * 🔐 F-007: complements the router-level total-body-size cap with per-field
 * bounds so an individual value cannot be pathologically large even within an
 * otherwise small body. Checks:
 *   - 'type'                  (≤ CUERCODE_API_MAX_TYPE_LEN)
 *   - each scalar in 'input'  (≤ CUERCODE_API_MAX_INPUT_FIELD_LEN)
 *   - 'customization.frame_label' (≤ CUERCODE_API_MAX_FRAME_LABEL_LEN)
 *
 * Only scalar input values are length-checked; nested arrays are walked one
 * level (sufficient for the flat input objects this API accepts) and their
 * scalar leaves are checked too.
 *
 * @param array $requestData The parsed JSON request body
 *
 * @return string|null Null if all fields are within limits, otherwise a
 *                     human-readable error message describing the first
 *                     field that exceeded its limit.
 *
 * 🔤 #206 L2: plain text, escaped by whoever shows it (see validateCustomization()).
 *
 * @see https://www.php.net/manual/en/function.mb-strlen.php
 */
function validateRequestFieldLengths(array $requestData): ?string
{
    // 📌 'type' length (only when present and a string).
    if (isset($requestData['type']) && is_string($requestData['type'])) {
        if (mb_strlen($requestData['type']) > CUERCODE_API_MAX_TYPE_LEN) {
            return 'Field "type" is too long. Maximum '
                . CUERCODE_API_MAX_TYPE_LEN . ' characters.';
        }
    }

    // 📌 'input' scalar values (one level of nesting walked).
    if (isset($requestData['input']) && is_array($requestData['input'])) {
        foreach ($requestData['input'] as $inputKey => $inputValue) {
            // 🔢 Walk a single level of nested arrays (e.g. structured types).
            if (is_array($inputValue)) {
                foreach ($inputValue as $nestedKey => $nestedValue) {
                    if (is_string($nestedValue)
                        && mb_strlen($nestedValue) > CUERCODE_API_MAX_INPUT_FIELD_LEN
                    ) {
                        return 'Input field "'
                            . (string) $inputKey . '.' . (string) $nestedKey
                            . '" is too long. Maximum '
                            . CUERCODE_API_MAX_INPUT_FIELD_LEN . ' characters.';
                    }
                }
                continue;
            }

            if (is_string($inputValue)
                && mb_strlen($inputValue) > CUERCODE_API_MAX_INPUT_FIELD_LEN
            ) {
                return 'Input field "'
                    . (string) $inputKey
                    . '" is too long. Maximum '
                    . CUERCODE_API_MAX_INPUT_FIELD_LEN . ' characters.';
            }
        }
    }

    // 📌 'customization.frame_label' length (free-text rendered into a frame).
    if (isset($requestData['customization']) && is_array($requestData['customization'])) {
        $customization = $requestData['customization'];
        if (isset($customization['frame_label'])
            && is_string($customization['frame_label'])
            && mb_strlen($customization['frame_label']) > CUERCODE_API_MAX_FRAME_LABEL_LEN
        ) {
            return 'Field "frame_label" is too long. Maximum '
                . CUERCODE_API_MAX_FRAME_LABEL_LEN . ' characters.';
        }
    }

    // ✅ All fields within limits.
    return null;
}

// ==============================================================================
// 🗄️ apiReadStoreOption() - may this code be kept? (retention plan, stage 1)
// ==============================================================================

/**
 * 🗄️ Read a request's top-level "store" field.
 *
 * Leaving it out means true: the code is recorded and its picture kept, as
 * it always has been. false means "make it, give it to me, keep nothing".
 * Only the JSON values true and false are accepted: a guess about what "no"
 * or 0 meant could keep something the caller asked us not to keep.
 *
 * @param array $requestData The parsed JSON request body
 *
 * @return bool|null True or false, or null when the field is neither
 */
function apiReadStoreOption(array $requestData): ?bool
{
    // 📌 array_key_exists, not isset: "store": null is a wrong value, not
    //    a missing one.
    if (!array_key_exists('store', $requestData)) {
        return true;
    }
    if (!is_bool($requestData['store'])) {
        return null;
    }
    return $requestData['store'];
}

// ==============================================================================
// 🗓️ apiKeepDaysOrRefuse() - how long may this code be kept? (#232)
// ==============================================================================

/**
 * 🗓️ Read a request's "keep_days" and check it against the caller's limits.
 *
 * Refused with a plain message, before anything is made or saved, when it is
 * not a whole number, when nobody is signed in, when it is outside the range
 * (the answer gives the range), or when the range cannot be read just now: a
 * code must not be made with another time than the one asked for.
 *
 * @param array $requestData The parsed JSON request body
 * @param bool  $saving      True for POST /save, where -1 is what saving means
 *                           and so is always allowed
 *
 * @return int|null Days, -1 = until deleted, null = not asked for
 */
function apiKeepDaysOrRefuse(array $requestData, bool $saving = false): ?int
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $asked = codeKeepReadRequest($requestData);
    if (!$asked['given']) {
        return null;
    }
    if (!$asked['valid']) {
        errorResponse('Field "keep_days" must be a whole number of days (1 or more), or -1 to keep the code until you delete it.', 400, 'INVALID_KEEP_DAYS');
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    $actor = requestActor();
    if ($actor['userID'] === null && $actor['apiKeyID'] === null) {
        errorResponse('Choosing how long a code is kept needs an account. Sign in, or use an API key.', 401, 'AUTH_REQUIRED');
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    $limits = null;
    try {
        if (codeRetentionColumnsReady()) {
            $limits = codeKeepLimitsFor($actor['userID']);
        }
    } catch (\Throwable $e) {
        $limits = null;
    }
    if ($limits === null) {
        errorResponse('How long a code is kept cannot be chosen at the moment, so nothing was done. Please try again later, or leave out "keep_days".', 503, 'SERVICE_UNAVAILABLE');
        return null; // @codeCoverageIgnore - errorResponse exits
    }
    if ($saving) {
        $limits['untilDeleted'] = true;
    }

    if (!codeKeepIsAllowed($asked['days'], $limits)) {
        $untilDeleted = ' Keeping it until you delete it (-1) is not available.';
        if ($limits['untilDeleted']) {
            $untilDeleted = ' Or send -1 to keep it until you delete it.';
        }
        errorResponse(
            'Field "keep_days" is outside the range you can choose: from ' . $limits['shortest'] . ' to ' . $limits['longest'] . ' days.' . $untilDeleted,
            400,
            'KEEP_DAYS_OUT_OF_RANGE',
            ['shortest_days' => $limits['shortest'], 'longest_days' => $limits['longest'], 'until_deleted_allowed' => $limits['untilDeleted']]
        );
        return null; // @codeCoverageIgnore - errorResponse exits
    }

    return $asked['days'];
}

/**
 * 🗓️ Add "keep_until" to an answer about a stored code: its last day, or null
 *    when it is kept until deleted. Left out when it could not be read, so an
 *    answer never says "until deleted" by mistake.
 *
 * @param array<string, mixed> $responseData
 * @param string               $uuid
 * @return array<string, mixed>
 */
function apiWithKeepUntil(array $responseData, string $uuid): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_dates.php';
    $kept = codeKeepUntilOf($uuid);
    if ($kept['known']) {
        $responseData['keep_until'] = apiDateTime($kept['until']);
    }

    return $responseData;
}

/**
 * ♿ The accessible preset's details, as an answer gives them. PURE.
 *
 * @param array<string, mixed> $accessibleMeta From qrPrepareCustomization()
 * @return array<string, mixed>
 */
function apiAccessibleMetadata(array $accessibleMeta): array
{
    $metadata = [
        'accessible'                => true,
        'contrast_ratio'            => $accessibleMeta['contrast_ratio'],
        'recommended_print_size_mm' => $accessibleMeta['recommended_print_size_mm'],
    ];

    if (isset($accessibleMeta['contrast_level']) && $accessibleMeta['contrast_level'] === 'warning') {
        $metadata['contrast_warning'] =
            'Contrast ratio ' . $accessibleMeta['contrast_ratio']
            . ':1 is below the recommended WCAG AA level of 4.5:1. Consider a higher-contrast '
            . 'colour pair for maximum readability.';
    }

    return $metadata;
}

// ==============================================================================
// 🎯 handleGenerate() - Handle QR code generation API request
// ==============================================================================

/**
 * 🎯 Handle a QR code generation API request
 *
 * Processes a POST request to generate a full QR code. The generated code
 * is saved to the database and filesystem, and the response includes a
 * base64 data URI, UUID, and download URL.
 *
 * 🗄️ "store": false (top level) keeps nothing: no record and no picture
 * file. The answer then has "uuid": null, "download_url": null and
 * "stored": false. A dynamic code cannot be made that way (400).
 *
 * 🗓️ "keep_days" (top level) says how long a code that is not saved is kept,
 * within the caller's limits (apiKeepDaysOrRefuse()); left out, the account's
 * own choice applies. The answer gives the date in "keep_until".
 *
 * 🔖 "external_ref" (top level) is the app's own reference for the code, to find
 * it again with GET /qrcodes. Refused whenever it could not be kept.
 * @see fn_app_reference.php
 *
 * 🔁 An `Idempotency-Key` header (the app's own label for the request) makes it
 * safe to send the request again: the answer is then the same code, with
 * "repeated": true. @see fn_api_retry.php
 *
 * Expected request body (JSON):
 *   {
 *       "type": "url",
 *       "input": { "url": "https://example.com" },
 *       "customization": {
 *           "format": "png",
 *           "size": 800,
 *           "ecc": "H",
 *           "fg_color": "#000000",
 *           "bg_color": "#ffffff",
 *           "marker_color": "",
 *           "pattern": "square",
 *           "marker_border": "square",
 *           "marker_center": "square",
 *           "logo": 5,
 *           "logo_size_pct": 20,
 *           "frame_style": "none",
 *           "frame_label": "",
 *           "frame_color": "",
 *           "transparent": false,
 *           "quiet_zone": true,
 *           "preset": "none",
 *           "scan_distance_cm": 100,
 *           "pdf_layout": "standard"
 *       }
 *   }
 *
 * 🔧 preset="accessible" (E5 / #48) forces ecc=H + quiet_zone=true + an
 *    auto-selected version, rejects the request with 422 when fg_color/
 *    bg_color contrast is below WCAG 3:1, and adds a `metadata` object
 *    (contrast_ratio, contrast_warning, recommended_print_size_mm) to the
 *    success response. scan_distance_cm (optional) drives the print-size
 *    recommendation via the 10:1 rule. @see fn_qr_options.php - applyAccessiblePreset()
 *
 * 🔧 pdf_layout (E5 / #49, format=pdf only): 'standard' (default) is today's
 *    unchanged PDF output. 'accessible_caption' adds a large-print + Grade-1
 *    Braille caption; 'tactile' adds a second page with a tactile locator
 *    frame overlay guide; 'avery_5160'/'avery_l7160' render an Avery label
 *    sheet with this code filling one label. @see fn_qr_accessible_pdf.php
 *
 * 🔗 type="dynamic_url" (WP4c, #166) makes a DYNAMIC code instead: input
 *    {"destination_url": "https://..."}; see handleGenerateDynamic(). It
 *    needs a signed-in account (session or API key) with a confirmed email.
 *
 * @param array $requestData The parsed JSON request body
 * @param array $auth        The router's sign-in details (fn_api_auth.php); only the dynamic_url type reads them
 *
 * @return void (sends JSON/XML response and exits)
 *
 * @see fn_qr_generate.php - generateQRCode()
 * @see fn_response.php - successResponse(), errorResponse()
 *
 * @example
 *   // Called from the API router:
 *   $body = json_decode(file_get_contents('php://input'), true);
 *   handleGenerate($body, $auth);
 */
function handleGenerate(array $requestData, array $auth = []): void
{
    // ==================================================================
    // 🔐 F-007: enforce per-field length limits before any processing
    // ==================================================================
    $lengthError = validateRequestFieldLengths($requestData);
    if ($lengthError !== null) {
        errorResponse($lengthError, 400, 'FIELD_TOO_LONG');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 1: Validate required fields
    // ==================================================================

    // 🗄️ Whether the code may be kept. A wrong value is refused outright.
    $store = apiReadStoreOption($requestData);
    if ($store === null) {
        errorResponse('Field "store" must be true or false.', 400, 'INVALID_STORE');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ❌ Validate 'type' field
    if (isset($requestData['type'])) {
        $typeName = $requestData['type'];
    } else {
        $typeName = '';
    }

    if (!is_string($typeName) || trim($typeName) === '') {
        errorResponse(
            'Missing required field: type. Specify the QR code type (e.g., "url", "vcard", "wifi").',
            400,
            'MISSING_FIELD'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    $typeName = trim($typeName);

    // ❌ Validate 'input' field
    if (isset($requestData['input'])) {
        $inputData = $requestData['input'];
    } else {
        $inputData = null;
    }

    if (!is_array($inputData) || empty($inputData)) {
        errorResponse(
            'Missing required field: input. Provide an object with the data for the QR code type.',
            400,
            'MISSING_FIELD'
        );
        return;
    }

    // 🔖 The app's own reference: checked before a label is taken or anything
    //    is made.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $externalRef = appReferenceOrRefuse($requestData, $store, strtolower($typeName) === 'dynamic_url');

    // 🔁 Step 1b (#236): the app's own label for this request, when it sent
    //    one. If that label has already made a code, $repeat is that code.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
    if (strtolower($typeName) === 'dynamic_url' && apiRetryHeader() !== null && apiRetryReady() !== false) {
        // 🔗 Not covered by labels yet: refused, never quietly ignored, because
        //    every dynamic code made takes a place for good.
        errorResponse(
            'The Idempotency-Key header cannot be used with type "dynamic_url" yet. No dynamic code was made. Send the request without it, and look at your dynamic codes before sending it again.',
            400,
            'IDEMPOTENCY_NOT_POSSIBLE'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }
    // 🔗 With "store": false there is nothing to repeat, except a short link:
    //    one label must never make two.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $mayLink = (webLinksSwitchOn() && in_array(strtolower($typeName), CUERCODE_WEB_LINK_TYPES, true));
    $repeat  = apiRetryBegin('generate', $requestData, $store || $mayLink);

    // ==================================================================
    // 📌 Step 2: Build customization array
    // Merge request customization with sensible defaults.
    // ==================================================================
    if (isset($requestData['customization'])) {
        $rawCustomization = $requestData['customization'];
    } else {
        $rawCustomization = [];
    }

    if (!is_array($rawCustomization)) {
        $rawCustomization = [];
    }

    // ==================================================================
    // 📌 Steps 2-4 (#197 L2): build, apply the accessible preset, screen an
    //    SVG logo and validate - qrPrepareCustomization(), the SAME steps the
    //    website's no-JavaScript form uses.
    // ==================================================================
    $prepared = qrPrepareCustomization($rawCustomization);

    // 🔁 #236: the same request again: the same code, read from where it is
    //    kept. Nothing is made, whatever has changed in the settings since.
    if ($repeat !== null) {
        $responseData = apiRetryAnswer($repeat, $externalRef !== null);
        if ($prepared['error'] === null && $prepared['accessibleMeta'] !== null) {
            $responseData['metadata'] = apiAccessibleMetadata($prepared['accessibleMeta']);
        }
        successResponse($responseData, 'This request was already dealt with. Here is the same QR code again; no new one was made.');
        return; // @codeCoverageIgnore - successResponse exits
    }

    if ($prepared['error'] !== null) {
        errorResponse($prepared['error'], $prepared['status'], (string) $prepared['errorCode']);
        return; // @codeCoverageIgnore - errorResponse exits
    }
    $customization  = $prepared['customization'];
    $accessibleMeta = $prepared['accessibleMeta'];

    // ==================================================================
    // 🔗 Step 4b (WP4c, #166): a dynamic code has its own flow. Checked
    //    AFTER the customisation, so a bad colour or logo never takes up
    //    one of the person's dynamic-code places.
    // ==================================================================
    if (strtolower($typeName) === 'dynamic_url') {
        // 🗄️ A dynamic code IS its record (where it forwards to, and the
        //    picture nothing can draw again), so it cannot be made unkept.
        //    Refused before any place is taken or anything is sent away.
        if ($store === false) {
            errorResponse(
                'A dynamic code has to be stored, so "store": false cannot be used with type "dynamic_url". No dynamic code was made.',
                400,
                'STORE_REQUIRED'
            );
            return; // @codeCoverageIgnore - errorResponse exits
        }
        // 🗓️ A dynamic code is kept until it is deleted.
        if (array_key_exists('keep_days', $requestData)) {
            errorResponse('A dynamic code is kept until you delete it, so "keep_days" cannot be used with type "dynamic_url". No dynamic code was made.', 400, 'KEEP_DAYS_NOT_POSSIBLE');
            return; // @codeCoverageIgnore - errorResponse exits
        }
        handleGenerateDynamic($inputData, $customization, $auth, $accessibleMeta);
        return;
    }

    // 🗓️ #232: how long to keep it. Nothing is kept with "store": false.
    if ($store === false && array_key_exists('keep_days', $requestData)) {
        errorResponse('"keep_days" cannot be used with "store": false, which keeps nothing.', 400, 'KEEP_DAYS_NOT_POSSIBLE');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    $keepDays = apiKeepDaysOrRefuse($requestData);

    // ==================================================================
    // 📌 Step 5: Call the core generation function
    // @see fn_qr_generate.php - generateQRCode()
    // ==================================================================
    if (!function_exists('generateQRCode')) {
        errorResponse(
            'QR code generation service is unavailable. Please try again later.',
            503,
            'SERVICE_UNAVAILABLE'
        );
        return;
    }

    $result = generateQRCode($typeName, $inputData, $customization, $store, $keepDays, $externalRef, true);

    // ==================================================================
    // 📌 Step 6: Handle result
    // ==================================================================
    if (!$result['success']) {
        if (isset($result['error'])) {
            $generationError = $result['error'];
        } else {
            $generationError = 'Unknown error.';
        }
        // 🛑 A web address listed as harmful has its own code and wording.
        if (isset($result['errorCode'], $result['httpCode'])) {
            errorResponse($generationError, (int) $result['httpCode'], (string) $result['errorCode']);
            return; // @codeCoverageIgnore - errorResponse exits
        }
        errorResponse(
            'QR code generation failed: ' . $generationError,
            422,
            'GENERATION_FAILED'
        );
        return;
    }

    // 🔐 #225: the server could not keep it safely: answered like store=false,
    //    with the note saying why.
    if (isset($result['stored']) && $result['stored'] === false) {
        $store = false;
    }
    // 🔁 #236: the label, if there is one, now stands for this code.
    $usesLink    = (isset($result['shortLink']) && $result['shortLink']['used'] === true);
    $linkedAgain = ($usesLink && apiRetryUsedEarlierLink());
    apiRetryFinish($store, $usesLink);
    if ($store === false && $externalRef !== null) {
        appReferenceSendNotKept();
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 7: Build and send success response
    // ==================================================================
    if (isset($customization['format'])) {
        $format = strtolower(trim($customization['format']));
    } else {
        $format = 'png';
    }

    $responseData = [
        'uuid'         => $result['uuid'],
        'image'        => $result['data'],
        'download_url' => '/api/v1/download/' . $result['uuid'],
        'mime_type'    => $result['mimeType'],
        'format'       => $format,
    ];
    // 🗄️ Nothing was kept, so there is no id and no address to give.
    if ($store === false) {
        $responseData['uuid']         = null;
        $responseData['download_url'] = null;
        $responseData['stored']       = false;
    } else {
        $responseData = apiWithKeepUntil($responseData, (string) $result['uuid']);
    }
    if ($externalRef !== null) {
        $responseData['external_ref'] = $externalRef;
    }
    // 🔗 Does the code hold a short link, and if not, why? Left out while that
    //    is switched off.
    if (isset($result['shortLink'])) {
        $responseData['short_link'] = $result['shortLink'];
    }
    if ($linkedAgain) {
        $responseData['repeated'] = true;
    }
    // 🗣️ #195 M3: what the picture could not hold, in plain words.
    if (isset($result['notes']) && is_array($result['notes']) && $result['notes'] !== []) {
        $responseData['notes'] = $result['notes'];
    }

    // ♿ Accessible-preset metadata (E5 / #48): only present when the request
    //    used preset=accessible. Surfaces the computed WCAG contrast ratio,
    //    a sub-AA warning (when 3:1 <= ratio < 4.5:1), and the physical
    //    print-size recommendation (when scan_distance_cm was supplied), so
    //    the UI/API caller never needs to recompute any of this itself.
    // @see fn_qr_options.php - applyAccessiblePreset(), qrRecommendedPrintSizeMm()
    if ($accessibleMeta !== null) {
        $responseData['metadata'] = apiAccessibleMetadata($accessibleMeta);
    }

    // 📝 Log the API generation activity
    if (function_exists('logActivity')) {
        $logDetails = [
            'uuid'     => $result['uuid'],
            'typeName' => $typeName,
            'format'   => $format,
            'endpoint' => 'generate',
        ];
        // 🗄️ An unkept code has no id, in the log as anywhere else.
        if ($store === false) {
            unset($logDetails['uuid']);
            $logDetails['stored'] = false;
        }
        logActivity(
            'api_generate',
            'API: Generated ' . strtoupper($format) . ' QR code for type: ' . $typeName,
            'qr_code',
            null,
            $logDetails
        );
    }

    successResponse($responseData, 'QR code generated successfully.');
}

// ==============================================================================
// 🔗 handleGenerateDynamic() - POST /api/v1/generate with type "dynamic_url"
// ==============================================================================

/**
 * 🔗 Make a dynamic code and draw its picture (WP4c, #166).
 *
 *   1. The caller must be signed in (session or API key); the account is
 *      resolved from the sign-in, never from the request (401 otherwise).
 *   1b. An API key must also have the separate "dynamic" scope (decision
 *      0047; 403 INSUFFICIENT_SCOPE). A website session is not limited.
 *   2. input.destination_url is required (400 MISSING_FIELD).
 *   3. createDynamicRedirectForOwner() (fn_api_redirects.php) does the
 *      checks, the per-person lock and the Go2My.Link call; any refusal is
 *      answered as it says (Retry-After when it gives one).
 *   4. Only a code that came back "active" is drawn: permission to draw this
 *      one code is granted for the drawing and taken back straight after
 *      (dynamicQrPayloadPermit()); the picture is linked to the code so the
 *      download gate can find it.
 *   5. The answer is the usual generate answer plus "dynamic" (the code's
 *      id for qrcodes/{uuid}/destination, its short address and its state).
 *   🎨 Decision 0054 (#167): the customisation is checked as a dynamic code's
 *      STYLE (dynamicQrStyleCheck(): the style fields only; the logo only the
 *      site's own, an emoji or an upload; enough contrast) BEFORE the code is
 *      made, is kept with the code, and the first picture is drawn from the
 *      checked style - so a later picture (after a waiting link-safety check,
 *      or "Make a new picture") looks the same.
 *
 * @param array      $inputData      The request's "input"
 * @param array      $customization  Already checked by handleGenerate()
 * @param array      $auth           The router's sign-in details
 * @param array|null $accessibleMeta The accessible preset's details, when used
 *
 * @return void (sends the response and exits)
 */
function handleGenerateDynamic(array $inputData, array $customization, array $auth, ?array $accessibleMeta): void
{
    $ownerUserId = null;
    if (function_exists('resolveUserIdFromAuth')) {
        $ownerUserId = resolveUserIdFromAuth($auth);
    }
    if ($ownerUserId === null) {
        errorResponse('Dynamic codes need a signed-in account. Sign in, or use an API key that belongs to your account.', 401, 'AUTH_REQUIRED');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🔗 Decision 0047: an API key needs the separate "dynamic" scope as
    //    well as "generate" (which opened this route). A website session is
    //    not scope-limited. Checked before anything is read or reserved.
    $dynamicAllowed = false;
    if (function_exists('apiKeyAllowsDynamicCodes')) {
        $dynamicAllowed = apiKeyAllowsDynamicCodes($auth);
    }
    if (!$dynamicAllowed) {
        errorResponse(
            'This API key does not have the required scope: "dynamic". Making, changing or switching off dynamic codes is a separate permission: create a key with it in your account dashboard.',
            403,
            'INSUFFICIENT_SCOPE',
            ['required_scope' => 'dynamic']
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (!isset($inputData['destination_url']) || !is_string($inputData['destination_url']) || trim($inputData['destination_url']) === '') {
        errorResponse('Missing required field: input.destination_url. Give the web address the dynamic code should send people to.', 400, 'MISSING_FIELD');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (!function_exists('createDynamicRedirectForOwner') || !function_exists('generateQRCode')) {
        errorResponse('The dynamic-code service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🚦 #195 I3: dynamic codes switched off is said first; a style problem
    //    means nothing while no dynamic code can be made at all.
    if (function_exists('dynamicQrMasterSwitchOn') && !dynamicQrMasterSwitchOn()) {
        errorResponse('Dynamic codes are not available yet.', 503, 'DYNAMIC_QR_UNAVAILABLE');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🎨 Decision 0054: the style, checked before any place is taken.
    if (!function_exists('dynamicQrStyleCheck')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
    }
    $pictureFormat = 'png';
    if (isset($customization['format']) && is_string($customization['format'])) {
        $pictureFormat = strtolower(trim($customization['format']));
    }
    $styleCheck = dynamicQrStyleCheck($customization, $pictureFormat);
    if ($styleCheck['ok'] !== true) {
        errorResponse($styleCheck['message'] . ' No dynamic code was made.', $styleCheck['httpCode'], $styleCheck['errorCode']);
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🔒 The checks, the lock and Go2My.Link (the lock is let go inside).
    $outcome = createDynamicRedirectForOwner($ownerUserId, $inputData['destination_url'], ['style' => $styleCheck['style']]);
    if ($outcome['ok'] !== true) {
        dynamicQrSendErrorResponse($outcome);
        return; // @codeCoverageIgnore - errorResponse exits
    }

    $codeRow = $outcome['row'];

    // ⏳ #185: the code waits for its link-safety check (202): no picture is
    //    drawn until it passes and is made on Go2My.Link.
    if ((int) $outcome['httpCode'] === 202) {
        successResponse(['dynamic' => dynamicQrPublicViewWithQueue($codeRow)], (string) $outcome['message'], 202);
        return; // @codeCoverageIgnore - successResponse exits
    }

    // 🎫 Draw THIS code only (dynamicQrDrawPicture(): the permission is
    //    granted for the drawing and taken back at once, and the picture is
    //    linked to the code so the download gate can find it).
    $result = dynamicQrDrawPicture($codeRow, $styleCheck['customization']);

    if (!$result['success']) {
        // ✅ The code exists and works; only its picture failed. Its id and
        //    short address are given so nothing is lost.
        errorResponse(
            'The dynamic code was made, but its picture could not be drawn. Please try again, or use its short address.',
            500,
            'GENERATION_FAILED',
            ['dynamic' => dynamicQrPublicView($codeRow)]
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (isset($customization['format'])) {
        $format = strtolower(trim($customization['format']));
    } else {
        $format = 'png';
    }

    $responseData = [
        'uuid'         => $result['uuid'],
        'image'        => $result['data'],
        'download_url' => '/api/v1/download/' . $result['uuid'],
        'mime_type'    => $result['mimeType'],
        'format'       => $format,
        'dynamic'      => dynamicQrPublicView($codeRow),
    ];
    // 🗣️ #195 M3: what the picture could not hold, in plain words.
    if (isset($result['notes']) && is_array($result['notes']) && $result['notes'] !== []) {
        $responseData['notes'] = $result['notes'];
    }

    if ($accessibleMeta !== null) {
        $responseData['metadata'] = [
            'accessible'                => true,
            'contrast_ratio'            => $accessibleMeta['contrast_ratio'],
            'recommended_print_size_mm' => $accessibleMeta['recommended_print_size_mm'],
        ];
    }

    successResponse($responseData, 'Dynamic QR code created successfully.');
}

// ==============================================================================
// 👁️ handlePreview() - Handle QR code preview API request
// ==============================================================================

/**
 * 👁️ Handle a QR code preview API request
 *
 * Processes a POST request to generate a quick preview QR code. The preview
 * is always PNG format, 300px, and is NOT saved to the database or filesystem.
 *
 * Expects the same request body structure as handleGenerate(), but the
 * customization format and size are overridden for preview purposes.
 *
 * @param array $requestData The parsed JSON request body
 *
 * @return void (sends JSON/XML response and exits)
 *
 * @see fn_qr_generate.php - generatePreview()
 * @see fn_response.php - successResponse(), errorResponse()
 *
 * @example
 *   // Called from the API router:
 *   $body = json_decode(file_get_contents('php://input'), true);
 *   handlePreview($body);
 */
function handlePreview(array $requestData): void
{
    // ==================================================================
    // 🔐 F-007: enforce per-field length limits before any processing
    // ==================================================================
    $lengthError = validateRequestFieldLengths($requestData);
    if ($lengthError !== null) {
        errorResponse($lengthError, 400, 'FIELD_TOO_LONG');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    appReferenceRefuseHere($requestData, 'A preview is not kept, so there would be nothing to find. Leave it out.');

    // ==================================================================
    // 📌 Step 1: Validate required fields
    // ==================================================================

    // ❌ Validate 'type' field
    if (isset($requestData['type'])) {
        $typeName = $requestData['type'];
    } else {
        $typeName = '';
    }

    if (!is_string($typeName) || trim($typeName) === '') {
        errorResponse(
            'Missing required field: type. Specify the QR code type (e.g., "url", "vcard", "wifi").',
            400,
            'MISSING_FIELD'
        );
        return;
    }

    $typeName = trim($typeName);

    // ❌ Validate 'input' field
    if (isset($requestData['input'])) {
        $inputData = $requestData['input'];
    } else {
        $inputData = null;
    }

    if (!is_array($inputData) || empty($inputData)) {
        errorResponse(
            'Missing required field: input. Provide an object with the data for the QR code type.',
            400,
            'MISSING_FIELD'
        );
        return;
    }

    // ==================================================================
    // 📌 Step 2: Build customization array (preview overrides)
    // ==================================================================
    if (isset($requestData['customization'])) {
        $rawCustomization = $requestData['customization'];
    } else {
        $rawCustomization = [];
    }

    if (!is_array($rawCustomization)) {
        $rawCustomization = [];
    }

    $typeProblem = qrCustomizationTypeProblem($rawCustomization);
    if ($typeProblem !== null) {
        errorResponse($typeProblem, 400, 'INVALID_CUSTOMIZATION');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    $customization = buildCustomizationFromRequest($rawCustomization);

    // 📌 Override format and size for preview
    $customization['format']    = 'png';
    $customization['size']      = 300;
    $customization['save_file'] = false;

    // ==================================================================
    // 📌 Step 3: Load QR generation functions
    // Moved ahead of validation (was Step 4) - the accessible-preset
    // enforcement immediately below lives in fn_qr_options.php and must run
    // before the customisation is validated/generated.
    // ==================================================================
    loadQRGenerationFunctions();

    // ==================================================================
    // ♿ Step 3a: Apply the "Accessible QR" preset (E5 / #48)
    // A complete no-op unless customization['preset'] === 'accessible'. See
    // handleGenerate() for the full rationale; the preview endpoint mirrors
    // the same enforcement + contrast-rejection + metadata behaviour so the
    // live UI preview and the final /generate call never disagree.
    // @see fn_qr_options.php - applyAccessiblePreset()
    // @see handleGenerate() - identical logic, documented in full there
    // ==================================================================
    if (function_exists('applyAccessiblePreset')) {
        $customization = applyAccessiblePreset($customization);
    }

    $accessibleMeta = null;
    if (isset($customization['_accessible_meta']) && is_array($customization['_accessible_meta'])) {
        $accessibleMeta = $customization['_accessible_meta'];
        unset($customization['_accessible_meta']);

        if (isset($accessibleMeta['contrast_level']) && $accessibleMeta['contrast_level'] === 'fail') {
            errorResponse(
                'Accessible preset rejected: the foreground/background contrast ratio ('
                    . $accessibleMeta['contrast_ratio']
                    . ':1) is below the WCAG minimum of 3:1 required for the accessible preset. '
                    . 'Choose a higher-contrast foreground/background colour pair.',
                422,
                'ACCESSIBLE_CONTRAST_TOO_LOW'
            );
            return; // @codeCoverageIgnore - errorResponse exits
        }
    }

    // ==================================================================
    // 🛡️ Step 3b: Reject an unsafe base64 SVG logo (F-024, #52)
    // Mirrors handleGenerate()'s identical check so the live preview and the
    // final /generate call never disagree about a rejected logo.
    // @see fn_qr_logo.php - rejectUnsafeBase64SvgLogo(), screenBase64LogoDataUri()
    // @see handleGenerate() - identical logic, documented in full there
    // ==================================================================
    // 🛂 #208 M2: the same logo checks as /generate (qrUploadedLogoRefusal()),
    //    so the preview and the code agree: LOGO_SVG_REJECTED, LOGO_TOO_LARGE
    //    (decision 0068) or LOGO_NOT_USABLE.
    $logoRefusal = qrUploadedLogoRefusal($customization);
    if ($logoRefusal !== null) {
        errorResponse($logoRefusal['message'], 422, $logoRefusal['errorCode']);
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 4: Validate customization values
    // ==================================================================
    $validationError = validateCustomization($customization);

    if ($validationError !== null) {
        errorResponse($validationError, 400, 'INVALID_CUSTOMIZATION');
        return;
    }

    // ==================================================================
    // 📌 Step 5: Call the core preview function
    // @see fn_qr_generate.php - generatePreview()
    // ==================================================================
    if (!function_exists('generatePreview')) {
        errorResponse(
            'QR code preview service is unavailable. Please try again later.',
            503,
            'SERVICE_UNAVAILABLE'
        );
        return;
    }

    $result = generatePreview($typeName, $inputData, $customization, true);

    // ==================================================================
    // 📌 Step 6: Handle result
    // ==================================================================
    if (!$result['success']) {
        if (isset($result['error'])) {
            $previewError = $result['error'];
        } else {
            $previewError = 'Unknown error.';
        }
        errorResponse(
            'QR code preview failed: ' . $previewError,
            422,
            'GENERATION_FAILED'
        );
        return;
    }

    // ==================================================================
    // 📌 Step 7: Build and send success response
    // ==================================================================
    $responseData = [
        'image'     => $result['data'],
        'mime_type' => $result['mimeType'],
    ];
    // 🔗 Will the real code hold a short link? No link is made for a preview:
    //    with "sample": true the picture holds a sample address of the same
    //    length. Left out while short links are switched off.
    if (isset($result['shortLink'])) {
        $responseData['short_link'] = $result['shortLink'];
    }
    // 🗣️ #212 L4: what the preview could not hold (for example an SVG logo
    //    this server cannot draw into a picture), in plain words.
    if (isset($result['notes']) && is_array($result['notes']) && $result['notes'] !== []) {
        $responseData['notes'] = $result['notes'];
    }

    // ♿ Accessible-preset metadata (E5 / #48) - identical shape to
    // handleGenerate() so the live preview and the final download agree.
    // @see handleGenerate() - full rationale documented there
    if ($accessibleMeta !== null) {
        $responseData['metadata'] = [
            'accessible'                => true,
            'contrast_ratio'            => $accessibleMeta['contrast_ratio'],
            'recommended_print_size_mm' => $accessibleMeta['recommended_print_size_mm'],
        ];

        if (isset($accessibleMeta['contrast_level']) && $accessibleMeta['contrast_level'] === 'warning') {
            $responseData['metadata']['contrast_warning'] =
                'Contrast ratio ' . $accessibleMeta['contrast_ratio']
                . ':1 is below the recommended WCAG AA level of 4.5:1. Consider a higher-contrast '
                . 'colour pair for maximum readability.';
        }
    }

    successResponse($responseData, 'QR code preview generated successfully.');
}

// ==============================================================================
// 📊 handleBarcodeGenerate() - Handle NON-QR barcode generation API request (#69)
// ==============================================================================

/**
 * 📊 Handle a POST /api/v1/barcode request - generate + persist a barcode.
 *
 * Expected request body (JSON):
 *   {
 *       "symbology": "code128",
 *       "data": "HELLO123",
 *       "options": {
 *           "format": "svg",
 *           "scale": 2,
 *           "height": 50,
 *           "show_text": false,
 *           "ecc": null
 *       }
 *   }
 *
 * Mirrors handleGenerate()'s shape: validate the request SHAPE here (missing/
 * too-long fields), then delegate to fn_barcode_generate.php's
 * generateBarcode() for the STRICT per-symbology data validation (check
 * digits, charset, even-length, etc.) and rendering. Any validation OR
 * rendering failure inside generateBarcode() is reported the SAME way
 * buildPayload_*() failures are for QR codes - a generic 422 GENERATION_FAILED
 * carrying the specific reason in the message, not a bespoke error code per
 * symbology (see fn_qr_generate.php's Step 2/handleGenerate()'s Step 6 for the
 * precedent this mirrors).
 *
 * @param array $requestData The parsed JSON request body
 *
 * @return void (sends JSON/XML response and exits)
 *
 * @see fn_barcode_generate.php - generateBarcode()
 * @see fn_response.php - successResponse(), errorResponse()
 */
function handleBarcodeGenerate(array $requestData): void
{
    // 🗄️ "store": false keeps nothing (the same rule as handleGenerate()).
    $store = apiReadStoreOption($requestData);
    if ($store === null) {
        errorResponse('Field "store" must be true or false.', 400, 'INVALID_STORE');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 1: Validate required fields
    // ==================================================================
    if (isset($requestData['symbology'])) {
        $symbology = $requestData['symbology'];
    } else {
        $symbology = '';
    }

    if (!is_string($symbology) || trim($symbology) === '') {
        errorResponse(
            'Missing required field: symbology. Specify the barcode symbology '
            . '(e.g., "code128", "ean13", "datamatrix"). See GET /api/v1/types for the full list.',
            400,
            'MISSING_FIELD'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    $symbology = trim($symbology);

    if (mb_strlen($symbology) > CUERCODE_API_MAX_SYMBOLOGY_LEN) {
        errorResponse(
            'Field "symbology" is too long. Maximum ' . CUERCODE_API_MAX_SYMBOLOGY_LEN . ' characters.',
            400,
            'FIELD_TOO_LONG'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (isset($requestData['data'])) {
        $barcodeData = $requestData['data'];
    } else {
        $barcodeData = null;
    }

    if (!is_string($barcodeData) || trim($barcodeData) === '') {
        errorResponse(
            'Missing required field: data. Provide the content to encode in the barcode.',
            400,
            'MISSING_FIELD'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (mb_strlen($barcodeData) > CUERCODE_API_MAX_INPUT_FIELD_LEN) {
        errorResponse(
            'Field "data" is too long. Maximum ' . CUERCODE_API_MAX_INPUT_FIELD_LEN . ' characters.',
            400,
            'FIELD_TOO_LONG'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🔖 The app's own reference (as handleGenerate()).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $externalRef = appReferenceOrRefuse($requestData, $store, false);

    // 🔁 Step 1b (#236): the app's own label for this request (as
    //    handleGenerate()). The same request again gets the same barcode.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
    $repeat = apiRetryBegin('barcode', $requestData, $store);
    if ($repeat !== null) {
        $responseData              = apiRetryAnswer($repeat, $externalRef !== null);
        $responseData['symbology'] = strtolower($symbology);
        successResponse($responseData, 'This request was already dealt with. Here is the same barcode again; no new one was made.');
        return; // @codeCoverageIgnore - successResponse exits
    }

    // ==================================================================
    // 📌 Step 2: Build options
    // ==================================================================
    if (isset($requestData['options']) && is_array($requestData['options'])) {
        $rawOptions = $requestData['options'];
    } else {
        $rawOptions = [];
    }

    $options = buildBarcodeOptionsFromRequest($rawOptions);

    // ==================================================================
    // 📌 Step 3: Load barcode generation functions (shares
    // loadQRGenerationFunctions() with the QR pipeline - see that
    // function's docblock for why fn_barcode_generate.php is loaded here)
    // ==================================================================
    loadQRGenerationFunctions();

    if (!function_exists('generateBarcode')) {
        errorResponse(
            'Barcode generation service is unavailable. Please try again later.',
            503,
            'SERVICE_UNAVAILABLE'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🗓️ #232: how long to keep it (as handleGenerate()).
    if ($store === false && array_key_exists('keep_days', $requestData)) {
        errorResponse('"keep_days" cannot be used with "store": false, which keeps nothing.', 400, 'KEEP_DAYS_NOT_POSSIBLE');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    $keepDays = apiKeepDaysOrRefuse($requestData);

    // ==================================================================
    // 📌 Step 4: Generate
    // ==================================================================
    $result = generateBarcode($symbology, $barcodeData, $options, $store, $keepDays, $externalRef);

    if (!$result['success']) {
        if (isset($result['error'])) {
            $generationError = $result['error'];
        } else {
            $generationError = 'Unknown error.';
        }
        errorResponse(
            'Barcode generation failed: ' . $generationError,
            422,
            'GENERATION_FAILED'
        );
        return;
    }

    // ==================================================================
    // 📌 Step 5: Build and send success response
    // ==================================================================
    // 🔐 #225: the server could not keep it safely: answered like store=false.
    if (isset($result['stored']) && $result['stored'] === false) {
        $store = false;
    }
    // 🔁 #236: the label, if there is one, now stands for this code.
    apiRetryFinish($store);
    if ($store === false && $externalRef !== null) {
        appReferenceSendNotKept();
        return; // @codeCoverageIgnore - errorResponse exits
    }
    $symbologyKey = strtolower($symbology);

    $responseData = [
        'uuid'         => $result['uuid'],
        'image'        => $result['data'],
        'download_url' => '/api/v1/download/' . $result['uuid'],
        'mime_type'    => $result['mimeType'],
        'format'       => $options['format'],
        'symbology'    => $symbologyKey,
    ];
    // 🗄️ Nothing was kept, so there is no id and no address to give.
    if ($store === false) {
        $responseData['uuid']         = null;
        $responseData['download_url'] = null;
        $responseData['stored']       = false;
    } else {
        $responseData = apiWithKeepUntil($responseData, (string) $result['uuid']);
    }
    if ($externalRef !== null) {
        $responseData['external_ref'] = $externalRef;
    }
    // 🗣️ #225: why nothing was kept, when that was not asked for.
    if (isset($result['notes']) && $result['notes'] !== []) {
        $responseData['notes'] = $result['notes'];
    }

    if (function_exists('logActivity')) {
        $logDetails = [
            'uuid'      => $result['uuid'],
            'symbology' => $symbologyKey,
            'format'    => $options['format'],
            'endpoint'  => 'barcode',
        ];
        // 🗄️ An unkept code has no id, in the log as anywhere else.
        if ($store === false) {
            unset($logDetails['uuid']);
            $logDetails['stored'] = false;
        }
        logActivity(
            'api_barcode_generate',
            'API: Generated ' . strtoupper($options['format']) . ' barcode for symbology: ' . $symbologyKey,
            'qr_code',
            null,
            $logDetails
        );
    }

    successResponse($responseData, 'Barcode generated successfully.');
}

// ==============================================================================
// 👁️ handleBarcodePreview() - Handle barcode preview API request (#69)
// ==============================================================================

/**
 * 👁️ Handle a POST /api/v1/barcode/preview request - a quick, unsaved barcode.
 *
 * Expects the SAME request body shape as handleBarcodeGenerate(). The
 * preview is always SVG (vector - no size/quality trade-off the way a
 * raster PNG preview would have) and is NOT saved to the database or
 * filesystem.
 *
 * @param array $requestData The parsed JSON request body
 *
 * @return void (sends JSON/XML response and exits)
 *
 * @see fn_barcode_generate.php - generateBarcodePreview()
 */
function handleBarcodePreview(array $requestData): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    appReferenceRefuseHere($requestData, 'A preview is not kept, so there would be nothing to find. Leave it out.');

    // ==================================================================
    // 📌 Step 1: Validate required fields (identical to handleBarcodeGenerate())
    // ==================================================================
    if (isset($requestData['symbology'])) {
        $symbology = $requestData['symbology'];
    } else {
        $symbology = '';
    }

    if (!is_string($symbology) || trim($symbology) === '') {
        errorResponse(
            'Missing required field: symbology. Specify the barcode symbology '
            . '(e.g., "code128", "ean13", "datamatrix"). See GET /api/v1/types for the full list.',
            400,
            'MISSING_FIELD'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    $symbology = trim($symbology);

    if (mb_strlen($symbology) > CUERCODE_API_MAX_SYMBOLOGY_LEN) {
        errorResponse(
            'Field "symbology" is too long. Maximum ' . CUERCODE_API_MAX_SYMBOLOGY_LEN . ' characters.',
            400,
            'FIELD_TOO_LONG'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (isset($requestData['data'])) {
        $barcodeData = $requestData['data'];
    } else {
        $barcodeData = null;
    }

    if (!is_string($barcodeData) || trim($barcodeData) === '') {
        errorResponse(
            'Missing required field: data. Provide the content to encode in the barcode.',
            400,
            'MISSING_FIELD'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (mb_strlen($barcodeData) > CUERCODE_API_MAX_INPUT_FIELD_LEN) {
        errorResponse(
            'Field "data" is too long. Maximum ' . CUERCODE_API_MAX_INPUT_FIELD_LEN . ' characters.',
            400,
            'FIELD_TOO_LONG'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 2: Build options + load functions
    // ==================================================================
    if (isset($requestData['options']) && is_array($requestData['options'])) {
        $rawOptions = $requestData['options'];
    } else {
        $rawOptions = [];
    }

    $options = buildBarcodeOptionsFromRequest($rawOptions);

    loadQRGenerationFunctions();

    if (!function_exists('generateBarcodePreview')) {
        errorResponse(
            'Barcode preview service is unavailable. Please try again later.',
            503,
            'SERVICE_UNAVAILABLE'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // ==================================================================
    // 📌 Step 3: Generate the preview
    // ==================================================================
    $result = generateBarcodePreview($symbology, $barcodeData, $options);

    if (!$result['success']) {
        if (isset($result['error'])) {
            $previewError = $result['error'];
        } else {
            $previewError = 'Unknown error.';
        }
        errorResponse(
            'Barcode preview failed: ' . $previewError,
            422,
            'GENERATION_FAILED'
        );
        return;
    }

    // ==================================================================
    // 📌 Step 4: Build and send success response
    // ==================================================================
    $responseData = [
        'image'     => $result['data'],
        'mime_type' => $result['mimeType'],
        'symbology' => strtolower($symbology),
    ];

    successResponse($responseData, 'Barcode preview generated successfully.');
}

// ==============================================================================
// 🔧 buildBarcodeOptionsFromRequest() - Build a sanitised barcode options array
// ==============================================================================

/**
 * 🔧 Build a sanitised options array from a barcode API request's 'options' object.
 *
 * Mirrors buildCustomizationFromRequest()'s "sanitise + clamp to a sane
 * range, never reject a purely numeric/range field" convention (the QR
 * pipeline's 'size' field is clamped the same way, not rejected) - the
 * REJECTING validation this feature promises is reserved for the barcode
 * DATA itself (fn_barcode_generate.php's normalizeBarcodeData(), which
 * throws on an invalid check digit/charset/length), not these rendering
 * knobs.
 *
 * @param array $raw The raw 'options' object from the request
 *
 * @return array Sanitised options array ready for generateBarcode()/generateBarcodePreview()
 *
 * @see fn_barcode_generate.php - renderBarcodeToOutput() (consumes this shape)
 */
function buildBarcodeOptionsFromRequest(array $raw): array
{
    $options = [];

    // 📌 Output format: svg (default) or png. Any other value silently
    // falls back to 'svg', matching buildCustomizationFromRequest()'s
    // "unknown value -> default" convention for 'format'.
    if (isset($raw['format'])) {
        $format = strtolower(trim((string) $raw['format']));
    } else {
        $format = 'svg';
    }
    if ($format === 'svg' || $format === 'png') {
        $options['format'] = $format;
    } else {
        $options['format'] = 'svg';
    }

    // 📌 Module/bar width multiplier (int, 1-10).
    if (isset($raw['scale'])) {
        $scale = (int) $raw['scale'];
    } else {
        $scale = 2;
    }
    $options['scale'] = cuercodeClampInt($scale, 1, 10);

    // 📌 Height: 1D bar height in px (10-300) OR 2D row multiplier (1-10) -
    // renderBarcodeToOutput() applies the category-specific interpretation
    // and default; absent here means "use that function's own default".
    if (isset($raw['height']) && $raw['height'] !== '' && $raw['height'] !== null) {
        $height = (int) $raw['height'];
        $options['height'] = cuercodeClampInt($height, 1, 300);
    }

    // 📌 Render the human-readable payload text below the symbol (bool,
    // 1D symbologies only - a documented no-op for 2D).
    if (isset($raw['show_text'])) {
        $options['show_text'] = (bool) $raw['show_text'];
    } else {
        $options['show_text'] = false;
    }

    // 📌 Error-correction hint: PDF417 level (0-8) / Aztec percentage
    // (1-100) - a documented no-op for every other symbology.
    if (isset($raw['ecc']) && $raw['ecc'] !== '' && $raw['ecc'] !== null) {
        $options['ecc'] = (int) $raw['ecc'];
    }

    return $options;
}

// ==============================================================================
// 🔤 qrCustomizationTypeProblem() - refuse a list or object where text belongs
// ==============================================================================

/**
 * 🔤 The text settings of a "customization" object must not be lists or
 *    objects: the functions that read them would stop with a server error
 *    (500). Checked BEFORE buildCustomizationFromRequest(), on every way in.
 *
 * @param array<string, mixed> $raw The "customization" as sent
 *
 * @return string|null What is wrong, in plain words, or null
 */
function qrCustomizationTypeProblem(array $raw): ?string
{
    // 📌 These are trimmed as text, so must be text.
    foreach (['format', 'ecc', 'frame_style', 'pattern'] as $key) {
        if (isset($raw[$key]) && !is_string($raw[$key])) {
            return 'Invalid "' . $key . '": send it as text.';
        }
    }

    // 📌 These may arrive as a number or true/false (converted safely), but
    //    never as a list or object.
    foreach (['marker_border', 'marker_center', 'fg_color', 'bg_color', 'marker_color', 'frame_color', 'frame_label', 'logo', 'preset', 'pdf_layout'] as $key) {
        if (isset($raw[$key]) && !is_scalar($raw[$key])) {
            return 'Invalid "' . $key . '": send one value, not a list.';
        }
    }

    return null;
}

// ==============================================================================
// 🔧 buildCustomizationFromRequest() - Build customization array from request
// ==============================================================================

/**
 * 📝 The generator page's no-JavaScript form, turned into the API's raw
 *    customisation (#198, #197 L2). PURE.
 *
 * The form's field names are older than the API's, so they are mapped here
 * and then go through qrPrepareCustomization(), the same checks as POST
 * /generate:
 *   output_format -> format       output_size -> size      ecc_level -> ecc
 *   fg_color, bg_color, marker_color, pattern, marker_border, marker_center,
 *   frame_style, frame_label, frame_color, pdf_layout     (same names)
 *   logo (a site logo's number) or an uploaded file       -> logo / logo_data / logo_mime
 *   logo_size -> logo_size_pct    transparent_bg -> transparent
 *   quiet_zone (a tick box: absent = off, when generator_options was sent)
 *   qr_version -> version
 *   preset (a tick box: present = 'accessible')           scan_distance_cm
 *
 * A colour picker always sends a colour, so a corner-marker colour left at
 * the colour the page started with ($startingMarkerColour) means "same as
 * the code colour", as the page says (the script leaves it empty instead).
 *
 * @param array<string, mixed> $post                  The posted fields ($_POST)
 * @param string|null          $uploadBytes           An uploaded logo's bytes, or null for none
 * @param int                  $uploadError           Its UPLOAD_ERR_* code (UPLOAD_ERR_NO_FILE when none)
 * @param string               $startingMarkerColour  The marker colour the page started with
 * @return array{raw: array<string, mixed>, error: string|null}
 * @see https://www.php.net/manual/en/features.file-upload.errors.php
 */
function noScriptGeneratorRawCustomization(array $post, ?string $uploadBytes, int $uploadError, string $startingMarkerColour): array
{
    $raw = [];

    // 🔁 Renamed fields.
    $renamed = [
        'output_format' => 'format',
        'output_size'   => 'size',
        'ecc_level'     => 'ecc',
        'logo_size'     => 'logo_size_pct',
        'qr_version'    => 'version',
    ];
    foreach ($renamed as $formName => $apiName) {
        if (isset($post[$formName]) && is_string($post[$formName]) && trim($post[$formName]) !== '') {
            $raw[$apiName] = trim($post[$formName]);
        }
    }
    // 🔢 The API takes numbers as numbers; "auto" leaves the version unset.
    foreach (['size', 'logo_size_pct'] as $numberField) {
        if (isset($raw[$numberField])) {
            $raw[$numberField] = (int) $raw[$numberField];
        }
    }
    if (isset($raw['version'])) {
        if (ctype_digit($raw['version'])) {
            $raw['version'] = (int) $raw['version'];
        } else {
            unset($raw['version']);
        }
    }

    // 📋 Fields with the same name.
    foreach (['fg_color', 'bg_color', 'pattern', 'marker_border', 'marker_center', 'frame_style', 'frame_label', 'frame_color', 'pdf_layout', 'scan_distance_cm'] as $field) {
        if (isset($post[$field]) && is_string($post[$field]) && trim($post[$field]) !== '') {
            $raw[$field] = trim($post[$field]);
        }
    }

    // 🎨 A marker colour left where the page started follows the code colour.
    if (isset($post['marker_color']) && is_string($post['marker_color'])) {
        $markerColour = trim($post['marker_color']);
        if ($markerColour !== '' && strcasecmp($markerColour, $startingMarkerColour) !== 0) {
            $raw['marker_color'] = $markerColour;
        }
    }

    // ☑️ Tick boxes: a browser sends a tick box only when it is ticked. When
    //    the page's options came with the form (its hidden generator_options
    //    field), a missing one means "off"; otherwise it was simply not sent,
    //    and the API's default stands (the quiet zone stays on).
    if (isset($post['generator_options'])) {
        $raw['transparent'] = isset($post['transparent_bg']);
        $raw['quiet_zone']  = isset($post['quiet_zone']);
    } else {
        if (isset($post['transparent_bg'])) {
            $raw['transparent'] = true;
        }
        if (isset($post['quiet_zone'])) {
            $raw['quiet_zone'] = true;
        }
    }
    if (isset($post['preset'])) {
        $raw['preset'] = 'accessible';
    }

    // 🖼️ A logo: an uploaded file wins over a site logo chosen from the list.
    if ($uploadError !== UPLOAD_ERR_NO_FILE) {
        // 🗣️ #208: the byte limit is said from its one number (fn_qr_logo.php).
        loadQRGenerationFunctions();
        $logoLimitWords = qrPlainBytes(CUERCODE_LOGO_MAX_DECODED_BYTES);
        if ($uploadError !== UPLOAD_ERR_OK || $uploadBytes === null || $uploadBytes === '') {
            return ['raw' => $raw, 'error' => 'The logo could not be uploaded. Choose a picture of at most ' . $logoLimitWords . ' and try again.'];
        }
        $mime = null;
        if (function_exists('detectEmbeddableLogoMime')) {
            $mime = detectEmbeddableLogoMime($uploadBytes);
        }
        if ($mime === null) {
            return ['raw' => $raw, 'error' => 'The logo must be a PNG, JPEG, GIF, WebP or SVG picture.'];
        }
        if (strlen($uploadBytes) > CUERCODE_LOGO_MAX_DECODED_BYTES) {
            return ['raw' => $raw, 'error' => qrLogoTooManyBytesMessage(strlen($uploadBytes))];
        }
        $raw['logo']      = 'upload';
        $raw['logo_data'] = 'data:' . $mime . ';base64,' . base64_encode($uploadBytes);
        $raw['logo_mime'] = $mime;
    } elseif (isset($post['logo']) && is_string($post['logo']) && ctype_digit(trim($post['logo']))) {
        // 📌 A site logo's number (the list, or the script's choice).
        $raw['logo'] = (int) trim($post['logo']);
    } elseif (isset($post['logo']) && is_string($post['logo']) && preg_match('/^emoji:[0-9a-f]{2,8}(-[0-9a-f]{2,8}){0,9}$/', trim($post['logo'])) === 1) {
        // 🙂 An emoji the script chose (the form was sent with JavaScript on).
        $raw['logo'] = trim($post['logo']);
    }

    return ['raw' => $raw, 'error' => null];
}

/**
 * 🧰 Turn a raw customisation (the API's field names) into the checked one
 *    generateQRCode() draws from, or say why it is refused (#197 L2).
 *
 * The SAME steps for POST /generate and for the website's no-JavaScript
 * form (public_html/index.php), so both apply the same rules:
 *   1. buildCustomizationFromRequest() - sensible defaults, clamping;
 *   2. the "Accessible QR" preset (E5 / #48): forces ECC H, the quiet zone
 *      and an automatic version, and refuses colours under 3:1 contrast
 *      (422 ACCESSIBLE_CONTRAST_TOO_LOW);
 *   3. an unsafe base64 SVG logo is refused (422 LOGO_SVG_REJECTED, F-024);
 *   4. validateCustomization() - every value checked (400
 *      INVALID_CUSTOMIZATION).
 * The QR generation functions are loaded first (the preset lives there).
 *
 * @param array<string, mixed> $rawCustomization
 * @return array{customization: array<string, mixed>, accessibleMeta: array<string, mixed>|null, error: string|null, status: int, errorCode: string|null}
 * @see fn_qr_options.php - applyAccessiblePreset()
 * @see fn_qr_logo.php - rejectUnsafeBase64SvgLogo()
 * @see fn_validation.php - validateCustomization()
 */
function qrPrepareCustomization(array $rawCustomization): array
{
    $answer = ['customization' => [], 'accessibleMeta' => null, 'error' => null, 'status' => 200, 'errorCode' => null];

    $typeProblem = qrCustomizationTypeProblem($rawCustomization);
    if ($typeProblem !== null) {
        $answer['error']     = $typeProblem;
        $answer['status']    = 400;
        $answer['errorCode'] = 'INVALID_CUSTOMIZATION';

        return $answer;
    }

    $customization = buildCustomizationFromRequest($rawCustomization);

    // 📌 The preset below lives in fn_qr_options.php, so the QR generation
    //    functions are loaded before it runs (a no-op once loaded).
    // @see fn_qr_payloads.php, fn_qr_options.php, fn_qr_generate.php
    loadQRGenerationFunctions();

    // ♿ The "Accessible QR" preset (E5 / #48): a no-op unless
    //    customization['preset'] === 'accessible'. Under 3:1 contrast is
    //    refused; 3:1 to 4.5:1 goes through with a warning in the metadata.
    if (function_exists('applyAccessiblePreset')) {
        $customization = applyAccessiblePreset($customization);
    }

    if (isset($customization['_accessible_meta']) && is_array($customization['_accessible_meta'])) {
        $answer['accessibleMeta'] = $customization['_accessible_meta'];
        // 🧹 Never let the internal bookkeeping key reach buildQROptions()/
        //    generateQRCode() - it is meaningless to the QR engine.
        unset($customization['_accessible_meta']);

        if (isset($answer['accessibleMeta']['contrast_level']) && $answer['accessibleMeta']['contrast_level'] === 'fail') {
            $answer['error'] = 'Accessible preset rejected: the foreground/background contrast ratio ('
                . $answer['accessibleMeta']['contrast_ratio']
                . ':1) is below the WCAG minimum of 3:1 required for the accessible preset. '
                . 'Choose a higher-contrast foreground/background colour pair.';
            $answer['status']    = 422;
            $answer['errorCode'] = 'ACCESSIBLE_CONTRAST_TOO_LOW';

            return $answer;
        }
    }

    // 🛂 #208 M2: every check on an uploaded logo, in one place
    //    (qrUploadedLogoRefusal(), fn_qr_logo.php): an unsafe SVG (422
    //    LOGO_SVG_REJECTED, F-024 - the real enforcement, never writing
    //    unscreened SVG to disk, is in saveBase64LogoToTemp()); a file over
    //    2 MB or a picture over the pixel limit (422 LOGO_TOO_LARGE,
    //    decision 0068 - the website shrinks it in the browser first); a
    //    damaged picture (422 LOGO_NOT_USABLE). Never a code silently
    //    without its logo.
    $logoRefusal = qrUploadedLogoRefusal($customization);
    if ($logoRefusal !== null) {
        $answer['error']     = $logoRefusal['message'];
        $answer['status']    = 422;
        $answer['errorCode'] = $logoRefusal['errorCode'];

        return $answer;
    }

    // ✅ Every value checked.
    $validationError = validateCustomization($customization);
    if ($validationError !== null) {
        $answer['error']     = $validationError;
        $answer['status']    = 400;
        $answer['errorCode'] = 'INVALID_CUSTOMIZATION';

        return $answer;
    }

    $answer['customization'] = $customization;

    return $answer;
}

/**
 * 🔧 Build a sanitised customization array from API request data
 *
 * Takes the raw customization object from the API request body and
 * produces a clean array with validated types and sensible defaults.
 * Unknown keys are ignored.
 *
 * @param array $raw The raw customization data from the request
 *
 * @return array Sanitised customization array ready for generateQRCode()
 *
 * @see fn_qr_generate.php - generateQRCode()
 * @see fn_qr_options.php - buildQROptions()
 */
function buildCustomizationFromRequest(array $raw): array
{
    // 📌 Build the customization array with defaults
    // Only recognised keys are transferred; unknown keys are discarded
    // to prevent injection of unexpected parameters.
    $customization = [];

    // 📌 Output format (string)
    // Supported: png, jpg, gif, webp, svg, pdf
    if (isset($raw['format'])) {
        $format = strtolower(trim($raw['format']));
    } else {
        $format = 'png';
    }
    $validFormats = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'pdf'];
    if (in_array($format, $validFormats, true)) {
        $customization['format'] = $format;
    } else {
        $customization['format'] = 'png';
    }

    // 📌 Target size in pixels (int, 100-4000)
    if (isset($raw['size'])) {
        $size = (int) $raw['size'];
    } else {
        $size = 800;
    }
    $customization['size'] = cuercodeClampInt($size, 100, 4000);

    // 📌 Error correction level (string: L, M, Q, H)
    if (isset($raw['ecc'])) {
        $ecc = strtoupper(trim($raw['ecc']));
    } else {
        $ecc = 'M';
    }
    $validEcc = ['L', 'M', 'Q', 'H'];
    if (in_array($ecc, $validEcc, true)) {
        $customization['ecc'] = $ecc;
    } else {
        $customization['ecc'] = 'M';
    }

    // 📌 Foreground colour (hex string)
    if (isset($raw['fg_color'])) {
        $customization['fg_color'] = $raw['fg_color'];
    } else {
        $customization['fg_color'] = '#000000';
    }

    // 📌 Background colour (hex string)
    if (isset($raw['bg_color'])) {
        $customization['bg_color'] = $raw['bg_color'];
    } else {
        $customization['bg_color'] = '#ffffff';
    }

    // 📌 Marker (finder pattern) colour (hex string, optional)
    if (isset($raw['marker_color']) && $raw['marker_color'] !== '') {
        $customization['marker_color'] = $raw['marker_color'];
    }

    // 📌 Module pattern/shape (string)
    if (isset($raw['pattern'])) {
        $pattern = strtolower(trim($raw['pattern']));
    } else {
        $pattern = 'square';
    }
    $validPatterns = ['square', 'round', 'dot'];
    if (in_array($pattern, $validPatterns, true)) {
        $customization['pattern'] = $pattern;
    } else {
        $customization['pattern'] = 'square';
    }

    // 📌 Marker (finder pattern) OUTER BORDER shape (string)
    // 🔧 PARITY (api-has-ui-missing): the UI exposes a finder-pattern outer
    //    border shape selector (#opt-marker-border) but the API previously
    //    dropped the value. We now accept + allowlist it so the API is a strict
    //    superset of the UI. Allowlist mirrors index.php: square|round|circle|
    //    extra-rounded. Unknown values fall back to the 'square' default rather
    //    than passing an untyped string through to the engine.
    if (isset($raw['marker_border'])) {
        $markerBorder = strtolower(trim((string) $raw['marker_border']));
    } else {
        $markerBorder = 'square';
    }
    $validMarkerBorders = ['square', 'round', 'circle', 'extra-rounded'];
    if (in_array($markerBorder, $validMarkerBorders, true)) {
        $customization['marker_border'] = $markerBorder;
    } else {
        $customization['marker_border'] = 'square';
    }

    // 📌 Marker (finder pattern) CENTER DOT shape (string)
    // 🔧 PARITY (api-has-ui-missing): the UI exposes a finder-pattern centre dot
    //    shape selector (#opt-marker-center); the API previously dropped it.
    //    Allowlist mirrors index.php: square|round|circle|diamond. Unknown ->
    //    'square'.
    if (isset($raw['marker_center'])) {
        $markerCenter = strtolower(trim((string) $raw['marker_center']));
    } else {
        $markerCenter = 'square';
    }
    $validMarkerCenters = ['square', 'round', 'circle', 'diamond'];
    if (in_array($markerCenter, $validMarkerCenters, true)) {
        $customization['marker_center'] = $markerCenter;
    } else {
        $customization['marker_center'] = 'square';
    }

    // 📌 Logo (mixed: int ID, string path, 'upload', or null)
    if (isset($raw['logo']) && $raw['logo'] !== '' && $raw['logo'] !== null) {
        $customization['logo'] = $raw['logo'];
    }

    // 📌 Custom logo upload data (base64 data URI) + its MIME type
    // 🔧 PARITY (api-has-ui-missing): when the UI uploads a custom logo it sends
    //    logo='upload' plus logo_data (a data:image/...;base64,... URI) and
    //    logo_mime. The generation pipeline resolves a logo via getLogoPath(),
    //    which understands a base64 data URI directly but NOT the sentinel
    //    string 'upload'. So when logo === 'upload' we substitute the data URI
    //    as the effective logo value (after a strict shape + MIME check), making
    //    the API accept the exact payload the UI emits.
    // @see fn_qr_logo.php - getLogoPath() / saveBase64LogoToTemp()
    // @see cuercode-generator.js - collectCustomization() (logo_data / logo_mime)
    $logoData = null;
    if (isset($raw['logo_data']) && is_string($raw['logo_data'])) {
        $logoDataCandidate = trim($raw['logo_data']);
        // 🔒 Only accept a well-formed image data URI; anything else is dropped
        //    rather than handed to the decoder. saveBase64LogoToTemp() applies
        //    the F-005 size/pixel caps after this point.
        if ($logoDataCandidate !== ''
            && preg_match('#^data:image/[a-zA-Z0-9.+-]+;base64,#', $logoDataCandidate) === 1
        ) {
            $logoData = $logoDataCandidate;
            $customization['logo_data'] = $logoDataCandidate;
        } elseif (stripos($logoDataCandidate, 'data:') === 0) {
            // 🗣️ Round twenty, L1 (#208): any other data address is kept
            //    (never drawn: it is not made the logo) only so that
            //    qrUploadedLogoRefusal() refuses it in plain words - it used
            //    to be dropped here, giving a code with no logo and no word.
            $customization['logo_data'] = $logoDataCandidate;
        }
    }

    // 📌 Logo MIME type (string, allowlisted image/* types)
    if (isset($raw['logo_mime']) && is_string($raw['logo_mime'])) {
        $logoMime = strtolower(trim($raw['logo_mime']));
        $validLogoMimes = [
            'image/png',
            'image/jpeg',
            'image/jpg',
            'image/gif',
            'image/webp',
            'image/svg+xml',
        ];
        if (in_array($logoMime, $validLogoMimes, true)) {
            $customization['logo_mime'] = $logoMime;
        }
    }

    // 📌 Resolve the 'upload' sentinel to the actual base64 data URI so the
    //    downstream getLogoPath() can decode it. If logo='upload' but no valid
    //    logo_data was supplied, drop the logo entirely (an 'upload' string on
    //    its own is meaningless to the engine and would resolve to null).
    if (isset($customization['logo'])
        && is_string($customization['logo'])
        && strtolower(trim($customization['logo'])) === 'upload'
    ) {
        if ($logoData !== null) {
            $customization['logo'] = $logoData;
        } else {
            unset($customization['logo']);
        }
    }

    // 📌 Logo size percentage (int, 5-40 to match overlayLogoOnRaster + UI)
    // 🔧 Lower bound aligned to 5 (was 10) so it matches the engine clamp in
    //    fn_qr_logo.php / fn_qr_options.php and the contract (5-40).
    if (isset($raw['logo_size_pct'])) {
        $logoSizePct = (int) $raw['logo_size_pct'];
        $customization['logo_size_pct'] = cuercodeClampInt($logoSizePct, 5, 40);
    }

    // 📌 Frame style (string)
    if (isset($raw['frame_style']) && $raw['frame_style'] !== '') {
        $customization['frame_style'] = strtolower(trim($raw['frame_style']));
    }

    // 📌 Frame label text (string)
    if (isset($raw['frame_label']) && $raw['frame_label'] !== '') {
        $customization['frame_label'] = $raw['frame_label'];
    }

    // 📌 Frame colour (hex string)
    if (isset($raw['frame_color']) && $raw['frame_color'] !== '') {
        $customization['frame_color'] = $raw['frame_color'];
    }

    // 📌 Transparent background (bool)
    if (isset($raw['transparent'])) {
        $customization['transparent'] = (bool) $raw['transparent'];
    } else {
        $customization['transparent'] = false;
    }

    // 📌 Quiet zone toggle (bool, default true)
    // 🔧 PARITY (api-has-ui-missing): the UI sends quiet_zone (a checkbox,
    //    checked by default) but the API previously dropped it. We now accept +
    //    type-coerce it to a bool. buildQROptions() maps it to the chillerlan
    //    addQuietzone option so disabling the quiet zone in the UI takes effect
    //    through the API too. Default true mirrors both the UI default-checked
    //    state and the library default ($addQuietzone = true).
    // @see fn_qr_options.php - buildQROptions() (addQuietzone mapping)
    // @see cuercode-generator.js - collectCustomization() (quiet_zone)
    if (isset($raw['quiet_zone'])) {
        $customization['quiet_zone'] = (bool) $raw['quiet_zone'];
    } else {
        $customization['quiet_zone'] = true;
    }

    // 📌 QR code version (int 1-40, or 'auto'/absent => library auto-select)
    // 🔧 B-055 (ProjectBrief §4.5 — version/precision selection): the openapi
    //    spec documents an optional 'version' customisation param; we now accept
    //    it for real so the doc matches the impl (cycle-9 doc-vs-impl mismatch).
    //    Behaviour:
    //      - absent           => key omitted => buildQROptions() leaves the
    //                            library default (Version::AUTO) so the smallest
    //                            version that fits the payload at the chosen ECC
    //                            level is chosen automatically.
    //      - 'auto' (string)  => same as absent (explicit auto request).
    //      - integer 1..40    => coerced to int and passed through; buildQROptions()
    //                            sets QROptions->version to pin the module grid.
    //    Any out-of-range integer or non-numeric/non-'auto' value is treated as a
    //    hard validation error (surfaced by validateCustomization()), rather than
    //    being silently coerced — a caller asking for version 99 should be told
    //    it is invalid, not quietly given an auto-sized code. We store a sentinel
    //    so validateCustomization() can distinguish "absent/auto" (fine) from
    //    "present but invalid" (rejected).
    // @see fn_qr_options.php - buildQROptions() (version mapping)
    // @see web/CueRCode.net/_libraries/chillerlan/php-qrcode/src/Common/Version.php (AUTO = -1)
    if (isset($raw['version'])) {
        $versionRaw = $raw['version'];

        // 📌 Normalise an 'auto' string (any case / whitespace) to "no pin".
        if (is_string($versionRaw) && strtolower(trim($versionRaw)) === 'auto') {
            // 🟢 Explicit auto => leave the key unset (library auto-selects).
            $versionResolved = null;
        } elseif (is_int($versionRaw) || (is_string($versionRaw) && preg_match('/^-?\d+$/', trim($versionRaw)) === 1)) {
            // 🔢 An integer (or a clean integer string from JSON/form). Coerce to
            //    int; range is validated by validateCustomization() so an out-of
            //    -range value becomes a 400 rather than a clamp.
            $versionResolved = (int) $versionRaw;
        } else {
            // ❌ Neither 'auto' nor an integer — record it verbatim so
            //    validateCustomization() rejects it (no untyped pass-through).
            $versionResolved = $versionRaw;
        }

        if ($versionResolved !== null) {
            $customization['version'] = $versionResolved;
        }
    }

    // 📌 Gradient (array, SVG only)
    if (isset($raw['gradient']) && is_array($raw['gradient'])) {
        $customization['gradient'] = $raw['gradient'];
    }

    // 📌 Accessibility preset (string enum: none, accessible) - E5 (#48)
    // 🔧 PARITY: the UI's "Accessible QR" toggle sends preset=accessible; the
    //    API accepts + allowlists it so it is a strict superset of the UI.
    //    'none' (the default) preserves EXACTLY today's behaviour - the value
    //    is only ever inspected by applyAccessiblePreset() (fn_qr_options.php),
    //    which is a complete no-op for anything other than 'accessible'.
    // @see fn_qr_options.php - applyAccessiblePreset()
    // @see cuercode-generator.js - collectCustomization() (preset)
    if (isset($raw['preset'])) {
        $preset = strtolower(trim((string) $raw['preset']));
    } else {
        $preset = 'none';
    }
    $validPresets = ['none', 'accessible'];
    if (in_array($preset, $validPresets, true)) {
        $customization['preset'] = $preset;
    } else {
        $customization['preset'] = 'none';
    }

    // 📌 Intended scan distance in centimetres (int, optional) - E5 (#48)
    // 🔧 Used only to compute the physical print-size recommendation (the
    //    10:1 rule, @see qrRecommendedPrintSizeMm()). Absent/blank means "no
    //    recommendation requested". Clamped to a sane positive range (1cm to
    //    100m) - a defensive bound, not a UX limit; the calculator itself
    //    still applies its own 20mm floor at the small end.
    // @see fn_qr_options.php - qrRecommendedPrintSizeMm(), applyAccessiblePreset()
    // @see cuercode-generator.js - collectCustomization() (scan_distance_cm)
    if (isset($raw['scan_distance_cm']) && $raw['scan_distance_cm'] !== '' && $raw['scan_distance_cm'] !== null) {
        $scanDistanceCm = (int) $raw['scan_distance_cm'];
        $customization['scan_distance_cm'] = cuercodeClampInt($scanDistanceCm, 1, 10000);
    }

    // 📌 PDF print layout (string enum) - E5 (#49). Only meaningful when
    //    format=pdf; harmless/ignored for any other format.
    //    'standard' (default) is the code alone, as previewed (#195 M3) -
    //    fn_qr_generate.php only calls into fn_qr_accessible_pdf.php for any
    //    OTHER value. Kept as an inline allowlist (not a call into
    //    fn_qr_accessible_pdf.php's own normalisePdfLayout()) because this
    //    function can run BEFORE loadQRGenerationFunctions() has loaded that
    //    file (@see handleGenerate() Step 2 vs Step 3 ordering).
    // @see fn_qr_accessible_pdf.php - pdfLayoutOptions(), renderAccessiblePdfLayout()
    // @see cuercode-generator.js - collectCustomization() (pdf_layout)
    if (isset($raw['pdf_layout'])) {
        $pdfLayout = strtolower(trim((string) $raw['pdf_layout']));
    } else {
        $pdfLayout = 'standard';
    }
    $validPdfLayouts = ['standard', 'accessible_caption', 'tactile', 'avery_5160', 'avery_l7160'];
    if (in_array($pdfLayout, $validPdfLayouts, true)) {
        $customization['pdf_layout'] = $pdfLayout;
    } else {
        $customization['pdf_layout'] = 'standard';
    }

    return $customization;
}

// ==============================================================================
// ✅ validateCustomization() - Validate customization values
// ==============================================================================

/**
 * ✅ Validate customization values for correctness
 *
 * Checks that colour values are valid hex codes and other parameters
 * are within acceptable ranges. Returns null if all values are valid,
 * or a string error message describing the first validation failure.
 *
 * 🔤 #206 L2: the message is PLAIN TEXT (it used to be HTML-escaped here,
 *    and every place that shows it escapes it again, so a visitor saw
 *    "&amp;quot;"). Whoever shows it escapes it: the website pages with
 *    htmlspecialchars(), the page scripts with .text(), the API as JSON/XML.
 *
 * @param array $customization The sanitised customization array
 *
 * @return string|null Null if valid, or an error message string
 *
 * @see fn_validation.php - validateColor()
 */
function validateCustomization(array $customization): ?string
{
    // 🫥 #195 L2: an 8-digit colour can be see-through. The SVG writer uses
    //    it as given, so a see-through code colour drew an invisible code
    //    that passed every contrast rule (the raster writers drop that part).
    //    Only fully solid colours are accepted for the code, its corner
    //    markers, its background and its frame; a see-through background is
    //    its own choice ("transparent").
    foreach (['fg_color' => 'foreground', 'bg_color' => 'background', 'marker_color' => 'marker', 'frame_color' => 'frame'] as $colourKey => $colourName) {
        if (isset($customization[$colourKey]) && is_string($customization[$colourKey]) && qrColourIsSeeThrough($customization[$colourKey])) {
            return 'Invalid ' . $colourName . ' colour: '
                . $customization[$colourKey]
                . '. See-through colours can make the code invisible, so use a solid colour (for example #000000)'
                . ', or the transparent background option.';
        }
    }

    // 📌 Validate foreground colour
    if (isset($customization['fg_color']) && $customization['fg_color'] !== '') {
        if (function_exists('validateColor') && !validateColor($customization['fg_color'])) {
            return 'Invalid foreground colour: '
                . $customization['fg_color']
                . '. Must be a valid hex colour code (e.g., #000000).';
        }
    }

    // 📌 Validate background colour
    if (isset($customization['bg_color']) && $customization['bg_color'] !== '') {
        if (function_exists('validateColor') && !validateColor($customization['bg_color'])) {
            return 'Invalid background colour: '
                . $customization['bg_color']
                . '. Must be a valid hex colour code (e.g., #ffffff).';
        }
    }

    // 📌 Validate marker colour (if provided)
    if (isset($customization['marker_color']) && $customization['marker_color'] !== '') {
        if (function_exists('validateColor') && !validateColor($customization['marker_color'])) {
            return 'Invalid marker colour: '
                . $customization['marker_color']
                . '. Must be a valid hex colour code.';
        }
    }

    // 📌 Validate frame colour (if provided)
    if (isset($customization['frame_color']) && $customization['frame_color'] !== '') {
        if (function_exists('validateColor') && !validateColor($customization['frame_color'])) {
            return 'Invalid frame colour: '
                . $customization['frame_color']
                . '. Must be a valid hex colour code.';
        }
    }

    // 📌 Validate size range
    if (isset($customization['size'])) {
        $size = $customization['size'];
    } else {
        $size = 800;
    }
    if ($size < 100 || $size > 4000) {
        return 'Invalid size: ' . (int) $size
            . '. Must be between 100 and 4000 pixels.';
    }

    // 📌 Validate QR version (B-055). Only present when the caller pinned a
    //    version (absent/'auto' was normalised away in buildCustomizationFromRequest()).
    //    A present value MUST be an integer in 1..40; anything else is a 400.
    // @see buildCustomizationFromRequest() - 'version' handling
    if (isset($customization['version'])) {
        $version = $customization['version'];
        if (!is_int($version) || $version < 1 || $version > 40) {
            if (is_scalar($version)) {
                $versionDisplay = (string) $version;
            } else {
                $versionDisplay = gettype($version);
            }
            return 'Invalid version: '
                . $versionDisplay
                . '. Must be an integer between 1 and 40, or "auto".';
        }
    }

    // ✅ All validations passed
    return null;
}

/**
 * 🫥 Is this an 8-digit colour (#rrggbbaa) with a see-through part, that is
 *    any alpha other than ff (#195 L2)? PURE.
 *
 * @param string $hex
 * @return bool
 */
function qrColourIsSeeThrough(string $hex): bool
{
    $hex = trim($hex);

    return preg_match('/^#[0-9a-fA-F]{8}$/', $hex) === 1 && strtolower(substr($hex, 7, 2)) !== 'ff';
}

// ==============================================================================
// 📦 loadQRGenerationFunctions() - Load QR generation function files
// ==============================================================================

/**
 * 📦 Load the QR code generation function files
 *
 * Loads the QR generation function files that are not included by
 * the bootstrap (they are only needed for QR generation operations):
 *   - fn_qr_payloads.php        (payload builders)
 *   - fn_qr_options.php         (options/customization mapping)
 *   - fn_qr_accessible_pdf.php  (Braille/tactile/Avery PDF print layouts - E5/#49)
 *   - fn_qr_generate.php        (main generation orchestrator)
 *   - fn_qr_logo.php            (logo overlay functions)
 *   - fn_qr_frames.php          (frame rendering functions)
 *   - fn_barcode_generate.php   (non-QR 1D/2D barcode generation - #69; reuses
 *                                fn_qr_generate.php's saveQRCodeRecord()/
 *                                saveQRToFile()/updateQRCodeFilePath()/
 *                                generateUUIDv4() helpers, so it is loaded
 *                                here alongside them rather than lazily)
 *
 * Uses require_once so multiple calls are safe.
 *
 * @return void
 *
 * @see https://www.php.net/manual/en/function.require-once.php
 */
function loadQRGenerationFunctions(): void
{
    // 📌 Determine the functions directory path
    // @see bootstrap.php - CUERCODE_FUNCTIONS_DIR constant
    $functionsDir = '';

    if (defined('CUERCODE_FUNCTIONS_DIR')) {
        $functionsDir = CUERCODE_FUNCTIONS_DIR;
    } else {
        // 📌 Fallback: determine path relative to this file
        $functionsDir = dirname(__FILE__) . DIRECTORY_SEPARATOR;
    }

    // 📌 Load each QR generation file
    // @see https://www.php.net/manual/en/function.require-once.php
    $qrFiles = [
        'fn_qr_payloads.php',
        'fn_qr_options.php',
        'fn_qr_accessible_pdf.php',
        'fn_qr_generate.php',
        'fn_qr_logo.php',
        'fn_qr_frames.php',
        'fn_barcode_generate.php',
    ];

    foreach ($qrFiles as $qrFile) {
        $filePath = $functionsDir . $qrFile;
        if (file_exists($filePath)) {
            require_once $filePath;
        }
    }
}
