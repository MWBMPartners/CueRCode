<?php
/**
 * ==============================================================================
 * 👁️ CueRCode - "This was only a preview" page (short links for web-link codes)
 * ==============================================================================
 *
 * Path: public_html/p/index.php
 *
 * WHAT IT IS (plain English):
 *   While web-link codes hold a short link (#27), no link is made for the
 *   preview on the generator page: it would make one for every key pressed.
 *   The preview holds this page's address instead, so somebody who scans it
 *   learns that they need the finished code. The path is short on purpose: the
 *   sample has to be as long as a real short link. Anything after "?" only
 *   makes up the length and is ignored.
 *
 * @package     CueRCode
 * @subpackage  Pages
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-25 (#27)
 * @see         _functions/fn_web_links.php - webLinkSampleAddress()
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../_includes/bootstrap.php';

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$pageTitle       = 'This was only a preview';
$pageDescription = 'The QR code you scanned was a preview, not the finished code.';
$pageNoIndex     = true;
$bodyClass       = 'page-legal page-preview-sample';
$pageCSS         = [];
$pageJS          = [];

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-8 text-center">
                    <p class="display-6 mb-3" aria-hidden="true"><i class="fa-solid fa-eye"></i></p>
                    <h1 class="h2 fw-bold mb-3">This was only a preview</h1>
                    <p class="lead text-body-secondary mb-3">
                        The QR code you scanned shows how a code will look. It does not lead to its web address yet.
                    </p>
                    <p class="mb-4">
                        If you are making this code, choose <strong>Download QR Code</strong> on the CueRCode page and
                        use the file you get. If somebody gave you this code, please ask them for the finished one.
                    </p>
                    <a class="btn btn-primary" href="/">
                        <i class="fa-solid fa-house me-1" aria-hidden="true"></i> Go to the CueRCode home page
                    </a>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
