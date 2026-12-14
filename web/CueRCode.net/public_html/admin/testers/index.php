<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Admin: testers and test accounts (#210 P8)
 * ==============================================================================
 *
 * Path: public_html/admin/testers/index.php
 *
 * A Global Admin marks, on one person's account:
 *   - "test account": on a test site, the actions on members work only for
 *     test accounts (decision 0078), and only a test account can be deleted
 *     there (decision 0076);
 *   - which test sites (alpha, beta, release-candidate) the person may open
 *     (decision 0077). Global Admins always get in.
 * Saving works on the LIVE site only (siteCopyAccountSetTestMarks()), so a
 * test site can never mark a real member as a test account. Every change
 * needs a reason and a fresh password, and is kept in the admin change log.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         _functions/fn_site_copy_accounts.php
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/testers/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';

$testersMessages = [];
$testersIsLive   = (siteCopyValuesCopy() === 'live');

// ==============================================================================
// 📤 POST: find a person, or save their marks
// ==============================================================================
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $testersAction = '';
    if (isset($_POST['testers_action']) && is_string($_POST['testers_action'])) {
        $testersAction = $_POST['testers_action'];
    }

    // 🛡️ CSRF and same site always; a fresh password only for a save.
    $testersCheck = adminCheckPost($adminUser, ($testersAction === 'save'));

    if (!$testersCheck['ok']) {
        if ($testersCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $testersMessages[] = ['type' => 'danger', 'text' => $testersCheck['message']];
    } elseif ($testersAction === 'find') {
        $testersTyped = '';
        if (isset($_POST['email']) && is_string($_POST['email'])) {
            $testersTyped = $_POST['email'];
        }
        $testersFound = adminLimitsFindUserIdByEmail($testersTyped);
        if ($testersFound === null) {
            $testersMessages[] = ['type' => 'warning', 'text' => 'No account has exactly that email address.'];
        } else {
            adminRedirect('/admin/testers/?person=' . $testersFound . '#person');
        }
    } elseif ($testersAction === 'save') {
        $testersPerson = 0;
        if (isset($_POST['person']) && is_string($_POST['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $_POST['person']) === 1) {
            $testersPerson = (int) $_POST['person'];
        }
        $testersSites = [];
        if (isset($_POST['sites']) && is_array($_POST['sites'])) {
            foreach ($_POST['sites'] as $testersSite) {
                if (is_string($testersSite)) {
                    $testersSites[] = $testersSite;
                }
            }
        }
        $testersReason = '';
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $testersReason = $_POST['reason'];
        }
        $testersIsTest = (isset($_POST['is_test']) && $_POST['is_test'] === '1');

        if ($testersPerson === 0) {
            $testersMessages[] = ['type' => 'danger', 'text' => 'That person was not recognised, so nothing was saved.'];
        } else {
            $testersSaved = siteCopyAccountSetTestMarks($adminUser, $testersPerson, $testersIsTest, $testersSites, $testersReason);
            if ($testersSaved['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $testersSaved['message']);
                adminRedirect('/admin/testers/?person=' . $testersPerson . '#person');
            }
            $testersMessages[] = ['type' => 'danger', 'text' => $testersSaved['message']];
        }
    } else {
        $testersMessages[] = ['type' => 'danger', 'text' => 'That request was not understood, so nothing was saved.'];
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$testersPersonId = 0;
if (isset($_GET['person']) && is_string($_GET['person']) && preg_match('/^[1-9][0-9]{0,9}$/D', $_GET['person']) === 1) {
    $testersPersonId = (int) $_GET['person'];
}

$testersPerson      = null;
$testersPersonEmail = '';
if ($testersPersonId > 0) {
    $testersPerson = siteCopyAccountFacts($testersPersonId);
    $testersFound  = adminLimitsFindPerson($testersPersonId, 'dynamic_codes');
    if ($testersPerson === null || $testersFound === null) {
        $testersPerson = null;
        $testersMessages[] = ['type' => 'warning', 'text' => 'That person was not found.'];
    } else {
        $testersPersonEmail = (string) $testersFound['user']['email'];
    }
}

$testersReady   = siteCopyAccountsReady();
$testersList    = siteCopyAccountsMarked();
$testersCanEdit = adminReauthIsCurrent($adminUser);
$testersLabels  = ['alpha' => 'alpha', 'beta' => 'beta', 'rc' => 'release-candidate'];

/**
 * ✍️ The words for a person's ticked test sites ("alpha, rc" or "none"). PURE.
 *
 * @param array<int, string> $sites
 * @return string
 */
function testersSitesText(array $sites): string
{
    if ($sites === []) {
        return 'none';
    }

    return implode(', ', $sites);
}

/**
 * ☑️ " checked" when a box starts ticked, otherwise nothing. PURE.
 *
 * @param bool $ticked
 * @return string
 */
function testersChecked(bool $ticked): string
{
    if ($ticked) {
        return ' checked';
    }

    return '';
}

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Testers and test accounts';
$pageDescription = 'Private screen for CueRCode Global Admins: who may open the test sites, and which accounts are test accounts.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-testers';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive     = 'testers';
$testersMessages = array_merge(adminFlashTake(), $testersMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Testers and test accounts</h1>
                    <p class="text-body-secondary mb-4">
                        The test sites share the live database, so every account is real. Only Global Admins and the people
                        ticked here may open a test site. On a test site, actions on members (trust, suspending or lifting a code,
                        abuse reports, own limits) and deleting an account work only for test accounts. These marks are set on the
                        live site only; every change needs a reason and is kept in the admin change log.
                    </p>

                    <?php echo adminRenderMessages($testersMessages); ?>

                    <?php if (!$testersIsLive) { ?>
                    <div class="alert alert-warning" role="note">
                        <i class="fa-solid fa-flask me-1" aria-hidden="true"></i>
                        This is not the live site, so these marks can be seen here but only changed on the live site.
                    </div>
                    <?php } ?>

                    <?php if (!$testersReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade needed - testers and test accounts cannot be set until upgrade 0043 is applied. Until then only Global Admins can open a test site.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>
                    <?php } ?>

                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>Find a person</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="/admin/testers/" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="testers_action" value="find">
                                <div class="mb-3">
                                    <label class="form-label" for="testers-email">Their email address (exactly as they signed up)</label>
                                    <input class="form-control" type="email" id="testers-email" name="email" maxlength="255" autocomplete="off" required>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Find
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if ($testersPerson !== null) { ?>
                    <div class="card shadow-sm mb-4" id="person">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-user me-2" aria-hidden="true"></i><?php echo adminEscape($testersPersonEmail); ?></h2>
                        </div>
                        <div class="card-body">
                            <?php if ($testersPerson['isGlobalAdmin']) { ?>
                            <p><?php echo adminStatusHtml('good', 'A Global Admin: always let into every test site.'); ?></p>
                            <?php } ?>
                            <?php if ($testersIsLive && $testersReady && $testersCanEdit) { ?>
                            <form method="POST" action="/admin/testers/">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="testers_action" value="save">
                                <input type="hidden" name="person" value="<?php echo (int) $testersPerson['userID']; ?>">
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" value="1" id="testers-is-test" name="is_test"<?php echo testersChecked($testersPerson['isTestAccount']); ?>>
                                    <label class="form-check-label" for="testers-is-test">A test account (a test site may act on it and delete it)</label>
                                </div>
                                <fieldset class="mb-3">
                                    <legend class="form-label fs-6">Test sites this person may open</legend>
                                    <?php foreach ($testersLabels as $testersSite => $testersSiteLabel) { ?>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" value="<?php echo adminEscape($testersSite); ?>" id="testers-site-<?php echo adminEscape($testersSite); ?>" name="sites[]"<?php echo testersChecked(in_array($testersSite, $testersPerson['testerSites'], true)); ?>>
                                        <label class="form-check-label" for="testers-site-<?php echo adminEscape($testersSite); ?>"><?php echo adminEscape($testersSiteLabel); ?></label>
                                    </div>
                                    <?php } ?>
                                </fieldset>
                                <div class="mb-3">
                                    <label class="form-label" for="testers-reason">Reason (required, kept in the admin change log)</label>
                                    <input class="form-control" type="text" id="testers-reason" name="reason" maxlength="500" required>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> Save
                                </button>
                            </form>
                            <?php } else { ?>
                            <dl class="row mb-3">
                                <dt class="col-sm-5">Test account</dt>
                                <dd class="col-sm-7"><?php if ($testersPerson['isTestAccount']) { ?>Yes<?php } else { ?>No<?php } ?></dd>
                                <dt class="col-sm-5">Test sites ticked</dt>
                                <dd class="col-sm-7"><?php echo adminEscape(ucfirst(testersSitesText($testersPerson['testerSites']))); ?></dd>
                            </dl>
                            <?php if ($testersIsLive && $testersReady && !$testersCanEdit) { ?>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/testers/?person=' . (int) $testersPerson['userID']); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } ?>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>

                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-list me-2" aria-hidden="true"></i>Marked accounts</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($testersList === null) { ?>
                            <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read.'); ?></p>
                            <?php } elseif ($testersList === []) { ?>
                            <p class="mb-0">No account is a test account or a tester yet.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($testersList as $testersRow) { ?>
                                <li class="mb-2">
                                    <a href="/admin/testers/?person=<?php echo (int) $testersRow['userID']; ?>#person"><?php echo adminEscape($testersRow['email']); ?></a>
                                    <br><span class="small text-body-secondary">
                                        <?php if ($testersRow['isTestAccount']) { ?>Test account<?php } else { ?>Real account<?php } ?>;
                                        test sites: <?php echo adminEscape(testersSitesText($testersRow['testerSites'])); ?>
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
