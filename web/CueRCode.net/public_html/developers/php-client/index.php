<?php
/**
 * ==============================================================================
 * 📦 CueRCode - Developer Portal: PHP client
 * ==============================================================================
 *
 * Path: public_html/developers/php-client/index.php
 *
 * Hands out the one master copy of the PHP client and its sample app, with the
 * version and the fingerprint (SHA-256), so that copies in other projects can
 * be compared with it. ?file=client and ?file=sample give the files as
 * downloads; they are kept outside the web folder, where the web server cannot
 * run them.
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         _includes/downloads/php-client/ - the master copies
 * @see         .claude/plans/app-integration-plan.md - stage 3
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// ==============================================================================
// 📥 The files
// ==============================================================================
$phpClientFolder = CUERCODE_INCLUDES_DIR . 'downloads' . DIRECTORY_SEPARATOR . 'php-client' . DIRECTORY_SEPARATOR;
$phpClientFiles  = ['client' => 'CueRCodeClient.php', 'sample' => 'sample-app.php'];

// 🔒 Only a name from this list, never a file name from the address.
$phpClientWanted = '';
if (isset($_GET['file']) && is_string($_GET['file'])) {
    $phpClientWanted = $_GET['file'];
}
if (isset($phpClientFiles[$phpClientWanted])) {
    $phpClientText = file_get_contents($phpClientFolder . $phpClientFiles[$phpClientWanted]);
    if ($phpClientText !== false) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $phpClientFiles[$phpClientWanted] . '"');
        header('Content-Length: ' . strlen($phpClientText));
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        echo $phpClientText;
        exit;
    }
}

// 🔢 The version is read from the file itself, so the two cannot differ.
require_once $phpClientFolder . $phpClientFiles['client'];
$phpClientVersion      = CueRCodeClient::VERSION;
$phpClientFingerprints = [];
foreach ($phpClientFiles as $phpClientKey => $phpClientName) {
    $phpClientFingerprints[$phpClientKey] = (string) hash_file('sha256', $phpClientFolder . $phpClientName);
}

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$siteName = getConfig('site_name', 'CueRCode');
$siteURL  = getConfig('site_url', 'https://cuercode.net');

$pageTitle       = 'PHP Client';
$pageDescription = 'Download the ' . $siteName . ' PHP client: one file that makes, finds, downloads, changes and deletes '
    . 'QR codes, tries again safely and never shows your key.';
$bodyClass       = 'page-developers page-developers-php-client';
$pageCSS         = [];
$pageJS          = [];

$developersActive = 'php-client';

$siteURLEscaped = htmlspecialchars($siteURL, ENT_QUOTES, 'UTF-8');

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'developers_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">
                        PHP Client
                    </h1>
                    <p class="text-body-secondary mb-4">
                        One PHP file for your server that makes, finds, downloads, changes and deletes codes.
                        There is nothing else to install. New here? Start with the
                        <a href="/developers/integration/">Integration Guide</a>.
                    </p>

                    <div class="legal-content">

                        <h2 id="download" class="h5 mt-4 mb-3">1. Download</h2>
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <a href="/developers/php-client/?file=client" class="btn btn-primary" download="CueRCodeClient.php">
                                <i class="fa-solid fa-download me-1" aria-hidden="true"></i>
                                CueRCodeClient.php
                            </a>
                            <a href="/developers/php-client/?file=sample" class="btn btn-outline-secondary" download="sample-app.php">
                                <i class="fa-solid fa-download me-1" aria-hidden="true"></i>
                                sample-app.php
                            </a>
                        </div>
                        <dl>
                            <dt>Version</dt>
                            <dd id="php-client-version"><?php echo htmlspecialchars($phpClientVersion, ENT_QUOTES, 'UTF-8'); ?></dd>
                            <dt>Needs</dt>
                            <dd>PHP 8.4, 8.5 or 8.6 with the <code>curl</code> extension</dd>
                            <dt>Fingerprint (SHA-256) of CueRCodeClient.php</dt>
                            <dd><code class="text-break" id="php-client-fingerprint"><?php echo htmlspecialchars($phpClientFingerprints['client'], ENT_QUOTES, 'UTF-8'); ?></code></dd>
                            <dt>Fingerprint (SHA-256) of sample-app.php</dt>
                            <dd><code class="text-break" id="php-sample-fingerprint"><?php echo htmlspecialchars($phpClientFingerprints['sample'], ENT_QUOTES, 'UTF-8'); ?></code></dd>
                        </dl>
                        <p>
                            To check your copy, run <code>sha256sum CueRCodeClient.php</code> and compare. If the
                            two differ, the file was changed, or there is a newer version. Please do not change
                            the file itself: put your own code around it, so you can always replace it with the
                            newest one.
                        </p>

                        <h2 id="use" class="h5 mt-4 mb-3">2. Use it</h2>
                        <pre class="bg-body-tertiary p-3 rounded"><code>&lt;?php
require __DIR__ . '/CueRCodeClient.php';

// The key comes from a setting on your server, never from your code.
$cuercode = new CueRCodeClient(getenv('CUERCODE_API_KEY'));

try {
    $picture = $cuercode-&gt;make(
        'url',
        ['url' =&gt; 'https://example.com/event'],
        ['format' =&gt; 'svg'],
        ['external_ref' =&gt; 'event:42']
    );
    file_put_contents('event-42.svg', $picture['bytes']);
} catch (CueRCodeClientError $error) {
    // Your page must still work without the picture.
    error_log($error-&gt;getMessage());
}</code></pre>
                        <p>
                            Every picture comes back as <code>bytes</code> and <code>type</code> (for example
                            <code>image/svg+xml</code>), whatever its format.
                        </p>
                        <dl>
                            <dt><code>make($type, $input, $customization, $options)</code></dt>
                            <dd>Makes a QR code and keeps it. The options are <code>external_ref</code>,
                                <code>keep_days</code> and <code>idempotency_key</code>.</dd>
                            <dt><code>makeWithoutKeeping($type, $input, $customization)</code></dt>
                            <dd>Makes a QR code of which we keep nothing. You cannot find or download it later.</dd>
                            <dt><code>makeBarcode($symbology, $data, $look, $options)</code></dt>
                            <dd>Makes a barcode that is not a QR code, and keeps it.</dd>
                            <dt><code>findByReference($reference)</code></dt>
                            <dd>Your codes with that <code>external_ref</code>, the newest first.</dd>
                            <dt><code>download($uuid)</code></dt>
                            <dd>The picture of a kept code.</dd>
                            <dt><code>change($uuid, $changes)</code></dt>
                            <dd>Changes the reference; for a saved code also its label, look and whether it is public.</dd>
                            <dt><code>delete($uuid)</code></dt>
                            <dd>Deletes a code and its picture.</dd>
                            <dt><code>whoAmI()</code></dt>
                            <dd>Tests your key without making a code. For a &ldquo;Test connection&rdquo; button, not for a timer.</dd>
                        </dl>
                        <p>
                            It cannot make dynamic codes, whose destination can be changed after printing.
                        </p>

                        <h2 id="safety" class="h5 mt-4 mb-3">3. What it does for you</h2>
                        <ul>
                            <li><strong>No second code, within one call.</strong> If an answer is lost, it sends the
                                same request again itself, with the same label, and gets the same code back. If the
                                whole call still fails (your time limit runs out, or your program is cut off first),
                                catch <code>CueRCodeClientError</code> and read its <code>idempotencyKey</code>: give
                                that same value back as your own <code>idempotency_key</code> option when you try
                                again, and it is still only ever one code.</li>
                            <li><strong>It waits its turn.</strong> When we are busy or you have made many calls
                                (<code>429</code>, <code>503</code>), it waits as long as we ask and tries again, but
                                never longer in all than the time you set (20 seconds, unless you choose another).
                                A request that is wrong is not tried again.</li>
                            <li><strong>Safe connections only.</strong> It uses https, always checks the certificate,
                                never follows a redirect and stops reading an answer that is too large.</li>
                            <li><strong>Your key stays hidden.</strong> It is in no error message, and dumping the
                                object does not show it.</li>
                        </ul>
                        <p>
                            Everything that goes wrong arrives as a <code>CueRCodeClientError</code>, with
                            <code>errorCode</code>, <code>httpStatus</code>, <code>retryAfter</code> and
                            <code>mayWorkLater()</code>. The codes are on
                            <a href="/developers/errors/">Errors &amp; Rate Limits</a>.
                        </p>

                        <h2 id="sample" class="h5 mt-4 mb-3">4. Try the sample app</h2>
                        <p>
                            Put both files in one folder outside your web folder. Then, with your own key:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>export CUERCODE_API_KEY=cuercode_your_api_key_here
php sample-app.php test
php sample-app.php picture page:7 https://example.com/page-7
php sample-app.php find page:7
php sample-app.php delete page:7</code></pre>
                        <p>
                            <code>picture</code> stores the drawing in a folder of its own and uses that copy from
                            then on, so your pages do not have to wait for us. Copy that idea into your own app.
                        </p>

                        <h2 id="versions" class="h5 mt-4 mb-3">5. Versions</h2>
                        <ul class="mb-0">
                            <li><strong>1.1.0</strong> (December 2026): a failed <code>make()</code> or
                                <code>makeBarcode()</code> now carries the label it tried as
                                <code>CueRCodeClientError::$idempotencyKey</code>, so you can try again later with the
                                same one; an <code>idempotency_key</code> with a space at the start or end is now
                                refused rather than sent as is; a <code>delete()</code> that gets a <code>404</code>
                                is only read as &ldquo;it had already worked&rdquo; straight after a try that gave no
                                clear answer (no answer at all, or <code>502</code>/<code>504</code>), never after one
                                that did; your key is kept out of <code>var_export()</code> and <code>(array)</code>
                                too, not only <code>var_dump()</code> and <code>print_r()</code>.</li>
                            <li><strong>1.0.0</strong> (December 2026): the first version.</li>
                        </ul>

                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
// ==============================================================================
// 📄 Load Footer Template
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
