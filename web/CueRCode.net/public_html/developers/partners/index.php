<?php
/**
 * ==============================================================================
 * 🤝 CueRCode - Developer Portal: Planned Integrations
 * ==============================================================================
 *
 * Path: public_html/developers/partners/index.php
 *
 * Short, customer-facing page listing the integrations that are planned but not
 * available yet: Go2My.Link (short links), SIGNula (sign-in), and dynamic QR
 * codes (coming soon). It deliberately contains no internal project detail -
 * just what is planned and where to ask questions. The URL stays
 * /developers/partners/ so existing links keep working; only the visible label
 * is "Planned integrations". It will be replaced with real integration
 * documentation once an integration is actually released.
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (E6 developer portal cycle, #50)
 * @see         PROJECT_ROADMAP.md - Epic E1 (Dynamic QR / Go2My.Link) and Epic E2 (SIGNula SSO)
 * @see         https://github.com/MWBMPartners/Go2My.Link/issues/137
 * @see         https://github.com/MWBMPartners/SIGNula.id/issues/88
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// 🔗 WP4i (#171, decisions 0022 and 0028): dynamic QR codes are described as
//    available only while they are switched on (dynamic_qr_enabled).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
$developersDynamicOn = dynamicQrMasterSwitchOn();
// 🔗 #27: whether codes for an ordinary web address hold a short link now.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$developersWebLinks = webLinksSwitchOn();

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

// 📧 Contact address - same site setting the Terms page uses, with a safe default.
if (function_exists('getConfig')) {
    $result = getConfig('site_email', 'hello@cuercode.net');
    if (isset($result)) {
        $siteEmail = $result;
    } else {
        $siteEmail = 'hello@cuercode.net';
    }
} else {
    $siteEmail = 'hello@cuercode.net';
}

$pageTitle       = 'Planned integrations';
$pageDescription = 'Integrations planned for ' . $siteName . ': Go2My.Link short links, SIGNula sign-in, '
    . 'and dynamic QR codes (coming soon).';
if ($developersDynamicOn) {
    $pageDescription = 'Integrations for ' . $siteName . ': dynamic QR codes on Go2My.Link short links, and SIGNula sign-in (planned).';
}
$bodyClass       = 'page-developers page-developers-partners';
$pageCSS         = [];
$pageJS          = [];

$developersActive = 'partners';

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
                        Planned integrations
                    </h1>
                    <p class="text-body-secondary mb-4">
                        What we are planning with other MWBM Partners Ltd products. To connect an app of
                        your own, you do not have to wait: the
                        <a href="/developers/integration/">Integration Guide</a> shows how, today.
                    </p>

                    <div class="legal-content">

                        <?php /* ============================================================
                             Go2My.Link
                             ============================================================ */ ?>
                        <h2 class="h5 mt-4 mb-3">Go2My.Link (short links)</h2>
                        <?php if ($developersDynamicOn) { ?>
                        <p>
                            Go2My.Link, our short-link service, answers the short QRmy.Link addresses printed in
                            dynamic QR codes, described below.
                        </p>
                        <?php } else { ?>
                        <p>
                            We plan to use Go2My.Link, our short-link service, for dynamic QR codes, described
                            below.
                        </p>
                        <?php } ?>
                        <?php if ($developersWebLinks) { ?>
                        <p>
                            Other QR codes for an ordinary web address hold a QRmy.Link short link too, so scans pass through
                            Go2My.Link, which counts them and records the scanner's internet address and browser.
                            <code>short_link</code> in the API's answer says which address a code holds. Codes for anything
                            else, such as Wi-Fi or contact details, never use a link. See the
                            <a href="/developers/integration/#keeping-time">Integration Guide</a>.
                        </p>
                        <?php } else { ?>
                        <p>
                            We also plan to use its short links inside other QR codes for ordinary web addresses. That is
                            not switched on yet: today such a code holds your own address, so neither we nor Go2My.Link see
                            who scans it. This page will say so as soon as that changes.
                        </p>
                        <?php } ?>

                        <?php /* ============================================================
                             Our own apps
                             ============================================================ */ ?>
                        <h2 class="h5 mt-4 mb-3">Our own apps</h2>
                        <p>
                            Other apps of ours are going to make their QR codes here. They use the same API, the same
                            <a href="/developers/php-client/">PHP client</a> and the same rules as yours.
                        </p>

                        <?php /* ============================================================
                             SIGNula
                             ============================================================ */ ?>
                        <h2 class="h5 mt-4 mb-3">SIGNula (sign-in)</h2>
                        <p>
                            An integration with SIGNula is planned, so that you will be able to sign in to
                            <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> with a SIGNula
                            account. For now, you can
                            <a href="/register/">create a free account</a> directly with us.
                        </p>

                        <?php /* ============================================================
                             Dynamic QR codes
                             ============================================================ */ ?>
                        <?php if ($developersDynamicOn) { ?>
                        <h2 class="h5 mt-4 mb-3">Dynamic QR codes</h2>
                        <p>
                            Dynamic QR codes are available: their destination can be changed after the code has
                            been printed. Manage yours on <a href="/account/dynamic-codes/">My dynamic codes</a>, or
                            through the API (see the <a href="/developers/recipes/#dynamic">Integration Recipes</a>).
                        </p>
                        <?php } else { ?>
                        <h2 class="h5 mt-4 mb-3">Dynamic QR codes (coming soon)</h2>
                        <div class="alert alert-secondary" role="note">
                            <p class="mb-0">
                                <i class="fa-solid fa-hourglass-half me-1" aria-hidden="true"></i>
                                <strong>Coming soon</strong> - dynamic QR codes, whose destination you can
                                change after the code has been printed. See the
                                <a href="/developers/recipes/#dynamic" class="alert-link">Integration Recipes</a>
                                page for a short note.
                            </p>
                        </div>
                        <?php } ?>

                        <p class="mt-4 mb-0 small text-body-secondary">
                            Does your app need something the API cannot do? Email us at
                            <a href="mailto:<?php echo htmlspecialchars($siteEmail, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($siteEmail, ENT_QUOTES, 'UTF-8'); ?></a>
                            and tell us what you have in mind.
                        </p>

                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
// ==============================================================================
// 📄 Load Footer Template
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
