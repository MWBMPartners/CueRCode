<?php
/**
 * ==============================================================================
 * 🤝 CueRCode - Admin: trusted members and the link-check queue (Global Admins only)
 * ==============================================================================
 *
 * Path: public_html/admin/trust/index.php
 *
 * WHAT IT IS (plain English, decisions 0052 and 0053, #185):
 *   Every new or changed destination of a dynamic code is checked for safety
 *   before it goes live. When a check cannot be made at once - the day's
 *   number of checks is used up, or the checking service is not answering -
 *   the destination waits in a queue. A TRUSTED member's goes live first and
 *   is checked later; everyone else's waits. On this page a Global Admin can:
 *     - SEE today's use of the daily cap and how much is waiting;
 *     - SEE every member who is trusted, or whose trust is paused after too
 *       many failed links (3 in 30 days by default, both settings);
 *     - FIND one member by their exact email address and see their trust,
 *       their failed links and what of theirs is waiting;
 *     - GRANT trust (also to review a paused one) or REMOVE it, with a
 *       written reason. Earning trust automatically is a later stage (#187);
 *     - SEE every member FLAGGED for a manual review (decision 0056: an
 *       earlier, already replaced address of theirs was found harmful) and
 *       mark the flag reviewed, with a note (adminLinkReviewFlagClose());
 *     - SEE every dynamic code in a cooling-off after being changed back too
 *       often, and END one early with a written reason (decision 0059,
 *       adminDynamicCodeEndCoolingOff(), fn_dynamic_qr_changes.php).
 *   Every change needs a fresh password and is kept in the admin change log
 *   (adminLinkTrustChange(), fn_link_checks.php).
 *
 * Safety: requireGlobalAdminPage() first; every POST checks the CSRF token
 * and the same-site Origin; a change also needs a fresh password. An email
 * address is never put in an address bar: finding is a POST, and the page
 * then shows the member by their account number (?person=<number>).
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decisions 0052, 0053, #185)
 * @see         _functions/fn_link_checks.php
 * @see         docs/decisions/0052, 0053
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/trust/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';

$trustMessages = [];

// ==============================================================================
// 📤 POST: find a member, or change their trust
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $trustAction = '';
    if (isset($_POST['trust_action']) && is_string($_POST['trust_action'])) {
        $trustAction = $_POST['trust_action'];
    }

    // 🛡️ CSRF and same site always; a fresh password for a change.
    $trustCheck = adminCheckPost($adminUser, ($trustAction === 'grant' || $trustAction === 'remove' || $trustAction === 'end_cooling_off' || $trustAction === 'flag_reviewed' || $trustAction === 'already_short' || $trustAction === 'not_already_short'));

    if (!$trustCheck['ok']) {
        if ($trustCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $trustMessages[] = ['type' => 'danger', 'text' => $trustCheck['message']];
    } elseif ($trustAction === 'find') {
        $trustTyped = '';
        if (isset($_POST['email']) && is_string($_POST['email'])) {
            $trustTyped = $_POST['email'];
        }
        $trustFound = adminLimitsFindUserIdByEmail($trustTyped);
        if ($trustFound === null) {
            $trustMessages[] = ['type' => 'warning', 'text' => 'No account has exactly that email address.'];
        } else {
            adminRedirect('/admin/trust/?person=' . $trustFound . '#person');
        }
    } elseif (in_array($trustAction, ['grant', 'remove', 'already_short', 'not_already_short'], true)) {
        $trustPersonPosted = 0;
        if (isset($_POST['person']) && is_string($_POST['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $_POST['person']) === 1) {
            $trustPersonPosted = (int) $_POST['person'];
        }
        $trustReason = '';
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $trustReason = $_POST['reason'];
        }
        if ($trustPersonPosted === 0) {
            $trustMessages[] = ['type' => 'danger', 'text' => 'That member was not recognised, so nothing was saved.'];
        } else {
            if ($trustAction === 'grant' || $trustAction === 'remove') {
                $trustSaved = adminLinkTrustChange($adminUser, $trustPersonPosted, $trustAction, $trustReason);
            } else {
                // 🔁 #27: an account whose addresses are short links already.
                $trustSaved = adminLinksAlreadyShortChange($adminUser, $trustPersonPosted, ($trustAction === 'already_short'), $trustReason);
            }
            if ($trustSaved['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $trustSaved['message']);
                adminRedirect('/admin/trust/?person=' . $trustPersonPosted . '#person');
            }
            $trustMessages[] = ['type' => 'danger', 'text' => $trustSaved['message']];
        }
    } elseif ($trustAction === 'flag_reviewed') {
        // 🚩 Decision 0056: an administrator has reviewed a flagged member.
        $flagPosted = 0;
        if (isset($_POST['flag']) && is_string($_POST['flag']) && preg_match('/^[1-9][0-9]{0,18}$/D', $_POST['flag']) === 1) {
            $flagPosted = (int) $_POST['flag'];
        }
        $flagNote = '';
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $flagNote = $_POST['reason'];
        }
        if ($flagPosted === 0) {
            $trustMessages[] = ['type' => 'danger', 'text' => 'That flag was not recognised, so nothing was saved.'];
        } else {
            $flagSaved = adminLinkReviewFlagClose($adminUser, $flagPosted, $flagNote);
            if ($flagSaved['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $flagSaved['message']);
                if ($flagSaved['userID'] > 0) {
                    adminRedirect('/admin/trust/?person=' . $flagSaved['userID'] . '#person');
                }
                adminRedirect('/admin/trust/#flagged');
            }
            $trustMessages[] = ['type' => 'danger', 'text' => $flagSaved['message']];
        }
    } elseif ($trustAction === 'end_cooling_off') {
        // 🧊 Decision 0059: end one code's cooling-off early.
        $coolingCode = 0;
        if (isset($_POST['code']) && is_string($_POST['code']) && preg_match('/^[1-9][0-9]{0,18}$/D', $_POST['code']) === 1) {
            $coolingCode = (int) $_POST['code'];
        }
        $coolingReason = '';
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $coolingReason = $_POST['reason'];
        }
        if ($coolingCode === 0) {
            $trustMessages[] = ['type' => 'danger', 'text' => 'That code was not recognised, so nothing was saved.'];
        } else {
            $coolingSaved = adminDynamicCodeEndCoolingOff($adminUser, $coolingCode, $coolingReason);
            if ($coolingSaved['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $coolingSaved['message']);
                adminRedirect('/admin/trust/#cooling-off');
            }
            $trustMessages[] = ['type' => 'danger', 'text' => $coolingSaved['message']];
        }
    } else {
        $trustMessages[] = ['type' => 'danger', 'text' => 'That request was not understood, so nothing was saved.'];
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$trustPersonId = 0;
if (isset($_GET['person']) && is_string($_GET['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $_GET['person']) === 1) {
    $trustPersonId = (int) $_GET['person'];
}

$trustSettings = linkCheckSettings();
$trustPerson   = null;
if ($trustPersonId > 0) {
    $trustPerson = adminLinkTrustPerson($trustPersonId, $trustSettings);
    if ($trustPerson === null) {
        $trustMessages[] = ['type' => 'warning', 'text' => 'That member was not found.'];
    }
}
$trustAlreadyShort = ($trustPerson !== null && webLinkAccountSendsShortAddresses($trustPersonId));

$trustReady      = linkCheckUpgrade0013Ready();
$trustList       = adminLinkTrustList();
$trustCooling    = adminDynamicCodeCoolingOffList();
$trustFlags      = adminLinkReviewFlagsOpen();
$trustLimits     = dynamicQrChangeLimitSettings();
$trustStatus     = linkCheckStatusLines();
$trustCanEdit    = adminReauthIsCurrent($adminUser);
$trustTimezone   = adminDisplayTimezone();
$trustTimezoneTx = adminTimezoneLabel($trustTimezone);
$trustWords      = ['none' => 'Not trusted (never was)', 'trusted' => 'Trusted', 'paused' => 'Paused after failed links - waiting for a review', 'removed' => 'Not trusted (removed)'];

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Trusted members';
$pageDescription = 'Private screen for CueRCode Global Admins: trusted members and the link-check queue.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-trust';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive   = 'trust';
$trustMessages = array_merge(adminFlashTake(), $trustMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Trusted members</h1>
                    <p class="text-body-secondary mb-4">
                        Every new or changed destination of a dynamic code is checked for safety before it goes live.
                        When the check cannot be made at once (the day's number of checks is used up, the member has used
                        their own daily allowance, or the checking service is not answering), it waits. A trusted member's
                        link goes live first and is checked as soon as it can be (decision 0061: also past their own
                        allowance), up to <?php echo (int) $trustSettings['waitingMax']; ?> live and waiting at a time;
                        everyone else's waits. Each one that goes live first uses one of the member's own daily checks;
                        once those are used up, at most <?php echo (int) $trustSettings['extraLivePerDay']; ?> more a day
                        may go live first (decision 0067), and then theirs wait until the next day too. <?php echo (int) $trustSettings['failureLimit']; ?> failed link(s)
                        within <?php echo (int) $trustSettings['failureWindowDays']; ?> days pause a member's trust until you review it.
                        Every change needs your password and a reason, and is kept in the admin change log.
                    </p>

                    <?php echo adminRenderMessages($trustMessages); ?>

                    <?php if (!$trustReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade needed - trust cannot be set until the waiting upgrades are applied.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>
                    <?php } ?>

                    <?php /* 🔢 Today's checks and the queue */ ?>
                    <div class="card shadow-sm mb-4" id="checks">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-gauge me-2" aria-hidden="true"></i>Link checks today</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($trustStatus === []) { ?>
                                <p class="mb-0 text-body-secondary">Not available until the database upgrades are applied.</p>
                            <?php } else { ?>
                            <ul class="mb-2">
                                <?php foreach ($trustStatus as $trustLine) { ?>
                                <li class="text-break"><?php echo adminEscape($trustLine); ?></li>
                                <?php } ?>
                            </ul>
                            <p class="small text-body-secondary mb-0">The daily number and the re-check's share are on <a href="/admin/settings/">Settings</a> (Dynamic QR codes). Waiting checks are made by the every-minute cron job.</p>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* 🔎 Find a member */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>Find a member</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="/admin/trust/" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="trust_action" value="find">
                                <div class="mb-3">
                                    <label class="form-label" for="trust-email">Their email address (exactly as they signed up)</label>
                                    <input class="form-control" type="email" id="trust-email" name="email" maxlength="255" autocomplete="off" required>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Find
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if ($trustPerson !== null) { ?>
                    <?php
                    $trustNow = 'none';
                    if ($trustPerson['trust'] !== null) {
                        $trustNow = (string) $trustPerson['trust']['status'];
                    }
                    $trustNowText = $trustNow;
                    if (isset($trustWords[$trustNow])) {
                        $trustNowText = $trustWords[$trustNow];
                    }
                    $trustFailText = 'Not known';
                    if ($trustPerson['failures'] !== null) {
                        $trustFailText = (int) $trustPerson['failures'] . ' of ' . (int) $trustSettings['failureLimit'] . ' within ' . (int) $trustSettings['failureWindowDays'] . ' days';
                    }
                    $trustWaitText = 'Not known';
                    if (is_array($trustPerson['waiting'])) {
                        $trustWaitText = (int) $trustPerson['waiting']['all'] . ' (' . (int) $trustPerson['waiting']['live'] . ' already live, at most ' . (int) $trustSettings['waitingMax'] . ' while trusted)';
                    }
                    ?>
                    <div class="card shadow-sm mb-4" id="person">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0 text-break"><i class="fa-solid fa-user me-2" aria-hidden="true"></i><?php echo adminEscape((string) $trustPerson['user']['email']); ?></h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-3">
                                <dt class="col-sm-5">Account number</dt>
                                <dd class="col-sm-7"><?php echo (int) $trustPerson['user']['userID']; ?></dd>
                                <dt class="col-sm-5">Account status</dt>
                                <dd class="col-sm-7"><?php echo adminEscape((string) $trustPerson['user']['status']); ?></dd>
                                <dt class="col-sm-5">Trust</dt>
                                <dd class="col-sm-7 fw-semibold"><?php echo adminEscape($trustNowText); ?></dd>
                                <?php if ($trustPerson['trust'] !== null) { ?>
                                <dt class="col-sm-5">Reason</dt>
                                <dd class="col-sm-7 text-break"><?php echo adminEscape((string) $trustPerson['trust']['reason']); ?></dd>
                                <dt class="col-sm-5">Last changed</dt>
                                <dd class="col-sm-7">
                                    <?php echo adminEscape(adminFormatUtcForDisplay((string) $trustPerson['trust']['updatedAt'], $trustTimezone)); ?>
                                    (<?php echo adminEscape($trustTimezoneTx); ?>)<?php if ($trustPerson['trust']['changedByEmail'] !== null) { ?>, by <?php echo adminEscape((string) $trustPerson['trust']['changedByEmail']); ?><?php } else { ?>, automatically<?php } ?>
                                </dd>
                                <?php } ?>
                                <dt class="col-sm-5">Failed links</dt>
                                <dd class="col-sm-7"><?php echo adminEscape($trustFailText); ?> (destinations listed as harmful by the link-safety check)</dd>
                                <dt class="col-sm-5">Waiting for their check</dt>
                                <dd class="col-sm-7"><?php echo adminEscape($trustWaitText); ?></dd>
                                <?php $trustPersonFlags = linkReviewFlagsOpenFor((int) $trustPerson['user']['userID']); ?>
                                <dt class="col-sm-5">Flagged for a review</dt>
                                <dd class="col-sm-7"><?php if ($trustPersonFlags === []) { ?>No<?php } else { ?><span class="fw-semibold"><?php echo count($trustPersonFlags); ?> open flag(s)</span> - see <a href="#flagged">Members flagged for a review</a> (decision 0056)<?php } ?></dd>
                                <dt class="col-sm-5">Web-link codes</dt>
                                <dd class="col-sm-7"><?php if ($trustAlreadyShort) { ?>Hold this account's addresses themselves (they are already short links)<?php } else { ?>Get a short link while that is switched on in Settings<?php } ?></dd>
                            </dl>

                            <?php if (!$trustReady) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Apply the waiting database upgrades first.'); ?></p>
                            <?php } elseif ($trustCanEdit) { ?>
                            <form method="POST" action="/admin/trust/?person=<?php echo (int) $trustPerson['user']['userID']; ?>" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="person" value="<?php echo (int) $trustPerson['user']['userID']; ?>">
                                <div class="mb-3">
                                    <label class="form-label" for="trust-reason">Reason (required)</label>
                                    <input class="form-control" type="text" id="trust-reason" name="reason" maxlength="500" required aria-describedby="trust-reason-help">
                                    <div class="form-text" id="trust-reason-help">One line, up to 500 characters. It is kept in the admin change log. Granting trust again after a pause starts the count of failed links from now.</div>
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="submit" class="btn btn-primary" name="trust_action" value="grant">
                                        <i class="fa-solid fa-handshake me-1" aria-hidden="true"></i> <?php if ($trustNow === 'paused') { ?>Reviewed: trust them again<?php } else { ?>Trust this member<?php } ?>
                                    </button>
                                    <?php if ($trustNow === 'trusted' || $trustNow === 'paused') { ?>
                                    <button type="submit" class="btn btn-outline-danger" name="trust_action" value="remove">
                                        <i class="fa-solid fa-user-slash me-1" aria-hidden="true"></i> Remove their trust
                                    </button>
                                    <?php } ?>
                                    <?php if ($trustAlreadyShort) { ?>
                                    <button type="submit" class="btn btn-outline-primary" name="trust_action" value="not_already_short">
                                        <i class="fa-solid fa-link me-1" aria-hidden="true"></i> Make short links for this account again
                                    </button>
                                    <?php } else { ?>
                                    <button type="submit" class="btn btn-outline-primary" name="trust_action" value="already_short">
                                        <i class="fa-solid fa-link-slash me-1" aria-hidden="true"></i> Its addresses are already short links
                                    </button>
                                    <?php } ?>
                                </div>
                            </form>
                            <?php } else { ?>
                            <p class="mb-3"><?php echo adminStatusHtml('locked', 'Editing is locked. Confirm your password to change this member\'s trust.'); ?></p>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/trust/?person=' . (int) $trustPerson['user']['userID']); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>

                    <?php /* 🚩 Decision 0056: members flagged for a manual review */ ?>
                    <div class="card shadow-sm mb-4" id="flagged">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-flag me-2" aria-hidden="true"></i>Members flagged for a review</h2>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary">
                                A trusted member's link can go live before its safety check. When an earlier address of theirs is found harmful after they had
                                already replaced it, the code keeps working with the newer address, and the member is flagged here (and warned) so that a person
                                reviews them - even before <?php echo (int) $trustSettings['failureLimit']; ?> failed links pause their trust automatically.
                            </p>
                            <?php if ($trustFlags === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($trustFlags === []) { ?>
                                <p class="mb-0 text-body-secondary" id="flagged-empty">Nobody is flagged.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($trustFlags as $flagRow) { ?>
                                <li class="mb-3">
                                    <?php if ($flagRow['userID'] !== null) { ?>
                                    <a class="fw-semibold text-break" href="/admin/trust/?person=<?php echo (int) $flagRow['userID']; ?>#person"><?php echo adminEscape(adminMaskEmail((string) $flagRow['email'])); ?></a>
                                    (account <?php echo (int) $flagRow['userID']; ?>)
                                    <?php } else { ?>
                                    <span class="fw-semibold">A deleted account</span>
                                    <?php } ?>
                                    - code <?php echo adminEscape((string) $flagRow['shortCode']); ?>:
                                    <span class="text-break"><?php echo adminEscape(dynamicQrDefangUrl((string) $flagRow['destinationURL'])); ?></span>
                                    (<?php echo adminEscape((string) $flagRow['threatTypes']); ?>),
                                    <?php echo adminEscape(adminFormatUtcForDisplay((string) $flagRow['raisedAt'], $trustTimezone)); ?> (<?php echo adminEscape($trustTimezoneTx); ?>)
                                    <?php if ($trustCanEdit) { ?>
                                    <form method="POST" action="/admin/trust/#flagged" class="row g-2 align-items-end mt-1" novalidate>
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="trust_action" value="flag_reviewed">
                                        <input type="hidden" name="flag" value="<?php echo (int) $flagRow['flagID']; ?>">
                                        <div class="col-sm-8">
                                            <label class="form-label small mb-1" for="flag-note-<?php echo (int) $flagRow['flagID']; ?>">What you found (required)</label>
                                            <input class="form-control form-control-sm" type="text" id="flag-note-<?php echo (int) $flagRow['flagID']; ?>" name="reason" maxlength="500" required>
                                        </div>
                                        <div class="col-sm-4">
                                            <button type="submit" class="btn btn-sm btn-outline-primary w-100">
                                                <i class="fa-solid fa-check me-1" aria-hidden="true"></i> Mark as reviewed
                                            </button>
                                        </div>
                                    </form>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php if (!$trustCanEdit) { ?>
                            <a class="btn btn-sm btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/trust/#flagged'); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } ?>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* 🧊 Decision 0059: codes in a cooling-off */ ?>
                    <div class="card shadow-sm mb-4" id="cooling-off">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-snowflake me-2" aria-hidden="true"></i>Codes in a cooling-off</h2>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary">
                                A code changed back (to an address it used in the last <?php echo (int) $trustLimits['undoWindowHours']; ?> hours, or switched off and on again)
                                <?php echo (int) $trustLimits['undosForCoolingOff']; ?> times within <?php echo (int) $trustLimits['undoCountDays']; ?> days has a
                                <?php echo (int) $trustLimits['coolingOffDays']; ?>-day cooling-off: it keeps working as it is, but its owner cannot change it or switch it on
                                (they can still switch it off). Suspensions, lifts and account deletion act as usual. Ending one early needs a reason; earlier undos then stop counting.
                            </p>
                            <?php if ($trustCooling === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($trustCooling === []) { ?>
                                <p class="mb-0 text-body-secondary" id="cooling-off-empty">No code is in a cooling-off.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($trustCooling as $coolingRow) { ?>
                                <li class="mb-3">
                                    <span class="fw-semibold"><?php echo adminEscape((string) $coolingRow['shortCode']); ?></span>
                                    <?php if ($coolingRow['ownerUserID'] !== null) { ?>
                                    of <a class="text-break" href="/admin/trust/?person=<?php echo (int) $coolingRow['ownerUserID']; ?>#person"><?php echo adminEscape(adminMaskEmail((string) $coolingRow['email'])); ?></a>
                                    <?php } ?>
                                    - until <?php echo adminEscape(adminFormatUtcForDisplay((string) $coolingRow['lockedUntil'], $trustTimezone)); ?> (<?php echo adminEscape($trustTimezoneTx); ?>)
                                    <?php if ($trustCanEdit) { ?>
                                    <form method="POST" action="/admin/trust/#cooling-off" class="row g-2 align-items-end mt-1" novalidate>
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="trust_action" value="end_cooling_off">
                                        <input type="hidden" name="code" value="<?php echo (int) $coolingRow['redirectID']; ?>">
                                        <div class="col-sm-8">
                                            <label class="form-label small mb-1" for="cooling-reason-<?php echo (int) $coolingRow['redirectID']; ?>">Reason (required)</label>
                                            <input class="form-control form-control-sm" type="text" id="cooling-reason-<?php echo (int) $coolingRow['redirectID']; ?>" name="reason" maxlength="500" required>
                                        </div>
                                        <div class="col-sm-4">
                                            <button type="submit" class="btn btn-sm btn-outline-primary w-100">
                                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> End the cooling-off
                                            </button>
                                        </div>
                                    </form>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php if (!$trustCanEdit) { ?>
                            <a class="btn btn-sm btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/trust/#cooling-off'); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } ?>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* 📋 Trusted and paused members */ ?>
                    <div class="card shadow-sm mb-4" id="trusted">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-list me-2" aria-hidden="true"></i>Trusted members</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($trustList === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($trustList === []) { ?>
                                <p class="mb-0 text-body-secondary">Nobody is trusted yet: every member's links that cannot be checked at once wait for their check.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($trustList as $trustRow) { ?>
                                <?php
                                $trustRowText = (string) $trustRow['status'];
                                if (isset($trustWords[$trustRowText])) {
                                    $trustRowText = $trustWords[$trustRowText];
                                }
                                ?>
                                <li class="mb-3">
                                    <a class="fw-semibold text-break" href="/admin/trust/?person=<?php echo (int) $trustRow['userID']; ?>#person"><?php echo adminEscape(adminMaskEmail((string) $trustRow['email'])); ?></a>
                                    (account <?php echo (int) $trustRow['userID']; ?>):
                                    <?php echo adminEscape($trustRowText); ?>
                                    <br><span class="small text-body-secondary text-break">
                                        <?php echo adminEscape((string) $trustRow['reason']); ?> -
                                        <?php echo adminEscape(adminFormatUtcForDisplay((string) $trustRow['updatedAt'], $trustTimezone)); ?>
                                        (<?php echo adminEscape($trustTimezoneTx); ?>)
                                    </span>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
