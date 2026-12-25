<?php
/**
 * ==============================================================================
 * 🧭 CueRCode - Developer Portal: Integration Guide
 * ==============================================================================
 *
 * Path: public_html/developers/integration/index.php
 *
 * How to connect an app to CueRCode, from an account to living with it: the
 * account and key, a test site, making and finding codes, how long they are
 * kept, what never to send, replacing a key, and what to do when we cannot be
 * reached. Somebody who has not seen our code must be able to make, find and
 * download a code with this page alone.
 *
 * ⚠️ tests/integration/php_client_real_mysql.php runs the first two code blocks
 *    of section 3 as they stand here, against the real API.
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         .claude/plans/app-integration-plan.md - stage 4
 * @see         public_html/developers/php-client/index.php - the PHP client
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// 🔗 Dynamic codes are described as available only while they are switched on.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
$developersDynamicOn = dynamicQrMasterSwitchOn();
// 🔗 #27: whether codes for an ordinary web address hold a short link now.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$developersWebLinks = webLinksSwitchOn();

// 🔑 When a key ends and how long an old secret works, as set now (#236).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_keys.php';
$guideKeysCanEnd  = (apiKeyExpiryReady() === true);
$guideOverlapDays = apiKeyOverlapDays();
$guideOverlap     = $guideOverlapDays . ' more days';
if ($guideOverlapDays === 1) {
    $guideOverlap = '1 more day';
}
$guideMonths = apiKeyUnusedMonths();
$guideUnused = $guideMonths . ' months';
if ($guideMonths === 1) {
    $guideUnused = '1 month';
}

// 🕰️ How long a code nobody saves is kept, as set now ('' when it cannot be read).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
$guideKeep     = '';
$guideSettings = codeKeepSettings();
if ($guideSettings !== null && $guideSettings[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS]['value'] !== null) {
    $guideKeep = codeKeepForWords((int) $guideSettings[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS]['value']);
}

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
$siteName  = getConfig('site_name', 'CueRCode');
$siteURL   = getConfig('site_url', 'https://cuercode.net');
$siteEmail = getConfig('site_email', 'hello@cuercode.net');

$pageTitle       = 'Integration Guide';
$pageDescription = 'Connect your app to ' . $siteName . ': set up an account and key, make and find QR codes, keep '
    . 'your pages working when we cannot be reached, and what never to send.';
$bodyClass       = 'page-developers page-developers-integration';
$pageCSS         = [];
$pageJS          = [];

$developersActive = 'integration';

$siteNameEscaped  = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
$siteURLEscaped   = htmlspecialchars($siteURL, ENT_QUOTES, 'UTF-8');
$siteEmailEscaped = htmlspecialchars($siteEmail, ENT_QUOTES, 'UTF-8');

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
                        Integration Guide
                    </h1>
                    <p class="text-body-secondary mb-4">
                        From nothing to an app that makes, finds and shows its own QR codes, and keeps working
                        when we cannot be reached.
                    </p>

                    <div class="legal-content">

                        <nav aria-label="Guide contents" class="mb-4">
                            <h2 class="h5 mt-4 mb-3">Contents</h2>
                            <ul>
                                <li><a href="#account">1. An account and a key</a></li>
                                <li><a href="#test-site">2. Try it safely</a></li>
                                <li><a href="#first-code">3. Make, find and download your first code</a></li>
                                <li><a href="#references">4. Your own references</a></li>
                                <li><a href="#keeping-time">5. How long codes are kept</a></li>
                                <li><a href="#never-send">6. What never to send</a></li>
                                <li><a href="#replace-key">7. Replace a key</a></li>
                                <li><a href="#when-down">8. When we cannot be reached</a></li>
                                <li><a href="#checklist">9. Before you go live</a></li>
                            </ul>
                        </nav>

                        <?php /* ============================================================
                             1. Account and key
                             ============================================================ */ ?>
                        <h2 id="account" class="h5 mt-4 mb-3">1. An account and a key</h2>
                        <ol>
                            <li><strong>Make an account for the app itself</strong>, not a person's own account, so it
                                does not stop when somebody leaves. <a href="/register/">Register</a> with an email
                                address that somebody reads: we write to it about the key. Give each app, and each
                                separate installation of an app, an account of its own. A key that leaks then
                                affects one of them only.</li>
                            <li>Sign in and open <a href="/account/#api-keys-section">API keys</a> on the account page.</li>
                            <li>Give the key a name, such as &ldquo;Website&rdquo;, and tick only what the app does. For
                                this guide, tick these four:
                                <ul>
                                    <?php foreach (['generate', 'download', 'qrcodes:read', 'qrcodes:write'] as $guideScope) { ?>
                                    <li><?php echo htmlspecialchars(apiKeyScopeLabel($guideScope), ENT_QUOTES, 'UTF-8'); ?> (<code><?php echo htmlspecialchars($guideScope, ENT_QUOTES, 'UTF-8'); ?></code>)</li>
                                    <?php } ?>
                                </ul>
                                They cannot be changed later; you would make a new key.</li>
                            <li>Copy the key straight away. It is shown once.</li>
                            <li><strong>Keep it on your server</strong>, in a setting outside your code and outside your
                                web folder. Never put it in a web page, in a mobile app, in an address or in your
                                version control.</li>
                        </ol>
                        <p>
                            The number of calls and of keys you may have depends on your plan
                            (<a href="/pricing/">Pricing</a>). If your app needs more, write to
                            <a href="mailto:<?php echo $siteEmailEscaped; ?>"><?php echo $siteEmailEscaped; ?></a>.
                        </p>

                        <?php /* ============================================================
                             2. Try it safely
                             ============================================================ */ ?>
                        <h2 id="test-site" class="h5 mt-4 mb-3">2. Try it safely</h2>
                        <p>
                            You can start on the live site: codes you make do not count as saved codes, and you can
                            delete them again.
                        </p>
                        <p>
                            If we have given you the address of a test site, use that first. Make the address a
                            setting of your app, next to the key. Three things to know:
                        </p>
                        <ul>
                            <li>We have to add your app's account to the test site's list of testers. Until then every
                                call answers <code>403 TEST_SITE_TESTERS_ONLY</code>.</li>
                            <li>Accounts and keys are the same ones as on the live site. Rate limits (calls a
                                minute, calls a day) are the same, or lower: a test site always uses whichever of
                                live's own limit and its own is the stricter.</li>
                            <li>A search by reference finds only codes made on the site you ask, so your tests never
                                find a real code.</li>
                        </ul>

                        <?php /* ============================================================
                             3. First code
                             ============================================================ */ ?>
                        <h2 id="first-code" class="h5 mt-4 mb-3">3. Make, find and download your first code</h2>
                        <h3 class="h6 mt-3">With PHP</h3>
                        <p>
                            Download <a href="/developers/php-client/">CueRCodeClient.php</a> into a folder outside your
                            web folder, and save this next to it as <code>first-code.php</code>:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code id="guide-first-code">&lt;?php
require __DIR__ . '/CueRCodeClient.php';

$cuercode = new CueRCodeClient(getenv('CUERCODE_API_KEY'), '<?php echo $siteURLEscaped; ?>');

// 1. Does the key work? This makes no code.
$me = $cuercode-&gt;whoAmI();
echo 'Connected to the ' . $me['site_copy'] . ' site.' . PHP_EOL;

// 2. Make a code for a page, with your own reference.
$cuercode-&gt;make(
    'url',
    ['url' =&gt; 'https://example.com/event'],
    ['format' =&gt; 'svg'],
    ['external_ref' =&gt; 'event:42']
);

// 3. Find it by that reference, and download the picture.
$codes   = $cuercode-&gt;findByReference('event:42');
$picture = $cuercode-&gt;download($codes[0]['uuid']);
file_put_contents('event-42.svg', $picture['bytes']);
echo 'Stored event-42.svg, ' . $picture['type'] . '.' . PHP_EOL;</code></pre>
                        <p>Then run it with your own key:</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code id="guide-first-run">export CUERCODE_API_KEY=cuercode_your_api_key_here
php first-code.php</code></pre>
                        <p>
                            Open <code>event-42.svg</code> and scan it with your phone.
                        </p>
                        <h3 class="h6 mt-3">With anything else</h3>
                        <p>
                            The same three steps are ordinary web requests:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl <?php echo $siteURLEscaped; ?>/api/v1/me \
  -H "X-API-Key: $CUERCODE_API_KEY"

curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "X-API-Key: $CUERCODE_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: event-42-first" \
  -d '{"type": "url", "input": {"url": "https://example.com/event"},
       "customization": {"format": "svg"}, "external_ref": "event:42"}'

curl "<?php echo $siteURLEscaped; ?>/api/v1/qrcodes?external_ref=event:42&amp;saved=all" \
  -H "X-API-Key: $CUERCODE_API_KEY"

curl -o event-42.svg <?php echo $siteURLEscaped; ?>/api/v1/download/PUT-THE-UUID-HERE \
  -H "X-API-Key: $CUERCODE_API_KEY"</code></pre>
                        <p>
                            Watch out for one difference: in the answer of <code>/generate</code>, an SVG picture is
                            the drawing itself, as text, and every other format is encoded
                            (<code>data:image/png;base64,...</code>). The PHP client gives you the bytes in both
                            cases. All fields are in the <a href="/developers/reference/">Endpoint Reference</a>, and
                            samples for other languages on <a href="/developers/samples/">Code Samples</a>.
                        </p>
                        <p>
                            Put the first step behind a &ldquo;Test connection&rdquo; button in your app's settings.
                            <strong>Never call <code>/me</code> on a timer.</strong> It counts as a use of the key, so a
                            key you no longer need would never end.
                        </p>

                        <?php /* ============================================================
                             4. References
                             ============================================================ */ ?>
                        <h2 id="references" class="h5 mt-4 mb-3">4. Your own references</h2>
                        <p>
                            <code>external_ref</code> is your app's own short name for a code, such as
                            <code>event:42</code>. With it you do not have to store our ids.
                        </p>
                        <ul>
                            <li>1 to 100 letters, digits and <code>. _ : / -</code>, with no spaces. Capitals matter.</li>
                            <li><strong>Never a name, an email address or anything secret.</strong> Use the number of a
                                record.</li>
                            <li>Several codes may have the same one, for example a PNG and an SVG. The newest comes
                                first.</li>
                            <li>Only your account sees it.</li>
                            <li>It does not stop you making the same code twice; the <code>Idempotency-Key</code> does.
                                The PHP client sends one for you.</li>
                        </ul>
                        <p>
                            To let somebody's data go, find their codes by reference and delete them with
                            <code>DELETE /qrcodes/{uuid}</code>.
                        </p>

                        <?php /* ============================================================
                             5. Keeping times
                             ============================================================ */ ?>
                        <h2 id="keeping-time" class="h5 mt-4 mb-3">5. How long codes are kept</h2>
                        <p>
                            This is about our copy of the picture. <strong>A QR code that is printed or shown keeps
                            working</strong><?php if ($developersWebLinks) { ?>: it holds either your address itself, or a short
                            link that goes on working after our copy of the code has gone<?php } else { ?>, because the code itself holds your address<?php } ?>.
                        </p>
                        <?php if ($developersWebLinks) { ?>
                        <p id="guide-short-links">
                            <strong>A code for an ordinary web address holds a short QRmy.Link address</strong> that leads to
                            yours. <code>short_link</code> in the answer says whether it does, which address it is and where it
                            leads; when no link could be made, the code holds your address itself and
                            <code>reason</code> says why. Both can be scanned, so your app does not have to treat them
                            differently. Scans pass through Go2My.Link, which counts them and keeps the scanner's internet
                            address: say so in your own privacy notice. To stop printed copies working when you delete a
                            code, use <code>DELETE /qrcodes/{uuid}?stop_link=true</code>. Without it, the link goes on.
                        </p>
                        <?php } ?>
                        <ul>
                            <li><strong>Usually</strong> we keep a code that nobody saves
                                <?php if ($guideKeep !== '') { ?><?php echo htmlspecialchars($guideKeep, ENT_QUOTES, 'UTF-8'); ?><?php } else { ?>for a limited time<?php } ?>,
                                unless you chose another time on the account page. Then it is deleted.</li>
                            <li><strong><code>"keep_days"</code></strong> sets the time for one code;
                                <code>-1</code> keeps it until you delete it, if your plan allows that. What you may
                                choose is in <code>keeping_time</code> in the answer of <code>/me</code>.</li>
                            <li><strong><code>"store": false</code></strong> keeps no picture and no record of the code<?php if ($developersWebLinks) { ?>
                                (but a short link, and the address it leads to, are kept: without them the code would not
                                work)<?php } ?>. Use it when you store
                                the picture yourself and never need to find the code here. It cannot have a reference
                                then. In the PHP client it is <code>makeWithoutKeeping()</code>.</li>
                        </ul>

                        <?php /* ============================================================
                             6. What never to send
                             ============================================================ */ ?>
                        <h2 id="never-send" class="h5 mt-4 mb-3">6. What never to send</h2>
                        <p>
                            Some addresses are themselves a secret: whoever has the address gets in. Do not send us:
                        </p>
                        <ul>
                            <li>invitation links and links to join something private;</li>
                            <li>sign-in links and links to reset a password;</li>
                            <li>the set-up key of two-factor sign-in (addresses that start with
                                <code>otpauth:</code>);</li>
                            <li>private calendar feeds and other addresses with a secret code in them;</li>
                            <li>personal details, as text or as part of an address or a reference.</li>
                        </ul>
                        <p>
                            Draw such codes inside your own app, with a QR code library. And if your app draws codes
                            for its visitors, let them ask only for your own addresses. Otherwise anybody can use up
                            your allowance.
                        </p>
                        <p>
                            <?php if ($developersDynamicOn) { ?>
                            <strong>Dynamic codes, whose destination can be changed later, are for public addresses
                            only.</strong> The destination is checked for safety by a service outside
                            <?php echo $siteNameEscaped; ?>, and anybody who scans the code can see it.
                            <?php } else { ?>
                            Dynamic codes, whose destination can be changed later, are not available yet. When they
                            are, they will be <strong>for public addresses only</strong>.
                            <?php } ?>
                        </p>

                        <?php /* ============================================================
                             7. Replacing a key
                             ============================================================ */ ?>
                        <h2 id="replace-key" class="h5 mt-4 mb-3">7. Replace a key</h2>
                        <p>
                            Replace the key when somebody who knew it leaves, and at once when it may have leaked.
                        </p>
                        <?php if ($guideKeysCanEnd && $guideOverlapDays > 0) { ?>
                        <ol>
                            <li>On the account page, choose <strong>Replace this key</strong>. The old secret works for
                                <?php echo htmlspecialchars($guideOverlap, ENT_QUOTES, 'UTF-8'); ?>, unless you choose to
                                stop it now. <strong>If it may have leaked, stop it now.</strong></li>
                            <li>Put the new secret in your app's setting.</li>
                            <li>Press &ldquo;Test connection&rdquo;. If <code>is_old_secret</code> in the answer of
                                <code>/me</code> is <code>true</code>, the app still has the old one, and
                                <code>expires_at</code> says when that stops.</li>
                        </ol>
                        <?php } else { ?>
                        <ol>
                            <li>On the account page, choose <strong>Replace this key</strong>. The old secret stops
                                working at once.</li>
                            <li>Put the new secret in your app's setting straight away.</li>
                            <li>Press &ldquo;Test connection&rdquo;.</li>
                        </ol>
                        <?php } ?>
                        <?php if ($guideKeysCanEnd) { ?>
                        <p>
                            A key that is not used for <?php echo htmlspecialchars($guideUnused, ENT_QUOTES, 'UTF-8'); ?>
                            ends by itself. The answer is then <code>401 API_KEY_EXPIRED</code>, and replacing the key
                            gives you a new secret.
                        </p>
                        <?php } ?>

                        <?php /* ============================================================
                             8. When we cannot be reached
                             ============================================================ */ ?>
                        <h2 id="when-down" class="h5 mt-4 mb-3">8. When we cannot be reached</h2>
                        <p>
                            Your app must go on working. These four rules are enough:
                        </p>
                        <ul>
                            <li><strong>Keep your own copy of each picture</strong> and show that one. Ask us only when you
                                have none yet. The <a href="/developers/php-client/#sample">sample app</a> does this.</li>
                            <li><strong>Never let following a link wait for us.</strong> We draw the code; opening what it
                                points to must not call the API.</li>
                            <li><strong>Set a short time limit</strong>, and show the page without the picture when it
                                passes. The PHP client takes the limit as its third setting:
                                <code>new CueRCodeClient($key, $address, 5)</code>.</li>
                            <li><strong>Try again later, not at once.</strong> <code>429</code> means you have made many
                                calls, <code>503</code> that we are busy or being repaired. Wait as long as the
                                <code>Retry-After</code> header says; if it is missing, wait a minute. Do not try again
                                after <code>400</code>, <code>401</code> or <code>403</code>: something has to be put
                                right first.</li>
                        </ul>
                        <p>
                            When you do try again, send the same <code>Idempotency-Key</code>, so that you do not get a
                            second code (<a href="/developers/recipes/#repeat-safely">Integration Recipes</a>). The PHP
                            client does this <strong>for you automatically within one call</strong> to
                            <code>make()</code> or <code>makeBarcode()</code>: while it is still retrying, every try
                            carries the same label. That promise ends with the call itself, though - if it still gives
                            up, or your own program is cut off first, give your own <code>idempotency_key</code> option
                            to begin with, or catch <code>CueRCodeClientError</code> and read its
                            <code>idempotencyKey</code> back, so a later try can send that same value. All codes are on
                            <a href="/developers/errors/">Errors &amp; Rate Limits</a>.
                        </p>

                        <?php /* ============================================================
                             9. Checklist
                             ============================================================ */ ?>
                        <h2 id="checklist" class="h5 mt-4 mb-3">9. Before you go live</h2>
                        <ul class="mb-0">
                            <li>The app has an account of its own, and somebody reads its email.</li>
                            <li>The key is on the server only, and is in no log and no web page.</li>
                            <li>The address of the site is a setting, and it is now the live one.</li>
                            <li>&ldquo;Test connection&rdquo; works, and nothing calls it on a timer.</li>
                            <li>References hold no personal details, and no secret address is ever sent.</li>
                            <li>You have tried the app with a wrong address in that setting, such as
                                <code>https://cuercode.invalid</code> (a made-up address kept aside for exactly this,
                                so it never answers): the pages still open. Never put a real site's address there
                                by mistake &ndash; it would receive your key.</li>
                            <li>Somebody knows how to replace the key.</li>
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
