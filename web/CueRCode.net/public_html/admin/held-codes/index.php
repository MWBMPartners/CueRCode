<?php
/**
 * ==============================================================================
 * 🧑‍🔧 CueRCode - Admin: dynamic codes held for an admin (Global Admins only, #209)
 * ==============================================================================
 *
 * Path: public_html/admin/held-codes/index.php
 *
 * WHAT IT IS (plain English):
 *   A dynamic code is "held" when Go2My.Link holds a link under its short
 *   code that CueRCode cannot prove is its own, or cannot confirm will work
 *   (for example its answer was lost and its look-up does not say which QR
 *   code a link was made for - Go2My.Link issue #276). A held code is never
 *   printed and counts against its member until it is settled. Here a Global
 *   Admin sees every held code, with what is known, and can:
 *     - CHECK AGAIN NOW: one look-up on Go2My.Link (nothing is changed there);
 *     - CONFIRM IT EXISTS: offered only when the last look-up proved the
 *       link is CueRCode's, and done only if a fresh look-up proves it again
 *       (never on the admin's word alone, so nobody else's link can be taken
 *       over). The code then works and its member is emailed;
 *     - MARK AS NOT MADE: the code stops counting against its member and is
 *       never printed. Nothing is sent to a link that is not proved
 *       CueRCode's; a proved one is pointed at the neutral page first. The
 *       member is emailed.
 *   Every action needs a fresh password confirmation and is written to the
 *   admin change log. A destination is only ever shown as text, never as a
 *   link.
 *
 * Safety: requireGlobalAdminPage() first; every POST checks the CSRF token and
 * the same-site Origin, and a fresh password (adminCheckPost()).
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 * @see         _functions/fn_dynamic_qr_held.php - the actions
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/held-codes/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_held.php';

$heldMessages = [];

// ==============================================================================
// 📤 POST: check again, confirm, or mark as not made
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $heldAction = '';
    if (isset($_POST['held_action']) && is_string($_POST['held_action'])) {
        $heldAction = $_POST['held_action'];
    }
    $heldRedirect = 0;
    if (isset($_POST['redirect']) && is_string($_POST['redirect']) && preg_match('/^[1-9][0-9]{0,18}$/D', $_POST['redirect']) === 1) {
        $heldRedirect = (int) $_POST['redirect'];
    }
    $heldReason = '';
    if (isset($_POST['reason']) && is_string($_POST['reason'])) {
        $heldReason = $_POST['reason'];
    }

    // 🛡️ CSRF, same site, and a fresh password for every action.
    $heldCheck = adminCheckPost($adminUser, true);

    if (!$heldCheck['ok']) {
        if ($heldCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $heldMessages[] = ['type' => 'danger', 'text' => $heldCheck['message']];
    } elseif ($heldRedirect === 0) {
        $heldMessages[] = ['type' => 'danger', 'text' => 'That code was not recognised, so nothing was done.'];
    } else {
        $heldDone = null;
        if ($heldAction === 'check') {
            $heldDone = dynamicQrHeldCheckAgain($heldRedirect, $adminUser);
        } elseif ($heldAction === 'confirm') {
            $heldDone = dynamicQrHeldConfirm($heldRedirect, $adminUser, $heldReason);
        } elseif ($heldAction === 'not_made') {
            if (!isset($_POST['understood']) || $_POST['understood'] !== '1') {
                $heldMessages[] = ['type' => 'danger', 'text' => 'Tick the box to say you have read what "mark as not made" does. Nothing was done.'];
            } else {
                // 🚫 #212 L6: a suspended code's link not proved CueRCode's is
                //    marked only once the admin says they took it down by hand.
                $heldByHand = (isset($_POST['taken_down_by_hand']) && $_POST['taken_down_by_hand'] === '1');
                $heldDone   = dynamicQrHeldMarkNotMade($heldRedirect, $adminUser, $heldReason, ['takenDownByHand' => $heldByHand]);
            }
        } else {
            $heldMessages[] = ['type' => 'danger', 'text' => 'That request was not understood, so nothing was done.'];
        }

        if (is_array($heldDone)) {
            if ($heldDone['ok'] === true) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $heldDone['message']);
                adminRedirect('/admin/held-codes/');
            }
            $heldMessages[] = ['type' => 'danger', 'text' => $heldDone['message']];
        }
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$heldReady    = (dynamicQrUpgrade0008Ready() && dynamicQrUpgrade0023Ready());
$heldRows     = [];
$heldTotal    = 0;
if ($heldReady) {
    $heldRows  = dynamicQrHeldList();
    $heldCount = dynamicQrHeldCount();
    if ($heldCount !== null) {
        $heldTotal = $heldCount;
    } elseif (is_array($heldRows)) {
        $heldTotal = count($heldRows);
    }
}
$heldCanEdit    = adminReauthIsCurrent($adminUser);
$heldTimezone   = adminDisplayTimezone();
$heldTimezoneTx = adminTimezoneLabel($heldTimezone);

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Held dynamic codes';
$pageDescription = 'Private screen for CueRCode Global Admins: dynamic QR codes held because the link service could not confirm them.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-held';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive  = 'held';
$heldMessages = array_merge(adminFlashTake(), $heldMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Held dynamic codes</h1>
                    <p class="text-body-secondary mb-4">
                        A code is held when the link service (Go2My.Link) has a link under its short code that CueRCode cannot prove is its own,
                        or cannot confirm will work. A held code is never printed, and it counts against its member until you settle it here.
                        "Confirm it exists" is only offered when a look-up proves the link is CueRCode's, and it looks again before doing anything.
                        "Mark as not made" frees the member's place; nothing is sent to a link that is not proved CueRCode's.
                        Every action needs your password and is kept in the admin change log.
                    </p>

                    <?php echo adminRenderMessages($heldMessages); ?>

                    <?php if (!$heldReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade needed - held codes cannot be shown until the waiting upgrades are applied.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>
                    <?php } ?>

                    <?php if ($heldReady && !$heldCanEdit) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-3"><?php echo adminStatusHtml('locked', 'Actions are locked. Confirm your password to check, confirm or mark a held code.'); ?></p>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/held-codes/'); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                        </div>
                    </div>
                    <?php } ?>

                    <div class="card shadow-sm mb-4" id="held">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i>Codes held for an admin</h2>
                        </div>
                        <div class="card-body">
                            <?php if (!$heldReady) { ?>
                                <p class="mb-0 text-body-secondary">Not available until the database upgrades are applied.</p>
                            <?php } elseif ($heldRows === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The held codes could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($heldRows === []) { ?>
                                <p class="mb-0 text-body-secondary">No code is held.</p>
                            <?php } else { ?>
                            <p class="small text-body-secondary">
                                <?php echo (int) $heldTotal; ?> held code(s), the oldest first.
                                <?php if ($heldTotal > count($heldRows)) { ?>The first <?php echo count($heldRows); ?> are shown; settle some to see the rest.<?php } ?>
                            </p>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($heldRows as $heldRow) { ?>
                                <?php
                                $heldId       = (int) $heldRow['redirectID'];
                                $heldResult   = (string) $heldRow['heldCheckResult'];
                                $heldProved   = ($heldResult === CUERCODE_HELD_RESULT_PROVED);
                                $heldHandNote = dynamicQrHeldLinkNote($heldRow);
                                // 🏷️ Round 28 L2: a code another copy made is
                                //    settled on that copy (its own Go2My.Link
                                //    account), never from this list.
                                $heldMadeOn   = siteCopyRowCopyOf($heldRow);
                                $heldForeign  = ($heldMadeOn !== siteCopyValuesCopy());
                                ?>
                                <li class="border rounded p-3 mb-3">
                                    <p class="fw-semibold mb-1 text-break">Short code <code><?php echo adminEscape((string) $heldRow['shortCode']); ?></code> (never printed)</p>
                                    <dl class="row small mb-2">
                                        <dt class="col-sm-4">QR id</dt>
                                        <dd class="col-sm-8 text-break"><code><?php echo adminEscape((string) $heldRow['redirectUUID']); ?></code> (search for it on the Go2My.Link dashboard)</dd>
                                        <dt class="col-sm-4">Owner</dt>
                                        <dd class="col-sm-8 text-break">
                                            <?php echo adminEscape(ucfirst(linkRowOwnerWords($heldRow))); ?><?php if ($heldRow['ownerEmail'] !== null) { ?> (<?php echo adminEscape(adminMaskEmail((string) $heldRow['ownerEmail'])); ?>)<?php } ?>
                                            <?php if ($heldRow['ownerStatus'] === 'deleted') { ?><br><span class="fw-semibold">The owner has deleted their account.</span><?php } ?>
                                        </dd>
                                        <dt class="col-sm-4">Destination (not a link)</dt>
                                        <dd class="col-sm-8 text-break"><code><?php echo adminEscape((string) $heldRow['destinationURL']); ?></code></dd>
                                        <dt class="col-sm-4">Made</dt>
                                        <dd class="col-sm-8"><?php echo adminEscape(adminFormatUtcForDisplay((string) $heldRow['createdAt'], $heldTimezone)); ?> (<?php echo adminEscape($heldTimezoneTx); ?>)</dd>
                                        <dt class="col-sm-4">Why it is held</dt>
                                        <dd class="col-sm-8 text-break"><?php echo adminEscape(dynamicQrHeldWhyWords((string) $heldRow['lastSyncError'])); ?></dd>
                                        <?php if ($heldRow['suspendedAt'] !== null) { ?>
                                        <dt class="col-sm-4">Suspended</dt>
                                        <dd class="col-sm-8">Yes, since <?php echo adminEscape(adminFormatUtcForDisplay((string) $heldRow['suspendedAt'], $heldTimezone)); ?>. If confirmed, it points at the neutral page.</dd>
                                        <?php } ?>
                                        <dt class="col-sm-4">Last look-up</dt>
                                        <dd class="col-sm-8 text-break">
                                            <?php if ($heldRow['heldCheckedAt'] === null) { ?>
                                                Not looked up from this screen yet.
                                            <?php } else { ?>
                                                <?php echo adminEscape(adminFormatUtcForDisplay((string) $heldRow['heldCheckedAt'], $heldTimezone)); ?> (<?php echo adminEscape($heldTimezoneTx); ?>):
                                                <?php echo adminEscape(dynamicQrHeldResultWords($heldResult)); ?>
                                            <?php } ?>
                                        </dd>
                                        <?php if ($heldHandNote !== '') { ?>
                                        <dt class="col-sm-4">On Go2My.Link</dt>
                                        <dd class="col-sm-8 text-break"><?php echo adminEscape($heldHandNote); ?></dd>
                                        <?php } ?>
                                    </dl>
                                    <?php if ($heldForeign) { ?>
                                    <p class="small mb-0"><?php echo adminStatusHtml('locked', 'Made on ' . siteCopyRowMadeOnPlace($heldMadeOn) . ': it can only be looked up and settled there, on that site\'s own Go2My.Link account (an admin there can settle it even for a real member\'s code). It is not stuck: it waits for that site.'); ?></p>
                                    <?php } elseif ($heldCanEdit) { ?>
                                    <div class="d-flex flex-column gap-3">
                                        <form method="POST" action="/admin/held-codes/" novalidate>
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="held_action" value="check">
                                            <input type="hidden" name="redirect" value="<?php echo $heldId; ?>">
                                            <button type="submit" class="btn btn-outline-primary btn-sm">
                                                <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Check again now
                                            </button>
                                            <span class="form-text ms-2">One look-up on Go2My.Link; nothing is changed there.</span>
                                        </form>

                                        <?php if ($heldProved) { ?>
                                        <form method="POST" action="/admin/held-codes/" novalidate>
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="held_action" value="confirm">
                                            <input type="hidden" name="redirect" value="<?php echo $heldId; ?>">
                                            <div class="mb-2">
                                                <label class="form-label small mb-1" for="held-confirm-<?php echo $heldId; ?>">Reason for confirming (required)</label>
                                                <input class="form-control form-control-sm" type="text" id="held-confirm-<?php echo $heldId; ?>" name="reason" maxlength="500" required>
                                            </div>
                                            <button type="submit" class="btn btn-success btn-sm">
                                                <i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i> Confirm it exists
                                            </button>
                                            <p class="form-text mb-0">Go2My.Link is looked up again first; only a link proved CueRCode's is confirmed. The code then works and its member is emailed.</p>
                                        </form>
                                        <?php } ?>

                                        <form method="POST" action="/admin/held-codes/" novalidate>
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="held_action" value="not_made">
                                            <input type="hidden" name="redirect" value="<?php echo $heldId; ?>">
                                            <div class="mb-2">
                                                <label class="form-label small mb-1" for="held-notmade-<?php echo $heldId; ?>">Reason for marking it as not made (required)</label>
                                                <input class="form-control form-control-sm" type="text" id="held-notmade-<?php echo $heldId; ?>" name="reason" maxlength="500" required>
                                            </div>
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" id="held-understood-<?php echo $heldId; ?>" name="understood" value="1" required>
                                                <label class="form-check-label small" for="held-understood-<?php echo $heldId; ?>">
                                                    I understand: the code stops counting against its member and is never printed. If Go2My.Link holds a link for it that is not proved CueRCode's, nothing is sent to it, and I will check it on the Go2My.Link dashboard myself.
                                                </label>
                                            </div>
                                            <?php if ($heldRow['suspendedAt'] !== null) { ?>
                                            <?php /* 🚫 #212 L6: a suspended code's takedown must be done first. */ ?>
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" id="held-byhand-<?php echo $heldId; ?>" name="taken_down_by_hand" value="1">
                                                <label class="form-check-label small" for="held-byhand-<?php echo $heldId; ?>">
                                                    This code is suspended. If its link on Go2My.Link is not proved CueRCode's, CueRCode cannot take it down: tick this only once you have switched that link off, or deleted it, on the Go2My.Link dashboard yourself (QR id <?php echo adminEscape((string) $heldRow['redirectUUID']); ?>).
                                                </label>
                                            </div>
                                            <?php } ?>
                                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                                <i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i> Mark as not made
                                            </button>
                                        </form>
                                    </div>
                                    <?php } ?>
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
