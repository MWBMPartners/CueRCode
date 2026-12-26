<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - The second step of signing in (#218, decision 0139)
 * ==============================================================================
 *
 * Path: public_html/login/second-step/index.php
 *
 * Everybody whose account has the second step on comes here after the first
 * half: the password, Google, Microsoft or the emailed link. Nobody is signed in
 * yet; the browser's session on the server only notes whose first half was right
 * (secondStepWaiting()). An authenticator code, a passkey or a recovery code
 * finishes signing in (secondStepSignIn(), which also counts and limits tries).
 *
 * The page never shows whose account it is. Without JavaScript the codes work;
 * passkeys need it.
 *
 * @package     CueRCode
 * @subpackage  Pages / Account
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         _functions/fn_second_step.php
 * @see         public_html/assets/js/cuercode-passkeys.js
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_pricing.php';

header('Cache-Control: no-store');

// ==============================================================================
// 🚪 Is anybody waiting here?
// ==============================================================================

// ➡️ The page to go on to, when the sign-in page's script brought it along.
if (isset($_GET['next']) && secondStepWaiting() !== null) {
    secondStepNextPage(resolveSafeSameSiteRedirect($_GET['next'], '/account/'));
}

$stepWaiting = secondStepWaiting();
$stepProblem = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $stepCsrf = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $stepCsrf = $_POST['csrf_token'];
    }

    if (!validateCSRFToken($stepCsrf)) {
        $stepProblem = 'Your session has expired. Please try again.';
    } elseif (isset($_POST['start_again'])) {
        secondStepWaitingForget();
        header('Location: /login/', true, 303);
        exit;
    } elseif ($stepWaiting !== null) {
        $stepResult = secondStepSignIn(secondStepMethodPosted($_POST), $_POST);
        if ($stepResult['ok']) {
            header('Location: ' . $stepResult['next'], true, 303);
            exit;
        }
        $stepProblem = $stepResult['message'];
        if ($stepResult['reason'] === 'limited' || $stepResult['reason'] === 'locked') {
            http_response_code(429);
        } elseif ($stepResult['reason'] === 'unavailable') {
            http_response_code(503);
        }
        $stepWaiting = secondStepWaiting();
    }
}

if ($stepWaiting === null && $stepProblem === '') {
    // 🚪 Signed in already, or nothing was started (or it took too long).
    if (currentUser() !== null) {
        header('Location: /account/', true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: /login/', true, 303);
        exit;
    }
    $stepProblem = 'That took too long. Please sign in again.';
}

// ==============================================================================
// 🧰 What this account can use
// ==============================================================================
$stepMethods        = null;
$stepPasskeyOptions = null;

if ($stepWaiting !== null) {
    $stepUserID  = (int) $stepWaiting['userID'];
    $stepMethods = secondStepMethods($stepUserID);
    if ($stepMethods === null) {
        http_response_code(503);
        $stepProblem = 'This page cannot be shown just now. Please try again in a minute.';
    } else {
        $stepSite = secondStepPasskeySite();
        $stepIDs  = secondStepPasskeyIDs($stepMethods['passkeys'], $stepSite['id']);
        if ($stepIDs !== []) {
            $stepPasskeyOptions = passkeyOptionsUse($stepIDs, secondStepChallengeMake('sign_in', $stepUserID), $stepSite['id']);
        }
    }
}
// 🛟 The box for a recovery code is open when it is the only way, and stays open
//    after a wrong one.
$stepRecoveryOpen = ($stepMethods !== null && $stepMethods['apps'] === [] && $stepPasskeyOptions === null)
    || ($stepProblem !== '' && secondStepMethodPosted($_POST) === 'recovery');
$stepContact = pricingContactLink(null, getConfig('site_email', ''));

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$pageTitle       = 'Finish Signing In: One More Step';
$pageDescription = 'Finish signing in to CueRCode with a code or a passkey.';
$pageNoIndex     = true;
$bodyClass       = 'page-account page-login-second-step';
$pageCSS         = [];
$pageJS          = [];
if ($stepPasskeyOptions !== null) {
    $pageJS = ['/assets/js/cuercode-passkeys.js'];
}
$stepCodeDescribed = 'second-step-code-help';
if ($stepProblem !== '') {
    $stepCodeDescribed = 'second-step-problem second-step-code-help';
}

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-7 col-lg-5">
                    <div class="card shadow-sm">
                        <div class="card-body p-4">
                            <h1 class="h3 fw-bold mb-3 text-center">One more step</h1>

                            <?php if ($stepProblem !== '') { ?>
                            <div class="alert alert-danger" role="alert" id="second-step-problem">
                                <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($stepProblem, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <?php } ?>

                            <?php if ($stepWaiting === null) { ?>
                            <div class="d-grid">
                                <a class="btn btn-primary btn-lg" href="/login/">Go to sign in</a>
                            </div>
                            <?php } elseif ($stepMethods !== null) { ?>
                            <p>You are not signed in yet. This account also asks for something only you have.</p>

                            <?php if ($stepPasskeyOptions !== null) { ?>
                            <?php echo secondStepPasskeyFormHtml('/login/second-step/', 'use', $stepPasskeyOptions, 'Use a passkey'); ?>
                            <?php } ?>

                            <?php if ($stepMethods['apps'] !== []) { ?>
                            <form method="POST" action="/login/second-step/" class="mb-4" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="second_step_method" value="app">
                                <div class="mb-3">
                                    <label for="second-step-code" class="form-label">Code from your authenticator app</label>
                                    <input type="text" class="form-control form-control-lg font-monospace" id="second-step-code" name="second_step_code"
                                           inputmode="numeric" autocomplete="one-time-code" maxlength="12" required
                                           aria-describedby="<?php echo $stepCodeDescribed; ?>"<?php if ($stepPasskeyOptions === null) { ?> autofocus<?php } ?>>
                                    <div class="form-text" id="second-step-code-help">The 6 digits your app shows for CueRCode.</div>
                                </div>
                                <div class="d-grid">
                                    <button type="submit" class="btn btn-primary btn-lg">
                                        <i class="fa-solid fa-right-to-bracket me-1" aria-hidden="true"></i> Sign in
                                    </button>
                                </div>
                            </form>
                            <?php } ?>

                            <details class="mb-4"<?php if ($stepRecoveryOpen) { ?> open<?php } ?>>
                                <summary>Use a recovery code instead</summary>
                                <form method="POST" action="/login/second-step/" class="mt-3" novalidate>
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="second_step_method" value="recovery">
                                    <div class="mb-3">
                                        <label for="second-step-recovery" class="form-label">Recovery code</label>
                                        <input type="text" class="form-control font-monospace" id="second-step-recovery" name="second_step_code"
                                               autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="40" required
                                               aria-describedby="second-step-recovery-help">
                                        <div class="form-text" id="second-step-recovery-help">One of the codes you saved when you turned this step on, for example ABCD-EFGH-JKMN-PQRS. Each works once.</div>
                                    </div>
                                    <button type="submit" class="btn btn-outline-primary">Sign in with this code</button>
                                </form>
                                <p class="small mt-3 mb-0">No codes left, and no app or passkey? <a href="<?php echo htmlspecialchars($stepContact, ENT_QUOTES, 'UTF-8'); ?>">Contact us</a>. We have to be sure it is you before we can help.</p>
                            </details>

                            <form method="POST" action="/login/second-step/" class="text-center">
                                <?php echo csrfField(); ?>
                                <button type="submit" class="btn btn-link" name="start_again" value="1">Start again</button>
                            </form>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
