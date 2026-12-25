<?php
/**
 * ==============================================================================
 * 🏠 CueRCode - Main QR Code Generator Page
 * ==============================================================================
 *
 * Path: public_html/index.php
 *
 * The primary page for the CueRCode service. Provides a responsive two-column
 * layout with QR type selection, dynamic content form, customization tabs
 * (Colors, Design, Logo, Frame, Options), and a live AJAX preview panel.
 *
 * Layout:
 *   Desktop (lg+): Two columns - left (form/customization), right (preview)
 *   Tablet/Mobile:  Stacked - form first, preview below
 *
 * JavaScript Enhancement:
 *   With JS: AJAX live preview, dynamic form fields, interactive customization
 *   Without JS: Standard form POST, server-side generation, result page
 *
 * @package     CueRCode
 * @subpackage  Pages
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 1
 * @see         https://getbootstrap.com/docs/5.3/layout/grid/
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
// @see https://www.php.net/manual/en/function.require-once.php
// ==============================================================================

require_once __DIR__ . '/../_includes/bootstrap.php';

// ==============================================================================
// 📦 Load QR Code Generation Functions
// ==============================================================================
// These are loaded separately from bootstrap.php as they are page-specific.
// @see fn_qr_payloads.php, fn_qr_options.php, fn_qr_generate.php, etc.
// ==============================================================================

$qrFunctionFiles = [
    'fn_qr_payloads.php',
    'fn_qr_options.php',
    'fn_qr_accessible_pdf.php',
    'fn_qr_generate.php',
    'fn_qr_logo.php',
    'fn_qr_frames.php',
    // 🔳 #194: the solid corner markers (and the note about them below).
    'fn_qr_finder_shapes.php',
    // 🧰 #198 / #197 L2: the no-JavaScript form is checked by the same steps
    //    as POST /generate (qrPrepareCustomization()).
    'fn_api_generate.php',
];

foreach ($qrFunctionFiles as $qrFile) {
    $qrFilePath = CUERCODE_FUNCTIONS_DIR . $qrFile;
    if (file_exists($qrFilePath)) {
        require_once $qrFilePath;
    }
}

// ==============================================================================
// 📊 Fetch QR Code Types from Database
// ==============================================================================
// Load all active QR types with their form field schemas for the type selector
// and JavaScript dynamic form rendering.
// @see https://www.php.net/manual/en/mysqli-result.fetch-all.php
// ==============================================================================

$qrTypes = [];

try {
    $stmt = dbQuery(
        "SELECT `typeID`, `typeName`, `typeLabel`, `typeIcon`, `typeDescription`, "
        . "`typeCategory`, `payloadTemplate`, `formFieldsJSON`, `sortOrder` "
        . "FROM `tblQRCodeTypes` WHERE `isActive` = 1 ORDER BY `sortOrder` ASC"
    );
    $result = $stmt->get_result();
    $qrTypes = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (\Throwable $e) {
    // ⚠️ Failed to load QR types - log error, continue with empty array
    if (function_exists('logError')) {
        logError('error', 'Failed to load QR code types', $e->getMessage());
    }
}

// ==============================================================================
// 🖼️ Fetch Predefined Logos from Database
// ==============================================================================

$predefinedLogos = [];

try {
    $stmt = dbQuery(
        "SELECT `logoID`, `logoName`, `logoLabel`, `logoFileName`, `logoCategory`, `sortOrder` "
        . "FROM `tblPredefinedLogos` WHERE `isActive` = 1 ORDER BY `sortOrder` ASC"
    );
    $result = $stmt->get_result();
    $predefinedLogos = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (\Throwable $e) {
    if (function_exists('logError')) {
        logError('warning', 'Failed to load predefined logos', $e->getMessage());
    }
}

// ==============================================================================
// 🙂 Load the Emoji Centre-Icon Index (Issue #67)
// ==============================================================================
// Filesystem-indexed, NOT database-backed (see tools/emoji_index.php's own
// doc block for the full rationale) - a small, curated STARTER set (~400
// emoji) vendored under public_html/assets/img/emoji/. Read directly rather
// than via an internal HTTP round-trip, mirroring how $predefinedLogos above
// is fetched once, server-side, for this same page render.
// @see https://www.php.net/manual/en/function.json-decode.php
// ==============================================================================

$emojiIndex  = [];
$emojiGroups = [];

$emojiIndexPath = CUERCODE_SITE_ROOT
    . 'public_html' . DIRECTORY_SEPARATOR
    . 'assets' . DIRECTORY_SEPARATOR
    . 'img' . DIRECTORY_SEPARATOR
    . 'emoji' . DIRECTORY_SEPARATOR
    . 'emoji-index.json';

if (is_file($emojiIndexPath)) {
    try {
        $emojiIndexRaw = file_get_contents($emojiIndexPath);

        if ($emojiIndexRaw !== false) {
            $emojiIndexData = json_decode($emojiIndexRaw, true);

            if (is_array($emojiIndexData)
                && isset($emojiIndexData['emoji'])
                && is_array($emojiIndexData['emoji'])
            ) {
                $emojiIndex = $emojiIndexData['emoji'];
            }

            if (is_array($emojiIndexData)
                && isset($emojiIndexData['groups'])
                && is_array($emojiIndexData['groups'])
            ) {
                $emojiGroups = $emojiIndexData['groups'];
            }
        }
    } catch (\Throwable $e) {
        // ⚠️ Failed to load/parse the emoji index - fail-soft: the picker
        //    simply renders empty (Logo tab still fully usable via upload
        //    or a predefined logo), never a fatal page error.
        if (function_exists('logError')) {
            logError('warning', 'Failed to load emoji index', $e->getMessage());
        }
    }
}

// ==============================================================================
// ⚙️ Load Default Settings
// ==============================================================================

if (function_exists('getConfig')) {
    $defaultSize = (int) getConfig('default_qr_size', 800);
} else {
    $defaultSize = 800;
}

if (function_exists('getConfig')) {
    $defaultEcc = getConfig('default_qr_ecc', 'H');
} else {
    $defaultEcc = 'H';
}

if (function_exists('getConfig')) {
    $defaultFormat = getConfig('default_qr_format', 'png');
} else {
    $defaultFormat = 'png';
}

if (function_exists('getConfig')) {
    $defaultFgColor = getConfig('default_fg_color', '#000000');
} else {
    $defaultFgColor = '#000000';
}

if (function_exists('getConfig')) {
    $defaultBgColor = getConfig('default_bg_color', '#ffffff');
} else {
    $defaultBgColor = '#ffffff';
}

if (function_exists('getConfig')) {
    $defaultTransparent = (bool) getConfig('default_transparent_bg', false);
} else {
    $defaultTransparent = false;
}

if (function_exists('getConfig')) {
    $defaultPattern = getConfig('default_pattern', 'square');
} else {
    $defaultPattern = 'square';
}

if (function_exists('getConfig')) {
    $defaultMarkerBorder = getConfig('default_marker_border', 'square');
} else {
    $defaultMarkerBorder = 'square';
}

if (function_exists('getConfig')) {
    $defaultMarkerCenter = getConfig('default_marker_center', 'square');
} else {
    $defaultMarkerCenter = 'square';
}

if (function_exists('getConfig')) {
    $defaultFrameStyle = getConfig('default_frame_style', 'none');
} else {
    $defaultFrameStyle = 'none';
}

if (function_exists('getConfig')) {
    $defaultLogoSize = (int) getConfig('default_logo_size', 20);
} else {
    $defaultLogoSize = 20;
}

if (function_exists('getConfig')) {
    $defaultMaxSize = (int) getConfig('max_qr_size', 4000);
} else {
    $defaultMaxSize = 4000;
}

if (function_exists('getConfig')) {
    $defaultMaxLogoSize = (int) getConfig('max_logo_upload_size', 5242880);
} else {
    $defaultMaxLogoSize = 5242880;
}
// 📏 #198: never offer more than the logo code accepts (2 MB,
//    CUERCODE_LOGO_MAX_DECODED_BYTES): a larger picture was dropped without a word.
if (defined('CUERCODE_LOGO_MAX_DECODED_BYTES') && $defaultMaxLogoSize > CUERCODE_LOGO_MAX_DECODED_BYTES) {
    $defaultMaxLogoSize = CUERCODE_LOGO_MAX_DECODED_BYTES;
}

// 📐 Decision 0070 (#207): the largest PNG, JPEG, GIF or WebP code (a Global
//    Admin setting, 3000 by default); SVG and PDF keep max_size. The script
//    moves the slider's top when the format changes; the server draws a
//    larger picture at the cap and says so (fn_qr_limits.php).
if (function_exists('qrPictureMaxSize')) {
    $defaultMaxPictureSize = min($defaultMaxSize, qrPictureMaxSize());
} else {
    $defaultMaxPictureSize = $defaultMaxSize;
}

// 📏 Decision 0068: the most pixels a logo picture may have on its longer
//    side (a Global Admin setting, 2000 by default). The page's script makes
//    a larger picture smaller before sending; without JavaScript it is refused.
if (function_exists('qrLogoMaxSide')) {
    $defaultMaxLogoSide = qrLogoMaxSide();
} else {
    $defaultMaxLogoSide = 2000;
}

$defaults = [
    'size'           => $defaultSize,
    'ecc'            => $defaultEcc,
    'format'         => $defaultFormat,
    'fg_color'       => $defaultFgColor,
    'bg_color'       => $defaultBgColor,
    'transparent'    => $defaultTransparent,
    'pattern'        => $defaultPattern,
    'marker_border'  => $defaultMarkerBorder,
    'marker_center'  => $defaultMarkerCenter,
    'frame_style'    => $defaultFrameStyle,
    'logo_size'      => $defaultLogoSize,
    'max_size'       => $defaultMaxSize,
    'max_picture_size' => $defaultMaxPictureSize,
    'max_logo_size'  => $defaultMaxLogoSize,
    'max_logo_side'  => $defaultMaxLogoSide,
];

// ==============================================================================
// 📤 Handle Non-JS Form POST (Graceful Degradation)
// ==============================================================================

$generatedResult = null;
// ♿ #198: the Accessible QR checks for the no-JavaScript result (null when not used).
$noScriptAccessibleMeta = null;

// 📦 #206 L2: a form bigger than the server takes (post_max_size, for
//    example a very large logo) arrives with NOTHING in it. That used to show
//    no answer at all; now the visitor is told why.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 0) {
    http_response_code(413);
    // 🗣️ #208: the limit in the words of its one number (never a second "2 MB").
    $generatedResult = ['success' => false, 'error' => 'What you sent was too large for the server. Choose a logo of at most ' . qrPlainBytes(CUERCODE_LOGO_MAX_DECODED_BYTES) . ' and try again.'];
}

// 📤 #206 L2: any posted form is answered (a missing type means a web address,
//    as before); it used to need a type, and gave no answer without one.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST)) {
    // 🛡️ Validate CSRF token
    if (isset($_POST['csrf_token'])) {
        $csrfTokenValue = $_POST['csrf_token'];
    } else {
        $csrfTokenValue = '';
    }
    if (function_exists('validateCSRFToken')) {
        $csrfValid = validateCSRFToken($csrfTokenValue);
    } else {
        $csrfValid = true;
    }

    if (!$csrfValid) {
        // 🛡️ #206 L2: an out-of-date or missing form token used to give no
        //    answer at all.
        http_response_code(400);
        $generatedResult = ['success' => false, 'error' => 'This page was open for too long, so the form could not be sent safely. Please make your choices again and press "Make my QR code".'];
    } else {
        $postType = 'url';
        if (isset($_POST['qr_type']) && is_string($_POST['qr_type']) && trim($_POST['qr_type']) !== '') {
            $postType = trim($_POST['qr_type']);
        }

        // 📌 Collect input data from POST (all fields except the options)
        $internalFields = [
            'qr_type', 'csrf_token', 'output_format', 'output_size',
            'ecc_level', 'fg_color', 'bg_color', 'marker_color',
            'pattern', 'marker_border', 'marker_center', 'logo',
            'logo_upload', 'logo_size', 'frame_style', 'frame_label',
            'frame_color', 'transparent_bg', 'pdf_layout', 'quiet_zone',
            'qr_version', 'preset', 'scan_distance_cm', 'generator_options',
        ];

        $inputData = [];
        foreach ($_POST as $key => $value) {
            if (!in_array($key, $internalFields, true)) {
                $inputData[$key] = $value;
            }
        }

        // 🖼️ #198: an uploaded logo (only a real upload is read).
        // @see https://www.php.net/manual/en/function.is-uploaded-file.php
        $noScriptUploadError = UPLOAD_ERR_NO_FILE;
        $noScriptUploadBytes = null;
        if (isset($_FILES['logo_upload']) && is_array($_FILES['logo_upload']) && isset($_FILES['logo_upload']['error']) && is_int($_FILES['logo_upload']['error'])) {
            $noScriptUploadError = $_FILES['logo_upload']['error'];
            if ($noScriptUploadError === UPLOAD_ERR_OK && isset($_FILES['logo_upload']['tmp_name']) && is_string($_FILES['logo_upload']['tmp_name']) && is_uploaded_file($_FILES['logo_upload']['tmp_name'])) {
                $noScriptUploadRead = file_get_contents($_FILES['logo_upload']['tmp_name']);
                if (is_string($noScriptUploadRead)) {
                    $noScriptUploadBytes = $noScriptUploadRead;
                }
            }
        }

        // 🚦 #206 M3: the same allowance as the generator's script calls
        //    (per minute and per day, per visitor address), counted in the
        //    same log - turning JavaScript off gives no extra codes.
        //    (fn_api_auth.php loads getClientIP() itself.)
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';
        $noScriptRate = generatorFormRateCheck(getClientIP());

        // 🧰 #198 / #197 L2: every option on the form, mapped to the API's
        //    names and checked by exactly the same steps as POST /generate.
        $noScriptForm = noScriptGeneratorRawCustomization($_POST, $noScriptUploadBytes, $noScriptUploadError, (string) $defaults['fg_color']);
        if (!$noScriptRate['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . (int) $noScriptRate['retryAfter']);
            $generatedResult = ['success' => false, 'error' => 'You have made a lot of codes in a short time. Please wait a little and try again.'];
        } elseif ($noScriptForm['error'] !== null) {
            $generatedResult = ['success' => false, 'error' => $noScriptForm['error']];
        } else {
            $noScriptPrepared = qrPrepareCustomization($noScriptForm['raw']);
            if ($noScriptPrepared['error'] !== null) {
                $generatedResult = ['success' => false, 'error' => $noScriptPrepared['error']];
            } elseif (function_exists('generateQRCode')) {
                // 👤 #228: note who is signed in NOW, before the code is
                //    drawn, so a code whose account is erased meanwhile is
                //    refused a record rather than kept as an anonymous one.
                require_once CUERCODE_FUNCTIONS_DIR . 'fn_request_actor.php';
                requestActorApiAuth(['authenticated' => true, 'method' => 'csrf']);
                // 🎯 Generate the QR code
                $generatedResult = generateQRCode($postType, $inputData, $noScriptPrepared['customization'], true, null, null, true);
                if (is_array($noScriptPrepared['accessibleMeta']) && isset($noScriptPrepared['accessibleMeta']['contrast_ratio'])) {
                    $noScriptAccessibleMeta = $noScriptPrepared['accessibleMeta'];
                }
                // 🗣️ #206 L2: a visitor sees plain words, never the QR
                //    library's own message (that stays in the log).
                if (!$generatedResult['success']) {
                    $noScriptVisitorError = 'The QR code could not be made. Please try again.';
                    if (isset($generatedResult['visitorError']) && is_string($generatedResult['visitorError']) && $generatedResult['visitorError'] !== '') {
                        $noScriptVisitorError = $generatedResult['visitorError'];
                    }
                    $generatedResult['error'] = $noScriptVisitorError;
                }
            } else {
                // 🛑 #206 L2: never a silent page.
                $generatedResult = ['success' => false, 'error' => 'The QR code maker is not available just now. Please try again later.'];
            }
        }
    }
}

// ==============================================================================
// 🔗 The "Dynamic (editable) link" option (WP4d, #167)
// ==============================================================================
// Offered ONLY to a signed-in member, and only while dynamic codes are switched
// on (dynamic_qr_enabled); otherwise nothing about it is shown. The form posts
// to /account/dynamic-codes/, which makes the code through the same flow as
// the API and works without JavaScript.
// ==============================================================================
$generatorDynamic = null; // dynamicQrMemberAvailability() for a signed-in member, when switched on
$generatorUser    = null;
if (function_exists('currentUser')) {
    $generatorUser = currentUser();
}
if ($generatorUser !== null) {
    require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';
    if (dynamicQrMasterSwitchOn()) {
        $generatorDynamic = dynamicQrMemberAvailability((int) $generatorUser['userID']);
    }
}

// ==============================================================================
// 🗓️ How long this visitor's codes are kept when they are not saved (#232)
// ==============================================================================
// Said beside the Save button. Nothing is said when it cannot be read.
// ==============================================================================
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
// 🔗 #27: whether web-link codes may hold a short link (off by default).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$generatorWebLinks = webLinksSwitchOn();
$generatorKeepHint = '';
$generatorKeepDays = null;
if ($generatorUser !== null) {
    $generatorKeepFacts = codeKeepAccountFacts((int) $generatorUser['userID']);
    if ($generatorKeepFacts !== null) {
        $generatorKeepDays = $generatorKeepFacts['appliesDays'];
    }
} else {
    $generatorKeepDays = codeKeepPrivacyFacts()['anonymousDays'];
}
if ($generatorKeepDays === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
    $generatorKeepHint = 'A code you download but do not save is listed on your account page.';
} elseif ($generatorKeepDays !== null) {
    $generatorKeepHint = 'If you do not save a code, we delete our copy after ' . codeKeepDaysWords($generatorKeepDays) . '. The file you downloaded keeps working.';
}

// ==============================================================================
// 📄 Page Variables
// ==============================================================================

$pageTitle       = 'QR Code Generator';
$pageDescription = 'Create beautiful, customisable QR codes for URLs, text, email, phone, vCard, Wi-Fi, and more. Free online QR code generator with logo, colours, and frame customisation.';
$bodyClass       = 'page-generator';
$pageCSS         = []; // 🎨 cuercode.css is already loaded by the shared header (#137)
// 🖼️ Decision 0068: the logo shrinker loads first; the generator uses it.
$pageJS          = ['/assets/js/cuercode-logo-shrink.js', '/assets/js/cuercode-generator.js'];

// ==============================================================================
// 📄 Render Page
// ==============================================================================

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <?php /* ====================================================================
         🎯 QR Code Generator - Hero Section
         ==================================================================== */ ?>
    <section class="py-4">
        <div class="container">
            <div class="text-center mb-4">
                <h1 class="h3 fw-bold">
                    QR Code Generator
                </h1>
                <p class="text-body-secondary mb-0">
                    Free QR codes and barcodes with your own logo, colours and frames &ndash;
                    plus print-ready accessible and tactile versions. No sign-up needed.
                </p>
            </div>

            <?php /* ============================================================
                 📱 Two-Column Layout (Desktop) / Stacked (Mobile)
                 @see https://getbootstrap.com/docs/5.3/layout/grid/
                 ============================================================ */ ?>
            <div class="row g-4">

                <?php /* ========================================================
                     📝 Left Column: Type + Content + Customisation
                     ======================================================== */ ?>
                <div class="col-lg-7">

                    <?php /* ====================================================
                         📱 QR Code Type Selector
                         ==================================================== */ ?>
                    <div class="card mb-4 shadow-sm" id="qr-type-card">
                        <div class="card-header bg-transparent">
                            <h2 class="h6 mb-0">
                                <i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i> QR Code Type
                            </h2>
                        </div>
                        <div class="card-body">
                            <?php /* 🚫 #198: choosing a type redraws the content fields, which needs
                                 JavaScript; without it the buttons are hidden and this says so. */ ?>
                            <noscript>
                                <p class="small mb-0" role="note">
                                    Without JavaScript this page makes a <strong>web address (URL)</strong> code.
                                    The other types need JavaScript, or use the <a href="/developers/">API</a>.
                                </p>
                            </noscript>
                            <div class="qr-type-grid cuercode-needs-js" id="qr-type-grid">
                                <?php foreach ($qrTypes as $type) { ?>
                                <button type="button"
                                        class="qr-type-btn<?php if ($type['typeName'] === 'url') { echo ' active'; } ?>"
                                        data-type="<?php echo htmlspecialchars($type['typeName'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-fields="<?php
                                        if (isset($type['formFieldsJSON'])) {
                                            echo htmlspecialchars($type['formFieldsJSON'], ENT_QUOTES, 'UTF-8');
                                        } else {
                                            echo htmlspecialchars('[]', ENT_QUOTES, 'UTF-8');
                                        }
                                        ?>"
                                        title="<?php
                                        if (isset($type['typeDescription'])) {
                                            echo htmlspecialchars($type['typeDescription'], ENT_QUOTES, 'UTF-8');
                                        }
                                        ?>">
                                    <i class="<?php
                                    if (isset($type['typeIcon'])) {
                                        echo htmlspecialchars($type['typeIcon'], ENT_QUOTES, 'UTF-8');
                                    } else {
                                        echo htmlspecialchars('fa-solid fa-qrcode', ENT_QUOTES, 'UTF-8');
                                    }
                                    ?>" aria-hidden="true"></i>
                                    <span><?php
                                    if (isset($type['typeLabel'])) {
                                        echo htmlspecialchars($type['typeLabel'], ENT_QUOTES, 'UTF-8');
                                    } else {
                                        echo htmlspecialchars($type['typeName'], ENT_QUOTES, 'UTF-8');
                                    }
                                    ?></span>
                                </button>
                                <?php } ?>
                            </div>
                        </div>
                    </div>

                    <?php /* ====================================================
                         📝 Content Form (Dynamic Fields)
                         ==================================================== */ ?>
                    <div class="card mb-4 shadow-sm" id="qr-content-card">
                        <div class="card-header bg-transparent">
                            <h2 class="h6 mb-0">
                                <i class="fa-solid fa-pen-to-square me-1" aria-hidden="true"></i>
                                <span id="content-header-label">Content</span>
                            </h2>
                        </div>
                        <div class="card-body">
                            <form id="qr-form" method="POST" action="/" enctype="multipart/form-data">
                                <?php if (function_exists('csrfField')) { echo csrfField(); } ?>
                                <input type="hidden" name="qr_type" id="qr-type-input" value="url">
                                <?php /* ☑️ #198: says the options below came with the form, so an unticked
                                     box means "off" (noScriptGeneratorRawCustomization()). Every option
                                     control below belongs to this form through form="qr-form". */ ?>
                                <input type="hidden" name="generator_options" value="1">

                                <?php /* 📌 Dynamic form fields container */ ?>
                                <div id="qr-form-fields">
                                    <?php /* Default: URL type fields (rendered server-side for no-JS) */ ?>
                                    <div class="mb-3">
                                        <label for="field-url" class="form-label">Website URL</label>
                                        <input type="url"
                                               class="form-control"
                                               id="field-url"
                                               name="url"
                                               placeholder="https://example.com"
                                               maxlength="2048"
                                               required>
                                        <div class="invalid-feedback">Please enter a valid URL.</div>
                                    </div>
                                </div>
                            </form>
                            <?php if ($generatorWebLinks) { ?>
                            <?php /* 🔗 #27: said before an address is typed, as it leaves this site */ ?>
                            <p class="small text-body-secondary mb-0" id="qr-secret-warning">A code for a web address holds a short QRmy.Link address that leads to yours and works until it is ended. <a href="/privacy#dynamic-scans">What happens when it is scanned</a>. <?php echo htmlspecialchars(CUERCODE_WEB_LINK_SECRET_WARNING, ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php } ?>
                        </div>
                    </div>

                    <?php if ($generatorDynamic !== null) { ?>
                    <?php /* ====================================================
                         🔗 Dynamic (editable) link - signed-in members, feature on
                         ==================================================== */ ?>
                    <div class="card mb-4 shadow-sm" id="qr-dynamic-card">
                        <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <h2 class="h6 mb-0">
                                <i class="fa-solid fa-link me-1" aria-hidden="true"></i> Dynamic (editable) link
                            </h2>
                            <a href="/account/dynamic-codes/" class="small">My dynamic codes</a>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary">
                                Print once, change where it goes later. The code holds a short QRmy.Link address, and
                                you can point it at a new web page whenever you like.
                            </p>
                            <?php if ($generatorDynamic['mayCreate']) { ?>
                            <p class="small text-body-secondary" id="qr-dynamic-style-note">
                                It is drawn with the colours, logo and frame you choose below, as in the preview, and every
                                new picture of it keeps that look.
                            </p>
                            <noscript>
                                <p class="small">Without JavaScript the code is drawn in the plain black and white style.</p>
                            </noscript>
                            <form method="POST" action="/account/dynamic-codes/" class="row g-2 align-items-end" id="qr-dynamic-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="create">
                                <input type="hidden" name="picture_format" value="png" id="qr-dynamic-format">
                                <?php /* 🎨 Decision 0054 (#167): filled by cuercode-generator.js, as the form is sent,
                                         with the same settings the preview uses; checked again on the server. */ ?>
                                <input type="hidden" name="style_json" value="" id="qr-dynamic-style">
                                <div class="col-12">
                                    <label for="qr-dynamic-destination" class="form-label">Web address to send people to</label>
                                    <input type="url" class="form-control" id="qr-dynamic-destination" name="destination_url"
                                           required maxlength="2048" inputmode="url" placeholder="https://example.com/menu">
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-outline-primary">
                                        <i class="fa-solid fa-plus me-1" aria-hidden="true"></i> Make a dynamic code
                                    </button>
                                </div>
                            </form>
                            <?php } else { ?>
                            <p class="small mb-0">
                                You cannot make a new dynamic code just now.
                                <a href="/account/dynamic-codes/">See why on My dynamic codes</a>.
                            </p>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>

                    <?php /* ====================================================
                         🎨 Customisation Tabs
                         @see https://getbootstrap.com/docs/5.3/components/navs-tabs/
                         ==================================================== */ ?>
                    <div class="card shadow-sm" id="qr-customize-card">
                        <div class="card-header bg-transparent p-0">
                            <?php /* ↔️ mx-0 (#137): card-header-tabs' negative side margins are meant for
                                     a .card-header; directly in the card they pushed the tab row
                                     7px past the card edge at every screen width. */ ?>
                            <ul class="nav nav-tabs card-header-tabs mx-0 px-2 pt-2" id="customize-tabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active" id="tab-colors-btn" data-bs-toggle="tab"
                                            data-bs-target="#tab-colors" type="button" role="tab"
                                            aria-controls="tab-colors" aria-selected="true"
                                            aria-label="Colors">
                                        <i class="fa-solid fa-palette me-1" aria-hidden="true"></i>
                                        <span class="d-none d-sm-inline">Colours</span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tab-design-btn" data-bs-toggle="tab"
                                            data-bs-target="#tab-design" type="button" role="tab"
                                            aria-controls="tab-design" aria-selected="false"
                                            aria-label="Design">
                                        <i class="fa-solid fa-shapes me-1" aria-hidden="true"></i>
                                        <span class="d-none d-sm-inline">Design</span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tab-logo-btn" data-bs-toggle="tab"
                                            data-bs-target="#tab-logo" type="button" role="tab"
                                            aria-controls="tab-logo" aria-selected="false"
                                            aria-label="Logo">
                                        <i class="fa-solid fa-image me-1" aria-hidden="true"></i>
                                        <span class="d-none d-sm-inline">Logo</span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tab-frame-btn" data-bs-toggle="tab"
                                            data-bs-target="#tab-frame" type="button" role="tab"
                                            aria-controls="tab-frame" aria-selected="false"
                                            aria-label="Frame">
                                        <i class="fa-solid fa-border-all me-1" aria-hidden="true"></i>
                                        <span class="d-none d-sm-inline">Frame</span>
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="tab-options-btn" data-bs-toggle="tab"
                                            data-bs-target="#tab-options" type="button" role="tab"
                                            aria-controls="tab-options" aria-selected="false"
                                            aria-label="Options">
                                        <i class="fa-solid fa-sliders me-1" aria-hidden="true"></i>
                                        <span class="d-none d-sm-inline">Options</span>
                                    </button>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <?php /* 🚫 #198: what works without JavaScript, said plainly. */ ?>
                            <noscript>
                                <div class="alert alert-info small" role="note">
                                    <i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>
                                    JavaScript is off, so there is no live preview. Every option below is used when you
                                    press <strong>Make my QR code</strong>, except the emoji logos, which need JavaScript.
                                    The contrast and print-size checks are shown with your code when you turn on
                                    <strong>Accessible QR</strong>.
                                </div>
                            </noscript>
                            <div class="tab-content" id="customize-tab-content">

                                <?php /* ============================================
                                     🎨 Colors Tab
                                     ============================================ */ ?>
                                <div class="tab-pane fade show active" id="tab-colors" role="tabpanel" aria-labelledby="tab-colors-btn">
                                    <?php /* Foreground Colour */ ?>
                                    <div class="mb-3">
                                        <label for="opt-fg-color" class="form-label">
                                            <i class="fa-solid fa-fill-drip me-1" aria-hidden="true"></i> Foreground Colour
                                        </label>
                                        <div class="input-group">
                                            <input type="color" class="form-control form-control-color"
                                                   id="opt-fg-color" name="fg_color" form="qr-form"
                                                   value="<?php echo htmlspecialchars($defaults['fg_color'], ENT_QUOTES, 'UTF-8'); ?>"
                                                   title="Choose foreground colour">
                                            <input type="text" class="form-control color-hex-input cuercode-needs-js"
                                                   id="opt-fg-color-hex" value="<?php echo htmlspecialchars($defaults['fg_color'], ENT_QUOTES, 'UTF-8'); ?>"
                                                   pattern="^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$"
                                                   maxlength="7" placeholder="#000000"
                                                   aria-label="Foreground colour hex value">
                                        </div>
                                    </div>

                                    <?php /* Background Colour */ ?>
                                    <div class="mb-3">
                                        <label for="opt-bg-color" class="form-label">
                                            <i class="fa-solid fa-fill me-1" aria-hidden="true"></i> Background Colour
                                        </label>
                                        <div class="input-group">
                                            <input type="color" class="form-control form-control-color"
                                                   id="opt-bg-color" name="bg_color" form="qr-form"
                                                   value="<?php echo htmlspecialchars($defaults['bg_color'], ENT_QUOTES, 'UTF-8'); ?>"
                                                   title="Choose background colour">
                                            <input type="text" class="form-control color-hex-input cuercode-needs-js"
                                                   id="opt-bg-color-hex" value="<?php echo htmlspecialchars($defaults['bg_color'], ENT_QUOTES, 'UTF-8'); ?>"
                                                   pattern="^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$"
                                                   maxlength="7" placeholder="#ffffff"
                                                   aria-label="Background colour hex value">
                                        </div>
                                    </div>

                                    <?php /* Marker (Finder Pattern) Colour */ ?>
                                    <div class="mb-3">
                                        <label for="opt-marker-color" class="form-label">
                                            <i class="fa-solid fa-vector-square me-1" aria-hidden="true"></i> Marker Colour
                                            <small class="text-body-secondary">(optional, uses foreground if empty)</small>
                                        </label>
                                        <noscript>
                                            <p class="form-text small mt-0">Left at its starting colour, the markers use the foreground colour.</p>
                                        </noscript>
                                        <div class="input-group">
                                            <input type="color" class="form-control form-control-color"
                                                   id="opt-marker-color" name="marker_color" form="qr-form"
                                                   value="<?php echo htmlspecialchars($defaults['fg_color'], ENT_QUOTES, 'UTF-8'); ?>"
                                                   title="Choose marker colour">
                                            <input type="text" class="form-control color-hex-input cuercode-needs-js"
                                                   id="opt-marker-color-hex" value=""
                                                   pattern="^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$"
                                                   maxlength="7" placeholder="Same as foreground"
                                                   aria-label="Marker colour hex value">
                                        </div>
                                    </div>

                                    <?php /* Transparent Background Toggle */ ?>
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch"
                                               id="opt-transparent" name="transparent_bg" form="qr-form"
                                               <?php if ($defaults['transparent']) { echo 'checked'; } ?>>
                                        <label class="form-check-label" for="opt-transparent">
                                            Transparent Background
                                        </label>
                                    </div>
                                </div>

                                <?php /* ============================================
                                     🔲 Design Tab (Patterns & Markers)
                                     ============================================ */ ?>
                                <div class="tab-pane fade" id="tab-design" role="tabpanel" aria-labelledby="tab-design-btn">
                                    <?php /* Module Pattern */ ?>
                                    <div class="mb-4">
                                        <span class="form-label d-block fw-semibold">
                                            <i class="fa-solid fa-border-all me-1" aria-hidden="true"></i> Module Pattern
                                        </span>
                                        <div class="pattern-grid cuercode-needs-js" id="pattern-grid">
                                            <button type="button" class="pattern-btn active" data-pattern="square" title="Square">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><rect x="4" y="4" width="32" height="32" rx="0" fill="currentColor"/></svg>
                                                <span>Square</span>
                                            </button>
                                            <button type="button" class="pattern-btn" data-pattern="round" title="Round">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><circle cx="20" cy="20" r="16" fill="currentColor"/></svg>
                                                <span>Round</span>
                                            </button>
                                            <button type="button" class="pattern-btn" data-pattern="dot" title="Dot">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><circle cx="20" cy="20" r="12" fill="currentColor"/></svg>
                                                <span>Dot</span>
                                            </button>
                                            <button type="button" class="pattern-btn" data-pattern="diamond" title="Diamond (SVG only)">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><polygon points="20,4 36,20 20,36 4,20" fill="currentColor"/></svg>
                                                <span>Diamond</span>
                                            </button>
                                            <button type="button" class="pattern-btn" data-pattern="star" title="Star (SVG only)">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><polygon points="20,4 24,16 36,16 26,24 30,36 20,28 10,36 14,24 4,16 16,16" fill="currentColor"/></svg>
                                                <span>Star</span>
                                            </button>
                                            <button type="button" class="pattern-btn" data-pattern="heart" title="Heart (SVG only)">
                                                <svg viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false"><path d="M20 34 C8 22 4 16 10 10 C14 6 18 8 20 12 C22 8 26 6 30 10 C36 16 32 22 20 34Z" fill="currentColor"/></svg>
                                                <span>Heart</span>
                                            </button>
                                        </div>
                                        <small class="text-body-secondary mt-1 d-block">
                                            <i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>
                                            Diamond, Star, and Heart patterns are available for SVG output only.
                                        </small>
                                        <input type="hidden" name="pattern" form="qr-form" id="opt-pattern" value="<?php echo htmlspecialchars($defaults['pattern'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php /* 🚫 #198: without JavaScript the buttons above do nothing, so a list
                                             is offered instead. It comes AFTER the hidden field of the same
                                             name, so its value is the one the server reads. */ ?>
                                        <noscript>
                                            <label for="opt-pattern-list" class="visually-hidden">Module pattern</label>
                                            <select class="form-select" id="opt-pattern-list" name="pattern" form="qr-form">
                                                <option value="square" selected>Square</option>
                                                <option value="round">Round</option>
                                                <option value="dot">Dot</option>
                                                <option value="diamond">Diamond (SVG only)</option>
                                                <option value="star">Star (SVG only)</option>
                                                <option value="heart">Heart (SVG only)</option>
                                            </select>
                                        </noscript>
                                    </div>

                                    <?php /* Marker Border Shape */ ?>
                                    <div class="mb-4">
                                        <span class="form-label d-block fw-semibold">
                                            <i class="fa-solid fa-vector-square me-1" aria-hidden="true"></i> Marker Border
                                        </span>
                                        <div class="marker-grid cuercode-needs-js" id="marker-border-grid">
                                            <button type="button" class="marker-btn active" data-marker-border="square" title="Square">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <rect x="2" y="2" width="46" height="46" rx="0" fill="none" stroke="currentColor" stroke-width="6"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-border="round" title="Rounded">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <rect x="2" y="2" width="46" height="46" rx="10" fill="none" stroke="currentColor" stroke-width="6"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-border="circle" title="Circle">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <circle cx="25" cy="25" r="22" fill="none" stroke="currentColor" stroke-width="6"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-border="extra-rounded" title="Extra Rounded">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <rect x="2" y="2" width="46" height="46" rx="18" fill="none" stroke="currentColor" stroke-width="6"/>
                                                </svg>
                                            </button>
                                        </div>
                                        <input type="hidden" name="marker_border" form="qr-form" id="opt-marker-border" value="<?php echo htmlspecialchars($defaults['marker_border'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <noscript>
                                            <label for="opt-marker-border-list" class="visually-hidden">Marker border</label>
                                            <select class="form-select" id="opt-marker-border-list" name="marker_border" form="qr-form">
                                                <option value="square" selected>Square</option>
                                                <option value="round">Rounded</option>
                                                <option value="circle">Circle</option>
                                                <option value="extra-rounded">Extra rounded</option>
                                            </select>
                                        </noscript>
                                    </div>

                                    <?php /* Marker Centre Shape */ ?>
                                    <div class="mb-3">
                                        <span class="form-label d-block fw-semibold">
                                            <i class="fa-solid fa-circle me-1" aria-hidden="true"></i> Marker Centre
                                        </span>
                                        <div class="marker-grid cuercode-needs-js" id="marker-center-grid">
                                            <button type="button" class="marker-btn active" data-marker-center="square" title="Square">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <rect x="12" y="12" width="26" height="26" rx="0" fill="currentColor"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-center="round" title="Round">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <rect x="12" y="12" width="26" height="26" rx="6" fill="currentColor"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-center="circle" title="Circle">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <circle cx="25" cy="25" r="13" fill="currentColor"/>
                                                </svg>
                                            </button>
                                            <button type="button" class="marker-btn" data-marker-center="diamond" title="Diamond">
                                                <svg viewBox="0 0 50 50" width="40" height="40" aria-hidden="true" focusable="false">
                                                    <polygon points="25,10 40,25 25,40 10,25" fill="currentColor"/>
                                                </svg>
                                            </button>
                                        </div>
                                        <input type="hidden" name="marker_center" form="qr-form" id="opt-marker-center" value="<?php echo htmlspecialchars($defaults['marker_center'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <noscript>
                                            <label for="opt-marker-center-list" class="visually-hidden">Marker centre</label>
                                            <select class="form-select" id="opt-marker-center-list" name="marker_center" form="qr-form">
                                                <option value="square" selected>Square</option>
                                                <option value="round">Round</option>
                                                <option value="circle">Circle</option>
                                                <option value="diamond">Diamond</option>
                                            </select>
                                        </noscript>
                                        <?php /* 🔳 #194: what the marker choices do, in plain words. */ ?>
                                        <p class="form-text small mt-2 mb-0" id="marker-shape-note">
                                            Corner marker shapes are used with round or dotted modules.
                                            <?php if (defined('CUERCODE_QR_MARKER_ADJUSTED_NOTE')) { echo htmlspecialchars(CUERCODE_QR_MARKER_ADJUSTED_NOTE, ENT_QUOTES, 'UTF-8'); } ?>
                                        </p>
                                    </div>
                                </div>

                                <?php /* ============================================
                                     🖼️ Logo Tab
                                     ============================================ */ ?>
                                <div class="tab-pane fade" id="tab-logo" role="tabpanel" aria-labelledby="tab-logo-btn">
                                    <?php /* Logo Upload */ ?>
                                    <div class="mb-4">
                                        <label for="opt-logo-upload" class="form-label fw-semibold">
                                            <i class="fa-solid fa-upload me-1" aria-hidden="true"></i> Upload Custom Logo
                                        </label>
                                        <input type="file" class="form-control" id="opt-logo-upload"
                                               name="logo_upload" form="qr-form" accept="image/png,image/jpeg,image/gif,image/svg+xml,image/webp">
                                        <small class="text-body-secondary">
                                            PNG, JPG, GIF, SVG, or WEBP. Max <?php echo number_format($defaults['max_logo_size'] / 1048576, 0); ?>MB.
                                            <?php /* 📏 Decision 0068: the pixel limit, said plainly for both ways in. */ ?>
                                            <span class="cuercode-needs-js">A picture wider or taller than <?php echo number_format((int) $defaults['max_logo_side']); ?> pixels is made smaller in your browser before it is sent, keeping its shape and see-through parts. SVG logos are not changed.</span>
                                            <noscript>A picture (not SVG) may be at most <?php echo number_format((int) $defaults['max_logo_side']); ?> pixels wide and high.</noscript>
                                        </small>
                                        <?php /* Logo Preview */ ?>
                                        <div id="logo-upload-preview" class="mt-2 d-none">
                                            <img id="logo-upload-img" src="" alt="Logo preview" class="img-thumbnail" style="max-height: 80px;">
                                            <button type="button" class="btn btn-sm btn-outline-danger ms-2" id="btn-remove-logo">
                                                <i class="fa-solid fa-xmark" aria-hidden="true"></i> Remove
                                            </button>
                                        </div>
                                    </div>

                                    <?php /* Logo Size */ ?>
                                    <div class="mb-4">
                                        <label for="opt-logo-size" class="form-label">
                                            Logo Size<span class="cuercode-needs-js">: <span id="logo-size-value"><?php echo $defaults['logo_size']; ?></span>%</span>
                                        </label>
                                        <input type="range" class="form-range cuercode-needs-js" id="opt-logo-size"
                                               name="logo_size" form="qr-form" min="5" max="40"
                                               value="<?php echo $defaults['logo_size']; ?>" aria-describedby="logo-size-note">
                                        <?php /* 🚫 #198: the slider's number follows it only with JavaScript, so a
                                             number box (after the slider: its value is the one read) is offered. */ ?>
                                        <noscript>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="opt-logo-size-number" name="logo_size" form="qr-form"
                                                       min="5" max="40" step="1" value="<?php echo $defaults['logo_size']; ?>"
                                                       aria-label="Logo size, as a percentage of the code's width" aria-describedby="logo-size-note">
                                                <span class="input-group-text">%</span>
                                            </div>
                                        </noscript>
                                        <?php /* 🖼️ #194: large logos are drawn smaller, in plain words. */ ?>
                                        <p class="form-text small mt-1 mb-0" id="logo-size-note">
                                            <?php if (defined('CUERCODE_QR_LOGO_ADJUSTED_NOTE')) { echo htmlspecialchars(CUERCODE_QR_LOGO_ADJUSTED_NOTE, ENT_QUOTES, 'UTF-8'); } ?>
                                        </p>
                                    </div>

                                    <?php /* Predefined Logos Separator */ ?>
                                    <hr>
                                    <span class="form-label d-block fw-semibold mb-3">
                                        <i class="fa-solid fa-icons me-1" aria-hidden="true"></i> Or Choose a Predefined Logo
                                    </span>

                                    <?php /* 📌 The chosen logo (a site logo's number, an emoji or "upload"), set
                                         by the script. #198: it sits BEFORE the no-JavaScript list below,
                                         which has the same name, so the list's value is the one read. */ ?>
                                    <input type="hidden" name="logo" form="qr-form" id="opt-logo" value="">

                                    <?php /* Predefined Logo Grid */ ?>
                                    <div class="logo-grid cuercode-needs-js" id="predefined-logo-grid">
                                        <?php /* No Logo Option */ ?>
                                        <button type="button" class="logo-btn active" data-logo="" title="No Logo">
                                            <i class="fa-solid fa-ban fa-lg text-body-secondary" aria-hidden="true"></i>
                                            <span>None</span>
                                        </button>
                                        <?php foreach ($predefinedLogos as $logo) { ?>
                                        <button type="button" class="logo-btn"
                                                data-logo="<?php echo (int) $logo['logoID']; ?>"
                                                title="<?php echo htmlspecialchars($logo['logoLabel'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php /* ♿ alt="" - the visible label below already names the button,
                                                     so screen readers no longer announce it twice (#137). */ ?>
                                            <img src="/assets/img/logos/<?php echo htmlspecialchars($logo['logoFileName'], ENT_QUOTES, 'UTF-8'); ?>"
                                                 alt=""
                                                 loading="lazy" width="32" height="32">
                                            <span><?php echo htmlspecialchars($logo['logoLabel'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        </button>
                                        <?php } ?>
                                    </div>
                                    <noscript>
                                        <label for="opt-logo-list" class="visually-hidden">Predefined logo</label>
                                        <select class="form-select" id="opt-logo-list" name="logo" form="qr-form">
                                            <option value="" selected>None</option>
                                            <?php foreach ($predefinedLogos as $logo) { ?>
                                            <option value="<?php echo (int) $logo['logoID']; ?>"><?php echo htmlspecialchars($logo['logoLabel'], ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php } ?>
                                        </select>
                                        <p class="form-text small mb-0">An uploaded logo is used in place of one chosen here.</p>
                                    </noscript>

                                    <?php /* ========================================
                                         🙂 Emoji Centre-Icon Picker (Issue #67)
                                         A native, vector-first emoji picker built
                                         from the curated Twemoji starter set
                                         (public_html/assets/img/emoji/). Shares
                                         the SAME #opt-logo hidden input as the
                                         predefined logo grid above, via the
                                         'emoji:<codepoint-seq>' discriminator
                                         getLogoPath() resolves server-side.
                                         ======================================== */ ?>
                                    <hr>
                                    <span class="form-label d-block fw-semibold mb-2" id="emoji-picker-label">
                                        <i class="fa-solid fa-face-smile me-1" aria-hidden="true"></i> Or Pick an Emoji
                                    </span>

                                    <?php /* 🚫 #198: choosing an emoji needs JavaScript (the buttons only set a
                                         hidden value from the script), so without it they are hidden and
                                         this says so plainly. */ ?>
                                    <noscript>
                                        <div class="alert alert-info py-2 px-3 small" role="note">
                                            <i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>
                                            Emoji logos need JavaScript. Without it you can upload your own logo
                                            or choose one of the logos in the list above.
                                        </div>
                                    </noscript>

                                    <?php if (count($emojiIndex) > 0) { ?>
                                    <div class="cuercode-needs-js">
                                    <div class="row g-2 mb-2">
                                        <div class="col-sm-7">
                                            <label for="emoji-search" class="visually-hidden">Search emoji by name or keyword</label>
                                            <input type="search" class="form-control form-control-sm" id="emoji-search"
                                                   placeholder="Search emoji&hellip;" aria-describedby="emoji-search-help"
                                                   autocomplete="off">
                                        </div>
                                        <div class="col-sm-5">
                                            <label for="emoji-category" class="visually-hidden">Filter by emoji category</label>
                                            <select class="form-select form-select-sm" id="emoji-category">
                                                <option value="">All categories</option>
                                                <?php foreach ($emojiGroups as $emojiGroup) { ?>
                                                <option value="<?php echo htmlspecialchars($emojiGroup, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <?php echo htmlspecialchars($emojiGroup, ENT_QUOTES, 'UTF-8'); ?>
                                                </option>
                                                <?php } ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div id="emoji-search-help" class="form-text small mb-2">
                                        Type a name or keyword, e.g. &ldquo;phone&rdquo; or &ldquo;heart&rdquo;.
                                    </div>
                                    <div id="emoji-no-results" class="text-body-secondary small mb-2 d-none" role="status" aria-live="polite">
                                        No emoji match your search.
                                    </div>

                                    <?php /* Emoji Grid (keyboard-accessible: native <button> elements, Tab/Enter/Space work with no extra script) */ ?>
                                    <div class="logo-grid emoji-grid" id="emoji-logo-grid" role="group" aria-labelledby="emoji-picker-label">
                                        <?php foreach ($emojiIndex as $emojiEntry) {
                                            $emojiSeq      = isset($emojiEntry['seq']) ? (string) $emojiEntry['seq'] : '';
                                            $emojiName     = isset($emojiEntry['name']) ? (string) $emojiEntry['name'] : $emojiSeq;
                                            $emojiGroupVal = isset($emojiEntry['group']) ? (string) $emojiEntry['group'] : '';
                                            $emojiKeywords = isset($emojiEntry['keywords']) && is_array($emojiEntry['keywords'])
                                                ? implode(' ', $emojiEntry['keywords'])
                                                : '';
                                            if ($emojiSeq === '') {
                                                continue;
                                            }
                                            // 📌 Search haystack: name + keywords, lowercased once server-side.
                                            $emojiSearchText = strtolower($emojiName . ' ' . $emojiKeywords);
                                        ?>
                                        <button type="button" class="logo-btn emoji-btn"
                                                data-logo="emoji:<?php echo htmlspecialchars($emojiSeq, ENT_QUOTES, 'UTF-8'); ?>"
                                                data-group="<?php echo htmlspecialchars($emojiGroupVal, ENT_QUOTES, 'UTF-8'); ?>"
                                                data-search="<?php echo htmlspecialchars($emojiSearchText, ENT_QUOTES, 'UTF-8'); ?>"
                                                title="<?php echo htmlspecialchars($emojiName, ENT_QUOTES, 'UTF-8'); ?>"
                                                aria-pressed="false">
                                            <img src="/assets/img/emoji/<?php echo htmlspecialchars($emojiSeq, ENT_QUOTES, 'UTF-8'); ?>.svg"
                                                 alt="<?php echo htmlspecialchars($emojiName, ENT_QUOTES, 'UTF-8'); ?>"
                                                 loading="lazy" width="28" height="28">
                                        </button>
                                        <?php } ?>
                                    </div>
                                    <p class="form-text small mt-2">
                                        Emoji graphics by
                                        <a href="https://github.com/jdecked/twemoji" target="_blank" rel="noopener noreferrer">Twemoji</a>,
                                        licensed under
                                        <a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener noreferrer">CC-BY&nbsp;4.0</a>.
                                    </p>
                                    </div>
                                    <?php } ?>

                                </div>

                                <?php /* ============================================
                                     🖼️ Frame Tab
                                     ============================================ */ ?>
                                <div class="tab-pane fade" id="tab-frame" role="tabpanel" aria-labelledby="tab-frame-btn">
                                    <?php /* Frame Style */ ?>
                                    <div class="mb-4">
                                        <span class="form-label d-block fw-semibold">
                                            <i class="fa-solid fa-border-all me-1" aria-hidden="true"></i> Frame Style
                                        </span>
                                        <div class="frame-grid cuercode-needs-js" id="frame-grid">
                                            <button type="button" class="frame-btn active" data-frame="none" title="No Frame">
                                                <div class="frame-preview frame-none">
                                                    <i class="fa-solid fa-ban" aria-hidden="true"></i>
                                                </div>
                                                <span>None</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="simple" title="Simple Border">
                                                <div class="frame-preview frame-simple">
                                                    <div class="frame-qr-placeholder"></div>
                                                </div>
                                                <span>Simple</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="rounded" title="Rounded Border">
                                                <div class="frame-preview frame-rounded">
                                                    <div class="frame-qr-placeholder"></div>
                                                </div>
                                                <span>Rounded</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="bottom-label" title="Bottom Label">
                                                <div class="frame-preview frame-bottom-label">
                                                    <div class="frame-qr-placeholder"></div>
                                                    <div class="frame-label-bar"></div>
                                                </div>
                                                <span>Bottom Label</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="top-label" title="Top Label">
                                                <div class="frame-preview frame-top-label">
                                                    <div class="frame-label-bar"></div>
                                                    <div class="frame-qr-placeholder"></div>
                                                </div>
                                                <span>Top Label</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="banner-bottom" title="Banner Bottom">
                                                <div class="frame-preview frame-banner-bottom">
                                                    <div class="frame-qr-placeholder"></div>
                                                    <div class="frame-banner-bar"></div>
                                                </div>
                                                <span>Banner</span>
                                            </button>
                                            <button type="button" class="frame-btn" data-frame="pill" title="Pill Label">
                                                <div class="frame-preview frame-pill">
                                                    <div class="frame-qr-placeholder"></div>
                                                    <div class="frame-pill-bar"></div>
                                                </div>
                                                <span>Pill</span>
                                            </button>
                                        </div>
                                        <input type="hidden" name="frame_style" form="qr-form" id="opt-frame-style" value="none">
                                        <noscript>
                                            <label for="opt-frame-style-list" class="visually-hidden">Frame style</label>
                                            <select class="form-select" id="opt-frame-style-list" name="frame_style" form="qr-form">
                                                <option value="none" selected>None</option>
                                                <option value="simple">Simple</option>
                                                <option value="rounded">Rounded</option>
                                                <option value="bottom-label">Bottom label</option>
                                                <option value="top-label">Top label</option>
                                                <option value="banner-bottom">Banner</option>
                                                <option value="pill">Pill</option>
                                            </select>
                                            <p class="form-text small mb-0">The label text is used by the label, banner and pill frames.</p>
                                        </noscript>
                                    </div>

                                    <?php /* Frame Label Text (shown when frame has label) */ ?>
                                    <div class="mb-3 cuercode-js-starts-hidden" id="frame-label-group">
                                        <label for="opt-frame-label" class="form-label">
                                            <i class="fa-solid fa-tag me-1" aria-hidden="true"></i> Frame Label Text
                                        </label>
                                        <input type="text" class="form-control" id="opt-frame-label"
                                               name="frame_label" form="qr-form" placeholder="Scan Me!" maxlength="30">
                                    </div>

                                    <?php /* Frame Colour (shown when frame selected) */ ?>
                                    <div class="mb-3 cuercode-js-starts-hidden" id="frame-color-group">
                                        <label for="opt-frame-color" class="form-label">
                                            <i class="fa-solid fa-palette me-1" aria-hidden="true"></i> Frame Colour
                                        </label>
                                        <div class="input-group">
                                            <input type="color" class="form-control form-control-color"
                                                   id="opt-frame-color" name="frame_color" form="qr-form" value="#2c7a7b"
                                                   title="Choose frame colour">
                                            <input type="text" class="form-control color-hex-input cuercode-needs-js"
                                                   id="opt-frame-color-hex" value="#2c7a7b"
                                                   pattern="^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$"
                                                   maxlength="7" placeholder="#2c7a7b"
                                                   aria-label="Frame colour hex value">
                                        </div>
                                    </div>
                                </div>

                                <?php /* ============================================
                                     ⚙️ Options Tab (Format, Size, ECC)
                                     ============================================ */ ?>
                                <div class="tab-pane fade" id="tab-options" role="tabpanel" aria-labelledby="tab-options-btn">
                                    <?php /* Output Format */ ?>
                                    <div class="mb-4">
                                        <label for="opt-format" class="form-label fw-semibold">
                                            <i class="fa-solid fa-file-image me-1" aria-hidden="true"></i> Output Format
                                        </label>
                                        <select class="form-select" id="opt-format" name="output_format" form="qr-form">
                                            <option value="png" <?php if ($defaults['format'] === 'png') { echo 'selected'; } ?>>PNG - Best for web &amp; print</option>
                                            <option value="svg" <?php if ($defaults['format'] === 'svg') { echo 'selected'; } ?>>SVG - Scalable vector (best quality)</option>
                                            <option value="jpg" <?php if ($defaults['format'] === 'jpg') { echo 'selected'; } ?>>JPG - Compressed raster</option>
                                            <option value="webp" <?php if ($defaults['format'] === 'webp') { echo 'selected'; } ?>>WebP - Modern web format</option>
                                            <option value="gif" <?php if ($defaults['format'] === 'gif') { echo 'selected'; } ?>>GIF - Legacy compatibility</option>
                                            <option value="pdf" <?php if ($defaults['format'] === 'pdf') { echo 'selected'; } ?>>PDF - Print-ready document</option>
                                        </select>
                                    </div>

                                    <?php /* ================================================
                                         ♿ PDF print layout (E5 / #49) - shown only when
                                         Output Format above is "pdf". Braille-caption /
                                         tactile-frame / Avery label-sheet print templates.
                                         Visibility toggled by handleFormatChange() in
                                         cuercode-generator.js.
                                         ================================================ */ ?>
                                    <div class="mb-4 d-none" id="pdf-layout-panel">
                                        <label for="opt-pdf-layout" class="form-label fw-semibold">
                                            <i class="fa-solid fa-braille me-1" aria-hidden="true"></i> PDF Print Layout
                                        </label>
                                        <noscript>
                                            <p class="form-text small mt-0">Used only when the output format is PDF.</p>
                                        </noscript>
                                        <?php /* 📱 #195: short option names, so the chosen one fits the box on
                                             a 320 px phone screen (the long ones ran past its edge); what
                                            each layout holds is said in the list below. */ ?>
                                        <select class="form-select" id="opt-pdf-layout" name="pdf_layout" form="qr-form" aria-describedby="pdf-layout-help">
                                            <option value="standard" selected>Standard (as previewed)</option>
                                            <option value="accessible_caption">Accessible caption</option>
                                            <option value="tactile">Tactile frame</option>
                                            <option value="avery_5160">Avery 5160 (US Letter)</option>
                                            <option value="avery_l7160">Avery L7160 (A4)</option>
                                        </select>
                                        <div class="text-body-secondary small mt-1" id="pdf-layout-help">
                                            <ul class="ps-3 mb-1">
                                                <li><strong>Standard</strong>: the QR code as previewed, with your colours, shapes, logo and frame.</li>
                                                <li><strong>Accessible caption</strong>: the code, a large-print caption and a Braille caption line.</li>
                                                <li><strong>Tactile frame</strong>: the accessible caption page, plus a page with a locator frame to emboss or raise over the code.</li>
                                                <li><strong>Avery 5160</strong> (US Letter, 3&times;10 labels) and <strong>Avery L7160</strong> (A4, 3&times;7 labels): a label sheet.</li>
                                            </ul>
                                            <?php /* 🗣️ #195 M3: say plainly what the print layouts leave out. */ ?>
                                            <?php if (defined('CUERCODE_QR_PRINT_LAYOUT_NOTE')) { echo htmlspecialchars(CUERCODE_QR_PRINT_LAYOUT_NOTE, ENT_QUOTES, 'UTF-8'); } ?>
                                            Braille dots are Grade-1 (uncontracted) and geometrically drawn (not a
                                            Unicode font). Avery layouts fill one label on a full printable sheet
                                            template; use <code>/api/v1/bulk-generate</code> with the same
                                            <code>pdf_layout</code> to fill a whole sheet from multiple codes. See the
                                            <a href="/accessibility/">accessible/tactile printing guide</a> for
                                            best-practice sizing, placement and embossing workflow.
                                        </div>
                                    </div>

                                    <?php /* Output Size */ ?>
                                    <div class="mb-4">
                                        <label for="opt-size" class="form-label fw-semibold">
                                            <i class="fa-solid fa-expand me-1" aria-hidden="true"></i> Output Size<span class="cuercode-needs-js">:
                                            <span id="size-value"><?php echo $defaults['size']; ?></span>px</span>
                                        </label>
                                        <input type="range" class="form-range cuercode-needs-js" id="opt-size"
                                               name="output_size" form="qr-form" min="200" max="<?php echo $defaults['max_size']; ?>"
                                               data-max-all="<?php echo (int) $defaults['max_size']; ?>" data-max-picture="<?php echo (int) $defaults['max_picture_size']; ?>"
                                               step="100" value="<?php echo $defaults['size']; ?>" aria-describedby="size-limit-help">
                                        <noscript>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="opt-size-number" name="output_size" form="qr-form"
                                                       min="200" max="<?php echo $defaults['max_size']; ?>" step="100" value="<?php echo $defaults['size']; ?>"
                                                       aria-label="Output size in pixels">
                                                <span class="input-group-text">px</span>
                                            </div>
                                        </noscript>
                                        <div class="d-flex justify-content-between">
                                            <small class="text-body-secondary">200px</small>
                                            <small class="text-body-secondary" id="size-max-label"><?php echo number_format($defaults['max_size']); ?>px</small>
                                        </div>
                                        <?php /* 📐 Decision 0070 (#207): said plainly, with and without JavaScript. */ ?>
                                        <p class="form-text small mb-0" id="size-limit-help">PNG, JPEG, GIF and WebP go up to <?php echo number_format((int) $defaults['max_picture_size']); ?> pixels. For a bigger print choose SVG or PDF (up to <?php echo number_format((int) $defaults['max_size']); ?>), which stay sharp at any size.</p>
                                    </div>

                                    <?php /* Error Correction Level */ ?>
                                    <div class="mb-4">
                                        <span class="form-label d-block fw-semibold" id="ecc-level-label">
                                            <i class="fa-solid fa-shield-halved me-1" aria-hidden="true"></i> Error Correction Level
                                        </span>
                                        <div class="btn-group w-100" role="group" aria-labelledby="ecc-level-label">
                                            <input type="radio" class="btn-check" name="ecc_level" form="qr-form" id="ecc-L" value="L" autocomplete="off"
                                                   <?php if ($defaults['ecc'] === 'L') { echo 'checked'; } ?>>
                                            <label class="btn btn-outline-secondary" for="ecc-L" title="7% recovery">L (7%)</label>

                                            <input type="radio" class="btn-check" name="ecc_level" form="qr-form" id="ecc-M" value="M" autocomplete="off"
                                                   <?php if ($defaults['ecc'] === 'M') { echo 'checked'; } ?>>
                                            <label class="btn btn-outline-secondary" for="ecc-M" title="15% recovery">M (15%)</label>

                                            <input type="radio" class="btn-check" name="ecc_level" form="qr-form" id="ecc-Q" value="Q" autocomplete="off"
                                                   <?php if ($defaults['ecc'] === 'Q') { echo 'checked'; } ?>>
                                            <label class="btn btn-outline-secondary" for="ecc-Q" title="25% recovery">Q (25%)</label>

                                            <input type="radio" class="btn-check" name="ecc_level" form="qr-form" id="ecc-H" value="H" autocomplete="off"
                                                   <?php if ($defaults['ecc'] === 'H') { echo 'checked'; } ?>>
                                            <label class="btn btn-outline-secondary" for="ecc-H" title="30% recovery - Best for logos">H (30%)</label>
                                        </div>
                                        <small class="text-body-secondary mt-1 d-block">
                                            Higher levels allow more damage/obstruction. Use <strong>H</strong> when adding a logo.
                                        </small>
                                    </div>

                                    <?php /* Quiet Zone */ ?>
                                    <div class="form-check form-switch mb-4">
                                        <input class="form-check-input" type="checkbox" role="switch"
                                               id="opt-quiet-zone" name="quiet_zone" form="qr-form" checked>
                                        <label class="form-check-label" for="opt-quiet-zone">
                                            Include Quiet Zone (recommended for scanning)
                                        </label>
                                    </div>

                                    <?php /* QR Version (module grid size) — B-055 */ ?>
                                    <div class="mb-4">
                                        <label for="opt-version" class="form-label fw-semibold">
                                            <i class="fa-solid fa-table-cells me-1" aria-hidden="true"></i> QR Version
                                        </label>
                                        <select class="form-select" id="opt-version" name="qr_version" form="qr-form">
                                            <option value="auto" selected>Auto (fit to data)</option>
                                            <?php
                                            // 🔢 Versions 1-40 set a fixed module grid (modules = 4 * v + 17).
                                            for ($qrVersionOption = 1; $qrVersionOption <= 40; $qrVersionOption++) {
                                                echo '<option value="' . $qrVersionOption . '">'
                                                    . 'Version ' . $qrVersionOption
                                                    . ' (' . ((4 * $qrVersionOption) + 17) . '&times;'
                                                    . ((4 * $qrVersionOption) + 17) . ')'
                                                    . '</option>';
                                            }
                                            ?>
                                        </select>
                                        <small class="text-body-secondary mt-1 d-block">
                                            Leave on <strong>Auto</strong> unless you need a fixed size. A version too small for the data will be rejected.
                                        </small>
                                    </div>

                                    <?php /* ================================================
                                         ♿ Accessible QR preset (E5 / #48)
                                         ISO/IEC 18004 + WCAG 2.1 accessibility enforcement:
                                         forced ECC H, forced quiet zone, auto-minimised
                                         version, WCAG contrast validation, and a physical
                                         print-size calculator (10:1 scan-distance rule).
                                         ================================================ */ ?>
                                    <div class="mb-2 p-3 border rounded" id="accessible-qr-panel">
                                        <div class="form-check form-switch mb-2">
                                            <input class="form-check-input" type="checkbox" role="switch"
                                                   id="opt-accessible-preset" name="preset" form="qr-form"
                                                   aria-describedby="accessible-preset-help">
                                            <label class="form-check-label fw-semibold" for="opt-accessible-preset">
                                                <i class="fa-solid fa-universal-access me-1" aria-hidden="true"></i> Accessible QR
                                            </label>
                                        </div>
                                        <small class="text-body-secondary d-block mb-3" id="accessible-preset-help">
                                            When enabled: forces Error Correction to <strong>High (30%)</strong>, forces the
                                            <strong>quiet zone</strong> on, auto-selects the smallest QR version that fits your
                                            data, and enforces WCAG 2.1 colour contrast on the foreground/background above
                                            (codes under <strong>3:1</strong> contrast are rejected; under <strong>4.5:1</strong>
                                            triggers a warning). Overrides the ECC, Quiet Zone, and QR Version choices above
                                            while enabled.
                                        </small>

                                        <?php /* 🎨 Live WCAG contrast read-out (always visible - useful even before enabling
                                             the toggle, mirrors the roadmap's "standalone" framing for the contrast check). */ ?>
                                        <div class="mb-3 cuercode-needs-js">
                                            <span class="form-label d-block fw-semibold mb-1" id="contrast-readout-label">
                                                <i class="fa-solid fa-circle-half-stroke me-1" aria-hidden="true"></i> Foreground/background contrast
                                            </span>
                                            <div id="contrast-readout" role="status" aria-live="polite"
                                                 aria-labelledby="contrast-readout-label" class="small">
                                                <span id="contrast-ratio-value">Enter colours above to see the contrast ratio.</span>
                                            </div>
                                            <div id="contrast-warning" class="alert alert-warning py-1 px-2 mt-2 mb-0 small d-none" role="alert"></div>
                                        </div>

                                        <?php /* 📏 Physical print-size calculator (10:1 scan-distance rule) */ ?>
                                        <div>
                                            <label for="opt-scan-distance" class="form-label fw-semibold">
                                                <i class="fa-solid fa-ruler me-1" aria-hidden="true"></i> Intended scan distance (cm)
                                            </label>
                                            <input type="number" class="form-control" id="opt-scan-distance" name="scan_distance_cm" form="qr-form"
                                                   min="1" max="10000" step="1" placeholder="e.g. 100"
                                                   aria-describedby="print-size-readout">
                                            <small class="text-body-secondary mt-1 d-block cuercode-needs-js" id="print-size-readout"
                                                   role="status" aria-live="polite">
                                                Enter a scan distance to see the recommended minimum print size.
                                            </small>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>
                    </div>

                </div>

                <?php /* ========================================================
                     👁️ Right Column: Preview + Download
                     ======================================================== */ ?>
                <div class="col-lg-5">
                    <div class="card shadow-sm sticky-lg-top" id="preview-card" style="top: 80px;">
                        <div class="card-header bg-transparent">
                            <div class="d-flex justify-content-between align-items-center">
                                <h2 class="h6 mb-0">
                                    <i class="fa-solid fa-eye me-1" aria-hidden="true"></i> Preview
                                </h2>
                                <span class="badge bg-secondary d-none" id="preview-status">Generating...</span>
                            </div>
                        </div>
                        <div class="card-body text-center p-4">
                            <?php /* QR Preview Container */ ?>
                            <?php if ($generatedResult === null) { ?>
                            <noscript>
                                <p class="text-body-secondary mb-0">
                                    Fill in the form and press <strong>Make my QR code</strong>: your code appears here.
                                </p>
                            </noscript>
                            <?php } ?>
                            <div id="qr-preview-container" class="qr-preview-container cuercode-needs-js" aria-live="polite" role="status">
                                <?php /* Placeholder (shown before generation) */ ?>
                                <div id="qr-preview-placeholder">
                                    <i class="fa-solid fa-qrcode fa-5x text-body-secondary opacity-25" aria-hidden="true"></i>
                                    <p class="mt-3 text-body-secondary mb-0">
                                        Enter content to generate<br>your QR code
                                    </p>
                                </div>

                                <?php /* Loading Spinner */ ?>
                                <div id="qr-preview-loading" class="d-none">
                                    <div class="spinner-border text-primary" role="status">
                                        <span class="visually-hidden">Generating...</span>
                                    </div>
                                    <p class="mt-2 text-body-secondary mb-0">Generating preview...</p>
                                </div>

                                <?php /* Generated QR Image */ ?>
                                <img id="qr-preview-image" src="" alt="QR Code Preview"
                                     class="img-fluid d-none" style="max-width: 300px;">

                                <?php /* 🗣️ #212 L4: what the preview could not hold, in plain words */ ?>
                                <p id="qr-preview-note" class="small text-body-secondary mt-2 mb-0 d-none"></p>
                                <?php /* 🔗 #27: the short link the code holds, and where it leads */ ?>
                                <p id="qr-short-link" class="small text-body-secondary mt-2 mb-0 text-break d-none"></p>
                                <?php /* 🎟️ #27: the stop codes of a visitor's codes; they stay on the page
                                     while the form changes, because each is shown only once */ ?>
                                <div id="qr-stop-codes" class="alert alert-warning small text-start text-break mt-3 mb-0 d-none" role="status">
                                    <p class="mb-2">With a stop code you can stop your QR code working, on the page
                                        <a href="/stop-link/" class="alert-link" target="_blank" rel="noopener">Stop a QR code<span class="visually-hidden"> (opens in a new tab)</span></a>.
                                        <?php echo htmlspecialchars(CUERCODE_WEB_LINK_STOP_NOTE, ENT_QUOTES, 'UTF-8'); ?></p>
                                    <ul id="qr-stop-code-list" class="mb-0 ps-3"></ul>
                                </div>

                                <?php /* Error Message */ ?>
                                <div id="qr-preview-error" class="d-none">
                                    <i class="fa-solid fa-triangle-exclamation fa-3x text-warning" aria-hidden="true"></i>
                                    <p class="mt-2 text-danger mb-0" id="qr-preview-error-text"></p>
                                </div>
                            </div>

                            <?php if ($generatedResult !== null && $generatedResult['success']) { ?>
                            <?php /* Server-side generated result (no-JS fallback) */ ?>
                            <div id="qr-server-result" class="mt-3">
                                <?php
                                // 📄 #195 M3: a PDF is a document, not a picture: offered as
                                //    a download. SVG markup becomes a data address for <img>.
                                $serverResultSrc = (string) $generatedResult['data'];
                                if (!str_starts_with($serverResultSrc, 'data:')) {
                                    $serverResultSrc = 'data:image/svg+xml;base64,' . base64_encode($serverResultSrc);
                                }
                                ?>
                                <?php if ($generatedResult['mimeType'] === 'application/pdf') { ?>
                                <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars($serverResultSrc, ENT_QUOTES, 'UTF-8'); ?>" download="cuercode-qr.pdf">
                                    <i class="fa-solid fa-file-pdf me-1" aria-hidden="true"></i> Download the PDF
                                </a>
                                <?php } else { ?>
                                <img src="<?php echo htmlspecialchars($serverResultSrc, ENT_QUOTES, 'UTF-8'); ?>"
                                     alt="Generated QR Code" class="img-fluid" style="max-width: 300px;">
                                <?php
                                // 📥 #198: the Download button needs JavaScript; this link does not.
                                $serverResultExtensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];
                                $serverResultExtension  = 'png';
                                if (isset($serverResultExtensions[$generatedResult['mimeType']])) {
                                    $serverResultExtension = $serverResultExtensions[$generatedResult['mimeType']];
                                }
                                ?>
                                <p class="mt-2 mb-0">
                                    <a class="btn btn-outline-primary" href="<?php echo htmlspecialchars($serverResultSrc, ENT_QUOTES, 'UTF-8'); ?>" download="cuercode-qr.<?php echo htmlspecialchars($serverResultExtension, ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download the picture
                                    </a>
                                </p>
                                <?php } ?>
                                <?php /* ♿ #198: the Accessible QR checks, shown with the code (the live
                                     read-outs need JavaScript). */ ?>
                                <?php if ($noScriptAccessibleMeta !== null) { ?>
                                <p class="small mt-2 mb-0">
                                    Foreground/background contrast: <?php echo htmlspecialchars((string) $noScriptAccessibleMeta['contrast_ratio'], ENT_QUOTES, 'UTF-8'); ?>:1<?php if (isset($noScriptAccessibleMeta['contrast_level']) && $noScriptAccessibleMeta['contrast_level'] === 'warning') { echo htmlspecialchars(' - below the 4.5:1 WCAG AA level; a darker foreground or lighter background is easier to scan.', ENT_QUOTES, 'UTF-8'); } ?>
                                </p>
                                <?php if (isset($noScriptAccessibleMeta['recommended_print_size_mm']) && $noScriptAccessibleMeta['recommended_print_size_mm'] !== null) { ?>
                                <p class="small mb-0">
                                    Print it at least <?php echo htmlspecialchars((string) $noScriptAccessibleMeta['recommended_print_size_mm'], ENT_QUOTES, 'UTF-8'); ?> mm wide for that scan distance.
                                </p>
                                <?php } ?>
                                <?php } ?>
                                <?php if (isset($generatedResult['shortLink']) && $generatedResult['shortLink']['used'] === true) { ?>
                                <?php /* 🔗 #27: the short link the code holds, and where it leads */ ?>
                                <p class="small text-body-secondary mt-2 mb-0 text-break">
                                    Your code holds <?php echo htmlspecialchars((string) $generatedResult['shortLink']['url'], ENT_QUOTES, 'UTF-8'); ?>, which leads to
                                    <?php echo htmlspecialchars((string) $generatedResult['shortLink']['destination'], ENT_QUOTES, 'UTF-8'); ?>. <?php echo htmlspecialchars(CUERCODE_WEB_LINK_NOTE, ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                                <?php } ?>
                                <?php if (isset($generatedResult['shortLink']['stop_code'])) { ?>
                                <?php /* 🎟️ #27: shown this once to a visitor without an account */ ?>
                                <div class="alert alert-warning small text-start text-break mt-3 mb-0">
                                    <p class="mb-2">Your stop code: <strong class="font-monospace user-select-all"><?php echo htmlspecialchars((string) $generatedResult['shortLink']['stop_code'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
                                    <p class="mb-0">With it you can stop this QR code working, on the page <a href="/stop-link/" class="alert-link">Stop a QR code</a>.
                                        <?php echo htmlspecialchars(CUERCODE_WEB_LINK_STOP_NOTE, ENT_QUOTES, 'UTF-8'); ?></p>
                                </div>
                                <?php } ?>
                                <?php if (isset($generatedResult['notes']) && is_array($generatedResult['notes'])) { ?>
                                <?php foreach ($generatedResult['notes'] as $generatedNote) { ?>
                                <p class="small text-body-secondary mt-2 mb-0"><?php echo htmlspecialchars((string) $generatedNote, ENT_QUOTES, 'UTF-8'); ?></p>
                                <?php } ?>
                                <?php } ?>
                                <?php if ($generatorUser !== null) { ?>
                                <?php /* 💾 #232: the Save button beside it needs JavaScript; that page does not. */ ?>
                                <p class="small mt-2 mb-0">This code is not saved yet. You can save it on <a href="/account/#unsaved-section">your account page</a>.</p>
                                <?php } ?>
                            </div>
                            <?php } elseif ($generatedResult !== null && !$generatedResult['success']) { ?>
                            <div class="alert alert-danger mt-3">
                                <i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i>
                                <?php
                                if (isset($generatedResult['error'])) {
                                    echo htmlspecialchars($generatedResult['error'], ENT_QUOTES, 'UTF-8');
                                } else {
                                    echo htmlspecialchars('Generation failed.', ENT_QUOTES, 'UTF-8');
                                }
                                ?>
                            </div>
                            <?php } ?>
                        </div>
                        <div class="card-footer bg-transparent">
                            <?php /* 🚫 #198: without JavaScript the form is sent with this button. */ ?>
                            <noscript>
                                <div class="d-grid">
                                    <button type="submit" form="qr-form" class="btn btn-primary btn-lg">
                                        <i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i> Make my QR code
                                    </button>
                                </div>
                            </noscript>
                            <?php /* Download + Save Controls */ ?>
                            <div class="d-grid gap-2 cuercode-needs-js">
                                <button type="button" class="btn btn-primary btn-lg" id="btn-download" disabled>
                                    <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download QR Code
                                </button>
                                <?php /* ============================================================
                                     💾 "Save to my account" (Epic E3 stage 2b, #52/#24)
                                     Claims the next-generated code into the visitor's account via
                                     POST /api/v1/save. Anonymous visitors are prompted to sign in
                                     first (never a silent no-op); a plan-limit 402 response shows
                                     the aria-disabled upgrade prompt below rather than failing
                                     silently. Disabled (not hidden) until a preview exists, mirroring
                                     #btn-download's own gating so both controls behave consistently.
                                     ============================================================ */ ?>
                                <button type="button" class="btn btn-outline-primary btn-lg" id="btn-save-account" disabled
                                        aria-describedby="save-account-status">
                                    <i class="fa-solid fa-bookmark me-1" aria-hidden="true"></i>
                                    <span id="btn-save-account-label">
                                        <?php echo (function_exists('currentUser') && currentUser() !== null) ? 'Save to my account' : 'Sign in to save'; ?>
                                    </span>
                                </button>
                                <?php if ($generatorKeepHint !== '') { ?>
                                <p id="save-account-hint" class="form-text text-center mt-0 mb-0"><?php echo htmlspecialchars($generatorKeepHint, ENT_QUOTES, 'UTF-8'); ?></p>
                                <?php } ?>
                                <div id="save-account-status" class="form-text text-center d-none" role="status" aria-live="polite"></div>
                                <?php /* ♿ Upgrade prompt: rendered disabled-looking but NEVER hidden
                                     when the caller's saved_codes plan limit is reached (a 402
                                     response from POST /save) - see cuercode-generator.js
                                     handleSaveToAccount(). */ ?>
                                <div id="save-account-upgrade" class="alert alert-warning d-none d-flex justify-content-between align-items-center flex-wrap gap-2 mb-0 mt-2" role="alert">
                                    <span>You've reached your plan's saved-codes limit.</span>
                                    <a href="/pricing/" id="save-account-upgrade-link" class="btn btn-sm btn-outline-primary">See plans</a>
                                </div>
                            </div>
                            <div class="text-center mt-2 cuercode-needs-js">
                                <small class="text-body-secondary">
                                    Format: <span id="download-format-label">PNG</span>
                                    &middot; Size: <span id="download-size-label"><?php echo htmlspecialchars($defaults['size'], ENT_QUOTES, 'UTF-8'); ?>px</span>
                                </small>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </section>

    <?php /* ====================================================================
         📦 Bulk Generate Panel (FG-003) - CSV / JSON -> ZIP download
         ====================================================================
         A simple, accessible panel for generating many QR codes at once.
         Paste a CSV (header row + data rows) or a JSON body, see a live count
         preview, then submit to download a ZIP. The endpoint is synchronous and
         anonymous-capable (POST /api/v1/bulk-generate). Without JavaScript the
         panel degrades to an explanatory note plus a documentation link.
         ==================================================================== */ ?>
    <section class="py-4 border-top" id="bulk-section" aria-labelledby="bulk-heading">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-9">
                    <div class="card shadow-sm">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0" id="bulk-heading">
                                <i class="fa-solid fa-layer-group me-2" style="color: var(--cuercode-primary);" aria-hidden="true"></i>
                                Bulk generate
                            </h2>
                        </div>
                        <div class="card-body">
                            <p class="text-body-secondary">
                                Generate many QR codes at once and download them as a single ZIP file.
                                Paste a <strong>CSV</strong> (a header row with a <code>type</code> column
                                plus one or more input columns) or a <strong>JSON</strong> body with an
                                <code>items</code> array.
                            </p>

                            <?php /* ⛔ No-JS fallback: explain the API directly. */ ?>
                            <noscript>
                                <div class="alert alert-info" role="note">
                                    <i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>
                                    Bulk generation needs JavaScript in this panel. You can still use it
                                    directly by sending a <code>POST</code> request to
                                    <code>/api/v1/bulk-generate</code> with a JSON body
                                    (<code>Content-Type: application/json</code>). See the API
                                    documentation for the request format.
                                </div>
                            </noscript>

                            <?php /* 📥 Input mode + file upload row */ ?>
                            <div class="row g-3 align-items-end mb-3">
                                <div class="col-sm-4">
                                    <label for="bulk-input-mode" class="form-label">
                                        <i class="fa-solid fa-table-list me-1" aria-hidden="true"></i> Input format
                                    </label>
                                    <select class="form-select" id="bulk-input-mode" aria-describedby="bulk-input-mode-help">
                                        <option value="csv" selected>CSV (header + rows)</option>
                                        <option value="json">JSON (items array)</option>
                                    </select>
                                    <div id="bulk-input-mode-help" class="form-text">
                                        Choose how your pasted data is interpreted.
                                    </div>
                                </div>
                                <div class="col-sm-5">
                                    <label for="bulk-file" class="form-label">
                                        <i class="fa-solid fa-file-arrow-up me-1" aria-hidden="true"></i> Upload a file (optional)
                                    </label>
                                    <input type="file" class="form-control" id="bulk-file"
                                           accept=".csv,.json,.txt,text/csv,application/json,text/plain"
                                           aria-describedby="bulk-file-help">
                                    <div id="bulk-file-help" class="form-text">
                                        A <code>.csv</code> or <code>.json</code> file fills the box below.
                                    </div>
                                </div>
                                <div class="col-sm-3">
                                    <label for="bulk-format" class="form-label">
                                        <i class="fa-solid fa-image me-1" aria-hidden="true"></i> Output format
                                    </label>
                                    <select class="form-select" id="bulk-format" aria-label="Shared output format for all items">
                                        <option value="" selected>Per-item / default</option>
                                        <option value="png">PNG</option>
                                        <option value="jpg">JPG</option>
                                        <option value="webp">WebP</option>
                                        <option value="gif">GIF</option>
                                        <option value="svg">SVG</option>
                                        <option value="pdf">PDF</option>
                                    </select>
                                </div>
                            </div>

                            <?php /* 📝 Data textarea */ ?>
                            <div class="mb-2">
                                <label for="bulk-data" class="form-label">
                                    <i class="fa-solid fa-pen-to-square me-1" aria-hidden="true"></i> Bulk data
                                </label>
                                <textarea class="form-control font-monospace" id="bulk-data" rows="8"
                                          spellcheck="false"
                                          aria-describedby="bulk-data-help bulk-count"
                                          placeholder="type,input.url&#10;url,https://example.com&#10;url,https://example.org"></textarea>
                                <div id="bulk-data-help" class="form-text">
                                    CSV example: a <code>type</code> column plus <code>input.&lt;field&gt;</code>
                                    columns (e.g. <code>input.url</code>). JSON example:
                                    <code>{ "items": [ { "type": "url", "input": { "url": "https://example.com" } } ] }</code>.
                                </div>
                            </div>

                            <?php /* 🔢 Count preview + status (polite live region) */ ?>
                            <div id="bulk-count" class="small text-body-secondary mb-3" aria-live="polite" role="status">
                                No items detected yet.
                            </div>

                            <div id="bulk-error" class="alert alert-danger d-none" role="alert"></div>
                            <div id="bulk-success" class="alert alert-success d-none" role="status"></div>

                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-primary" id="bulk-submit">
                                    <i class="fa-solid fa-file-zipper me-1" aria-hidden="true"></i>
                                    Generate ZIP
                                </button>
                                <button type="button" class="btn btn-outline-secondary" id="bulk-clear">
                                    <i class="fa-solid fa-eraser me-1" aria-hidden="true"></i>
                                    Clear
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <?php /* ====================================================================
         📊 QR Types Data (passed to JavaScript)
         ==================================================================== */ ?>
    <script>
        <?php /**
         * 📊 QR Code Types Data - Loaded from database
         * Used by cuercode-generator.js for dynamic form field rendering.
         * @see tblQRCodeTypes
         */ ?>
        var CueRCodeConfig = {
            types: <?php echo json_encode($qrTypes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
            logos: <?php echo json_encode($predefinedLogos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
            defaults: <?php echo json_encode($defaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
            apiBase: '/api/v1',
            csrfToken: <?php
            if (function_exists('generateCSRFToken')) {
                echo json_encode(generateCSRFToken());
            } else {
                echo json_encode('');
            }
            ?>,
            <?php /* 👤 Epic E3 stage 2b (#52/#24): whether the visitor already has an
               authenticated account session - drives the "Save to my account"
               button's behaviour (save directly vs. prompt to sign in). */ ?>
            isLoggedIn: <?php echo json_encode(function_exists('currentUser') && currentUser() !== null); ?>,
            <?php /* 🔗 #27: said under a code that holds a short link */ ?>
            shortLinkNote: <?php echo json_encode(CUERCODE_WEB_LINK_NOTE, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
            <?php /* 🗓️ #232: the zone the "kept until" date is shown in, as on every page */ ?>
            timeZone: <?php echo json_encode(date_default_timezone_get()); ?>
        };
    </script>

<?php
// ==============================================================================
// 🦶 Include Footer
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
