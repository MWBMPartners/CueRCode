<?php
/**
 * ==============================================================================
 * 🔒 CueRCode - Privacy / Data Protection & Cookies Policy Page
 * ==============================================================================
 *
 * Path: public_html/privacy.php
 *
 * Displays the multi-jurisdiction Privacy, Data Protection & Cookies Policy
 * for the CueRCode platform.
 *
 * ⚠️ ============================================================================
 * ⚠️  TEMPLATE — review by qualified legal counsel before production launch.
 * ⚠️ ----------------------------------------------------------------------------
 * ⚠️  The content below is a comprehensive, good-faith template covering the
 * ⚠️  data-protection regimes named in ProjectBrief §12.2 (EU GDPR; UK GDPR +
 * ⚠️  DPA 2018; USA CCPA/CPRA, VCDPA, CPA, CTDPA, UCPA, HIPAA, COPPA; Canada
 * ⚠️  PIPEDA; Brazil LGPD; Australia Privacy Act 1988 + NDB; New Zealand
 * ⚠️  Privacy Act 2020; India DPDP Act; China PIPL/CSL/DSL; Japan APPI; South
 * ⚠️  Korea PIPA; South Africa POPIA). It is NOT legal advice. Placeholders
 * ⚠️  (DPO contact, representative addresses, retention periods, etc.) MUST be
 * ⚠️  completed and the whole document MUST be reviewed and approved by a
 * ⚠️  qualified lawyer in each relevant jurisdiction before going live.
 * ⚠️ ============================================================================
 *
 * @package     CueRCode
 * @subpackage  Legal
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     2.0.0
 * @since       Phase 1
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================

require_once __DIR__ . '/../_includes/bootstrap.php';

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

if (function_exists('getConfig')) {
    $result = getConfig('copyright_holder', 'MWBM Partners Ltd');
    if (isset($result)) {
        $copyrightHolder = $result;
    } else {
        $copyrightHolder = 'MWBM Partners Ltd';
    }
} else {
    $copyrightHolder = 'MWBM Partners Ltd';
}

if (function_exists('getConfig')) {
    $result = getConfig('site_email', 'hello@cuercode.net');
    if (isset($result)) {
        $siteEmail = $result;
    } else {
        $siteEmail = 'hello@cuercode.net';
    }
} else {
    $siteEmail = 'hello@cuercode.net';
}

// 🧹 #129 / #179: how long email records, the error log and visitor details
//    in the activity log are kept - the periods actually in force (a Global
//    Admin can change them), read by the same rule the clean-up uses.
$privacyEmailPeriods = ['retentionDays' => 30, 'givenUpRetentionDays' => 90, 'errorLogRetentionDays' => 90, 'visitorDetailsRetentionDays' => 90, 'abuseReportRetentionDays' => 365, 'unknownCodeReportRetentionDays' => 90];
if (function_exists('emailQueueHousekeepingOptions') && function_exists('getConfig')) {
    $privacyEmailPeriods = emailQueueHousekeepingOptions('getConfig');
}

// 📧 Dedicated privacy / data-protection contact address (falls back to the
//    general site email if a privacy-specific mailbox has not been configured).
if (function_exists('getConfig')) {
    $result = getConfig('privacy_email', $siteEmail);
    if (isset($result)) {
        $privacyEmail = $result;
    } else {
        $privacyEmail = $siteEmail;
    }
} else {
    $privacyEmail = $siteEmail;
}

// 📅 Dynamic copyright year for the footer notice on this page.
$currentYear = date('Y');

// 🤖 #163: the human-check providers in use right now, in order (empty while
//    the check is off), so sections 4.4, 5.1 and 6 always name the right
//    companies. Never a key.
$privacyHumanChecks = [];
if (function_exists('humanCheckProvidersInUse')) {
    $privacyHumanChecks = humanCheckProvidersInUse();
}

// 🛡️ #168: how long a "this destination is harmful" answer is kept (the
//    admin setting the daily dynamic-code job uses).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_url_reputation.php';
// 👁️ #183: the report page link only once that page is shown.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_abuse_reports.php';
$privacyLinkSafetyDays = urlReputationHitsRetentionDays();
// ⌛ #237, decision 0122: when an account never confirmed is emptied (null: not yet).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_record_keeping.php';
$privacyUnconfirmedDays = recordUnconfirmedPrivacyDays();
// 🧹 #193 L4 and decision 0059: how long a checked waiting-list entry and a
//    code's change history are kept (the admin settings the daily job uses).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
$privacyQueueKeepDays     = (int) linkCheckSettings()['queueKeepDays'];
$privacyChangeHistoryDays = dynamicQrChangeHistoryKeepDays();
// 🔗 WP4i (#171, decisions 0022 and 0028): dynamic codes are described as
//    available only while they are switched on (dynamic_qr_enabled).
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
$privacyDynamicOn = dynamicQrMasterSwitchOn();
// 🗓️ #232 (decisions 0108 and 0109): how long codes are kept, as set now.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
$privacyCodeKeeping = codeKeepPrivacyFacts();
// 💾 Decision 0114: backups are mentioned only once their period is known.
$privacyBackupDays  = codeKeepBackupDays();
// 🔐 #232: only what is true now is said about encryption and older codes.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';
$privacyCodeSealing = contentResealPrivacyFacts();
// 🔗 #27 (decisions 0127 to 0133): web-link codes that use a short link are
//    described while they are switched on, and for as long as any was made.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$privacyWebLinks       = webLinkStopPageAvailable();
// 📣 #225 M3: does a report keep the address as it was reported (upgrade 0068)?
$privacyReportedAddress = (linkAddressMode() === 'sealed' && recordColumnReady('tblAbuseReports', 'reportedAddress') === true);
// 🚫 #225: ...and does a suspension block the reported address (upgrade 0071)?
$privacyBlockedAddresses = (recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') === true);
$privacyLinksEncrypted = ($privacyCodeSealing['allEncrypted'] && linkAddressReady());
$privacyVisitorLinks   = (int) linkCheckSettings()['allowanceVisitor'];
$privacyDaysText    = static function (int $days): string {
    if ($days === 1) {
        return '1&nbsp;day';
    }
    return $days . '&nbsp;days';
};

$pageTitle       = 'Privacy & Data Protection Policy';
$pageDescription = 'Privacy, Data Protection & Cookies Policy for ' . $siteName
    . ' - how we collect, use, protect and share data, and your rights under '
    . 'GDPR, UK GDPR, CCPA/CPRA and other global privacy laws.';
$bodyClass       = 'page-legal page-privacy';
$pageCSS         = [];
$pageJS          = [];

// ==============================================================================
// 📄 Render Page
// ==============================================================================

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <?php /* ====================================================================
         🔒 Privacy / Data Protection & Cookies Policy Content
         ⚠️ TEMPLATE — review by qualified legal counsel before production launch.
         ==================================================================== */ ?>
    <section class="py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    <h1 class="h2 fw-bold mb-4">Privacy &amp; Data Protection Policy</h1>
                    <p class="text-body-secondary mb-2">
                        <?php // 📅 Fixed on purpose: change this date ONLY when the wording of this page changes (it used to print today's date) ?>
                        <strong>Last updated:</strong> 25 December 2026
                    </p>
                    <p class="text-body-secondary mb-4">
                        <strong>Applies to:</strong> the
                        <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?> website,
                        QR code generator and API (collectively, &ldquo;the Service&rdquo;).
                    </p>

                    <div class="legal-content">

                        <?php /* ============================================================
                             📑 Contents / on-page navigation
                             ============================================================ */ ?>
                        <nav aria-label="Privacy policy contents" class="mb-4">
                            <h2 class="h5 mt-4 mb-3">Contents</h2>
                            <ul>
                                <li><a href="#intro">1. Who we are &amp; scope</a></li>
                                <li><a href="#data-collected">2. Information we collect</a></li>
                                <li><a href="#purposes">3. Purposes &amp; lawful bases</a></li>
                                <li><a href="#cookies">4. Cookies, localStorage &amp; similar technologies</a></li>
                                <li><a href="#sharing">5. How we share information</a> (including <a href="#human-check">5.1 the human check</a>, <a href="#link-safety">5.2 checking where QR codes with a short link lead</a>, <a href="#abuse-reports">5.3 reports about QR codes with a short link</a> and <a href="#dynamic-scans">5.4 when a QR code with a short link is scanned</a>)</li>
                                <li><a href="#transfers">6. International data transfers</a></li>
                                <li><a href="#retention">7. Data retention</a> (including <a href="#dynamic-codes-deleted">7.2 QR codes with a short link when you erase your account</a>)</li>
                                <li><a href="#security">8. Data security</a></li>
                                <li><a href="#breach">9. Breach notification</a></li>
                                <li><a href="#children">10. Children&rsquo;s data</a></li>
                                <li><a href="#rights">11. Your rights &amp; how to exercise them</a></li>
                                <li><a href="#regional">12. Region-specific disclosures</a></li>
                                <li><a href="#changes">13. Changes to this policy</a></li>
                                <li><a href="#contact">14. Contact &amp; Data Protection Officer</a></li>
                            </ul>
                        </nav>

                        <?php /* ============================================================
                             1. Introduction & scope
                             ============================================================ */ ?>
                        <h2 id="intro" class="h5 mt-4 mb-3">1. Who We Are &amp; Scope</h2>
                        <p>
                            <?php echo htmlspecialchars($copyrightHolder, ENT_QUOTES, 'UTF-8'); ?>
                            (&ldquo;we&rdquo;, &ldquo;us&rdquo;, &ldquo;our&rdquo;) operates
                            <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>
                            (&ldquo;the Service&rdquo;) and acts as the <em>controller</em> (or, where
                            applicable, the <em>business</em>, <em>personal information handler</em> or
                            <em>responsible party</em>) of the personal data described in this policy.
                            This Privacy, Data Protection &amp; Cookies Policy explains what information we
                            collect, why we collect it, the legal bases on which we rely, how we keep it
                            secure, who we share it with, how long we keep it, and the rights available to
                            you depending on where you live.
                        </p>
                        <p>
                            This policy is global in scope and includes region-specific disclosures
                            (Section&nbsp;12) for the European Union (GDPR), the United Kingdom
                            (UK&nbsp;GDPR and the Data Protection Act&nbsp;2018), the United States
                            (CCPA/CPRA, VCDPA, CPA, CTDPA, UCPA, and, where relevant, HIPAA and COPPA),
                            Canada (PIPEDA), Brazil (LGPD), Australia (Privacy Act&nbsp;1988 and the
                            Notifiable Data Breaches scheme), New Zealand (Privacy Act&nbsp;2020), India
                            (Digital Personal Data Protection Act), China (PIPL, the Cybersecurity Law and
                            the Data Security Law), Japan (APPI), South Korea (PIPA) and South Africa
                            (POPIA). Where a specific regional disclosure conflicts with the general
                            sections of this policy, the regional disclosure controls for residents of that
                            region.
                        </p>

                        <?php /* ============================================================
                             2. Information we collect
                             ============================================================ */ ?>
                        <h2 id="data-collected" class="h5 mt-4 mb-3">2. Information We Collect</h2>

                        <h3 class="h6 mt-3 mb-2">2.1 QR Code Content You Provide</h3>
                        <p>
                            When you generate a QR code, we process the content you supply &mdash; for
                            example URLs, free text, contact details (vCard/MeCard), Wi-Fi credentials,
                            email addresses, phone numbers, calendar events, geo-coordinates and payment
                            references &mdash; in order to encode it into the QR code you requested. Some of
                            this content may itself be personal data, and you are responsible for ensuring
                            you have the right to encode any personal data relating to third parties.
                        </p>

                        <h3 class="h6 mt-3 mb-2">2.2 Technical &amp; Usage Data</h3>
                        <p>We automatically collect limited technical information, including:</p>
                        <ul>
                            <li>IP address (truncated/anonymised for analytics where feasible)</li>
                            <li>Browser type, version and language</li>
                            <li>Device and operating-system information</li>
                            <li>Referring page URL and pages visited within the Service</li>
                            <li>Date, time and duration of visits</li>
                            <li>QR code generation patterns (type, output format, customisation choices)</li>
                            <li>Diagnostic and error-log data needed to operate the Service securely</li>
                        </ul>

                        <h3 class="h6 mt-3 mb-2">2.3 Uploaded Content (Logos &amp; Images)</h3>
                        <p>
                            If you upload a custom logo or image to embed in a QR code, the file is
                            processed server-side and may be stored temporarily for the duration of the
                            generation session. We do not retain uploaded images beyond what is necessary
                            to deliver the requested output, unless you hold an account and have chosen to
                            save them.
                        </p>

                        <h3 class="h6 mt-3 mb-2">2.4 Account &amp; API Data</h3>
                        <p>
                            If you create an account or use the API, we process the credentials and
                            identifiers needed to authenticate you (such as your email address, a hashed
                            password and API keys), together with records of your saved QR codes and your
                            API usage for billing, abuse-prevention and support. A code you make while
                            signed in, or with one of your API keys, is recorded against your account
                            (with the key used) even if you do not save it, so that nobody else can
                            download or claim it; these records are included when you download your data.
                            <?php if ($privacyCodeKeeping['active']) { ?>
                            If you choose how long such codes are kept, we store that choice with your account
                            (<a href="#retention-codes">section 7</a>).
                            <?php } ?>
                            When you erase your account, what these codes contain is removed
                            (<a href="#retention-erasure">section 7.1</a>).
                        </p>

                        <h3 class="h6 mt-3 mb-2">2.5 Sensitive / Special-Category Data</h3>
                        <p>
                            The Service is not designed to collect special-category or sensitive personal
                            data (such as health, biometric, racial or ethnic, political, religious, sexual
                            orientation, or precise geolocation data). Please do not encode such data unless
                            you have a lawful basis and the explicit consent (where required) of the
                            individuals concerned. We do not knowingly act as a HIPAA &ldquo;business
                            associate&rdquo; and the Service should not be used to create, receive, maintain
                            or transmit protected health information (PHI) without a separate written
                            agreement with us (see Section&nbsp;12.3).
                        </p>

                        <?php /* ============================================================
                             3. Purposes & lawful bases
                             ============================================================ */ ?>
                        <h2 id="purposes" class="h5 mt-4 mb-3">3. Purposes &amp; Lawful Bases</h2>
                        <p>We process personal data for the following purposes and, under the GDPR/UK&nbsp;GDPR and similar laws, on the following lawful bases:</p>
                        <ul>
                            <li>
                                <strong>To provide the Service</strong> (generate and deliver QR codes,
                                operate accounts and the API) &mdash; performance of a contract, or our
                                legitimate interest in delivering the functionality you request.
                            </li>
                            <li>
                                <strong>To secure and maintain the Service</strong> (abuse detection,
                                rate-limiting, fraud prevention, debugging) &mdash; legitimate interests and
                                compliance with legal obligations.
                            </li>
                            <li>
                                <strong>To produce anonymised, aggregated analytics</strong> and improve the
                                Service &mdash; legitimate interests; analytics cookies are set only with
                                your consent where consent is required.
                            </li>
                            <li>
                                <strong>To communicate with you</strong> (service notices, support
                                responses) &mdash; performance of a contract or legitimate interests.
                            </li>
                            <li>
                                <strong>To comply with law</strong> and respond to lawful requests &mdash;
                                compliance with a legal obligation.
                            </li>
                            <li>
                                <strong>With your consent</strong> &mdash; for any processing that relies on
                                consent (for example non-essential cookies), which you may withdraw at any
                                time.
                            </li>
                        </ul>

                        <?php /* ============================================================
                             4. Cookies & localStorage
                             ============================================================ */ ?>
                        <h2 id="cookies" class="h5 mt-4 mb-3">4. Cookies, localStorage &amp; Similar Technologies</h2>

                        <h3 class="h6 mt-3 mb-2">4.1 Strictly-Necessary Session Cookie</h3>
                        <p>
                            We use a session cookie (<code>CUERCODE_SID</code>) to maintain your session
                            state, including CSRF protection tokens. This cookie is:
                        </p>
                        <ul>
                            <li>HTTP-only (not accessible to JavaScript)</li>
                            <li>SameSite: Lax (cross-site request-forgery protection)</li>
                            <li>Secure (transmitted only over HTTPS when available)</li>
                            <li>Set to expire when you close your browser or after the session timeout</li>
                        </ul>
                        <p>
                            This cookie is strictly necessary for the Service to function and is exempt from
                            consent requirements under the EU ePrivacy rules and equivalent laws.
                        </p>

                        <h3 class="h6 mt-3 mb-2">4.2 localStorage</h3>
                        <p>
                            We use your browser&rsquo;s <code>localStorage</code> to remember preferences
                            such as your colour theme (dark/light mode). This information stays on your
                            device and is not transmitted to our servers.
                        </p>

                        <h3 class="h6 mt-3 mb-2">4.3 Analytics &amp; Optional Cookies</h3>
                        <p>
                            Where we use analytics or other non-essential cookies, we set them only after
                            you have given consent (in regions where consent is required), and you can change
                            or withdraw your choice at any time via your browser settings or any cookie
                            preference control we provide. We honour recognised opt-out signals such as
                            Global Privacy Control (GPC) where required by law.
                        </p>

                        <?php if ($privacyHumanChecks !== []) { ?>
                        <?php /* 🤖 4.4 Cookies set by the human-check provider (#163) */ ?>
                        <h3 class="h6 mt-3 mb-2">4.4 Cookies Set by the Human Check</h3>
                        <p>
                            When you open one of our account forms, the human-check provider described in
                            <a href="#human-check">section 5.1</a> may set its own cookies or similar storage
                            in your browser, which it says are needed for the check to work (for example,
                            Google reCAPTCHA sets a cookie named <code>_GRECAPTCHA</code>). Those are set and
                            controlled by that company, under its own privacy policy, not by us.
                        </p>
                        <?php } ?>

                        <?php /* ============================================================
                             5. How we share information
                             ============================================================ */ ?>
                        <h2 id="sharing" class="h5 mt-4 mb-3">5. How We Share Information</h2>
                        <p>
                            We do not sell your personal data, and we do not &ldquo;share&rdquo; it for
                            cross-context behavioural advertising as those terms are defined under the
                            CCPA/CPRA. We may disclose personal data to:
                        </p>
                        <ul>
                            <li>
                                <strong>Service providers / processors</strong> who host, secure and support
                                the Service under contract and act only on our instructions;
                            </li>
                            <li>
                                <strong>Professional advisers</strong> (legal, accounting, security) bound by
                                confidentiality;
                            </li>
                            <li>
                                <strong>Authorities</strong> where required by law, regulation, legal process
                                or to protect our rights, users or the public; and
                            </li>
                            <li>
                                <strong>Successors</strong> in the event of a merger, acquisition or asset
                                sale, subject to this policy.
                            </li>
                        </ul>

                        <?php /* 🤖 5.1 Human check (#163) - names the providers in use, from the settings */ ?>
                        <h3 id="human-check" class="h6 mt-3 mb-2">5.1 The Human Check on Our Account Forms</h3>
                        <?php if ($privacyHumanChecks !== []) { ?>
                        <p>
                            To stop automated programs creating accounts, guessing passwords or sending
                            unwanted emails, the forms to create an account, sign in, reset a password and
                            ask for a new verification link include a short &ldquo;human check&rdquo;
                            provided by <strong><?php echo htmlspecialchars($privacyHumanChecks[0]['name'], ENT_QUOTES, 'UTF-8'); ?></strong><?php if (count($privacyHumanChecks) > 1) { ?>
                            (or, if it cannot be reached, by <?php
                                $privacyFallbackNames = [];
                                foreach (array_slice($privacyHumanChecks, 1) as $privacyFallback) {
                                    $privacyFallbackNames[] = htmlspecialchars($privacyFallback['name'], ENT_QUOTES, 'UTF-8');
                                }
                                echo implode(' or ', $privacyFallbackNames);
                            ?>)<?php } ?>.
                            When you open one of these forms, your browser loads the check from that
                            company, which receives the technical information a browser normally sends (such
                            as your IP address, browser type and the page address) and may set cookies or
                            similar storage that are strictly necessary for the check. When you send the
                            form, our server sends that company only the one-time answer from the check, so
                            it can confirm it; we do not send it your email address or anything you typed.
                            We use the check on the basis of our legitimate interest in keeping the Service
                            secure. If your browser does not run JavaScript, the forms offer a way to confirm
                            by email instead, which involves no human-check provider. How each company handles
                            the information is described in its privacy policy:
                            <?php foreach ($privacyHumanChecks as $privacyIndex => $privacyProvider) { ?><?php if ($privacyIndex > 0) { ?>, <?php } ?><a href="<?php echo htmlspecialchars($privacyProvider['privacyUrl'], ENT_QUOTES, 'UTF-8'); ?>" rel="noopener"><?php echo htmlspecialchars($privacyProvider['name'], ENT_QUOTES, 'UTF-8'); ?></a><?php } ?>.
                        </p>
                        <?php } else { ?>
                        <p>
                            Our account forms can use a short &ldquo;human check&rdquo; from an outside
                            provider to stop automated programs abusing them. No such check is switched on
                            at the moment, so no information is sent to a human-check provider. If we switch
                            one on, this section will name the provider and link to its privacy policy.
                        </p>
                        <?php } ?>

                        <?php /* 🛡️ 5.2 The link-safety check for dynamic QR codes (#168).
                             Factual wording; the legal review (#38) adds the rest. */ ?>
                        <h3 id="link-safety" class="h6 mt-3 mb-2">5.2 QR Codes With a Short Link: Checking Where They Lead</h3>
                        <p>
                            A dynamic QR code sends the people who scan it on to a web address chosen by the
                            code&rsquo;s owner, and the owner can change that address later. To protect the
                            people who scan our codes, we ask <strong>Google Web Risk</strong>, a service run by
                            Google, whether the address is on Google&rsquo;s lists of known harmful pages
                            (phishing, malware and unwanted software). We ask when a code is made, whenever its
                            address changes or it is switched back on, and once a day while it is in use. We
                            send Google only that web address &mdash; never your email address, your name or
                            anything about the people who scan the code.
                        </p>
                        <p>
                            We make a limited number of these checks each day, and each account may use only part of
                            them. When a check cannot be made at once (that day&rsquo;s checks are used up, or Google
                            is not answering), the new address waits and is checked as soon as possible &mdash; usually
                            within a day, but it can take longer when many addresses are waiting; until then the code
                            keeps its earlier address, or a new code waits before it can be scanned. For members we
                            have chosen to trust, an address is checked at once when it can be; when it cannot (also
                            when only their own share of the day&rsquo;s checks is used up), it is used at once and
                            checked as soon as possible, for a limited number of their addresses at a time and a
                            limited number a day beyond their own share; after that their addresses wait too.
                            While an address waits, we keep it with the code, the account and the time it started
                            waiting. Once it has been checked, we remove the address from the waiting list after
                            <?php echo (int) $privacyQueueKeepDays; ?>&nbsp;days, and straight away if the account has
                            been deleted; that a check was made, how it ended and when is kept. To limit how often a code is changed back and forth, we keep the times its
                            address was changed, and for up to <?php echo (int) $privacyChangeHistoryDays; ?>&nbsp;days a
                            one-way fingerprint of the address it left, never the address itself.
                        </p>
                        <p>
                            If Google lists the address, we refuse it, or we suspend the code (people who scan
                            it then see a neutral page) and tell its owner. If an address of a trusted member that went
                            live before its check is listed after they had already changed the code, the code keeps its
                            newer address; we flag the account for a review by our team (kept with the address, the code
                            and the time until the review, and then no longer than the record below) and tell the member.
                            When a trusted member&rsquo;s addresses are
                            listed several times in a short period, we stop trusting them until our team has looked. We keep a record of each such
                            answer &mdash; the address, the account it belongs to and the time &mdash; for
                            <?php echo (int) $privacyLinkSafetyDays; ?>&nbsp;days. After that, only what the address was
                            listed for, which code it was and the dates stay. How Google handles the
                            information is described in <a href="https://policies.google.com/privacy" rel="noopener">Google&rsquo;s privacy policy</a>.
                        </p>
                        <?php if ($privacyWebLinks) { ?>
                        <p id="link-safety-web-links">
                            <strong>Codes for an ordinary web address</strong> can use a short link too, with or without an
                            account (<a href="#dynamic-scans">section 5.4</a>). We send the web address to Google Web Risk
                            before we make the link, and again regularly while the link works. If Google lists the address, we
                            make no code, or we suspend the link. If the check cannot be made, nothing waits: the code holds the
                            web address itself and has no short link. Codes for anything that is not an ordinary web address,
                            such as Wi-Fi or contact details, never use a short link and are not sent to Google.
                        </p>
                        <?php } ?>

                        <?php /* 📣 5.3 Reports about dynamic QR codes (#169). Factual
                             wording; the legal review (#38) adds the rest. */ ?>
                        <h3 id="abuse-reports" class="h6 mt-3 mb-2">5.3 Reports About QR Codes With a Short Link</h3>
                        <p>
                            Anyone can tell us on our <?php if (abuseReportPageAvailable()) { ?><a href="/report/">report page</a><?php } else { ?>report page (open once dynamic codes are available)<?php } ?> about a QR code with a short QRmy.Link address that leads
                            somewhere harmful. A report holds the code, the kind of harm chosen, what the reporter wrote,
                            and, only if they choose to give it, their email address (stored encrypted). We do not store the
                            reporter&rsquo;s internet address with the report: we keep only two scrambled fingerprints of it
                            (one for the address, one for its wider network), which cannot be turned back into the address
                            without a secret key held only on our server, and are used only to count how many different
                            people reported the same code. As on our other
                            forms, the internet address is also used for a short time to limit how many reports one
                            connection can send.
                        </p>
                        <?php if ($privacyReportedAddress) { ?>
                        <p id="abuse-reports-address">
                            With the report we also keep, encrypted, the web address the code led to at that moment, because
                            the owner of a code can change where it leads. If we do not suspend the code, this address is
                            removed as soon as our team has dealt with the report. If we suspend the code, by hand or
                            automatically, we keep the address until the suspension is lifted, so that our team can look
                            at it again if the owner asks us to reconsider; a suspension has no fixed end. Both are
                            also true when the owner erases their account.<?php if ($privacyBlockedAddresses) { ?>
                            While the code is suspended we also keep a fingerprint of the address, from which the address
                            cannot be read back, so that the address gets no new short link
                            and no new dynamic code.<?php } ?>

                        </p>
                        <?php } ?>
                        <p>
                            Reports are read by our team, through our abuse mailbox and our administration screen. The owner
                            of the reported code is told that it was reported and what kind of harm was chosen, but never who
                            reported it, their email address or what they wrote (a code made without an account has no owner we could tell). We send nothing to the reporter. The
                            reporter&rsquo;s email address, what they wrote and the fingerprints are removed
                            <?php echo (int) $privacyEmailPeriods['abuseReportRetentionDays']; ?>&nbsp;days after the report has
                            been dealt with; a bare record that a report was made is kept. For a report about a code that does
                            not exist on our service, they are removed
                            <?php echo (int) $privacyEmailPeriods['unknownCodeReportRetentionDays']; ?>&nbsp;days after the report
                            arrived, whether or not it has been dealt with.
                        </p>

                        <?php /* 🔗 5.4 When a dynamic QR code is scanned (WP4i, #171). Factual wording
                             only; the legal review (#38) checks it, including Go2My.Link's own
                             privacy wording (not read from here). */ ?>
                        <h3 id="dynamic-scans" class="h6 mt-3 mb-2">5.4 When a QR Code With a Short Link Is Scanned</h3>
                        <?php if (!$privacyDynamicOn) { ?>
                        <p id="dynamic-scans-coming-soon">
                            <strong>Dynamic QR codes are coming soon and cannot be made yet.</strong> This section describes
                            what will happen once they are available.
                        </p>
                        <?php } ?>
                        <p>
                            A dynamic QR code<?php if ($privacyWebLinks) { ?>, and a code for an ordinary web address that uses a short link,<?php } ?> holds a short web address on QRmy.Link. When someone scans it, their device
                            visits that address, which is answered by <strong>Go2My.Link</strong>, our link service; it
                            sends them on to the code&rsquo;s destination and counts the scan. For each scan Go2My.Link records
                            the time, the full internet address of the person&rsquo;s device, the name of their browser and,
                            if there is one, the page they came from. It keeps these records without an end date, so for as
                            long as the link exists. Go2My.Link&rsquo;s own privacy policy says more about how it handles them.
                            CueRCode does not receive any information about the people who scan a code: Go2My.Link tells
                            us only the total number of scans of each code, which we show to the code&rsquo;s owner and
                            keep with the code.
                        </p>
                        <?php if ($privacyWebLinks) { ?>
                        <p id="scans-web-links">
                            The download of a code tells you whether it holds a short link, and which one. If you put such a
                            code where other people scan it, you are asking them to pass through Go2My.Link: say so in your own
                            privacy notice if you have one. To limit how many short links are made without an account
                            (<?php echo (int) $privacyVisitorLinks; ?> a day from one internet address), we keep a scrambled fingerprint of the
                            internet address with the day&rsquo;s count. The fingerprint is different every day and is removed
                            within three days. The internet address itself is not kept for this.
                        </p>
                        <?php } ?>
                        <p>
                            To make and manage the link, we send Go2My.Link the code&rsquo;s destination, its short
                            address and two internal reference numbers of the code &mdash; never the owner&rsquo;s name
                            or email address.
                        </p>

                        <?php /* ============================================================
                             6. International transfers
                             ============================================================ */ ?>
                        <h2 id="transfers" class="h5 mt-4 mb-3">6. International Data Transfers</h2>
                        <p>
                            We may process and store data in countries other than your own. Where we
                            transfer personal data across borders, we rely on appropriate safeguards such as
                            the European Commission&rsquo;s Standard Contractual Clauses (SCCs), the UK
                            International Data Transfer Agreement or Addendum, adequacy decisions, or other
                            legally recognised transfer mechanisms applicable to your region (for example the
                            standard contracts and security assessments required under China&rsquo;s PIPL).
                            You may contact us for details of the safeguards in place.
                        </p>
                        <?php if ($privacyHumanChecks !== []) { ?>
                        <p>
                            The human-check providers named in <a href="#human-check">section 5.1</a> are run by
                            companies based in the United States
                            (<?php
                                $privacyCompanies = [];
                                foreach ($privacyHumanChecks as $privacyProvider) {
                                    $privacyCompanies[] = htmlspecialchars($privacyProvider['company'], ENT_QUOTES, 'UTF-8');
                                }
                                echo implode(', ', $privacyCompanies);
                            ?>), so the technical information your browser sends them may be processed there.
                        </p>
                        <?php } ?>
                        <p>
                            Google Web Risk (<a href="#link-safety">section 5.2</a>) is run by Google LLC in
                            the United States, so the web addresses that we send it may be
                            processed there.
                        </p>

                        <?php /* ============================================================
                             7. Retention
                             ============================================================ */ ?>
                        <h2 id="retention" class="h5 mt-4 mb-3">7. Data Retention</h2>
                        <p>
                            We keep personal data only for as long as necessary for the purposes set out in
                            this policy, after which it is deleted or anonymised:
                        </p>
                        <ul>
                            <?php if ($privacyCodeKeeping['active'] !== true) { ?>
                            <li id="retention-codes">QR codes made without an account, and codes made with an account but not saved, are kept with their pictures and are not yet deleted automatically;</li>
                            <?php } else { ?>
                            <li id="retention-codes">If you make a code without an account, we delete it and its picture <?php if ($privacyCodeKeeping['anonymousDays'] !== null) { ?><?php echo $privacyDaysText($privacyCodeKeeping['anonymousDays']); ?> after you make it<?php } else { ?>after a set time<?php } ?>, unless someone saves it to an account first;</li>
                            <li>If you have an account, codes you save are kept until you delete them or erase your account, and codes you make but do not save are <?php if ($privacyCodeKeeping['accountUntilDeleted']) { ?>kept until you delete them or erase your account<?php } elseif ($privacyCodeKeeping['accountDays'] !== null) { ?>deleted with their pictures <?php echo $privacyDaysText($privacyCodeKeeping['accountDays']); ?> after you make them<?php } else { ?>deleted with their pictures after a set time<?php } ?><?php if ($privacyCodeKeeping['choice'] !== null) { ?>, unless you choose another time. On your account page you can choose <?php echo htmlspecialchars(codeKeepLimitsWords($privacyCodeKeeping['choice']), ENT_QUOTES, 'UTF-8'); ?>, and an app can ask for a time within the same limits for a single code. Your plan can set a different longest time; your account page shows the times that apply to you<?php } ?>. An app can also save a code for a set time only, and it is then deleted when that time has passed. These times apply to codes made from now on: a code keeps the time that was in force when it was made, except that a shorter time for codes made without an account also applies to codes already waiting. <?php if ($privacyCodeSealing['oldCodesDated']) { ?>Codes made before we introduced these times, where we do not know who made them, are deleted after the time for codes made without an account that was in force when we set their date, counted from when they were made, but never less than <?php echo $privacyDaysText(CUERCODE_CODE_OLD_GRACE_DAYS); ?> after we set their date. Later changes to that time do not move it. Other unsaved codes from before then have no set time and are not yet deleted automatically<?php } else { ?>Unsaved codes made before we introduced these times have no set time and are not yet deleted automatically<?php } ?>;</li>
                            <?php } ?>
                            <li id="retention-bare-record">When a code is deleted, by you or because its time has passed, what was in it, its name, its picture and any internet address or browser name stored with it are removed. A bare record remains (an identifying number, the type of code, its output format, which account and API key made it if any, and dates, including when it expired and was deleted), so that we can trace faults. The picture of a dynamic code is kept for as long as the dynamic code uses it;</li>
                            <?php if ($privacyWebLinks) { ?>
                            <li id="retention-web-links">If a code for an ordinary web address uses a short link, the link works until somebody ends it or we take it down, <strong>also after our copy of the code has been deleted</strong>, so that printed copies do not stop working. For as long as it works, we and Go2My.Link keep the short address and the web address it leads to (our copy is encrypted; Go2My.Link&rsquo;s is not, because it has to send people on). You can end the link under Short links on your account page, also when the code itself has been deleted, when you delete the code, by erasing your account, or, for a code made without an account, with the stop code shown when it was made (we keep only a fingerprint of the stop code) on our <a href="/stop-link/">stop page</a>; otherwise, contact us. When a link ends, we point the short address at a page saying the code is not in use, and remove our copy of the web address. There are two exceptions: if somebody has reported the link, we keep its web address (encrypted) until our team has dealt with every report about it, and if our team has suspended the link, we keep it until the suspension is lifted, also when the link was ended by you or by erasing your account. While a link is suspended we also keep a fingerprint of its web address<?php if ($privacyBlockedAddresses) { ?>, and of the address it led to when somebody reported it<?php } ?>, so that a harmful address gets no new short link and no new dynamic code. Your account page does not show the address of a link that has ended; if we still hold it, it is in &ldquo;Download my data&rdquo;. A record that there was a link, with its dates, stays;</li>
                            <?php } ?>
                            <?php if ($privacyBackupDays !== null) { ?>
                            <li id="retention-backups">Codes that have been deleted may remain in our database backups for up to <?php echo $privacyDaysText($privacyBackupDays); ?>, until those backups are themselves deleted;</li>
                            <?php } ?>
                            <li id="retention-account">Account data is kept for the life of your account. When you erase it, your personal details are removed at once, apart from log entries (see below)<?php if ($privacyBackupDays !== null) { ?> and backups<?php } ?>, and only an anonymized record stays (<a href="#retention-erasure">section 7.1</a>);</li>
                            <li id="retention-api-keys">When an API key stops working (because it was not used, was replaced or was revoked), its record is kept: its name, its first characters, its permissions, and dates such as when it was made, last used, stopped, and last tried. We never store the key itself. The name is removed when you erase your account;</li>
                            <li id="retention-second-step">If you turn on the second sign-in step, we keep, for as long as you use it: the secret your authenticator app shares with us (encrypted), and the public key of each passkey (the private part never leaves your device, and we never receive your fingerprint, face or PIN), with the names you gave them and dates; a fingerprint of each recovery code, never the code; and, with each time you sign in, which kind of step you used. The secret is removed when you remove the app, and a recovery code&rsquo;s fingerprint when the code is used or replaced. A record stays that there was an app, with its name and dates, and that there were codes, with dates; the names are removed when you erase your account;</li>
                            <li id="retention-linked-sign-ins">When a linked Google or Microsoft sign-in or a passkey ends (because you unlinked or removed it, turned the second step off, or, for a linked sign-in, your password was reset), the identity we got from the provider, its access tokens and the passkey&rsquo;s key are removed at once. A record is kept: which provider it was, a fingerprint of the identity (which we do not use to recognize you), the name of a passkey, dates, and why it ended. The fingerprint and the name are removed when you erase your account. If you link the same provider again, that record is used for the new link;</li>
                            <li id="retention-app-references">An app can give a code its own short reference, so that it can find the code again. We keep it readable with the code and show it only to the account that made or saved the code. It is removed when the code is deleted, when its time is up and when you erase your account;</li>
                            <li id="retention-repeat-labels">If your app labels a request so that it can safely send it again, we keep a scrambled form of the label, a fingerprint of the request (from which its contents cannot be read back), which code was made and the dates. The fingerprint is removed when the label&rsquo;s time is up, by a scheduled clean-up. Both are removed when you erase your account; the bare record stays;</li>
                            <li id="retention-dynamic-counts">The daily counts of how your dynamic codes were used are kept for as long as your account exists, and after you erase it only against the anonymized record;</li>
                            <?php if ($privacyUnconfirmedDays !== null) { ?>
                            <li id="retention-unconfirmed">If you sign up but never confirm your email address, we remove your email address, your name and your password, apart from log entries (see below)<?php if ($privacyBackupDays !== null) { ?> and backups<?php } ?>, <?php echo $privacyDaysText($privacyUnconfirmedDays); ?> after you signed up, by a scheduled clean-up (up to <?php echo $privacyDaysText(CUERCODE_UNCONFIRMED_LINK_GRACE_DAYS); ?> later while a confirmation or password-reset link we sent you still works). An anonymized record that somebody signed up, with its dates, is kept. You can sign up again at any time;</li>
                            <?php } else { ?>
                            <li id="retention-unconfirmed">If you sign up but never confirm your email address, your details are kept and are not yet removed automatically;</li>
                            <?php } ?>
                            <li id="retention-sessions">The internet address and browser name stored with each time you sign in, and the internet address stored with a request to reset your password, are removed <?php echo (int) $privacyEmailPeriods['visitorDetailsRetentionDays']; ?>&nbsp;days after that sign-in or reset link has ended, by a scheduled clean-up. If you sign in with a link sent by email, the internet address and browser name stored with that request are removed within two days. The record itself, with its dates, is kept;</li>
                            <li id="retention-logs">Our error log, which can include your internet address, the name of your browser and the address of the page you were on (never your email address, and never the code from a one-time link), loses these details, the full message and the account number after <?php echo (int) $privacyEmailPeriods['errorLogRetentionDays']; ?>&nbsp;days (when a fault happened, its short title and the place in our program are kept); the internet address and browser name stored with other entries in our activity log are removed after <?php echo (int) $privacyEmailPeriods['visitorDetailsRetentionDays']; ?>&nbsp;days (the entry itself, saying what happened and when, is kept), by a scheduled clean-up. Our record of changes made by administrators keeps the administrator's internet address;</li>
                            <li id="retention-usage-marks">To limit how often one connection can use our forms and our API, we note each such request with its internet address (for an IPv6 address, only its network part), and, for some forms used without JavaScript, a fingerprint of the email address typed. The internet address is removed within two days, and for those forms the address and the fingerprint within three days, by a scheduled clean-up. A bare mark is kept: what kind of request it was, when, and which API key was used if any;</li>
                            <li id="retention-abuse-reports">The reporter&rsquo;s email address, description and address fingerprints in a report about a QR code (<a href="#abuse-reports">section 5.3</a>) are removed <?php echo (int) $privacyEmailPeriods['abuseReportRetentionDays']; ?>&nbsp;days after the report has been dealt with (for a report about a code that does not exist on our service, <?php echo (int) $privacyEmailPeriods['unknownCodeReportRetentionDays']; ?>&nbsp;days after it arrived), by a scheduled clean-up<?php if ($privacyReportedAddress) { ?>. The web address the code led to when it was reported (encrypted) is removed as soon as the report has been dealt with or, if we have suspended the code, when the suspension is lifted, even if that is later<?php } ?>;</li>
                            <li id="retention-link-safety">The record of a QR code&rsquo;s web address that Google Web Risk listed as harmful (<a href="#link-safety">section 5.2</a>) loses the address and the account after <?php echo (int) $privacyLinkSafetyDays; ?>&nbsp;days, by a scheduled clean-up. A bare record that something harmful was found, for which code and when, is kept;</li>
                            <li id="retention-email">Your email address and name, the subject and any error message are removed from our records of the emails we send you, and the whole text (your email address, the subject and what happened), the internet address and the browser name from the matching entries in our activity log, after <?php echo (int) $privacyEmailPeriods['retentionDays']; ?>&nbsp;days for emails that were sent or deliberately not sent, and after <?php echo (int) $privacyEmailPeriods['givenUpRetentionDays']; ?>&nbsp;days for emails that could not be delivered, by a scheduled clean-up. A bare record is kept: which kind of email it was, whether it was sent, when, and in the activity log the number of the account that was signed in, if any;</li>
                            <li>Records we must keep for legal, tax or accounting reasons are retained for the period required by law.</li>
                        </ul>
                        <p>
                            <em>[TEMPLATE: insert specific retention periods per data category, confirmed by counsel.]</em>
                        </p>

                        <h3 id="retention-erasure" class="h6 mt-3 mb-2">7.1 Retention After Account Erasure &mdash; Anonymization, Not Deletion</h3>
                        <p>
                            When you erase your account (Section&nbsp;11.1 below), we remove your personal
                            identifiers immediately, apart from the text of log entries (see above)<?php if ($privacyBackupDays !== null) { ?> and backups<?php } ?> &mdash; your email address and display name are replaced
                            with a non-reversible placeholder, your password is cleared so the account can
                            never be signed back into, your active sessions, API keys, passkeys and linked sign-in
                            providers all stop working, and your email address is
                            also removed from our email records and activity log entries, and the internet address and
                            browser name are removed from the activity log entries you made or that are about your account, and from
                            the error log entries of your own requests. The records of
                            your past sign-ins, one-time links, API keys, passkeys and linked sign-in providers stay,
                            without the internet addresses, browser names, key names and provider identities that were in them. For every code
                            recorded against your account, saved or not (including ones you had already
                            deleted), we remove what was in it: the content and the details you typed to
                            make it, its name, its design choices and its stored picture file. A bare
                            record remains (an identifying number, the type of code, its output format,
                            which API key was used if any, and dates), linked only to the anonymized
                            account. Codes with a short link that you choose to keep working are covered in
                            <a href="#dynamic-codes-deleted">section 7.2</a>. We do <strong>not</strong>,
                            however, delete the underlying account record outright at that moment. Instead it
                            is <strong>anonymized in place</strong>, so that:
                        </p>
                        <ul>
                            <li>
                                subscription and payment records that must be kept for financial, tax, fraud-
                                prevention or accounting reasons remain intact and correctly linked, satisfying
                                our own legal retention obligations, while carrying no personal identifier of
                                yours beyond an anonymous internal reference; and
                            </li>
                            <li>
                                other records that reference your account (for example shared or exported
                                content, or audit/activity logs) do not become broken or orphaned.
                            </li>
                        </ul>
                        <p>
                            The anonymized record is kept. It names nobody, it is never re-identified,
                            re-activated or restored, and keeping it means that other records do not lose
                            what they refer to. If the law requires a record to be removed, we remove it.
                            <em>[TEMPLATE: counsel to confirm that keeping the anonymized record is
                            sufficient under the law applicable to you.]</em>
                        </p>

                        <?php /* 🔗 7.2 Dynamic QR codes when an account is erased (decision 0050, #184).
                             Factual wording only; the legal review (#38) checks it. */ ?>
                        <h3 id="dynamic-codes-deleted" class="h6 mt-3 mb-2">7.2 QR Codes With a Short Link When You Erase Your Account</h3>
                        <p>
                            If you have dynamic QR codes<?php if ($privacyWebLinks) { ?>, or codes for an ordinary web address that use a short link<?php } ?>, you choose when you erase your account what happens to all of
                            them: switched off straight away (chosen for you unless you pick another option), or kept
                            working for 30&nbsp;days, 90&nbsp;days, 1&nbsp;year or for ever.
                        </p>
                        <ul>
                            <li>
                                A code that is switched off sends the people who scan it to a page saying the code is not
                                in use, and we then remove its destination. If the link service cannot be reached at that
                                moment, we keep trying every minute until the code is switched off.
                            </li>
                            <li>
                                For a code kept working, we keep only what is needed to send people on: its short address
                                and its destination. Its earlier destination, its pictures and the picture style chosen
                                for it (including any logo you uploaded) are removed straight away,
                                and it stays linked only to the anonymized record described in Section&nbsp;7.1. When its
                                time is up it is switched off as above.
                            </li>
                            <li>
                                A kept code can still be reported (<a href="#abuse-reports">section 5.3</a>), we keep
                                checking where it leads (<a href="#link-safety">section 5.2</a>), and we may suspend it.
                                Nobody is emailed about it, because your email address is gone. Nobody can change where it
                                leads.
                            </li>
                            <li>
                                A code we have suspended stays suspended whatever you choose. We keep its destination
                                with the record of the reports or the safety check that led to the suspension.
                            </li>
                            <?php if ($privacyReportedAddress) { ?>
                            <li id="erase-reported-address">
                                When somebody has reported one of your codes, the web address it led to then stays with the
                                report, encrypted, until our team has dealt with the report or, if we have suspended the
                                code, until the suspension is lifted
                                (<a href="#abuse-reports">section 5.3</a>).
                            </li>
                            <?php } ?>
                            <?php if ($privacyWebLinks) { ?>
                            <li id="erase-web-links-reported">
                                When somebody has reported a short link of a code for an ordinary web address and our team
                                has not dealt with that report yet, the link is still switched off if you chose that, but
                                we keep its web address, encrypted, until they have.
                            </li>
                            <?php } ?>
                            <?php if ($privacyWebLinks) { ?>
                            <li id="erase-web-links">
                                When a short link of a code for an ordinary web address is switched off because you erased
                                your account, or had ended before that, we also ask Go2My.Link to erase it, with its whole
                                record of scans. Go2My.Link erases a limited number of links a day, so this can take some
                                days if you have many.
                            </li>
                            <?php } ?>
                        </ul>

                        <?php /* ============================================================
                             8. Security
                             ============================================================ */ ?>
                        <h2 id="security" class="h5 mt-4 mb-3">8. Data Security</h2>
                        <p>We implement appropriate technical and organisational measures, including:</p>
                        <ul>
                            <li>AES-256-GCM encryption for sensitive configuration data</li>
                            <?php if ($privacyCodeSealing['allEncrypted']) { ?>
                            <li id="security-codes">What your codes contain, and their pictures, are encrypted in the database and files our service uses. Our server can decrypt them, for example when you download a code. <?php if ($privacyLinksEncrypted) { ?>The web addresses that our short links lead to are encrypted too, in our own database. The names you give your codes are not encrypted in this way.<?php } else { ?>The names you give your codes, and the web address a dynamic code leads to, are not encrypted in this way.<?php } ?><?php if ($privacyBackupDays !== null) { ?> Backups, which are kept for up to <?php echo $privacyDaysText($privacyBackupDays); ?>, may hold copies from before codes were encrypted<?php } ?></li>
                            <?php } ?>
                            <li>CSRF token protection for all state-changing requests</li>
                            <li>Prepared statements for all database operations (SQL-injection prevention)</li>
                            <li>Input validation and output escaping (cross-site-scripting prevention)</li>
                            <li>Secure session configuration with HTTP-only cookies and HTTPS</li>
                            <li>Access controls, logging and the principle of least privilege</li>
                        </ul>
                        <p>
                            No method of transmission or storage is completely secure; while we strive to
                            protect your data, we cannot guarantee absolute security.
                        </p>

                        <?php /* ============================================================
                             9. Breach notification
                             ============================================================ */ ?>
                        <h2 id="breach" class="h5 mt-4 mb-3">9. Breach Notification</h2>
                        <p>
                            In the event of a personal data breach that is likely to result in a risk to
                            your rights and freedoms, we will notify the relevant supervisory authority and,
                            where required, affected individuals, within the timeframes mandated by
                            applicable law. These include, for example, 72&nbsp;hours to the supervisory
                            authority under the EU/UK&nbsp;GDPR; notification &ldquo;as soon as
                            practicable&rdquo; to the OAIC and affected individuals under Australia&rsquo;s
                            Notifiable Data Breaches scheme; and the specific timelines under LGPD, PIPEDA,
                            POPIA, PIPA, the DPDP Act, PIPL and the various US state laws (which may include
                            notification to state attorneys-general).
                        </p>

                        <?php /* ============================================================
                             10. Children's data
                             ============================================================ */ ?>
                        <h2 id="children" class="h5 mt-4 mb-3">10. Children&rsquo;s Data</h2>
                        <p>
                            The Service is intended for general audiences and is not directed at children. We
                            do not knowingly collect personal data from children below the age of digital
                            consent applicable in their jurisdiction (for example under&nbsp;13 under the US
                            COPPA; between&nbsp;13 and&nbsp;16 under the EU/UK&nbsp;GDPR depending on member
                            state; under&nbsp;18 under India&rsquo;s DPDP Act and under&nbsp;14 under
                            China&rsquo;s PIPL, each of which require verifiable parental consent). If you
                            believe a child has provided us with personal data, please contact us and we will
                            take steps to delete it.
                        </p>

                        <?php /* ============================================================
                             11. Your rights
                             ============================================================ */ ?>
                        <h2 id="rights" class="h5 mt-4 mb-3">11. Your Rights &amp; How to Exercise Them</h2>
                        <p>
                            Depending on where you live, you may have some or all of the following rights in
                            relation to your personal data:
                        </p>
                        <ul>
                            <li><strong>Access</strong> &mdash; obtain confirmation of, and a copy of, the data we hold about you;</li>
                            <li><strong>Rectification / correction</strong> &mdash; have inaccurate or incomplete data corrected;</li>
                            <li><strong>Erasure / deletion</strong> &mdash; have your data deleted (the &ldquo;right to be forgotten&rdquo;);</li>
                            <li><strong>Restriction</strong> &mdash; limit how we process your data in certain circumstances;</li>
                            <li><strong>Objection</strong> &mdash; object to processing based on legitimate interests or to direct marketing;</li>
                            <li><strong>Portability</strong> &mdash; receive your data in a structured, machine-readable format and have it transmitted to another controller;</li>
                            <li><strong>Withdraw consent</strong> &mdash; where processing is based on consent, withdraw it at any time without affecting prior processing;</li>
                            <li><strong>Opt out of sale/sharing &amp; targeted advertising</strong> &mdash; where applicable under US state laws;</li>
                            <li><strong>Non-discrimination</strong> &mdash; not be discriminated against for exercising your rights;</li>
                            <li><strong>Not be subject to solely automated decisions</strong> with legal or similarly significant effects;</li>
                            <li><strong>Lodge a complaint</strong> with a supervisory or regulatory authority, and to nominate (in some regions) an authorised agent or, after death, have a designated person exercise rights on your behalf.</li>
                        </ul>
                        <p>
                            To exercise any of these rights, contact us using the details in
                            Section&nbsp;14. We will verify your identity before responding and will reply
                            within the timeframe required by the law applicable to you (for example one month
                            under the GDPR/UK&nbsp;GDPR, extendable where permitted; 45&nbsp;days under the
                            CCPA/CPRA, extendable by a further 45&nbsp;days). These rights are free to
                            exercise in most cases, subject to limited exceptions for manifestly unfounded or
                            excessive requests.
                        </p>

                        <h3 id="rights-selfservice" class="h6 mt-3 mb-2">11.1 Self-Service Access, Export &amp; Erasure</h3>
                        <p>
                            If you have a CueRCode account, you do not need to email us to access, export or
                            erase your own account data &mdash; two self-service tools are built directly into
                            your account dashboard (<a href="/account/#data-section">Account&nbsp;&rarr;
                            Your&nbsp;data</a>):
                        </p>
                        <ul>
                            <li>
                                <strong>Download my data</strong> (access &amp; portability) &mdash; produces
                                an immediate, complete, machine-readable (JSON) copy of your profile, saved QR
                                codes (including their content), codes you made but have not saved, dynamic QR codes (their short addresses,
                                destinations, state, total scans, the picture style chosen for each, including
                                any logo you uploaded, any change still waiting for its safety
                                check, and any cooling-off), the short links of your codes for ordinary web addresses (where they lead,
                                total scans, and when they were made or ended), any review of your account after an earlier
                                address was found harmful, active sessions, subscription and payment history, linked sign-in
                                providers, and API keys. Secrets such as your password
                                hash, session tokens, SSO access/refresh tokens, and API key secrets are never
                                included. Available to API/developer callers as
                                <code>GET /api/v1/account/export</code> (see our
                                <a href="/api/docs/">API documentation</a>).
                            </li>
                            <li>
                                <strong>Delete my account</strong> (erasure) &mdash; requires re-entering your
                                current password and typing a literal confirmation phrase, because it is
                                irreversible. On confirmation we immediately anonymize your email address and
                                display name, permanently clear your password, sign you out of every device,
                                deactivate every API key, unlink every SSO sign-in provider, remove every
                                saved QR code from your library, and remove the content and stored picture
                                of every code recorded against your account, saved or not &mdash; see
                                Section&nbsp;7.1 above for what is retained (anonymized) afterwards and why. If you have QR codes with a short link, you also
                                choose what happens to them (Section&nbsp;7.2). Available to API/developer callers
                                as <code>POST /api/v1/account/erase</code> (requires your current password and
                                an explicit confirmation flag in the request; the choice about codes with a short link is the
                                optional <code>dynamic_codes</code> field).
                            </li>
                        </ul>
                        <p>
                            If you do not have an account, or you would prefer we action a request on your
                            behalf (for example correction, restriction, or objection), contact us using the
                            details in Section&nbsp;14 instead.
                        </p>

                        <?php /* ============================================================
                             12. Region-specific disclosures
                             ============================================================ */ ?>
                        <h2 id="regional" class="h5 mt-4 mb-3">12. Region-Specific Disclosures</h2>

                        <h3 class="h6 mt-3 mb-2">12.1 European Union &mdash; GDPR</h3>
                        <p>
                            If you are in the EU/EEA, we process your data in accordance with the General
                            Data Protection Regulation (Regulation&nbsp;(EU)&nbsp;2016/679). You have the
                            rights set out in Section&nbsp;11 and the right to lodge a complaint with your
                            local Data Protection Authority. Our lawful bases are described in
                            Section&nbsp;3. Where required, our EU representative under Article&nbsp;27 is:
                            <em>[TEMPLATE: insert EU representative name and address.]</em>
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.2 United Kingdom &mdash; UK GDPR &amp; DPA 2018</h3>
                        <p>
                            If you are in the UK, we process your data under the UK&nbsp;GDPR and the Data
                            Protection Act&nbsp;2018. You have the rights set out in Section&nbsp;11 and the
                            right to complain to the Information Commissioner&rsquo;s Office (ICO) at
                            <a href="https://ico.org.uk/" rel="noopener noreferrer" target="_blank">ico.org.uk</a>.
                            Our UK representative under Article&nbsp;27 (where required) is:
                            <em>[TEMPLATE: insert UK representative name and address.]</em>
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.3 United States</h3>
                        <p>
                            <strong>California (CCPA/CPRA):</strong> California residents have the right to
                            know the categories and specific pieces of personal information we collect, the
                            purposes for collection, and the categories of third parties to whom we disclose
                            it; to request deletion and correction; to opt out of the &ldquo;sale&rdquo; or
                            &ldquo;sharing&rdquo; of personal information and limit use of sensitive personal
                            information; and to be free from discrimination for exercising these rights. We
                            do not sell or share personal information as those terms are defined under the
                            CCPA/CPRA, and we honour Global Privacy Control signals.
                        </p>
                        <p>
                            <strong>Virginia (VCDPA), Colorado (CPA), Connecticut (CTDPA) and Utah (UCPA):</strong>
                            residents of these states have rights to access, correct, delete, and obtain a
                            portable copy of their personal data, and to opt out of targeted advertising, the
                            sale of personal data and certain profiling. Where these states provide an appeal
                            mechanism for refused requests, we will honour it.
                        </p>
                        <p>
                            <strong>HIPAA:</strong> the Service is not a covered entity or, absent a separate
                            written Business Associate Agreement, a business associate, and should not be used
                            to process protected health information (PHI). Do not encode PHI into QR codes
                            using the Service without first entering into an appropriate agreement with us.
                        </p>
                        <p>
                            <strong>COPPA:</strong> the Service is not directed to children under 13 and we do
                            not knowingly collect personal information from them. See Section&nbsp;10.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.4 Canada &mdash; PIPEDA</h3>
                        <p>
                            If you are in Canada, we handle personal information in accordance with the
                            Personal Information Protection and Electronic Documents Act (PIPEDA) and
                            applicable provincial laws. You may access and correct your information and
                            complain to the Office of the Privacy Commissioner of Canada. We obtain consent
                            for collection, use and disclosure as required and limit collection to what is
                            necessary.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.5 Brazil &mdash; LGPD</h3>
                        <p>
                            If you are in Brazil, we process personal data under the Lei Geral de Prote&ccedil;&atilde;o
                            de Dados (LGPD). You have rights to confirmation, access, correction,
                            anonymisation, portability, deletion, information about sharing and the right to
                            withdraw consent, and may complain to the Autoridade Nacional de Prote&ccedil;&atilde;o
                            de Dados (ANPD).
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.6 Australia &mdash; Privacy Act 1988 &amp; NDB</h3>
                        <p>
                            If you are in Australia, we handle personal information in accordance with the
                            Australian Privacy Principles under the Privacy Act&nbsp;1988 and comply with the
                            Notifiable Data Breaches (NDB) scheme. You may access and correct your information
                            and complain to the Office of the Australian Information Commissioner (OAIC).
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.7 New Zealand &mdash; Privacy Act 2020</h3>
                        <p>
                            If you are in New Zealand, we comply with the Information Privacy Principles under
                            the Privacy Act&nbsp;2020, including the notifiable-privacy-breach requirements.
                            You may access and correct your information and complain to the Office of the
                            Privacy Commissioner.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.8 India &mdash; DPDP Act</h3>
                        <p>
                            If you are in India, we process digital personal data in accordance with the
                            Digital Personal Data Protection Act. You have the right to access, correction,
                            erasure and grievance redressal, and we obtain verifiable consent (including
                            verifiable parental consent for children) as required.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.9 China &mdash; PIPL, CSL &amp; DSL</h3>
                        <p>
                            If you are in mainland China, we process personal information in accordance with
                            the Personal Information Protection Law (PIPL), the Cybersecurity Law (CSL) and
                            the Data Security Law (DSL). We obtain separate consent where required, provide
                            mechanisms to access, correct, delete and port your information, and apply the
                            required safeguards (such as standard contracts or security assessments) before
                            any cross-border transfer of personal information out of China.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.10 Japan &mdash; APPI</h3>
                        <p>
                            If you are in Japan, we handle personal information in accordance with the Act on
                            the Protection of Personal Information (APPI), including its rules on the use,
                            disclosure and cross-border transfer of personal information and your rights to
                            request disclosure, correction and cessation of use.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.11 South Korea &mdash; PIPA</h3>
                        <p>
                            If you are in South Korea, we comply with the Personal Information Protection Act
                            (PIPA). You have rights to access, correct, delete and suspend processing of your
                            personal information, and we obtain consent and provide the disclosures required
                            by PIPA, including for cross-border transfers.
                        </p>

                        <h3 class="h6 mt-3 mb-2">12.12 South Africa &mdash; POPIA</h3>
                        <p>
                            If you are in South Africa, we process personal information as a responsible
                            party under the Protection of Personal Information Act (POPIA). You have rights to
                            access, correct and delete your information and to object to processing, and may
                            complain to the Information Regulator.
                        </p>

                        <?php /* ============================================================
                             13. Changes
                             ============================================================ */ ?>
                        <h2 id="changes" class="h5 mt-4 mb-3">13. Changes to This Policy</h2>
                        <p>
                            We may update this policy from time to time. Material changes will be highlighted
                            on this page with an updated revision date, and where required by law we will seek
                            your consent or provide advance notice.
                        </p>

                        <?php /* ============================================================
                             14. Contact & DPO
                             ============================================================ */ ?>
                        <h2 id="contact" class="h5 mt-4 mb-3">14. Contact &amp; Data Protection Officer</h2>
                        <p>
                            For privacy enquiries or to exercise your rights, contact our Data Protection
                            Officer / privacy team at
                            <a href="mailto:<?php echo htmlspecialchars($privacyEmail, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($privacyEmail, ENT_QUOTES, 'UTF-8'); ?>
                            </a>.
                        </p>
                        <p>
                            <strong>Controller:</strong>
                            <?php echo htmlspecialchars($copyrightHolder, ENT_QUOTES, 'UTF-8'); ?>.
                            <em>[TEMPLATE: insert registered office address, company number, and the
                            postal/contact details and identity of the Data Protection Officer and any
                            regional representatives.]</em>
                        </p>

                        <p class="text-body-secondary mt-4">
                            &copy; <?php echo htmlspecialchars($currentYear, ENT_QUOTES, 'UTF-8'); ?>
                            <?php echo htmlspecialchars($copyrightHolder, ENT_QUOTES, 'UTF-8'); ?>.
                            All rights reserved.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
