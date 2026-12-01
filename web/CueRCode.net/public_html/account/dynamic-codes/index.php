<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - My dynamic codes (WP4d, #167)
 * ==============================================================================
 *
 * Path: public_html/account/dynamic-codes/index.php
 *
 * The member's own page for dynamic QR codes: codes that print a short
 * QRmy.Link address, whose destination can be changed after printing.
 *
 *   - make a code (also reached from the generator's "Dynamic (editable)
 *     link" form), with a usage badge for the person's limit;
 *   - the list of their codes: state in plain words (working, switched off,
 *     suspended, being set up, waiting for our team), destination, total
 *     scans (decision 0033), picture preview and download;
 *   - change the destination, switch off and on;
 *   - make the picture of a code that was settled later (or a new one in
 *     another format);
 *   - update the scan totals from Go2My.Link.
 *
 * Works WITHOUT JavaScript: every action is a plain <form method="POST">,
 * checked against the CSRF token, and carried out by dynamicQrMemberAction()
 * (fn_dynamic_qr_member.php), which uses the SAME flows as the JSON API. The
 * answer is shown on this same page (role="status" or role="alert").
 *
 * While the feature is switched off (dynamic_qr_enabled), the page says so
 * plainly: a member with no codes is told they are not available yet, and a
 * member who has codes sees them read-only (nothing can be changed).
 *
 * OWN-SCOPED: every action uses the signed-in account's own userID; another
 * person's code is answered exactly like an unknown one.
 *
 * @package     CueRCode
 * @subpackage  Pages / Account
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (WP4d, #167)
 * @see         _functions/fn_dynamic_qr_member.php - the engine
 * @see         _functions/fn_api_redirects.php     - the flows (create, change, picture)
 * @see         _functions/fn_link_checks.php       - destinations waiting for their link-safety check (#185)
 * @see         docs/decisions/0031, 0033, 0045
 */

// ==============================================================================
// 🚀 Load Application Bootstrap and the dynamic-code engine
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';
// 📣 The abuse mailbox and the takedown promise, shown with a suspended code.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
// 🔢 The daily limits and decision 0059's numbers, for the help text below.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
$dynamicChangeLimits  = dynamicQrChangeLimitSettings();
$dynamicChangesPerDay = (int) linkCheckSettings()['changesPerDay'];

// ==============================================================================
// 🛡️ Signed in, or off to the sign-in page
// ==============================================================================
$dynamicPageUser = null;
if (function_exists('currentUser')) {
    $dynamicPageUser = currentUser();
}
if ($dynamicPageUser === null) {
    header('Location: /login/?next=' . rawurlencode('/account/dynamic-codes/'));
    exit;
}
$dynamicPageUserId = (int) $dynamicPageUser['userID'];

// ==============================================================================
// 📮 A form post (no JavaScript needed)
// ==============================================================================
$dynamicPageMessage = null; // ['success' => bool, 'text' => string, 'uuid' => string]

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dynamicPageToken = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $dynamicPageToken = $_POST['csrf_token'];
    }

    // 🛡️ Fails closed: no CSRF check available means no action.
    if (!function_exists('validateCSRFToken') || !validateCSRFToken($dynamicPageToken)) {
        $dynamicPageMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.', 'uuid' => ''];
    } else {
        $dynamicPageMessage = dynamicQrMemberAction($dynamicPageUserId, $_POST);
    }
}

// ==============================================================================
// 📚 What to show
// ==============================================================================
$dynamicAvailability = dynamicQrMemberAvailability($dynamicPageUserId);
$dynamicPromise      = dynamicQrTakedownPromise();
$dynamicMailbox      = dynamicQrAbuseMailbox();
$dynamicUpgradeUrl   = '/pricing';
if (function_exists('resolveUpgradeUrl')) {
    $dynamicUpgradeUrl = resolveUpgradeUrl();
}

// 📄 ?page=N (a whole number from 1; anything else is page 1).
$dynamicPageNumberAsked = 1;
if (isset($_GET['page']) && is_string($_GET['page']) && preg_match('/^[1-9][0-9]{0,5}$/', $_GET['page']) === 1) {
    $dynamicPageNumberAsked = (int) $_GET['page'];
}
$dynamicPaging = [
    'page'     => $dynamicPageNumberAsked,
    'per_page' => CUERCODE_DYNAMIC_MEMBER_PAGE_SIZE,
    'offset'   => ($dynamicPageNumberAsked - 1) * CUERCODE_DYNAMIC_MEMBER_PAGE_SIZE,
];

$dynamicCodes = dynamicQrMemberListCodes($dynamicPageUserId, $dynamicPaging['per_page'], $dynamicPaging['offset']);
$dynamicListReadable = ($dynamicCodes !== null);
if ($dynamicCodes === null) {
    $dynamicCodes = [];
}

$dynamicHeld = 0;
if ($dynamicAvailability['held'] !== null) {
    $dynamicHeld = (int) $dynamicAvailability['held'];
}
$dynamicPages = 1;
if ($dynamicHeld > 0) {
    $dynamicPages = (int) ceil($dynamicHeld / $dynamicPaging['per_page']);
}

// 🔢 "2 of 3 used" (or "2 used, no limit").
$dynamicLimitText = $dynamicHeld . ' of ' . (int) $dynamicAvailability['limit'] . ' used';
if ((int) $dynamicAvailability['limit'] === -1) {
    $dynamicLimitText = $dynamicHeld . ' used (no limit)';
}

// ⏳ #185: what each listed code has waiting for its link-safety check.
$dynamicWaiting = [];
if ($dynamicCodes !== []) {
    if (!function_exists('linkCheckWaitingFor')) {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
    }
    $dynamicWaiting = linkCheckWaitingFor(array_map('intval', array_column($dynamicCodes, 'redirectID')));
}

// 🚩 Decision 0056: open review flags on this member's account (an earlier,
//    already replaced address of one of their codes was found harmful).
$dynamicReviewFlags = linkReviewFlagsOpenFor($dynamicPageUserId);

// 🧊 Decision 0059: which listed codes are in a cooling-off, and until when.
$dynamicCooling = [];
if ($dynamicCodes !== []) {
    $dynamicCooling = dynamicQrCoolingOffUntil(array_map('intval', array_column($dynamicCodes, 'redirectID')));
}

// 🧭 Does any listed code have a scan total to ask Go2My.Link about?
$dynamicAnyCountable = false;
foreach ($dynamicCodes as $dynamicCodeRow) {
    if ((string) $dynamicCodeRow['syncState'] === 'active' && !dynamicQrRowIsSuspended($dynamicCodeRow)) {
        $dynamicAnyCountable = true;
    }
}

$dynamicShowPage = ($dynamicAvailability['switchOn'] || $dynamicHeld > 0);

// 🗨️ A message about one listed code is shown inside that code's box; any
//    other message (none, or about a code not on this page - unknown, someone
//    else's, or on another page) is shown at the top, so it is never lost.
$dynamicMessageAtTop = ($dynamicPageMessage !== null);
if ($dynamicPageMessage !== null && $dynamicPageMessage['uuid'] !== '') {
    foreach ($dynamicCodes as $dynamicCodeRow) {
        if ((string) $dynamicCodeRow['redirectUUID'] === $dynamicPageMessage['uuid']) {
            $dynamicMessageAtTop = false;
        }
    }
}

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$pageTitle       = 'My dynamic codes';
$pageDescription = 'Make dynamic QR codes whose destination you can change after printing, and manage the ones you have.';
$pageNoIndex     = true; // 🚫 Keep out of search results (#137)
$bodyClass       = 'page-account page-dynamic-codes';
$pageCSS         = [];
$pageJS          = [];

require_once CUERCODE_INCLUDES_DIR . 'header.php';

/**
 * 🧾 Echo a message box (role="status" for good news, role="alert" otherwise).
 *
 * @param array{success: bool, text: string} $message
 * @param string                             $id
 * @return void
 */
function dynamicPageMessageBox(array $message, string $id): void
{
    $class = 'alert-danger';
    $role  = 'alert';
    $icon  = 'fa-triangle-exclamation';
    if ($message['success'] === true) {
        $class = 'alert-success';
        $role  = 'status';
        $icon  = 'fa-circle-check';
    }
    echo '<div class="alert ' . $class . '" role="' . $role . '" id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">';
    echo '<i class="fa-solid ' . $icon . ' me-1" aria-hidden="true"></i> ';
    echo htmlspecialchars((string) $message['text'], ENT_QUOTES, 'UTF-8');
    echo '</div>';
}
?>

    <section class="py-4">
        <div class="container">
            <nav aria-label="Breadcrumb" class="mb-2">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="/account/">My account</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Dynamic codes</li>
                </ol>
            </nav>

            <h1 class="h3 fw-bold mb-2">My dynamic codes</h1>
            <p class="text-body-secondary mb-4">
                A dynamic QR code prints a short address. You can change where that address sends people
                whenever you like, without printing the code again.
            </p>

            <?php
            // 🗨️ The answer to a form post that is not about one listed code.
            if ($dynamicMessageAtTop) {
                dynamicPageMessageBox($dynamicPageMessage, 'dynamic-page-message');
            }
            ?>

            <?php if (!$dynamicShowPage) { ?>
            <?php /* 🚧 Switched off, and nothing of theirs to show: clearly not available. */ ?>
            <div class="card shadow-sm mb-4" id="dynamic-unavailable">
                <div class="card-body">
                    <h2 class="h5"><i class="fa-solid fa-clock me-2" aria-hidden="true"></i>Not available yet</h2>
                    <p class="mb-3">
                        Dynamic codes are not available yet. When they are, you will be able to make them here.
                        Until then, the generator makes ordinary QR codes, which always lead to the address printed in them.
                    </p>
                    <a href="/" class="btn btn-primary"><i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i> Go to the generator</a>
                </div>
            </div>
            <?php } else { ?>

            <?php if ($dynamicReviewFlags !== []) { ?>
            <?php /* 🚩 Decision 0056: the member is warned in plain words. */ ?>
            <div class="alert alert-warning" role="alert" id="dynamic-review-flag">
                <h2 class="h6 fw-bold mb-1"><i class="fa-solid fa-flag me-1" aria-hidden="true"></i>Our team will review your account</h2>
                <p class="mb-1">
                    An earlier web address of your dynamic code<?php if (count($dynamicReviewFlags) > 1) { ?>s<?php } ?> was found to be harmful
                    (for example phishing or malware) by our link-safety check:
                </p>
                <ul class="mb-1">
                    <?php foreach ($dynamicReviewFlags as $dynamicFlag) { ?>
                    <li class="text-break"><?php echo htmlspecialchars(dynamicQrDefangUrl((string) $dynamicFlag['destinationURL']), ENT_QUOTES, 'UTF-8'); ?></li>
                    <?php } ?>
                </ul>
                <p class="mb-0">
                    You had already changed the code, so it keeps working and sends people to its newer address.
                    Please make sure every address you use is safe<?php if ($dynamicMailbox !== '') { ?>, and contact us at
                    <a href="mailto:<?php echo htmlspecialchars($dynamicMailbox, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($dynamicMailbox, ENT_QUOTES, 'UTF-8'); ?></a>
                    if you think this is a mistake<?php } ?>.
                </p>
            </div>
            <?php } ?>

            <?php if (!$dynamicAvailability['switchOn']) { ?>
            <div class="alert alert-warning" role="status" id="dynamic-paused">
                <i class="fa-solid fa-pause me-1" aria-hidden="true"></i>
                Changes to dynamic codes are paused just now. Your codes keep working as they are, but they
                cannot be changed, switched off or on, or given a new picture until we switch them back on.
            </div>
            <?php } ?>

            <?php /* ================================================================
                 ➕ Make a dynamic code
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="dynamic-create">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-plus me-2" aria-hidden="true"></i>Make a dynamic code</h2>
                    <span class="badge text-bg-secondary" id="dynamic-usage-badge"><?php echo htmlspecialchars($dynamicLimitText, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="card-body">
                    <?php if ($dynamicAvailability['mayCreate']) { ?>
                    <form method="POST" action="/account/dynamic-codes/" class="row g-3" id="dynamic-create-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="create">
                        <div class="col-md-8">
                            <label for="dynamic-create-destination" class="form-label">Where should the code send people?</label>
                            <input type="url" class="form-control" id="dynamic-create-destination" name="destination_url"
                                   required maxlength="2048" inputmode="url" autocomplete="url"
                                   placeholder="https://example.com/menu" aria-describedby="dynamic-create-destination-help">
                            <div class="form-text" id="dynamic-create-destination-help">
                                A full web address starting with https://. You can change it later.
                                Other short-link services are not allowed as a destination.
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label for="dynamic-create-format" class="form-label">Picture format</label>
                            <select class="form-select" id="dynamic-create-format" name="picture_format">
                                <option value="png">PNG (for screens and most printing)</option>
                                <option value="svg">SVG (sharp at any size)</option>
                                <option value="pdf">PDF (ready to print)</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <?php /* 🎨 Decision 0054: this form makes a plain code; the generator page keeps a chosen style. */ ?>
                            <p class="small text-body-secondary mb-2" id="dynamic-create-style-note">
                                Made here, the code is plain black and white. To choose its colours, logo and frame, make it on the
                                <a href="/">QR code generator</a> page instead: every picture of it then keeps that look.
                            </p>
                            <button type="submit" class="btn btn-primary" id="dynamic-create-btn">
                                <i class="fa-solid fa-link me-1" aria-hidden="true"></i> Make the code
                            </button>
                        </div>
                    </form>
                    <?php } elseif ($dynamicAvailability['why'] === 'off') { ?>
                    <p class="mb-0" id="dynamic-create-why">New dynamic codes cannot be made just now. Please try again later.</p>
                    <?php } elseif ($dynamicAvailability['why'] === 'plan') { ?>
                    <p class="mb-2" id="dynamic-create-why">Dynamic codes are not included in your plan.</p>
                    <a href="<?php echo htmlspecialchars($dynamicUpgradeUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-primary">See plans</a>
                    <?php } elseif ($dynamicAvailability['why'] === 'email') { ?>
                    <p class="mb-2" id="dynamic-create-why">Dynamic codes need a confirmed email address. Confirm yours, then come back here.</p>
                    <a href="/resend-verification/" class="btn btn-sm btn-outline-primary">Send the confirmation email again</a>
                    <?php } elseif ($dynamicAvailability['why'] === 'limit') { ?>
                    <p class="mb-0" id="dynamic-create-why">
                        You have used all <?php echo (int) $dynamicAvailability['limit']; ?> of your dynamic codes. Switched-off codes
                        still count. You can change the destination of a code you already have instead<?php if ($dynamicMailbox !== '') { ?>,
                        or ask us for more at <a href="mailto:<?php echo htmlspecialchars($dynamicMailbox, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($dynamicMailbox, ENT_QUOTES, 'UTF-8'); ?></a><?php } ?>.
                    </p>
                    <?php } else { ?>
                    <p class="mb-0" id="dynamic-create-why">Your dynamic codes could not be read just now. Please reload the page in a moment.</p>
                    <?php } ?>
                </div>
            </div>

            <?php /* ================================================================
                 🗂️ Your codes
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="dynamic-list">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-layer-group me-2" aria-hidden="true"></i>Your dynamic codes</h2>
                    <?php if ($dynamicAvailability['switchOn'] && $dynamicAnyCountable) { ?>
                    <form method="POST" action="/account/dynamic-codes/" id="dynamic-scans-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="scans">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <i class="fa-solid fa-arrows-rotate me-1" aria-hidden="true"></i> Update scan totals
                        </button>
                    </form>
                    <?php } ?>
                </div>
                <div class="card-body">
                    <?php if (!$dynamicListReadable) { ?>
                    <p class="mb-0" role="alert">Your dynamic codes could not be read just now. Please reload the page in a moment.</p>
                    <?php } elseif ($dynamicCodes === []) { ?>
                    <div class="text-center py-4" id="dynamic-list-empty">
                        <p class="mb-3"><i class="fa-solid fa-link fa-3x text-cuercode-primary opacity-75" aria-hidden="true"></i></p>
                        <p class="fw-semibold mb-1">You have no dynamic codes yet.</p>
                        <p class="text-body-secondary mb-0">Codes you make above are listed here.</p>
                    </div>
                    <?php } else { ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($dynamicCodes as $dynamicCode) { ?>
                        <?php
                        $codeUuid  = (string) $dynamicCode['redirectUUID'];
                        $codeWaiting = null;
                        if (isset($dynamicWaiting[(int) $dynamicCode['redirectID']])) {
                            $codeWaiting = $dynamicWaiting[(int) $dynamicCode['redirectID']];
                        }
                        $codeCooling = null;
                        if (isset($dynamicCooling[(int) $dynamicCode['redirectID']])) {
                            $codeCooling = $dynamicCooling[(int) $dynamicCode['redirectID']];
                        }
                        $codeView  = dynamicQrPublicView($dynamicCode, $codeWaiting, $codeCooling);
                        $codeFacts = dynamicQrMemberStateFacts($dynamicCode, $dynamicPromise, $dynamicMailbox, $codeWaiting);
                        $codeTitle = 'Short address not ready yet';
                        if (is_string($codeView['short_url'])) {
                            $codeTitle = $codeView['short_url'];
                        }
                        $codeIdPart = 'code-' . $codeUuid;
                        $codeCanAct = ($dynamicAvailability['switchOn'] && $dynamicAvailability['emailOk']);
                        // 🏷️ #210 P4: where the code was made. Another copy's code
                        //    is only listed here: it is changed (and its picture
                        //    made) on the site that made it.
                        $codeMadeOn      = siteCopyRowCopyOf($dynamicCode);
                        $codeShowMadeOn  = siteCopyRowShowMadeOn($codeMadeOn);
                        $codeForeignNote = siteCopyRowForeignRefusal($dynamicCode);
                        if ($codeForeignNote !== '') {
                            $codeCanAct = false;
                        }
                        $codePicture = '';
                        if (isset($dynamicCode['pictureUUID']) && is_string($dynamicCode['pictureUUID'])) {
                            $codePicture = $dynamicCode['pictureUUID'];
                        }
                        $codePictureFormat = '';
                        if (isset($dynamicCode['pictureFormat']) && is_string($dynamicCode['pictureFormat'])) {
                            $codePictureFormat = strtolower($dynamicCode['pictureFormat']);
                        }
                        ?>
                        <article class="border rounded p-3" id="<?php echo htmlspecialchars($codeIdPart, ENT_QUOTES, 'UTF-8'); ?>" aria-labelledby="<?php echo htmlspecialchars($codeIdPart . '-title', ENT_QUOTES, 'UTF-8'); ?>">
                            <?php
                            if ($dynamicPageMessage !== null && $dynamicPageMessage['uuid'] === $codeUuid) {
                                dynamicPageMessageBox($dynamicPageMessage, $codeIdPart . '-message');
                            }
                            ?>
                            <div class="row g-3">
                                <div class="col-md-8">
                                    <h3 class="h6 fw-bold mb-1 text-break" id="<?php echo htmlspecialchars($codeIdPart . '-title', ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($codeTitle, ENT_QUOTES, 'UTF-8'); ?>
                                    </h3>
                                    <p class="mb-2">
                                        <span class="badge <?php echo htmlspecialchars($codeFacts['badge'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($codeFacts['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php if ($codeShowMadeOn) { ?>
                                        <?php /* 🏷️ #210 P4: which copy of the site made it. */ ?>
                                        <span class="badge text-bg-light border" id="<?php echo htmlspecialchars($codeIdPart . '-made-on', ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-location-dot me-1" aria-hidden="true"></i>Made on <?php echo htmlspecialchars(siteCopyRowMadeOnPlace($codeMadeOn), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php } ?>
                                    </p>
                                    <?php if ($codeForeignNote !== '') { ?>
                                    <p class="small text-body-secondary mb-2" id="<?php echo htmlspecialchars($codeIdPart . '-other-site', ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>To change this code or make its picture, use <?php echo htmlspecialchars(siteCopyRowMadeOnPlace($codeMadeOn), ENT_QUOTES, 'UTF-8'); ?>.
                                    </p>
                                    <?php } ?>
                                    <p class="small mb-2"><?php echo htmlspecialchars($codeFacts['explanation'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <?php if ($codeFacts['state'] !== 'suspended' && (string) $dynamicCode['destinationURL'] !== '') { ?>
                                    <p class="small mb-1 text-break">
                                        <span class="fw-semibold">Destination:</span>
                                        <?php echo htmlspecialchars((string) $dynamicCode['destinationURL'], ENT_QUOTES, 'UTF-8'); ?>
                                    </p>
                                    <?php } ?>
                                    <?php if ($codeView['pending_check'] !== null && $codeFacts['state'] !== 'awaiting_check') { ?>
                                    <?php /* ⏳ #185: a change waiting for its link-safety check (not live yet). */ ?>
                                    <div class="alert alert-info small py-2 px-3 mb-2" role="status" id="<?php echo htmlspecialchars($codeIdPart . '-waiting', ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-hourglass-half me-1" aria-hidden="true"></i>
                                        <?php if ($codeView['pending_check']['change'] === 'switch_on') { ?>
                                        Waiting for its safety check before it is switched back on. Until then it stays switched off.
                                        <?php } else { ?>
                                        A new destination is waiting for its safety check:
                                        <span class="text-break"><?php echo htmlspecialchars((string) $codeView['pending_check']['destination_url'], ENT_QUOTES, 'UTF-8'); ?></span>.
                                        Until it passes, the code keeps sending people to its current destination<?php if ($codeView['pending_check']['switch_on'] === false) { ?> (and stays switched off)<?php } ?>.
                                        <?php } ?>
                                        We will email you when it is done.
                                    </div>
                                    <?php } ?>
                                    <?php if ($codeCooling !== null && $codeFacts['state'] !== 'suspended') { ?>
                                    <?php /* 🧊 Decision 0059: a cooling-off after too many undos. */ ?>
                                    <div class="alert alert-warning small py-2 px-3 mb-2" role="status" id="<?php echo htmlspecialchars($codeIdPart . '-cooling-off', ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-snowflake me-1" aria-hidden="true"></i>
                                        Cooling-off until <?php echo htmlspecialchars(dynamicQrCoolingOffText($codeCooling), ENT_QUOTES, 'UTF-8'); ?>:
                                        this code has been changed back to an earlier destination (or switched off and on again) too often.
                                        It keeps working exactly as it is, but until then its destination cannot be changed and it cannot be switched on.
                                        You can still switch it off.
                                    </div>
                                    <?php } ?>
                                    <p class="small text-body-secondary mb-1">
                                        Made <?php echo htmlspecialchars(siteFormatDatabaseTime((string) $dynamicCode['createdAt'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                        <?php if (is_string($dynamicCode['destinationUpdatedAt']) && $dynamicCode['destinationUpdatedAt'] !== '') { ?>
                                        &middot; destination last changed <?php echo htmlspecialchars(siteFormatDatabaseTime($dynamicCode['destinationUpdatedAt'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                        <?php } ?>
                                    </p>
                                    <?php if ($codeFacts['state'] === 'active' || $codeFacts['state'] === 'switched_off') { ?>
                                    <p class="small mb-0">
                                        <span class="fw-semibold">Scans:</span>
                                        <?php echo htmlspecialchars(dynamicQrMemberScanText($dynamicCode), ENT_QUOTES, 'UTF-8'); ?>
                                    </p>
                                    <?php } ?>
                                </div>

                                <div class="col-md-4">
                                    <?php if ($codeFacts['mayPicture'] && $codePicture !== '') { ?>
                                    <?php if ($codePictureFormat === 'pdf') { ?>
                                    <p class="mb-2"><i class="fa-solid fa-file-pdf fa-2x" aria-hidden="true"></i> <span class="small">PDF picture</span></p>
                                    <?php } else { ?>
                                    <img src="/account/qr-preview/?uuid=<?php echo urlencode($codePicture); ?>"
                                         alt="QR code picture for <?php echo htmlspecialchars($codeTitle, ENT_QUOTES, 'UTF-8'); ?>"
                                         class="img-fluid mb-2 d-block dynamic-code-preview" width="140" height="140" loading="lazy">
                                    <?php } ?>
                                    <a class="btn btn-sm btn-outline-primary mb-2"
                                       href="/account/qr-preview/?uuid=<?php echo urlencode($codePicture); ?>&amp;download=1">
                                        <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download <?php echo htmlspecialchars(strtoupper($codePictureFormat), ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                    <?php } elseif ($codeFacts['mayPicture']) { ?>
                                    <p class="small mb-2">This code has no picture yet.</p>
                                    <?php } else { ?>
                                    <p class="small text-body-secondary mb-2">The picture can be downloaded only while the code is working.</p>
                                    <?php } ?>

                                    <?php if ($codeFacts['mayPicture'] && $codeCanAct) { ?>
                                    <form method="POST" action="/account/dynamic-codes/#<?php echo htmlspecialchars($codeIdPart, ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap gap-2 align-items-end">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="picture">
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars($codeUuid, ENT_QUOTES, 'UTF-8'); ?>">
                                        <div>
                                            <label for="<?php echo htmlspecialchars($codeIdPart . '-format', ENT_QUOTES, 'UTF-8'); ?>" class="form-label small mb-1">Format</label>
                                            <select class="form-select form-select-sm" id="<?php echo htmlspecialchars($codeIdPart . '-format', ENT_QUOTES, 'UTF-8'); ?>" name="picture_format">
                                                <option value="png">PNG</option>
                                                <option value="svg">SVG</option>
                                                <option value="pdf">PDF</option>
                                            </select>
                                        </div>
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                                            <i class="fa-solid fa-image me-1" aria-hidden="true"></i>
                                            <?php if ($codePicture === '') { ?>Make the picture<?php } else { ?>Make a new picture<?php } ?>
                                        </button>
                                    </form>
                                    <?php if (isset($dynamicCode['styled']) && (int) $dynamicCode['styled'] === 1) { ?>
                                    <?php /* 🎨 Decision 0054: pictures keep the style chosen when the code was made. */ ?>
                                    <p class="small text-body-secondary mt-1 mb-0">In the colours, logo and frame chosen when it was made.</p>
                                    <?php } ?>
                                    <?php } ?>
                                </div>
                            </div>

                            <?php if ($codeFacts['mayChange'] && $codeCanAct && ($codeCooling === null || $codeFacts['state'] === 'active')) { ?>
                            <hr>
                            <div class="row g-3 align-items-end">
                                <?php if ($codeCooling === null) { ?>
                                <div class="col-lg-8">
                                    <form method="POST" action="/account/dynamic-codes/#<?php echo htmlspecialchars($codeIdPart, ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="destination">
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars($codeUuid, ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="col-sm-8">
                                            <label for="<?php echo htmlspecialchars($codeIdPart . '-destination', ENT_QUOTES, 'UTF-8'); ?>" class="form-label small mb-1">New destination</label>
                                            <input type="url" class="form-control form-control-sm" id="<?php echo htmlspecialchars($codeIdPart . '-destination', ENT_QUOTES, 'UTF-8'); ?>"
                                                   name="destination_url" required maxlength="2048" inputmode="url"
                                                   value="<?php echo htmlspecialchars((string) $dynamicCode['destinationURL'], ENT_QUOTES, 'UTF-8'); ?>">
                                        </div>
                                        <div class="col-sm-4">
                                            <button type="submit" class="btn btn-sm btn-primary w-100">
                                                <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> Change destination
                                            </button>
                                        </div>
                                    </form>
                                </div>
                                <?php } ?>
                                <div class="col-lg-4">
                                    <form method="POST" action="/account/dynamic-codes/#<?php echo htmlspecialchars($codeIdPart, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars($codeUuid, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php if ($codeFacts['state'] === 'active') { ?>
                                        <input type="hidden" name="action" value="switch_off">
                                        <button type="submit" class="btn btn-sm btn-outline-danger w-100">
                                            <i class="fa-solid fa-power-off me-1" aria-hidden="true"></i> Switch off
                                        </button>
                                        <?php } else { ?>
                                        <input type="hidden" name="action" value="switch_on">
                                        <button type="submit" class="btn btn-sm btn-outline-success w-100">
                                            <i class="fa-solid fa-power-off me-1" aria-hidden="true"></i> Switch on
                                        </button>
                                        <?php } ?>
                                    </form>
                                </div>
                            </div>
                            <?php } ?>
                        </article>
                        <?php } ?>
                    </div>

                    <?php if ($dynamicPages > 1) { ?>
                    <nav aria-label="Dynamic codes pages" class="mt-3">
                        <ul class="pagination justify-content-center flex-wrap">
                            <?php for ($dynamicPageNumber = 1; $dynamicPageNumber <= $dynamicPages; $dynamicPageNumber++) { ?>
                            <?php
                            $dynamicPageItemClass = 'page-item';
                            $dynamicPageCurrent   = '';
                            if ($dynamicPageNumber === (int) $dynamicPaging['page']) {
                                $dynamicPageItemClass = 'page-item active';
                                $dynamicPageCurrent   = ' aria-current="page"';
                            }
                            ?>
                            <li class="<?php echo $dynamicPageItemClass; ?>">
                                <a class="page-link" href="/account/dynamic-codes/?page=<?php echo (int) $dynamicPageNumber; ?>#dynamic-list"<?php echo $dynamicPageCurrent; ?>><?php echo (int) $dynamicPageNumber; ?></a>
                            </li>
                            <?php } ?>
                        </ul>
                    </nav>
                    <?php } ?>
                    <?php } ?>
                </div>
            </div>

            <?php /* ❓ In-app help (WP4i, #171): a native <details> box, so it opens and
                     closes without JavaScript and is read by screen readers as a button. */ ?>
            <details class="card shadow-sm mb-4" id="dynamic-help">
                <summary class="card-header bg-transparent fw-semibold">
                    <i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i>How dynamic codes work
                </summary>
                <div class="card-body small">
                    <ul class="mb-0">
                        <li>The code holds a short address on QRmy.Link. Go2My.Link, our link service, answers it and sends each person on to your destination.</li>
                        <li>Change the destination whenever you like: the printed code stays the same. A destination must be a full web address; other short-link or redirect services are not allowed, because they hide where the code really leads.</li>
                        <li>Every destination is checked for known harmful pages when it is set and once a day. A harmful destination is refused, or the code is suspended. If we trust your account, a destination that cannot be checked at once (also when your account has used its own checks for the day) goes live first and is checked as soon as possible, for a limited number of destinations at a time. Each one that goes live first uses one of your daily checks; once those are used up, a limited number more a day can go live first, and after that they wait for their check until the next day. If an earlier one turns out to be harmful after you have already changed the code, the code keeps its newer destination and our team reviews your account.</li>
                        <li>We make a limited number of these checks each day. If a new destination cannot be checked straight away, it waits for its check (usually within a day, but it can take longer when many are waiting) and we email you when it is done; until then your code keeps its current destination, and a new code cannot be scanned yet.</li>
                        <li>Switching a code off shows people a page saying it is not in use. It still counts towards your limit, so you can switch it back on later.</li>
                        <li>A code can be changed (a new destination, or switched on) up to <?php echo $dynamicChangesPerDay; ?> times a day. Changing it back to a destination it had in the last <?php echo (int) $dynamicChangeLimits['undoWindowHours']; ?> hours, or switching it off and on again, counts as changing it back: that can be done <?php echo (int) $dynamicChangeLimits['undosPerDay']; ?> time(s) a day. After <?php echo (int) $dynamicChangeLimits['undosForCoolingOff']; ?> times within <?php echo (int) $dynamicChangeLimits['undoCountDays']; ?> days the code has a <?php echo (int) $dynamicChangeLimits['coolingOffDays']; ?>-day cooling-off: it keeps working as it is, but cannot be changed or switched on until it ends. Switching a code off always works.</li>
                        <li>The scan total is counted by Go2My.Link. Only the total is shown; nothing about the people who scan.</li>
                        <li>Anyone can report a code that leads somewhere harmful. A code reported by several different people may be suspended at once, until our team has looked at it.</li>
                        <li>If you delete your account, you choose what happens to your codes: switched off, or kept working for a while or for ever.</li>
                    </ul>
                    <p class="mt-2 mb-0">
                        More in our <a href="/terms#dynamic-codes">Terms (section 4.2)</a> and
                        <a href="/privacy#dynamic-scans">Privacy Policy (section 5.4)</a>.
                    </p>
                </div>
            </details>
            <?php } ?>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
