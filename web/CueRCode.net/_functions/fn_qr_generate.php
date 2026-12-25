<?php
/**
 * ==============================================================================
 * 🎯 CueRCode - QR Code Generation Orchestrator
 * ==============================================================================
 *
 * Path: _functions/fn_qr_generate.php
 *
 * The main entry point for QR code generation. This file orchestrates the
 * entire generation pipeline:
 *
 *   1. Validate inputs
 *   2. Build the payload (fn_qr_payloads.php)
 *   3. Build QR options (fn_qr_options.php)
 *   4. Generate the QR code via chillerlan/php-qrcode
 *   5. Post-process: logo overlay (fn_qr_logo.php)
 *   6. Post-process: frame rendering (fn_qr_frames.php)
 *   7. Generate UUID v4 for the QR code
 *   8. Save record to tblQRCodes
 *   9. Optionally save file to _uploads/qrcodes/
 *  10. Log activity
 *  11. Return result array
 *
 * Also provides:
 *   - generatePreview() for quick, smaller preview images
 *   - saveQRToFile() for saving QR images to the filesystem
 *   - generateUUIDv4() for RFC 4122 compliant UUID generation
 *
 * @package     CueRCode
 * @subpackage  QR Generation
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2
 * @see         https://php-qrcode.readthedocs.io/ chillerlan/php-qrcode documentation
 * @see         https://github.com/chillerlan/php-qrcode chillerlan/php-qrcode GitHub
 * @see         https://datatracker.ietf.org/doc/html/rfc4122 UUID v4 specification
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilenameValue = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilenameValue = '';
}
if (basename($scriptFilenameValue) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// 📐 Decision 0070 (#207): the largest picture-format code (qrCapPictureSize()).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_limits.php';
// 🙈 logErrorKind(): a failure is logged by its kind, never its message.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_log_mask.php';

// ==============================================================================
// 📦 Import QR code library class
// ==============================================================================
// @see https://www.php.net/manual/en/language.namespaces.importing.php
// ==============================================================================

use chillerlan\QRCode\QRCode;

// ==============================================================================
// 🎯 generateQRCode() - Main QR Code Generation Function
// ==============================================================================

/**
 * 🎯 Generate a complete QR code with all customizations applied
 *
 * This is the primary function for generating QR codes. It orchestrates
 * the entire pipeline from input validation through to file saving and
 * activity logging.
 *
 * The returned array contains all information needed to display or
 * download the generated QR code.
 *
 * @param string $typeName      The QR code type (e.g., 'url', 'vcard', 'wifi')
 * @param array  $inputData     Type-specific input data (e.g., ['url' => 'https://example.com'])
 * @param array  $customization Visual customization options:
 *   - 'format'        (string)  Output format: png, jpg, gif, webp, svg, pdf
 *   - 'size'          (int)     Target size in pixels (default: 800)
 *   - 'ecc'           (string)  Error correction level: L, M, Q, H
 *   - 'fg_color'      (string)  Foreground colour as hex
 *   - 'bg_color'      (string)  Background colour as hex
 *   - 'marker_color'  (string)  Finder pattern colour as hex
 *   - 'pattern'       (string)  Module shape: square, round, dot
 *   - 'logo'          (mixed)   Logo input (ID, base64, or path)
 *   - 'logo_size_pct' (int)     Logo size as % of QR code
 *   - 'transparent'   (bool)    Transparent background
 *   - 'gradient'      (array)   SVG gradient config
 *   - 'frame_style'   (string)  Frame style name
 *   - 'frame_label'   (string)  Frame label text
 *   - 'frame_color'   (string)  Frame colour as hex
 *   - 'save_file'     (bool)    Whether to save to filesystem (default: true)
 *
 * @return array Result array:
 *   - 'success'  (bool)        Whether generation was successful
 *   - 'uuid'     (string)      UUID v4 identifier for this QR code
 *   - 'data'     (string)      Base64 data URI (PNG, JPG, GIF, WebP, PDF) or raw SVG markup
 *   - 'notes'    (array)       Plain-words notes about choices the picture could not hold (#195 M3)
 *   - 'mimeType' (string)      MIME type of the output
 *   - 'filePath' (string|null) Absolute file path if saved to disk
 *   - 'payload'  (string)      The encoded payload data
 *   - 'error'    (string|null) Error message if generation failed
 *
 * @see https://php-qrcode.readthedocs.io/en/main/Usage/Quickstart.html
 *
 * @param bool   $store         False makes the code and keeps nothing: no
 *                              row in tblQRCodes, no picture file, no id
 *                              ('uuid' stays ''). A separate argument, not
 *                              a customisation value, so a request's
 *                              customisation can never switch it.
 * @param int|null $keepDays    How long its maker asked for it to be kept
 *                              (#232), already checked: codeKeepForNew()
 * @param string|null $externalRef The app's own reference for it, already
 *                              checked: appReferenceOrRefuse()
 * @param bool   $webLinks      True: a web-link code may hold a short link, while
 *                              a Global Admin has that switched on. The answer's
 *                              'shortLink' then says whether it does
 * @param array  $webLinkOptions See webLinkStart() (fn_web_links.php)
 *
 * @example
 *   $result = generateQRCode('url', ['url' => 'https://example.com'], [
 *       'format'   => 'png',
 *       'size'     => 1000,
 *       'ecc'      => 'H',
 *       'fg_color' => '#333333',
 *       'logo'     => 5,
 *   ]);
 *
 *   if ($result['success']) {
 *       echo '<img src="' . $result['data'] . '" alt="QR Code">';
 *   } else {
 *       echo 'Error: ' . $result['error'];
 *   }
 */
function generateQRCode(string $typeName, array $inputData, array $customization = [], bool $store = true, ?int $keepDays = null, #[\SensitiveParameter] ?string $externalRef = null, bool $webLinks = false, #[\SensitiveParameter] array $webLinkOptions = []): array
{
    // 📌 Initialise the result array with default (error) values
    $result = [
        'success'  => false,
        'uuid'     => '',
        'data'     => '',
        'mimeType' => '',
        'filePath' => null,
        'payload'  => '',
        'error'    => null,
        // 🗣️ #206 L2: when it failed, what a VISITOR may be shown (plain
        //    words, never a library's own message). 'error' keeps the full
        //    detail for the programming interface and the logs.
        'visitorError' => null,
        // 🗣️ #195 M3: plain-words notes about what the picture could not
        //    hold (for example a print layout leaves the logo out).
        'notes'    => [],
        // 🔗 'short_link' for the answer; null while the switch is off.
        'shortLink' => null,
    ];

    // ==================================================================
    // 📌 Step 1: Validate inputs
    // ==================================================================
    try {
        // ❌ Validate type name
        if (trim($typeName) === '') {
            throw new \InvalidArgumentException('QR code type name is required.');
        }

        // ❌ Validate input data
        if (empty($inputData)) {
            throw new \InvalidArgumentException('Input data is required for QR code generation.');
        }

        // 📌 Sanitise input data if sanitizeInput() is available
        // @see fn_validation.php - sanitizeInput()
        if (function_exists('sanitizeInput')) {
            foreach ($inputData as $key => $value) {
                if (is_string($value)) {
                    // 📌 Note: we use the raw value for payload building,
                    // but sanitise for storage. Some payloads (URLs, vCards)
                    // need special characters preserved.
                    $inputData[$key] = $value;
                }
            }
        }
    } catch (\InvalidArgumentException $e) {
        $result['error']        = $e->getMessage();
        $result['visitorError'] = qrGenerationVisitorError($e, 'input');
        if (function_exists('logError')) {
            logError('warning', 'QR generation input validation failed', logErrorKind($e));
        }
        return $result;
    }

    // ==================================================================
    // 📌 Step 2: Build the payload
    // @see fn_qr_payloads.php - buildQRPayload()
    // ==================================================================
    try {
        if (!function_exists('buildQRPayload')) {
            throw new \RuntimeException(
                'Payload builder not available. Ensure fn_qr_payloads.php is loaded.'
            );
        }

        $payload = buildQRPayload($typeName, $inputData);
        $result['payload'] = $payload;
    } catch (\Throwable $e) {
        $result['error']        = 'Failed to build QR code payload: ' . $e->getMessage();
        $result['visitorError'] = qrGenerationVisitorError($e, 'input');
        if (function_exists('logError')) {
            logError('error', 'QR payload build failed', logErrorKind($e), [
                'typeName' => logKnownTypeName($typeName),
            ]);
        }
        return $result;
    }

    // ==================================================================
    // 🔗 Steps 3 to 6: draw it. While web-link codes get a short link, the
    //    picture holds that short address instead of the web address, and the
    //    link is made once the picture exists (fn_web_links.php).
    // ==================================================================
    $drawWith = static function (string $text) use ($typeName, $inputData, $customization, $store, $result): array {
        return qrDrawCode($typeName, $inputData, $text, $customization, $store, $result);
    };
    $link = ['state' => 'off'];
    if ($webLinks) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
        $linked = webLinkDrawn($typeName, $payload, $webLinkOptions, $drawWith);
        $link   = $linked['link'];
        $drawn  = $linked['drawn'];
    } else {
        $drawn = $drawWith($payload);
    }
    if ($link['state'] === 'refused') {
        // 🛑 A harmful address: no code at all.
        $result['error']        = $link['message'];
        $result['visitorError'] = $link['message'];
        $result['errorCode']    = $link['errorCode'];
        $result['httpCode']     = $link['httpCode'];
        return $result;
    }
    if ($drawn['ok'] !== true) {
        return $drawn['result'];
    }
    $result        = $drawn['result'];
    $qrOutput      = $drawn['output'];
    $customization = $drawn['customization'];
    $format        = $drawn['format'];
    $mimeType      = $drawn['mimeType'];
    $fileExtension = $drawn['fileExtension'];
    $frameStyle    = $drawn['frameStyle'];
    $webLinkID     = null;
    if ($link['state'] === 'live') {
        // 🔗 What is stored as this code's contents is what the picture holds.
        $payload               = $link['print'];
        $result['payload']     = $payload;
        $webLinkID             = (int) $link['row']['redirectID'];
        $result['shortLink']   = webLinkAnswer($link['print'], '', $link['address']);
    } elseif ($link['state'] === 'direct') {
        $result['shortLink'] = $link['answer'];
        if ($link['note'] !== '') {
            $result['notes'][] = $link['note'];
        }
    }

    // ==================================================================
    // 🔐 Step 6c (#225): how what is kept must be written. Asked before the
    //    id is made, so a code that cannot be stored safely gets none.
    // ==================================================================
    $write = null;
    if ($store) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
        $write = contentStorePrepareWrite();
        if ($write['mode'] === 'none') {
            // 🔗 A dynamic code's picture has to be kept, so it is refused.
            if (strtolower(trim($typeName)) === 'dynamic_url') {
                $result['error']        = 'The picture cannot be stored safely just now, so it was not made. Please try again later.';
                $result['visitorError'] = $result['error'];
                return $result;
            }
            $store            = false;
            $result['stored'] = false;
            $result['notes'][] = CUERCODE_CONTENT_NOT_KEPT_NOTE;
        }
    }

    // ==================================================================
    // 📌 Step 7: Generate UUID v4
    // @see https://datatracker.ietf.org/doc/html/rfc4122
    // ==================================================================
    // 🗄️ An unkept code gets no id: there would be nothing to find with it.
    $uuid = '';
    if ($store) {
        $uuid = generateUUIDv4();
    }
    $result['uuid'] = $uuid;

    // ==================================================================
    // 📌 Step 8: Format the output data
    // For raster formats and PDF, encode as base64 data URI.
    // For SVG, return the raw content.
    // 🐛 #195 M3: a real PDF is binary, which cannot travel in a JSON
    //    answer as it is (the "PDF" used to be SVG text), so it is a
    //    data address like the raster formats.
    // ==================================================================
    if ($format === 'svg') {
        // 📌 SVG: return raw content
        $result['data'] = $qrOutput;
    } else {
        // 📌 Raster formats and PDF: encode as base64 data URI for HTML embedding
        // @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs
        // @see https://www.php.net/manual/en/function.base64-encode.php
        $result['data'] = 'data:' . $mimeType . ';base64,' . base64_encode($qrOutput);
    }

    // ==================================================================
    // 📌 Step 9: Save record to tblQRCodes
    // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    // ==================================================================
    $accountGone = false;
    $qrCodeId    = null;
    if ($store) {
        $qrCodeId = saveQRCodeRecord($uuid, $typeName, $payload, $customization, $format, $accountGone, $write, $keepDays, $externalRef, $webLinkID);
        // 🔐 #225: encrypting failed part-way, so nothing was kept: say so
        //    rather than give an id that leads nowhere.
        if ($qrCodeId === null && !$accountGone && $write['mode'] === 'sealed') {
            $store             = false;
            $uuid              = '';
            $result['uuid']    = '';
            $result['stored']  = false;
            $result['notes'][] = CUERCODE_CONTENT_NOT_KEPT_NOTE;
        }
    }

    // ==================================================================
    // 📌 Step 10: Optionally save file to _uploads/qrcodes/
    // @see fn_qr_generate.php - saveQRToFile()
    // ==================================================================
    if (isset($customization['save_file'])) {
        $saveFile = (bool) $customization['save_file'];
    } else {
        $saveFile = true;
    }
    // 🔗 A dynamic code's picture always has to be kept.
    $isDynamic = (strtolower(trim($typeName)) === 'dynamic_url');
    if ($isDynamic) {
        $saveFile = true;
    }
    $fileWanted = $saveFile;

    // 🗑️ No record, no picture: nothing would know the file is there, so
    //    nothing could ever remove it (store = false, an erased account, or
    //    a failed write).
    if ($qrCodeId === null) {
        $saveFile = false;
    }

    if ($saveFile) {
        try {
            $filePath = qrStorePicture($qrOutput, $uuid, $fileExtension, $write);
            $result['filePath'] = $filePath;

            // 📌 Update the database record with the file path
            if ($filePath !== null && !updateQRCodeFilePath($qrCodeId, $filePath)) {
                $result['filePath'] = null;
            }
        } catch (\Throwable $e) {
            // ⚠️ File save failed - log but don't fail the generation
            if (function_exists('logError')) {
                logError('warning', 'QR code file save failed', logErrorKind($e));
            }
        }
    }

    // 🛡️ A picture that was not written is never reported as kept: the record
    //    just made is removed and the answer says so. A dynamic code's picture
    //    is then a failure.
    if ($store && $fileWanted && $result['filePath'] === null && function_exists('dbQuery')) {
        if ($qrCodeId !== null) {
            qrDiscardUnkeptCode($qrCodeId);
        }
        if ($isDynamic) {
            $result['uuid']         = '';
            $result['data']         = '';
            $result['error']        = 'The picture could not be stored, so it was not made. Please try again later.';
            $result['visitorError'] = $result['error'];
            return $result;
        }
        $store            = false;
        $qrCodeId         = null;
        $uuid             = '';
        $result['uuid']   = '';
        $result['stored'] = false;
        $result['notes'][] = CUERCODE_CONTENT_NOT_KEPT_NOTE;
    }

    // 🔗 The link is in use from now on. (A stored code did this in the same
    //    step that stored it.) An account erased meanwhile has no link, so its
    //    code would lead nowhere: it is not handed over.
    if ($webLinkID !== null && $qrCodeId === null) {
        $inUse = (!$accountGone && webLinkHandOver($link));
        if (!$inUse) {
            webLinkDrop($link, true, 'not_handed_over');
            $result['uuid']         = '';
            $result['data']         = '';
            $result['shortLink']    = null;
            $result['error']        = 'The short link could not be finished, so no QR code was made. Please try again.';
            $result['visitorError'] = $result['error'];
            return $result;
        }
        if (!$store) {
            $result['notes'][] = CUERCODE_WEB_LINK_ADDRESS_KEPT_NOTE;
        }
    }
    // 🎟️ A visitor without an account gets a stop code, shown this once.
    if ($webLinkID !== null && $link['row']['ownerUserID'] === null) {
        $stopCode = webLinkGiveStopCode($webLinkID);
        if ($stopCode !== '') {
            $result['shortLink']['stop_code'] = $stopCode;
        }
    }

    // ==================================================================
    // 📌 Step 11: Log activity
    // @see fn_activity_log.php - logActivity()
    // ==================================================================
    if (function_exists('logActivity')) {
        $logDetails = [
            'uuid'          => $uuid,
            'typeName'      => $typeName,
            'format'        => $format,
            'payloadLength' => strlen($payload),
            'hasLogo'       => !empty($customization['logo']),
            'hasFrame'      => ($frameStyle !== 'none'),
        ];
        // 🗄️ An unkept code: the entry says so, names no id and does not
        //    record how long its contents were.
        if (!$store) {
            unset($logDetails['uuid'], $logDetails['payloadLength']);
            $logDetails['stored'] = false;
        }
        logActivity(
            'qr_generated',
            'Generated ' . strtoupper($format) . ' QR code for type: ' . $typeName,
            'qr_code',
            $qrCodeId,
            $logDetails
        );
    }

    // ✅ Generation successful
    $result['success'] = true;

    return $result;
}

// ==============================================================================
// ✏️ qrDrawCode() - Steps 3 to 6 of generateQRCode(): the picture itself
// ==============================================================================

/**
 * ✏️ Draw one code. Nothing is stored and nobody is asked anything, so it can
 *    be done again when the text has to change (a short code was taken).
 *
 * @param string               $typeName
 * @param array                $inputData     Only for a print layout's caption
 * @param string               $payload       The text the picture holds
 * @param array                $customization
 * @param bool                 $store         False: less is logged about a failure
 * @param array<string, mixed> $result        generateQRCode()'s answer so far
 * @return array{ok: bool, result: array<string, mixed>, output?: string, customization?: array, format?: string,
 *         mimeType?: string, fileExtension?: string, frameStyle?: string} ok false: the reason is in result
 */
function qrDrawCode(string $typeName, array $inputData, #[\SensitiveParameter] string $payload, array $customization, bool $store, array $result): array
{
    // ==================================================================
    // 📌 Step 3: Build QR options
    // @see fn_qr_options.php - buildQROptions()
    // ==================================================================
    if (isset($customization['format'])) {
        $genFormatValue = $customization['format'];
    } else {
        $genFormatValue = 'png';
    }
    $format = strtolower(trim($genFormatValue));

    // 📐 Decision 0070 (#207): a picture format (PNG, JPEG, GIF, WebP) is
    //    drawn at most qrPictureMaxSize() pixels (3,000 by default, a Global
    //    Admin setting): a 4,000-pixel PNG does not fit in the memory a
    //    shared host gives one request. Done HERE, where every picture is
    //    drawn, so it holds on every way in (website, no-JavaScript form,
    //    API, bulk, dynamic codes and their kept styles). A larger size is
    //    drawn at the cap - never refused - and the answer says so, pointing
    //    to SVG or PDF (both up to 4,000). The kept record says the size drawn.
    $pictureCap    = qrCapPictureSize($customization);
    $customization = $pictureCap['customization'];
    if ($pictureCap['note'] !== null) {
        $result['notes'][] = $pictureCap['note'];
    }

    // 📄 #195 M3: a PDF in a print layout (accessible caption, tactile,
    //    label sheet) draws the code in plain squares, dark on white: the
    //    choices it cannot hold are left out of the drawing and the record,
    //    and the answer says so in plain words.
    $pdfLayout = 'standard';
    if ($format === 'pdf' && function_exists('normalisePdfLayout')) {
        if (isset($customization['pdf_layout'])) {
            $pdfLayout = normalisePdfLayout($customization['pdf_layout']);
        }
        if ($pdfLayout !== 'standard') {
            $printLayout = qrPrintLayoutCustomization($customization);
            $customization = $printLayout['customization'];
            if ($printLayout['leftOut']) {
                $result['notes'][] = CUERCODE_QR_PRINT_LAYOUT_NOTE;
            }
        }
    }

    // 🖼️ #195 M3: a standard PDF with a logo, a frame or a see-through
    //    background is drawn as the same picture as the preview (PNG) and
    //    put on a PDF page; any other PDF is drawn as shapes (vector).
    $drawFormat = $format;
    if ($format === 'pdf' && $pdfLayout === 'standard' && qrPdfNeedsPicture($customization)) {
        $drawFormat = 'png';
    }

    // 🖼️ #212 L4: an SVG logo this server cannot draw into a picture is left
    //    out (no empty square in the middle), and the answer says so. Before
    //    the options are built, so no space is kept for it, and the kept
    //    record says what was drawn.
    if ($drawFormat !== 'svg' && function_exists('qrLeaveOutUndrawableLogo')) {
        $leftOut       = qrLeaveOutUndrawableLogo($customization, $drawFormat);
        $customization = $leftOut['customization'];
        if ($leftOut['note'] !== null) {
            $result['notes'][] = $leftOut['note'];
        }
    }

    // 🧠 #197 M1: that picture is drawn at most CUERCODE_QR_PDF_PICTURE_MAX_PX
    //    wide and enlarged on the PDF page; $drawOverrides changes only the
    //    DRAWING, never the customisation that is answered or kept.
    $drawOverrides = ['format' => $drawFormat];
    $pdfPageScale  = 1.0;
    if ($drawFormat !== $format) {
        $pdfPicturePlan          = qrPdfPicturePlan($customization);
        $drawOverrides['size']   = $pdfPicturePlan['size'];
        $pdfPageScale            = $pdfPicturePlan['pageScale'];
    }

    try {
        if (!function_exists('buildQROptions')) {
            throw new \RuntimeException(
                'Options builder not available. Ensure fn_qr_options.php is loaded.'
            );
        }

        // 📌 Pass the payload length to options builder for scale calculation
        $customization['payload'] = $payload;

        // 📌 If a logo is specified but ECC is not set to H, upgrade it
        // Logo overlays require high error correction for reliable scanning.
        if (!empty($customization['logo'])) {
            if (isset($customization['ecc'])) {
                $currentEccValue = $customization['ecc'];
            } else {
                $currentEccValue = 'M';
            }
            $currentEcc = strtoupper(trim($currentEccValue));
            if ($currentEcc !== 'H') {
                $customization['ecc'] = 'H';
            }
        }

        $qrOptions = buildQROptions(array_merge($customization, $drawOverrides));
    } catch (\Throwable $e) {
        $result['error']        = 'Failed to build QR code options: ' . $e->getMessage();
        $result['visitorError'] = qrGenerationVisitorError($e, 'options');
        if (function_exists('logError')) {
            logError('error', 'QR options build failed', logErrorKind($e));
        }
        return ['ok' => false, 'result' => $result];
    }

    // ==================================================================
    // 📌 Step 4: Generate the QR code
    // @see https://php-qrcode.readthedocs.io/en/main/Usage/Quickstart.html
    // ==================================================================
    try {
        // 📌 Create the QRCode instance with our configured options
        // @see https://github.com/chillerlan/php-qrcode
        // 🔳 #194: qrCodeRendererFor() uses CueRCode's writers for solid
        //    corner markers when buildQROptions() chose them.
        $qrcode = qrCodeRendererFor($qrOptions);

        // 📌 Render the QR code from the payload string
        // The render() method returns a string (binary image data or SVG markup).
        $qrOutput = $qrcode->render($payload);
    } catch (\Throwable $e) {
        $result['error']        = 'QR code generation failed: ' . $e->getMessage();
        $result['visitorError'] = qrGenerationVisitorError($e, 'drawing');
        if (function_exists('logError')) {
            $renderLog = [
                'typeName' => logKnownTypeName($typeName),
                'format'   => $format,
            ];
            // 🗄️ An unkept code: not even the length of what it holds.
            if ($store) {
                $renderLog['payloadLength'] = strlen($payload);
            }
            logError('error', 'QR code render failed', logErrorKind($e), $renderLog);
        }
        return ['ok' => false, 'result' => $result];
    }

    // ==================================================================
    // ♿ Step 4a: Accessible/tactile/Avery PDF layout composition (E5 / #49)
    // Only applies when format === 'pdf' AND a non-'standard' pdf_layout was
    // requested. 'standard' (the default/absent case) is a COMPLETE NO-OP -
    // $qrOutput stays the PDF (or, for a logo, frame or see-through
    // background, the picture put on a PDF page in Step 6b, #195 M3) from
    // Step 4 above. A composition failure falls back to the standard PDF
    // already in $qrOutput rather than failing the whole generation.
    // @see fn_qr_accessible_pdf.php - normalisePdfLayout(), renderAccessiblePdfLayout()
    // ==================================================================
    if ($format === 'pdf') {
        // 📌 $pdfLayout was read in Step 3 (#195 M3).
        if ($pdfLayout !== 'standard' && function_exists('renderAccessiblePdfLayout')) {
            try {
                if (function_exists('deriveAccessiblePdfCaptionText')) {
                    $accessibleCaptionText = deriveAccessiblePdfCaptionText($typeName, $inputData, $payload);
                } else {
                    $accessibleCaptionText = $payload;
                }

                $qrOutput = renderAccessiblePdfLayout(
                    $pdfLayout,
                    $payload,
                    $accessibleCaptionText,
                    $qrOptions,
                    $customization
                );
            } catch (\Throwable $e) {
                // ⚠️ Layout composition failed - fall back to the standard
                //    chillerlan PDF (already generated above) rather than
                //    failing the whole request over a print-layout error.
                if (function_exists('logError')) {
                    logError(
                        'warning',
                        'Accessible PDF layout composition failed - falling back to standard PDF',
                        logErrorKind($e),
                        ['pdf_layout' => $pdfLayout]
                    );
                }
            }
        }
    }

    // ==================================================================
    // 📌 Determine output format details
    // @see fn_qr_options.php - mapOutputFormat()
    // ==================================================================
    if (function_exists('mapOutputFormat')) {
        $formatMapping = mapOutputFormat($format);
    } else {
        $formatMapping = ['mimeType' => 'image/png', 'fileExtension' => 'png'];
    }

    $mimeType      = $formatMapping['mimeType'];
    $fileExtension = $formatMapping['fileExtension'];
    $result['mimeType'] = $mimeType;

    // ==================================================================
    // 📌 Step 5: Post-process - Logo overlay (if specified)
    // @see fn_qr_logo.php - overlayLogoOnRaster(), overlayLogoOnSVG()
    // ==================================================================
    if (!empty($customization['logo'])) {
        // 📌 Declared before the try so the finally block below can always see it.
        $logoPath = null;
        try {
            // 📌 Resolve the logo path
            if (function_exists('getLogoPath')) {
                $logoPath = getLogoPath($customization['logo']);
            }

            if ($logoPath !== null) {
                if (isset($customization['logo_size_pct'])) {
                    $logoSizePctVal = (int) $customization['logo_size_pct'];
                } else {
                    $logoSizePctVal = 20;
                }

                if (isset($customization['logo_padding'])) {
                    $logoPaddingVal = (bool) $customization['logo_padding'];
                } else {
                    $logoPaddingVal = true;
                }

                if (isset($customization['logo_padding_pct'])) {
                    $logoPaddingPctVal = (int) $customization['logo_padding_pct'];
                } else {
                    $logoPaddingPctVal = 15;
                }

                if (isset($customization['logo_padding_shape'])) {
                    $logoPaddingShapeVal = $customization['logo_padding_shape'];
                } else {
                    $logoPaddingShapeVal = 'circle';
                }

                $logoConfig = [
                    'size_pct'      => $logoSizePctVal,
                    'padding'       => $logoPaddingVal,
                    'padding_pct'   => $logoPaddingPctVal,
                    'padding_shape' => $logoPaddingShapeVal,
                    'output_format' => $drawFormat,
                ];

                // 📌 $drawFormat: a PDF with a logo is drawn as PNG first (#195 M3).
                if ($drawFormat === 'svg') {
                    // 📌 SVG logo overlay
                    if (function_exists('overlayLogoOnSVG')) {
                        $qrOutput = overlayLogoOnSVG($qrOutput, $logoPath, $logoConfig);
                    }
                } elseif ($drawFormat !== 'pdf') {
                    // 📌 Raster logo overlay (PNG, JPG, GIF, WEBP)
                    if (function_exists('overlayLogoOnRaster')) {
                        $beforeLogo = $qrOutput;
                        $qrOutput   = overlayLogoOnRaster($qrOutput, $logoPath, $logoConfig);
                        // 🗣️ #212 L4: never a silent empty square - the logo
                        //    could not be drawn after all (it was loaded as
                        //    nothing), so say so.
                        if ($qrOutput === $beforeLogo) {
                            $result['notes'][] = CUERCODE_QR_LOGO_NOT_DRAWN_NOTE;
                        }
                        unset($beforeLogo);
                    }
                }
            } else {
                // 🗣️ #212 L4: the logo could not even be found or saved.
                $result['notes'][] = CUERCODE_QR_LOGO_NOT_DRAWN_NOTE;
            }
        } catch (\Throwable $e) {
            // ⚠️ Logo overlay failed - continue without logo
            // The QR code itself is still valid; the logo is a nice-to-have.
            if (function_exists('logError')) {
                logError('warning', 'Logo overlay failed', logErrorKind($e));
            }
        } finally {
            // 🧹 Codex C5 finding 3: delete the temp file a base64 logo was
            //    written to, now that it has been drawn (whatever happened).
            if (function_exists('cleanUpLogoPath')) {
                cleanUpLogoPath($customization['logo'], $logoPath);
            }
        }
    }

    // ==================================================================
    // 📌 Step 6: Post-process - Frame rendering (if specified)
    // @see fn_qr_frames.php - addFrameToRaster(), addFrameToSVG()
    // ==================================================================
    if (isset($customization['frame_style'])) {
        $frameStyleValue = $customization['frame_style'];
    } elseif (isset($customization['frame'])) {
        $frameStyleValue = $customization['frame'];
    } else {
        $frameStyleValue = 'none';
    }
    $frameStyle = strtolower(trim($frameStyleValue));

    if ($frameStyle !== 'none' && $frameStyle !== '') {
        try {
            // 📌 Build the frame configuration
            $frameConfig = [];
            if (function_exists('getFrameConfig')) {
                $frameConfig = getFrameConfig($customization);
            }
            // 📏 #194: an SVG frame draws the code at the size asked for
            //    (#197 M1: a PDF's picture at the size it is drawn at).
            if (isset($drawOverrides['size'])) {
                $frameConfig['qrSize'] = cuercodeClampInt((int) $drawOverrides['size'], 100, 8000);
            } elseif (isset($customization['size'])) {
                $frameConfig['qrSize'] = cuercodeClampInt((int) $customization['size'], 100, 8000);
            } else {
                $frameConfig['qrSize'] = 800;
            }

            if (isset($frameConfig['style'])) {
                $frameConfigStyleVal = $frameConfig['style'];
            } else {
                $frameConfigStyleVal = 'none';
            }
            if (!empty($frameConfig) && $frameConfigStyleVal !== 'none') {
                if ($drawFormat === 'svg') {
                    // 📌 SVG frame rendering
                    if (function_exists('addFrameToSVG')) {
                        $qrOutput = addFrameToSVG($qrOutput, $frameConfig);
                    }
                } elseif ($drawFormat !== 'pdf') {
                    // 📌 Raster frame rendering (a PDF with a frame is drawn as PNG first, #195 M3)
                    if (function_exists('addFrameToRaster')) {
                        $qrOutput = addFrameToRaster($qrOutput, $frameConfig, $drawFormat);
                    }
                }
            }
        } catch (\Throwable $e) {
            // ⚠️ Frame rendering failed - continue without frame
            if (function_exists('logError')) {
                logError('warning', 'Frame rendering failed', logErrorKind($e));
            }
        }
    }

    // ==================================================================
    // 📄 Step 6b (#195 M3): the picture drawn for a PDF goes on a PDF page.
    //    Failing here fails the request: a PNG is never handed out as a PDF.
    // ==================================================================
    if ($drawFormat !== $format) {
        try {
            $qrOutput = qrPdfFromPicture($qrOutput, $pdfPageScale);
        } catch (\Throwable $e) {
            $result['error']        = 'The PDF could not be made: ' . $e->getMessage();
            $result['visitorError'] = qrGenerationVisitorError($e, 'pdf');
            if (function_exists('logError')) {
                logError('error', 'QR picture could not be put on a PDF page', logErrorKind($e));
            }
            return ['ok' => false, 'result' => $result];
        }
    }

    return [
        'ok'            => true,
        'result'        => $result,
        'output'        => $qrOutput,
        'customization' => $customization,
        'format'        => $format,
        'mimeType'      => $mimeType,
        'fileExtension' => $fileExtension,
        'frameStyle'    => $frameStyle,
    ];
}

// ==============================================================================
// 👁️ generatePreview() - Generate a quick preview QR code
// ==============================================================================

/**
 * 👁️ Generate a quick preview QR code image
 *
 * Creates a smaller, simpler QR code suitable for real-time preview
 * in the UI. The preview:
 *   - Is always PNG format
 *   - Is always 300px target size
 *   - Is not saved to disk
 *   - Is not recorded in the database
 *   - Still applies logo and frame customizations
 *
 * @param string $typeName      The QR code type
 * @param array  $inputData     Type-specific input data
 * @param array  $customization Visual customization options
 *
 * @return array Same structure as generateQRCode() but without uuid, filePath, or DB record
 *
 * @example
 *   $preview = generatePreview('url', ['url' => 'https://example.com'], [
 *       'fg_color' => '#333333',
 *       'pattern'  => 'round',
 *   ]);
 *
 *   if ($preview['success']) {
 *       echo '<img src="' . $preview['data'] . '" alt="Preview">';
 *   }
 */
function generatePreview(string $typeName, array $inputData, array $customization = [], bool $webLinks = false): array
{
    // 📌 Initialise the result array
    $result = [
        'success'  => false,
        'uuid'     => '',
        'data'     => '',
        'mimeType' => 'image/png',
        'filePath' => null,
        'payload'  => '',
        'error'    => null,
        // 🗣️ #212 L4: what the preview could not hold, in plain words.
        'notes'    => [],
        // 🔗 As in generateQRCode().
        'shortLink' => null,
    ];

    // ==================================================================
    // 📌 Override customization for preview settings
    // ==================================================================
    $customization['format']    = 'png';
    $customization['size']      = 300;
    $customization['save_file'] = false;

    // 🖼️ #212 L4: an SVG logo this server cannot draw into a picture is left
    //    out of the (PNG) preview, with no empty square, and the preview says so.
    if (function_exists('qrLeaveOutUndrawableLogo')) {
        $leftOut       = qrLeaveOutUndrawableLogo($customization, 'png');
        $customization = $leftOut['customization'];
        if ($leftOut['note'] !== null) {
            $result['notes'][] = $leftOut['note'];
        }
    }

    // ==================================================================
    // 📌 Build the payload
    // ==================================================================
    try {
        if (!function_exists('buildQRPayload')) {
            throw new \RuntimeException('Payload builder not available.');
        }

        $payload = buildQRPayload($typeName, $inputData);

        // 🔗 A code that will hold a short link is drawn with a sample address
        //    of the same length. No link is made for a preview.
        if ($webLinks) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
            $previewLink = webLinkPreview($typeName, $payload);
            $payload     = $previewLink['print'];
            $result['shortLink'] = $previewLink['answer'];
            if ($previewLink['note'] !== '') {
                $result['notes'][] = $previewLink['note'];
            }
        }
        $result['payload'] = $payload;
    } catch (\Throwable $e) {
        $result['error'] = 'Preview payload build failed: ' . $e->getMessage();
        return $result;
    }

    // ==================================================================
    // 📌 Build QR options
    // ==================================================================
    try {
        if (!function_exists('buildQROptions')) {
            throw new \RuntimeException('Options builder not available.');
        }

        $customization['payload'] = $payload;

        // 📌 Upgrade ECC for logo previews
        if (!empty($customization['logo'])) {
            $customization['ecc'] = 'H';
        }

        $qrOptions = buildQROptions($customization);
    } catch (\Throwable $e) {
        $result['error'] = 'Preview options build failed: ' . $e->getMessage();
        return $result;
    }

    // ==================================================================
    // 📌 Generate the QR code
    // ==================================================================
    try {
        $qrcode   = qrCodeRendererFor($qrOptions);
        $qrOutput = $qrcode->render($payload);
    } catch (\Throwable $e) {
        $result['error'] = 'Preview QR generation failed: ' . $e->getMessage();
        return $result;
    }

    // ==================================================================
    // 📌 Post-process: Logo overlay
    // ==================================================================
    if (!empty($customization['logo'])) {
        // 📌 Declared before the try so the finally block below can always see it.
        $logoPath = null;
        try {
            if (function_exists('getLogoPath')) {
                $logoPath = getLogoPath($customization['logo']);
            }

            if ($logoPath !== null && function_exists('overlayLogoOnRaster')) {
                if (isset($customization['logo_size_pct'])) {
                    $prevLogoSizePctVal = (int) $customization['logo_size_pct'];
                } else {
                    $prevLogoSizePctVal = 20;
                }

                if (isset($customization['logo_padding_shape'])) {
                    $prevLogoPadShapeVal = $customization['logo_padding_shape'];
                } else {
                    $prevLogoPadShapeVal = 'circle';
                }

                $logoConfig = [
                    'size_pct'      => $prevLogoSizePctVal,
                    'padding'       => true,
                    'padding_pct'   => 15,
                    'padding_shape' => $prevLogoPadShapeVal,
                    'output_format' => 'png',
                ];
                $beforeLogo = $qrOutput;
                $qrOutput   = overlayLogoOnRaster($qrOutput, $logoPath, $logoConfig);
                // 🗣️ #212 L4: never a silent empty square.
                if ($qrOutput === $beforeLogo) {
                    $result['notes'][] = CUERCODE_QR_LOGO_NOT_DRAWN_NOTE;
                }
                unset($beforeLogo);
            }
        } catch (\Throwable $e) {
            // ⚠️ Logo overlay failed in preview - continue without logo
        } finally {
            // 🧹 Codex C5 finding 3: delete the base64 logo's temp file.
            if (function_exists('cleanUpLogoPath')) {
                cleanUpLogoPath($customization['logo'], $logoPath);
            }
        }
    }

    // ==================================================================
    // 📌 Post-process: Frame rendering
    // ==================================================================
    if (isset($customization['frame_style'])) {
        $prevFrameStyleValue = $customization['frame_style'];
    } elseif (isset($customization['frame'])) {
        $prevFrameStyleValue = $customization['frame'];
    } else {
        $prevFrameStyleValue = 'none';
    }
    $frameStyle = strtolower(trim($prevFrameStyleValue));

    if ($frameStyle !== 'none' && $frameStyle !== '') {
        try {
            if (function_exists('getFrameConfig') && function_exists('addFrameToRaster')) {
                $frameConfig = getFrameConfig($customization);
                if (isset($frameConfig['style'])) {
                    $prevFrameConfigStyle = $frameConfig['style'];
                } else {
                    $prevFrameConfigStyle = 'none';
                }
                if ($prevFrameConfigStyle !== 'none') {
                    $qrOutput = addFrameToRaster($qrOutput, $frameConfig, 'png');
                }
            }
        } catch (\Throwable $e) {
            // ⚠️ Frame rendering failed in preview - continue without frame
        }
    }

    // ==================================================================
    // 📌 Format output as base64 data URI
    // @see https://www.php.net/manual/en/function.base64-encode.php
    // ==================================================================
    $result['data']    = 'data:image/png;base64,' . base64_encode($qrOutput);
    $result['success'] = true;

    return $result;
}

// ==============================================================================
// 💾 saveQRToFile() - Save QR code image to filesystem
// ==============================================================================

/**
 * 💾 Save a QR code image to the _uploads/qrcodes/ directory
 *
 * Saves the QR code image data to a file named {uuid}.{extension}
 * in the application's uploads/qrcodes directory.
 *
 * @param string $imageData The raw image data (binary string or SVG markup)
 * @param string $uuid      The UUID v4 identifier for this QR code
 * @param string $format    The file extension (png, jpg, gif, webp, svg, pdf)
 *
 * @return string|null The absolute file path on success, or null on failure
 *                     (kept in the database RELATIVE to the uploads folder,
 *                     updateQRCodeFilePath(), #210)
 *
 * @see https://www.php.net/manual/en/function.file-put-contents.php
 * @see https://www.php.net/manual/en/function.is-dir.php
 * @see https://www.php.net/manual/en/function.mkdir.php
 *
 * @example
 *   $filePath = saveQRToFile($pngData, 'a1b2c3d4-e5f6-7890-abcd-ef1234567890', 'png');
 *   // Returns: '/var/www/CueRCode/_uploads/qrcodes/a1b2c3d4-e5f6-7890-abcd-ef1234567890.png'
 */
function saveQRToFile(string $imageData, string $uuid, string $format): ?string
{
    // 📌 The stored-pictures folder (decision 0080, #210): on the server the
    //    ONE folder every copy shares (fn_uploads.php, uploadsFolder()).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $uploadsDir = uploadsFolder('qrcodes');

    // 📌 Ensure the directory exists
    // @see https://www.php.net/manual/en/function.is-dir.php
    // @see https://www.php.net/manual/en/function.mkdir.php
    if (!is_dir($uploadsDir)) {
        $created = @mkdir($uploadsDir, 0755, true);
        if ($created === false) {
            if (function_exists('logError')) {
                logError('error', 'Failed to create QR codes upload directory', 'Path: ' . $uploadsDir);
            }
            return null;
        }
    }

    // 📌 Validate the format/extension
    $validExtensions = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'pdf'];
    $format = strtolower(trim($format));

    if (!in_array($format, $validExtensions, true)) {
        $format = 'png';
    }

    // 📌 Build the file path
    // Use the UUID as the filename for uniqueness and traceability.
    $fileName = $uuid . '.' . $format;
    $filePath = $uploadsDir . $fileName;

    // 📌 Write the image data to the file
    // @see https://www.php.net/manual/en/function.file-put-contents.php
    // 🖼️ #232: written under a temporary name and moved into place only when
    //    complete, so a full disk or a stopped run never leaves half a
    //    picture under the real name, or harms one already there.
    $temporary = $uploadsDir . $uuid . '.' . bin2hex(random_bytes(4)) . '.' . $format . '.tmp';
    $saved     = qrWriteWholeFile($temporary, $imageData);
    if ($saved && !@rename($temporary, $filePath)) {
        @unlink($temporary);
        $saved = false;
    }

    if (!$saved) {
        if (function_exists('logError')) {
            logError('error', 'Failed to write QR code file', 'Path: ' . $filePath);
        }
        return null;
    }

    return $filePath;
}

// ==============================================================================
// 💾 Writing a picture file whole, and a redrawn picture (#232)
// ==============================================================================

/**
 * 💾 Write a NEW file completely, or leave none.
 *
 * @param string $path  The full path; it must not exist yet
 * @param string $bytes What to write
 * @return bool True when every byte is in the file and on the disk
 */
function qrWriteWholeFile(string $path, #[\SensitiveParameter] string $bytes): bool
{
    $handle = @fopen($path, 'xb');
    if ($handle === false) {
        return false;
    }
    $written = @fwrite($handle, $bytes);
    $synced  = fflush($handle) && fsync($handle);
    $closed  = fclose($handle);
    if ($written !== strlen($bytes) || !$synced || !$closed) {
        @unlink($path);
        return false;
    }
    // 📌 Readable by the web server.
    // @see https://www.php.net/manual/en/function.chmod.php
    @chmod($path, 0644);

    return true;
}

/**
 * 💾 Write a redrawn picture that is stored readable, ALWAYS as a new file:
 *    "qrcodes/<uuid>.<8 random characters>.<ext>".
 *
 * Redraws of one code used to share one file name. Two at the same moment could
 * leave the picture of one beside the style of the other, or no picture at all,
 * and a failed one had already written over the good picture. Now the record is
 * switched to the new file only if it is still as this redraw read it, and the
 * old file goes only after that.
 *
 * @param string $bytes The picture
 * @param string $uuid  The code's qrUUID
 * @param string $ext   png, jpg, jpeg, gif, webp, svg or pdf
 * @return string|null The file's full path, or null when nothing was kept
 */
function qrSaveRedrawnPicture(#[\SensitiveParameter] string $bytes, string $uuid, string $ext): ?string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $name = $uuid . '.' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (uploadsPictureFileUuid($name) === null) {
        return null;
    }
    $folder = uploadsFolder('qrcodes');
    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
        return null;
    }
    if (!qrWriteWholeFile($folder . $name, $bytes)) {
        return null;
    }

    return $folder . $name;
}

// ==============================================================================
// 🔐 qrStorePicture() - keep a new code's picture in the right form (#225)
// ==============================================================================

/**
 * 🔐 Keep a new code's picture: encrypted when its record was, else as before.
 *
 * @param string                                          $bytes     The picture
 * @param string                                          $uuid      The code's qrUUID
 * @param string                                          $extension File extension
 * @param array{mode: string, name: string, key: string}  $write     contentStorePrepareWrite()'s answer
 * @return string|null The file's full path, or null when nothing was kept
 */
function qrStorePicture(
    #[\SensitiveParameter] string $bytes,
    string $uuid,
    string $extension,
    #[\SensitiveParameter] array $write
): ?string {
    if ($write['mode'] === 'plain') {
        return saveQRToFile($bytes, $uuid, $extension);
    }
    if ($write['mode'] !== 'sealed') {
        return null;
    }

    $path = contentStoreWritePicture($bytes, $uuid, $extension, $write['name'], $write['key']);
    if ($path === null && function_exists('logError')) {
        logError('warning', 'An encrypted picture could not be written', 'UUID: ' . $uuid);
    }

    return $path;
}

// ==============================================================================
// 🔑 generateUUIDv4() - Generate RFC 4122 UUID v4
// ==============================================================================

/**
 * 🔑 Generate a cryptographically secure RFC 4122 UUID v4
 *
 * Creates a random UUID (Universally Unique Identifier) version 4.
 * Uses random_bytes() for cryptographic randomness, then sets the
 * version and variant bits per RFC 4122 section 4.4.
 *
 * Format: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx
 * Where 'x' is any hex digit and 'y' is one of [8, 9, a, b].
 *
 * @return string The UUID v4 string (36 characters with hyphens)
 *
 * @see https://datatracker.ietf.org/doc/html/rfc4122#section-4.4
 * @see https://www.php.net/manual/en/function.random-bytes.php
 * @see https://www.php.net/manual/en/function.bin2hex.php
 * @see https://www.php.net/manual/en/function.sprintf.php
 *
 * @example
 *   $uuid = generateUUIDv4();
 *   // Returns: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890'
 */
function generateUUIDv4(): string
{
    // 📌 Generate 16 random bytes (128 bits) using cryptographic PRNG
    // @see https://www.php.net/manual/en/function.random-bytes.php
    $bytes = random_bytes(16);

    // 📌 Set version to 4 (0100 in binary)
    // Byte 6: clear the top 4 bits, set to 0100 (version 4)
    // @see https://datatracker.ietf.org/doc/html/rfc4122#section-4.4
    $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);

    // 📌 Set variant to RFC 4122 (10xx in binary)
    // Byte 8: clear the top 2 bits, set to 10 (variant 1)
    // @see https://datatracker.ietf.org/doc/html/rfc4122#section-4.4
    $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

    // 📌 Format as UUID string: xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx
    // @see https://www.php.net/manual/en/function.bin2hex.php
    // @see https://www.php.net/manual/en/function.sprintf.php
    return sprintf(
        '%s-%s-%s-%s-%s',
        bin2hex(substr($bytes, 0, 4)),   // 8 hex chars (time-low)
        bin2hex(substr($bytes, 4, 2)),   // 4 hex chars (time-mid)
        bin2hex(substr($bytes, 6, 2)),   // 4 hex chars (time-high-and-version)
        bin2hex(substr($bytes, 8, 2)),   // 4 hex chars (clock-seq)
        bin2hex(substr($bytes, 10, 6))   // 12 hex chars (node)
    );
}


// ==============================================================================
// 🗣️ qrGenerationVisitorError() - what a visitor is told when a code fails (#206 L2)
// ==============================================================================

/**
 * 🗣️ The plain-words reason a visitor is shown when generateQRCode() fails
 *    (#206 L2). PURE.
 *
 * Our own checks of the content (InvalidArgumentException, for example
 * "URL is required for URL-type QR codes.") are already plain words and are
 * shown as they are. Anything else - a message from the QR library such as
 * "code length overflow. (4012 > 152 bit)" - is never shown; the visitor
 * gets a plain sentence instead (too much content gets its own advice).
 * The full message still goes to the log and the programming interface.
 *
 * @param \Throwable $error What was thrown
 * @param string     $stage 'input', 'options', 'drawing' or 'pdf'
 * @return string
 */
function qrGenerationVisitorError(\Throwable $error, string $stage): string
{
    if ($error instanceof \InvalidArgumentException && $stage === 'input') {
        return $error->getMessage();
    }

    // 📏 The library's "too much data" messages ("code length overflow",
    //    "estimated data exceeds ... bits").
    $libraryText = strtolower($error->getMessage());
    if (str_contains($libraryText, 'overflow') || str_contains($libraryText, 'data exceeds')) {
        return 'There is too much content for one QR code. Use shorter content, a lower error-correction level, or leave the QR version on automatic.';
    }

    if ($stage === 'pdf') {
        return 'The PDF could not be made. Please try again, or choose PNG or SVG.';
    }
    if ($stage === 'input') {
        return 'The content could not be turned into a QR code. Please check it and try again.';
    }

    return 'The QR code could not be made with these settings. Please try different settings.';
}

// ==============================================================================
// 📄 PDF pictures (#195 M3)
// ==============================================================================

/** @var string What a print-layout PDF says when it leaves choices out (#195 M3). */
if (!defined('CUERCODE_QR_PRINT_LAYOUT_NOTE')) {
    define('CUERCODE_QR_PRINT_LAYOUT_NOTE', 'The accessible, tactile and label-sheet PDF layouts print the code in plain squares, in its dark colour on white, so a logo, a frame, round or dotted modules, shaped corner markers, a background colour and a see-through background are left out. Choose the Standard layout to keep them.');
}

/**
 * 🖼️ Does a STANDARD PDF need the code drawn as a picture (the same PNG
 *    as the preview) and put on the page, because PDF shapes alone cannot
 *    draw it (#195 M3)? A logo or a frame is drawn by the picture tools,
 *    and a see-through background needs a picture with see-through parts.
 *    Everything else (colours, round or dotted modules, corner-marker
 *    shapes) is drawn as shapes, which stay sharp at any print size. PURE.
 *
 * @param array<string, mixed> $customization
 * @return bool
 */
function qrPdfNeedsPicture(array $customization): bool
{
    if (!empty($customization['logo'])) {
        return true;
    }
    foreach (['frame_style', 'frame'] as $frameKey) {
        if (isset($customization[$frameKey]) && is_string($customization[$frameKey])) {
            $frame = strtolower(trim($customization[$frameKey]));
            if ($frame !== '' && $frame !== 'none') {
                return true;
            }
            // 📌 frame_style wins over the older "frame" name.
            break;
        }
    }

    return isset($customization['transparent']) && (bool) $customization['transparent'] === true;
}

/**
 * @var int The widest picture (in pixels) drawn for a PDF that needs one
 *          (#197 M1). Larger PDFs show the same picture enlarged to the size
 *          asked for, so a 4,000-pixel PDF with a logo, a frame and a
 *          see-through background stays inside a 128 MB PHP memory limit.
 *          2,000 pixels across the code is still well over 300 dots per
 *          inch when the code is printed 15 cm wide.
 */
if (!defined('CUERCODE_QR_PDF_PICTURE_MAX_PX')) {
    define('CUERCODE_QR_PDF_PICTURE_MAX_PX', 2000);
}

/**
 * 📐 The size to draw a PDF's picture at, and how much the PDF page
 *    enlarges it (#197 M1). Up to CUERCODE_QR_PDF_PICTURE_MAX_PX the picture
 *    is drawn at the size asked for (page scale 1); above it, at that
 *    limit, and the page is made larger by the same factor, so the PDF
 *    still has the size asked for. PURE.
 *
 * @param array<string, mixed> $customization Uses 'size' (default 800, as the generator)
 * @return array{size: int, pageScale: float}
 */
function qrPdfPicturePlan(array $customization): array
{
    $requested = 800;
    if (isset($customization['size']) && is_numeric($customization['size'])) {
        $requested = max(1, (int) $customization['size']);
    }
    if ($requested <= CUERCODE_QR_PDF_PICTURE_MAX_PX) {
        return ['size' => $requested, 'pageScale' => 1.0];
    }

    return ['size' => CUERCODE_QR_PDF_PICTURE_MAX_PX, 'pageScale' => (float) $requested / (float) CUERCODE_QR_PDF_PICTURE_MAX_PX];
}

/**
 * 📄 Put a PNG picture on a PDF page (#195 M3): one pixel is $pageScale
 *    points, so with the default of 1 the page is exactly the picture's
 *    size, like a shape-drawn PDF. Its see-through parts are kept.
 *
 * #197 M1: the picture is handed to FPDF from memory (CueRCodeFpdf), so no
 * temporary file exists that could be left behind if PHP stops part-way.
 *
 * @param string $png       The PNG bytes
 * @param float  $pageScale Points per picture pixel (qrPdfPicturePlan())
 * @return string The PDF bytes
 * @throws \RuntimeException When it is not a PNG, or FPDF is missing
 */
function qrPdfFromPicture(string $png, float $pageScale = 1.0): string
{
    if (!function_exists('qrFinderShapeClassesLoad')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_finder_shapes.php';
    }
    if (!class_exists('FPDF') || !qrFinderShapeClassesLoad() || !class_exists('CueRCodeFpdf', false)) {
        throw new \RuntimeException('the PDF library (FPDF) is not available');
    }
    $size = @getimagesizefromstring($png);
    if (!is_array($size) || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[1] < 1) {
        throw new \RuntimeException('the picture is not a PNG');
    }
    if ($pageScale <= 0) {
        $pageScale = 1.0;
    }
    $width  = (float) $size[0] * $pageScale;
    $height = (float) $size[1] * $pageScale;

    // 📐 FPDF turns a page size the "portrait" way round; a wider
    //    picture needs a landscape page to keep its shape.
    $orientation = 'P';
    if ($width > $height) {
        $orientation = 'L';
    }
    $pdf = new \CueRCodeFpdf($orientation, 'pt', [$width, $height]);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTitle('CueRCode QR code');
    $pdf->AddPage();
    $pdf->cuercodeImagePng($png, 0, 0, $width, $height);

    return $pdf->Output('S');
}

/**
 * ♿ The customisation a print-layout PDF (accessible caption, tactile,
 *    label sheet) is drawn from: plain squares, dark on white (#195 M3).
 *    The choices those layouts cannot hold are removed, so the code has no
 *    empty space kept for a logo that is not drawn, and the record says what
 *    was really drawn. leftOut says whether anything chosen was removed.
 *    PURE.
 *
 * @param array<string, mixed> $customization
 * @return array{customization: array<string, mixed>, leftOut: bool}
 */
function qrPrintLayoutCustomization(array $customization): array
{
    $leftOut = qrPdfNeedsPicture($customization);
    foreach (['pattern', 'marker_border', 'marker_center'] as $shapeKey) {
        if (isset($customization[$shapeKey]) && is_string($customization[$shapeKey]) && !in_array(strtolower(trim($customization[$shapeKey])), ['', 'square'], true)) {
            $leftOut = true;
        }
    }
    if (isset($customization['bg_color']) && is_string($customization['bg_color']) && !in_array(strtolower(trim($customization['bg_color'])), ['', '#fff', '#ffffff', '#ffffffff'], true)) {
        $leftOut = true;
    }

    foreach (['logo', 'logo_data', 'logo_mime', 'logo_size_pct', 'logo_padding', 'logo_padding_pct', 'logo_padding_shape', 'frame_style', 'frame', 'frame_label', 'frame_color', 'pattern', 'marker_border', 'marker_center', 'transparent', 'bg_color', 'gradient'] as $key) {
        unset($customization[$key]);
    }

    return ['customization' => $customization, 'leftOut' => $leftOut];
}

// ==============================================================================
// 🖼️ qrOptionsForStorage() - the customisation as it may be kept (#195 M1)
// ==============================================================================

/** @var string What a kept record says in place of an uploaded logo's picture (#195 M1). */
if (!defined('CUERCODE_QR_UPLOADED_LOGO_MARKER')) {
    define('CUERCODE_QR_UPLOADED_LOGO_MARKER', 'upload');
}

/**
 * 🖼️ The customisation as it may be kept in a record (tblQRCodes.qrOptions,
 *    or a log), WITHOUT the picture of an uploaded logo (#195 M1). An upload
 *    arrives as a data address (data:image/...;base64,...) twice - as the
 *    logo itself and as logo_data - and each copy can be about 2.7 MB. The
 *    privacy notice (sections 2.3 and 7.2) promises an uploaded logo is not
 *    kept beyond making the picture, so a kept record says only that an
 *    uploaded logo was used ('logo' => 'upload'); its type (logo_mime) and
 *    size stay. A logo of the site's own (a number) or an emoji is kept as it
 *    is. PURE.
 *
 * @param array<string, mixed> $customization
 * @return array<string, mixed>
 */
function qrOptionsForStorage(array $customization): array
{
    // 🧹 The second copy always goes.
    unset($customization['logo_data']);

    // 🏷️ The logo itself, when it is the picture, becomes the marker.
    if (isset($customization['logo']) && is_string($customization['logo']) && str_starts_with(ltrim($customization['logo']), 'data:')) {
        $customization['logo'] = CUERCODE_QR_UPLOADED_LOGO_MARKER;
    }

    return $customization;
}

// ==============================================================================
// 🗄️ saveQRCodeRecord() - Save QR code record to database
// ==============================================================================

/**
 * 🗄️ Save a QR code record to the tblQRCodes database table
 *
 * Stores metadata about the generated QR code including the UUID,
 * type, payload, customization settings, and format.
 *
 * @param string $uuid          The UUID v4 identifier
 * @param string $typeName      The QR code type name
 * @param string $payload       The encoded payload data
 * @param array  $customization The customization options used
 * @param string $format        The output format
 * @param bool   $accountGone   Set to true when nothing was recorded because
 *                              the maker's account is no longer active: the
 *                              caller must not keep the picture either
 * @param array|null $write     contentStorePrepareWrite()'s answer (asked here
 *                              when not given, so no caller can store readable
 *                              contents while encryption is on)
 * @param int|null $keepDays    How long its maker asked for this code to be
 *                              kept (#232), already checked: codeKeepForNew()
 * @param string|null $externalRef The app's own reference for it, already
 *                              checked: appReferenceOrRefuse(). Null: none
 * @param int|null $webLinkID   The automatic short link the picture holds. The
 *                              link comes into use together with the record
 *
 * @return int|null The inserted record ID, or null on failure
 *
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 * @see https://www.php.net/manual/en/function.json-encode.php
 */
function saveQRCodeRecord(
    string $uuid,
    string $typeName,
    #[\SensitiveParameter] string $payload,
    #[\SensitiveParameter] array $customization,
    string $format,
    bool   &$accountGone = false,
    #[\SensitiveParameter] ?array $write = null,
    ?int   $keepDays = null,
    #[\SensitiveParameter] ?string $externalRef = null,
    ?int   $webLinkID = null
): ?int {
    $accountGone = false;

    // ✅ Verify database function is available
    if (!function_exists('dbQuery')) {
        return null;
    }

    // 🔐 #225: asked before the transaction below, never inside it.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    if ($write === null) {
        $write = contentStorePrepareWrite();
    }
    if ($write['mode'] === 'none') {
        return null;
    }
    $sealed        = ($write['mode'] === 'sealed');
    $inTransaction = false;

    try {
        // 📌 Encode customization as JSON for storage
        // 🖼️ #195 M1: never with an uploaded logo's picture in it
        //    (qrOptionsForStorage(), privacy notice 2.3 and 7.2).
        // @see https://www.php.net/manual/en/function.json-encode.php
        $customizationJson = json_encode(
            qrOptionsForStorage($customization),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        // 👤 #228: who is making this code (account and API key, or neither).
        //    userID stays NULL: it means "saved", set only by POST /save.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
        $actor = requestActor();

        // 📌 Get the QR code type ID from tblQRCodeTypes
        $typeId = null;
        try {
            $typeStmt = dbQuery(
                "SELECT `typeID` FROM `tblQRCodeTypes` WHERE LOWER(`typeName`) = ? LIMIT 1",
                's',
                [strtolower($typeName)]
            );
            $typeResult = $typeStmt->get_result();
            $typeRow    = $typeResult->fetch_assoc();
            $typeStmt->close();

            if ($typeRow !== null) {
                $typeId = (int) $typeRow['typeID'];
            }
        } catch (\Throwable $e) {
            // ⚠️ Type lookup failed - continue with null typeID
        }

        // 📌 Insert the QR code record
        // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
        // 📌 Column names aligned to the canonical install.sql schema:
        //    qrUUID, qrTypeID (FK), qrPayload, qrOptions (JSON), qrOutputFormat, apiKeyID,
        //    and madeByUserID once upgrade 0046 is applied. There is no
        //    typeName/qrFormat/customizationJSON column on tblQRCodes - the type
        //    name resolves to qrTypeID above and the customisation snapshot is
        //    stored in the qrOptions JSON column. A NULL number is stored as NULL.
        $columns = '`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `qrOutputFormat`, `apiKeyID`';
        $marks   = '?, ?, ?, ?, ?, ?';
        $types   = 'sisssi';
        // 🔐 #225: an encrypted record never holds readable contents, not even
        //    for a moment: it starts empty and gets the bundle in the same
        //    transaction (the bundle names the record's number, which only the
        //    INSERT gives).
        $plainPayload = $payload;
        $plainOptions = $customizationJson;
        if ($sealed) {
            $plainPayload = '';
            $plainOptions = '{}';
        }
        $values  = [
            $uuid,
            $typeId,
            $plainPayload,
            $plainOptions,
            $format,
            $actor['apiKeyID'],
        ];
        if (qrMadeByColumnReady()) {
            $columns .= ', `madeByUserID`';
            $marks   .= ', ?';
            $types   .= 'i';
            $values[] = $actor['userID'];
        }
        // 🏷️ #210 (upgrade 0047): which copy of the site made the code. Not
        //    one of siteCopyRowTables(): the jobs on test copies must keep
        //    running before the column exists.
        if (qrSiteCopyColumnReady()) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
            $columns .= ', `siteCopy`';
            $marks   .= ', ?';
            $types   .= 's';
            $values[] = siteCopyRowValue(siteCopyValuesCopy());

            // 🗓️ #232 (the same upgrade): how long it is kept. The date is
            //    worked out by the database, on the same clock as createdAt;
            //    no days gives no date, and the code is kept.
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
            $keep     = codeKeepForNew($typeName, $actor, $keepDays);
            $columns .= ', `keepRule`, `keepUntil`';
            $marks   .= ', ?, DATE_ADD(NOW(), INTERVAL ? DAY)';
            $types   .= 'si';
            $values[] = $keep['rule'];
            $values[] = $keep['days'];
        }
        // 🔖 The app's own reference (upgrade 0064). The column is named only
        //    when there is one, so nothing else depends on the upgrade.
        if ($externalRef !== null) {
            $columns .= ', `externalRef`';
            $marks   .= ', ?';
            $types   .= 's';
            $values[] = $externalRef;
        }

        // 🗑️ A code for an account is recorded only while that account is
        //    active, checked by the SAME statement that records it: it reads
        //    the account row with a shared lock, so an erasure either sees
        //    the new row or has finished first and nothing is added.
        $sql = 'INSERT INTO `tblQRCodes` (' . $columns . ') VALUES (' . $marks . ')';
        if ($actor['userID'] !== null) {
            $sql = 'INSERT INTO `tblQRCodes` (' . $columns . ') SELECT ' . $marks
                . " FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LOCK IN SHARE MODE";
            $types   .= 'i';
            $values[] = $actor['userID'];
        }

        // 🔁 #236: a request with a repeat label: the code and the note of it in
        //    the label's row are saved together, or neither is.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
        $labelled = apiRetryIsActive();

        if ($sealed || $labelled || $webLinkID !== null) {
            getDB()->begin_transaction();
            $inTransaction = true;
        }

        $stmt = dbQuery($sql, $types, $values);

        if ($actor['userID'] !== null && $stmt->affected_rows === 0) {
            $accountGone = true;
            $stmt->close();
            if ($inTransaction) {
                getDB()->rollback();
            }
            return null;
        }

        // 📌 Get the inserted record ID
        // @see https://www.php.net/manual/en/mysqli.insert-id.php
        $insertId = $stmt->insert_id;
        $stmt->close();

        if ($sealed && $insertId > 0) {
            $bundle = contentStoreSealRow((int) $insertId, $payload, (string) $customizationJson, $write['key']);
            $seal   = dbQuery(
                'UPDATE `tblQRCodes` SET `contentSealed` = ?, `contentKeyID` = ? WHERE `qrID` = ?',
                'ssi',
                [$bundle, $write['name'], (int) $insertId]
            );
            $seal->close();
        }
        if ($labelled && $insertId > 0) {
            apiRetryAttachCode((int) $insertId);
        }
        if ($webLinkID !== null && $insertId > 0) {
            webLinkAttachToCode((int) $insertId, $webLinkID);
        }
        if ($inTransaction) {
            if ($insertId > 0) {
                getDB()->commit();
            } else {
                getDB()->rollback();
            }
            $inTransaction = false;
        }

        if ($insertId > 0) {
            return (int) $insertId;
        } else {
            return null;
        }
    } catch (\Throwable $e) {
        if ($inTransaction) {
            try {
                getDB()->rollback();
            } catch (\Throwable $rollbackError) {
                // 📌 The connection is gone: the server undoes it anyway.
                unset($rollbackError);
            }
        }
        if (function_exists('logError')) {
            logError(
                'error',
                'Failed to save QR code record',
                'UUID: ' . $uuid . ' | ' . logErrorKind($e)
            );
        }
        return null;
    }
}

// ==============================================================================
// 🏷️ qrSiteCopyColumnReady() - has upgrade 0047 added tblQRCodes.siteCopy?
// ==============================================================================

/**
 * 🏷️ Has upgrade 0047 added the siteCopy column to tblQRCodes?
 *
 * If the question itself cannot be answered the column is assumed to be there:
 * the INSERT then fails and the code is not kept, rather than a test copy's
 * code being recorded as live's by the column's default. (Not remembered, so it
 * is asked again next time.)
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function qrSiteCopyColumnReady(bool $forget = false): bool
{
    static $ready = null;

    if ($forget) {
        $ready = null;
        return false;
    }
    if ($ready !== null) {
        return $ready;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            ['tblQRCodes', 'siteCopy']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    $ready = (is_array($row) && isset($row['found']) && (int) $row['found'] === 1);

    return $ready;
}

// ==============================================================================
// 📝 updateQRCodeFilePath() - Update the file path for a QR code record
// ==============================================================================

/**
 * 📝 Update the file path column for an existing QR code record
 *
 * Called after the QR code image has been saved to disk, to record
 * the file path in the database for later retrieval and download.
 *
 * @param int    $qrCodeId The tblQRCodes record ID
 * @param string $filePath The absolute file path (stored relative to the uploads folder)
 *
 * @return bool True when the path was recorded; false when it was not, and the
 *              file has been removed (no record would ever point at it)
 *
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 */
function updateQRCodeFilePath(int $qrCodeId, string $filePath): bool
{
    if (!function_exists('dbQuery')) {
        @unlink($filePath);
        return false;
    }

    // 🖼️ #210 (decision 0080): kept relative to the uploads folder
    //    ("qrcodes/<uuid>.png"), so the same row works on every copy of the
    //    site. A path outside that folder is never stored.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $storedPath = uploadsRelativeFromAbsolute($filePath);
    if ($storedPath === null) {
        if (function_exists('logError')) {
            logError('warning', 'QR code file path not stored: outside the uploads folder', 'ID: ' . $qrCodeId);
        }
        @unlink($filePath);
        return false;
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblQRCodes` SET `qrFilePath` = ? WHERE `qrID` = ? AND `deletedAt` IS NULL",
            'si',
            [$storedPath, $qrCodeId]
        );
        $recorded = $stmt->affected_rows;
        $stmt->close();
        // 🧹 Deleted (or the account erased) while the file was written.
        if ($recorded > 0) {
            return true;
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Failed to update QR code file path',
                'ID: ' . $qrCodeId . ' | ' . $e->getMessage()
            );
        }
    }

    if (is_file($filePath) && !@unlink($filePath) && function_exists('logError')) {
        logError('warning', 'A picture with no record of its path could not be removed', 'qrID: ' . $qrCodeId);
    }

    return false;
}

// ==============================================================================
// 🗑️ qrDiscardUnkeptCode() - a record whose picture was never written
// ==============================================================================

/**
 * 🗑️ Set aside a record made moments ago whose picture could not be written:
 *    what was in it goes at once, so nothing is kept that the caller was told
 *    was not. The bare record stays, flagged as deleted (decision 0120), and
 *    nothing finds the code again. Its stored path is the mark that a
 *    half-written file may be left; the every-minute job removes that.
 *    A record already set aside (the account was erased meanwhile) is left to
 *    the erasure.
 *
 * @param int $qrCodeId The tblQRCodes record ID
 * @return void
 */
function qrDiscardUnkeptCode(int $qrCodeId): void
{
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `deletedAt` = NOW(), ' . codeRetentionBlankSql() . ' WHERE `qrID` = ? AND `deletedAt` IS NULL',
            'i',
            [$qrCodeId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A record with no picture could not be set aside', 'qrID: ' . $qrCodeId);
        }
    }
}

// ==============================================================================
// 🧹 qrRemoveFileIfCodeGone() - A picture written after its code was deleted
// ==============================================================================

/**
 * 🧹 Remove a just-written picture when its code has meanwhile been deleted
 * (by the member, by their account being erased, or because its keeping time
 * passed, when the record itself is gone too). Best effort; a failed read
 * removes nothing.
 *
 * @param int         $qrCodeId The tblQRCodes record ID
 * @param string|null $filePath The file just written
 *
 * @return void
 */
function qrRemoveFileIfCodeGone(int $qrCodeId, ?string $filePath): void
{
    if ($filePath === null || !is_file($filePath)) {
        return;
    }

    try {
        $stmt = dbQuery('SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ? LIMIT 1', 'i', [$qrCodeId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return;
    }

    // 📌 No record at all: really deleted (#232). (The read worked, or the
    //    catch above would have returned.)
    if (!is_array($row) || $row['deletedAt'] !== null) {
        @unlink($filePath);
    }
}
