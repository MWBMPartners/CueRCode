<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - Admin: the second sign-in step (Global Admins only)
 * ==============================================================================
 *
 * Path: public_html/admin/second-step/index.php
 *
 * Which Global Admins have the step on, whether it is required (the switch is on
 * the settings screen), and turning it off for a member who lost their app,
 * passkeys and recovery codes.
 *
 * Safety: requireGlobalAdminPage() first; every POST checks the CSRF token and
 * the same-site Origin; turning a member's step off also needs a fresh password
 * confirmation, a reason and a tick, is written to the admin change log in the
 * same transaction, and the member is emailed. A Global Admin's step cannot be
 * turned off here. An email address is never put in an address bar.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218, decision 0139)
 * @see         _functions/fn_admin_second_step.php
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/second-step/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_second_step.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';

$stepMessages   = [];
$stepEmailBack  = '';
$stepReasonBack = '';

// ==============================================================================
// 📤 POST: turn a member's step off
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $stepCheck = adminCheckPost($adminUser, true);
    if (isset($_POST['email']) && is_string($_POST['email'])) {
        $stepEmailBack = mb_substr($_POST['email'], 0, 255, 'UTF-8');
    }
    if (isset($_POST['reason']) && is_string($_POST['reason'])) {
        $stepReasonBack = mb_substr($_POST['reason'], 0, 500, 'UTF-8');
    }

    if (!$stepCheck['ok']) {
        if ($stepCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $stepMessages[] = ['type' => 'danger', 'text' => $stepCheck['message']];
    } else {
        $stepFound = adminLimitsFindUserIdByEmail($stepEmailBack);
        if ($stepFound === null) {
            $stepMessages[] = ['type' => 'warning', 'text' => 'No account has exactly that email address. Nothing was changed.'];
        } else {
            $stepHelped = adminSecondStepHelpMember($adminUser, $stepFound, $stepReasonBack, isset($_POST['checked']) && $_POST['checked'] === '1');
            if ($stepHelped['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $stepHelped['message']);
                adminRedirect('/admin/second-step/');
            }
            $stepMessages[] = ['type' => 'danger', 'text' => $stepHelped['message']];
        }
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$stepReady    = (recordColumnReady('tblUsers', 'secondStepOnAt') === true);
$stepAdmins   = adminSecondStepAdmins();
$stepRequired = secondStepRequiredForAdmins();
$stepCanEdit  = adminReauthIsCurrent($adminUser);
$stepTimezone = adminDisplayTimezone();

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Second sign-in step: Global Admins and help for members';
$pageDescription = 'Private screen for CueRCode Global Admins: who has the second sign-in step, and helping a member who lost it.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-second-step';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive  = 'second-step';
$stepMessages = array_merge(adminFlashTake(), $stepMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Second sign-in step</h1>
                    <p class="text-body-secondary mb-4">
                        With it on, an account needs its password and a code from an app, a passkey or a recovery code.
                        Your own is on <a href="/account/second-step/">your account</a>.
                    </p>

                    <?php echo adminRenderMessages($stepMessages); ?>

                    <?php if (!$stepReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade 0072 is needed before anybody can use the second step.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>
                    <?php } else { ?>

                    <?php /* 👑 The Global Admins */ ?>
                    <div class="card shadow-sm mb-4" id="step-admins">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-user-shield me-2" aria-hidden="true"></i>Global Admins</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($stepRequired) { ?>
                            <p><?php echo adminStatusHtml('good', 'Required: no admin page opens without it.'); ?></p>
                            <?php } else { ?>
                            <p><?php echo adminStatusHtml('warning', 'Not required yet. It must be before the public launch (decision 0139).'); ?></p>
                            <?php } ?>
                            <p>The switch is under <a href="/admin/settings/#section-admin-security">Settings, Admin security</a>. A Global Admin who does not have the step when it is required is asked to set it up before any admin page opens.</p>
                            <?php if ($stepAdmins === null) { ?>
                            <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($stepAdmins as $stepAdmin) { ?>
                                <li class="border-top py-2 cuercode-wrap-anywhere">
                                    <?php echo adminEscape($stepAdmin['email']); ?><?php if ($stepAdmin['status'] !== 'active') { ?> (<?php echo adminEscape($stepAdmin['status']); ?>)<?php } ?><br>
                                    <?php if ($stepAdmin['onSince'] !== null) { ?>
                                    <?php echo adminStatusHtml('good', 'On since ' . adminFormatUtcForDisplay($stepAdmin['onSince'], $stepTimezone)); ?>
                                    <?php } else { ?>
                                    <?php echo adminStatusHtml('warning', 'Off'); ?>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* 🤝 Help a member */ ?>
                    <div class="card shadow-sm mb-4" id="step-help">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-life-ring me-2" aria-hidden="true"></i>A member lost their app and recovery codes</h2>
                        </div>
                        <div class="card-body">
                            <p>
                                This turns the step off for one member and signs them out everywhere, so that their password (or Google or Microsoft) is enough again. They are told by email.
                                Somebody who stole a password may ask for exactly this, so be sure who is asking: for example, call back on a number you already had, or ask for something only the owner could show you. An email from the account's own address is not enough on its own.
                            </p>
                            <?php if (!$stepCanEdit) { ?>
                            <p class="mb-3"><?php echo adminStatusHtml('locked', 'Editing is locked. Confirm your password to do this.'); ?></p>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/second-step/'); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } else { ?>
                            <form method="POST" action="/admin/second-step/#step-help" novalidate>
                                <?php echo csrfField(); ?>
                                <div class="mb-3">
                                    <label class="form-label" for="step-email">Their email address (exactly as they signed up)</label>
                                    <input class="form-control" type="email" id="step-email" name="email" maxlength="255" autocomplete="off" required value="<?php echo adminEscape($stepEmailBack); ?>">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="step-reason">How did you check who they are? (required)</label>
                                    <input class="form-control" type="text" id="step-reason" name="reason" maxlength="500" required value="<?php echo adminEscape($stepReasonBack); ?>" aria-describedby="step-reason-help">
                                    <div class="form-text" id="step-reason-help">One line, up to 500 characters. It is kept in the admin change log.</div>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" id="step-checked" name="checked" value="1" required>
                                    <label class="form-check-label" for="step-checked">I have checked that this is the owner of the account.</label>
                                </div>
                                <button type="submit" class="btn btn-danger">Turn their second step off</button>
                            </form>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
