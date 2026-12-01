<?php
/**
 * ==============================================================================
 * 📄 CueRCode - Shared HTML Header Template
 * ==============================================================================
 *
 * Path: _includes/header.php
 *
 * Outputs the HTML document head, meta tags, CSS resources (Bootstrap,
 * FontAwesome, custom CSS), and the responsive navigation bar.
 *
 * Usage: Include this file after bootstrap.php in any page that renders HTML.
 *   require_once CUERCODE_INCLUDES_DIR . 'header.php';
 *
 * Expected variables (set before including):
 *   $pageTitle       (string) Page-specific title (appended to site name)
 *   $pageDescription (string) Meta description for this page
 *   $bodyClass       (string) Additional CSS classes for <body> tag
 *   $pageCSS         (array)  Additional CSS file paths to include
 *   $pageNoIndex     (bool)   true = keep the page out of search results
 *                             (noindex, no canonical link) - #137
 *
 * @package     CueRCode
 * @subpackage  Templates
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 1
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
// 🏷️ #206 M1: versioned addresses for the site's own files (cuercodeAssetUrl())
//    and the inline "scripts run" mark. The start-up code loads this file;
//    this covers a page or test that includes the header without it.
// ==============================================================================
if (!function_exists('cuercodeAssetUrl')) {
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_assets.php';
}

// ==============================================================================
// ⚙️ Page Variables (with defaults)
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
    $result = getConfig('site_tagline', 'Advanced QR Code Generator');
    if (isset($result)) {
        $siteTagline = $result;
    } else {
        $siteTagline = 'Advanced QR Code Generator';
    }
} else {
    $siteTagline = 'Advanced QR Code Generator';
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
    $result = getConfig('primary_color', '#2c7a7b');
    if (isset($result)) {
        $primaryColor = $result;
    } else {
        $primaryColor = '#2c7a7b';
    }
} else {
    $primaryColor = '#2c7a7b';
}

if (isset($pageTitle)) {
    $pageTitle = $pageTitle . ' | ' . $siteName;
} else {
    $pageTitle = $siteName . ' - ' . $siteTagline;
}

if (isset($pageDescription)) {
    // $pageDescription already set
} else {
    if (function_exists('getConfig')) {
        $result = getConfig('site_description', '');
        if (isset($result)) {
            $pageDescription = $result;
        } else {
            $pageDescription = '';
        }
    } else {
        $pageDescription = '';
    }
}

if (isset($bodyClass)) {
    // $bodyClass already set
} else {
    $bodyClass = '';
}

if (isset($pageCSS)) {
    // $pageCSS already set
} else {
    $pageCSS = [];
}

// ==============================================================================
// 🔗 Canonical address for this page (#137)
// ==============================================================================
// Built from the request PATH only. The query string is dropped so one-time
// tokens (reset-password, verify-email) and tracking tags never end up in the
// canonical link, og:url or a social share preview. Web addresses on this site
// never end in ".php", so a direct "/privacy.php" request still canonicalises
// to "/privacy", and "/developers/index.php" to "/developers/".
// ==============================================================================
if (isset($_SERVER['REQUEST_URI'])) {
    $canonicalPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
} else {
    $canonicalPath = '/';
}
if (!is_string($canonicalPath) || $canonicalPath === '') {
    $canonicalPath = '/';
}
if (str_ends_with($canonicalPath, '/index.php')) {
    // 📂 "/x/index.php" → "/x/"
    $canonicalPath = substr($canonicalPath, 0, -strlen('index.php'));
} elseif (str_ends_with($canonicalPath, '.php')) {
    // 📄 "/privacy.php" → "/privacy"
    $canonicalPath = substr($canonicalPath, 0, -strlen('.php'));
}
$canonicalURL = rtrim($siteURL, '/') . $canonicalPath;

// 🚫 Keep this page out of search results? Pages set $pageNoIndex = true before
//    including this header (error pages, the account area, one-time-link pages).
//    Such pages get <meta name="robots" content="noindex"> and no canonical link.
if (isset($pageNoIndex) && $pageNoIndex === true) {
    $pageNoIndex = true;
} else {
    $pageNoIndex = false;
}

// ==============================================================================
// 🧭 Which main-nav link is the current page? (#137)
// ==============================================================================
// Worked out from the canonical path so every page gets a "you are here" cue
// (an "active" class plus aria-current="page") without each page having to
// set a variable. Pages outside the four nav sections highlight nothing.
// ==============================================================================
if ($canonicalPath === '/') {
    $navActiveKey = 'generator';
} elseif (str_starts_with($canonicalPath, '/developers')) {
    $navActiveKey = 'developers';
} elseif (str_starts_with($canonicalPath, '/api/docs')) {
    $navActiveKey = 'apidocs';
} elseif (str_starts_with($canonicalPath, '/pricing')) {
    $navActiveKey = 'pricing';
} else {
    $navActiveKey = '';
}

// 🔤 CSRF meta tag for AJAX requests
if (function_exists('csrfMeta')) {
    $csrfMeta = csrfMeta();
} else {
    $csrfMeta = '';
}

// 🐛 Debug mode check
if (function_exists('isDebugMode')) {
    $isDebug = isDebugMode();
} else {
    $isDebug = false;
}

// ==============================================================================
// 👤 Logged-in user indicator (ProjectBrief §11.4, Epic E3 stage 2b, #52/#14)
// ==============================================================================
// currentUser() is now loaded globally by bootstrap.php (fn_auth.php) for
// every page - not just the JSON API - specifically so this navbar can show
// the correct state on every request without each page remembering its own
// require_once boilerplate.
// ==============================================================================
if (function_exists('currentUser')) {
    $headerCurrentUser = currentUser();
} else {
    $headerCurrentUser = null;
}

if ($headerCurrentUser !== null) {
    $headerUserEmail = $headerCurrentUser['email'];
    if (!empty($headerCurrentUser['displayName'])) {
        $headerUserDisplayName = $headerCurrentUser['displayName'];
    } else {
        $headerUserDisplayName = $headerUserEmail;
    }
    if (function_exists('resolveAvatarUrl')) {
        // 🖼️ Decision 0100: Gravatar only when this member switched it on.
        $headerUseGravatar = false;
        if (function_exists('userGravatarChosen')) {
            $headerUseGravatar = userGravatarChosen((int) $headerCurrentUser['userID']);
        }
        $headerAvatarPath = null;
        if (isset($headerCurrentUser['avatarPath'])) {
            $headerAvatarPath = $headerCurrentUser['avatarPath'];
        }
        $headerAvatarUrl = resolveAvatarUrl($headerAvatarPath, $headerUserEmail, 40, $headerUseGravatar, (string) $headerUserDisplayName);
    } else {
        $headerAvatarUrl = cuercodeAssetUrl('/assets/img/branding/avatar-default.svg');
    }
} else {
    $headerUserEmail       = '';
    $headerUserDisplayName = '';
    $headerAvatarUrl       = cuercodeAssetUrl('/assets/img/branding/avatar-default.svg');
}

// ==============================================================================
// 🛡️ "Admin" menu item - Global Admins only (task 7n Phase 1B, #31)
// ==============================================================================
// currentUser() returns the account's platform role (roleID). Only when SOME
// role is set (staff accounts - rare) is fn_admin.php loaded to ask whether it
// is the Global Admin role, so ordinary visitors never load the admin code.
// This link is only a convenience: every admin page checks access again,
// fresh from the database, with requireGlobalAdminPage().
// ==============================================================================
$headerShowAdminLink = false;

if ($headerCurrentUser !== null && isset($headerCurrentUser['roleID']) && $headerCurrentUser['roleID'] !== null) {
    $headerAdminFunctions = CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';
    if (is_file($headerAdminFunctions)) {
        require_once $headerAdminFunctions;
    }
    if (function_exists('adminRoleIsGlobalAdmin') && adminRoleIsGlobalAdmin($headerCurrentUser['roleID'])) {
        $headerShowAdminLink = true;
    }
}

// ==============================================================================
// ❓ Decision 0085: a copy that cannot tell which copy it is shows its pages,
//    but sends no email, takes no payments and calls no outside service. A
//    signed-in Global Admin sees why, in red, at the top of every page (the
//    admin pages say it too, _includes/admin_nav.php). Visitors never do.
// ==============================================================================
$headerCopyUnknownNotice = '';
if ($headerShowAdminLink && function_exists('siteCopyCurrent') && !siteCopyIsKnown(siteCopyCurrent())) {
    $headerCopyUnknownNotice = 'This copy of the site is running in safe mode: ' . siteCopyUnknownAdvice();
}
?>
<!DOCTYPE html>
<html lang="en-GB" data-bs-theme="auto">
<head>
    <?php /* ====================================================================
         📄 Character Encoding and Viewport
         @see https://developer.mozilla.org/en-US/docs/Web/HTML/Element/meta
         ==================================================================== */ ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">

    <?php /* ====================================================================
         📝 Page Title and Description
         ==================================================================== */ ?>
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="description" content="<?php echo htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8'); ?>">

    <?php /* ====================================================================
         🎨 Theme Colour (status bar colour on mobile)
         @see https://developer.mozilla.org/en-US/docs/Web/HTML/Element/meta/name/theme-color
         ==================================================================== */ ?>
    <meta name="theme-color" content="<?php echo htmlspecialchars($primaryColor, ENT_QUOTES, 'UTF-8'); ?>" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1a4a4a" media="(prefers-color-scheme: dark)">

    <?php /* ====================================================================
         🔗 Canonical URL and Open Graph
         @see https://ogp.me/
         ==================================================================== */ ?>
<?php if ($pageNoIndex === true) { ?>
    <meta name="robots" content="noindex">
<?php } else { ?>
    <link rel="canonical" href="<?php echo htmlspecialchars($canonicalURL, ENT_QUOTES, 'UTF-8'); ?>">
<?php } ?>
    <meta property="og:site_name" content="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:locale" content="en_GB">
    <meta property="og:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?php echo htmlspecialchars($canonicalURL, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars(rtrim($siteURL, '/'), ENT_QUOTES, 'UTF-8'); ?>/assets/img/branding/og-image.png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?php echo htmlspecialchars($siteName . ' - ' . $siteTagline, ENT_QUOTES, 'UTF-8'); ?>">

    <?php /* Twitter Card */ ?>
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:description" content="<?php echo htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="twitter:image" content="<?php echo htmlspecialchars(rtrim($siteURL, '/'), ENT_QUOTES, 'UTF-8'); ?>/assets/img/branding/og-image.png">

    <?php /* ====================================================================
         🖼️ Favicon and Icons
         @see https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/rel#icon
         ==================================================================== */ ?>
    <link rel="icon" href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/favicon.ico'), ENT_QUOTES, 'UTF-8'); ?>" sizes="any">
    <link rel="icon" href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/favicon.svg'), ENT_QUOTES, 'UTF-8'); ?>" type="image/svg+xml">
    <link rel="icon" href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/favicon-32.png'), ENT_QUOTES, 'UTF-8'); ?>" type="image/png" sizes="32x32">
    <link rel="icon" href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/favicon-16.png'), ENT_QUOTES, 'UTF-8'); ?>" type="image/png" sizes="16x16">
    <link rel="apple-touch-icon" href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/apple-touch-icon.png'), ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="manifest" href="/manifest.json">

    <?php /* ====================================================================
         🛡️ CSRF Token (for AJAX requests)
         ==================================================================== */ ?>
    <?php echo $csrfMeta . PHP_EOL; ?>

    <?php /* ====================================================================
         🎨 CSS: Bootstrap 5.3 (CDN with local fallback)
         @see https://getbootstrap.com/docs/5.3/getting-started/introduction/
         ==================================================================== */ ?>
    <?php /* 🔒 F-004 (SRI, DS-4): hash copied verbatim from
         public_html_landing/index.php (same pinned version, bootstrap@5.3.3) */ ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous"
          id="bootstrap-css">
    <?php /* ====================================================================
         🎨 CSS: FontAwesome (CDN with local fallback)
         @see https://fontawesome.com/docs
         ==================================================================== */ ?>
    <?php /* TODO F-004: capture SRI hash for font-awesome@6.5.1 at live deploy —
         public_html_landing/index.php does not reference FontAwesome, so no
         existing verified hash can be safely copied for this version. Do NOT
         guess a hash: an incorrect integrity value BLOCKS the resource. */ ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
          rel="stylesheet"
          crossorigin="anonymous"
          id="fontawesome-css">
    <?php /* ====================================================================
         🔄 M6 (#219): the committed copies of both styles, used at once when the
         CDN copies did not arrive. With JavaScript, the script below checks as
         soon as the two links above have loaded or failed. Without it, the
         <noscript> links load the same files (a second copy of identical
         rules when the CDN is reachable). Both come BEFORE the site's own
         stylesheet, which must keep the last word.
         ==================================================================== */ ?>
    <noscript>
        <link href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/vendor/bootstrap/css/bootstrap.min.css'), ENT_QUOTES, 'UTF-8'); ?>" rel="stylesheet">
        <link href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/vendor/fontawesome/css/all.min.css'), ENT_QUOTES, 'UTF-8'); ?>" rel="stylesheet">
    </noscript>
    <script src="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/js/cuercode-fallback-css.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <?php /* ====================================================================
         🎨 CSS: Custom CueRCode Styles
         ==================================================================== */ ?>
    <link href="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/css/cuercode.css'), ENT_QUOTES, 'UTF-8'); ?>" rel="stylesheet">

    <?php /* 🎨 Additional page-specific CSS */ ?>
    <?php foreach ($pageCSS as $cssFile) { ?>
    <link href="<?php echo htmlspecialchars(cuercodeAssetUrl((string) $cssFile), ENT_QUOTES, 'UTF-8'); ?>" rel="stylesheet">
    <?php } ?>

    <?php /* ====================================================================
         ✅ #198 / #206 M1: mark the page "scripts run", so cuercode.css shows
         the no-JavaScript versions of controls only when scripts do NOT run.
         The ONE inline script in the shared parts: inline so an old cached
         copy of a file can never leave the mark off a new page. The admin
         area's policy allows exactly this text by its fingerprint
         (cuercodeScriptMarkCspSource()); nothing may be added inside it.
         ==================================================================== */ ?>
    <script><?php echo CUERCODE_SCRIPT_MARK_JS; ?></script>
    <?php /* ====================================================================
         🎨 Early page setup: light/dark mode and the colourblind palette
         (FG-023), applied before first paint. It must stay
         here as a blocking file script. No other inline scripts in this file:
         the admin area refuses them (#154).
         @see https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-color-scheme
         ==================================================================== */ ?>
    <script src="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/js/cuercode-head.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
</head>
<body class="<?php echo htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8'); ?>">
    <a href="#main-content" class="visually-hidden-focusable">Skip to main content</a>

    <?php /* ====================================================================
         🧭 Navigation Bar
         @see https://getbootstrap.com/docs/5.3/components/navbar/
         ==================================================================== */ ?>
    <nav class="navbar navbar-expand-lg sticky-top navbar-cuercode" data-bs-theme="dark">
        <div class="container">
            <?php /* 🏠 Brand / Logo */ ?>
            <a class="navbar-brand fw-bold d-inline-flex align-items-center" href="/">
                <?php /* 🏷️ Real logo mark (#137) - decorative (alt=""), because the
                         site name follows as text. Sits on a white tile so the
                         navy/cyan mark stays readable on the teal navbar. */ ?>
                <img src="<?php echo htmlspecialchars(cuercodeAssetUrl('/assets/img/branding/logo-mark.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt=""
                     width="28" height="28" class="navbar-logo-mark me-2">
                <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>
            </a>

            <?php /* 📱 Mobile toggle button */ ?>
            <button class="navbar-toggler" type="button"
                    data-bs-toggle="collapse" data-bs-target="#navbarMain"
                    aria-controls="navbarMain" aria-expanded="false"
                    aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <?php /* 📋 Navigation Links */ ?>
            <div class="collapse navbar-collapse" id="navbarMain">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <li class="nav-item">
                        <a class="nav-link<?php if ($navActiveKey === 'generator') { echo ' active'; } ?>" href="/"<?php if ($navActiveKey === 'generator') { echo ' aria-current="page"'; } ?>>
                            <i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i> Generator
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link<?php if ($navActiveKey === 'developers') { echo ' active'; } ?>" href="/developers/"<?php if ($navActiveKey === 'developers') { echo ' aria-current="page"'; } ?>>
                            <i class="fa-solid fa-code me-1" aria-hidden="true"></i> Developers
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link<?php if ($navActiveKey === 'apidocs') { echo ' active'; } ?>" href="/api/docs/"<?php if ($navActiveKey === 'apidocs') { echo ' aria-current="page"'; } ?>>
                            <i class="fa-solid fa-book me-1" aria-hidden="true"></i> API Docs
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link<?php if ($navActiveKey === 'pricing') { echo ' active'; } ?>" href="/pricing/"<?php if ($navActiveKey === 'pricing') { echo ' aria-current="page"'; } ?>>
                            <i class="fa-solid fa-tags me-1" aria-hidden="true"></i> Pricing
                        </a>
                    </li>
                </ul>

                <?php /* 🔧 Right-side items */ ?>
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                    <?php /* ====================================================
                         ♿ Colourblind-friendly palette picker (FG-023)
                         A Bootstrap dropdown of menuitemradio options.
                         JS (cuercode-common.js) persists the choice in
                         localStorage and toggles the data-cuercode-cvd
                         attribute on <html>; the pre-paint block in <head>
                         re-applies it on load. Keyboard operable via the
                         native <button>s + Bootstrap's dropdown arrow keys.
                         @see https://getbootstrap.com/docs/5.3/components/dropdowns/
                         ==================================================== */ ?>
                    <li class="nav-item dropdown cuercode-needs-js">
                        <button class="btn btn-link nav-link dropdown-toggle" id="cvd-toggle"
                                type="button" data-bs-toggle="dropdown" aria-expanded="false"
                                title="Colourblind-friendly palette"
                                aria-label="Colourblind palette">
                            <i class="fa-solid fa-eye-low-vision" aria-hidden="true"></i>
                            <span class="d-lg-none ms-2">Colourblind palette</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" role="menu"
                            aria-label="Colourblind-friendly palette">
                            <li role="presentation">
                                <button class="dropdown-item cvd-option" type="button"
                                        role="menuitemradio" aria-checked="true"
                                        data-cvd="none">
                                    <i class="fa-solid fa-check cvd-check me-2" aria-hidden="true"></i>None (default)
                                </button>
                            </li>
                            <li role="presentation">
                                <button class="dropdown-item cvd-option" type="button"
                                        role="menuitemradio" aria-checked="false"
                                        data-cvd="protanopia">
                                    <i class="fa-solid fa-check cvd-check me-2" aria-hidden="true"></i>Protanopia (red-blind)
                                </button>
                            </li>
                            <li role="presentation">
                                <button class="dropdown-item cvd-option" type="button"
                                        role="menuitemradio" aria-checked="false"
                                        data-cvd="deuteranopia">
                                    <i class="fa-solid fa-check cvd-check me-2" aria-hidden="true"></i>Deuteranopia (green-blind)
                                </button>
                            </li>
                            <li role="presentation">
                                <button class="dropdown-item cvd-option" type="button"
                                        role="menuitemradio" aria-checked="false"
                                        data-cvd="tritanopia">
                                    <i class="fa-solid fa-check cvd-check me-2" aria-hidden="true"></i>Tritanopia (blue-blind)
                                </button>
                            </li>
                        </ul>
                    </li>

                    <?php /* 🌙 Dark/Light Mode Toggle (needs JavaScript, so hidden without it) */ ?>
                    <li class="nav-item cuercode-needs-js">
                        <button class="btn btn-link nav-link" id="theme-toggle"
                                title="Dark / light mode" aria-label="Dark / light mode">
                            <i class="fa-solid fa-moon" aria-hidden="true"></i>
                            <span class="d-lg-none ms-2">Dark / light mode</span>
                        </button>
                    </li>

                    <?php /* ====================================================
                         👤 Logged-in user indicator (ProjectBrief §11.4,
                         Epic E3 stage 2b, #52/#14/#23) - avatar + name +
                         dropdown when authenticated; Sign in / Sign up links
                         when anonymous. Mirrors the CVD picker's Bootstrap
                         dropdown markup above for consistent keyboard/aria
                         behaviour (native <button> + data-bs-toggle, arrow-key
                         navigation handled by Bootstrap's bundled JS).
                         @see https://getbootstrap.com/docs/5.3/components/dropdowns/
                         ==================================================== */ ?>
                    <?php if ($headerCurrentUser !== null) { ?>
                    <li class="nav-item dropdown">
                        <button class="btn btn-link nav-link dropdown-toggle d-flex align-items-center gap-2"
                                id="account-nav-toggle" type="button" data-bs-toggle="dropdown"
                                aria-expanded="false" aria-label="Account menu for <?php echo htmlspecialchars($headerUserDisplayName, ENT_QUOTES, 'UTF-8'); ?>">
                            <img src="<?php echo htmlspecialchars($headerAvatarUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                 alt="" width="28" height="28" class="rounded-circle"
                                 data-cuercode-fallback="avatar">
                            <span class="d-none d-md-inline cuercode-account-name"><?php echo htmlspecialchars($headerUserDisplayName, ENT_QUOTES, 'UTF-8'); ?></span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" role="menu" aria-label="Account menu">
                            <li role="presentation">
                                <a class="dropdown-item" role="menuitem" href="/account/">
                                    <i class="fa-solid fa-user me-2" aria-hidden="true"></i>Account
                                </a>
                            </li>
                            <li role="presentation">
                                <a class="dropdown-item" role="menuitem" href="/account/#library-section">
                                    <i class="fa-solid fa-layer-group me-2" aria-hidden="true"></i>Saved codes
                                </a>
                            </li>
                            <?php if ($headerShowAdminLink) { ?>
                            <li role="presentation">
                                <a class="dropdown-item" role="menuitem" href="/admin/">
                                    <i class="fa-solid fa-user-shield me-2" aria-hidden="true"></i>Admin
                                </a>
                            </li>
                            <?php } ?>
                            <li role="presentation"><hr class="dropdown-divider"></li>
                            <li role="presentation">
                                <form method="POST" action="/account/" class="px-3">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="logout_submit" value="1">
                                    <button type="submit" class="dropdown-item ps-0" role="menuitem">
                                        <i class="fa-solid fa-right-from-bracket me-2" aria-hidden="true"></i>Sign out
                                    </button>
                                </form>
                            </li>
                        </ul>
                    </li>
                    <?php } else { ?>
                    <li class="nav-item">
                        <a class="nav-link" href="/login/">
                            <i class="fa-solid fa-right-to-bracket me-1" aria-hidden="true"></i> Sign in
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="/register/">
                            <i class="fa-solid fa-user-plus me-1" aria-hidden="true"></i> Sign up
                        </a>
                    </li>
                    <?php } ?>
                </ul>
            </div>
        </div>
    </nav>

    <?php /* ====================================================================
         📄 Main Content Container
         ==================================================================== */ ?>
    <main id="main-content">
    <?php if ($headerCopyUnknownNotice !== '') { ?>
    <div class="container mt-3">
        <div class="alert alert-danger" role="alert" id="site-copy-unknown-banner">
            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
            <?php echo htmlspecialchars($headerCopyUnknownNotice, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    </div>
    <?php } ?>
