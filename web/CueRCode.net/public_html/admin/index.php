<?php
/**
 * ==============================================================================
 * 🛡️ CueRCode - Admin Overview (Global Admins only)
 * ==============================================================================
 *
 * Path: public_html/admin/index.php
 *
 * The front page of the private admin area (task 7n Phase 1B, plan §7.1). It
 * only SHOWS things - it changes nothing:
 *   - who you are, and whether editing is unlocked (and until when);
 *   - whether database upgrades are waiting;
 *   - email: on or off, whether the Microsoft 365 details are filled in
 *     ("Set" / "Not set" - the values themselves are never shown), and the
 *     state of the email queue, with a warning if emails have been waiting
 *     long enough to suggest the cron job is not running;
 *   - the "Sign in with Microsoft / Google" providers: ready or not;
 *   - the three charging switches, which stay Off (locked) until checkout is
 *     built;
 *   - how many working Global Admins there are;
 *   - the "Visitor address check" (decision 0014): the address this request
 *     came from, which header (if any) was used, the address the site will
 *     use for per-visitor limits, and whether the connection is inside a
 *     Cloudflare range - so the owner can see on the LIVE host whether the
 *     site is behind Cloudflare and reads visitor addresses correctly. The
 *     admin's own address is shown to the admin only.
 *
 * 🚪 requireGlobalAdminPage() is the first application call (a test checks
 *    this for every admin page): not signed in → sign-in page; signed in but
 *    not a Global Admin → the ordinary 404 page.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-24 (task 7n Phase 1B, #31)
 * @see         _functions/fn_admin.php - requireGlobalAdminPage() and the helpers used here
 * @see         _functions/fn_client_ip.php - clientAddressCheck() (decision 0014)
 * @see         .claude/plans/7n-admin-commerce-plan.md §7.1 (/admin/ row)
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/');

// ==============================================================================
// 🔓 Editing state
// ==============================================================================
$adminTimezone      = adminDisplayTimezone();
$adminTimezoneLabel = adminTimezoneLabel($adminTimezone);
$adminSecondsLeft   = adminReauthSecondsLeftForAdmin($adminUser);
$adminUnlockedUntil = '';
if ($adminSecondsLeft > 0) {
    $adminUnlockedUntil = adminFormatClockTime(time() + $adminSecondsLeft, $adminTimezone);
}

// ==============================================================================
// 🗄️ Database upgrades
// ==============================================================================
$adminUpgrade = adminUpgradeOverview();
$adminWaitingCount = count($adminUpgrade['pending']) + count($adminUpgrade['missingTables']);

// ==============================================================================
// 📧 Email
// ==============================================================================
$adminEmailEnabled = false;
if (function_exists('getConfig') && (int) getConfig('email_enabled', 0) === 1) {
    $adminEmailEnabled = true;
}
// 🧪 #210 round 25 M1, P6: a test copy with no testers listed (or one that
//    cannot tell which copy it is) sends no email at all, whatever its
//    switch says. '' on live.
$adminEmailCopyRefusal = '';
if (function_exists('emailCopyRefusal')) {
    $adminEmailCopyRefusal = emailCopyRefusal();
}
// 🧪 #210 P6 (decision 0075): on a test site, how many testers it may email
//    (0 on live, where everyone may be emailed as before).
$adminEmailTesterCount = 0;
if (function_exists('emailTesterList')) {
    $adminEmailTesterCount = count(emailTesterList());
}

$adminEmailSecrets = [
    'graph_tenant_id'     => 'Microsoft 365 tenant ID',
    'graph_client_id'     => 'App (client) ID',
    'graph_client_secret' => 'App secret',
];
$adminEmailSecretState = [];
foreach ($adminEmailSecrets as $adminSecretKey => $adminSecretLabel) {
    $adminEmailSecretState[$adminSecretKey] = adminSettingHasValue($adminSecretKey);
}
$adminSenderSet = adminSettingHasValue('graph_sender_mailbox');

// 🌐 Website address warning (plain English; null = looks fine). Warns only.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';
$adminSiteAddressWarning = null;
if (function_exists('getConfig') && function_exists('emailQueueSiteAddressWarning')) {
    $adminSiteAddressWarning = emailQueueSiteAddressWarning(getConfig('site_url', ''));
}

$adminQueueCounts = null;
if (function_exists('countEmailQueueRowsByStatus')) {
    $adminQueueCounts = countEmailQueueRowsByStatus();
}

$adminOverdueCount = null;
if (function_exists('countOverdueEmailQueueRows')) {
    $adminOverdueCount = countOverdueEmailQueueRows(CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES);
}

// 🗓️ #232: how deleting old codes is going on this copy (null = could not be read).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
$adminCodeKeeping = codeRetentionStatus();

// ⏳ #236: API keys that end soon (null = could not be read).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_api_keys.php';
$adminKeyCounts = null;
$adminKeysReady = apiKeyExpiryReady();
if ($adminKeysReady === true) {
    $adminKeyCounts = adminApiKeysCounts();
}

// ==============================================================================
// 🔐 Sign-in providers (never shows a secret - only "ready" or not)
// ==============================================================================
$adminSsoMasterOn = false;
if (function_exists('getConfig') && (int) getConfig('sso_enabled', 0) === 1) {
    $adminSsoMasterOn = true;
}

$adminSsoProviders = [];
if (function_exists('ssoProviderUiMeta')) {
    foreach (['microsoft', 'google'] as $adminSsoProvider) {
        $adminSsoProviders[] = ssoProviderUiMeta($adminSsoProvider);
    }
}

// ==============================================================================
// 💳 Charging switches - shown, never changed here (plan R8)
// ==============================================================================
$adminChargingSwitches = [
    'billing_price_points_enabled' => 'Prices from the price list',
    'billing_discounts_enabled'    => 'Discount codes',
    'billing_payg_enabled'         => 'Pay-as-you-go credits',
];
$adminChargingState = [];
foreach ($adminChargingSwitches as $adminSwitchKey => $adminSwitchLabel) {
    $adminSwitchOn = false;
    if (function_exists('getConfig') && (int) getConfig($adminSwitchKey, 0) === 1) {
        $adminSwitchOn = true;
    }
    $adminChargingState[$adminSwitchKey] = $adminSwitchOn;
}

// ==============================================================================
// 👥 Global Admins
// ==============================================================================
$adminCount = adminCountGlobalAdmins();

// ==============================================================================
// 🌍 Visitor address check (decision 0014) - read-only
// ==============================================================================
// fn_client_ip.php is loaded on every page by bootstrap.php. Forget the
// remembered setting first, so the check shows what is saved right now.
$adminAddressCheck = null;
if (function_exists('clientAddressCheck')) {
    clientIpTrustedProxySetting(true);
    $adminAddressCheck = clientAddressCheck($_SERVER, clientIpTrustedProxySetting(), clientIpCloudflareData());
    // 🔒 #236: API keys are refused when a visit reaches us over plain HTTP.
    $adminHttpsCheck = requestHttpsCheck($_SERVER);
    $adminAddressCheck['rows'][] = $adminHttpsCheck['row'];
    if ($adminHttpsCheck['warning'] !== null) {
        $adminAddressCheck['warnings'][] = $adminHttpsCheck['warning'];
    }
}

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Admin overview';
$pageDescription = 'Private overview of the CueRCode site settings for Global Admins.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-overview';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive   = 'overview';
$adminMessages = adminFlashTake();

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Admin overview</h1>
                    <p class="text-body-secondary mb-4">
                        A summary of how the site is set up. Nothing on this page changes anything.
                    </p>

                    <?php echo adminRenderMessages($adminMessages); ?>

                    <?php /* 👤 Your access */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-user-shield me-2" aria-hidden="true"></i>Your access</h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Signed in as</dt>
                                <dd class="col-sm-8 text-break">
                                    <?php if ($adminUser['displayName'] !== '') { ?>
                                        <?php echo adminEscape($adminUser['displayName']); ?> (<?php echo adminEscape($adminUser['email']); ?>)
                                    <?php } else { ?>
                                        <?php echo adminEscape($adminUser['email']); ?>
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-4">Role</dt>
                                <dd class="col-sm-8">Global Admin</dd>
                                <dt class="col-sm-4">Editing</dt>
                                <dd class="col-sm-8">
                                    <?php if ($adminSecondsLeft > 0) { ?>
                                        <?php echo adminStatusHtml('good', 'Unlocked until ' . $adminUnlockedUntil . ' (' . $adminTimezoneLabel . ')'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('locked', 'Locked - confirm your password to make changes'); ?>
                                    <?php } ?>
                                </dd>
                            </dl>
                            <?php if ($adminSecondsLeft <= 0) { ?>
                            <a class="btn btn-primary mt-3" href="/admin/reauth/?next=<?php echo rawurlencode('/admin/'); ?>">
                                <i class="fa-solid fa-unlock me-1" aria-hidden="true"></i> Unlock editing
                            </a>
                            <?php } ?>
                        </div>
                    </div>

                    <?php /* 🗄️ Database upgrades */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-database me-2" aria-hidden="true"></i>Database upgrades</h2>
                        </div>
                        <div class="card-body">
                            <?php if (!$adminUpgrade['ok']) { ?>
                                <p class="mb-2"><?php echo adminStatusHtml('warning', 'The upgrade status could not be checked.'); ?></p>
                            <?php } elseif ($adminWaitingCount === 0) { ?>
                                <p class="mb-2"><?php echo adminStatusHtml('good', 'Up to date'); ?></p>
                            <?php } else { ?>
                                <p class="mb-2"><?php echo adminStatusHtml('warning', $adminWaitingCount . ' upgrade(s) waiting. Until they are applied, settings cannot be changed.'); ?></p>
                            <?php } ?>
                            <a href="/admin/upgrades/">See database upgrades</a>
                        </div>
                    </div>

                    <?php /* 📧 Email */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-envelope me-2" aria-hidden="true"></i>Email</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($adminSiteAddressWarning !== null) { ?>
                            <div class="alert alert-warning" role="alert" id="admin-site-address-warning">
                                <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                <?php echo adminEscape($adminSiteAddressWarning); ?>
                                <a href="/admin/settings/#section-website">Open the Website address setting</a>.
                            </div>
                            <?php } ?>
                            <dl class="row mb-0">
                                <dt class="col-sm-5">Sending emails</dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminEmailCopyRefusal !== '') { ?>
                                        <?php echo adminStatusHtml('bad', 'Off: ' . $adminEmailCopyRefusal . '.'); ?>
                                    <?php } elseif ($adminEmailEnabled && $adminEmailTesterCount > 0) { ?>
                                        <?php echo adminStatusHtml('good', 'On, to the ' . $adminEmailTesterCount . ' tester(s) on this test site\'s list only (decision 0075)'); ?>
                                    <?php } elseif ($adminEmailEnabled) { ?>
                                        <?php echo adminStatusHtml('good', 'On'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('bad', 'Off - nobody can verify a new account yet'); ?>
                                    <?php } ?>
                                </dd>
                                <?php foreach ($adminEmailSecrets as $adminSecretKey => $adminSecretLabel) { ?>
                                <dt class="col-sm-5"><?php echo adminEscape($adminSecretLabel); ?></dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminEmailSecretState[$adminSecretKey]) { ?>
                                        <?php echo adminStatusHtml('good', 'Set'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('bad', 'Not set'); ?>
                                    <?php } ?>
                                </dd>
                                <?php } ?>
                                <dt class="col-sm-5">Sending mailbox</dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminSenderSet) { ?>
                                        <?php echo adminStatusHtml('good', 'Set'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('bad', 'Not set'); ?>
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-5">Emails in the queue</dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminQueueCounts === null) { ?>
                                        <?php echo adminStatusHtml('warning', 'Could not be counted'); ?>
                                    <?php } else { ?>
                                        <ul class="list-unstyled mb-0">
                                            <li>Waiting to send: <?php echo (int) ($adminQueueCounts['queued'] + $adminQueueCounts['sending']); ?></li>
                                            <li>Sent: <?php echo (int) $adminQueueCounts['sent']; ?></li>
                                            <li>Failed or given up: <?php echo (int) $adminQueueCounts['failed']; ?></li>
                                            <li>Skipped (link expired before sending): <?php echo (int) $adminQueueCounts['skipped']; ?></li>
                                        </ul>
                                    <?php } ?>
                                </dd>
                            </dl>
                            <?php if ($adminOverdueCount !== null && $adminOverdueCount > 0) { ?>
                            <div class="alert alert-warning mt-3 mb-0" role="status">
                                <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                <?php echo (int) $adminOverdueCount; ?> email(s) have been waiting more than <?php echo (int) CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES; ?> minutes.
                                The email cron job may not be running.
                            </div>
                            <?php } ?>
                            <p class="small text-body-secondary mt-3 mb-0">
                                The email details are entered on the <a href="/admin/settings/#section-email">settings screen</a>.
                            </p>
                        </div>
                    </div>

                    <?php /* 🗓️ Deleting old codes (#232) */ ?>
                    <div class="card shadow-sm mb-4" id="code-keeping">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-calendar-days me-2" aria-hidden="true"></i>Deleting old QR codes</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($adminCodeKeeping === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Could not be read'); ?></p>
                            <?php } elseif ($adminCodeKeeping['ready'] !== true) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Not running: database upgrade 0047 has not been applied'); ?></p>
                            <?php } else { ?>
                                <dl class="row mb-0">
                                    <dt class="col-sm-5">Last run</dt>
                                    <dd class="col-sm-7">
                                        <?php if ($adminCodeKeeping['lastRun'] === null) { ?>
                                            <?php echo adminStatusHtml('warning', 'Never'); ?>
                                        <?php } elseif ($adminCodeKeeping['lastRun']['value'] === CUERCODE_CODE_RETENTION_NOTE_CLOCK) { ?>
                                            <?php echo adminStatusHtml('warning', 'Nothing is being deleted: the database\'s clock and the web server\'s differ by more than an hour'); ?>
                                        <?php } elseif ($adminCodeKeeping['lastRun']['ago'] > CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES * 60) { ?>
                                            <?php echo adminStatusHtml('warning', $adminCodeKeeping['lastRun']['at'] . ' UTC - the scheduled job may not be running'); ?>
                                        <?php } else { ?>
                                            <?php echo adminStatusHtml('good', $adminCodeKeeping['lastRun']['at'] . ' UTC'); ?>
                                        <?php } ?>
                                    </dd>
                                    <dt class="col-sm-5">Last time any were deleted</dt>
                                    <dd class="col-sm-7">
                                        <?php if ($adminCodeKeeping['lastDeleted'] === null) { ?>
                                            None yet
                                        <?php } else { ?>
                                            <?php echo (int) $adminCodeKeeping['lastDeleted']['value']; ?> code(s), <?php echo adminEscape($adminCodeKeeping['lastDeleted']['at']); ?> UTC
                                        <?php } ?>
                                    </dd>
                                    <dt class="col-sm-5">Overdue by more than an hour</dt>
                                    <dd class="col-sm-7">
                                        <?php if ($adminCodeKeeping['overdue'] > 0) { ?>
                                            <?php echo adminStatusHtml('warning', $adminCodeKeeping['overdue'] . ' code(s)'); ?>
                                        <?php } else { ?>
                                            <?php echo adminStatusHtml('good', 'None'); ?>
                                        <?php } ?>
                                    </dd>
                                </dl>
                            <?php } ?>
                            <p class="small text-body-secondary mt-3 mb-0">
                                The keeping times are on the <a href="/admin/settings/#section-code-keeping">settings screen</a>.
                            </p>
                        </div>
                    </div>

                    <?php /* 🔑 API keys (#236) */ ?>
                    <div class="card shadow-sm mb-4" id="api-keys">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-plug me-2" aria-hidden="true"></i>API keys</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($adminKeysReady === false) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Keys do not end by themselves yet: database upgrade 0060 has not been applied'); ?></p>
                            <?php } elseif ($adminKeyCounts === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Could not be counted'); ?></p>
                            <?php } else { ?>
                                <dl class="row mb-0">
                                    <dt class="col-sm-5">Working</dt>
                                    <dd class="col-sm-7"><?php echo adminEscape(number_format($adminKeyCounts['working'])); ?></dd>
                                    <dt class="col-sm-5">End within <?php echo (int) CUERCODE_ADMIN_API_KEYS_SOON_DAYS; ?> days</dt>
                                    <dd class="col-sm-7">
                                        <?php if ($adminKeyCounts['ending'] > 0) { ?>
                                            <?php echo adminStatusHtml('warning', number_format($adminKeyCounts['ending'])); ?>
                                            <a href="/admin/api-keys/?show=ending">See them</a>
                                        <?php } else { ?>
                                            <?php echo adminStatusHtml('good', 'None'); ?>
                                        <?php } ?>
                                    </dd>
                                </dl>
                            <?php } ?>
                            <p class="small text-body-secondary mt-3 mb-0">
                                Who is emailed before a key ends is on the <a href="/admin/settings/#section-api-keys">settings screen</a>.
                            </p>
                        </div>
                    </div>

                    <?php /* 🔐 Sign-in providers */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-right-to-bracket me-2" aria-hidden="true"></i>Sign in with Microsoft or Google</h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <dt class="col-sm-5">Main switch</dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminSsoMasterOn) { ?>
                                        <?php echo adminStatusHtml('good', 'On'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('neutral', 'Off'); ?>
                                    <?php } ?>
                                </dd>
                                <?php foreach ($adminSsoProviders as $adminSsoMeta) { ?>
                                <dt class="col-sm-5"><?php echo adminEscape($adminSsoMeta['displayName']); ?></dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminSsoMeta['usable']) { ?>
                                        <?php echo adminStatusHtml('good', 'Ready - the button shows on the sign-in page'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('neutral', 'Not set up'); ?>
                                    <?php } ?>
                                </dd>
                                <?php } ?>
                            </dl>
                        </div>
                    </div>

                    <?php /* 💳 Charging */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-sterling-sign me-2" aria-hidden="true"></i>Charging</h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <?php foreach ($adminChargingSwitches as $adminSwitchKey => $adminSwitchLabel) { ?>
                                <dt class="col-sm-5"><?php echo adminEscape($adminSwitchLabel); ?></dt>
                                <dd class="col-sm-7">
                                    <?php if ($adminChargingState[$adminSwitchKey]) { ?>
                                        <?php echo adminStatusHtml('warning', 'On - this should be off until checkout is built'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('locked', 'Off (locked)'); ?>
                                    <?php } ?>
                                </dd>
                                <?php } ?>
                            </dl>
                            <p class="small text-body-secondary mt-3 mb-0">
                                Charging switches on when checkout is built, after dynamic QR codes. Nobody can be charged until then.
                            </p>
                        </div>
                    </div>

                    <?php /* 🌍 Visitor address check (decision 0014) */ ?>
                    <div class="card shadow-sm mb-4" id="admin-visitor-address">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-location-dot me-2" aria-hidden="true"></i>Visitor address check</h2>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary">
                                Limits such as sign-in lock-outs and "send me a new link" count each visitor by their
                                internet address. This shows how the site worked out YOUR address for this page.
                                The "address the site will use" should be your own internet address (any
                                "what is my IP" website shows it). If this site is behind Cloudflare, "inside a
                                Cloudflare range" should say Yes.
                            </p>
                            <?php if ($adminAddressCheck === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'The check is not available.'); ?></p>
                            <?php } else { ?>
                                <dl class="row mb-0">
                                    <?php foreach ($adminAddressCheck['rows'] as $adminAddressRow) { ?>
                                    <dt class="col-sm-5"><?php echo adminEscape($adminAddressRow['label']); ?></dt>
                                    <dd class="col-sm-7 text-break"><?php echo adminEscape($adminAddressRow['value']); ?></dd>
                                    <?php } ?>
                                </dl>
                                <?php foreach ($adminAddressCheck['warnings'] as $adminAddressWarning) { ?>
                                <div class="alert alert-warning mt-3 mb-0" role="status">
                                    <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                                    <?php echo adminEscape($adminAddressWarning); ?>
                                </div>
                                <?php } ?>
                            <?php } ?>
                            <p class="small text-body-secondary mt-3 mb-0">
                                Other forwarding servers are trusted only when listed in the "Trusted forwarding servers"
                                box on the <a href="/admin/settings/#section-admin-security">settings screen</a> (addresses or ranges, separated by commas). The command
                                <code>php _includes/cli/visitor_address.php</code> shows the same rules for a pretend request.
                            </p>
                        </div>
                    </div>

                    <?php /* 👥 Global Admins */ ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-users-gear me-2" aria-hidden="true"></i>Global Admins</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($adminCount < 0) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'Could not be counted'); ?></p>
                            <?php } else { ?>
                                <p class="mb-0"><?php echo (int) $adminCount; ?> working Global Admin(s).</p>
                            <?php } ?>
                            <p class="small text-body-secondary mt-2 mb-0">
                                Admins are added or removed on the server command line for now
                                (see "First Global Admin" in the developer notes).
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
