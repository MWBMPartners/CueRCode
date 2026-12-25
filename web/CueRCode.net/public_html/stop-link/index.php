<?php
/**
 * ==============================================================================
 * 🛑 CueRCode - Stop a QR code with its stop code
 * ==============================================================================
 *
 * Path: public_html/stop-link/index.php
 *
 * WHAT IT IS (plain English):
 *   A visitor without an account who makes a code for a web address is shown a
 *   stop code once, with the download (#27, decision 0129). Typing it here ends
 *   the code's short link for good: people who scan it then see a page saying
 *   that the code is not in use. No account and no JavaScript are needed.
 *
 *   - A stop code works once, and only its fingerprint is stored.
 *   - A wrong code gets the same answer as a used one.
 *   - "Not found" until short links have been switched on at least once.
 *
 * @package     CueRCode
 * @subpackage  Pages
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-25 (#27)
 * @see         _functions/fn_web_links.php - webLinkStopByCode()
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_abuse_reports.php';

if (!webLinkStopPageAvailable()) {
    require __DIR__ . '/../error/404.php';
    exit;
}

// ==============================================================================
// 📤 The form, sent the normal way (no JavaScript is needed)
// ==============================================================================
$stopDone    = false;
$stopProblem = '';
$stopTyped   = '';
$stopSure    = false;

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['stop_code']) && is_string($_POST['stop_code'])) {
        $stopTyped = substr($_POST['stop_code'], 0, 60);
    }
    $stopSure = isset($_POST['sure']);
    $stopCsrf = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $stopCsrf = $_POST['csrf_token'];
    }

    if (!validateCSRFToken($stopCsrf)) {
        $stopProblem = 'Your session has expired. Please try again.';
    } elseif (webLinkStopCodeHash($stopTyped) === '') {
        $stopProblem = 'That does not look like a stop code. It has 20 letters and digits, in five groups of four.';
    } elseif (!$stopSure) {
        $stopProblem = 'Please tick the box to confirm.';
    } elseif (authRecordThenCountLinkRequest(getClientIP(), CUERCODE_WEB_LINK_STOP_ENDPOINT) > CUERCODE_WEB_LINK_STOP_TRIES_PER_HOUR) {
        http_response_code(429);
        $stopProblem = 'Too many tries from your connection in the last hour. Please try again later.';
    } else {
        $stopOutcome = webLinkStopByCode($stopTyped);
        if ($stopOutcome === 'stopped') {
            $stopDone = true;
        } elseif ($stopOutcome === 'unknown') {
            $stopProblem = 'We do not know this stop code. Please check it. If it has been used before, its QR code has already been stopped.';
        } else {
            $stopProblem = 'The QR code could not be stopped just now. Please try again in a moment.';
        }
    }
}
$stopMailbox = dynamicQrAbuseMailbox();

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
if (!headers_sent()) {
    header('Cache-Control: no-store');
}
$pageTitle       = 'Stop a QR code';
$pageDescription = 'Stop a QR code you made without an account, using its stop code.';
$pageNoIndex     = true;
$bodyClass       = 'page-account page-stop-link';
$pageCSS         = [];
$pageJS          = [];
$stopDescribed   = 'stop-code-help';
if ($stopProblem !== '') {
    $stopDescribed = 'stop-problem stop-code-help';
}

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-9 col-lg-7">
                    <div class="card shadow-sm">
                        <div class="card-body p-4">
                            <h1 class="h3 fw-bold mb-3">Stop a QR code</h1>

                            <?php if ($stopDone) { ?>
                            <div class="alert alert-success" role="status">
                                <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
                                Your QR code has been stopped. Within a few minutes, people who scan it will see a page saying that it is not in use.
                            </div>
                            <p class="mb-0">We have removed our copy of its web address, unless somebody has reported the code or our team has suspended it: then we keep the address until our team has dealt with that. <a href="/">Go to the CueRCode home page</a>.</p>
                            <?php } else { ?>
                            <p class="mb-3">
                                Did you make a QR code for a web address without an account? We showed you a stop code with it.
                                Type it here to stop that QR code working, on every copy of it.
                            </p>

                            <?php if ($stopProblem !== '') { ?>
                            <div class="alert alert-danger" role="alert" id="stop-problem">
                                <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($stopProblem, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <?php } ?>

                            <form method="POST" action="/stop-link/" novalidate>
                                <?php echo csrfField(); ?>
                                <div class="mb-3">
                                    <label for="stop-code" class="form-label">Your stop code</label>
                                    <input type="text" class="form-control font-monospace" id="stop-code" name="stop_code" maxlength="60"
                                           value="<?php echo htmlspecialchars($stopTyped, ENT_QUOTES, 'UTF-8'); ?>"
                                           autocomplete="off" autocapitalize="characters" spellcheck="false" required aria-describedby="<?php echo $stopDescribed; ?>">
                                    <div class="form-text" id="stop-code-help">For example 7KQM-2XWT-9BHD-RCFV-4NPS. Capitals, spaces and dashes do not matter.</div>
                                </div>
                                <div class="form-check mb-4">
                                    <input class="form-check-input" type="checkbox" id="stop-sure" name="sure" value="1"<?php if ($stopSure) { ?> checked<?php } ?> required>
                                    <label class="form-check-label" for="stop-sure">I understand that this cannot be undone. Copies already printed stop working too.</label>
                                </div>
                                <button type="submit" class="btn btn-danger">
                                    <i class="fa-solid fa-ban me-1" aria-hidden="true"></i> Stop this QR code
                                </button>
                            </form>

                            <p class="small text-body-secondary mt-4 mb-0">
                                Lost your stop code? We keep only a fingerprint of it, so we cannot tell you what it was.
                                <?php if ($stopMailbox !== '') { ?>If the QR code does harm, <a href="/report/">report it</a> or email <a href="mailto:<?php echo htmlspecialchars($stopMailbox, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($stopMailbox, ENT_QUOTES, 'UTF-8'); ?></a>.<?php } else { ?>If the QR code does harm, <a href="/report/">report it</a>.<?php } ?>
                            </p>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
