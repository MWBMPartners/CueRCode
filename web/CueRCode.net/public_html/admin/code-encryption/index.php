<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - Admin: are stored codes encrypted? (Global Admins only, #232)
 * ==============================================================================
 *
 * Path: public_html/admin/code-encryption/index.php
 *
 * WHAT IT IS (plain English):
 *   It only SHOWS things - it changes nothing and has no form:
 *     - whether encryption is switched on, and how the job that encrypts older
 *       codes is doing;
 *     - how many codes, styles and picture files can still be read without a
 *       key (0 of each when it is finished);
 *     - for each content key, how much still needs it, so that an old key is
 *       only removed once nothing does;
 *     - which keys each copy of the site says it holds.
 *   Only the NAMES of keys are ever shown, never a key.
 *
 * 🚪 requireGlobalAdminPage() is the first application call.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#232)
 * @see         _functions/fn_content_reseal.php - contentResealStatus()
 * @see         docs/INSTALL.md - "Changing the content key"
 */

// ==============================================================================
// 🚀 Load the application, then the admin functions, then the gate - FIRST
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';

$adminUser = requireGlobalAdminPage('/admin/code-encryption/');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';

// ==============================================================================
// 📥 What the page shows
// ==============================================================================
$sealStatus = contentResealStatus();
$sealReady  = ($sealStatus !== null && $sealStatus['ready'] === true);

// 🗣️ How the last run of the job on this copy ended.
$sealRunWords = [
    'done'    => ['good', 'Finished: nothing readable is left'],
    'gaps'    => ['warning', 'Nothing readable is left, but some codes cannot be opened or have no picture file (see below)'],
    'pictures' => ['warning', 'Every code\'s contents are encrypted, but some codes name a picture file that is not: it could not be used, or is missing. The error log has the record numbers of those that could not be used'],
    'working' => ['neutral', 'Working through what is left'],
    'off'     => ['neutral', 'Waiting: encryption is switched off, so nothing is changed'],
    'switch'  => ['warning', 'Stopped: the encryption switch could not be read'],
    'key'     => ['bad', 'Stopped: a content key is missing, different or not compared yet on this copy (see below). Never overwrite a key without keeping the old one'],
    'copies'  => ['warning', 'Waiting: the copies of the site are not all shown to use the same current key (see below)'],
    'clock'   => ['warning', 'Stopped: the database\'s clock and the web server\'s differ by more than an hour'],
    'folder'  => ['bad', 'Stopped: the folder of stored pictures cannot be reached or written to'],
    'stuck'   => ['warning', 'Some codes cannot be opened, so they were left as they are. Their record numbers are in the error log'],
];
$sealKeyStates = [
    'same'      => ['good', 'Same key'],
    'unchecked' => ['neutral', 'Held, but not shown to be the same key yet: the live copy\'s every-minute job must run first, then that of this copy'],
    'other'     => ['bad', 'A DIFFERENT key under this name. Correct the copy that is wrong, and keep a safe copy of every key'],
    'gone'      => ['neutral', 'No longer held'],
];

// ==============================================================================
// 📄 Page variables
// ==============================================================================
$pageTitle       = 'Code encryption';
$pageDescription = 'Private screen for CueRCode Global Admins: whether stored QR codes are encrypted, and with which keys.';
$pageNoIndex     = true;
$bodyClass       = 'page-admin page-admin-code-encryption';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-admin.js'];

$adminActive = 'encryption';

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'admin_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">Code encryption</h1>
                    <p class="text-body-secondary mb-4">
                        Whether what QR codes contain, and their pictures, are stored encrypted, and with which key.
                        Nothing on this page changes anything. Encryption is switched on under
                        <a href="/admin/settings/#section-generator">Settings, QR code generator</a>, on the live site.
                        A scheduled job then encrypts older codes, a few hundred at a time.
                    </p>

                    <?php echo adminRenderMessages(adminFlashTake()); ?>

                    <?php if (!$sealReady) { ?>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <?php if ($sealStatus === null) { ?>
                                <p class="mb-0"><?php echo adminStatusHtml('warning', 'This could not be read just now. Please reload the page.'); ?></p>
                            <?php } else { ?>
                                <p class="mb-2"><?php echo adminStatusHtml('warning', 'Database upgrade 0047 has not been applied, so codes cannot be encrypted yet.'); ?></p>
                                <a href="/admin/upgrades/">See database upgrades</a>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } else { ?>

                    <?php /* 🚦 The switch and the job */ ?>
                    <div class="card shadow-sm mb-4" id="encryption-job">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-lock me-2" aria-hidden="true"></i>Encryption</h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <dt class="col-sm-5">New codes</dt>
                                <dd class="col-sm-7">
                                    <?php if ($sealStatus['switch'] === true) { ?>
                                        <?php echo adminStatusHtml('good', 'Stored encrypted'); ?>
                                    <?php } elseif ($sealStatus['switch'] === false) { ?>
                                        <?php echo adminStatusHtml('neutral', 'Stored readable (encryption is switched off)'); ?>
                                    <?php } else { ?>
                                        <?php echo adminStatusHtml('warning', 'The switch could not be read, so new codes are not kept'); ?>
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-5">Older codes: last run on this copy</dt>
                                <dd class="col-sm-7">
                                    <?php if ($sealStatus['lastRun'] === null) { ?>
                                        <?php echo adminStatusHtml('warning', 'Never'); ?>
                                    <?php } else { ?>
                                        <?php $sealRunState = contentResealRunState($sealStatus); ?>
                                        <?php if (isset($sealRunWords[$sealRunState])) { ?>
                                            <?php echo adminStatusHtml($sealRunWords[$sealRunState][0], $sealRunWords[$sealRunState][1]); ?><br>
                                        <?php } ?>
                                        <?php echo adminEscape($sealStatus['lastRun']['at']); ?> UTC
                                        <?php if ($sealStatus['lastRun']['ago'] > CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES * 60) { ?>
                                            <br><?php echo adminStatusHtml('warning', 'The scheduled job may not be running'); ?>
                                        <?php } ?>
                                    <?php } ?>
                                </dd>
                            </dl>
                        </div>
                    </div>

                    <?php /* 🔢 What can still be read without a key */ ?>
                    <div class="card shadow-sm mb-4" id="encryption-left">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-list-check me-2" aria-hidden="true"></i>Still to do</h2>
                        </div>
                        <div class="card-body">
                            <dl class="row mb-0">
                                <dt class="col-sm-7">Codes stored readable</dt>
                                <dd class="col-sm-5" id="left-codes"><?php echo (int) $sealStatus['plain']; ?></dd>
                                <dt class="col-sm-7">Dynamic codes whose style is stored readable</dt>
                                <dd class="col-sm-5" id="left-styles"><?php echo (int) $sealStatus['styles']; ?></dd>
                                <dt class="col-sm-7">Link addresses stored readable (links, waiting checks, review flags and harmful addresses)</dt>
                                <dd class="col-sm-5" id="left-addresses"><?php echo (int) $sealStatus['addresses']; ?></dd>
                                <dt class="col-sm-7">Picture files stored readable</dt>
                                <dd class="col-sm-5" id="left-files">
                                    <?php if ($sealStatus['files'] === null) { ?>
                                        <?php echo adminStatusHtml('warning', 'The folder of pictures could not be read'); ?>
                                    <?php } else { ?>
                                        <?php echo (int) $sealStatus['files']['plain']; ?> of <?php echo (int) $sealStatus['files']['total']; ?>
                                        <?php if ($sealStatus['files']['finished'] !== true) { ?>
                                            <br><?php echo adminStatusHtml('warning', 'Not all files could be counted in time'); ?>
                                        <?php } ?>
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-7">Deleted codes that still hold something, to be cleared</dt>
                                <dd class="col-sm-5" id="left-clear"><?php echo (int) $sealStatus['toClear']; ?></dd>
                                <dt class="col-sm-7">Old codes with no known maker and no last day</dt>
                                <dd class="col-sm-5" id="left-undated">
                                    <?php echo (int) $sealStatus['undated']; ?>
                                    <?php if ($sealStatus['undated'] > 0 && $sealStatus['older'] !== []) { ?>
                                        <br><?php echo adminStatusHtml('warning', 'Waiting: not every copy that deletes codes runs this version yet (' . implode(', ', array_map('siteCopyLabel', $sealStatus['older'])) . ')'); ?>
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-7">Damaged codes (left as they are)</dt>
                                <dd class="col-sm-5" id="left-damaged">
                                    <?php if ($sealStatus['damaged'] > 0) { ?>
                                        <?php echo adminStatusHtml('warning', (string) $sealStatus['damaged']); ?>
                                    <?php } else { ?>
                                        0
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-7">Encrypted codes that did not open when last checked</dt>
                                <dd class="col-sm-5" id="left-unopened">
                                    <?php if ($sealStatus['unopened'] > 0) { ?>
                                        <?php echo adminStatusHtml('warning', (string) $sealStatus['unopened']); ?>
                                    <?php } else { ?>
                                        0
                                    <?php } ?>
                                </dd>
                                <dt class="col-sm-7">Codes with no picture file</dt>
                                <dd class="col-sm-5" id="left-missing">
                                    <?php if ($sealStatus['missing'] === null) { ?>
                                        <?php echo adminStatusHtml('warning', 'The folder of pictures could not be read'); ?>
                                    <?php } else { ?>
                                        <?php if ($sealStatus['missing']['total'] > 0) { ?>
                                            <?php echo adminStatusHtml('warning', (string) $sealStatus['missing']['total']); ?>
                                        <?php } else { ?>
                                            0
                                        <?php } ?>
                                        <?php if ($sealStatus['missing']['finished'] !== true) { ?>
                                            <br><?php echo adminStatusHtml('warning', 'Not all codes could be checked in time'); ?>
                                        <?php } ?>
                                    <?php } ?>
                                </dd>
                            </dl>
                            <p class="small text-body-secondary mt-3 mb-0">
                                These count every copy's codes. A picture file that no code uses any more is removed by the live
                                site's daily tidy-up, not at once, so the number of files can reach 0 a day or more after the others.
                                The scheduled job opens a few encrypted codes and their pictures at a time to check them (this copy's
                                last check is shown); the numbers of those that did not open are in the error log. A code with no
                                picture file keeps its contents: redrawing it through the API gives it a picture again.
                                Old codes with no last day are given one when they are dealt with: at least
                                <?php echo (int) CUERCODE_CODE_OLD_GRACE_DAYS; ?> days later.
                            </p>
                        </div>
                    </div>

                    <?php /* 🗝️ The keys */ ?>
                    <div class="card shadow-sm mb-4" id="encryption-keys">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-key me-2" aria-hidden="true"></i>Content keys</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($sealStatus['current'] === null) { ?>
                                <p><?php echo adminStatusHtml('bad', 'This copy has no usable content key. Add CUERCODE_CONTENT_KEYS to auth_creds.php (see the install notes).'); ?></p>
                            <?php } ?>
                            <?php if ($sealStatus['keys'] !== []) { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($sealStatus['keys'] as $sealKeyName => $sealKeyUse) { ?>
                                <?php
                                $sealKeyWords = contentResealKeyWords($sealStatus, (string) $sealKeyName);
                                $sealKeyKinds = ['current' => 'good', 'needed' => 'locked', 'unused' => 'neutral', 'unsure' => 'warning'];
                                ?>
                                <li class="border rounded p-3 mb-3">
                                    <h3 class="h6 text-break mb-2">Key <code><?php echo adminEscape((string) $sealKeyName); ?></code></h3>
                                    <p class="mb-2"><?php echo adminStatusHtml($sealKeyKinds[$sealKeyWords['state']], $sealKeyWords['words']); ?></p>
                                    <p class="small mb-0">
                                        Used by <?php echo (int) $sealKeyUse['codes']; ?> code(s),
                                        <?php echo (int) $sealKeyUse['styles']; ?> saved style(s),
                                        <?php echo (int) $sealKeyUse['addresses']; ?> link address(es) and
                                        <?php echo (int) $sealKeyUse['files']; ?> picture file(s).
                                    </p>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php } ?>
                            <p class="small text-body-secondary mb-0">
                                Keep a removed key somewhere safe for as long as you keep any backup made while it was in use:
                                without it, codes in that backup cannot be read. The steps for changing the key are in the install
                                notes, "Changing the content key".
                            </p>
                        </div>
                    </div>

                    <?php /* 🏷️ What each copy holds */ ?>
                    <div class="card shadow-sm mb-4" id="encryption-copies">
                        <div class="card-header bg-transparent">
                            <h2 class="h5 mb-0"><i class="fa-solid fa-server me-2" aria-hidden="true"></i>Copies of the site</h2>
                        </div>
                        <div class="card-body">
                            <?php if ($sealStatus['copies'] === []) { ?>
                                <p class="text-body-secondary">No copy has said which keys it holds yet. Each one does when its every-minute job runs.</p>
                            <?php } else { ?>
                            <ul class="list-unstyled mb-0">
                                <?php foreach ($sealStatus['copies'] as $sealCopy) { ?>
                                <li class="border rounded p-3 mb-3">
                                    <h3 class="h6 mb-2"><?php echo adminEscape(ucfirst(siteCopyLabel($sealCopy['copy']))); ?></h3>
                                    <dl class="row small mb-0">
                                        <dt class="col-sm-4">Last heard from</dt>
                                        <dd class="col-sm-8">
                                            <?php echo adminEscape($sealCopy['at']); ?> UTC
                                            <?php if ($sealCopy['ago'] > CUERCODE_CONTENT_COPY_HEARD) { ?>
                                                <br><?php echo adminStatusHtml('warning', 'Over a day ago, so this may be out of date: check that copy by hand'); ?>
                                            <?php } ?>
                                        </dd>
                                        <dt class="col-sm-4">Writes with</dt>
                                        <dd class="col-sm-8 text-break"><code><?php echo adminEscape($sealCopy['current']); ?></code></dd>
                                        <?php foreach ($sealCopy['held'] as $sealHeldName => $sealHeldState) { ?>
                                        <dt class="col-sm-4 text-break">Key <code><?php echo adminEscape((string) $sealHeldName); ?></code></dt>
                                        <dd class="col-sm-8">
                                            <?php if (isset($sealKeyStates[$sealHeldState])) { ?>
                                                <?php echo adminStatusHtml($sealKeyStates[$sealHeldState][0], $sealKeyStates[$sealHeldState][1]); ?>
                                            <?php } ?>
                                        </dd>
                                        <?php } ?>
                                    </dl>
                                </li>
                                <?php } ?>
                            </ul>
                            <?php } ?>
                            <p class="small text-body-secondary mb-0">
                                A copy that is not listed has not reported: its every-minute job has not run with this version. Check it
                                by hand before you turn encryption on or change a key.
                            </p>
                        </div>
                    </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
