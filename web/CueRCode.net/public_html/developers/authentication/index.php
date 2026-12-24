<?php
/**
 * ==============================================================================
 * 🔑 CueRCode - Developer Portal: Authentication Guide
 * ==============================================================================
 *
 * Path: public_html/developers/authentication/index.php
 *
 * Explains the two supported authentication modes (X-API-Key header for
 * server-to-server integrations; session CSRF token for the web UI's own
 * AJAX calls), the anonymous fallback and its limits, and how self-service
 * API keys work now that accounts and key management have shipped (Epic
 * E7 stage 1, #54) - a signed-in user creates, names, scopes, rotates, and
 * revokes their own keys from the account dashboard, no team involvement
 * needed.
 *
 * Content here is narrative/explanatory by design; the exact per-endpoint
 * auth requirement is also rendered LIVE from openapi.json on the
 * /developers/reference/ page, so this guide and that page can never
 * silently disagree about which endpoints need what.
 *
 * @package     CueRCode
 * @subpackage  Developer Portal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.1.0
 * @since       Phase 2 (E6 developer portal cycle, #50); self-service key
 *              management section rewritten for Epic E7 stage 1, #54
 * @see         web/CueRCode.net/_functions/fn_api_auth.php - authenticateAPIRequest(), validateAPIKey()
 * @see         PROJECT_ROADMAP.md - Epic E7 (Self-Service API Keys) and Epic E6 (this portal)
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../../_includes/bootstrap.php';
// 🚦 The anonymous limits shown below, as they are set now.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';

// ⏳ #236: when a key ends and how long an old secret works, as set now. Until
//    database upgrade 0060 neither applies, and the page says what happens then.
$authKeysCanEnd   = (apiKeyExpiryReady() === true);
$authOverlapDays  = apiKeyOverlapDays();
$authOverlapWords = $authOverlapDays . ' more days';
if ($authOverlapDays === 1) {
    $authOverlapWords = '1 more day';
}
$authUnusedMonths = apiKeyUnusedMonths();
$authUnusedWords  = $authUnusedMonths . ' months';
if ($authUnusedMonths === 1) {
    $authUnusedWords = '1 month';
}
// 📧 Decision 0117: '' when account owners are not emailed.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_reminders.php';
$authReminderWords = apiKeyReminderPromise();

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

$pageTitle       = 'Authentication';
$pageDescription = 'The two ' . $siteName . ' API authentication modes (API key and session CSRF token), '
    . 'the anonymous fallback and its limits, and how self-service API keys will work.';
$bodyClass       = 'page-developers page-developers-authentication';
$pageCSS         = [];
$pageJS          = [];

$developersActive = 'authentication';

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
                        Authentication
                    </h1>
                    <p class="text-body-secondary mb-4">
                        Every protected endpoint accepts either of two credential types - there is no
                        "primary" mode, both are first-class.
                    </p>

                    <div class="legal-content">

                        <nav aria-label="Guide contents" class="mb-4">
                            <h2 class="h5 mt-4 mb-3">Contents</h2>
                            <ul>
                                <li><a href="#modes">1. The two authentication modes</a></li>
                                <li><a href="#anonymous">2. Anonymous access and its limits</a></li>
                                <li><a href="#getting-a-key">3. Getting an API key</a></li>
                                <li><a href="#self-service">4. Managing your keys (replace / revoke / scopes)</a></li>
                                <li><a href="#which-mode">5. Which mode should I use?</a></li>
                            </ul>
                        </nav>

                        <?php /* ============================================================
                             1. The two modes
                             ============================================================ */ ?>
                        <h2 id="modes" class="h5 mt-4 mb-3">1. The Two Authentication Modes</h2>

                        <h3 class="h6 mt-3">Mode A - API key (<code>X-API-Key</code> header)</h3>
                        <p>
                            For server-to-server integrations: partner backends, scripts, native/mobile
                            apps, CI pipelines. Send your key in a request header on every call:
                        </p>
                        <pre class="bg-body-tertiary p-3 rounded"><code>X-API-Key: cuercode_a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2</code></pre>
                        <p>
                            Format: the literal prefix <code>cuercode_</code> followed by exactly 40
                            lowercase hexadecimal characters (49 characters total). The server never stores
                            your raw key - only an HMAC-SHA256 hash of it - so a leaked database backup does
                            not expose usable keys, and a lost key cannot be recovered (only reissued).
                            An invalid or inactive key is rejected with <code>401 INVALID_API_KEY</code>
                            immediately - it does <strong>not</strong> silently fall back to anonymous access.
                            A key that has ended because it was not used for a long time, or because it was
                            replaced, is told so: <code>401 API_KEY_EXPIRED</code>, with the reason in the message.
                            A key also stops working while its account is not active (for example,
                            suspended), and works again once the account is active.
                        </p>
                        <p>
                            <strong>Always call the API over <code>https://</code>.</strong> A key sent over
                            plain HTTP is refused on every endpoint with <code>403 HTTPS_REQUIRED</code>,
                            because anyone on the way could have read it. If that happens, treat the key as
                            exposed and replace it in your account.
                        </p>
                        <p>
                            Each key has its own per-minute and per-day allowance, set by your plan and
                            separate from the anonymous and website ones (see
                            <a href="/developers/errors/">Errors &amp; Rate Limits</a>). When your plan
                            changes, your existing keys follow from their next call. Your account shows
                            each key's limits and when it was last used.
                        </p>

                        <h3 class="h6 mt-3">Mode B - Session CSRF token (<code>X-CSRF-Token</code> header)</h3>
                        <p>
                            For the <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> web UI's
                            own same-origin AJAX calls (the generator page's live preview and download
                            actions). A per-session CSRF token is embedded in the page as a
                            <code>&lt;meta name="csrf-token"&gt;</code> tag; the front-end JavaScript reads it
                            and sends it back on every API call it makes. It can also be sent as a
                            <code>csrf_token</code> POST field for non-AJAX form fallbacks.
                        </p>
                        <p class="mb-0">
                            This mode is tied to a live, same-origin browser session - it is <strong>not</strong>
                            a substitute for an API key in a third-party integration (there is no session to
                            attach it to outside a browser that has loaded a
                            <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> page).
                        </p>

                        <?php /* ============================================================
                             2. Anonymous access
                             ============================================================ */ ?>
                        <h2 id="anonymous" class="h5 mt-4 mb-3">2. Anonymous Access and Its Limits</h2>
                        <p>
                            Four endpoints work with <strong>no credentials at all</strong>:
                            <code>POST /bulk-generate</code>, <code>GET /types</code>,
                            <code>GET /formats</code>, and <code>GET /health</code>. This is deliberate - it
                            lets the <a href="/developers/quickstart/">Quickstart</a> guide get you to a real
                            generated PNG with zero setup, and lets tooling introspect the available QR types
                            and output formats without a key.
                        </p>
                        <p>
                            <code>POST /generate</code>, <code>POST /preview</code>,
                            <code>POST /barcode</code>, <code>POST /barcode/preview</code>, and
                            <code>GET /download/{uuid}</code> are never anonymous - one of the two modes
                            above is always required, returning <code>401 AUTH_REQUIRED</code> otherwise.
                            The same is true of the saved-codes routes -
                            <code>POST /save</code>, <code>GET /qrcodes</code>,
                            <code>GET/PATCH/DELETE /qrcodes/{uuid}</code>, and
                            <code>GET/PATCH /qrcodes/{uuid}/destination</code>. <code>GET /qrcodes</code>
                            (the list) only ever shows the caller's own codes. For a single saved code
                            (<code>GET/PATCH/DELETE /qrcodes/{uuid}</code>, and
                            <code>GET /download/{uuid}</code>): <strong>changing or deleting</strong> a
                            code always needs ownership, but <strong>reading or downloading</strong> it
                            is also allowed for a caller who does not own it, if the owner has marked
                            that code public. A code that is neither owned by the caller nor public is
                            reported as <code>404</code> (never <code>403</code>), so a private code's
                            existence is never given away.
                        </p>
                        <p>
                            <code>GET /me</code> takes an API key only (a website session gets
                            <code>403 API_KEY_REQUIRED</code>). It tells you which key you sent, when it ends,
                            what is left of its allowance and which copy of the site answered. Use it for a
                            "Test connection" button, <strong>not on a timer</strong>: each call counts as a use of
                            the key, so a key your app no longer needs would never end.
                        </p>
                        <p>
                            <code>/qrcodes/{uuid}/destination</code> looks similar but is a <strong>different
                            resource with its own, separate ID</strong>: its <code>{uuid}</code> is the
                            dynamic redirect's own identifier, not the saved QR code's UUID, and only the
                            redirect's owner can read or update it - there is no "public" option for a
                            redirect's destination. Calling this route with a saved code's UUID does not
                            match a redirect row and returns <code>404</code>.
                        </p>
                        <p class="mb-0">
                            Anonymous requests are rate limited by IP address, more strictly than
                            authenticated requests (at the moment
                            <?php echo number_format(apiLimitSetting('api_rate_limit_anonymous_per_min')); ?> requests/minute and
                            <?php echo number_format(apiLimitSetting('api_rate_limit_anonymous_per_day')); ?> requests/day per IP). See the live per-endpoint auth requirement on the
                            <a href="/developers/reference/">Endpoint Reference</a> page, and the full rate
                            limit picture on <a href="/developers/errors/">Errors &amp; Rate Limits</a>.
                        </p>

                        <?php /* ============================================================
                             3. Getting a key
                             ============================================================ */ ?>
                        <h2 id="getting-a-key" class="h5 mt-4 mb-3">3. Getting an API Key</h2>
                        <p>
                            API keys are self-service - there is no waiting on the
                            <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> team. Follow these
                            steps:
                        </p>
                        <ol class="mb-0">
                            <li>Register a free account, or sign in if you already have one.</li>
                            <li>Open the API keys section of your account dashboard
                                (<code>/account/#api-keys-section</code>).</li>
                            <li>Give the new key a name so you can recognise it later (e.g. "Staging
                                server").</li>
                            <li>Choose which scopes it needs (see Section 4 below) - grant only what the
                                integration actually uses.</li>
                            <li>Copy the key shown on screen straight away. It is displayed
                                <strong>exactly once</strong>; after that, only its prefix is visible, and a
                                lost key cannot be recovered - only rotated for a new one.</li>
                        </ol>
                        <p class="mb-0 mt-3">
                            In the meantime, the <a href="/developers/quickstart/">Quickstart</a> guide's
                            anonymous <code>/bulk-generate</code> path works for evaluation and
                            light/experimental use without a key at all.
                        </p>

                        <?php /* ============================================================
                             4. Managing your keys
                             ============================================================ */ ?>
                        <h2 id="self-service" class="h5 mt-4 mb-3">4. Managing Your Keys (Replace / Revoke / Scopes)</h2>
                        <p>
                            The account dashboard's API keys section lists every key you own (name, prefix,
                            scopes, rate limits, when it was last used and when it ends) - never the secret itself, only its
                            HMAC-SHA256 hash is stored server-side. From there you can:
                        </p>
                        <ul>
                            <?php if ($authKeysCanEnd && $authOverlapDays > 0) { ?>
                            <li><strong>Replace</strong> (rotate) a key to give it a brand-new secret, shown only
                                once. You choose what happens to the old one: it <strong>keeps working for
                                <?php echo htmlspecialchars($authOverlapWords, ENT_QUOTES, 'UTF-8'); ?></strong>,
                                so you can change your program without a gap, or it <strong>stops
                                now</strong>. Stop it now if someone else may have it. While both work, they
                                share one allowance. In the API, send <code>{"stop_old_key": true}</code> to
                                <code>POST /keys/{id}/rotate</code> to stop it at once; the answer's
                                <code>previous_key.works_until</code> gives the date it stops.</li>
                            <?php } else { ?>
                            <li><strong>Replace</strong> (rotate) a key to give it a brand-new secret. The old secret
                                stops working <strong>immediately</strong>, and the new one is shown only once, at
                                that moment, so it cannot be put into an integration in advance: anything using
                                the key <strong>stops working until you give it the new secret</strong>. To avoid
                                that gap, if your plan lets you hold another key, <strong>create a second key</strong>
                                with the same scopes, switch your integration to it, and then
                                <strong>revoke</strong> the old one. If you can hold only one key (the free plan),
                                replace it at a quiet time and put the new secret in straight away.</li>
                            <?php } ?>
                            <li><strong>Revoke</strong> a key you no longer need. The key stops working straight
                                away, and so does an old secret of it that was still working.</li>
                        </ul>
                        <?php if ($authKeysCanEnd) { ?>
                        <h3 class="h6 mt-3 mb-2" id="key-end">When a key ends</h3>
                        <p>
                            A key ends when it has not been used for
                            <?php echo htmlspecialchars($authUnusedWords, ENT_QUOTES, 'UTF-8'); ?>. Every use starts
                            that time again, so a key in regular use does not end by itself. The date is shown
                            next to the key in your account, and as <code>expires_at</code> in
                            <code>GET /keys</code>. A key that has ended stays in your list and never works
                            again by itself, but you can replace it to get a new secret with the same name,
                            scopes and limits.
                            <?php echo htmlspecialchars($authReminderWords, ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <?php } ?>
                        <p>
                            Each key is granted <strong>zero or more</strong> scopes from a fixed
                            allowlist: <code>generate</code>, <code>preview</code>, <code>download</code>,
                            <code>bulk</code>, <code>qrcodes:read</code>, <code>qrcodes:write</code>,
                            <code>save</code>, and <code>dynamic</code>. A request made with a key that lacks the scope an endpoint
                            needs is rejected with <code>403 INSUFFICIENT_SCOPE</code>, naming the missing
                            scope. Scope checks only apply to <code>X-API-Key</code> requests - a signed-in
                            session (Mode B) is never scope-limited.
                        </p>
                        <p>
                            <strong>Dynamic codes need their own scope.</strong> Making a dynamic code
                            (<code>POST /generate</code> with type <code>dynamic_url</code>) needs
                            <code>dynamic</code> as well as <code>generate</code>, and changing or switching one
                            off (<code>PATCH /qrcodes/{uuid}/destination</code>) needs <code>dynamic</code>.
                            Neither <code>generate</code> nor <code>qrcodes:write</code> includes it, and keys
                            made before it existed do not have it. Only give it to a program you trust to
                            manage your printed codes: with it, a key can use up your dynamic-code places
                            and send every printed copy of a code to a different website.
                        </p>
                        <div class="alert alert-warning" role="note">
                            <strong>A key needs at least one scope to do anything useful.</strong> A key
                            created with no scopes ticked is accepted, but it cannot call any scoped endpoint
                            (<code>403 INSUFFICIENT_SCOPE</code>); open endpoints such as <code>/types</code>, <code>/formats</code>, <code>/health</code> and <code>/auth/*</code> still work. For a simple integration that
                            makes QR codes, tick <code>generate</code> (add <code>download</code> to fetch the
                            saved image). A key's scopes cannot be edited later, and <strong>rotating a key keeps
                            its scopes</strong>. On the free plan you may hold only one active key, so if
                            you made a key with no scopes, <strong>revoke</strong> it first and then create a new one
                            with the scopes ticked.
                        </div>
                        <p>
                            Leaving the scopes list empty when creating a key is allowed - that key still
                            authenticates normally (its own rate limits and "last used" timestamp still
                            apply), but it cannot reach any of the scoped endpoints listed above. A
                            zero-scope key can still call the handful of routes that need no scope at all:
                            the <code>/auth/*</code> JSON routes (sign in, sign out, verify email, reset
                            password), <code>GET /types</code>, <code>GET /formats</code>,
                            <code>GET /health</code> and <code>GET /me</code>.
                        </p>
                        <p>
                            One route is different: <code>POST /bulk-generate</code> can be called with
                            <strong>no</strong> key at all, but if you <strong>do</strong> send a key with
                            it, that key needs the <code>bulk</code> scope. A zero-scope key sent to
                            <code>/bulk-generate</code> is refused with <code>403 INSUFFICIENT_SCOPE</code>;
                            leave the key off to use it anonymously (anonymous rate limits then apply).
                        </p>
                        <p>
                            For safety, a key can never manage other keys - any <code>/keys*</code> call made
                            with an <code>X-API-Key</code> header is refused with
                            <code>403 API_KEY_MANAGEMENT_FORBIDDEN</code>, even if that key holds every
                            scope. Key creation, listing, rotation, and revocation are session/CSRF only
                            (the account dashboard, or an equivalent signed-in AJAX call).
                        </p>
                        <p class="mb-0">
                            Each plan also caps how many keys an account may hold at once (seeded caps:
                            free 1, pro 5, business 20). The cap counts active keys, so creating another
                            key once you are at the cap returns <code>402 API_KEY_LIMIT_REACHED</code> -
                            <strong>revoke</strong> an existing key, or upgrade your plan, to make room.
                            <strong>Replacing a key does not free a place</strong>: it stays the same key with a
                            new secret. The old secret does not take a place of its own, and neither does a
                            key that has ended.
                        </p>

                        <?php /* ============================================================
                             5. Which mode?
                             ============================================================ */ ?>
                        <h2 id="which-mode" class="h5 mt-4 mb-3">5. Which Mode Should I Use?</h2>
                        <ul class="mb-0">
                            <li><strong>Building a server-side integration, script, or app?</strong> Use an
                                API key (Mode A).</li>
                            <li><strong>Showing QR codes on your own website?</strong> Have your server call the
                                API with your key (Mode A) and send the image to your page. Never put the key in
                                the page itself (anyone can read it), and do not try to show
                                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> pages inside an
                                <code>&lt;iframe&gt;</code> on another website: the site does not allow being shown
                                inside another website's frame, so the browser will refuse it.</li>
                            <li><strong>Just evaluating the API quickly?</strong> Start with anonymous
                                <code>/bulk-generate</code> (Section 2), then move to an API key once you
                                need <code>/generate</code>, <code>/preview</code>, or higher rate limits.</li>
                            <li><strong>Contributing to the <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>
                                web UI itself?</strong> You're already using Mode B (session CSRF) - see
                                <code>_functions/fn_csrf.php</code> and <code>_includes/header.php</code>'s
                                <code>csrfMeta()</code> call in the source tree.</li>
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
