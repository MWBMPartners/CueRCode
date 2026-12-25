<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Developer Portal: Integration Recipes
 * ==============================================================================
 *
 * Path: public_html/developers/recipes/index.php
 *
 * Task-oriented "how do I..." recipes that combine the endpoints documented
 * elsewhere on the portal into complete workflows: embedding a QR code on a
 * website/CMS, bulk-generating from a spreadsheet (CSV -> ZIP), generating
 * an accessible QR code via the API (preset=accessible), and generating a
 * non-QR barcode via /barcode (#69). A "dynamic QR via API" recipe is stubbed
 * as coming soon: the foundation (database tables, destination-check rules,
 * and an owner-only destination API) is already built but switched off,
 * pending owner approval gate G-007, and the Go2My.Link integration (#137).
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (E6 developer portal cycle, #50)
 * @see         PROJECT_ROADMAP.md - Epic E1 (Dynamic QR codes), Epic E5 (Accessibility QR systems)
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';

// 🔗 WP4i (#171, decisions 0022 and 0028): dynamic QR codes are described as
//    available only while they are switched on (dynamic_qr_enabled).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
$developersDynamicOn = dynamicQrMasterSwitchOn();
// 🔗 #27: whether codes for an ordinary web address hold a short link now.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$developersWebLinks = webLinksSwitchOn();

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================
if (function_exists('getConfig')) {
    $result = getConfig('site_name', 'CueRCode');
    if (isset($result)) {
        $siteName = $result;
    } else {
        $siteName = 'CueRCode';
    }
} else {
    $siteName = 'CueRCode';
}

if (function_exists('getConfig')) {
    $result = getConfig('site_url', 'https://cuercode.net');
    if (isset($result)) {
        $siteURL = $result;
    } else {
        $siteURL = 'https://cuercode.net';
    }
} else {
    $siteURL = 'https://cuercode.net';
}

$pageTitle       = 'Integration Recipes';
$pageDescription = 'Task-oriented ' . $siteName . ' API recipes: QR for your website/CMS, bulk generate '
    . 'from a spreadsheet, and accessible QR via the API.';
$bodyClass       = 'page-developers page-developers-recipes';
$pageCSS         = [];
$pageJS          = [];

$developersActive = 'recipes';

// ==============================================================================
// 📄 Render Page
// ==============================================================================
require_once CUERCODE_INCLUDES_DIR . 'header.php';

$siteURLEscaped = htmlspecialchars($siteURL, ENT_QUOTES, 'UTF-8');
?>

    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-3">
                    <?php require_once CUERCODE_INCLUDES_DIR . 'developers_nav.php'; ?>
                </div>

                <div class="col-lg-9">
                    <h1 class="h2 fw-bold mb-3">
                        Integration Recipes
                    </h1>
                    <p class="text-body-secondary mb-4">
                        Complete, task-oriented workflows built from the endpoints documented on the rest
                        of this portal.
                    </p>

                    <div class="legal-content">

                        <nav aria-label="Guide contents" class="mb-4">
                            <h2 class="h5 mt-4 mb-3">Contents</h2>
                            <ul>
                                <li><a href="#website">1. QR for your website or CMS</a></li>
                                <li><a href="#spreadsheet">2. Bulk generate from a spreadsheet (CSV &rarr; ZIP)</a></li>
                                <li><a href="#accessible">3. Accessible QR via the API</a></li>
                                <li><a href="#dynamic">4. Dynamic QR via API<?php if (!$developersDynamicOn) { ?> - coming soon<?php } ?></a></li>
                                <li><a href="#barcode">5. Non-QR barcodes via the API</a></li>
                                <li><a href="#keep-nothing">6. Make a code without it being kept</a></li>
                                <li><a href="#keeping-time">7. Choose how long a code is kept</a></li>
                                <li><a href="#repeat-safely">8. Send a request again without making a second code</a></li>
                                <li><a href="#own-reference">9. Find a code by your own reference</a></li>
                            </ul>
                        </nav>

                        <?php /* ============================================================
                             1. QR for your website / CMS
                             ============================================================ */ ?>
                        <h2 id="website" class="h5 mt-4 mb-3">1. QR for Your Website or CMS</h2>
                        <p>
                            The lowest-effort way to put a live QR code on a page you control: generate it
                            once via <code>/generate</code> at build/publish time, then embed the returned
                            <code>download_url</code> as a normal <code>&lt;img&gt;</code> - no client-side
                            JavaScript required on the visitor's page, and no per-visit API calls.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>&lt;?php
declare(strict_types=1);

// Run this once (e.g. when the page/post is saved in your CMS), not per page view.
$curlHandle = curl_init('<?php echo $siteURLEscaped; ?>/api/v1/generate');
curl_setopt_array($curlHandle, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'X-API-Key: cuercode_your_api_key_here',
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'type'          => 'url',
        'input'         => ['url' => 'https://your-site.example.com/this-page'],
        'customization' => ['format' => 'svg', 'size' => 400, 'frame_style' => 'bottom-label', 'frame_label' => 'SCAN ME'],
    ], JSON_THROW_ON_ERROR),
]);

$result = json_decode((string) curl_exec($curlHandle), true, 512, JSON_THROW_ON_ERROR);
// No curl_close() needed: PHP 8.0+ frees the handle automatically (and PHP 8.5 warns if you call it).

// Store $result['data']['download_url'] against the page/post in your CMS's own
// database, then render it on every subsequent page view as a normal image tag:
// &lt;img src="https://cuercode.net{$download_url}" alt="Scan to visit this page" width="200" height="200"&gt;</code></pre>
                        <p class="mb-0">
                            Prefer SVG (as above) for crisp scaling at any display size, or PDF for print
                            materials. See <a href="/developers/reference/">Endpoint Reference</a> for the
                            full <code>Customization</code> schema (colours, patterns, logos, frames).
                        </p>

                        <?php /* ============================================================
                             2. Bulk from spreadsheet
                             ============================================================ */ ?>
                        <h2 id="spreadsheet" class="h5 mt-4 mb-3">2. Bulk Generate From a Spreadsheet (CSV &rarr; ZIP)</h2>
                        <p>
                            <code>/bulk-generate</code> accepts a raw CSV body directly - export your
                            spreadsheet to CSV and post it as-is, no client-side parsing required. The
                            header row must include a <code>type</code> column and at least one input
                            column; any column that is not recognised as a shared customisation field (see the
                            reserved-column list on <a href="/developers/reference/">Endpoint Reference</a>
                            under <code>BulkGenerateRequest.csv</code>) becomes an <code>input.&lt;field&gt;</code>
                            value for that row. Nothing from a bulk request is kept: the file you
                            receive is the only copy of those codes.
                        </p>
                        <p>Example spreadsheet, exported as <code>codes.csv</code>:</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>type,input.url,format
url,https://example.com/product/1,png
url,https://example.com/product/2,png
url,https://example.com/product/3,svg</code></pre>
                        <p>Post the file straight from disk with curl's <code>--data-binary</code> (so
                            newlines survive intact), wrapped in the required JSON envelope:</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code># Wrap the CSV file's contents as the JSON "csv" string using jq, then post it:
jq -Rs '{csv: .}' codes.csv | curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/bulk-generate \
  -H "Content-Type: application/json" \
  -d @- \
  -o codes-batch.zip

unzip -o codes-batch.zip -d codes-output
cat codes-output/manifest.txt   # per-row success/failure detail</code></pre>
                        <p class="mb-0">
                            Prefer to build the request programmatically instead of shelling out to
                            <code>jq</code>? Read the CSV with your language's standard CSV reader, convert
                            each row into an <code>items[]</code> entry (as shown in the
                            <a href="/developers/samples/">Code Samples</a> bulk-generate examples), and post
                            an <code>items</code> array instead of a <code>csv</code> string - functionally
                            equivalent, and easier to validate client-side before sending.
                        </p>

                        <?php /* ============================================================
                             3. Accessible QR via API
                             ============================================================ */ ?>
                        <h2 id="accessible" class="h5 mt-4 mb-3">3. Accessible QR via the API (<code>preset=accessible</code>)</h2>
                        <p>
                            Set <code>customization.preset</code> to <code>accessible</code> to
                            automatically enforce ECC level H, force the quiet zone on, and drop any pinned
                            QR version so the smallest auto-fit version is used (ISO/IEC 18004 + WCAG 2.1
                            practice). The request is validated server-side: a foreground/background pair
                            below WCAG's 3:1 minimum contrast is rejected with <code>422
                            ACCESSIBLE_CONTRAST_TOO_LOW</code>; a pair between 3:1 and 4.5:1 is allowed but
                            flagged as a non-blocking <code>contrast_warning</code> in the response.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{
        "type": "url",
        "input": { "url": "https://example.com" },
        "customization": {
          "preset": "accessible",
          "fg_color": "#000000",
          "bg_color": "#ffffff",
          "scan_distance_cm": 100
        }
      }'</code></pre>
                        <p>
                            Add <code>scan_distance_cm</code> (the intended scanning distance, in
                            centimetres) to get a recommended physical print size back, computed via the
                            10:1 scan-distance rule:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>{
    "success": true,
    "data": {
        "uuid": "...",
        "image": "data:image/png;base64,...",
        "metadata": {
            "accessible": true,
            "contrast_ratio": 21.0,
            "recommended_print_size_mm": 100
        }
    }
}</code></pre>
                        <p class="mb-0">
                            For print output, pair this with <code>customization.format = "pdf"</code> and
                            <code>pdf_layout = "accessible_caption"</code> or <code>"tactile"</code> to add a
                            large-print + Braille caption and a tactile locator-frame page - see the
                            <a href="/accessibility/">Accessible &amp; Tactile QR Printing Guide</a> for the
                            full print/embossing workflow those layouts are designed for.
                        </p>

                        <?php /* ============================================================
                             4. Dynamic QR - coming soon
                             ============================================================ */ ?>
                        <h2 id="dynamic" class="h5 mt-4 mb-3">4. Dynamic QR via API</h2>
                        <?php if (!$developersDynamicOn) { ?>
                        <div class="alert alert-secondary" role="note" id="dynamic-coming-soon">
                            <p class="mb-0">
                                <i class="fa-solid fa-hourglass-half me-1" aria-hidden="true"></i>
                                <strong>Coming soon</strong> - dynamic QR codes, whose destination you can
                                change after the code has been printed. This recipe will be added when they
                                are available.
                            </p>
                        </div>
                        <?php } else { ?>
                        <p>
                            A dynamic QR code prints a short QRmy.Link address whose destination you can change
                            later without reprinting. Your API key needs the <code>dynamic</code> scope as well
                            as <code>generate</code> (see <a href="/developers/authentication/">Authentication</a>);
                            your account needs a confirmed email address, and each code uses up one of your plan's
                            dynamic codes for good (switched-off codes still count).
                        </p>
                        <p class="mb-2"><strong>Make one</strong> - the answer's <code>data.dynamic.uuid</code> is the code's id for the calls below:</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{"type": "dynamic_url", "input": {"destination_url": "https://example.com/menu"}, "customization": {"format": "png"}}'</code></pre>
                        <p class="mb-2"><strong>Change where it goes</strong> (the printed code stays the same):</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X PATCH <?php echo $siteURLEscaped; ?>/api/v1/qrcodes/YOUR-CODE-UUID/destination \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{"destination_url": "https://example.com/new-menu"}'</code></pre>
                        <p class="mb-2"><strong>Switch it off</strong> (<code>true</code> switches it back on):</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X PATCH <?php echo $siteURLEscaped; ?>/api/v1/qrcodes/YOUR-CODE-UUID/destination \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{"active": false}'</code></pre>
                        <p>
                            <code>GET /api/v1/qrcodes/YOUR-CODE-UUID/destination</code> shows its state
                            (<code>active</code>, <code>switched_off</code>, <code>suspended</code>,
                            <code>not_ready</code>, <code>held</code>) and short address. Destinations on other
                            short-link services are refused, every destination is checked for known harmful pages,
                            and a suspended code cannot be changed (<code>409 REDIRECT_SUSPENDED</code>). The scan
                            total is on the <a href="/account/dynamic-codes/">My dynamic codes</a> page. Full details
                            are in the <a href="/api/docs/">API reference</a>.
                        </p>
                        <?php } ?>

                        <?php /* ============================================================
                             5. Non-QR barcodes via the API
                             ============================================================ */ ?>
                        <h2 id="barcode" class="h5 mt-4 mb-3">5. Non-QR Barcodes via the API</h2>
                        <p>
                            Need a traditional 1D or 2D barcode (not a QR code) - e.g. a product barcode for
                            a label, or a PDF417 boarding-pass-style code? <code>POST /barcode</code>
                            generates 8 linear (1D) symbologies (<code>code128</code>, <code>code39</code>,
                            <code>ean13</code>, <code>ean8</code>, <code>upca</code>, <code>upce</code>,
                            <code>itf</code>, <code>codabar</code>) and 3 matrix (2D) symbologies
                            (<code>datamatrix</code>, <code>pdf417</code>, <code>aztec</code>). It needs
                            authentication the same way as <code>/generate</code> (API key or CSRF token,
                            <code>generate</code> scope), and the generated barcode is saved and downloadable
                            through the same <code>/download/{uuid}</code> endpoint as a QR code.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/barcode \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{
        "symbology": "ean13",
        "data": "400638133393",
        "options": { "format": "svg" }
      }'</code></pre>
                        <p>
                            Check digits are verified server-side: EAN-13/EAN-8/UPC-A codes with a wrong
                            check digit are rejected with <code>422 GENERATION_FAILED</code> naming the
                            specific problem, never silently coerced. For <code>pdf417</code> codes containing
                            long runs of digits, the server's PHP <code>bcmath</code> extension is required
                            for the numeric-compaction encode mode to work.
                        </p>

                        <?php /* ============================================================
                             6. Keep nothing ("store": false)
                             ============================================================ */ ?>
                        <h2 id="keep-nothing" class="h5 mt-4 mb-3">6. Make a code without it being kept</h2>
                        <p>
                            Send <code>"store": false</code> to <code>/generate</code> or
                            <code>/barcode</code> when the content is private, or when you only need the
                            picture. The code is made and sent back to you, and no record of it and no
                            picture file are kept. That makes the answer your only copy.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{
        "type": "wifi",
        "input": { "ssid": "Guest", "password": "example-only", "encryption": "WPA" },
        "store": false
      }'</code></pre>
                        <p>
                            The answer has <code>"uuid": null</code>, <code>"download_url": null</code> and
                            <code>"stored": false</code>, so the code cannot be downloaded again, saved,
                            listed or changed. Dynamic codes have to be kept, so they refuse it
                            (<code>400 STORE_REQUIRED</code>). <code>/bulk-generate</code> never keeps any
                            of its items. The usual note that a request was made, and its type and format,
                            is still written to the activity log; the content of the code is not.
                        </p>
                        <?php if ($developersWebLinks) { ?>
                        <p>
                            <strong>One exception:</strong> a code for an ordinary web address still gets its short link, and
                            the web address is kept, encrypted, for as long as the link works. <code>short_link</code> in the
                            answer says so. A code with no web address in it, such as the one above, never has a link.
                        </p>
                        <?php } ?>

                        <?php /* ============================================================
                             7. How long a code is kept (#232)
                             ============================================================ */ ?>
                        <h2 id="keeping-time" class="h5 mt-4 mb-3">7. Choose how long a code is kept</h2>
                        <p>
                            A code that nobody saves is deleted when its time has passed. Its owner chooses the
                            usual time on the <a href="/account/#unsaved-section">account page</a>;
                            <code>"keep_days"</code> on <code>/generate</code>, <code>/barcode</code> or
                            <code>/save</code> sets it for one code.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{
        "type": "url",
        "input": { "url": "https://example.com/event" },
        "keep_days": 90
      }'</code></pre>
                        <p class="mb-0">
                            The answer gives the date in <code>"keep_until"</code>; <code>null</code> means until
                            it is deleted, which you can ask for with <code>"keep_days": -1</code>. A time outside
                            the range your plan allows is refused (<code>400 KEEP_DAYS_OUT_OF_RANGE</code>) with
                            the range. <code>GET /qrcodes?saved=false</code> lists the codes you made and have not
                            saved (<code>saved=all</code> lists saved ones too), and <code>DELETE /qrcodes/{uuid}</code> deletes one at once<?php if ($developersWebLinks) { ?>; add
                            <code>?stop_link=true</code> to stop printed copies working too<?php } ?>.
                        </p>

                        <h2 id="repeat-safely" class="h5 mt-4 mb-3">8. Send a request again without making a second code</h2>
                        <p>
                            If the answer is lost on the way, you cannot tell whether your code was made. Send your
                            own label in the <code>Idempotency-Key</code> header, a new one for each new code. If you
                            then send the same request with the same label again, you get the same code back, with
                            <code>"repeated": true</code>.
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -H "Idempotency-Key: 7f0c2a52-2f0e-4d53-9a5f-0c1f5a4f8b11" \
  -d '{
        "type": "url",
        "input": { "url": "https://example.com/event" }
      }'</code></pre>
                        <p class="mb-0">
                            It works on <code>/generate</code> and <code>/barcode</code>, but not yet for dynamic
                            codes. Keep the label with the job in your own program, and repeat the request exactly:
                            the same label with a different request is refused
                            (<code>409 IDEMPOTENCY_KEY_REUSED</code>). A label counts for 24 hours, unless the site
                            has set another time. If the request failed, put it right and use the same label. If the
                            code has been deleted since, the answer is <code>410 IDEMPOTENCY_CODE_DELETED</code>.
                        </p>

                        <h2 id="own-reference" class="h5 mt-4 mb-3">9. Find a code by your own reference</h2>
                        <p>
                            Give each code a reference that your app already has, such as the number of the link or
                            page it is for, in <code>"external_ref"</code>:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl -X POST <?php echo $siteURLEscaped; ?>/api/v1/generate \
  -H "Content-Type: application/json" \
  -H "X-API-Key: cuercode_your_api_key_here" \
  -d '{
        "type": "url",
        "input": { "url": "https://example.com/event" },
        "external_ref": "link:123"
      }'</code></pre>
                        <p>Later, find it among all your codes, saved or not:</p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>curl "<?php echo $siteURLEscaped; ?>/api/v1/qrcodes?external_ref=link:123&amp;saved=all" \
  -H "X-API-Key: cuercode_your_api_key_here"</code></pre>
                        <p class="mb-0">
                            A reference has 1 to 100 letters, digits and <code>. _ : / -</code>, with no spaces.
                            Capitals matter. Never put a name, an email address or anything secret in it. Several
                            codes may have the same one; the newest comes first. Only your account sees it, even on
                            a public code. Change it with <code>PATCH /qrcodes/{uuid}</code>, or send
                            <code>null</code> to remove it. It goes when the code is deleted. Where it could not be
                            kept, the request is refused (<code>400 EXTERNAL_REF_NOT_POSSIBLE</code>).
                        </p>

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
