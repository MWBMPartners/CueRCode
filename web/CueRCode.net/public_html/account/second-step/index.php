<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - Turning the second sign-in step on and off (#218, 0139)
 * ==============================================================================
 *
 * Path: public_html/account/second-step/index.php
 *
 * Shows whether the step is on. Changing anything needs "confirm it is you"
 * first (the password, and an answer to the step when it is on), which lasts 10
 * minutes. Then: an authenticator app (its picture is drawn on this server and
 * never sent anywhere), passkeys, one-time recovery codes, and turning it off.
 *
 * Recovery codes are shown once, in the answer that made them, and the page is
 * never kept by a browser or the offline copy of the site. Everything works
 * without JavaScript except passkeys.
 *
 * Global Admins are sent here by the admin area when they must have the step
 * (?next= says where they were going).
 *
 * @package     CueRCode
 * @subpackage  Pages / Account
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         _functions/fn_second_step.php
 * @see         public_html/assets/js/cuercode-passkeys.js
 */

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

header('Cache-Control: no-store');

// ➡️ Where the admin area was going, if it sent the person here.
$stepNext = '';
if (isset($_GET['next'])) {
    $stepNext = resolveSafeSameSiteRedirect($_GET['next'], '');
}
$stepSelf = '/account/second-step/';
if ($stepNext !== '') {
    $stepSelf .= '?next=' . rawurlencode($stepNext);
}

$stepUser = currentUser();
if ($stepUser === null) {
    header('Location: /login/?next=' . rawurlencode($stepSelf), true, 303);
    exit;
}
$stepUserID = (int) $stepUser['userID'];
$stepReady  = (recordColumnReady('tblUsers', 'secondStepOnAt') === true);

// ==============================================================================
// 📤 Handle a form
// ==============================================================================
$stepAnswer   = null;
$stepDoneText = '';
$stepNewCodes = [];
$stepAction   = '';

if ($stepReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $stepCsrf = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $stepCsrf = $_POST['csrf_token'];
    }
    if (isset($_POST['action']) && is_string($_POST['action'])) {
        $stepAction = $_POST['action'];
    }
    $stepNumber = 0;
    if (isset($_POST['number']) && is_string($_POST['number']) && ctype_digit($_POST['number'])) {
        $stepNumber = (int) $_POST['number'];
    }
    $stepName = null;
    if (isset($_POST['nickname'])) {
        $stepName = $_POST['nickname'];
    }

    if (!validateCSRFToken($stepCsrf)) {
        $stepAnswer = secondStepAnswer('refused', 'Your session has expired. Please try again. Nothing was changed.');
    } elseif ($stepAction === 'confirm') {
        $stepAnswer   = secondStepConfirm($stepUserID, $_POST);
        $stepDoneText = 'Thank you. You can make changes for the next 10 minutes.';
    } elseif ($stepAction === 'app_start') {
        $stepAnswer = secondStepAnswer('confirm', 'Please confirm it is you first.');
        if (secondStepConfirmed($stepUserID)) {
            $stepAnswer = secondStepAnswer('unavailable', 'An app cannot be set up just now. Please try again later.');
            if (secondStepAppSetUp($stepUserID, true) !== '') {
                $stepAnswer = secondStepAnswer('');
            }
        }
    } elseif ($stepAction === 'app_finish') {
        $stepTyped = '';
        if (isset($_POST['second_step_code']) && is_string($_POST['second_step_code'])) {
            $stepTyped = $_POST['second_step_code'];
        }
        $stepAnswer   = secondStepAddApp($stepUserID, $stepTyped, $stepName);
        $stepDoneText = 'Your authenticator app is set up.';
    } elseif ($stepAction === 'app_cancel') {
        unset($_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY]);
    } elseif ($stepAction === 'passkey_add') {
        $stepAnswer   = secondStepAddPasskey($stepUserID, $_POST);
        $stepDoneText = 'Your passkey was added.';
    } elseif ($stepAction === 'app_remove') {
        $stepAnswer   = secondStepRemove($stepUserID, 'app', $stepNumber);
        $stepDoneText = 'The authenticator app was removed. You can delete CueRCode from the app now.';
    } elseif ($stepAction === 'passkey_remove') {
        $stepAnswer   = secondStepRemove($stepUserID, 'passkey', $stepNumber);
        $stepDoneText = 'The passkey was removed. You can delete it from your device too.';
    } elseif ($stepAction === 'codes_replace') {
        $stepAnswer   = secondStepReplaceRecoveryCodes($stepUserID);
        $stepDoneText = 'You have new recovery codes. The old ones no longer work.';
    } elseif ($stepAction === 'turn_off') {
        $stepAnswer   = secondStepTurnOff($stepUserID);
        $stepDoneText = 'The second sign-in step is off.';
    }

    if ($stepAnswer !== null && $stepAnswer['ok'] && isset($stepAnswer['codes'])) {
        $stepNewCodes = $stepAnswer['codes'];
    }
}

// ==============================================================================
// 🧰 What to show
// ==============================================================================
$stepIsOn      = secondStepIsOn($stepUserID);
$stepMethods   = secondStepMethods($stepUserID);
$stepNeeds     = null;
$stepConfirmed = false;
if ($stepReady) {
    $stepNeeds     = secondStepConfirmNeeds($stepUserID);
    $stepConfirmed = secondStepConfirmed($stepUserID);
}
$stepReadable = ($stepIsOn !== null && $stepMethods !== null && (!$stepReady || $stepNeeds !== null));
if (!$stepReadable) {
    http_response_code(503);
}

$stepPasskeyNew  = null;
$stepPasskeyUse  = null;
$stepSecret      = '';
$stepPicture     = '';
$stepSite        = secondStepPasskeySite();
$stepMustHave    = false;
$stepPasskeysOff = ($stepSite['id'] === '');

if ($stepReady && $stepReadable) {
    $stepMustHave = secondStepMustKeep($stepUserID);
    $stepIDs      = secondStepPasskeyIDs($stepMethods['passkeys'], $stepSite['id']);
    if (!$stepConfirmed && $stepNeeds['step'] && $stepIDs !== []) {
        $stepPasskeyUse = passkeyOptionsUse($stepIDs, secondStepChallengeMake('confirm', $stepUserID), $stepSite['id']);
    }
    if ($stepConfirmed) {
        $stepSecret = secondStepAppSetUp($stepUserID, false);
        if (!$stepPasskeysOff) {
            $stepDisplayName = '';
            if (is_string($stepUser['displayName'])) {
                $stepDisplayName = $stepUser['displayName'];
            }
            $stepPasskeyNew = passkeyOptionsNew($stepUserID, (string) $stepUser['email'], $stepDisplayName, secondStepChallengeMake('new', $stepUserID), $stepSite['id'], $stepIDs);
        }
    }
    if ($stepSecret !== '') {
        try {
            // 🖼️ Drawn here, by the library this site makes its QR codes with.
            $stepPicture = (string) (new QRCode(new QROptions([
                'outputInterface' => QRMarkupSVG::class,
                'outputBase64'    => true,
                'eccLevel'        => EccLevel::M,
            ])))->render(totpSetUpAddress($stepSecret, (string) $stepUser['email']));
        } catch (\Throwable $e) {
            // ⌨️ The key can still be typed.
            logError('warning', 'The picture for setting up an authenticator app could not be drawn', logErrorKind($e));
        }
    }
}

/**
 * 📅 A stored date for the lists, or "never".
 *
 * @param mixed $stored
 * @return string
 */
$stepDate = static function (mixed $stored): string {
    if (!is_string($stored) || $stored === '') {
        return 'never';
    }

    return siteFormatDatabaseTime($stored, 'j F Y');
};
$stepEscape = static function (string $text): string {
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$pageTitle       = 'Second Sign-in Step';
$pageDescription = 'Ask for a code or a passkey, as well as your password, when you sign in to CueRCode.';
$pageNoIndex     = true;
$bodyClass       = 'page-account page-second-step';
$pageCSS         = [];
$pageJS          = [];
if ($stepPasskeyNew !== null || $stepPasskeyUse !== null) {
    $pageJS = ['/assets/js/cuercode-passkeys.js'];
}

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-md-10 col-lg-8">
                    <p class="mb-2"><a href="/account/#security-section"><i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Your account</a></p>
                    <h1 class="h3 fw-bold mb-3">Second sign-in step</h1>
                    <p>
                        With this on, signing in needs your password <strong>and</strong> something only you have: a code from an app
                        on your phone, or a passkey. Somebody who learns your password still cannot get in.
                    </p>

                    <?php if ($stepAnswer !== null && !$stepAnswer['ok']) { ?>
                    <div class="alert alert-danger" role="alert" id="second-step-problem">
                        <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                        <?php echo $stepEscape($stepAnswer['message']); ?>
                    </div>
                    <?php } elseif ($stepAnswer !== null && $stepDoneText !== '') { ?>
                    <div class="alert alert-success" role="status" id="second-step-done">
                        <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>
                        <?php echo $stepEscape($stepDoneText); ?>
                    </div>
                    <?php } ?>

                    <?php if (!$stepReady) { ?>
                    <div class="alert alert-info" role="note">The second sign-in step is not available yet. Please come back later.</div>
                    <?php } elseif (!$stepReadable) { ?>
                    <div class="alert alert-warning" role="alert">This page cannot be shown just now. Please try again in a minute.</div>
                    <?php } else { ?>

                    <?php if ($stepMustHave && !$stepIsOn) { ?>
                    <div class="alert alert-warning" role="note" id="second-step-required">
                        <i class="fa-solid fa-user-shield me-1" aria-hidden="true"></i>
                        Global Admins must have the second step. The admin area opens as soon as you have turned it on here.
                    </div>
                    <?php } ?>

                    <?php if ($stepNewCodes !== []) { ?>
                    <?php /* ================================================
                         🛟 New recovery codes: only in this one answer
                         ================================================ */ ?>
                    <div class="card border-warning shadow-sm mb-4" id="recovery-codes-new">
                        <div class="card-body">
                            <h2 class="h5">Save your recovery codes now</h2>
                            <p>We show them only this once. Each code lets you in one time if you lose your phone or passkey. Print them, or keep them in a password manager, not on the phone itself.</p>
                            <ol class="font-monospace ps-5 mb-3">
                                <?php foreach ($stepNewCodes as $stepCode) { ?>
                                <li><?php echo $stepEscape($stepCode); ?></li>
                                <?php } ?>
                            </ol>
                            <a class="btn btn-outline-primary" download="CueRCode recovery codes.txt"
                               href="data:text/plain;charset=utf-8,<?php echo rawurlencode('CueRCode recovery codes. Each one works once.' . "\r\n\r\n" . implode("\r\n", $stepNewCodes) . "\r\n"); ?>">
                                <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Save as a text file
                            </a>
                        </div>
                    </div>
                    <?php } ?>

                    <?php if ($stepNext !== '' && $stepIsOn) { ?>
                    <p><a class="btn btn-primary" href="<?php echo $stepEscape($stepNext); ?>">Go on to where you were going</a></p>
                    <?php } ?>

                    <?php /* ================================================
                         📋 How it is now
                         ================================================ */ ?>
                    <div class="card shadow-sm mb-4" id="second-step-now">
                        <div class="card-body">
                            <h2 class="h5">
                                <?php if ($stepIsOn) { ?>
                                <i class="fa-solid fa-circle-check text-success me-1" aria-hidden="true"></i> The second step is on
                                <?php } else { ?>
                                <i class="fa-regular fa-circle me-1" aria-hidden="true"></i> The second step is off
                                <?php } ?>
                            </h2>
                            <?php if ($stepIsOn) { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($stepMethods['apps'] as $stepApp) { ?>
                                <li class="d-flex justify-content-between align-items-center flex-wrap gap-2 border-top py-2">
                                    <span class="text-break">
                                        <strong><?php echo $stepEscape((string) $stepApp['nickname']); ?></strong> (authenticator app)<br>
                                        <span class="small text-body-secondary">Added <?php echo $stepEscape($stepDate($stepApp['createdAt'])); ?>, last used <?php echo $stepEscape($stepDate($stepApp['lastUsedAt'])); ?></span>
                                    </span>
                                    <?php if ($stepConfirmed) { ?>
                                    <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="app_remove">
                                        <input type="hidden" name="number" value="<?php echo (int) $stepApp['secondStepAppID']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Remove <?php echo $stepEscape((string) $stepApp['nickname']); ?>">Remove</button>
                                    </form>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                                <?php foreach ($stepMethods['passkeys'] as $stepPasskey) { ?>
                                <li class="d-flex justify-content-between align-items-center flex-wrap gap-2 border-top py-2">
                                    <span class="text-break">
                                        <strong><?php echo $stepEscape((string) $stepPasskey['nickname']); ?></strong> (passkey<?php if ((string) $stepPasskey['relyingPartyID'] !== $stepSite['id']) { ?>, works only on <?php echo $stepEscape((string) $stepPasskey['relyingPartyID']); ?><?php } ?>)<br>
                                        <span class="small text-body-secondary">Added <?php echo $stepEscape($stepDate($stepPasskey['createdAt'])); ?>, last used <?php echo $stepEscape($stepDate($stepPasskey['lastUsedAt'])); ?></span>
                                    </span>
                                    <?php if ($stepConfirmed) { ?>
                                    <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="passkey_remove">
                                        <input type="hidden" name="number" value="<?php echo (int) $stepPasskey['webauthnID']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Remove <?php echo $stepEscape((string) $stepPasskey['nickname']); ?>">Remove</button>
                                    </form>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                                <li class="border-top pt-2">
                                    Recovery codes left: <strong><?php echo (int) $stepMethods['codesLeft']; ?></strong><?php if ($stepMethods['codesLeft'] < 4) { ?>. Please make new ones soon<?php } ?>
                                </li>
                            </ul>
                            <?php } else { ?>
                            <p class="mb-0">Signing in needs only your password, or Google or Microsoft if you linked them.</p>
                            <?php } ?>
                        </div>
                    </div>

                    <?php if (!$stepConfirmed) { ?>
                    <?php /* ================================================
                         🙋 Confirm it is you
                         ================================================ */ ?>
                    <div class="card shadow-sm mb-4" id="second-step-confirm">
                        <div class="card-body">
                            <h2 class="h5">
                                <?php if ($stepIsOn) { ?>To change something, confirm it is you<?php } else { ?>To turn it on, confirm it is you<?php } ?>
                            </h2>
                            <?php if ($stepNeeds['signInAgain']) { ?>
                            <p class="mb-0">Your account has no password, so we need a fresh sign-in: sign out, sign in again with Google or Microsoft, and come straight back to this page.</p>
                            <?php } else { ?>
                            <?php
                            $stepPasswordHtml = '';
                            if ($stepNeeds['password']) {
                                $stepPasswordHtml = '<div class="mb-3"><label for="%1$s" class="form-label">Your password</label>'
                                    . '<input type="password" class="form-control" id="%1$s" name="current_password" autocomplete="current-password" maxlength="256" required></div>';
                            }
                            ?>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>" class="mb-0" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="confirm">
                                <?php echo sprintf($stepPasswordHtml, 'second-step-password'); ?>
                                <?php if ($stepNeeds['step']) { ?>
                                <input type="hidden" name="second_step_method" value="code">
                                <div class="mb-3">
                                    <label for="second-step-confirm-code" class="form-label">Code from your app, or a recovery code</label>
                                    <input type="text" class="form-control font-monospace" id="second-step-confirm-code" name="second_step_code" autocomplete="one-time-code" spellcheck="false" maxlength="40" required>
                                </div>
                                <?php } ?>
                                <button type="submit" class="btn btn-primary">Confirm</button>
                            </form>
                            <?php if ($stepPasskeyUse !== null) { ?>
                            <hr>
                            <h3 class="h6">Or with a passkey</h3>
                            <?php echo secondStepPasskeyFormHtml($stepSelf, 'use', $stepPasskeyUse, 'Confirm with a passkey', '<input type="hidden" name="action" value="confirm">' . sprintf($stepPasswordHtml, 'second-step-password-passkey')); ?>
                            <?php } ?>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } else { ?>

                    <?php /* ================================================
                         🔢 Authenticator app
                         ================================================ */ ?>
                    <div class="card shadow-sm mb-4" id="second-step-app">
                        <div class="card-body">
                            <h2 class="h5"><i class="fa-solid fa-mobile-screen me-1" aria-hidden="true"></i> Authenticator app</h2>
                            <?php if ($stepSecret === '') { ?>
                            <p>A free app on your phone shows a new 6-digit code every 30 seconds, for example Google Authenticator, Microsoft Authenticator or 2FAS.</p>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="app_start">
                                <button type="submit" class="btn btn-primary"><?php if ($stepMethods['apps'] === []) { ?>Set up an app<?php } else { ?>Set up a new app instead of this one<?php } ?></button>
                            </form>
                            <?php } else { ?>
                            <ol class="mb-3">
                                <li class="mb-3">
                                    In the app, choose to add an account and scan this picture.
                                    <?php if ($stepPicture !== '') { ?>
                                    <div class="my-2"><img src="<?php echo $stepEscape($stepPicture); ?>" alt="QR code that sets up your authenticator app. The key below does the same." width="220" height="220" class="bg-white border rounded" id="second-step-picture"></div>
                                    <?php } ?>
                                    <div>On the same phone, or cannot scan it? Type this key into the app instead:<br>
                                    <span class="font-monospace text-break user-select-all" id="second-step-key"><?php echo $stepEscape(implode(' ', str_split(totpBase32Encode($stepSecret), 4))); ?></span></div>
                                </li>
                                <li>Type the code the app shows now.</li>
                            </ol>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>" class="mb-2" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="app_finish">
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label for="second-step-first-code" class="form-label">6-digit code</label>
                                        <input type="text" class="form-control font-monospace" id="second-step-first-code" name="second_step_code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required>
                                    </div>
                                    <div class="col-sm-6">
                                        <label for="second-step-app-name" class="form-label">Name for it (optional)</label>
                                        <input type="text" class="form-control" id="second-step-app-name" name="nickname" maxlength="100" autocomplete="off" placeholder="My phone">
                                    </div>
                                    <div class="col-12">
                                        <button type="submit" class="btn btn-primary">Finish setting up</button>
                                    </div>
                                </div>
                            </form>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="app_cancel">
                                <button type="submit" class="btn btn-link px-0">Do not set up an app</button>
                            </form>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* ================================================
                         🔑 Passkeys
                         ================================================ */ ?>
                    <div class="card shadow-sm mb-4" id="second-step-passkeys">
                        <div class="card-body">
                            <h2 class="h5"><i class="fa-solid fa-key me-1" aria-hidden="true"></i> Passkeys</h2>
                            <p>A passkey is kept by your phone, computer, password manager or security key, and used with your fingerprint, face or PIN. It cannot be typed into a fake website. You still sign in with your password first.</p>
                            <?php if ($stepPasskeyNew === null) { ?>
                            <p class="mb-0">Passkeys cannot be used at this address of the site. An authenticator app can.</p>
                            <?php } else { ?>
                            <?php echo secondStepPasskeyFormHtml(
                                $stepSelf,
                                'new',
                                $stepPasskeyNew,
                                'Add a passkey',
                                '<input type="hidden" name="action" value="passkey_add"><div class="mb-3"><label for="second-step-passkey-name" class="form-label">Name for it (optional)</label>'
                                . '<input type="text" class="form-control" id="second-step-passkey-name" name="nickname" maxlength="100" autocomplete="off" placeholder="My laptop"></div>'
                            ); ?>
                            <?php } ?>
                        </div>
                    </div>

                    <?php if ($stepIsOn) { ?>
                    <?php /* ================================================
                         🛟 Recovery codes, and turning it off
                         ================================================ */ ?>
                    <div class="card shadow-sm mb-4" id="second-step-codes">
                        <div class="card-body">
                            <h2 class="h5"><i class="fa-solid fa-life-ring me-1" aria-hidden="true"></i> Recovery codes</h2>
                            <p>Make a new set if you have few left, or somebody may have seen them. The old ones stop working.</p>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="codes_replace">
                                <button type="submit" class="btn btn-outline-primary">Make new recovery codes</button>
                            </form>
                        </div>
                    </div>

                    <div class="card shadow-sm mb-4" id="second-step-off">
                        <div class="card-body">
                            <h2 class="h5">Turn it off</h2>
                            <?php if ($stepMustHave) { ?>
                            <p class="mb-0">Global Admins must have the second step, so it cannot be turned off. To change your app or passkey, add the new one first.</p>
                            <?php } else { ?>
                            <p>Your app, passkeys and recovery codes stop working, and your password alone is enough again.</p>
                            <form method="POST" action="<?php echo $stepEscape($stepSelf); ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="turn_off">
                                <button type="submit" class="btn btn-outline-danger">Turn off the second step</button>
                            </form>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>
                    <?php } ?>
                    <?php } ?>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
