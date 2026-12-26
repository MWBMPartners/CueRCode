<?php
/**
 * ==============================================================================
 * 🛡️ CueRCode - Admin Area Section Navigation
 * ==============================================================================
 *
 * Path: _includes/admin_nav.php
 *
 * The left-hand menu shared by every page under public_html/admin/ (task 7n,
 * plan §7.1), in the same style as _includes/developers_nav.php. Only pages
 * that exist are listed - later phases add their own links here (Settings
 * in 1C, Plans in 2, and so on), so the menu never offers a dead end.
 *
 * Usage: set $adminActive to the current page's key BEFORE including this
 * file (after requireGlobalAdminPage() has let the visitor in):
 *   $adminActive = 'upgrades';
 *   require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php';
 *
 * Recognised $adminActive values: 'overview', 'settings', 'plans' (every page
 * under /admin/plans/, task 7n Phase 2), 'pricing-preview', 'limits',
 * 'api-keys' (#236), 'abuse' (#169), 'held' (#209), 'trust' (#185), 'encryption' (#232), 'upgrades', 'reauth'. Anything else leaves every link inactive.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-24 (task 7n Phase 1B, #31)
 * @see         _includes/developers_nav.php - the pattern this follows
 * @see         public_html/admin/index.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilename = '';
}
if (basename($scriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// ==============================================================================
// ⚙️ Active page
// ==============================================================================
if (isset($adminActive) && is_string($adminActive)) {
    $adminNavActive = $adminActive;
} else {
    $adminNavActive = '';
}

// ==============================================================================
// 📋 Link table: key => [label, href, icon] (labels are plain text, escaped below)
// ==============================================================================
$adminNavLinks = [
    'overview' => ['Overview',          '/admin/',          'fa-solid fa-gauge'],
    'settings' => ['Settings',          '/admin/settings/', 'fa-solid fa-gear'],
    'plans'    => ['Plans and prices',  '/admin/plans/',    'fa-solid fa-tags'],
    'pricing-preview' => ['Pricing page preview', '/admin/pricing-preview/', 'fa-solid fa-eye'],
    'limits'   => ['People\'s own limits', '/admin/limits/',  'fa-solid fa-user-gear'],
    // 🔑 #236: every API key, when it ends, and ending one.
    'api-keys' => ['API keys',          '/admin/api-keys/', 'fa-solid fa-plug'],
    'abuse'    => ['Abuse reports',     '/admin/abuse/',    'fa-solid fa-flag'],
    'held'     => ['Held dynamic codes', '/admin/held-codes/', 'fa-solid fa-circle-question'],
    'trust'    => ['Trusted members',   '/admin/trust/',    'fa-solid fa-handshake'],
    // 🧪 #210 P8: who may open the test sites, and which accounts are test accounts.
    'testers'  => ['Testers and test accounts', '/admin/testers/', 'fa-solid fa-flask'],
    // 🔐 #232: are stored codes encrypted, and does every copy hold the same keys?
    'encryption' => ['Code encryption', '/admin/code-encryption/', 'fa-solid fa-lock'],
    // 🔐 #218: who has the second sign-in step, and helping a member who lost it.
    'second-step' => ['Second sign-in step', '/admin/second-step/', 'fa-solid fa-user-shield'],
    'upgrades' => ['Database upgrades', '/admin/upgrades/', 'fa-solid fa-database'],
    'reauth'   => ['Confirm password',  '/admin/reauth/',   'fa-solid fa-key'],
];

// 🔁 #209 L12: "Confirm password" brings the admin back to the page they
//    were on (only an /admin/ path, adminSafeNextPath()), never to /admin/.
$adminNavHere = '';
if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
    $adminNavHere = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
}
if ($adminNavHere !== '' && $adminNavActive !== 'reauth' && function_exists('adminSafeNextPath')) {
    $adminNavHere = adminSafeNextPath($adminNavHere, '/admin/');
    if ($adminNavHere !== '/admin/') {
        $adminNavLinks['reauth'][1] = '/admin/reauth/?next=' . rawurlencode($adminNavHere);
    }
}

// 🏷️ #210 P1: a red notice on every admin page when this copy of the site
//    may not save (it cannot tell which copy it is, or it is a test copy
//    sharing the live database), so nobody fills in a form for nothing.
$adminNavCopyNotice = '';
if (function_exists('siteCopySaveRefusal')) {
    $adminNavCopyNotice = siteCopySaveRefusal();
}
// ❓ Decision 0085: the page header already shows a Global Admin the red
//    "cannot tell which copy it is" banner (_includes/header.php), which
//    says saving is off too, so it is not repeated here.
if (isset($headerCopyUnknownNotice) && $headerCopyUnknownNotice !== '') {
    $adminNavCopyNotice = '';
}
// 🧪 #210 P3: a test copy that cannot read its own settings shows live's
//    (never live's keys or switches) and saves nothing: a red banner
//    (Go2My.Link D-071). Otherwise a test copy's notice is only a warning:
//    its settings are its own, only plans, prices and limits are refused.
$adminNavCopyBanner = '';
if (function_exists('siteCopyValuesBanner')) {
    $adminNavCopyBanner = siteCopyValuesBanner();
}
$adminNavCopyClass = 'alert alert-danger';
if (function_exists('siteCopyCurrent') && siteCopyIsTest(siteCopyCurrent())) {
    $adminNavCopyClass = 'alert alert-warning';
}
?>
<?php if ($adminNavCopyBanner !== '') { ?>
<div class="alert alert-danger" role="alert" id="admin-copy-values-banner">
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
    <?php echo htmlspecialchars($adminNavCopyBanner, ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php } ?>
<?php if ($adminNavCopyNotice !== '') { ?>
<div class="<?php echo htmlspecialchars($adminNavCopyClass, ENT_QUOTES, 'UTF-8'); ?>" role="alert">
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
    <?php echo htmlspecialchars($adminNavCopyNotice, ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php } ?>
<nav aria-label="Admin sections" class="mb-4 mb-lg-0">
    <div class="list-group">
        <?php foreach ($adminNavLinks as $adminNavKey => $adminNavLink) {
            $adminNavIsActive = ($adminNavKey === $adminNavActive);
            $adminNavClasses  = 'list-group-item list-group-item-action d-flex align-items-center gap-2';
            if ($adminNavIsActive) {
                $adminNavClasses .= ' active';
            }
        ?>
        <a href="<?php echo htmlspecialchars($adminNavLink[1], ENT_QUOTES, 'UTF-8'); ?>"
           class="<?php echo htmlspecialchars($adminNavClasses, ENT_QUOTES, 'UTF-8'); ?>"
           <?php if ($adminNavIsActive) { ?>aria-current="page"<?php } ?>>
            <i class="<?php echo htmlspecialchars($adminNavLink[2], ENT_QUOTES, 'UTF-8'); ?>" aria-hidden="true"></i>
            <?php echo htmlspecialchars($adminNavLink[0], ENT_QUOTES, 'UTF-8'); ?>
        </a>
        <?php } ?>
    </div>
</nav>
