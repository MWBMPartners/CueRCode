<?php
/**
 * ==============================================================================
 * 🎚️ CueRCode - Admin: one person's own limits (Global Admins only)
 * ==============================================================================
 *
 * Path: public_html/admin/limits/index.php
 *
 * WHAT IT IS (plain English):
 *   Every plan has limits: API calls, API keys, saved codes, codes in one
 *   bulk request, dynamic codes. A Global Admin can approve more for one
 *   named person (decision 0031; every limit since plan 1.4). On this page
 *   they can:
 *     - SEE everyone who has their own number, with the reason;
 *     - FIND one person by their exact email address and see, for every
 *       limit the plans have, their plan's number, their own number and the
 *       number that applies (a limit added to a plan appears by itself);
 *     - SET their own number for one limit (with a written reason) or REMOVE
 *       it. Their existing API keys follow at their next call.
 *   Decision 0045: the own number only ever RAISES the plan's number (the
 *   person gets the higher of the two) and is ignored while a payment is
 *   overdue. The saving is adminSetUserLimitOverride() (fn_admin_limits.php),
 *   which writes the admin change log in the same transaction.
 *
 * Safety: requireGlobalAdminPage() first; every POST checks the CSRF token
 * and the same-site Origin; a save also needs a fresh password confirmation.
 * An email address is never put in an address bar: finding is a POST, and the
 * page then shows the person by their account number (?person=<number>), and
 * the limit being changed by its key (&limit=<key>).
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4c, #166)
 * @see         _functions/fn_admin_limits.php
 * @see         docs/decisions/0031, 0045
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/limits/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';

$limitsMessages = [];

// 📋 Every limit the plans have (null = the plans could not be read).
$limitsKeys     = adminLimitsKnownKeys();
$limitsPlanOnly = adminLimitsPlanOnly();

// 👤 The person being looked at (GET, or the save form's POST), and the limits
//    they hold their own number for, which may include one no plan has now.
$limitsPersonId = 0;
foreach ([$_GET, $_POST] as $limitsSource) {
    if ($limitsPersonId === 0 && isset($limitsSource['person']) && is_string($limitsSource['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $limitsSource['person']) === 1) {
        $limitsPersonId = (int) $limitsSource['person'];
    }
}
$limitsHeldKeys = [];
if ($limitsPersonId > 0) {
    $limitsHeldKeys = adminLimitsPersonOwnKeys($limitsPersonId);
    if ($limitsHeldKeys === null) {
        $limitsHeldKeys = [];
        $limitsMessages[] = ['type' => 'warning', 'text' => 'Their own numbers could not all be read just now. Please reload the page.'];
    }
}

// 🎯 The one being changed: only a limit from those lists, '' = none chosen.
$limitsKey      = '';
$limitsKeyAsked = null;
if (isset($_POST['limit_key'])) {
    $limitsKeyAsked = $_POST['limit_key'];
} elseif (isset($_GET['limit'])) {
    $limitsKeyAsked = $_GET['limit'];
}
if (is_string($limitsKeyAsked) && $limitsKeys !== null && in_array($limitsKeyAsked, array_merge($limitsKeys, $limitsHeldKeys), true)) {
    $limitsKey = $limitsKeyAsked;
}

// ==============================================================================
// 📤 POST: find a person, or save their own number
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $limitsAction = '';
    if (isset($_POST['limits_action']) && is_string($_POST['limits_action'])) {
        $limitsAction = $_POST['limits_action'];
    }

    // 🛡️ CSRF and same site always; a fresh password only for a save.
    $limitsCheck = adminCheckPost($adminUser, ($limitsAction === 'save'));

    if (!$limitsCheck['ok']) {
        if ($limitsCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $limitsMessages[] = ['type' => 'danger', 'text' => $limitsCheck['message']];
    } elseif ($limitsAction === 'find') {
        $limitsTyped = '';
        if (isset($_POST['email']) && is_string($_POST['email'])) {
            $limitsTyped = $_POST['email'];
        }
        $limitsFound = adminLimitsFindUserIdByEmail($limitsTyped);
        if ($limitsFound === null) {
            $limitsMessages[] = ['type' => 'warning', 'text' => 'No account has exactly that email address.'];
        } else {
            adminRedirect('/admin/limits/?person=' . $limitsFound . '#person');
        }
    } elseif ($limitsAction === 'save') {
        $limitsPerson = 0;
        if (isset($_POST['person']) && is_string($_POST['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $_POST['person']) === 1) {
            $limitsPerson = (int) $_POST['person'];
        }
        $limitsValueText = '';
        if (isset($_POST['own_number']) && is_string($_POST['own_number'])) {
            $limitsValueText = $_POST['own_number'];
        }
        if (isset($_POST['remove']) && $_POST['remove'] === '1') {
            $limitsValueText = '';
        }
        $limitsReason = '';
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $limitsReason = $_POST['reason'];
        }

        $limitsChecked = adminUserLimitOverrideCheck($limitsKey, $limitsValueText, $limitsReason);
        if ($limitsPerson === 0) {
            $limitsMessages[] = ['type' => 'danger', 'text' => 'That person was not recognised, so nothing was saved.'];
        } elseif ($limitsKeys === null) {
            $limitsMessages[] = ['type' => 'danger', 'text' => 'The plans could not be read, so nothing was saved. Please try again.'];
        } elseif ($limitsKey === '') {
            $limitsMessages[] = ['type' => 'danger', 'text' => 'That limit was not recognised, so nothing was saved.'];
        } elseif (!$limitsChecked['ok']) {
            $limitsMessages[] = ['type' => 'danger', 'text' => $limitsChecked['error']];
        } else {
            $limitsSaved = adminSetUserLimitOverride($adminUser, $limitsPerson, $limitsKey, $limitsChecked['value'], $limitsChecked['reason']);
            if ($limitsSaved['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $limitsSaved['message']);
                adminRedirect('/admin/limits/?person=' . $limitsPerson . '#person');
            }
            $limitsMessages[] = ['type' => 'danger', 'text' => $limitsSaved['message']];
        }
    } else {
        $limitsMessages[] = ['type' => 'danger', 'text' => 'That request was not understood, so nothing was saved.'];
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$limitsPerson = null;
$limitsAll    = [];
if ($limitsPersonId > 0 && $limitsKeys !== null) {
    $limitsOverview = adminLimitsPersonOverview($limitsPersonId, array_merge($limitsKeys, array_values(array_diff($limitsHeldKeys, $limitsKeys))));
    if ($limitsOverview === null) {
        $limitsMessages[] = ['type' => 'warning', 'text' => 'That person was not found, or their limits could not be read just now.'];
    } else {
        $limitsPerson = $limitsOverview['person'];
        $limitsAll    = $limitsOverview['limits'];
    }
}
if ($limitsKeys === null) {
    $limitsMessages[] = ['type' => 'warning', 'text' => 'The plans could not be read just now. Please reload the page.'];
}

$limitsOnTest     = siteCopyIsTest(siteCopyValuesCopy());
$limitsList       = adminLimitsListOverrides();
$limitsCanEdit    = adminReauthIsCurrent($adminUser);
$limitsReady      = adminTableExists('tblUserLimitOverrides');
$limitsTimezone   = adminDisplayTimezone();
$limitsTimezoneTx = adminTimezoneLabel($limitsTimezone);

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'People\'s own limits';
$pageDescription = 'Private screen for CueRCode Global Admins: raise a plan limit for one person.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-limits';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive    = 'limits';
$limitsMessages = array_merge(adminFlashTake(), $limitsMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">People's own limits</h1>
                    <p class="text-body-secondary mb-4">
                        Every plan has limits, for example API calls a minute or saved codes. Here you can approve more for one person.
                        Their own number only ever raises their plan's number (they get the higher of the two), and it is
                        ignored while a payment is overdue. Every change needs a reason and is kept in the admin change log.
                        API keys follow a change from their next call.
                    </p>

                    <?php echo adminRenderMessages($limitsMessages); ?>

                    <?php if (!$limitsReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade needed - own limits cannot be set until the waiting upgrades are applied.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>
                    <?php } ?>

                    <?php /* 🔎 Find a person */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>Find a person</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="/admin/limits/" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="limits_action" value="find">
                                <div class="mb-3">
                                    <label class="form-label" for="limits-email">Their email address (exactly as they signed up)</label>
                                    <input class="form-control" type="email" id="limits-email" name="email" maxlength="255" autocomplete="off" required>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Find
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if ($limitsPerson !== null) { ?>
                    <?php $limitsUserNumber = (int) $limitsPerson['user']['userID']; ?>
                    <div class="card shadow-sm mb-4" id="person">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0 text-break"><i class="fa-solid fa-user me-2" aria-hidden="true"></i><?php echo adminEscape($limitsPerson['user']['email']); ?></h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-3">
                                <dt class="col-sm-4">Account number</dt>
                                <dd class="col-sm-8"><?php echo $limitsUserNumber; ?></dd>
                                <dt class="col-sm-4">Account status</dt>
                                <dd class="col-sm-8"><?php echo adminEscape($limitsPerson['user']['status']); ?><?php if ($limitsPerson['user']['emailVerifiedAt'] === null) { ?> (email not confirmed - they cannot make dynamic codes yet)<?php } ?></dd>
                                <dt class="col-sm-4">Plan</dt>
                                <dd class="col-sm-8"><?php echo adminEscape($limitsPerson['planName']); ?><?php if ($limitsPerson['pastDue']) { ?> (payment overdue - these are the numbers until it is paid, and their own numbers are ignored)<?php } ?></dd>
                            </dl>

                            <?php if ($limitsOnTest) { ?>
                            <p class="small text-body-secondary">On this test site the plan's number is the stricter of its own plan and live's; live's is shown beside it.</p>
                            <?php } ?>

                            <h3 class="h6">Their limits</h3>
                            <ul class="list-group list-group-flush mb-0">
                                <?php foreach ($limitsAll as $limitsRowKey => $limitsOne) { ?>
                                <?php
                                $limitsName     = adminLimitsDescribe((string) $limitsRowKey);
                                $limitsPlanText = adminLimitsNumberText((int) $limitsOne['planNumber']);
                                if (!$limitsOne['planHas']) {
                                    $limitsPlanText = 'not set';
                                }
                                $limitsLocked   = isset($limitsPlanOnly[$limitsRowKey]);
                                // 🕳️ No plan has it now: it can only be removed.
                                $limitsOrphan   = !in_array((string) $limitsRowKey, $limitsKeys, true);
                                if ($limitsOrphan) {
                                    $limitsName['help'] = 'No plan has this limit now, so a number for it can only be removed.';
                                }
                                ?>
                                <li class="list-group-item px-0" id="limit-<?php echo adminEscape((string) $limitsRowKey); ?>">
                                    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2">
                                        <h4 class="h6 mb-0"><?php echo adminEscape($limitsName['name']); ?></h4>
                                        <?php if (!$limitsLocked && (!$limitsOrphan || $limitsOne['own'] !== null)) { ?>
                                        <a href="/admin/limits/?person=<?php echo $limitsUserNumber; ?>&amp;limit=<?php echo rawurlencode((string) $limitsRowKey); ?>#change-limit"<?php if ($limitsRowKey === $limitsKey) { ?> aria-current="true"<?php } ?>>Change<span class="visually-hidden"> <?php echo adminEscape($limitsName['name']); ?></span></a>
                                        <?php } ?>
                                    </div>
                                    <p class="small text-body-secondary mb-1"><?php echo adminEscape($limitsName['help']); ?></p>
                                    <?php if ($limitsLocked) { ?>
                                    <p class="mb-0">Plan's number: <?php echo adminEscape($limitsPlanText); ?></p>
                                    <?php } else { ?>
                                    <p class="mb-0">
                                        Number that applies now: <strong><?php echo adminEscape(adminLimitsNumberText((int) $limitsOne['applies'])); ?></strong>
                                        <span class="d-block">Plan's number: <?php echo adminEscape($limitsPlanText); ?><?php if ($limitsOnTest) { ?> (live: <?php echo adminEscape(adminLimitsNumberText((int) $limitsOne['livePlanNumber'])); ?>)<?php } ?></span>
                                        <?php if ($limitsOne['own'] !== null) { ?>
                                        <span class="d-block text-break">
                                            Their own number: <?php echo adminEscape(adminLimitsNumberText((int) $limitsOne['own']['limitValue'])); ?>
                                            - <?php echo adminEscape((string) $limitsOne['own']['reason']); ?>
                                            (<?php echo adminEscape(adminFormatUtcForDisplay((string) $limitsOne['own']['updatedAt'], $limitsTimezone)); ?>
                                            <?php echo adminEscape($limitsTimezoneTx); ?><?php if ($limitsOne['own']['setByEmail'] !== null) { ?>, by <?php echo adminEscape($limitsOne['own']['setByEmail']); ?><?php } ?>)
                                        </span>
                                        <?php } else { ?>
                                        <span class="d-block text-break">Their own number: none<?php if ($limitsOne['removed'] !== null) { ?>
                                            - removed: <?php echo adminEscape((string) $limitsOne['removed']['reason']); ?>
                                            (<?php echo adminEscape(adminFormatUtcForDisplay((string) $limitsOne['removed']['updatedAt'], $limitsTimezone)); ?>
                                            <?php echo adminEscape($limitsTimezoneTx); ?><?php if ($limitsOne['removed']['setByEmail'] !== null) { ?>, by <?php echo adminEscape($limitsOne['removed']['setByEmail']); ?><?php } ?>)<?php } ?></span>
                                        <?php } ?>
                                        <?php if ($limitsOne['held'] !== null) { ?>
                                        <span class="d-block">Codes that count now: <?php echo adminEscape(number_format((int) $limitsOne['held'])); ?></span>
                                        <?php } ?>
                                    </p>
                                    <?php } ?>
                                </li>
                                <?php } ?>
                            </ul>
                        </div>
                    </div>

                    <?php if ($limitsKey !== '' && !isset($limitsPlanOnly[$limitsKey]) && isset($limitsAll[$limitsKey])
                        && (in_array($limitsKey, $limitsKeys, true) || $limitsAll[$limitsKey]['own'] !== null)) { ?>
                    <?php
                    $limitsChosen     = adminLimitsDescribe($limitsKey);
                    $limitsRemoveOnly = !in_array($limitsKey, $limitsKeys, true);
                    $limitsOwnValue   = '';
                    if ($limitsAll[$limitsKey]['own'] !== null) {
                        $limitsOwnValue = (string) (int) $limitsAll[$limitsKey]['own']['limitValue'];
                    }
                    $limitsReasonBack = '';
                    // ✍️ After a refused save, give back what was typed.
                    if (isset($_POST['limits_action']) && $_POST['limits_action'] === 'save') {
                        if (isset($_POST['own_number']) && is_string($_POST['own_number'])) {
                            $limitsOwnValue = mb_substr($_POST['own_number'], 0, 8, 'UTF-8');
                        }
                        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
                            $limitsReasonBack = mb_substr($_POST['reason'], 0, 500, 'UTF-8');
                        }
                    }
                    ?>
                    <div class="card shadow-sm mb-4" id="change-limit">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-pen me-2" aria-hidden="true"></i>Change: <?php echo adminEscape($limitsChosen['name']); ?></h2>
                        </div>
                        <div class="card-body">
                            <?php if (!$limitsReady) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Apply the waiting database upgrades first.'); ?></p>
                            <?php } elseif ($limitsCanEdit) { ?>
                            <form method="POST" action="/admin/limits/?person=<?php echo $limitsUserNumber; ?>&amp;limit=<?php echo rawurlencode($limitsKey); ?>" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="limits_action" value="save">
                                <input type="hidden" name="person" value="<?php echo $limitsUserNumber; ?>">
                                <input type="hidden" name="limit_key" value="<?php echo adminEscape($limitsKey); ?>">
                                <?php if ($limitsRemoveOnly) { ?>
                                <input type="hidden" name="remove" value="1">
                                <p>No plan has this limit now, so their own number can only be removed.</p>
                                <?php } else { ?>
                                <div class="mb-3">
                                    <label class="form-label" for="limits-number">Their own number (<?php echo adminEscape($limitsChosen['name']); ?>)</label>
                                    <input class="form-control" type="text" inputmode="numeric" id="limits-number" name="own_number" maxlength="8"
                                           value="<?php echo adminEscape($limitsOwnValue); ?>" aria-describedby="limits-number-help">
                                    <div class="form-text" id="limits-number-help">
                                        A whole number from 1 to <?php echo adminEscape(number_format(CUERCODE_ADMIN_LIMIT_OVERRIDE_MAX)); ?>, or -1 for no limit.
                                        Leave it empty to use the plan's number again. A number at or below the plan's number changes nothing.
                                    </div>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" value="1" id="limits-remove" name="remove">
                                    <label class="form-check-label" for="limits-remove">Remove their own number (the plan's number applies again)</label>
                                </div>
                                <?php } ?>
                                <div class="mb-3">
                                    <label class="form-label" for="limits-reason">Reason (required)</label>
                                    <input class="form-control" type="text" id="limits-reason" name="reason" maxlength="500" required
                                           value="<?php echo adminEscape($limitsReasonBack); ?>" aria-describedby="limits-reason-help">
                                    <div class="form-text" id="limits-reason-help">One line, up to 500 characters. It is kept in the admin change log.</div>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> <?php if ($limitsRemoveOnly) { ?>Remove their own number<?php } else { ?>Save their own number<?php } ?>
                                </button>
                            </form>
                            <?php } else { ?>
                            <p class="mb-3"><?php echo adminStatusHtml('locked', 'Editing is locked. Confirm your password to change this person\'s number.'); ?></p>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/limits/?person=' . $limitsUserNumber . '&limit=' . $limitsKey); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>
                    <?php } ?>

                    <?php /* 📋 Everyone with their own number */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-list me-2" aria-hidden="true"></i>People with their own number</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($limitsList === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($limitsList === []) { ?>
                                <p class="mb-0 text-body-secondary">Nobody has their own number yet: everyone has their plan's numbers.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($limitsList as $limitsRow) { ?>
                                <li class="mb-3">
                                    <a class="fw-semibold text-break" href="/admin/limits/?person=<?php echo (int) $limitsRow['userID']; ?>#limit-<?php echo adminEscape((string) $limitsRow['limitKey']); ?>"><?php echo adminEscape(adminMaskEmail((string) $limitsRow['email'])); ?></a>
                                    (account <?php echo (int) $limitsRow['userID']; ?>):
                                    <?php echo adminEscape(adminLimitsDescribe((string) $limitsRow['limitKey'])['name']); ?>,
                                    <?php echo adminEscape(adminLimitsNumberText((int) $limitsRow['limitValue'])); ?>
                                    <br><span class="small text-body-secondary text-break">
                                        <?php echo adminEscape((string) $limitsRow['reason']); ?> -
                                        <?php echo adminEscape(adminFormatUtcForDisplay((string) $limitsRow['updatedAt'], $limitsTimezone)); ?>
                                        (<?php echo adminEscape($limitsTimezoneTx); ?>)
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
