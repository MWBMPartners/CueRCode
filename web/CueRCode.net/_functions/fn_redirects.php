<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - Dynamic Redirect: Pure Core (Epic E1a, #27/#71/#33)
 * ==============================================================================
 *
 * Path: _functions/fn_redirects.php
 *
 * Stage **S0** of the dynamic-redirect / dual-function QR design
 * (`.dev-team/dynamic_dualfn_design.md`). Everything in this file is a PURE,
 * DB-independent, fully unit-testable function - no `dbQuery()` call, no I/O,
 * no network access anywhere below. This is deliberate: the destination
 * validator is the single most security-critical piece of the whole redirect
 * layer (it is the entire open-redirect/SSRF defence, since the future public
 * `/r/{uuid}` route - Stage S2, NOT built yet - will only ever emit a
 * `Location` header sourced from a value THIS function already approved), so
 * it must be exhaustively testable without a database or a live host.
 *
 * 🔗 Since WP4c (#166) dynamic codes run on Go2My.Link (decision 0027), not
 * a CueRCode /r/ route, and the rules for making, changing and drawing them
 * are here too (the section "Dynamic codes on Go2My.Link: the pure rules"
 * at the end). Still pure: the database work is fn_api_redirects.php.
 *
 * Functions in this file:
 *   - validateRedirectDestination() - the destination allowlist validator
 *     (scheme, userinfo, private/loopback IP literals, self-referential
 *     loops, IDN normalisation, length/control-char guards)
 *   - isValidRedirectUuid()         - UUID v4 shape check for a redirectUUID
 *   - redirectIsWritableBy()        - ownership predicate (mirrors
 *                                     fn_api_qrcodes.php's qrCodeIsWritableBy())
 *   - evaluateDynamicCodeQuota()    - pure quota decision (mirrors
 *                                     fn_features.php's evaluateCreditSpend())
 *   - cuercodeIpInCidr()            - small IPv4/IPv6 CIDR-membership helper
 *     backing the private/loopback/link-local/reserved IP-literal rejection
 *   - dynamicQr*()                  - WP4c (#166): which codes may be drawn,
 *     who may change them, the change planner, the tidy step's choice, the
 *     member answers for Go2My.Link failures, the drawing permission and
 *     the one link-safety hook (dynamicQrCheckDestinationSafety(), #168 -
 *     the only function here that is not pure: it asks the provider through
 *     fn_url_reputation.php, loaded when it is first called)
 *
 * @package     CueRCode
 * @subpackage  Redirects
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 4 (Epic E1a Stage S0, #27/#71/#33)
 * @see         _functions/fn_api_redirects.php  - the DB-touching S1 handlers that call these pure helpers
 * @see         _functions/fn_qr_payloads.php    - buildPayload_dynamic_url(), the S0 payload builder
 * @see         _functions/fn_api_qrcodes.php    - qrCodeIsWritableBy(), the sibling ownership predicate this mirrors
 * @see         .dev-team/dynamic_dualfn_design.md §1.4 - the full destination-validator spec this implements
 * @see         https://www.php.net/manual/en/function.filter-var.php
 * @see         https://www.php.net/manual/en/function.parse-url.php
 * @see         https://www.php.net/manual/en/function.inet-pton.php
 * @see         https://www.php.net/manual/en/function.idn-to-ascii.php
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
// 🔧 Constants
// ==============================================================================

/**
 * @var string UUID v4 format regex for a tblQRRedirects.redirectUUID - the
 * SAME shape as fn_api_qrcodes.php's CUERCODE_QR_UUID_REGEX, but its own,
 * distinctly-named constant: a redirectUUID and a qrUUID are deliberately
 * different identifier namespaces (see the design doc §1.1 - a redirect
 * resource outlives the rendered image it names), so this file never assumes
 * fn_api_qrcodes.php happens to be loaded.
 */
if (!defined('CUERCODE_REDIRECT_UUID_REGEX')) {
    define('CUERCODE_REDIRECT_UUID_REGEX', '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i');
}

/** @var int Maximum destination URL length (matches tblQRRedirects.destinationURL VARCHAR(2048)). */
if (!defined('CUERCODE_REDIRECT_DESTINATION_MAX_LEN')) {
    define('CUERCODE_REDIRECT_DESTINATION_MAX_LEN', 2048);
}

/**
 * @var array Default self-referential host list for open-redirect-loop
 * rejection (design §1.4-e) - a destination host matching one of these WITH a
 * path starting `/r/` would create a redirect chain back into this platform's
 * own redirect layer (or a nested-laundering chain across the three product
 * domains). Callers may override via $opts['self_hosts'] for testability.
 */
if (!defined('CUERCODE_REDIRECT_SELF_HOSTS')) {
    define('CUERCODE_REDIRECT_SELF_HOSTS', ['cuercode.net', 'cuercode.me', 'qrmy.link']);
}

/**
 * @var array Short-link addresses (WP4c, #166; plan section 0.7). A dynamic
 * code's destination may never be on one of these, or on any address under
 * them (alpha.qrmy.link, www.g2my.link, ...), whatever the path: every path
 * there is itself a short link, so the code would send people on to another
 * short link (a chain that hides where it really goes, and could loop).
 * QRmy.Link is CueRCode's own; go2my.link, g2my.link and lnks.page are
 * Go2My.Link's (decision 0027). Callers may replace the list through
 * $opts['short_link_hosts'] (tests).
 */
if (!defined('CUERCODE_REDIRECT_SHORT_LINK_HOSTS')) {
    define('CUERCODE_REDIRECT_SHORT_LINK_HOSTS', ['qrmy.link', 'go2my.link', 'g2my.link', 'lnks.page']);
}

/**
 * @var string Decision 0049 (eighth-round review, Low 2, #183): the starting
 * list of OTHER companies' short-link services and "redirect" addresses a
 * destination may not be on - a short link there hides where it really goes,
 * so the link-safety check would only ever see the first hop. The Global
 * Admin setting dynamic_refused_link_hosts (seeded with exactly this text by
 * upgrade 0009, editable on /admin/settings/) is what is used; this is the
 * fallback while that row is missing or cannot be read. An entry is a
 * website name (the name itself and every name under it) or name/path (only
 * that path and below it, for "redirect" pages on big sites, such as
 * google.com/url). The server never visits a destination to follow it
 * (decision 0049 rules that out). Round-ten review, Low 3 (#186): the last
 * three entries (j.mp, Facebook's link redirect, and Google's redirect page
 * in every country, the "name.*" form) are added to a saved list by upgrade
 * 0012, so this text is exactly the 0009 seed plus those three.
 */
if (!defined('CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS')) {
    define('CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS', 'bit.ly, bitly.com, bit.do, t.co, tinyurl.com, tiny.cc, tiny.one, t.ly, is.gd, v.gd, ow.ly, buff.ly, goo.gl, cutt.ly, rb.gy, rebrand.ly, shorturl.at, short.gy, s.id, lnkd.in, trib.al, dlvr.it, ift.tt, bl.ink, qrco.de, surl.li, clck.ru, u.to, adf.ly, shorte.st, ouo.io, google.com/url, youtube.com/redirect, linkedin.com/redir, l.facebook.com, lm.facebook.com, l.instagram.com, out.reddit.com, away.vk.com, t.umblr.com, href.li, slack-redir.net, safelinks.protection.outlook.com, urldefense.com, urldefense.proofpoint.com, j.mp, facebook.com/l.php, google.*/url');
}

/**
 * @var array Name endings a destination (and an admin's discovery or site
 * address, adminSettingsRefusedHostSuffixes()) may never have (round-seven
 * review, Low 2, #182; final review N-3): names that only ever point inside
 * a network (localhost, local, internal, localdomain, home.arpa) and
 * services that turn an address written into the name into that address
 * (nip.io, sslip.io, xip.io: 10.0.0.1.nip.io means 10.0.0.1). Lower case,
 * without the leading dot; the name itself and every name under it match.
 */
if (!defined('CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES')) {
    define('CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES', ['localhost', 'local', 'internal', 'localdomain', 'home.arpa', 'nip.io', 'sslip.io', 'xip.io']);
}

/** @var string The page a switched-off code points at (lead choice L2; WP4f completes the page). */
if (!defined('CUERCODE_DYNAMIC_QR_UNAVAILABLE_PATH')) {
    define('CUERCODE_DYNAMIC_QR_UNAVAILABLE_PATH', '/unavailable/');
}

/**
 * @var array Round-nine review, Medium 1: the reasons a HELD ("unconfirmed")
 * code may have whose Go2My.Link link was still PROVED ours (its QR id was
 * checked first; only the domain, or the link being switched on, could not
 * be confirmed). Every other held reason - link_not_proven, code_mismatch,
 * already_linked, code_not_kept, or an answer that was lost - means the link
 * under that short code may be someone else's, so CueRCode never sends it a
 * change (dynamicQrRemoteLinkIsOurs()).
 */
if (!defined('CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS')) {
    define('CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS', ['domain_unconfirmed', 'wrong_short_domain', 'link_switched_off']);
}

/** @var string The only syncState whose code may ever be drawn, downloaded or changed (fn_go2mylink.php go2mylinkSyncStateFor()). */
if (!defined('CUERCODE_DYNAMIC_QR_STATE_ACTIVE')) {
    define('CUERCODE_DYNAMIC_QR_STATE_ACTIVE', 'active');
}

/**
 * @var array CIDR ranges (IPv4 + IPv6) a destination host that is an IP
 * LITERAL must never fall within - loopback, RFC1918/ULA private space,
 * link-local, documentation/benchmark test ranges, multicast, and reserved
 * blocks (design §1.4-d). Deliberately hand-maintained rather than relying
 * solely on PHP's FILTER_FLAG_NO_PRIV_RANGE/FILTER_FLAG_NO_RES_RANGE, which
 * the design doc notes "miss some v6 cases" - this list is checked via
 * cuercodeIpInCidr() below, which is exact bitwise CIDR arithmetic, not a
 * regex guess. The IPv4-mapped IPv6 range (::ffff:0:0/96) is included as
 * defence-in-depth so a private v4 address cannot sneak through disguised as
 * an IPv6-shaped host.
 */
if (!defined('CUERCODE_REDIRECT_DISALLOWED_IP_RANGES')) {
    define('CUERCODE_REDIRECT_DISALLOWED_IP_RANGES', [
        // 🌐 IPv4
        '0.0.0.0/8',            // "this" network
        '10.0.0.0/8',           // RFC1918 private
        '100.64.0.0/10',        // carrier-grade NAT (RFC6598)
        '127.0.0.0/8',          // loopback
        '169.254.0.0/16',       // link-local
        '172.16.0.0/12',        // RFC1918 private
        '192.0.0.0/24',         // IETF protocol assignments
        '192.0.2.0/24',         // TEST-NET-1 (documentation)
        '192.168.0.0/16',       // RFC1918 private
        '198.18.0.0/15',        // benchmark testing
        '198.51.100.0/24',      // TEST-NET-2 (documentation)
        '203.0.113.0/24',       // TEST-NET-3 (documentation)
        '224.0.0.0/4',          // multicast
        '240.0.0.0/4',          // reserved
        '255.255.255.255/32',   // limited broadcast
        // 🌐 IPv6
        '::/128',                // unspecified address
        '::1/128',                // loopback
        '::ffff:0:0/96',         // IPv4-mapped IPv6 (defence-in-depth vs. a hidden private v4)
        '64:ff9b::/96',           // NAT64 well-known prefix
        '100::/64',               // discard-only address block
        '2001:db8::/32',          // documentation
        'fc00::/7',               // unique local addresses (private, RFC4193)
        'fe80::/10',              // link-local
        'ff00::/8',               // multicast
    ]);
}

// ==============================================================================
// 🧮 Pure helpers (no DB, no I/O) - unit-testable in isolation
// ==============================================================================

// ------------------------------------------------------------------------
// 🆔 isValidRedirectUuid() - UUID v4 shape check for a redirectUUID
// ------------------------------------------------------------------------

/**
 * 🆔 Validate that a string is a well-formed UUID v4 (a tblQRRedirects.redirectUUID).
 *
 * @param string $uuid The candidate UUID string.
 *
 * @return bool True if it matches the UUID v4 shape.
 */
function isValidRedirectUuid(string $uuid): bool
{
    return preg_match(CUERCODE_REDIRECT_UUID_REGEX, $uuid) === 1;
}

// ------------------------------------------------------------------------
// 🔢 cuercodeIpInCidr() - Exact IPv4/IPv6 CIDR-membership test
// ------------------------------------------------------------------------

/**
 * 🔢 Is a given IP address within a given CIDR range?
 *
 * Uses inet_pton() to get the raw binary address form (4 bytes for IPv4, 16
 * for IPv6) and then compares the address against the subnet byte-by-byte
 * (whole bytes) plus a masked partial-byte comparison for the remaining bits
 * - exact bitwise arithmetic, never a string-prefix guess, so it is correct
 * for both address families and every prefix length.
 *
 * @param string $ip   The IP address to test (no brackets, e.g. "10.0.0.5" or "fe80::1").
 * @param string $cidr A CIDR range, e.g. "10.0.0.0/8" or "fe80::/10".
 *
 * @return bool True if $ip falls within $cidr; false if it does not, or if
 *              either input is malformed, or the two are different address
 *              families (an IPv4 address is never "in" an IPv6 CIDR or vice
 *              versa - inet_pton() produces different-length binary strings
 *              for the two families, and a length mismatch is treated as a
 *              definitive non-match rather than an error).
 *
 * @see https://www.php.net/manual/en/function.inet-pton.php
 */
function cuercodeIpInCidr(string $ip, string $cidr): bool
{
    $cidrParts = explode('/', $cidr, 2);

    if (count($cidrParts) !== 2) {
        return false;
    }

    $subnet       = $cidrParts[0];
    $prefixLength = (int) $cidrParts[1];

    // 🔕 @-suppressed: inet_pton() emits an E_WARNING for a malformed address,
    // which this function converts into a clean false return instead.
    $ipBinary     = @inet_pton($ip);
    $subnetBinary = @inet_pton($subnet);

    if ($ipBinary === false || $subnetBinary === false) {
        return false;
    }

    // 📌 Different address families (4-byte IPv4 vs. 16-byte IPv6) never match.
    if (strlen($ipBinary) !== strlen($subnetBinary)) {
        return false;
    }

    $addressLengthBytes = strlen($ipBinary);

    if ($prefixLength < 0 || $prefixLength > ($addressLengthBytes * 8)) {
        return false;
    }

    $fullBytesToCompare = intdiv($prefixLength, 8);
    $remainderBits      = $prefixLength % 8;

    // 📌 Compare every WHOLE byte covered by the prefix.
    if ($fullBytesToCompare > 0
        && substr($ipBinary, 0, $fullBytesToCompare) !== substr($subnetBinary, 0, $fullBytesToCompare)
    ) {
        return false;
    }

    // 📌 Compare the remaining PARTIAL byte (if the prefix does not end on a
    // byte boundary) using a bitmask covering only the leading $remainderBits.
    if ($remainderBits > 0) {
        $mask = (~(0xFF >> $remainderBits)) & 0xFF;

        $ipByte     = ord($ipBinary[$fullBytesToCompare]);
        $subnetByte = ord($subnetBinary[$fullBytesToCompare]);

        if (($ipByte & $mask) !== ($subnetByte & $mask)) {
            return false;
        }
    }

    return true;
}

// ------------------------------------------------------------------------
// 🎯 validateRedirectDestination() - The destination allowlist validator
// ------------------------------------------------------------------------

/**
 * 🎯 Validate a caller-supplied dynamic-redirect destination URL.
 *
 * The single security-critical function this whole redirect layer rests on
 * (design doc §1.4): an ALLOWLIST (never a denylist) that a destination must
 * satisfy before it is ever written to `tblQRRedirects.destinationURL`. Every
 * rejection is FAIL-CLOSED - an unrecognised scheme, a malformed URL, or an
 * ambiguous edge case is always rejected, never silently accepted.
 *
 * Ordered checks (mirrors the design doc's own lettering, with one
 * deliberate re-ordering explained inline below):
 *   a. Length ≤ 2048, no control characters/CR/LF (Location-header-injection
 *      belt-and-braces, even though the header this ultimately feeds is
 *      always built from this validated/normalised value alone).
 *   b. Must parse as a URL with a scheme + host. Scheme ALLOWLIST: `https`
 *      only by default; `http` accepted only when `$opts['allow_http']`
 *      is explicitly true (mirrors LAUNCH_DECISIONS.md O-2's
 *      `redirect_allow_http` setting - this function itself never reads
 *      tblSettings, staying pure/DB-independent; a caller wires that
 *      setting through via $opts).
 *   c. Userinfo (`user:pass@host`) is rejected outright (phishing/URL-
 *      spoofing obfuscation).
 *   c2. The website name and port are used exactly as typed, or refused
 *      (round-seven review, Medium 1, #182).
 *   c3. One trailing dot is removed before any host comparison; an empty
 *      name part is refused (round-seven review, Low 1).
 *   d. If the host is an IP literal (v4 or v6), it must NOT fall within any
 *      loopback/private/link-local/reserved range (see
 *      CUERCODE_REDIRECT_DISALLOWED_IP_RANGES above) - this is the
 *      structural SSRF defence: even though nothing in S0/S1 ever FETCHES a
 *      destination server-side, validating now means a future fetch-side
 *      feature (URL-reputation checks, link previews) inherits this
 *      protection for free rather than needing to "remember" to add it.
 *   f. Non-ASCII ("internationalised") hostnames are normalised to their
 *      Punycode/ASCII form via idn_to_ascii() when the intl extension is
 *      available; otherwise the destination is rejected outright
 *      (fail-closed beats a half-working IDN implementation on shared
 *      hosting - homograph-phishing is a real risk here).
 *      ⚠️ DELIBERATE RE-ORDERING vs. the design doc's own step lettering:
 *      this happens BEFORE step (e) below, not after. PHP's
 *      FILTER_VALIDATE_URL (used for the final well-formedness check)
 *      rejects a raw non-ASCII hostname outright, so IDN normalisation must
 *      run before that final check - and, as a consequence, before the
 *      self-referential-host string comparison in (e), which compares
 *      against a plain-ASCII list and would otherwise silently never match
 *      a Punycode-equivalent host.
 *   d2. A website name must look public: not written as a number (its last
 *      part all digits or 0x...), at least two parts, and not ending in a
 *      name that only works inside a network (round-seven review, Low 2).
 *   b3. After the website name only RFC 3986 characters and %XX codes
 *      (eighth-round review, Medium 4, #183).
 *   e. Self-referential targets are rejected: a destination host matching
 *      cuercode.net / cuercode.me / qrmy.link (or a "www." prefix of any of
 *      them) WITH a path starting `/r/` would create a redirect loop or a
 *      nested-laundering chain back into this platform's own redirect layer.
 *   g. (Reputation-provider check) - a SEAM for a later stage, not
 *      implemented here; see the design doc §2.3. This function has no
 *      network access by design, so it can never itself perform one.
 *
 * @param string $url  The candidate destination URL, exactly as supplied by
 *                      the caller (untrimmed input is fine - this function
 *                      trims it itself).
 * @param array  $opts Optional overrides, ALL with safe defaults so a normal
 *                      call needs none of them:
 *                        - 'allow_http'  (bool)  Accept `http://` in addition
 *                          to `https://`. Default false (https-only).
 *                        - 'self_hosts'  (array) Override the self-
 *                          referential host list. Default
 *                          CUERCODE_REDIRECT_SELF_HOSTS.
 *                        - 'short_link_hosts' (array) Replace the short-link
 *                          host list (tests). Default
 *                          CUERCODE_REDIRECT_SHORT_LINK_HOSTS.
 *                        - 'extra_short_link_hosts' (array) Hosts ADDED to
 *                          that list (the configured short-link address).
 *
 * @return array{valid: bool, normalized: string, error: ?string} `normalized`
 *         is the canonicalised (lower-cased scheme/host, Punycode host) form
 *         of the destination when valid, or an empty string when not.
 *         `error` is a human-readable rejection reason, or null when valid.
 *
 * @see https://www.php.net/manual/en/function.filter-var.php
 * @see https://www.php.net/manual/en/function.parse-url.php
 * @see https://www.php.net/manual/en/function.idn-to-ascii.php
 */
function validateRedirectDestination(string $url, array $opts = []): array
{
    $invalid = static function (string $error): array {
        return ['valid' => false, 'normalized' => '', 'error' => $error];
    };

    // ==================================================================
    // 🔧 Resolve options with safe defaults.
    // ==================================================================
    if (isset($opts['allow_http'])) {
        $allowHttp = (bool) $opts['allow_http'];
    } else {
        $allowHttp = false;
    }

    if (isset($opts['self_hosts']) && is_array($opts['self_hosts'])) {
        $selfHosts = $opts['self_hosts'];
    } else {
        $selfHosts = CUERCODE_REDIRECT_SELF_HOSTS;
    }

    if (isset($opts['short_link_hosts']) && is_array($opts['short_link_hosts'])) {
        $shortLinkHosts = $opts['short_link_hosts'];
    } else {
        $shortLinkHosts = CUERCODE_REDIRECT_SHORT_LINK_HOSTS;
    }

    // 🔗 Round-seven review, Info 8 (#182): the short-link address this site
    //    prints (dynamic_redirect_base_url) may be another host; the callers
    //    add it here so it is refused as well.
    //    Decision 0049 (#183 Low 2): the callers also add the refused
    //    short-link services, each a website name or name/path.
    if (isset($opts['extra_short_link_hosts']) && is_array($opts['extra_short_link_hosts'])) {
        foreach ($opts['extra_short_link_hosts'] as $extraShortLinkHost) {
            if (is_string($extraShortLinkHost) && $extraShortLinkHost !== '') {
                $shortLinkHosts[] = $extraShortLinkHost;
            }
        }
    }

    // ==================================================================
    // a. Length + control-character guard (on the RAW input, before any
    //    trimming - a control character must never be silently trimmed away
    //    and forgotten about).
    // ==================================================================
    if ($url === '') {
        return $invalid('Type the web address people should be sent to.');
    }

    if (strlen($url) > CUERCODE_REDIRECT_DESTINATION_MAX_LEN) {
        return $invalid('This web address is too long: at most ' . CUERCODE_REDIRECT_DESTINATION_MAX_LEN . ' characters.');
    }

    // 🔐 Control characters (incl. CR/LF) anywhere in the raw string - a
    // belt-and-braces Location-header-injection guard, even though the
    // header is always built from the NORMALISED value this function
    // returns, never from raw caller input.
    if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
        return $invalid('This web address contains hidden characters (such as a line break). Type or paste it again.');
    }

    $trimmedUrl = trim($url);

    if ($trimmedUrl === '') {
        return $invalid('Type the web address people should be sent to.');
    }

    // ==================================================================
    // b (part 1). Parse the URL and confirm scheme + host are present.
    // ==================================================================
    $parts = parse_url($trimmedUrl);

    if ($parts === false || !isset($parts['scheme']) || !isset($parts['host']) || $parts['host'] === '') {
        return $invalid('This is not a full web address. Start it with https:// and the website name, for example https://example.com/page.');
    }

    $scheme = strtolower($parts['scheme']);

    $allowedSchemes = ['https'];
    if ($allowHttp) {
        $allowedSchemes[] = 'http';
    }

    if (!in_array($scheme, $allowedSchemes, true)) {
        $schemeNote = 'https://';
        if ($allowHttp) {
            $schemeNote = 'https:// (or http://)';
        }
        // 🗣️ #209 L11: plain words, no "scheme".
        return $invalid('Only web addresses starting with ' . $schemeNote . ' can be used.');
    }

    // ==================================================================
    // c. Reject userinfo (user:pass@host) - a classic phishing/URL-spoofing
    //    obfuscation technique.
    // ==================================================================
    if (isset($parts['user']) || isset($parts['pass'])) {
        return $invalid('This web address has a user name or password in it (something before an @ sign), which is not allowed: it is a common trick to hide where a link really goes.');
    }

    // ==================================================================
    // c2. (Round-seven review, Medium 1, #182) The website name and port
    //     are used EXACTLY as typed, or the address is refused - never
    //     "repaired". parse_url() quietly reads "ex.com:8ä0" as port 8, and
    //     a space in a website name would otherwise be joined up, so the
    //     typed text between "://" and the first / ? # or \ must be the
    //     host parse_url() found, plus an optional port of digits only.
    // ==================================================================
    $authorityMatch = [];
    if (preg_match('~^[A-Za-z][A-Za-z0-9+.\-]*://([^/?#\\\\]*)~', $trimmedUrl, $authorityMatch) !== 1) {
        return $invalid('This is not a full web address. Start it with https:// and the website name, for example https://example.com/page.');
    }
    $authority = $authorityMatch[1];

    if (str_contains($authority, ' ')) {
        return $invalid('Destination website name contains a space, which is not allowed. Check the address and type it again.');
    }

    $authorityParts = [];
    if (preg_match('~^(\[[^\]]*\]|[^:\[\]]*)(?::(.*))?$~s', $authority, $authorityParts) !== 1) {
        return $invalid('Destination website name or port could not be read exactly. Check the address and type it again.');
    }
    if (isset($authorityParts[2]) && preg_match('/^[0-9]{1,5}$/D', $authorityParts[2]) !== 1) {
        return $invalid('Destination port must be a number. Check the address and type it again.');
    }
    if ($authorityParts[1] !== $parts['host']) {
        return $invalid('Destination website name could not be read exactly. Check the address and type it again.');
    }

    $host = $parts['host'];

    // ==================================================================
    // c3. (Round-seven review, Low 1 and Low 2, #182) ONE trailing dot is
    //     removed before any other host check: "qrmy.link." and
    //     "169.254.169.254." are the same places to a browser as
    //     "qrmy.link" and "169.254.169.254", and the exact comparisons in
    //     d, e and e2 below must see them that way. The stored form has no
    //     trailing dot. A name with an empty part ("a..b", ".a", "a..")
    //     is refused.
    // ==================================================================
    if (str_ends_with($host, '.') && !str_starts_with($host, '[')) {
        $host = substr($host, 0, -1);
    }
    if ($host === '' || str_starts_with($host, '.') || str_contains($host, '..')) {
        return $invalid('Destination website name is not a proper name (it has an empty part). Check the address and type it again.');
    }

    // ==================================================================
    // d. If the host is an IP literal, reject loopback/private/link-local/
    //    reserved ranges (structural SSRF defence - see the docblock above).
    //
    // ⚠️ PHP's parse_url() preserves the square brackets around a bracketed
    // IPv6 host verbatim (e.g. "https://[::1]/" -> host === "[::1]", NOT
    // "::1") - unlike some other URL-parsing libraries. filter_var($host,
    // FILTER_VALIDATE_IP) would therefore never recognise a bracketed IPv6
    // literal as an IP at all, silently falling through to the hostname
    // branch below and skipping the private/loopback check entirely - so
    // the brackets are stripped here ONLY for the IP-literal test, and
    // re-attached afterwards if this host does turn out to be an IPv6
    // literal (both for the disallow-range check, which needs the bare
    // address, and for the final reconstructed URL, which needs the
    // brackets back - a bare IPv6 address without brackets is not valid
    // URL syntax).
    // ==================================================================
    $isBracketedIpv6Literal = str_starts_with($host, '[') && str_ends_with($host, ']') && strlen($host) > 2;

    if ($isBracketedIpv6Literal) {
        $hostForIpCheck = substr($host, 1, -1);
    } else {
        $hostForIpCheck = $host;
    }

    if (filter_var($hostForIpCheck, FILTER_VALIDATE_IP) !== false) {
        foreach (CUERCODE_REDIRECT_DISALLOWED_IP_RANGES as $disallowedRange) {
            if (cuercodeIpInCidr($hostForIpCheck, $disallowedRange)) {
                return $invalid('This web address points at a private or reserved network address (one that only works inside a home, office or server), which is not allowed.');
            }
        }

        // 📌 Canonical form: lower-case the literal (IPv6 hex digits are
        // case-insensitive) and re-attach the brackets if this was an IPv6
        // literal - required for a valid reconstructed URL below.
        if ($isBracketedIpv6Literal) {
            $host = '[' . strtolower($hostForIpCheck) . ']';
        } else {
            $host = strtolower($hostForIpCheck);
        }
    } else {
        // ==============================================================
        // f. Non-ASCII (IDN) hostname normalisation - MUST happen before
        //    the final FILTER_VALIDATE_URL well-formedness check (b, part 2)
        //    and before the self-referential comparison (e) - see the
        //    "DELIBERATE RE-ORDERING" note in this function's own docblock.
        // ==============================================================
        if (preg_match('/[^\x20-\x7E]/', $host) === 1) {
            if (function_exists('idn_to_ascii')) {
                $punycodeHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

                if ($punycodeHost === false || $punycodeHost === '') {
                    return $invalid('The website name in this address is not a valid name. Check the spelling and type it again.');
                }

                $host = $punycodeHost;
            } else {
                // 🔐 Fail-closed: no IDN support available on this host - a
                // non-ASCII hostname is a homograph-phishing surface, so
                // rejecting beats a half-working conversion.
                return $invalid('Website names with letters outside the English alphabet cannot be checked on this server yet. Use the website\'s English-letter (xn--) name if it has one.');
            }
        }
    }

    // 📌 Lower-case the (now guaranteed-ASCII) host for canonical comparison
    // and storage - DNS hostnames are case-insensitive.
    $host = strtolower($host);

    // ==================================================================
    // d2. (Round-seven review, Low 2, #182) A website NAME (not an IP
    //     literal) must be a public-looking name. A browser reads
    //     "2130706433", "0x7f000001", "127.1" and "0177.0.0.1" as
    //     127.0.0.1, so a name whose last part is all digits or starts
    //     with 0x is refused (a normal dotted IPv4 address was already
    //     range-checked in d). Single-part names ("intranet", "localhost")
    //     and names that only work inside a network or turn an address
    //     into a name (CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES: .local,
    //     .internal, nip.io, ...) are refused too: a scan would send the
    //     visitor's browser into their own network. The same list as the
    //     admin address rule (adminSettingsRefusedHostSuffixes()).
    // ==================================================================
    if (filter_var($hostForIpCheck, FILTER_VALIDATE_IP) === false) {
        if (strlen($host) > 253 || preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/D', $host) !== 1) {
            return $invalid('Destination website name may only use letters, numbers, dashes and dots. Check the address and type it again.');
        }

        $labels    = explode('.', $host);
        $lastLabel = $labels[count($labels) - 1];
        if (preg_match('/^(?:[0-9]+|0x[0-9a-f]*)$/D', $lastLabel) === 1) {
            return $invalid('Destination host is written as a number, which browsers read as an IP address. Use the website\'s name, or a public IP address written as four numbers.');
        }

        if (count($labels) < 2) {
            return $invalid('Destination website name must have at least two parts (such as example.com). Names that only work inside a network are not allowed.');
        }

        foreach (CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES as $privateSuffix) {
            if ($host === $privateSuffix || str_ends_with($host, '.' . $privateSuffix)) {
                return $invalid('Destination website name ends in .' . $privateSuffix . ', which only works inside a network or turns an address into a name. Use a public website address.');
            }
        }
    }

    // ==================================================================
    // e. Self-referential-target / redirect-loop rejection.
    // ==================================================================
    $path = '';
    if (isset($parts['path'])) {
        $path = $parts['path'];
    }

    foreach ($selfHosts as $selfHost) {
        $selfHostLower = strtolower((string) $selfHost);

        $isSelfHost = ($host === $selfHostLower) || ($host === 'www.' . $selfHostLower);

        if ($isSelfHost && str_starts_with($path, '/r/')) {
            return $invalid('This web address points back at one of this site\'s own forwarding links, which would send people round in a circle.');
        }
    }

    // ==================================================================
    // e2. (WP4c, #166) No destination on a short-link address, whatever the
    //     path: every path there is another short link (see
    //     CUERCODE_REDIRECT_SHORT_LINK_HOSTS). The address itself and every
    //     address under it ("alpha.", "www.", ...) are refused; a look-alike
    //     such as notqrmy.link is not.
    // ==================================================================
    //    Decision 0049: an entry with a path ("google.com/url") refuses only
    //    that path and below it, compared the way the website reads it
    //    (dynamicQrPathForMatching()).
    $pathForMatching = dynamicQrPathForMatching($path);
    foreach ($shortLinkHosts as $shortLinkHost) {
        $shortLinkEntry = strtolower((string) $shortLinkHost);
        $shortLinkPath  = '';
        $entrySlash     = strpos($shortLinkEntry, '/');
        if ($entrySlash !== false) {
            $shortLinkPath  = rtrim(substr($shortLinkEntry, $entrySlash), '/');
            $shortLinkEntry = substr($shortLinkEntry, 0, $entrySlash);
        }
        $shortLinkHostLower = rtrim($shortLinkEntry, '.');
        if ($shortLinkHostLower === '') {
            continue;
        }

        // 🌍 #186 Low 3: "google.*" means every country name of it too.
        $hostMatches = dynamicQrHostMatchesRefusedName($host, $shortLinkHostLower);
        $pathMatches = ($shortLinkPath === '' || $pathForMatching === $shortLinkPath || str_starts_with($pathForMatching, $shortLinkPath . '/'));
        if ($hostMatches && $pathMatches) {
            return $invalid('Destination URL is a short link or a redirect on another service (' . $shortLinkHostLower . $shortLinkPath . '). A dynamic code cannot send people on through another short link: use the full address it leads to.');
        }
    }

    // ==================================================================
    // b (part 2). Final well-formedness sanity check on the RECONSTRUCTED,
    // now-guaranteed-ASCII URL. Reconstructing first (rather than validating
    // the raw input directly) is what lets step (f) above normalise an IDN
    // hostname to Punycode BEFORE this check runs - FILTER_VALIDATE_URL
    // rejects raw non-ASCII hosts outright.
    // ==================================================================
    $normalized = $scheme . '://' . $host;

    if (isset($parts['port'])) {
        $normalized .= ':' . (string) $parts['port'];
    }

    $normalized .= $path;

    if (isset($parts['query']) && $parts['query'] !== '') {
        $normalized .= '?' . $parts['query'];
    }

    if (isset($parts['fragment']) && $parts['fragment'] !== '') {
        $normalized .= '#' . $parts['fragment'];
    }

    // ==================================================================
    // b (part 3). (Eighth-round review, Medium 4, #183) After the website
    //    name, only characters a web address may hold (RFC 3986): letters,
    //    digits, - . _ ~ ! $ & ' ( ) * + , ; = : @ / ? [ ] and %XX codes.
    //    A space, { } | \ ^ ` " < > or a % not followed by two hex digits
    //    is refused: Google Web Risk asks for a valid address, and one it
    //    refuses could otherwise never be checked. (A browser also reads
    //    a \ as a /.) dynamicQrPrepareDestination() has already turned
    //    spaces and non-English letters into %XX codes.
    // ==================================================================
    foreach (['path', 'query', 'fragment'] as $urlPart) {
        if (isset($parts[$urlPart]) && preg_match('~^(?:[A-Za-z0-9\-._\~!$&\'()*+,;=:@/?\[\]]|%[0-9A-Fa-f]{2})*$~D', (string) $parts[$urlPart]) !== 1) {
            return $invalid('Destination address contains characters a web address may not hold (such as a space, { } | \\ ^ ` " < > or a % not followed by two of 0-9 and A-F). Write them as %XX codes, or check the address.');
        }
    }

    if (filter_var($normalized, FILTER_VALIDATE_URL) === false) {
        return $invalid('This is not a usable web address. Check it and type it again.');
    }

    // ==================================================================
    // g. (Reputation-provider check) - deliberately NOT implemented here;
    // see the design doc §2.3 ("design now, wire later"). This function
    // performs no network access, so it structurally cannot check reputation
    // itself - a future caller wraps it with that check instead.
    // ==================================================================

    return ['valid' => true, 'normalized' => $normalized, 'error' => null];
}

// ------------------------------------------------------------------------
// 🔗 Decision 0049: the refused short-link services, read safely
// ------------------------------------------------------------------------

/**
 * 🔗 Read a list of refused short-link services (dynamic_refused_link_hosts,
 *    decision 0049): website names or name/path entries, separated by commas,
 *    spaces or new lines. Each is tidied the way a browser would see it -
 *    capitals, one trailing dot, a typed http(s):// and a trailing slash
 *    removed; an internationalised name becomes its xn-- (Punycode) form -
 *    and must be a real website name of two or more parts (letters, digits,
 *    dashes), or a name ending in ".*" for every country name of it
 *    ("google.*", round-ten review Low 3, #186), with, optionally, a path of
 *    plain letters, digits and - . _ ~ /. Repeats are dropped. PURE.
 *
 * @param string $text
 * @return array{ok: bool, entries: array<int, string>, invalid: array<int, string>, error: string}
 */
function dynamicQrParseRefusedHostList(string $text): array
{
    $entries = [];
    $invalid = [];

    $words = preg_split('/[\s,]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($words)) {
        $words = [];
    }

    foreach ($words as $word) {
        $entry = (string) preg_replace('~^https?://~i', '', $word);
        $slash = strpos($entry, '/');
        $host  = $entry;
        $path  = '';
        if ($slash !== false) {
            $host = substr($entry, 0, $slash);
            $path = rtrim(strtolower(substr($entry, $slash)), '/');
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (preg_match('/[^\x20-\x7E]/', $host) === 1) {
            $ascii = false;
            if (function_exists('idn_to_ascii')) {
                $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            }
            if (!is_string($ascii) || $ascii === '') {
                $invalid[] = $word;
                continue;
            }
            $host = $ascii;
        }
        $host = strtolower($host);

        // 🌍 #186 Low 3: "name.*" = that name in every country
        //    (dynamicQrHostMatchesRefusedName()); the part before ".*" is one
        //    or more ordinary parts ("google", "www.google").
        if (str_ends_with($host, '.*')) {
            $hostOk = (strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.\*$/D', $host) === 1);
        } else {
            $hostOk = (strlen($host) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) === 1);
        }
        $pathOk = ($path === '' || preg_match('~^(?:/[a-z0-9._\~-]+)+$~D', $path) === 1);
        if (!$hostOk || !$pathOk) {
            $invalid[] = $word;
            continue;
        }

        $canonical = $host . $path;
        if (!in_array($canonical, $entries, true)) {
            $entries[] = $canonical;
        }
    }

    if ($invalid !== []) {
        return ['ok' => false, 'entries' => $entries, 'invalid' => $invalid, 'error' => 'These are not website names (or name/path): ' . implode(', ', array_slice($invalid, 0, 3)) . '. Write each like bit.ly or google.com/url, separated by commas.'];
    }

    return ['ok' => true, 'entries' => $entries, 'invalid' => [], 'error' => ''];
}

/**
 * 🌍 Does a destination's website name match one refused name (decision
 *    0049)? PURE. Two forms:
 *      - a plain name ("bit.ly"): that name, or any name under it
 *        ("www.bit.ly");
 *      - an "any country" name ending in ".*" (round-ten review, Low 3,
 *        #186): "google.*" matches google followed by ANY one or two last
 *        parts - google.com, google.de, google.co.uk, google.com.au - and
 *        any name under those (www.google.co.uk). Google alone runs about
 *        190 country names, which a plain list could never keep up with.
 *        (google.example.com is matched too; refusing that does no harm.)
 *    Both are lower case already (validateRedirectDestination() lowers the
 *    destination; dynamicQrParseRefusedHostList() lowers the list).
 *
 * @param string $host  The destination's website name
 * @param string $entry One refused name, without a path
 * @return bool
 */
function dynamicQrHostMatchesRefusedName(string $host, string $entry): bool
{
    if (!str_ends_with($entry, '.*')) {
        return ($host === $entry || str_ends_with($host, '.' . $entry));
    }

    $stem = explode('.', substr($entry, 0, -2));
    $hostParts = explode('.', $host);
    $stemCount = count($stem);
    $hostCount = count($hostParts);

    // 🔁 One or two last parts after the stem: com, de / co.uk, com.au.
    for ($ending = 1; $ending <= 2; $ending++) {
        $start = $hostCount - $ending - $stemCount;
        if ($start < 0) {
            continue;
        }
        if (array_slice($hostParts, $start, $stemCount) === $stem) {
            return true;
        }
    }

    return false;
}

/**
 * 🌐 Are two destinations on the same website, as far as can be told
 *    without a list of public suffixes: the same name, or one a name under
 *    the other (shop.evil.example and evil.example), ignoring a leading
 *    "www.". Eighth-round review, Low 1 (#183). PURE.
 *
 * @param string $urlA
 * @param string $urlB
 * @return bool
 */
function dynamicQrSameWebsite(string $urlA, string $urlB): bool
{
    $hostOf = static function (string $url): string {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host)) {
            return '';
        }
        $host = rtrim(strtolower($host), '.');
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host;
    };

    $hostA = $hostOf($urlA);
    $hostB = $hostOf($urlB);
    if ($hostA === '' || $hostB === '') {
        return false;
    }

    return $hostA === $hostB || str_ends_with($hostA, '.' . $hostB) || str_ends_with($hostB, '.' . $hostA);
}

/**
 * 🧭 A destination's path the way a website most likely reads it, for
 *    comparing with a refused name/path entry (decision 0049): %XX codes
 *    decoded once, lower case, repeated slashes as one, and "." and ".."
 *    parts resolved as a browser does before it sends the address. Round-ten
 *    review, Low 3 (#186): anything from a ";" to the end of a part is left
 *    out ("/url;x" is read as "/url"), because some web servers ignore such
 *    "path parameters"; whether Google does is not known, so the safe
 *    reading is taken. PURE.
 *
 * @param string $path
 * @return string Always starts with /
 */
function dynamicQrPathForMatching(string $path): string
{
    $decoded = strtolower(rawurldecode($path));
    $out = [];
    foreach (explode('/', $decoded) as $segment) {
        $semicolon = strpos($segment, ';');
        if ($semicolon !== false) {
            $segment = substr($segment, 0, $semicolon);
        }
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            array_pop($out);
            continue;
        }
        $out[] = $segment;
    }

    return '/' . implode('/', $out);
}

// ------------------------------------------------------------------------
// 🧬 Round fourteen, M2 (#196): ONE canonical form of a destination
// ------------------------------------------------------------------------

/**
 * 🧬 The ONE form two destinations are compared in, wherever CueRCode asks
 *    "is this the same address?" - the undo limit (decision 0059), "was the
 *    harmful address replaced?" (decision 0056), the record of harmful
 *    answers and the waiting list. It is NEVER sent anywhere: Go2My.Link
 *    always gets the destination exactly as the member typed it (after
 *    validateRedirectDestination() and go2mylinkEncodeDestination()). PURE.
 *
 *    Two spellings of one web page give the same form:
 *      - scheme and website name in lower case, the website name without a
 *        trailing dot and in its xn-- form (internationalised names);
 *      - the default port left out (:443 for https, :80 for http);
 *      - the part after # left out (a browser never sends it to the website);
 *      - an empty path written "/", and trailing slashes after a path left
 *        out ("/menu/" and "/menu" are one address);
 *      - "." and ".." parts resolved the way a browser does before sending;
 *      - %XX codes of letters, digits and - . _ ~ written as the character
 *        (%61 is "a"), and every other %XX code in capital hex (%2f is %2F).
 *    The query (after ?) is KEPT, with only the %XX tidying above: a
 *    different query is a different address (decision 0063, the owner).
 *    Its order is never changed and "+" is never read as a space, so two
 *    honestly different pages are never made one.
 *
 *    Something that cannot be read as an address is returned trimmed, so it
 *    is compared exactly as it is (never "the same as" anything else).
 *
 * @param string $url A destination (normally one already stored or checked)
 * @return string
 */
function dynamicQrCanonicalAddress(string $url): string
{
    $trimmed = trim($url);
    $parts   = parse_url($trimmed);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
        return $trimmed;
    }

    $scheme = strtolower($parts['scheme']);

    // 🌐 The website name: lower case, no trailing dot, xn-- form.
    $host = rtrim($parts['host'], '.');
    if (preg_match('/[^\x20-\x7E]/', $host) === 1 && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $host = $ascii;
        }
    }
    $host = strtolower($host);

    // 🔌 The port, unless it is the scheme's own.
    $port = '';
    if (isset($parts['port'])) {
        $defaultPorts = ['https' => 443, 'http' => 80];
        if (!isset($defaultPorts[$scheme]) || (int) $parts['port'] !== $defaultPorts[$scheme]) {
            $port = ':' . (int) $parts['port'];
        }
    }

    // 🧭 The path: %XX tidied FIRST (so %2E is a dot), then "." and "..",
    //    then trailing slashes.
    $path = '/';
    if (isset($parts['path']) && $parts['path'] !== '') {
        $path = dynamicQrRemoveDotSegments(dynamicQrTidyPercentCodes($parts['path']));
    }
    if ($path !== '/') {
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }
    }

    // ❓ The query is kept (tidied only); the fragment is left out.
    $query = '';
    if (isset($parts['query']) && $parts['query'] !== '') {
        $query = '?' . dynamicQrTidyPercentCodes($parts['query']);
    }

    return $scheme . '://' . $host . $port . $path . $query;
}

/**
 * 🔤 %XX codes in one canonical spelling (RFC 3986 section 6.2.2.2): the
 *    code of a letter, digit or - . _ ~ becomes that character, and every
 *    other code is written in capital hex. Nothing else changes. PURE.
 *
 * @param string $text A path or a query
 * @return string
 */
function dynamicQrTidyPercentCodes(string $text): string
{
    $tidied = preg_replace_callback(
        '/%([0-9A-Fa-f]{2})/',
        static function (array $match): string {
            $character = chr((int) hexdec($match[1]));
            if (preg_match('/^[A-Za-z0-9\-._~]$/D', $character) === 1) {
                return $character;
            }
            return '%' . strtoupper($match[1]);
        },
        $text
    );

    if (!is_string($tidied)) {
        return $text;
    }

    return $tidied;
}

/**
 * 🧭 "." and ".." parts of a path resolved (RFC 3986 section 5.2.4, as a
 *    browser does before it sends an address). Empty parts ("//") are kept:
 *    a website may read them differently. PURE.
 *
 * @param string $path Starts with /
 * @return string Starts with /
 */
function dynamicQrRemoveDotSegments(string $path): string
{
    $segments = explode('/', $path);
    $out      = [];
    $last     = count($segments) - 1;

    foreach ($segments as $index => $segment) {
        if ($index === 0) {
            // 📌 The empty part before the first "/".
            continue;
        }
        if ($segment === '.' || $segment === '..') {
            if ($segment === '..' && $out !== []) {
                array_pop($out);
            }
            // 📁 "/a/." and "/a/.." end in a folder: keep the closing "/".
            if ($index === $last) {
                $out[] = '';
            }
            continue;
        }
        $out[] = $segment;
    }

    return '/' . implode('/', $out);
}

/**
 * 🔐 The fingerprint of a destination's canonical form (SHA-256, 64 hex
 *    characters), the one kept for "have we seen this address?" - the undo
 *    history and the record of harmful answers. PURE.
 *
 * @param string $url
 * @return string
 */
function dynamicQrAddressFingerprint(string $url): string
{
    return hash('sha256', dynamicQrCanonicalAddress($url));
}

/**
 * 🟰 Are two destinations the same web address (dynamicQrCanonicalAddress())?
 *    PURE.
 *
 * @param string $urlA
 * @param string $urlB
 * @return bool
 */
function dynamicQrSameAddress(string $urlA, string $urlB): bool
{
    return dynamicQrCanonicalAddress($urlA) === dynamicQrCanonicalAddress($urlB);
}

// ------------------------------------------------------------------------
// 🚩 Round sixteen, L1 (#203): a LOOSER form for "is this the same harmful page?"
// ------------------------------------------------------------------------

/**
 * 🚩 The form two destinations are compared in when the question is "is this
 *    the same HARMFUL page?" - the record of harmful answers
 *    (tblLinkSafetyHits.pageHash, upgrade 0022), "was the harmful address
 *    replaced?" (decision 0056), the waiting changes to a harmful address,
 *    and the failed-link count. LOOSER than dynamicQrCanonicalAddress(),
 *    which stays the form for the undo limit (decision 0059), where a looser
 *    form would wrongly call a real change an undo. NEVER sent anywhere:
 *    Go2My.Link always gets the member's own spelling. PURE.
 *
 *    On top of the canonical form, the spellings a web server or Google's
 *    own matching treats as one page are merged - the looser the form, the
 *    more spellings of a harmful page are caught (the safe direction):
 *      - repeated slashes in the path are one ("//login" is "/login": most
 *        web servers merge them, and Google's matching does);
 *      - an IPv6 website address in one standard spelling (RFC 5952: lower
 *        case, no leading zeros, the longest run of zero groups as "::"),
 *        so "[2606:4700:0:0:0:0:0:1111]" is "[2606:4700::1111]";
 *      - %XX codes in the path decoded completely (also %2F and codes of
 *        codes such as %252F), as Google decodes an address before it
 *        matches it, then written again in one fixed way. ⚖️ Accepted
 *        trade-off (#203 round-eighteen check, Low 3; DEV_NOTES.md): a site
 *        that serves different pages at "group%2Fproj" and "group/proj"
 *        has them treated as one page here.
 *    The query (after "?") is kept as in the canonical form (decision
 *    0063), and so are the scheme and the port. Something that cannot be
 *    read as an address is compared exactly as it is.
 *
 * @param string $url A destination
 * @return string
 */
function dynamicQrHarmfulPageAddress(string $url): string
{
    $canonical = dynamicQrCanonicalAddress($url);
    $parts     = parse_url($canonical);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return $canonical;
    }

    // 🌐 An IPv6 website address in its one standard spelling.
    $host = $parts['host'];
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
        $standard = dynamicQrStandardIpv6(substr($host, 1, -1));
        if ($standard !== '') {
            $host = '[' . $standard . ']';
        }
    }

    $port = '';
    if (isset($parts['port'])) {
        $port = ':' . (int) $parts['port'];
    }

    // 🧭 The path: %XX decoded completely (at most 5 rounds, enough for any
    //    honest address), repeated slashes merged, "." and ".." resolved again
    //    (decoding may have made new ones), the trailing slash left out as in
    //    the canonical form, then written again: every byte that is not a
    //    plain visible character, and "%", "#" and "?", as a %XX code.
    $path = '/';
    if (isset($parts['path']) && $parts['path'] !== '') {
        $path = $parts['path'];
    }
    for ($round = 0; $round < 5; $round++) {
        $decoded = rawurldecode($path);
        if ($decoded === $path) {
            break;
        }
        $path = $decoded;
    }
    $path = (string) preg_replace('#/{2,}#', '/', '/' . ltrim($path, '/'));
    $path = (string) preg_replace('#/{2,}#', '/', dynamicQrRemoveDotSegments($path));
    if ($path !== '/') {
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }
    }
    $written = preg_replace_callback(
        '/[^\x21-\x7E]|[%#?]/',
        static function (array $match): string {
            return '%' . strtoupper(bin2hex($match[0]));
        },
        $path
    );
    if (is_string($written)) {
        $path = $written;
    }

    $query = '';
    if (isset($parts['query']) && $parts['query'] !== '') {
        $query = '?' . $parts['query'];
    }

    return strtolower($parts['scheme']) . '://' . $host . $port . $path . $query;
}

/**
 * 🌐 An IPv6 address in its one standard spelling (RFC 5952 section 4):
 *    lower-case hex, no leading zeros in a group, and the LONGEST run of two
 *    or more zero groups (the first, when two are as long) written "::".
 *    Worked out here from the 16 bytes, so it is the same on every system.
 *    PURE.
 *
 * @param string $address Without brackets
 * @return string '' when it is not an IPv6 address
 */
function dynamicQrStandardIpv6(string $address): string
{
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        return '';
    }
    $packed = inet_pton($address);
    if (!is_string($packed) || strlen($packed) !== 16) {
        return '';
    }
    $groups = unpack('n8', $packed);
    if (!is_array($groups)) {
        return '';
    }
    $groups = array_values($groups);

    // 🔎 The longest run of zero groups (two or more).
    $bestStart = -1;
    $bestLength = 0;
    $runStart = -1;
    for ($index = 0; $index <= 8; $index++) {
        if ($index < 8 && $groups[$index] === 0) {
            if ($runStart === -1) {
                $runStart = $index;
            }
            continue;
        }
        if ($runStart !== -1) {
            $length = $index - $runStart;
            if ($length >= 2 && $length > $bestLength) {
                $bestStart  = $runStart;
                $bestLength = $length;
            }
            $runStart = -1;
        }
    }

    $hex = array_map(static function (int $group): string {
        return dechex($group);
    }, $groups);
    if ($bestStart === -1) {
        return implode(':', $hex);
    }

    $before = implode(':', array_slice($hex, 0, $bestStart));
    $after  = implode(':', array_slice($hex, $bestStart + $bestLength));

    return $before . '::' . $after;
}

/**
 * 🔐 The fingerprint of a destination's "same harmful page" form (SHA-256,
 *    64 hex characters): tblLinkSafetyHits.pageHash (upgrade 0022). PURE.
 *
 * @param string $url
 * @return string
 */
function dynamicQrHarmfulPageFingerprint(string $url): string
{
    return hash('sha256', dynamicQrHarmfulPageAddress($url));
}

/**
 * 🟰 Are two destinations the same harmful page
 *    (dynamicQrHarmfulPageAddress())? PURE.
 *
 * @param string $urlA
 * @param string $urlB
 * @return bool
 */
function dynamicQrSameHarmfulPage(string $urlA, string $urlB): bool
{
    return dynamicQrHarmfulPageAddress($urlA) === dynamicQrHarmfulPageAddress($urlB);
}

// ------------------------------------------------------------------------
// 🔐 redirectIsWritableBy() - The single ownership predicate for tblQRRedirects
// ------------------------------------------------------------------------

/**
 * 🔐 Is a tblQRRedirects row writable (GET/PATCH the destination) by the given caller?
 *
 * Mirrors fn_api_qrcodes.php's qrCodeIsWritableBy() contract exactly - a row
 * with no owner set, or a caller identity that could not be resolved, is
 * never writable by anyone. There is no "isPublic" concept for a redirect
 * destination (unlike a saved QR code) - a destination is never publicly
 * readable, only owner-readable, so this SAME predicate backs both the
 * GET and PATCH `qrcodes/{uuid}/destination` handlers (fn_api_redirects.php).
 *
 * Org-owned redirects (`ownerOrgID` set, `ownerUserID` null) always fail
 * closed here - tblOrganisations remains a Phase-2 schema stub with no real
 * org-membership auth context anywhere in this codebase yet, so there is no
 * safe way to resolve "does this caller act for this org" today. This is a
 * deliberate fail-closed default, not an oversight - a future org-auth stage
 * would extend this predicate, never bypass it.
 *
 * @param int|null $ownerUserId  The row's ownerUserID (null = not user-owned).
 * @param int|null $ownerOrgId   The row's ownerOrgID (null = not org-owned).
 * @param int|null $callerUserId The resolved caller identity (null = could
 *                                not be resolved - treated as "nobody").
 *
 * @return bool True if writable.
 */
function redirectIsWritableBy(?int $ownerUserId, ?int $ownerOrgId, ?int $callerUserId): bool
{
    if ($ownerUserId !== null) {
        return $callerUserId !== null && $ownerUserId === $callerUserId;
    }

    // 📌 $ownerOrgId set (or neither set, an invalid/unclaimed row either
    // way) - fail closed. See docblock above.
    return false;
}

// ------------------------------------------------------------------------
// 🔢 evaluateDynamicCodeQuota() - Pure quota decision
// ------------------------------------------------------------------------

/**
 * 🔢 Decide whether creating one more dynamic redirect is within the caller's plan quota.
 *
 * Pure arithmetic over caller-supplied numbers - mirrors fn_features.php's
 * evaluateCreditSpend() pattern (a pure decision function fed real numbers by
 * a DB-touching caller, so the DECISION LOGIC itself is unit-testable without
 * a database). The live count/limit are resolved by
 * countActiveDynamicRedirectsForUser()/limitFor('dynamic_codes', ...) in
 * fn_api_redirects.php; this function only decides given those two numbers.
 *
 * @param int $currentActiveCount The caller's current count of active
 *                                 (isActive=1) dynamic redirects.
 * @param int $limit               The caller's plan `dynamic_codes` limit
 *                                 (-1 = unlimited, 0 = not permitted at all -
 *                                 fn_features.php's limitFor() convention).
 *
 * @return array{allowed: bool, reason: ?string} `reason` is one of
 *         'not_permitted' (limit is 0 - the plan does not include this at
 *         all) or 'limit_reached' (at/over a positive limit) when denied,
 *         or null when allowed.
 */
function evaluateDynamicCodeQuota(int $currentActiveCount, int $limit): array
{
    if ($limit === -1) {
        return ['allowed' => true, 'reason' => null];
    }

    if ($limit <= 0) {
        return ['allowed' => false, 'reason' => 'not_permitted'];
    }

    if ($currentActiveCount >= $limit) {
        return ['allowed' => false, 'reason' => 'limit_reached'];
    }

    return ['allowed' => true, 'reason' => null];
}

// ==============================================================================
// 🔗 Dynamic codes on Go2My.Link: the pure rules (WP4c, #166)
// ==============================================================================
// Everything below decides from the values it is given. The database work and
// the calls to Go2My.Link are in fn_api_redirects.php, which uses these.
// ==============================================================================

/**
 * 🖨️ May this tblQRRedirects row be drawn as a QR picture, downloaded or
 *    changed? ONLY when all of these hold (the brief for WP4c: "active is the
 *    only state whose QR may be produced or downloaded by any route"):
 *      - syncState is "active" (Go2My.Link has the link on the confirmed short
 *        domain; never pending, unconfirmed, failed or unlinked);
 *      - it is switched on (isActive = 1) and has no switched-off reason;
 *      - it is not suspended (no suspension time);
 *      - it has a short code Go2My.Link would accept.
 *    PURE.
 *
 * @param array<string, mixed> $row A tblQRRedirects row
 * @return bool
 */
function dynamicQrRowIsPrintable(array $row): bool
{
    if (!isset($row['syncState']) || $row['syncState'] !== CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
        return false;
    }

    if (!isset($row['isActive']) || (int) $row['isActive'] !== 1) {
        return false;
    }

    if (isset($row['disabledReason']) && (string) $row['disabledReason'] !== '') {
        return false;
    }

    if (dynamicQrRowIsSuspended($row)) {
        return false;
    }

    if (!isset($row['shortCode']) || !is_string($row['shortCode'])) {
        return false;
    }

    return dynamicQrShortCodeIsUsable($row['shortCode']);
}

/**
 * 🚫 Is this code suspended (taken down)? A suspension time, or switched off
 *    by an admin or for abuse. The owner can change nothing about a
 *    suspended code (it cannot be edited or switched on around a takedown).
 *    PURE.
 *
 * @param array<string, mixed> $row A tblQRRedirects row
 * @return bool
 */
function dynamicQrRowIsSuspended(array $row): bool
{
    if (isset($row['suspendedAt']) && (string) $row['suspendedAt'] !== '') {
        return true;
    }

    if (isset($row['disabledReason']) && in_array($row['disabledReason'], ['abuse', 'admin'], true)) {
        return true;
    }

    return false;
}

/**
 * 🔗 May CueRCode send a change (a takedown, or a lift) to the Go2My.Link
 *    link under this row's short code? Only when that link is PROVED ours:
 *    an "active" row, or a held ("unconfirmed") row whose reason comes after
 *    the QR-id check (CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS). Round-nine
 *    review, Medium 1: otherwise the change could land on another link that
 *    only shares the code. PURE.
 *
 * @param array<string, mixed> $row A tblQRRedirects row (syncState, lastSyncError)
 * @return bool
 */
function dynamicQrRemoteLinkIsOurs(array $row): bool
{
    $state = '';
    if (isset($row['syncState']) && is_string($row['syncState'])) {
        $state = $row['syncState'];
    }
    if ($state === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
        return true;
    }
    if ($state !== 'unconfirmed') {
        return false;
    }

    return isset($row['lastSyncError']) && in_array($row['lastSyncError'], CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS, true);
}

/**
 * 🧑‍🔧 For a held code whose link is NOT proved ours: what an admin must do on
 *    the Go2My.Link dashboard, in plain words; '' for every other row
 *    (round-nine review, Medium 1). PURE.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function dynamicQrHeldLinkNote(array $row): string
{
    if (!isset($row['syncState']) || $row['syncState'] !== 'unconfirmed' || dynamicQrRemoteLinkIsOurs($row)) {
        return '';
    }

    $code = '';
    if (isset($row['shortCode']) && is_string($row['shortCode'])) {
        $code = $row['shortCode'];
    }
    $qrId = '';
    if (isset($row['redirectUUID']) && is_string($row['redirectUUID'])) {
        $qrId = $row['redirectUUID'];
    }

    if (isset($row['lastSyncError']) && $row['lastSyncError'] === 'code_not_kept') {
        return 'Go2My.Link was NOT changed: it made this code\'s link under another short code of its own, so the live link may be under another short code, not ' . $code . '. Find it on the Go2My.Link dashboard by its QR id ' . $qrId . ' and deal with it there by hand.';
    }

    return 'Go2My.Link was NOT changed: the link under the short code ' . $code . ' is not proved to be CueRCode\'s (it may be another link that uses the same code). Check it on the Go2My.Link dashboard (QR id ' . $qrId . ') and deal with it there by hand.';
}

/**
 * 🔤 Is this a short code Go2My.Link would accept? Its own check when the
 *    connection code is loaded (pattern and reserved words), otherwise its
 *    pattern alone. PURE.
 *
 * @param string $shortCode
 * @return bool
 */
function dynamicQrShortCodeIsUsable(string $shortCode): bool
{
    if (function_exists('go2mylinkCodeIsAllowed')) {
        return go2mylinkCodeIsAllowed($shortCode);
    }

    return preg_match('/^[A-Za-z0-9_-]{3,50}$/D', $shortCode) === 1;
}

/**
 * 👤 May this account make or change dynamic codes? Only an account that is
 *    "active" AND has a confirmed email address (no anonymous codes, and no
 *    codes from an address nobody has proved they own). PURE.
 *
 * @param array<string, mixed>|null $account tblUsers status and emailVerifiedAt; null = no account
 * @return bool
 */
function dynamicQrAccountMayChangeCodes(?array $account): bool
{
    if ($account === null) {
        return false;
    }

    if (!isset($account['status']) || $account['status'] !== 'active') {
        return false;
    }

    if (!isset($account['emailVerifiedAt']) || trim((string) $account['emailVerifiedAt']) === '') {
        return false;
    }

    return true;
}

/**
 * 🖼️ Is this picture (a tblQRCodes row) a dynamic code's, so the download and
 *    save gates must check it (round-seven review, Info 5, #182)? Yes when
 *    its type is dynamic_url, OR when any tblQRRedirects row is linked to it
 *    (linkedDynamicCodes, counted by the lookup), so a picture whose type
 *    could not be stored is never treated as an ordinary one. PURE.
 *
 * @param array<string, mixed> $row The picture's row, with typeName and linkedDynamicCodes
 * @return bool
 */
function dynamicQrPictureNeedsGate(array $row): bool
{
    if (isset($row['typeName']) && strtolower((string) $row['typeName']) === 'dynamic_url') {
        return true;
    }

    return isset($row['linkedDynamicCodes']) && (int) $row['linkedDynamicCodes'] > 0;
}

/**
 * 📄 The address a switched-off code points at (lead choice L2): this site's
 *    /unavailable/ page with the code, for example
 *    https://cuercode.net/unavailable/?code=Ab3dE9x. Go2My.Link's own
 *    switched-off page says "disabled by its owner" and its API cannot switch
 *    a link back on, so CueRCode points the link here instead. '' when the
 *    site address is not an https address or the code is not a usable code
 *    (switching off is then refused). PURE.
 *
 * @param string $siteUrl   The site_url setting
 * @param string $shortCode The code's short code
 * @return string
 */
function dynamicQrUnavailablePageUrl(string $siteUrl, string $shortCode): string
{
    $siteUrl = trim($siteUrl);

    if (stripos($siteUrl, 'https://') !== 0) {
        return '';
    }

    $host = parse_url($siteUrl, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return '';
    }

    if (!dynamicQrShortCodeIsUsable($shortCode)) {
        return '';
    }

    return rtrim($siteUrl, '/') . CUERCODE_DYNAMIC_QR_UNAVAILABLE_PATH . '?code=' . rawurlencode($shortCode);
}

/**
 * 🔤 A destination as typed, made ready for validateRedirectDestination():
 *    spaces and non-English letters after the website name become %XX codes,
 *    the form Go2My.Link stores (go2mylinkEncodeDestination(), #181 Low 3),
 *    so a pasted "https://example.com/café menu" can be accepted. Text with a
 *    control character (or a line break) is passed on UNCHANGED, so the
 *    validator still refuses it - nothing is ever silently removed. The
 *    validator's own checks are not changed. PURE.
 *
 * @param string $typed
 * @return string
 */
function dynamicQrPrepareDestination(string $typed): string
{
    if (preg_match('/[\x00-\x1F\x7F]/', $typed) === 1 || !function_exists('go2mylinkEncodeDestination')) {
        return $typed;
    }

    return go2mylinkEncodeDestination($typed);
}

/**
 * 🛡️ THE link-safety hook: the ONE place a dynamic code's destination is
 *    checked against a link-safety service (WP4e, #168; decisions 0029 and
 *    0035: Google Web Risk now, a second provider later). Every check goes
 *    through here (a source test counts the callers):
 *      - 'create'  : a code is made (createDynamicRedirectForOwner());
 *      - 'change'  : where a code sends people changes - a new destination,
 *                    or switching it back on (dynamicQrChangeForOwner());
 *      - 'restore' : an admin lifts a suspension (dynamicQrRestore());
 *      - 'recheck' : the daily job checks every code in use again
 *                    (dynamicQrRecheckSafety());
 *      - 'queued'  : the every-minute job checks a destination that had to
 *                    wait (linkCheckProcessQueue(), fn_link_checks.php).
 *    Every check counts against the daily cap first (decision 0052).
 *
 *    The answer, from urlReputationCheck() (fn_url_reputation.php), with the
 *    httpCode and errorCode a caller refuses with:
 *      - allowed false, verdict "unsafe": a provider lists the address
 *        (422 DESTINATION_UNSAFE; the daily job suspends);
 *      - allowed false, reason bad_request: the provider refused the address
 *        as not valid, so it cannot be checked (422 DESTINATION_NOT_CHECKABLE,
 *        eighth-round review #183 Medium 4);
 *      - allowed false, reason not_configured, key_unreadable or key_refused:
 *        there is no working check at all (503 LINK_SAFETY_UNAVAILABLE;
 *        decision 0029 rules out dynamic codes with no check, #183 Medium 3);
 *      - allowed true, verdict "safe": every provider asked said it is not listed;
 *      - allowed false, DEFERRED true (202 LINK_CHECK_QUEUED; #185): it
 *        cannot be checked just now - today's share of the cap is used up
 *        (reason cap_reached) or a provider could not answer (an outage,
 *        logged and bounded). It is never let through as before: the caller
 *        queues it (a trusted member's goes live first, decision 0053;
 *        everyone else's waits). A caller that does not handle "deferred"
 *        refuses it, the safe direction.
 *    A member's destination listed as harmful counts as one of their failed
 *    links (decision 0053, linkTrustNoteFailure()).
 *
 *    ⚠️ The ONE function in this file that is not pure: it asks the provider
 *    (fn_url_reputation.php is loaded here, at call time, so loading this
 *    file stays pure).
 *
 * @param string               $destinationUrl The destination, already through validateRedirectDestination()
 * @param string               $occasion       'create', 'change', 'restore', 'recheck' or 'queued'
 * @param array<string, mixed> $options        Passed to urlReputationCheck(): 'redirectID' and 'userID'
 *                                             (recorded with a hit), and the tests' stand-ins
 * @return array{allowed: bool, deferred: bool, verdict: string, reason: string, message: string, httpCode: int, errorCode: string, provider: string, threatTypes: array<int, string>}
 */
function dynamicQrCheckDestinationSafety(string $destinationUrl, string $occasion, #[\SensitiveParameter] array $options = []): array
{
    if (!function_exists('urlReputationCheck')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_url_reputation.php';
    }

    $check = urlReputationCheck($destinationUrl, $occasion, $options);

    // ⏳ Decisions 0052 and 0053 (#185): no answer NOW - today's share of the
    //    cap is used up, or the provider is not answering - means the
    //    destination must WAIT for its check. It is never a plain
    //    let-through any more: 'allowed' is false, so a caller that does not
    //    know about waiting refuses (the safe direction); the create, change
    //    and lift flows queue it instead (fn_link_checks.php).
    //    #193 M2: the member's own daily allowance used up waits the same way.
    $deferred = ($check['verdict'] === 'unchecked' && ($check['allowed'] === true || $check['reason'] === 'cap_reached' || $check['reason'] === 'member_allowance'));

    // ⏸️ Decision 0053: a member's link listed as harmful may pause their
    //    trust (3 within 30 days by default). Not for an admin's lift, and
    //    not for an answer from the record (counted when it was first given).
    if ($check['verdict'] === 'unsafe' && $check['fromCache'] !== true && $occasion !== 'restore' && isset($options['userID']) && is_int($options['userID']) && $options['userID'] > 0 && function_exists('dbQuery')) {
        if (!function_exists('linkTrustNoteFailure')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        linkTrustNoteFailure($options['userID']);
    }

    // 📌 Each refusal is written as 'errorCode' => 'X', so
    //    tests/test_error_catalogue.php finds every code this can give.
    $refusal = ['httpCode' => 200, 'errorCode' => '', 'message' => ''];
    if ($deferred) {
        $refusal = ['httpCode' => 202, 'errorCode' => 'LINK_CHECK_QUEUED', 'message' => 'This destination could not be checked just now, so it waits for its link-safety check.'];
    } elseif ($check['allowed'] !== true) {
        $providerName = 'a link-safety service';
        $providers    = urlReputationProviders();
        if (isset($providers[$check['provider']])) {
            $providerName = $providers[$check['provider']]['name'];
        }
        if ($check['verdict'] === 'unsafe') {
            $refusal = ['httpCode' => 422, 'errorCode' => 'DESTINATION_UNSAFE', 'message' => 'This destination is listed as harmful (for example phishing or malware) by ' . $providerName . ', so it cannot be used for a dynamic code.'];
        } elseif ($check['reason'] === 'bad_request') {
            $refusal = ['httpCode' => 422, 'errorCode' => 'DESTINATION_NOT_CHECKABLE', 'message' => 'The link-safety service could not check this address (it may contain characters it does not accept), so it cannot be used for a dynamic code. Check the address and try again.'];
        } else {
            $refusal = ['httpCode' => 503, 'errorCode' => 'LINK_SAFETY_UNAVAILABLE', 'message' => 'The link-safety check is not working just now, so no destination can be checked. Please try again later.'];
        }
    }

    return [
        'allowed'     => ($check['allowed'] === true && !$deferred),
        'deferred'    => $deferred,
        'verdict'     => (string) $check['verdict'],
        'reason'      => (string) $check['reason'],
        'message'     => $refusal['message'],
        'httpCode'    => $refusal['httpCode'],
        'errorCode'   => $refusal['errorCode'],
        'provider'    => (string) $check['provider'],
        'threatTypes' => $check['threatTypes'],
    ];
}

/**
 * 🧭 What does a PATCH of one code mean? (The change, switch-off and
 *    switch-on flow, lead choice L2.) Decides everything without calling
 *    anybody. PURE.
 *
 *   - A suspended code refuses every change (409 REDIRECT_SUSPENDED).
 *   - Only an "active" code can be changed (409 REDIRECT_NOT_READY).
 *   - "destination_url" is checked again (400 INVALID_DESTINATION).
 *   - "active" must be true or false (400 INVALID_ACTIVE).
 *   - What Go2My.Link must point at afterwards: the destination while the
 *     code is on, the switched-off page while it is off. remoteTarget is that
 *     address when it differs from what Go2My.Link points at now, otherwise
 *     null (no call: for example a new destination while switched off is
 *     only saved here, and sent when the code is switched on).
 *   - checkDestination is what goes through the link-safety hook: a new
 *     destination, or the saved one when the code is switched back on.
 *
 * @param array<string, mixed> $row     The code (tblQRRedirects)
 * @param array<string, mixed> $body    The request: destination_url and/or active
 * @param array<string, mixed> $context 'allowHttp' (bool, redirect_allow_http), 'offPageUrl' (dynamicQrUnavailablePageUrl()),
 *                                      'shortLinkHosts' (the printed short-link host and the refused services) and
 *                                      'forceRemote' (bool: the code is out of step, so the target is always sent and
 *                                      "nothing changed" is never answered; round-nine review, Low 1)
 * @return array{ok: bool, httpCode: int, errorCode: string, message: string, nothing: bool, newDestination: string, newActive: bool, destinationChanged: bool, activeChanged: bool, remoteTarget: string|null, checkDestination: string}
 */
function dynamicQrPlanChange(array $row, array $body, array $context): array
{
    $plan = [
        'ok'                 => false,
        'httpCode'           => 200,
        'errorCode'          => '',
        'message'            => '',
        'nothing'            => false,
        'newDestination'     => '',
        'newActive'          => false,
        'destinationChanged' => false,
        'activeChanged'      => false,
        'remoteTarget'       => null,
        'checkDestination'   => '',
    ];

    // 📌 Each refusal is written as 'errorCode' => 'X', so
    //    tests/test_error_catalogue.php finds every code this can give.
    $refuse = static function (array $facts) use ($plan): array {
        $plan['httpCode']  = (int) $facts['httpCode'];
        $plan['errorCode'] = (string) $facts['errorCode'];
        $plan['message']   = (string) $facts['message'];
        return $plan;
    };

    // 🚫 1. A takedown cannot be edited or switched around by the owner.
    if (dynamicQrRowIsSuspended($row)) {
        return $refuse(['httpCode' => 409, 'errorCode' => 'REDIRECT_SUSPENDED', 'message' => 'This dynamic code has been suspended and cannot be changed. Contact support if you believe this is a mistake.']);
    }

    // ⏳ 2. Only a code Go2My.Link has confirmed.
    if (!isset($row['syncState']) || $row['syncState'] !== CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
        return $refuse(['httpCode' => 409, 'errorCode' => 'REDIRECT_NOT_READY', 'message' => 'This dynamic code was not confirmed by the link service, so it cannot be changed yet. It is being checked; contact support if this lasts more than a day.']);
    }

    $destinationProvided = array_key_exists('destination_url', $body);
    $activeProvided      = array_key_exists('active', $body);

    if (!$destinationProvided && !$activeProvided) {
        return $refuse(['httpCode' => 400, 'errorCode' => 'NO_FIELDS', 'message' => 'No updatable fields were supplied. Provide "destination_url" and/or "active".']);
    }

    $allowHttp = false;
    if (isset($context['allowHttp']) && $context['allowHttp'] === true) {
        $allowHttp = true;
    }
    $offPageUrl = '';
    if (isset($context['offPageUrl']) && is_string($context['offPageUrl'])) {
        $offPageUrl = $context['offPageUrl'];
    }
    $extraShortLinkHosts = [];
    if (isset($context['shortLinkHosts']) && is_array($context['shortLinkHosts'])) {
        $extraShortLinkHosts = $context['shortLinkHosts'];
    }

    $currentDestination = '';
    if (isset($row['destinationURL'])) {
        $currentDestination = (string) $row['destinationURL'];
    }
    $currentActive = (isset($row['isActive']) && (int) $row['isActive'] === 1);

    // 🎯 3. A new destination is checked again, every time.
    $newDestination = $currentDestination;
    if ($destinationProvided) {
        if (!is_string($body['destination_url'])) {
            return $refuse(['httpCode' => 400, 'errorCode' => 'INVALID_DESTINATION', 'message' => 'Field "destination_url" must be a string.']);
        }
        $checked = validateRedirectDestination(dynamicQrPrepareDestination($body['destination_url']), ['allow_http' => $allowHttp, 'extra_short_link_hosts' => $extraShortLinkHosts]);
        if (!$checked['valid']) {
            return $refuse(['httpCode' => 400, 'errorCode' => 'INVALID_DESTINATION', 'message' => (string) $checked['error']]);
        }
        $newDestination = $checked['normalized'];
        // 🔤 In the form Go2My.Link stores it (#181 Low 3), so the
        //    comparisons below and on Go2My.Link's reply are exact.
        if (function_exists('go2mylinkEncodeDestination')) {
            $newDestination = go2mylinkEncodeDestination($newDestination);
        }
    }

    // 🔘 4. "active" is a real true or false (never "false", 0 or 1).
    $newActive = $currentActive;
    if ($activeProvided) {
        if (!is_bool($body['active'])) {
            return $refuse(['httpCode' => 400, 'errorCode' => 'INVALID_ACTIVE', 'message' => 'Field "active" must be true or false.']);
        }
        $newActive = $body['active'];
    }

    $plan['newDestination']     = $newDestination;
    $plan['newActive']          = $newActive;
    $plan['destinationChanged'] = ($newDestination !== $currentDestination);
    $plan['activeChanged']      = ($newActive !== $currentActive);

    // 🧭 Round-nine review, Low 1: while the code is out of step Go2My.Link
    //    may be sending scans elsewhere, so a request that matches the row
    //    is still sent (and the mark cleared only on a confirmed answer).
    $forceRemote = (isset($context['forceRemote']) && $context['forceRemote'] === true);

    if (!$plan['destinationChanged'] && !$plan['activeChanged'] && !$forceRemote) {
        $plan['ok']      = true;
        $plan['nothing'] = true;
        return $plan;
    }

    // 📄 5. Switching off needs the page to point at.
    if (!$newActive && $plan['activeChanged'] && $offPageUrl === '') {
        return $refuse(['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Switching a dynamic code off is not available just now. Please try again later.']);
    }

    // 🌐 6. What Go2My.Link points at now, and afterwards.
    $remoteNow = $offPageUrl;
    if ($currentActive) {
        $remoteNow = $currentDestination;
    }
    $remoteNew = $offPageUrl;
    if ($newActive) {
        $remoteNew = $newDestination;
    }
    if (($remoteNew !== $remoteNow || $forceRemote) && $remoteNew !== '') {
        $plan['remoteTarget'] = $remoteNew;
    }

    // 🛡️ 7. Every change of where the code sends people goes through the hook.
    if ($plan['destinationChanged']) {
        $plan['checkDestination'] = $newDestination;
    } elseif (($plan['activeChanged'] || $forceRemote) && $newActive) {
        $plan['checkDestination'] = $newDestination;
    }

    $plan['ok'] = true;

    return $plan;
}

/**
 * 🧹 The tidy step's choice for a code left "pending" (its create answer was
 *    lost), from looking its short code up on Go2My.Link. PURE.
 *
 *   'recover' - Go2My.Link has a link with our code: settle it with the safe
 *               create (go2mylinkCreateLinkSafely()), which only ever marks
 *               it active on a confirmed short domain and otherwise holds it
 *               as "unconfirmed" for an admin - never a blind retry;
 *   'failed'  - Go2My.Link has no such link: nothing was made, so the row
 *               stops counting towards the owner's limit;
 *   'wait'    - the look-up could not answer: leave it pending (it keeps
 *               counting) and look again on the next run.
 *
 * @param array<string, mixed> $lookup A result from go2mylinkLookupLink()
 * @return string
 */
function dynamicQrTidyActionFor(array $lookup): string
{
    if (isset($lookup['ok']) && $lookup['ok'] === true) {
        return 'recover';
    }

    if (isset($lookup['reason']) && $lookup['reason'] === 'not_found') {
        return 'failed';
    }

    return 'wait';
}

/**
 * 🧾 A failed Go2My.Link call as the member's answer. Go2My.Link's own
 *    wording and the admin wording are never used. PURE.
 *
 *   rate_limited, paced   -> 429 LINK_SERVICE_BUSY (with its wait; paced = CueRCode's own pacing, #209)
 *   rejected              -> 422 LINK_SERVICE_REJECTED
 *   may have been done, or done but not confirmed (outcomeUnknown, or
 *   remoteExists)         -> 503 LINK_NOT_CONFIRMED
 *   anything else         -> 503 LINK_SERVICE_UNAVAILABLE ("try again later")
 *
 * @param array<string, mixed> $result   A failed result from fn_go2mylink.php
 * @param string               $occasion 'create' or 'change' (only the words differ)
 * @return array{httpCode: int, errorCode: string, message: string, retryAfter: int}
 */
function dynamicQrServiceErrorFacts(array $result, string $occasion = 'create'): array
{
    $reason = '';
    if (isset($result['reason']) && is_string($result['reason'])) {
        $reason = $result['reason'];
    }
    $retryAfter = 0;
    if (isset($result['retryAfter']) && is_int($result['retryAfter']) && $result['retryAfter'] > 0) {
        $retryAfter = $result['retryAfter'];
    }

    $message = 'The link service could not be reached just now. Please try again in a few minutes.';
    if (function_exists('go2mylinkReasonFacts')) {
        $message = go2mylinkReasonFacts($reason)['message'];
    }

    // ⏳ #209: held back by CueRCode's own pacing is "busy" too (nothing was sent).
    if ($reason === 'rate_limited' || $reason === 'paced') {
        return ['httpCode' => 429, 'errorCode' => 'LINK_SERVICE_BUSY', 'message' => $message, 'retryAfter' => $retryAfter];
    }

    if ($reason === 'rejected' || $reason === 'own_domain') {
        return ['httpCode' => 422, 'errorCode' => 'LINK_SERVICE_REJECTED', 'message' => $message, 'retryAfter' => 0];
    }

    $unknown = (isset($result['outcomeUnknown']) && $result['outcomeUnknown'] === true)
        || (isset($result['remoteExists']) && $result['remoteExists'] === true);
    if ($unknown) {
        $notConfirmed = 'The link service did not confirm the new dynamic code. It is checked again automatically and counts towards your limit until then. Please try again later.';
        if ($occasion === 'change') {
            $notConfirmed = 'The link service did not confirm the change, so nothing was changed here. Please try again in a few minutes.';
        }
        return ['httpCode' => 503, 'errorCode' => 'LINK_NOT_CONFIRMED', 'message' => $notConfirmed, 'retryAfter' => 0];
    }

    return ['httpCode' => 503, 'errorCode' => 'LINK_SERVICE_UNAVAILABLE', 'message' => $message, 'retryAfter' => 0];
}

/**
 * 🎫 The permission to draw ONE dynamic code as a picture, held for the rest
 *    of this request only. The create flow grants it for the code it has just
 *    made (after the ownership and state checks) and takes it back straight
 *    after drawing; buildPayload_dynamic_url() refuses without it. So no
 *    route that draws from typed-in details (generate, preview, bulk, the
 *    no-JavaScript form, or one added later) can ever draw a dynamic code:
 *    nothing a visitor sends can set it.
 *
 * @param string $action 'grant', 'revoke' or 'check'
 * @param string $uuid   The code's redirectUUID
 * @return bool grant/revoke: done; check: held
 */
function dynamicQrPayloadPermit(string $action, string $uuid): bool
{
    static $permits = [];

    $uuid = strtolower(trim($uuid));
    if (!isValidRedirectUuid($uuid)) {
        return false;
    }

    if ($action === 'grant') {
        $permits[$uuid] = true;
        return true;
    }

    if ($action === 'revoke') {
        unset($permits[$uuid]);
        return true;
    }

    return isset($permits[$uuid]);
}
