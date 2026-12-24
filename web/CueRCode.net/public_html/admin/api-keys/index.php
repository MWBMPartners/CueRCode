<?php
/**
 * ==============================================================================
 * 🔑 CueRCode - Admin: every API key (Global Admins only)
 * ==============================================================================
 *
 * Path: public_html/admin/api-keys/index.php
 *
 * WHAT IT IS (plain English):
 *   A list of every API key, working or not, with the account it belongs to,
 *   its limits, how much it is used, and WHEN and WHY it ends or ended
 *   (decisions 0107 and 0119). It also shows keys that a program still tries
 *   although they have stopped. A Global Admin can end a key here, for
 *   example because it has been leaked.
 *
 *   Ended keys stay in the list: nothing is deleted (decision 0120).
 *
 * Safety: requireGlobalAdminPage() first; every POST checks the CSRF token
 * and the same-site Origin; ending a key also needs a fresh password
 * confirmation and a reason, and is written to the admin change log in the
 * same transaction. On a test site only a test account's keys can be ended
 * (decision 0078). A whole key is never shown: the site does not have it.
 * An email address is never put in an address bar: finding is a POST, and the
 * page then shows the person by their account number (?person=<number>).
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236, stage 4 of the app accounts and keys plan)
 * @see         _functions/fn_admin_api_keys.php
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/api-keys/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_api_keys.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';

$keysMessages = [];
$keysReady    = apiKeyExpiryReady();
$keysViews    = adminApiKeysViews();

// ==============================================================================
// 🔎 What is asked for: the view, one account, one key, the page number
// ==============================================================================

/**
 * 🔢 A whole number from the address or the form, 0 when it is not one.
 */
$keysNumber = static function (array $from, string $name): int {
    if (isset($from[$name]) && is_string($from[$name]) && preg_match('/^[1-9][0-9]{0,8}$/D', $from[$name]) === 1) {
        return (int) $from[$name];
    }
    return 0;
};

$keysView = 'all';
if (isset($_GET['show']) && is_string($_GET['show']) && isset($keysViews[$_GET['show']])) {
    $keysView = $_GET['show'];
}
$keysPersonId = $keysNumber($_GET, 'person');
$keysChosenId = $keysNumber($_GET, 'key');
$keysPageNo   = max(1, $keysNumber($_GET, 'page'));

/**
 * 🔗 This page's address with some of what is asked for changed (0 = left out).
 */
$keysLink = static function (array $change) use ($keysView, $keysPersonId): string {
    $parts = array_merge(['show' => $keysView, 'person' => $keysPersonId, 'key' => 0, 'page' => 0], $change);
    foreach ($parts as $name => $value) {
        if ($value === 0 || ($name === 'show' && $value === 'all') || ($name === 'page' && $value === 1)) {
            unset($parts[$name]);
        }
    }
    if ($parts === []) {
        return '/admin/api-keys/';
    }
    return '/admin/api-keys/?' . http_build_query($parts);
};

// ==============================================================================
// 📤 POST: find an account, or end a key
// ==============================================================================
$keysReasonBack = '';
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $keysAction = '';
    if (isset($_POST['keys_action']) && is_string($_POST['keys_action'])) {
        $keysAction = $_POST['keys_action'];
    }

    // 🛡️ CSRF and same site always; a fresh password only to end a key.
    $keysCheck = adminCheckPost($adminUser, ($keysAction === 'end'));

    if (!$keysCheck['ok']) {
        if ($keysCheck['reason'] !== 'reauth') {
            http_response_code(403);
        }
        $keysMessages[] = ['type' => 'danger', 'text' => $keysCheck['message']];
    } elseif ($keysAction === 'find') {
        $keysTyped = '';
        if (isset($_POST['email']) && is_string($_POST['email'])) {
            $keysTyped = $_POST['email'];
        }
        $keysFound = adminLimitsFindUserIdByEmail($keysTyped);
        if ($keysFound === null) {
            $keysMessages[] = ['type' => 'warning', 'text' => 'No account has exactly that email address.'];
        } else {
            adminRedirect('/admin/api-keys/?person=' . $keysFound . '#keys');
        }
    } elseif ($keysAction === 'end') {
        if (isset($_POST['reason']) && is_string($_POST['reason'])) {
            $keysReasonBack = mb_substr($_POST['reason'], 0, 500, 'UTF-8');
        }
        $keysEndId = $keysNumber($_POST, 'key');
        if ($keysEndId === 0) {
            $keysMessages[] = ['type' => 'danger', 'text' => 'That key was not recognised, so nothing was changed.'];
        } else {
            $keysEnded = adminApiKeyEnd($adminUser, $keysEndId, $keysReasonBack);
            if ($keysEnded['ok']) {
                adminReauthTouch($adminUser);
                adminFlashAdd('success', $keysEnded['message']);
                adminRedirect($keysLink([]));
            }
            $keysMessages[] = ['type' => 'danger', 'text' => $keysEnded['message']];
        }
    } else {
        $keysMessages[] = ['type' => 'danger', 'text' => 'That request was not understood, so nothing was changed.'];
    }
}

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$keysList   = null;
$keysChosen = null;
if ($keysReady === true) {
    $keysPersonAsked = null;
    if ($keysPersonId > 0) {
        $keysPersonAsked = $keysPersonId;
    }
    $keysList = adminApiKeysPage($keysView, $keysPersonAsked, $keysPageNo);
    if ($keysChosenId > 0) {
        $keysOne = adminApiKeysPage('all', null, 1, $keysChosenId);
        if ($keysOne !== null && $keysOne['keys'] !== []) {
            $keysChosen = $keysOne['keys'][0];
        } else {
            $keysMessages[] = ['type' => 'warning', 'text' => 'That key was not found, or could not be read just now.'];
        }
    }
}
$keysCanEdit    = adminReauthIsCurrent($adminUser);
$keysTimezone   = adminDisplayTimezone();
$keysTimezoneTx = adminTimezoneLabel($keysTimezone);

/**
 * 🗓️ A stored time for this page, or the given word when there is none.
 */
$keysTime = static function (?string $utc, string $none) use ($keysTimezone): string {
    $shown = adminFormatUtcForDisplay($utc, $keysTimezone);
    if ($shown === '') {
        return $none;
    }
    return $shown;
};

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'API keys';
$pageDescription = 'Private screen for CueRCode Global Admins: every API key, when it ends, and ending one.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-api-keys';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive  = 'api-keys';
$keysMessages = array_merge(adminFlashTake(), $keysMessages);

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">API keys</h1>
                    <p class="text-body-secondary mb-4">
                        Every API key, working or not. A key that has ended stays in this list and never works again by itself.
                        When keys end, and who is emailed before they do, is on the <a href="/admin/settings/#section-api-keys">settings screen</a>.
                        Times are in <?php echo adminEscape($keysTimezoneTx); ?>.
                    </p>

                    <?php echo adminRenderMessages($keysMessages); ?>

                    <?php if ($keysReady !== true) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <?php if ($keysReady === false) { ?>
                            <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade 0060 is needed - the keys cannot be shown until the waiting upgrades are applied.'); ?></p>
                            <a href="/admin/upgrades/">See database upgrades</a>
                            <?php } else { ?>
                            <p class="mb-0"><?php echo adminStatusHtml('warning', 'The keys could not be read just now. Please reload the page.'); ?></p>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } else { ?>

                    <?php if ($keysChosen !== null) { ?>
                    <?php /* 🛑 End one key */ ?>
                    <div class="card shadow-sm mb-4" id="end-key">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-ban me-2" aria-hidden="true"></i>End API key number <?php echo (int) $keysChosen['id']; ?></h2>
                        </div>
                        <div class="card-body">
                            <?php $keysRefusal = adminApiKeyEndRefusal($keysChosen['userID']); ?>
                            <p class="cuercode-wrap-anywhere">
                                <?php echo adminEscape($keysChosen['name']); ?> (starts with <code><?php echo adminEscape($keysChosen['prefix']); ?></code><?php if ($keysChosen['userID'] !== null) { ?>, account <?php echo (int) $keysChosen['userID']; ?><?php } ?>)
                            </p>
                            <?php if (!$keysChosen['canEnd']) { ?>
                            <p class="mb-0"><?php echo adminStatusHtml('neutral', 'This key has already stopped working, so there is nothing to end.'); ?></p>
                            <?php } elseif ($keysRefusal !== '') { ?>
                            <p class="mb-0"><?php echo adminStatusHtml('locked', $keysRefusal); ?></p>
                            <?php } elseif (!$keysCanEdit) { ?>
                            <p class="mb-3"><?php echo adminStatusHtml('locked', 'Editing is locked. Confirm your password to end this key.'); ?></p>
                            <a class="btn btn-primary" href="/admin/reauth/?next=<?php echo rawurlencode($keysLink(['key' => $keysChosen['id']])); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing - confirm your password
                            </a>
                            <?php } else { ?>
                            <p>
                                The key stops working at once, and so does an old secret of it. This cannot be undone.
                                The account holder is not emailed, but their account page says that CueRCode ended it, so tell them if they need to know.
                            </p>
                            <form method="POST" action="<?php echo adminEscape($keysLink(['key' => $keysChosen['id']])); ?>" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="keys_action" value="end">
                                <input type="hidden" name="key" value="<?php echo (int) $keysChosen['id']; ?>">
                                <div class="mb-3">
                                    <label class="form-label" for="keys-reason">Reason (required)</label>
                                    <input class="form-control" type="text" id="keys-reason" name="reason" maxlength="500" required
                                           value="<?php echo adminEscape($keysReasonBack); ?>" aria-describedby="keys-reason-help">
                                    <div class="form-text" id="keys-reason-help">One line, up to 500 characters. It is kept in the admin change log. The account holder does not see it.</div>
                                </div>
                                <button type="submit" class="btn btn-danger">
                                    <i class="fa-solid fa-ban me-1" aria-hidden="true"></i> End this key
                                </button>
                                <a class="btn btn-outline-secondary" href="<?php echo adminEscape($keysLink([])); ?>">Cancel</a>
                            </form>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>

                    <?php /* 🔎 Find an account */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-magnifying-glass me-2" aria-hidden="true"></i>Find an account's keys</h2>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="/admin/api-keys/" novalidate>
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="keys_action" value="find">
                                <div class="mb-3">
                                    <label class="form-label" for="keys-email">Their email address (exactly as they signed up)</label>
                                    <input class="form-control" type="email" id="keys-email" name="email" maxlength="255" autocomplete="off" required>
                                </div>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Find
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php /* 📋 The list */ ?>
                    <div class="card shadow-sm mb-4" id="keys">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-list me-2" aria-hidden="true"></i><?php if ($keysPersonId > 0) { ?>Keys of account <?php echo $keysPersonId; ?><?php } else { ?>All accounts' keys<?php } ?></h2>
                        </div>
                        <div class="card-body">
                            <?php if ($keysPersonId > 0) { ?>
                            <p><a href="<?php echo adminEscape($keysLink(['person' => 0])); ?>">Show every account's keys</a></p>
                            <?php } ?>
                            <nav aria-label="Which keys to show" class="mb-3">
                                <ul class="nav nav-pills flex-wrap gap-1">
                                    <?php foreach ($keysViews as $keysViewKey => $keysViewName) { ?>
                                    <li class="nav-item">
                                        <a class="nav-link<?php if ($keysViewKey === $keysView) { ?> active<?php } ?>"<?php if ($keysViewKey === $keysView) { ?> aria-current="page"<?php } ?>
                                           href="<?php echo adminEscape($keysLink(['show' => $keysViewKey])); ?>#keys"><?php echo adminEscape($keysViewName); ?></a>
                                    </li>
                                    <?php } ?>
                                </ul>
                            </nav>

                            <?php if ($keysList === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The list could not be read just now. Please reload the page.'); ?></p>
                            <?php } elseif ($keysList['keys'] === []) { ?>
                                <p class="mb-0 text-body-secondary">No keys to show here.</p>
                            <?php } else { ?>
                            <p class="small text-body-secondary">
                                <?php echo adminEscape(number_format($keysList['total'])); ?> key(s).
                                <?php if ($keysList['pages'] > 1) { ?>Page <?php echo $keysList['page']; ?> of <?php echo $keysList['pages']; ?>.<?php } ?>
                            </p>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($keysList['keys'] as $keysRow) { ?>
                                <?php
                                // 🚦 One line that says what the key is now, and when and why it ends or ended.
                                $keysTone  = 'good';
                                $keysWords = 'Working';
                                $keysWhen  = 'Ends';
                                if ($keysRow['replacedBy'] !== null) {
                                    $keysTone  = 'warning';
                                    $keysWords = 'Old secret, still working';
                                }
                                $keysWhy = adminApiKeyReasonWords($keysRow['endReason'], $keysRow['hasEnded'] || $keysRow['state'] === 'off');
                                if ($keysRow['state'] === 'off') {
                                    $keysTone  = 'bad';
                                    $keysWords = 'Switched off';
                                    $keysWhen  = 'Stopped';
                                } elseif ($keysRow['hasEnded']) {
                                    $keysTone  = 'bad';
                                    $keysWords = 'Ended';
                                    $keysWhen  = 'Ended';
                                } elseif ($keysRow['state'] === 'account') {
                                    $keysTone  = 'bad';
                                    $keysWords = 'Not working: the account is not active (' . (string) $keysRow['accountStatus'] . ')';
                                }
                                $keysTitle = $keysRow['name'];
                                if ($keysTitle === '') {
                                    $keysTitle = 'No name';
                                }
                                ?>
                                <li class="border rounded p-3 mb-3">
                                    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2">
                                        <h3 class="h6 mb-1 cuercode-wrap-anywhere"><?php echo adminEscape($keysTitle); ?> <span class="fw-normal text-body-secondary">(number <?php echo $keysRow['id']; ?>)</span></h3>
                                        <?php if ($keysRow['canEnd']) { ?>
                                        <a href="<?php echo adminEscape($keysLink(['key' => $keysRow['id'], 'page' => $keysList['page']])); ?>#end-key">End<span class="visually-hidden"> API key number <?php echo $keysRow['id']; ?></span></a>
                                        <?php } ?>
                                    </div>
                                    <p class="mb-2"><?php echo adminStatusHtml($keysTone, $keysWords); ?></p>
                                    <dl class="row small mb-0">
                                        <dt class="col-sm-4"><?php echo $keysWhen; ?></dt>
                                        <dd class="col-sm-8"><?php echo adminEscape($keysTime($keysRow['endsAt'], 'Date not recorded')); ?>: <?php echo adminEscape($keysWhy); ?></dd>
                                        <?php if ($keysRow['replacedBy'] !== null) { ?>
                                        <dt class="col-sm-4">Replaced by</dt>
                                        <dd class="col-sm-8">Key number <?php echo $keysRow['replacedBy']; ?></dd>
                                        <?php } ?>
                                        <?php if ($keysRow['lastRefusedAt'] !== null && $keysRow['state'] !== 'ok') { ?>
                                        <dt class="col-sm-4">Tried after it stopped</dt>
                                        <dd class="col-sm-8"><?php echo adminStatusHtml('warning', 'Last on ' . $keysTime($keysRow['lastRefusedAt'], '') . '. A program may still be using it.'); ?></dd>
                                        <?php } ?>
                                        <dt class="col-sm-4">Account</dt>
                                        <dd class="col-sm-8 cuercode-wrap-anywhere">
                                            <?php if ($keysRow['userID'] === null) { ?>
                                                None
                                            <?php } else { ?>
                                                <a href="<?php echo adminEscape($keysLink(['person' => $keysRow['userID'], 'show' => 'all'])); ?>#keys">Account <?php echo $keysRow['userID']; ?></a>
                                                <?php if ($keysRow['email'] !== null) { ?>(<?php echo adminEscape(adminMaskEmail((string) $keysRow['email'])); ?>)<?php } ?>
                                            <?php } ?>
                                        </dd>
                                        <dt class="col-sm-4">Starts with</dt>
                                        <dd class="col-sm-8"><code><?php echo adminEscape($keysRow['prefix']); ?></code></dd>
                                        <dt class="col-sm-4">May do</dt>
                                        <dd class="col-sm-8 cuercode-wrap-anywhere"><?php if ($keysRow['scopes'] === []) { ?>Nothing (no scopes)<?php } else { echo adminEscape(implode(', ', $keysRow['scopes'])); } ?></dd>
                                        <dt class="col-sm-4">Limits</dt>
                                        <dd class="col-sm-8"><?php echo adminEscape(adminLimitsNumberText($keysRow['perMinute'])); ?> a minute, <?php echo adminEscape(adminLimitsNumberText($keysRow['perDay'])); ?> a day</dd>
                                        <dt class="col-sm-4">Calls</dt>
                                        <dd class="col-sm-8">
                                            <?php echo adminEscape(number_format($keysRow['calls'])); ?> in total<?php if ($keysRow['callsLastDay'] !== null) { ?>, <?php echo adminEscape(number_format($keysRow['callsLastDay'])); ?> in the last 24 hours<?php } else { ?>; the last 24 hours are counted with the key that replaced it<?php } ?>

                                        </dd>
                                        <dt class="col-sm-4">Made</dt>
                                        <dd class="col-sm-8"><?php echo adminEscape($keysTime($keysRow['createdAt'], 'Date not recorded')); ?></dd>
                                        <dt class="col-sm-4">Last used</dt>
                                        <dd class="col-sm-8"><?php echo adminEscape($keysTime($keysRow['lastUsedAt'], 'Never')); ?></dd>
                                        <?php if ($keysRow['remindedAt'] !== null) { ?>
                                        <dt class="col-sm-4">Last reminder</dt>
                                        <dd class="col-sm-8 mb-0"><?php echo adminEscape($keysTime($keysRow['remindedAt'], '')); ?></dd>
                                        <?php } ?>
                                    </dl>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php if ($keysList['pages'] > 1) { ?>
                            <nav aria-label="Pages of keys" class="mt-3">
                                <ul class="pagination justify-content-center flex-wrap mb-0">
                                    <?php if ($keysList['page'] > 1) { ?>
                                    <li class="page-item"><a class="page-link" href="<?php echo adminEscape($keysLink(['page' => $keysList['page'] - 1])); ?>#keys">Previous page</a></li>
                                    <?php } ?>
                                    <li class="page-item active"><span class="page-link" aria-current="page">Page <?php echo $keysList['page']; ?> of <?php echo $keysList['pages']; ?></span></li>
                                    <?php if ($keysList['page'] < $keysList['pages']) { ?>
                                    <li class="page-item"><a class="page-link" href="<?php echo adminEscape($keysLink(['page' => $keysList['page'] + 1])); ?>#keys">Next page</a></li>
                                    <?php } ?>
                                </ul>
                            </nav>
                            <?php } ?>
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
