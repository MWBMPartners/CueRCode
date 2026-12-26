<?php
/**
 * ==============================================================================
 * 🆘 CueRCode - Emergency recovery page for a locked-out Global Admin (#234)
 * ==============================================================================
 *
 * Path: public_html/admin-recovery/index.php
 *
 * An ordinary "page not found" unless a valid recovery file is in this live
 * copy's private _auth_keys/ folder (decision 0116). With one, it asks for
 * the recovery code and a new password. All the rules are in
 * _functions/fn_admin_recovery.php; this page checks the form was really sent
 * from here, shows the answer, and works without JavaScript.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#234)
 * @see         _functions/fn_admin_recovery.php
 * @see         docs/INSTALL.md - "Locked out: emergency recovery"
 */

// ==============================================================================
// 🚀 Load the application, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_recovery.php';

$recoveryOffer = adminRecoveryOffer($_SERVER);
if (!$recoveryOffer['ok']) {
    adminRenderNotFoundAndExit();
}

adminSendSecurityHeaders();

$recoveryMessages = [];
$recoveryShowForm = true;
$recoveryDone     = false;
$recoverySignedIn = false;

// ==============================================================================
// 📤 POST: one attempt
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // 🔤 Only plain text is taken from the form.
    $recoveryFields = ['recovery_code' => '', 'new_password' => '', 'new_password_confirm' => ''];
    foreach (array_keys($recoveryFields) as $recoveryFieldName) {
        if (isset($_POST[$recoveryFieldName]) && is_string($_POST[$recoveryFieldName])) {
            $recoveryFields[$recoveryFieldName] = $_POST[$recoveryFieldName];
        }
        unset($_POST[$recoveryFieldName]);
    }

    $recoveryOrigin = null;
    if (isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN'])) {
        $recoveryOrigin = $_SERVER['HTTP_ORIGIN'];
    }
    $recoveryHost = '';
    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $recoveryHost = $_SERVER['HTTP_HOST'];
    }

    if (!adminPostCsrfValid() || !adminOriginIsAllowed($recoveryOrigin, $recoveryHost, true)) {
        http_response_code(403);
        $recoveryMessages[] = ['type' => 'danger', 'text' => 'This form had expired. Nothing was checked or changed. Please fill it in again.'];
    } elseif (trim($recoveryFields['recovery_code']) === '') {
        // 🈳 An empty box is a slip, not a guess, so it is not counted.
        http_response_code(422);
        $recoveryMessages[] = ['type' => 'danger', 'text' => 'Paste your recovery code.'];
    } else {
        $recoveryResult = adminRecoveryAttempt(
            $_SERVER,
            $recoveryFields['recovery_code'],
            $recoveryFields['new_password'],
            $recoveryFields['new_password_confirm']
        );

        if ($recoveryResult['outcome'] === 'not_found') {
            adminRenderNotFoundAndExit();
        }

        if ($recoveryResult['outcome'] === 'done') {
            $recoveryDone     = true;
            $recoveryShowForm = false;

            // ✉️ Never undoes the recovery, whatever happens to the emails.
            adminRecoveryNotifyAdmins($recoveryResult['email']);

            // 🚪 Signed in here with the new password, because the ordinary
            //    form may be closed by a broken human check.
            $recoverySignIn = loginUser(
                $recoveryResult['email'],
                $recoveryFields['new_password'],
                getClientIP(),
                (string) adminAuditRequestContext()['userAgent']
            );
            // 🔐 #218: the recovery turned a second step off; should one be
            //    asked for all the same, the page must not say "signed in".
            $recoverySignedIn = ($recoverySignIn['success'] === true && !isset($recoverySignIn['data']['second_step_required']));
        } else {
            $recoveryStatusCodes = ['wrong' => 403, 'closed' => 403, 'limited' => 429, 'password' => 422, 'busy' => 503, 'failed' => 503];
            http_response_code($recoveryStatusCodes[$recoveryResult['outcome']]);
            $recoveryShowForm   = ($recoveryResult['outcome'] !== 'closed');
            $recoveryMessages[] = ['type' => 'danger', 'text' => $recoveryResult['message']];
        }
    }
    unset($recoveryFields);
}

$recoveryMinLength = adminCliPasswordMinLength();

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Emergency admin recovery';
$pageDescription = 'Set a new password for a locked-out Global Admin account.';
$pageNoIndex     = true;
$bodyClass       = 'page-account page-admin-recovery';
$pageCSS         = [];
$pageJS          = [];

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-8 col-lg-6">
                    <div class="card shadow-sm">
                        <div class="card-body p-4">
                            <h1 class="h3 fw-bold mb-3 text-center">Emergency admin recovery</h1>

                            <?php echo adminRenderMessages($recoveryMessages); ?>

                            <?php if ($recoveryDone) { ?>
                                <div class="alert alert-success" role="status">
                                    <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
                                    Your new password is set, and the recovery file has been used up and deleted.
                                </div>
                                <p>
                                    Removed from your account: <?php echo adminEscape(adminCliRemovedSummary($recoveryResult['removed'])); ?>
                                    Your account page lets you make new API keys, link Google or Microsoft again and turn the second sign-in step on again.
                                </p>
                                <p>A notice is sent to every Global Admin once email is working.</p>
                                <?php if ($recoverySignedIn) { ?>
                                <p>You are signed in. If a broken setting locked you out, put it right in Settings before you sign out.</p>
                                <div class="d-grid">
                                    <a href="/admin/" class="btn btn-primary btn-lg">Open the admin area</a>
                                </div>
                                <?php } else { ?>
                                <div class="d-grid">
                                    <a href="/login/" class="btn btn-primary btn-lg">Sign in with your new password</a>
                                </div>
                                <?php } ?>
                            <?php } elseif ($recoveryShowForm) { ?>
                                <p>
                                    A recovery file is in place. It stops working at
                                    <?php echo adminEscape(gmdate('H:i', $recoveryOffer['expiresAt'])); ?> UTC.
                                    Type the code that was made with it, and choose a new password.
                                </p>

                                <form method="POST" action="/admin-recovery/" autocomplete="off">
                                    <?php echo csrfField(); ?>

                                    <div class="mb-3">
                                        <label for="recovery-code" class="form-label">Recovery code</label>
                                        <input type="password" class="form-control" id="recovery-code" name="recovery_code"
                                               autocomplete="off" autocapitalize="none" spellcheck="false" required maxlength="200"
                                               aria-describedby="recovery-code-help">
                                        <div id="recovery-code-help" class="form-text">The 64 letters and numbers you kept when you made the file.</div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="recovery-new-password" class="form-label">New password</label>
                                        <input type="password" class="form-control" id="recovery-new-password" name="new_password"
                                               autocomplete="new-password" required minlength="<?php echo (int) $recoveryMinLength; ?>" maxlength="256"
                                               aria-describedby="recovery-password-help">
                                        <div id="recovery-password-help" class="form-text">At least <?php echo (int) $recoveryMinLength; ?> characters, and not a common password.</div>
                                    </div>

                                    <div class="mb-4">
                                        <label for="recovery-new-password-confirm" class="form-label">Confirm new password</label>
                                        <input type="password" class="form-control" id="recovery-new-password-confirm" name="new_password_confirm"
                                               autocomplete="new-password" required minlength="<?php echo (int) $recoveryMinLength; ?>" maxlength="256">
                                    </div>

                                    <p class="small text-body-secondary mb-3">
                                        This signs the account out everywhere, switches off its API keys and removes its linked
                                        Google and Microsoft sign-ins and passkeys. The second sign-in step is turned off too. Every Global Admin is told by email.
                                    </p>

                                    <div class="d-grid">
                                        <button type="submit" class="btn btn-primary btn-lg">Set the new password</button>
                                    </div>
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
