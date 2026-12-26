<?php
/**
 * ==============================================================================
 * 👤 CueRCode - Account Dashboard (Epic E3 stage 2b, #52/#23/#24)
 * ==============================================================================
 *
 * Path: public_html/account/index.php
 *
 * The logged-in account dashboard: profile (display name + avatar per
 * ProjectBrief §11.4), the saved-codes library (list/preview/download/
 * delete + plan usage indicator), active-session management (list/revoke/
 * sign-out-everywhere), a change-password form, and sign-out.
 *
 * Also hosts a **"Your data"** section (GDPR/CCPA data-subject rights, #37,
 * epic #52): a plain "Download my data" link (a browser-navigable download,
 * not an AJAX call - see public_html/account/export/index.php) and a
 * "Delete my account" erasure flow requiring the current password, an
 * "I understand this is irreversible" checkbox, AND typing the literal word
 * DELETE - see eraseUserAccount() (fn_api_account.php) for exactly what is
 * anonymized vs. retained. A successful erasure redirects to /login/?erased=1
 * (there is no "stay on this page" outcome - the account no longer has
 * anything left here to show).
 *
 * Also hosts the self-service **API keys** section (Epic E7 stage 1, #54):
 * create (name + scope checkboxes, full key shown ONCE with a copy affordance
 * and a role="alert" one-time-secret warning), list (prefix/name/scopes/
 * last-used/rotate/revoke), respecting the plan `api_keys` cap. Every action
 * has BOTH a no-JS <form> fallback (calling the SAME engine functions in
 * fn_api_keys.php the JSON API handlers call into) and a JS-enhanced AJAX
 * path - identical convention to every other section on this page.
 *
 * Requires authentication - an anonymous visitor is redirected to
 * /login/?next=/account/ before any account data is touched.
 *
 * Every mutating action on this page (profile update, avatar upload/remove,
 * password change, session revoke, saved-code delete, saving or deleting a
 * code not saved, how long unsaved codes are kept, sign-out) has BOTH:
 *   - A no-JS <form method="POST"> fallback handled directly on this page,
 *     calling the SAME engine functions (fn_api_account.php / fn_auth.php)
 *     the JSON API handlers call into, gated by validateCSRFToken($_POST).
 *   - A JS-enhanced AJAX path (cuercode-account-dashboard.js) calling the
 *     corresponding /api/v1/... JSON endpoint with the X-CSRF-Token header,
 *     for a no-reload experience.
 *
 * OWN-SCOPED SECURITY: every action below operates ONLY on
 * $currentUserId (resolved from currentUser(), i.e. the visitor's OWN
 * session) - there is no field on this page that can target another
 * account's data. Saved-code ownership is re-checked via
 * qrCodeIsWritableBy()/fetchQrCodeRowByUuid() (fn_api_qrcodes.php) before any
 * delete, exactly like the JSON API does.
 *
 * @package     CueRCode
 * @subpackage  Pages / Account
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (Epic E3 stage 2b, #52/#23/#24)
 * @see         _functions/fn_auth.php         - currentUser(), logoutCurrentUser(), resolveAvatarUrl()
 * @see         _functions/fn_api_account.php  - profile/avatar/session/password engine functions
 * @see         _functions/fn_api_qrcodes.php  - fetchQrCodeRowByUuid(), qrCodeIsWritableBy()
 * @see         _functions/fn_features.php     - planForUser(), limitFor(), resolveUpgradeUrl()
 * @see         public_html/assets/js/cuercode-account-dashboard.js
 */

// ==============================================================================
// 🚀 Load Application Bootstrap
// ==============================================================================
require_once __DIR__ . '/../../_includes/bootstrap.php';

// ==============================================================================
// 📦 Load account + saved-codes function files
// ==============================================================================
// Not loaded by bootstrap.php by default (only the API router's own file
// list loads them) - mirrors public_html/index.php's own convention of
// require_once-ing its page-specific function files here.
// ==============================================================================
$accountFunctionFiles = [
    'fn_api_qrcodes.php',
    'fn_api_account.php',
    'fn_api_keys.php',
    'fn_dynamic_qr_member.php', // 🔗 WP4d (#167): the "Dynamic codes" link below
    'fn_code_retention.php',    // 🗓️ #232: codes not saved, and how long they are kept
];

foreach ($accountFunctionFiles as $accountFile) {
    $accountFilePath = CUERCODE_FUNCTIONS_DIR . $accountFile;
    if (file_exists($accountFilePath)) {
        require_once $accountFilePath;
    }
}

// ==============================================================================
// 🛡️ requireAuth (UI variant) - redirect to /login/ instead of a 401 JSON reply
// ==============================================================================

$currentUserData = function_exists('currentUser') ? currentUser() : null;

if ($currentUserData === null) {
    header('Location: /login/?next=' . rawurlencode('/account/'));
    exit;
}

$currentUserId = $currentUserData['userID'];

if (isset($_SESSION[CUERCODE_SESSION_TOKEN_KEY])) {
    $currentSessionToken = (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY];
} else {
    $currentSessionToken = null;
}

// ==============================================================================
// 📤 Handle Non-JS Form POST Actions (Graceful Degradation)
// ==============================================================================
// Each action is distinguished by its own hidden marker field. Every branch
// independently re-validates the CSRF token from $_POST - there is no shared
// "already validated" flag carried between branches.
// ==============================================================================

$profileMessage  = null; // ['success' => bool, 'text' => string]
$passwordMessage = null;
$sessionMessage  = null;
$qrMessage       = null;
$unsavedMessage  = null; // 🗓️ #232: the "Codes you have not saved" section
$shortLinkMessage = null; // 🔗 Decision 0134: the "Short links" section
$apiKeyMessage   = null;
$ssoMessage      = null; // Epic E2, #55/#19/#20/#28 - linked-provider unlink feedback
$eraseMessage    = null; // #37/#52 - GDPR/CCPA account-erasure feedback (only ever populated on FAILURE - success redirects away)
$logoutRequested = false;

// 📌 Epic E7 stage 1 (#54): holds the FULL raw key from a just-created or
// just-rotated key, rendered ONCE in this same request's response body
// (never via a redirect/query string - that would leak the secret into
// browser history/referrer/server logs). null on every other request.
$oneTimeApiKeySecret = null; // ['id','api_key','prefix','name']

/**
 * ⏳ When an API key ends, or ended, in words (#236). The same words as
 *    apiKeyEndWords() in cuercode-account-dashboard.js.
 *
 * @param array<string, mixed> $key One item of listApiKeysForUser()
 * @return string '' when there is nothing to say
 */
function accountApiKeyEndWords(array $key): string
{
    if ($key['status'] === 'replaced' && $key['expires_at'] !== null) {
        return 'Works until ' . siteFormatDatabaseTime((string) $key['expires_at'], 'j M Y H:i');
    }
    if ($key['status'] === 'active' && $key['expires_at'] !== null) {
        return 'Ends ' . siteFormatDatabaseTime((string) $key['expires_at'], 'j M Y');
    }
    if ($key['status'] === 'expired' && $key['expired_at'] !== null) {
        $words = 'Ended ' . siteFormatDatabaseTime((string) $key['expired_at'], 'j M Y');
        if ($key['ended_reason'] === 'unused') {
            return $words . ', because it had not been used';
        }
        if ($key['ended_reason'] === 'overlap_ended') {
            return $words . ', after it was replaced';
        }
        return $words;
    }
    if ($key['status'] === 'revoked' && $key['deactivated_at'] !== null) {
        $words = 'Stopped ' . siteFormatDatabaseTime((string) $key['deactivated_at'], 'j M Y');
        if ($key['ended_reason'] === 'ended_by_admin') {
            return $words . ' by CueRCode. Contact us if you did not expect this';
        }
        return $words;
    }

    return '';
}

/**
 * 📊 How much an API key is used, in words (#236). The same words as
 *    apiKeyUseWords() in cuercode-account-dashboard.js.
 *
 * @param array<string, mixed> $key One item of listApiKeysForUser()
 * @return string '' when there is nothing to say
 */
function accountApiKeyUseWords(array $key): string
{
    $words = [];
    if ($key['request_count'] !== null) {
        $words[] = 'Calls: ' . number_format((int) $key['request_count']) . ' in total';
        if ($key['calls_last_24h'] !== null && $key['is_active']) {
            $words[] = number_format((int) $key['calls_last_24h']) . ' in the last 24 hours';
        }
    }
    if (!$key['is_active'] && $key['last_refused_at'] !== null) {
        $words[] = 'A program still tried it on ' . siteFormatDatabaseTime((string) $key['last_refused_at'], 'j M Y H:i') . ', after it had stopped';
    }

    return implode(' · ', $words);
}

/**
 * 🛡️ Validate the CSRF token from the current $_POST body.
 *
 * FAILS CLOSED (SECURITY.md F-028 hardening): if validateCSRFToken() is
 * somehow undefined (e.g. fn_csrf.php did not load), every POST action on
 * this page is refused rather than silently permitted - matches
 * public_html/auth/index.php's equivalent gate
 * (`!function_exists('validateCSRFToken') || !validateCSRFToken(...)`),
 * which already fails closed. Previously this returned `true` in that
 * branch, which would have waved through EVERY state-changing action on the
 * account dashboard (profile update, password change, session revoke,
 * SSO unlink, API key create/rotate/revoke, ...) with no CSRF check at all -
 * low-likelihood (fn_csrf.php is always loaded by bootstrap.php in every
 * real deployment) but a fail-OPEN default is the wrong posture for a
 * security control.
 *
 * @return bool
 */
function accountPagePostCsrfValid(): bool
{
    if (isset($_POST['csrf_token'])) {
        $token = (string) $_POST['csrf_token'];
    } else {
        $token = '';
    }

    if (!function_exists('validateCSRFToken')) {
        return false;
    }

    return validateCSRFToken($token);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ------------------------------------------------------------------
    // 📝 Profile update (display name + optional avatar upload)
    // ------------------------------------------------------------------
    if (isset($_POST['profile_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $profileMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $newDisplayName = isset($_POST['display_name']) ? trim((string) $_POST['display_name']) : '';

            if (mb_strlen($newDisplayName) > CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN) {
                $profileMessage = ['success' => false, 'text' => 'Display name is too long (maximum ' . CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN . ' characters).'];
            } else {
                $displayNameOk = updateUserDisplayName($currentUserId, $newDisplayName);
                $avatarOk      = true;
                $avatarError   = null;

                // 🖼️ An avatar file is optional on this form - only process
                // it when the visitor actually chose one.
                if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $avatarValidation = validateAvatarFileUpload($_FILES['avatar']);

                    if (!$avatarValidation['valid']) {
                        $avatarOk    = false;
                        $avatarError = $avatarValidation['error'];
                    } else {
                        $storedPath = storeUserAvatarFile($currentUserId, (string) $avatarValidation['tmpPath'], (string) $avatarValidation['extension']);

                        if ($storedPath === null || !setUserAvatarPath($currentUserId, $storedPath)) {
                            $avatarOk    = false;
                            $avatarError = 'Your avatar could not be saved. Please try again.';
                        }
                    }
                }

                if ($displayNameOk && $avatarOk) {
                    $profileMessage = ['success' => true, 'text' => 'Profile updated successfully.'];
                    if (function_exists('logActivity')) {
                        logActivity('profile_updated', 'User updated their own profile (no-JS form)', 'user', $currentUserId, []);
                    }
                } else {
                    $profileMessage = ['success' => false, 'text' => $avatarError ?? 'Your profile could not be fully updated. Please try again.'];
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // 🗑️ Remove current avatar
    // ------------------------------------------------------------------
    if (isset($_POST['avatar_remove_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $profileMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            // 🔒 The path first; the file only when that was allowed.
            if (setUserAvatarPath($currentUserId, null)) {
                deleteUserAvatarFiles($currentUserId);
                $profileMessage = ['success' => true, 'text' => 'Avatar removed.'];
            } else {
                $profileMessage = ['success' => false, 'text' => 'Your avatar could not be removed. Please try again.'];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🔑 Change password
    // ------------------------------------------------------------------
    if (isset($_POST['change_password_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $passwordMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $currentPw = isset($_POST['current_password']) ? (string) $_POST['current_password'] : '';
            $newPw     = isset($_POST['new_password']) ? (string) $_POST['new_password'] : '';
            $confirmPw = isset($_POST['new_password_confirm']) ? (string) $_POST['new_password_confirm'] : '';

            if ($currentPw === '' || $newPw === '') {
                $passwordMessage = ['success' => false, 'text' => 'All password fields are required.'];
            } elseif ($newPw !== $confirmPw) {
                $passwordMessage = ['success' => false, 'text' => 'New passwords do not match.'];
            } else {
                $pwResult = changeUserPassword($currentUserId, $currentPw, $newPw, $currentSessionToken);
                $passwordMessage = ['success' => $pwResult['success'], 'text' => $pwResult['message']];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🚫 Revoke ONE session
    // ------------------------------------------------------------------
    if (isset($_POST['session_revoke_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $sessionMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $targetSessionId = isset($_POST['session_id']) ? trim((string) $_POST['session_id']) : '';

            if (preg_match(CUERCODE_ACCOUNT_SESSION_ID_REGEX, $targetSessionId) === 1 && revokeUserSession($currentUserId, $targetSessionId)) {
                $sessionMessage = ['success' => true, 'text' => 'Session revoked.'];

                // 📌 Revoking the CURRENT device's own session logs this
                // browser out too - clear the local session reference.
                if ($currentSessionToken !== null && hash_equals($targetSessionId, $currentSessionToken)) {
                    unset($_SESSION[CUERCODE_SESSION_TOKEN_KEY]);
                    header('Location: /login/');
                    exit;
                }
            } else {
                $sessionMessage = ['success' => false, 'text' => 'That session could not be found.'];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🚪 Sign out everywhere (revoke ALL sessions, including this one)
    // ------------------------------------------------------------------
    if (isset($_POST['sign_out_everywhere_submit'])) {
        if (accountPagePostCsrfValid()) {
            // 🕐 Final review I-1: one locked transaction that also moves the
            //    "sessions valid from" mark, so a sign-in still being checked
            //    elsewhere cannot survive (accountSignOutEverywhere()).
            $signedOutEverywhere = accountSignOutEverywhere($currentUserId);
            if (function_exists('logoutCurrentUser')) {
                logoutCurrentUser();
            }
            if ($signedOutEverywhere && function_exists('logActivity')) {
                logActivity('sign_out_everywhere', 'User signed out of every session', 'user', $currentUserId, []);
            }
        }
        header('Location: /login/');
        exit;
    }

    // ------------------------------------------------------------------
    // 🗑️ Delete a saved QR code
    // ------------------------------------------------------------------
    if (isset($_POST['delete_qr_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $qrMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $targetUuid = isset($_POST['uuid']) ? trim((string) $_POST['uuid']) : '';

            if (!function_exists('isValidQrUuid') || !isValidQrUuid($targetUuid)) {
                $qrMessage = ['success' => false, 'text' => 'That QR code could not be found.'];
            } else {
                $qrRow = fetchQrCodeRowByUuid($targetUuid);
                $ownerId = ($qrRow !== null && $qrRow['userID'] !== null) ? (int) $qrRow['userID'] : null;

                if ($qrRow === null || !qrCodeIsWritableBy($ownerId, $currentUserId)) {
                    // 🔐 Not found/not owned -> identical message, no disclosure.
                    $qrMessage = ['success' => false, 'text' => 'That QR code could not be found.'];
                } else {
                    // 🗑️ #232: contents and picture go at once.
                    require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
                    require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
                    try {
                        // 🔗 "Also stop the printed code working?", unticked unless they ticked it.
                        $stoppedLink = webLinkStopForDeletedCode((int) $qrRow['qrID'], $currentUserId, isset($_POST['stop_link']));
                        codeRetentionDeleteSaved((int) $qrRow['qrID'], $currentUserId);
                        $qrMessage = ['success' => true, 'text' => trim('QR code deleted. ' . webLinkDeletedNote($stoppedLink))];
                        if (function_exists('logActivity')) {
                            logActivity('qr_deleted', 'Deleted saved QR code (no-JS form): ' . $targetUuid, 'qr_code', (int) $qrRow['qrID'], []);
                        }
                    } catch (\Throwable $e) {
                        if (function_exists('logError')) {
                            logError('error', 'No-JS saved QR code delete failed', $e->getMessage());
                        }
                        $qrMessage = ['success' => false, 'text' => 'That QR code could not be deleted. Please try again.'];
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // 💾 Save a code they made and did not save (#232)
    // ------------------------------------------------------------------
    if (isset($_POST['save_unsaved_submit'])) {
        $targetUuid = '';
        if (isset($_POST['uuid']) && is_string($_POST['uuid'])) {
            $targetUuid = trim($_POST['uuid']);
        }
        $unsavedMessage = ['success' => false, 'text' => 'That QR code could not be found.'];
        if (!accountPagePostCsrfValid()) {
            $unsavedMessage['text'] = 'Your session has expired. Please reload the page and try again.';
        } elseif (isValidQrUuid($targetUuid)) {
            $saveOutcome = saveQrCodeForUser($currentUserId, $targetUuid, ['labelProvided' => false, 'label' => null, 'isPublic' => null, 'keepDays' => null]);
            if ($saveOutcome['type'] === 'success') {
                $unsavedMessage = ['success' => true, 'text' => 'QR code saved. It is now under "Saved codes".'];
            } elseif ($saveOutcome['type'] === 'limit_reached') {
                $unsavedMessage['text'] = 'You have reached your plan\'s saved-codes limit (' . $saveOutcome['limit'] . '), so nothing was saved.';
            } elseif ($saveOutcome['type'] !== 'not_found') {
                $unsavedMessage['text'] = 'That QR code could not be saved. Please try again.';
            }
        }
    }

    // ------------------------------------------------------------------
    // 🗑️ Delete a code they made and did not save (#232)
    // ------------------------------------------------------------------
    if (isset($_POST['delete_unsaved_submit'])) {
        $targetUuid = '';
        if (isset($_POST['uuid']) && is_string($_POST['uuid'])) {
            $targetUuid = trim($_POST['uuid']);
        }
        // 🔐 Not found, saved, or somebody else's: the same words.
        $unsavedMessage = ['success' => false, 'text' => 'That QR code could not be found.'];
        if (!accountPagePostCsrfValid()) {
            $unsavedMessage['text'] = 'Your session has expired. Please reload the page and try again.';
        } elseif (isValidQrUuid($targetUuid)) {
            $unsavedRow = fetchQrCodeRowByUuid($targetUuid);
            try {
                // 📌 The statement itself checks who made it and that it is not saved.
                $stoppedLink = null;
                if ($unsavedRow !== null && codeUnsavedIsOf((int) $unsavedRow['qrID'], $currentUserId)) {
                    require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
                    $stoppedLink = webLinkStopForDeletedCode((int) $unsavedRow['qrID'], $currentUserId, isset($_POST['stop_link']));
                }
                if ($unsavedRow !== null && codeRetentionDeleteUnsaved((int) $unsavedRow['qrID'], $currentUserId)) {
                    $unsavedMessage = ['success' => true, 'text' => trim('QR code deleted. ' . webLinkDeletedNote($stoppedLink))];
                    logActivity('qr_deleted', 'Deleted unsaved QR code (no-JS form): ' . $targetUuid, 'qr_code', (int) $unsavedRow['qrID'], []);
                }
            } catch (\Throwable $e) {
                logError('error', 'No-JS unsaved QR code delete failed', get_class($e));
                $unsavedMessage['text'] = 'That QR code could not be deleted. Please try again.';
            }
        }
    }

    // ------------------------------------------------------------------
    // 🛑 Stop one of their short links for good (decision 0134)
    // ------------------------------------------------------------------
    if (isset($_POST['stop_short_link_submit'])) {
        $targetUuid = '';
        if (isset($_POST['uuid']) && is_string($_POST['uuid'])) {
            $targetUuid = trim($_POST['uuid']);
        }
        if (!accountPagePostCsrfValid()) {
            $shortLinkMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
            $shortLinkMessage = webLinkStopForOwner($currentUserId, $targetUuid, isset($_POST['sure']));
        }
    }

    // ------------------------------------------------------------------
    // 🗓️ How long codes they do not save are kept (#232, decision 0108)
    // ------------------------------------------------------------------
    if (isset($_POST['keep_choice_submit'])) {
        $keepAsked      = codeKeepReadChoiceForm($_POST);
        $unsavedMessage = ['success' => false, 'text' => 'Nothing was changed. Choose one of the options, and type a whole number of days if you choose a number.'];
        if (!accountPagePostCsrfValid()) {
            $unsavedMessage['text'] = 'Your session has expired. Please reload the page and try again.';
        } elseif ($keepAsked['valid']) {
            $keepCheck = codeKeepCheckAccountChoice($currentUserId, $keepAsked['days']);
            if (!$keepCheck['ok']) {
                $unsavedMessage['text'] = $keepCheck['message'];
            } elseif (updateUserCodeKeepDays($currentUserId, $keepAsked['days'])) {
                $unsavedMessage = ['success' => true, 'text' => 'Your choice is saved. It is used for codes you make from now on.'];
                logActivity('profile_updated', 'Changed how long unsaved codes are kept (no-JS form)', 'user', $currentUserId, ['codeKeepDaysChanged' => true]);
            } else {
                $unsavedMessage['text'] = 'Your choice could not be saved. Please try again.';
            }
        }
    }

    // ------------------------------------------------------------------
    // 🔑 Create a new API key (Epic E7 stage 1, #54)
    // ------------------------------------------------------------------
    if (isset($_POST['api_key_create_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $apiKeyMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $requestedName   = isset($_POST['api_key_name']) ? (string) $_POST['api_key_name'] : '';
            $requestedScopes = isset($_POST['api_key_scopes']) && is_array($_POST['api_key_scopes']) ? $_POST['api_key_scopes'] : [];

            $createResult = createApiKeyForUser($currentUserId, $requestedName, $requestedScopes);

            if ($createResult['success']) {
                $oneTimeApiKeySecret = $createResult['data'];
                $apiKeyMessage        = ['success' => true, 'text' => $createResult['message']];
            } else {
                $apiKeyMessage = ['success' => false, 'text' => $createResult['message']];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🔄 Rotate an existing API key (Epic E7 stage 1, #54)
    // ------------------------------------------------------------------
    if (isset($_POST['api_key_rotate_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $apiKeyMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $targetApiKeyId = isset($_POST['api_key_id']) ? trim((string) $_POST['api_key_id']) : '';

            if (!isValidApiKeyId($targetApiKeyId)) {
                $apiKeyMessage = ['success' => false, 'text' => 'That API key could not be found.'];
            } else {
                // 🛑 #236: "now" stops the old secret at once. Anything else is the
                //    choice the form starts on.
                $stopOldNow   = (isset($_POST['old_key']) && $_POST['old_key'] === 'now');
                $rotateResult = rotateApiKeyForUser($currentUserId, (int) $targetApiKeyId, $stopOldNow);

                if ($rotateResult['success']) {
                    $oneTimeApiKeySecret = $rotateResult['data'];
                    $apiKeyMessage        = ['success' => true, 'text' => $rotateResult['message']];
                } else {
                    $apiKeyMessage = ['success' => false, 'text' => $rotateResult['message']];
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // 🚫 Revoke an existing API key (Epic E7 stage 1, #54)
    // ------------------------------------------------------------------
    if (isset($_POST['api_key_revoke_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $apiKeyMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $targetApiKeyId = isset($_POST['api_key_id']) ? trim((string) $_POST['api_key_id']) : '';

            if (isValidApiKeyId($targetApiKeyId) && revokeApiKeyForUser($currentUserId, (int) $targetApiKeyId)) {
                $apiKeyMessage = ['success' => true, 'text' => 'API key revoked.'];
            } else {
                $apiKeyMessage = ['success' => false, 'text' => 'That API key could not be found.'];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🔗 Unlink a linked SSO provider (Epic E2, #55/#19/#20/#28)
    // ------------------------------------------------------------------
    if (isset($_POST['oauth_unlink_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $ssoMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $targetOauthId = isset($_POST['oauth_id']) ? (int) $_POST['oauth_id'] : 0;

            if ($targetOauthId <= 0) {
                $ssoMessage = ['success' => false, 'text' => 'That linked account could not be found.'];
            } else {
                $unlinkResult = unlinkOAuthProviderForUser($currentUserId, $targetOauthId);
                $ssoMessage   = ['success' => $unlinkResult['success'], 'text' => $unlinkResult['message']];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🗑️ Delete my account (GDPR/CCPA self-service erasure, #37/#52)
    // ------------------------------------------------------------------
    // Requires ALL THREE, independently of eraseUserAccount()'s own
    // password check: (1) the "I understand this is irreversible"
    // checkbox, (2) typing the literal word DELETE (a UI-only safety net -
    // NOT part of eraseUserAccount()'s own parameters, mirrors how this
    // page independently checks "new passwords match" before calling
    // changeUserPassword()), and (3) the current password (checked by
    // eraseUserAccount() itself). On success the browser is redirected to
    // a signed-out landing page - there is no "stay on this page" outcome
    // for a successful erasure, since the account no longer has anything
    // left here to show.
    // ------------------------------------------------------------------
    if (isset($_POST['erase_account_submit'])) {
        if (!accountPagePostCsrfValid()) {
            $eraseMessage = ['success' => false, 'text' => 'Your session has expired. Please reload the page and try again.'];
        } else {
            $eraseAcknowledged = isset($_POST['erase_acknowledge']) && $_POST['erase_acknowledge'] === '1';
            $eraseTypedPhrase  = isset($_POST['erase_confirm_phrase']) ? trim((string) $_POST['erase_confirm_phrase']) : '';
            $erasePassword     = isset($_POST['erase_current_password']) ? (string) $_POST['erase_current_password'] : '';

            // 🔗 Decision 0050: what happens to the member's dynamic codes. The
            //    choice is offered only to a member who has codes; without the
            //    field the default (switched off) applies. eraseUserAccount()
            //    refuses anything that is not one of its five words.
            //    Round-eleven review, Info 1 (#190): a list posted instead of
            //    one word (erase_dynamic_codes[]=...) is passed on as an
            //    empty word, which is refused like any other made-up choice,
            //    instead of being turned into "Array" with a PHP warning.
            $eraseDynamicChoice = 'switch_off';
            if (isset($_POST['erase_dynamic_codes'])) {
                $eraseDynamicChoice = '';
                if (is_string($_POST['erase_dynamic_codes'])) {
                    $eraseDynamicChoice = $_POST['erase_dynamic_codes'];
                }
            }

            if (!$eraseAcknowledged || $eraseTypedPhrase !== 'DELETE') {
                $eraseMessage = [
                    'success' => false,
                    'text'    => 'You must tick the acknowledgement box and type DELETE exactly (in capital letters) to confirm.',
                ];
            } elseif ($erasePassword === '') {
                $eraseMessage = ['success' => false, 'text' => 'Your current password is required to erase your account.'];
            } else {
                $eraseResult = eraseUserAccount($currentUserId, $erasePassword, true, $eraseDynamicChoice);

                if ($eraseResult['success']) {
                    if (function_exists('logoutCurrentUser')) {
                        logoutCurrentUser();
                    }
                    header('Location: /login/?erased=1');
                    exit;
                }

                $eraseMessage = ['success' => false, 'text' => $eraseResult['message']];
            }
        }
    }

    // ------------------------------------------------------------------
    // 🚪 Logout
    // ------------------------------------------------------------------
    if (isset($_POST['logout_submit']) && accountPagePostCsrfValid()) {
        if (function_exists('logoutCurrentUser')) {
            logoutCurrentUser();
        }
        header('Location: /');
        exit;
    }
}

// ==============================================================================
// 🔄 Re-resolve the current user (reflects any profile change just applied)
// ==============================================================================

$currentUserData = currentUser();

if ($currentUserData === null) {
    // 📌 The account's own session was revoked mid-request (e.g. the visitor
    // just revoked their own current session above and the redirect for
    // some reason did not stop execution) - fail safe to the login page.
    header('Location: /login/');
    exit;
}

$displayName = $currentUserData['displayName'] ?? '';
$userEmail   = $currentUserData['email'];
$avatarPath  = $currentUserData['avatarPath'] ?? null;
$avatarUrl   = function_exists('resolveAvatarUrl') ? resolveAvatarUrl($avatarPath, $userEmail, 128) : '/assets/img/branding/avatar-default.svg';

// ==============================================================================
// 💳 Plan usage (Epic E4 framework - planForUser()/limitFor())
// ==============================================================================

$savedCodesLimit = function_exists('limitFor') ? limitFor('saved_codes', $currentUserId) : 0;
$savedCodesCount = function_exists('countSavedQrCodesForUser') ? countSavedQrCodesForUser($currentUserId) : 0;
$atSavedCodesCap = ($savedCodesLimit !== -1 && $savedCodesCount >= $savedCodesLimit);
$upgradeUrl      = function_exists('resolveUpgradeUrl') ? resolveUpgradeUrl() : '/pricing';

// 🔑 API keys plan usage (Epic E7 stage 1, #54 - api_keys limit: anonymous=0,
// free=1, pro=5, business=20 - seed_data.sql).
$apiKeysLimit       = function_exists('limitFor') ? limitFor('api_keys', $currentUserId) : 0;
$apiKeysActiveCount = function_exists('countActiveApiKeysForUser') ? countActiveApiKeysForUser($currentUserId) : 0;
$atApiKeysCap       = ($apiKeysLimit !== -1 && $apiKeysActiveCount >= $apiKeysLimit);
$userApiKeys        = function_exists('listApiKeysForUser') ? listApiKeysForUser($currentUserId) : [];

// ⏳ #236: until database upgrade 0060 keys do not end by themselves, and
//    replacing one stops the old key at once.
$apiKeysCanEnd     = (apiKeyExpiryReady() === true);
$apiKeyOverlapDays = 0;
if ($apiKeysCanEnd) {
    $apiKeyOverlapDays = apiKeyOverlapDays();
}
// 📧 Decision 0117: whether this account is emailed before a key ends.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_reminders.php';
$apiKeyReminderWords = apiKeyReminderPromise();
$apiKeyOverlapWords = $apiKeyOverlapDays . ' days';
if ($apiKeyOverlapDays === 1) {
    $apiKeyOverlapWords = '1 day';
}
$apiKeyUnusedWords = apiKeyUnusedMonths() . ' months';
if (apiKeyUnusedMonths() === 1) {
    $apiKeyUnusedWords = '1 month';
}

// 🔗 WP4d (#167): dynamic codes. The "Dynamic codes" link is shown only while
//    the feature is switched on, or when this member already has codes (so
//    they can always reach them); otherwise it is hidden.
$dynamicCodesHeld = null;
$showDynamicCodesLink = false;
if (function_exists('dynamicQrCountHeldCodes')) {
    $dynamicCodesHeld = dynamicQrCountHeldCodes($currentUserId);
    if (dynamicQrMasterSwitchOn() || ($dynamicCodesHeld !== null && $dynamicCodesHeld > 0)) {
        $showDynamicCodesLink = true;
    }
}

// 🗑️ What "Delete my account" asks about: their dynamic codes, and their
//    web-link codes that lead through a short link of ours.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
$eraseHeldParts = [];
if ($dynamicCodesHeld !== null && $dynamicCodesHeld > 0) {
    $eraseHeldPart = number_format($dynamicCodesHeld) . ' dynamic codes';
    if ($dynamicCodesHeld === 1) {
        $eraseHeldPart = '1 dynamic code';
    }
    $eraseHeldParts[] = $eraseHeldPart;
}
$webLinkCodesHeld = webLinkCountWorking($currentUserId);
if ($webLinkCodesHeld !== null && $webLinkCodesHeld > 0) {
    $eraseHeldPart = number_format($webLinkCodesHeld) . ' web-link codes that use a short link';
    if ($webLinkCodesHeld === 1) {
        $eraseHeldPart = '1 web-link code that uses a short link';
    }
    $eraseHeldParts[] = $eraseHeldPart;
}
$eraseHeldWords = implode(' and ', $eraseHeldParts);

// ==============================================================================
// 📚 Saved codes library (server-rendered page 1 / ?page=N - no-JS friendly)
// ==============================================================================

$rawPage = isset($_GET['page']) ? $_GET['page'] : 1;
$pagination = function_exists('clampPaginationParams') ? clampPaginationParams($rawPage, 12, 12, 50) : ['page' => 1, 'per_page' => 12, 'offset' => 0];

$savedCodes      = [];
$savedCodesTotal = 0;

try {
    $countStmt = dbQuery(
        'SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE `userID` = ? AND `deletedAt` IS NULL',
        'i',
        [$currentUserId]
    );
    $countRow = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();
    $savedCodesTotal = $countRow !== null ? (int) $countRow['total'] : 0;

    $listStmt = dbQuery(
        'SELECT ' . qrKeepColumnsSql() . 'q.`qrUUID`, t.`typeName`, q.`qrLabel`, q.`qrOutputFormat`, q.`isPublic`, '
        . 'q.`downloadCount`, q.`createdAt` '
        . 'FROM `tblQRCodes` q '
        . 'LEFT JOIN `tblQRCodeTypes` t ON q.`qrTypeID` = t.`typeID` '
        . 'WHERE q.`userID` = ? AND q.`deletedAt` IS NULL '
        . 'ORDER BY q.`createdAt` DESC '
        . 'LIMIT ? OFFSET ?',
        'iii',
        [$currentUserId, $pagination['per_page'], $pagination['offset']]
    );
    $listResult = $listStmt->get_result();
    while ($row = $listResult->fetch_assoc()) {
        $savedCodes[] = $row;
    }
    $listStmt->close();
} catch (\Throwable $e) {
    if (function_exists('logError')) {
        logError('error', 'Account page saved-codes list failed', 'userID: ' . $currentUserId . ' | ' . $e->getMessage());
    }
}

$savedCodesTotalPages = $pagination['per_page'] > 0 ? (int) ceil($savedCodesTotal / $pagination['per_page']) : 0;

// ==============================================================================
// 🗓️ Codes they made and did not save, and how long those are kept (#232)
// ==============================================================================

$rawUnsavedPage = 1;
if (isset($_GET['unsaved_page'])) {
    $rawUnsavedPage = $_GET['unsaved_page'];
}
$unsavedPagination = clampPaginationParams($rawUnsavedPage, 12, 12, 50);
$unsavedCodes      = null; // null = the list could not be read
$unsavedTotal      = 0;
$unsavedPages      = 1;

try {
    $unsavedList  = codeUnsavedList($currentUserId, $unsavedPagination['per_page'], $unsavedPagination['offset']);
    $unsavedTotal = $unsavedList['total'];
    $unsavedPages = max(1, (int) ceil($unsavedTotal / $unsavedPagination['per_page']));
    if ($unsavedPagination['page'] > $unsavedPages) {
        // 📌 Past the end (the last code of a page was just deleted): the last page.
        $unsavedPagination = clampPaginationParams($unsavedPages, 12, 12, 50);
        $unsavedList       = codeUnsavedList($currentUserId, $unsavedPagination['per_page'], $unsavedPagination['offset']);
    }
    $unsavedCodes = $unsavedList['rows'];
} catch (\Throwable $e) {
    logError('error', 'Account page unsaved-codes list failed', 'userID: ' . $currentUserId . ' | ' . get_class($e));
}

// 🔗 Which of the codes shown hold a short link that still works: only those
//    are asked "also stop the printed code working?".
$shownUuids = array_map('strval', array_column($savedCodes, 'qrUUID'));
if ($unsavedCodes !== null) {
    $shownUuids = array_merge($shownUuids, array_map('strval', array_column($unsavedCodes, 'qrUUID')));
}
$linkedCodes = webLinkCodesWithWorkingLink($shownUuids, $currentUserId);

// 🔗 Decision 0134: every short link of theirs. The section is there while such
//    links are made, and for as long as they have any.
$rawShortLinksPage = 1;
if (isset($_GET['links_page'])) {
    $rawShortLinksPage = $_GET['links_page'];
}
$shortLinks        = webLinkMemberList($currentUserId, clampPaginationParams($rawShortLinksPage, 1, 1, 1)['page']);
$shortLinksOn      = webLinksSwitchOn();
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
$shortLinksMailbox = dynamicQrAbuseMailbox();
$showShortLinks    = ($shortLinks === null || $shortLinks['total'] > 0 || $shortLinksOn || $shortLinkMessage !== null);

// 🗓️ Null: it cannot be read, or upgrade 0047 has not been run.
$keepFacts     = codeKeepAccountFacts($currentUserId);
$keepNumber    = '';
$keepNowWords  = '';
$keepSiteWords = '';
$keepChecked   = ['site' => '', 'days' => '', 'until_deleted' => ''];
if ($keepFacts !== null) {
    $keepNowWords  = codeKeepForWords($keepFacts['appliesDays']);
    $keepSiteWords = codeKeepForWords($keepFacts['siteDays']);
    if ($keepFacts['choice'] === null) {
        $keepChecked['site'] = ' checked';
    } elseif ($keepFacts['choice'] === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        $keepChecked['until_deleted'] = ' checked';
    } else {
        $keepChecked['days'] = ' checked';
        $keepNumber          = (string) $keepFacts['choice'];
    }
}

// ==============================================================================
// 🔐 Active sessions
// ==============================================================================

$activeSessions = listUserSessions($currentUserId, $currentSessionToken);

// ==============================================================================
// 🔗 Linked SSO providers (Epic E2, #55/#19/#20/#28)
// ==============================================================================
// Every provider is listed either as "linked" (with an unlink form) or as an
// available "Link" button - but the "Link" button is rendered ONLY when that
// provider is enabled+configured (ssoProviderIsUsable()), same gating as the
// login/register page buttons.
// ==============================================================================

$linkedSsoProviders = listLinkedOAuthProvidersForUser($currentUserId);

$linkedSsoProviderKeys = [];
foreach ($linkedSsoProviders as $linkedProviderRow) {
    $linkedSsoProviderKeys[] = $linkedProviderRow['provider'];
}

$availableSsoProviders = [];
foreach (ssoSupportedProviders() as $ssoProviderKey) {
    if (in_array($ssoProviderKey, $linkedSsoProviderKeys, true)) {
        continue;
    }

    $ssoProviderMeta = ssoProviderUiMeta($ssoProviderKey);

    if ($ssoProviderMeta['usable']) {
        $availableSsoProviders[] = $ssoProviderMeta;
    }
}

// 🛡️ Never let the UI offer to unlink the account's LAST sign-in method -
// mirrors unlinkOAuthProviderForUser()'s own server-side enforcement.
$accountHasPasswordSet = userHasPasswordSet($currentUserId);

// ==============================================================================
// ⚙️ Page Variables
// ==============================================================================

$pageTitle       = 'My Account';
$pageDescription = 'Manage your CueRCode profile, saved QR codes, and account security.';
$pageNoIndex     = true; // 🚫 Keep out of search results (#137)
$bodyClass       = 'page-account page-account-dashboard';
$pageCSS         = [];
$pageJS          = ['/assets/js/cuercode-account-dashboard.js'];

// ==============================================================================
// 📄 Render Page
// ==============================================================================

require_once CUERCODE_INCLUDES_DIR . 'header.php';
?>

    <?php /* ====================================================================
         👤 Account Dashboard
         ==================================================================== */ ?>
    <section class="py-4">
        <div class="container">
            <h1 class="h3 fw-bold mb-4">
                My account
            </h1>

            <?php /* 📑 On-page section navigation (mirrors the accessibility guide's convention) */ ?>
            <nav aria-label="Account sections" class="mb-4">
                <ul class="nav nav-pills">
                    <li class="nav-item"><a class="nav-link" href="#profile-section">Profile</a></li>
                    <li class="nav-item"><a class="nav-link" href="#library-section">Saved codes</a></li>
                    <?php if ($showDynamicCodesLink) { ?>
                    <li class="nav-item"><a class="nav-link" href="/account/dynamic-codes/" id="dynamic-codes-link">Dynamic codes</a></li>
                    <?php } ?>
                    <?php if ($showShortLinks) { ?>
                    <li class="nav-item"><a class="nav-link" href="#short-links-section">Short links</a></li>
                    <?php } ?>
                    <li class="nav-item"><a class="nav-link" href="#security-section">Security</a></li>
                    <li class="nav-item"><a class="nav-link" href="#sso-section">Linked accounts</a></li>
                    <li class="nav-item"><a class="nav-link" href="#api-keys-section">API keys</a></li>
                    <li class="nav-item"><a class="nav-link" href="#data-section">Your data</a></li>
                </ul>
            </nav>

            <?php /* ================================================================
                 📝 Profile Section
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="profile-section">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-id-card me-2" aria-hidden="true"></i>Profile</h2>
                </div>
                <div class="card-body">
                    <?php if ($profileMessage !== null) { ?>
                    <div class="alert <?php echo $profileMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $profileMessage['success'] ? 'status' : 'alert'; ?>" id="profile-message">
                        <i class="fa-solid <?php echo $profileMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($profileMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="profile-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <div class="row g-4 align-items-start">
                        <div class="col-md-3 text-center">
                            <img src="<?php echo htmlspecialchars($avatarUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                 alt="Your avatar" class="rounded-circle mb-2" width="128" height="128"
                                 id="account-avatar-preview"
                                 data-cuercode-fallback="avatar">
                            <?php if ($avatarPath !== null && trim((string) $avatarPath) !== '') { ?>
                            <form method="POST" action="/account/#profile-section">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="avatar_remove_submit" value="1">
                                <button type="submit" class="btn btn-sm btn-outline-danger" id="avatar-remove-btn">
                                    <i class="fa-solid fa-trash me-1" aria-hidden="true"></i> Remove avatar
                                </button>
                            </form>
                            <?php } ?>
                            <p class="form-text mt-2 mb-0">
                                Avatar priority: your upload &gt; Gravatar &gt; default icon.
                            </p>
                        </div>
                        <div class="col-md-9">
                            <form method="POST" action="/account/#profile-section" enctype="multipart/form-data" id="profile-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="profile_submit" value="1">

                                <div class="mb-3">
                                    <label for="profile-email" class="form-label">Email address</label>
                                    <input type="email" class="form-control" id="profile-email" value="<?php echo htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8'); ?>" disabled>
                                    <div class="form-text">Email address changes are not yet self-service.</div>
                                </div>

                                <div class="mb-3">
                                    <label for="profile-display-name" class="form-label">Display name</label>
                                    <input type="text" class="form-control" id="profile-display-name" name="display_name"
                                           value="<?php echo htmlspecialchars((string) $displayName, ENT_QUOTES, 'UTF-8'); ?>"
                                           maxlength="100">
                                </div>

                                <div class="mb-3">
                                    <label for="profile-avatar" class="form-label">Upload a new avatar <span class="text-body-secondary">(PNG, JPEG, GIF, or WebP - max 2&nbsp;MB)</span></label>
                                    <input type="file" class="form-control" id="profile-avatar" name="avatar"
                                           accept="image/png,image/jpeg,image/gif,image/webp">
                                </div>

                                <button type="submit" class="btn btn-primary" id="profile-submit-btn">
                                    <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> Save changes
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <?php /* ================================================================
                 📚 Saved Codes Library Section
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="library-section">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-layer-group me-2" aria-hidden="true"></i>Saved codes</h2>
                    <span class="badge <?php echo $atSavedCodesCap ? 'text-bg-warning' : 'text-bg-secondary'; ?>" id="saved-codes-usage-badge">
                        <?php // 🔢 The number sits in its own span so the dashboard script can lower it after a delete ?>
                        <span id="saved-codes-count"><?php echo htmlspecialchars((string) $savedCodesCount, ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php
                        echo ' / ';
                        echo $savedCodesLimit === -1
                            ? 'Unlimited'
                            : htmlspecialchars((string) $savedCodesLimit, ENT_QUOTES, 'UTF-8');
                        ?> saved
                    </span>
                </div>
                <div class="card-body">
                    <?php if ($qrMessage !== null) { ?>
                    <div class="alert <?php echo $qrMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $qrMessage['success'] ? 'status' : 'alert'; ?>" id="library-message">
                        <i class="fa-solid <?php echo $qrMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($qrMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="library-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <?php if ($atSavedCodesCap) { ?>
                    <?php /* ♿ Upgrade prompt: visible/announced, never silently hidden */ ?>
                    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2" role="alert">
                        <span>
                            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                            You have reached your plan's saved-codes limit.
                        </span>
                        <a href="<?php echo htmlspecialchars($upgradeUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-primary">
                            See plans
                        </a>
                    </div>
                    <?php } ?>

                    <?php
                    // 📭 Empty state for the library. It is ALWAYS in the page: visible
                    // when there are no saved codes, hidden (d-none) otherwise. That way
                    // cuercode-account-dashboard.js can reveal this very same block the
                    // moment the LAST code is deleted, with no reload and no second copy
                    // of the wording to keep in step.
                    $savedCodesEmptyClass = 'text-center py-4';
                    if (!empty($savedCodes)) {
                        $savedCodesEmptyClass = $savedCodesEmptyClass . ' d-none';
                    }
                    ?>
                    <div class="<?php echo $savedCodesEmptyClass; ?>" id="saved-codes-empty" tabindex="-1">
                        <p class="mb-3">
                            <i class="fa-solid fa-qrcode fa-3x text-cuercode-primary opacity-75" aria-hidden="true"></i>
                        </p>
                        <p class="fw-semibold mb-1">You haven't saved any QR codes yet.</p>
                        <p class="text-body-secondary mb-3">
                            Make one on the generator and choose "Save to my account" to keep it here.
                        </p>
                        <a href="/" class="btn btn-primary">
                            <i class="fa-solid fa-qrcode me-1" aria-hidden="true"></i> Create a QR code
                        </a>
                    </div>

                    <?php if (!empty($savedCodes)) { ?>
                    <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-3" id="saved-codes-list">
                        <?php foreach ($savedCodes as $savedCode) { ?>
                        <div class="col">
                            <div class="border rounded p-3 h-100 d-flex flex-column" data-uuid="<?php echo htmlspecialchars((string) $savedCode['qrUUID'], ENT_QUOTES, 'UTF-8'); ?>">
                                <img src="/account/qr-preview/?uuid=<?php echo urlencode((string) $savedCode['qrUUID']); ?>"
                                     alt="Preview of saved QR code<?php echo $savedCode['qrLabel'] !== null ? ': ' . htmlspecialchars((string) $savedCode['qrLabel'], ENT_QUOTES, 'UTF-8') : ''; ?>"
                                     class="img-fluid mb-2 align-self-center" style="max-height: 140px;" loading="lazy">
                                <p class="mb-1 fw-semibold text-truncate">
                                    <?php
                                    if ($savedCode['qrLabel'] !== null && trim((string) $savedCode['qrLabel']) !== '') {
                                        echo htmlspecialchars((string) $savedCode['qrLabel'], ENT_QUOTES, 'UTF-8');
                                    } else {
                                        echo htmlspecialchars((string) ($savedCode['typeName'] ?? 'QR code'), ENT_QUOTES, 'UTF-8');
                                    }
                                    ?>
                                </p>
                                <p class="small text-body-secondary mb-2">
                                    <?php echo htmlspecialchars(strtoupper((string) $savedCode['qrOutputFormat']), ENT_QUOTES, 'UTF-8'); ?>
                                    &middot; Saved <?php echo htmlspecialchars(siteFormatDatabaseTime((string) $savedCode['createdAt'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                    &middot; <?php echo (int) $savedCode['downloadCount']; ?> download<?php echo ((int) $savedCode['downloadCount'] === 1) ? '' : 's'; ?>
                                    <?php if ($savedCode['keepUntil'] !== null) { ?>
                                    <?php // 🗓️ #232: only when a time was asked for when it was saved ?>
                                    <br>Kept until <?php echo htmlspecialchars(siteFormatDatabaseTime((string) $savedCode['keepUntil'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                    <?php } ?>
                                </p>
                                <div class="mt-auto d-flex gap-2 flex-wrap">
                                    <a class="btn btn-sm btn-outline-primary"
                                       href="/account/qr-preview/?uuid=<?php echo urlencode((string) $savedCode['qrUUID']); ?>&amp;download=1">
                                        <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download
                                    </a>
                                    <form method="POST" action="/account/#library-section" class="d-inline delete-qr-form">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="delete_qr_submit" value="1">
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars((string) $savedCode['qrUUID'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php if (isset($linkedCodes[(string) $savedCode['qrUUID']])) { ?>
                                        <?php $stopLinkId = 'stop-link-' . (string) $savedCode['qrUUID']; ?>
                                        <div class="form-check small mb-2">
                                            <input class="form-check-input" type="checkbox" name="stop_link" value="1" id="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>" aria-describedby="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>-help">
                                            <label class="form-check-label" for="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>">When deleting, also stop the printed code working</label>
                                            <div class="form-text mt-0" id="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>-help">Left unticked, printed copies keep working after you delete the code here; you can still stop them later under Short links. Stopping cannot be undone.</div>
                                        </div>
                                        <?php } ?>
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="fa-solid fa-trash me-1" aria-hidden="true"></i> Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php } ?>
                    </div>

                    <?php if ($savedCodesTotalPages > 1) { ?>
                    <nav aria-label="Saved codes pagination" class="mt-3">
                        <ul class="pagination justify-content-center flex-wrap">
                            <?php for ($pageNum = 1; $pageNum <= $savedCodesTotalPages; $pageNum++) { ?>
                            <li class="page-item <?php echo ($pageNum === $pagination['page']) ? 'active' : ''; ?>">
                                <a class="page-link" href="/account/?page=<?php echo (int) $pageNum; ?>#library-section"
                                   <?php echo ($pageNum === $pagination['page']) ? 'aria-current="page"' : ''; ?>>
                                    <?php echo (int) $pageNum; ?>
                                </a>
                            </li>
                            <?php } ?>
                        </ul>
                    </nav>
                    <?php } ?>
                    <?php } ?>
                </div>
            </div>

            <?php /* ================================================================
                 🗓️ Codes They Have Not Saved (#232)
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="unsaved-section">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-clock-rotate-left me-2" aria-hidden="true"></i>Codes you have not saved</h2>
                    <?php if ($unsavedCodes !== null) { ?>
                    <span class="badge text-bg-secondary"><span id="unsaved-codes-count"><?php echo htmlspecialchars(number_format($unsavedTotal), ENT_QUOTES, 'UTF-8'); ?></span> not saved</span>
                    <?php } ?>
                </div>
                <div class="card-body">
                    <?php if ($unsavedMessage !== null) { ?>
                    <?php
                    $unsavedAlert = ['class' => 'alert-danger', 'role' => 'alert', 'icon' => 'fa-triangle-exclamation'];
                    if ($unsavedMessage['success']) {
                        $unsavedAlert = ['class' => 'alert-success', 'role' => 'status', 'icon' => 'fa-circle-check'];
                    }
                    ?>
                    <div class="alert <?php echo $unsavedAlert['class']; ?>" role="<?php echo $unsavedAlert['role']; ?>" id="unsaved-message">
                        <i class="fa-solid <?php echo $unsavedAlert['icon']; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($unsavedMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="unsaved-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <p class="text-body-secondary">
                        Codes you made while signed in, or with one of your API keys, and did not save.
                        Each one, with its picture, is deleted once its date has passed. Save a code to keep it for as long as you like.
                    </p>

                    <?php if ($unsavedCodes === null) { ?>
                    <div class="alert alert-warning" role="alert">This list cannot be shown at the moment. Please try again later.</div>
                    <?php } else { ?>
                    <?php
                    // 📭 Always in the page, hidden while there are codes, so the
                    //    script can show it when the last one goes.
                    $unsavedEmptyClass = 'mb-0';
                    if ($unsavedCodes !== []) {
                        $unsavedEmptyClass = 'mb-0 d-none';
                    }
                    ?>
                    <p class="<?php echo $unsavedEmptyClass; ?>" id="unsaved-codes-empty" tabindex="-1">There are no codes here at the moment.</p>
                    <?php } ?>

                    <?php if ($unsavedCodes !== null && $unsavedCodes !== []) { ?>
                    <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-3" id="unsaved-codes-list">
                        <?php foreach ($unsavedCodes as $unsavedCode) { ?>
                        <?php
                        $unsavedUuid = (string) $unsavedCode['qrUUID'];
                        $unsavedName = 'QR code';
                        if ($unsavedCode['typeName'] !== null) {
                            $unsavedName = (string) $unsavedCode['typeName'];
                        }
                        $unsavedMade = siteFormatDatabaseTime((string) $unsavedCode['createdAt'], 'j M Y, H:i');
                        $unsavedKept = 'Kept until you delete it';
                        if ($unsavedCode['keepUntil'] !== null) {
                            $unsavedKept = 'Kept until ' . siteFormatDatabaseTime((string) $unsavedCode['keepUntil'], 'j M Y');
                        }
                        $unsavedWhich = $unsavedName . ' made ' . $unsavedMade;
                        ?>
                        <div class="col">
                            <div class="border rounded p-3 h-100 d-flex flex-column">
                                <?php if ((string) $unsavedCode['qrOutputFormat'] === 'pdf') { ?>
                                <p class="my-4 align-self-center text-body-secondary"><i class="fa-solid fa-file-pdf fa-3x" aria-hidden="true"></i></p>
                                <?php } else { ?>
                                <img src="/account/qr-preview/?uuid=<?php echo urlencode($unsavedUuid); ?>"
                                     alt="Preview of the code: <?php echo htmlspecialchars($unsavedWhich, ENT_QUOTES, 'UTF-8'); ?>"
                                     class="img-fluid mb-2 align-self-center" style="max-height: 140px;" loading="lazy">
                                <?php } ?>
                                <p class="mb-1 fw-semibold text-truncate"><?php echo htmlspecialchars($unsavedName, ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="small text-body-secondary mb-2">
                                    <?php echo htmlspecialchars(strtoupper((string) $unsavedCode['qrOutputFormat']), ENT_QUOTES, 'UTF-8'); ?>
                                    &middot; Made <?php echo htmlspecialchars($unsavedMade, ENT_QUOTES, 'UTF-8'); ?>
                                    <br><?php echo htmlspecialchars($unsavedKept, ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                                <div class="mt-auto d-flex gap-2 flex-wrap">
                                    <form method="POST" action="/account/#unsaved-section" class="d-inline save-unsaved-form">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="save_unsaved_submit" value="1">
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars($unsavedUuid, ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">
                                            <i class="fa-solid fa-bookmark me-1" aria-hidden="true"></i> Save<span class="visually-hidden">: <?php echo htmlspecialchars($unsavedWhich, ENT_QUOTES, 'UTF-8'); ?></span>
                                        </button>
                                    </form>
                                    <a class="btn btn-sm btn-outline-primary"
                                       href="/account/qr-preview/?uuid=<?php echo urlencode($unsavedUuid); ?>&amp;download=1">
                                        <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download<span class="visually-hidden">: <?php echo htmlspecialchars($unsavedWhich, ENT_QUOTES, 'UTF-8'); ?></span>
                                    </a>
                                    <form method="POST" action="/account/#unsaved-section" class="d-inline delete-unsaved-form">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="delete_unsaved_submit" value="1">
                                        <input type="hidden" name="uuid" value="<?php echo htmlspecialchars($unsavedUuid, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php if (isset($linkedCodes[$unsavedUuid])) { ?>
                                        <?php $stopLinkId = 'stop-link-' . $unsavedUuid; ?>
                                        <div class="form-check small mb-2">
                                            <input class="form-check-input" type="checkbox" name="stop_link" value="1" id="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>" aria-describedby="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>-help">
                                            <label class="form-check-label" for="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>">When deleting, also stop the printed code working</label>
                                            <div class="form-text mt-0" id="<?php echo htmlspecialchars($stopLinkId, ENT_QUOTES, 'UTF-8'); ?>-help">Left unticked, printed copies keep working after you delete the code here; you can still stop them later under Short links. Stopping cannot be undone.</div>
                                        </div>
                                        <?php } ?>
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="fa-solid fa-trash me-1" aria-hidden="true"></i> Delete<span class="visually-hidden">: <?php echo htmlspecialchars($unsavedWhich, ENT_QUOTES, 'UTF-8'); ?></span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php } ?>
                    </div>

                    <?php if ($unsavedPages > 1) { ?>
                    <?php // 📌 An app can make thousands, so no link for every page. ?>
                    <nav aria-label="Pages of codes not saved" class="mt-3 d-flex justify-content-center align-items-center flex-wrap gap-3">
                        <?php if ($unsavedPagination['page'] > 1) { ?>
                        <a class="btn btn-sm btn-outline-primary" rel="prev" href="/account/?unsaved_page=<?php echo $unsavedPagination['page'] - 1; ?>#unsaved-section">Newer</a>
                        <?php } ?>
                        <span>Page <?php echo $unsavedPagination['page']; ?> of <?php echo htmlspecialchars(number_format($unsavedPages), ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php if ($unsavedPagination['page'] < $unsavedPages) { ?>
                        <a class="btn btn-sm btn-outline-primary" rel="next" href="/account/?unsaved_page=<?php echo $unsavedPagination['page'] + 1; ?>#unsaved-section">Older</a>
                        <?php } ?>
                    </nav>
                    <?php } ?>
                    <?php } ?>

                    <hr class="my-4">

                    <h3 class="h6 fw-bold">How long to keep them</h3>
                    <?php if ($keepFacts === null) { ?>
                    <p class="text-body-secondary mb-0">This cannot be shown or changed at the moment. Please try again later.</p>
                    <?php } else { ?>
                    <p class="mb-2">
                        Codes you make now and do not save are kept <strong id="keep-now-words"><?php echo htmlspecialchars($keepNowWords, ENT_QUOTES, 'UTF-8'); ?></strong>.
                    </p>
                    <?php if ($keepFacts['choice'] !== null && $keepFacts['choice'] !== $keepFacts['appliesDays']) { ?>
                    <p class="mb-2" id="keep-choice-note">
                        You chose to keep them <?php echo htmlspecialchars(codeKeepForWords($keepFacts['choice']), ENT_QUOTES, 'UTF-8'); ?>, but your plan or the site now allows <?php echo htmlspecialchars(codeKeepLimitsWords($keepFacts['limits']), ENT_QUOTES, 'UTF-8'); ?>.
                    </p>
                    <?php } ?>
                    <form method="POST" action="/account/#unsaved-section" id="keep-choice-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="keep_choice_submit" value="1">
                        <fieldset class="mb-3" aria-describedby="keep-choice-help">
                            <legend class="form-label fs-6">Keep codes I do not save</legend>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="keep_choice" id="keep-choice-site" value="site"
                                       data-words="<?php echo htmlspecialchars($keepSiteWords, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $keepChecked['site']; ?>>
                                <label class="form-check-label" for="keep-choice-site">As the site does (<?php echo htmlspecialchars($keepSiteWords, ENT_QUOTES, 'UTF-8'); ?> at the moment)</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="keep_choice" id="keep-choice-days" value="days"<?php echo $keepChecked['days']; ?>>
                                <label class="form-check-label" for="keep-choice-days">For a number of days</label>
                            </div>
                            <div class="ms-4 mb-2">
                                <label class="form-label small mb-1" for="keep-days-number">Days (<?php echo htmlspecialchars(number_format($keepFacts['limits']['shortest']), ENT_QUOTES, 'UTF-8'); ?> to <?php echo htmlspecialchars(number_format($keepFacts['limits']['longest']), ENT_QUOTES, 'UTF-8'); ?>)</label>
                                <input type="text" inputmode="numeric" class="form-control form-control-sm w-auto" size="8" maxlength="5" autocomplete="off"
                                       id="keep-days-number" name="keep_days_number" value="<?php echo htmlspecialchars($keepNumber, ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <?php if ($keepFacts['limits']['untilDeleted'] || $keepChecked['until_deleted'] !== '') { ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="keep_choice" id="keep-choice-until-deleted" value="until_deleted"
                                       data-words="until you delete them"<?php echo $keepChecked['until_deleted']; ?>>
                                <label class="form-check-label" for="keep-choice-until-deleted">Until I delete them</label>
                            </div>
                            <?php } ?>
                            <div class="form-text" id="keep-choice-help">
                                For codes you make from now on, here and with your API keys. Codes you have already made keep their dates.
                                An app can ask for a different time for one code.
                            </div>
                        </fieldset>
                        <button type="submit" class="btn btn-primary" id="keep-choice-btn">
                            <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i> Save this choice
                        </button>
                    </form>
                    <?php } ?>
                </div>
            </div>

            <?php if ($showShortLinks) { ?>
            <?php /* ================================================================
                 🔗 Short Links (decision 0134): see each one, stop any of them.
                 No JavaScript needed; <details> opens the form by itself.
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="short-links-section">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-link me-2" aria-hidden="true"></i>Short links</h2>
                    <?php if ($shortLinks !== null) { ?>
                    <span class="badge text-bg-secondary" id="short-links-count"><?php echo htmlspecialchars(number_format($shortLinks['total']), ENT_QUOTES, 'UTF-8'); ?> listed</span>
                    <?php } ?>
                </div>
                <div class="card-body">
                    <?php if ($shortLinkMessage !== null) { ?>
                    <?php
                    $shortLinkAlert = ['class' => 'alert-danger', 'role' => 'alert', 'icon' => 'fa-triangle-exclamation'];
                    if ($shortLinkMessage['success']) {
                        $shortLinkAlert = ['class' => 'alert-success', 'role' => 'status', 'icon' => 'fa-circle-check'];
                    }
                    ?>
                    <div class="alert text-break <?php echo $shortLinkAlert['class']; ?>" role="<?php echo $shortLinkAlert['role']; ?>" id="short-link-message">
                        <i class="fa-solid <?php echo $shortLinkAlert['icon']; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($shortLinkMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>

                    <p class="text-body-secondary">
                        A code for an ordinary web address can hold a short link that leads to it. The link keeps working after the
                        code has been deleted here, so that printed copies do not stop working. You can stop any of them here.
                    </p>
                    <?php if (!$shortLinksOn && $shortLinks !== null && $shortLinks['total'] > 0) { ?>
                    <p class="text-body-secondary" id="short-links-off">No new short links are being made at the moment. The ones below are not affected by that.</p>
                    <?php } ?>

                    <?php if ($shortLinks === null) { ?>
                    <div class="alert alert-warning mb-0" role="alert">This list cannot be shown at the moment. Please try again later.</div>
                    <?php } elseif ($shortLinks['rows'] === []) { ?>
                    <p class="mb-0" id="short-links-empty">You have no short links yet.</p>
                    <?php } else { ?>
                    <ul class="list-unstyled d-flex flex-column gap-3 mb-0" id="short-links-list">
                        <?php foreach ($shortLinks['rows'] as $shortLink) { ?>
                        <?php
                        $shortLinkFacts  = webLinkMemberFacts($shortLink, $shortLinksMailbox);
                        $shortLinkUrl    = dynamicQrShortLinkBaseOf($shortLink) . '/' . (string) $shortLink['shortCode'];
                        $shortLinkFormId = 'stop-short-link-' . (string) $shortLink['redirectUUID'];
                        $shortLinkCopy   = siteCopyRowCopyOf($shortLink);
                        $shortLinkDates  = 'Made ' . siteFormatDatabaseTime((string) $shortLink['createdAt'], 'j M Y, H:i');
                        if ($shortLink['endedAt'] !== null) {
                            $shortLinkDates .= '. Stopped ' . siteFormatDatabaseTime((string) $shortLink['endedAt'], 'j M Y, H:i');
                        }
                        ?>
                        <li class="border rounded p-3">
                            <h3 class="h6 fw-bold mb-1 text-break"><?php echo htmlspecialchars($shortLinkUrl, ENT_QUOTES, 'UTF-8'); ?></h3>
                            <p class="mb-2">
                                <span class="badge <?php echo $shortLinkFacts['badge']; ?>"><?php echo htmlspecialchars($shortLinkFacts['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if (siteCopyRowShowMadeOn($shortLinkCopy)) { ?>
                                <span class="badge text-bg-light border"><i class="fa-solid fa-location-dot me-1" aria-hidden="true"></i>Made on <?php echo htmlspecialchars(siteCopyRowMadeOnPlace($shortLinkCopy), ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php } ?>
                                <span class="small text-body-secondary"><?php echo htmlspecialchars($shortLinkDates, ENT_QUOTES, 'UTF-8'); ?></span>
                            </p>
                            <p class="small mb-1"><?php echo htmlspecialchars($shortLinkFacts['explanation'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php if ($shortLinkFacts['address'] !== '') { ?>
                            <p class="small mb-1 text-break"><span class="fw-semibold">Leads to:</span> <?php echo htmlspecialchars($shortLinkFacts['address'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php } ?>
                            <?php if ($shortLinkFacts['code'] !== '') { ?>
                            <p class="small text-body-secondary mb-0 text-break"><?php echo htmlspecialchars($shortLinkFacts['code'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php } ?>
                            <?php if ($shortLinkFacts['elsewhere'] !== '') { ?>
                            <p class="small mt-2 mb-0"><i class="fa-solid fa-circle-info me-1" aria-hidden="true"></i>To stop this link, use <?php echo htmlspecialchars($shortLinkFacts['elsewhere'], ENT_QUOTES, 'UTF-8'); ?>.</p>
                            <?php } ?>
                            <?php if ($shortLinkFacts['mayStop']) { ?>
                            <details class="mt-2">
                                <summary class="small fw-semibold">Stop this link<span class="visually-hidden">: <?php echo htmlspecialchars($shortLinkUrl, ENT_QUOTES, 'UTF-8'); ?></span></summary>
                                <form method="POST" action="/account/?links_page=<?php echo $shortLinks['page']; ?>#short-links-section" class="mt-2">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="stop_short_link_submit" value="1">
                                    <input type="hidden" name="uuid" value="<?php echo htmlspecialchars((string) $shortLink['redirectUUID'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="form-check small mb-2">
                                        <input class="form-check-input" type="checkbox" name="sure" value="1" required id="<?php echo htmlspecialchars($shortLinkFormId, ENT_QUOTES, 'UTF-8'); ?>">
                                        <label class="form-check-label" for="<?php echo htmlspecialchars($shortLinkFormId, ENT_QUOTES, 'UTF-8'); ?>">I understand that every printed and downloaded copy of this code stops working, and that this cannot be undone.</label>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-danger">
                                        <i class="fa-solid fa-ban me-1" aria-hidden="true"></i> Stop for good<span class="visually-hidden">: <?php echo htmlspecialchars($shortLinkUrl, ENT_QUOTES, 'UTF-8'); ?></span>
                                    </button>
                                </form>
                            </details>
                            <?php } ?>
                        </li>
                        <?php } ?>
                    </ul>

                    <?php if ($shortLinks['pages'] > 1) { ?>
                    <?php // 📌 An app can make thousands, so no link for every page. ?>
                    <nav aria-label="Pages of short links" class="mt-3 d-flex justify-content-center align-items-center flex-wrap gap-3">
                        <?php if ($shortLinks['page'] > 1) { ?>
                        <a class="btn btn-sm btn-outline-primary" rel="prev" href="/account/?links_page=<?php echo $shortLinks['page'] - 1; ?>#short-links-section">Previous</a>
                        <?php } ?>
                        <span>Page <?php echo $shortLinks['page']; ?> of <?php echo htmlspecialchars(number_format($shortLinks['pages']), ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php if ($shortLinks['page'] < $shortLinks['pages']) { ?>
                        <a class="btn btn-sm btn-outline-primary" rel="next" href="/account/?links_page=<?php echo $shortLinks['page'] + 1; ?>#short-links-section">Next</a>
                        <?php } ?>
                    </nav>
                    <?php } ?>
                    <?php } ?>
                </div>
            </div>
            <?php } ?>

            <?php /* ================================================================
                 🔐 Security / Sessions Section
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="security-section">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-shield-halved me-2" aria-hidden="true"></i>Security</h2>
                </div>
                <div class="card-body">
                    <?php if ($passwordMessage !== null) { ?>
                    <div class="alert <?php echo $passwordMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $passwordMessage['success'] ? 'status' : 'alert'; ?>" id="password-message">
                        <i class="fa-solid <?php echo $passwordMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($passwordMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="password-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <h3 class="h6 fw-bold">Change password</h3>
                    <form method="POST" action="/account/#security-section" class="row g-3 mb-4" id="change-password-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="change_password_submit" value="1">
                        <div class="col-md-4">
                            <label for="cp-current" class="form-label">Current password</label>
                            <input type="password" class="form-control" id="cp-current" name="current_password" autocomplete="current-password" required maxlength="256">
                        </div>
                        <div class="col-md-4">
                            <label for="cp-new" class="form-label">New password</label>
                            <input type="password" class="form-control" id="cp-new" name="new_password" autocomplete="new-password" required minlength="8" maxlength="256">
                        </div>
                        <div class="col-md-4">
                            <label for="cp-confirm" class="form-label">Confirm new password</label>
                            <input type="password" class="form-control" id="cp-confirm" name="new_password_confirm" autocomplete="new-password" required minlength="8" maxlength="256">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary" id="change-password-btn">
                                <i class="fa-solid fa-key me-1" aria-hidden="true"></i> Change password
                            </button>
                        </div>
                    </form>

                    <?php if ($sessionMessage !== null) { ?>
                    <div class="alert <?php echo $sessionMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $sessionMessage['success'] ? 'status' : 'alert'; ?>" id="session-message">
                        <i class="fa-solid <?php echo $sessionMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($sessionMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="session-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <?php /* 🔐 #218: the second sign-in step has a page of its own. */ ?>
                    <?php if (recordColumnReady('tblUsers', 'secondStepOnAt') === true) { ?>
                    <h3 class="h6 fw-bold">Second sign-in step</h3>
                    <p class="mb-4" id="second-step-link">
                        <?php if ($currentUserData['secondStepOn']) { ?>
                        It is <strong>on</strong>: signing in also needs your app, a passkey or a recovery code.
                        <a href="/account/second-step/">Change it or make new recovery codes</a>
                        <?php } else { ?>
                        It is off. With it on, somebody who learns your password still cannot sign in.
                        <a href="/account/second-step/">Turn it on</a>
                        <?php } ?>
                    </p>
                    <?php } ?>

                    <h3 class="h6 fw-bold d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <span>Active sessions</span>
                        <form method="POST" action="/account/#security-section" id="sign-out-everywhere-form">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="sign_out_everywhere_submit" value="1">
                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                <i class="fa-solid fa-right-from-bracket me-1" aria-hidden="true"></i> Sign out everywhere
                            </button>
                        </form>
                    </h3>

                    <?php if (empty($activeSessions)) { ?>
                    <p class="text-body-secondary">No active sessions found.</p>
                    <?php } else { ?>
                    <ul class="list-group mb-0" id="sessions-list">
                        <?php foreach ($activeSessions as $sessionItem) { ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2"
                            data-session-id="<?php echo htmlspecialchars($sessionItem['id'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php /* 📱 #235: a device name can be very long with no
                                     spaces in it, so it may break anywhere. */ ?>
                            <div class="cuercode-wrap-anywhere">
                                <div>
                                    <?php if ($sessionItem['is_current']) { ?>
                                    <span class="badge text-bg-success me-1">This device</span>
                                    <?php } ?>
                                    <code><?php echo htmlspecialchars($sessionItem['masked_id'], ENT_QUOTES, 'UTF-8'); ?></code>
                                </div>
                                <small class="text-body-secondary">
                                    <?php echo htmlspecialchars((string) ($sessionItem['ip'] ?? 'Unknown IP'), ENT_QUOTES, 'UTF-8'); ?>
                                    &middot;
                                    <?php echo htmlspecialchars((string) ($sessionItem['user_agent'] ?? 'Unknown device'), ENT_QUOTES, 'UTF-8'); ?>
                                    &middot; Last seen <?php echo htmlspecialchars((string) $sessionItem['last_seen_at'], ENT_QUOTES, 'UTF-8'); ?>
                                </small>
                            </div>
                            <form method="POST" action="/account/#security-section" class="revoke-session-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="session_revoke_submit" value="1">
                                <input type="hidden" name="session_id" value="<?php echo htmlspecialchars($sessionItem['id'], ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary">
                                    <i class="fa-solid fa-xmark me-1" aria-hidden="true"></i> Revoke
                                </button>
                            </form>
                        </li>
                        <?php } ?>
                    </ul>
                    <?php } ?>
                </div>
            </div>

            <?php /* ================================================================
                 🔗 Linked Accounts / SSO Section (Epic E2, #55/#19/#20/#28)
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="sso-section">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-link me-2" aria-hidden="true"></i>Linked accounts</h2>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Sign in faster by linking a Microsoft 365 or Google account. Every SSO identity is linked to
                        <strong>this</strong> CueRCode account only - it is never used to auto-link a different account, even if the
                        email addresses match.
                    </p>

                    <?php if ($ssoMessage !== null) { ?>
                    <div class="alert <?php echo $ssoMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $ssoMessage['success'] ? 'status' : 'alert'; ?>" id="sso-message">
                        <i class="fa-solid <?php echo $ssoMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($ssoMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>

                    <h3 class="h6 fw-bold">Currently linked</h3>
                    <?php if (empty($linkedSsoProviders)) { ?>
                    <p class="text-body-secondary" id="sso-linked-list-empty">No providers linked yet.</p>
                    <?php } else { ?>
                    <ul class="list-group mb-3" id="sso-linked-list">
                        <?php foreach ($linkedSsoProviders as $linkedProvider) { ?>
                        <?php
                        // 🛡️ Never offer to unlink the account's LAST sign-in
                        // method (no password set AND this is the only linked
                        // provider) - mirrors unlinkOAuthProviderForUser()'s
                        // own server-side enforcement, rendered here too so
                        // the control is not misleadingly shown as available.
                        $isOnlyCredential = (!$accountHasPasswordSet && count($linkedSsoProviders) <= 1);
                        ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2"
                            data-oauth-id="<?php echo (int) $linkedProvider['id']; ?>">
                            <div>
                                <i class="<?php echo htmlspecialchars(ssoProviderIconClass($linkedProvider['provider']), ENT_QUOTES, 'UTF-8'); ?> me-1" aria-hidden="true"></i>
                                <strong><?php echo htmlspecialchars($linkedProvider['display_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                <div class="small text-body-secondary">
                                    <code><?php echo htmlspecialchars($linkedProvider['masked_subject'], ENT_QUOTES, 'UTF-8'); ?></code>
                                    &middot; Linked <?php echo htmlspecialchars(siteFormatDatabaseTime((string) $linkedProvider['linked_at'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            </div>
                            <?php if ($isOnlyCredential) { ?>
                            <span class="badge text-bg-secondary" title="Set a password before unlinking your only sign-in method">
                                Only sign-in method
                            </span>
                            <?php } else { ?>
                            <form method="POST" action="/account/#sso-section" class="unlink-sso-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="oauth_unlink_submit" value="1">
                                <input type="hidden" name="oauth_id" value="<?php echo (int) $linkedProvider['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="fa-solid fa-link-slash me-1" aria-hidden="true"></i> Unlink
                                </button>
                            </form>
                            <?php } ?>
                        </li>
                        <?php } ?>
                    </ul>
                    <?php } ?>

                    <?php if (!empty($availableSsoProviders)) { ?>
                    <h3 class="h6 fw-bold">Link another provider</h3>
                    <div class="d-flex gap-2 flex-wrap" id="sso-link-buttons">
                        <?php foreach ($availableSsoProviders as $availableProvider) { ?>
                        <form method="POST" action="/auth/<?php echo rawurlencode($availableProvider['provider']); ?>" class="d-inline">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="next" value="/account/#sso-section">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">
                                <i class="<?php echo htmlspecialchars($availableProvider['iconClass'], ENT_QUOTES, 'UTF-8'); ?> me-1" aria-hidden="true"></i>
                                Link <?php echo htmlspecialchars($availableProvider['displayName'], ENT_QUOTES, 'UTF-8'); ?>
                            </button>
                        </form>
                        <?php } ?>
                    </div>
                    <?php } ?>
                </div>
            </div>

            <?php /* ================================================================
                 🔑 API Keys Section (Epic E7 stage 1, #54)
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="api-keys-section">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-key me-2" aria-hidden="true"></i>API keys</h2>
                    <span class="badge <?php echo $atApiKeysCap ? 'text-bg-warning' : 'text-bg-secondary'; ?>" id="api-keys-usage-badge">
                        <?php
                        echo htmlspecialchars((string) $apiKeysActiveCount, ENT_QUOTES, 'UTF-8');
                        echo ' / ';
                        echo $apiKeysLimit === -1
                            ? 'Unlimited'
                            : htmlspecialchars((string) $apiKeysLimit, ENT_QUOTES, 'UTF-8');
                        ?> active
                    </span>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        API keys let external tools (scripts, partner integrations, a future companion app)
                        call the CueRCode API on your behalf. Grant a key only the scopes an integration
                        actually needs.<?php if ($apiKeysCanEnd) { ?> A key ends when it has not been used for <?php echo htmlspecialchars($apiKeyUnusedWords, ENT_QUOTES, 'UTF-8'); ?>; each use starts that time again.<?php if ($apiKeyReminderWords !== '') { ?> <?php echo htmlspecialchars($apiKeyReminderWords, ENT_QUOTES, 'UTF-8'); ?><?php } ?><?php } ?>
                    </p>

                    <?php
                    // ⚠️ A "no scopes" warning rides on the end of the success message. Split it
                    //    off so it shows in its OWN warning-style box, not inside the green one.
                    $apiKeyWarningText = '';
                    $apiKeyMainText    = $apiKeyMessage !== null ? (string) $apiKeyMessage['text'] : '';
                    if ($apiKeyMessage !== null && $apiKeyMessage['success']) {
                        $apiKeyWarningPos = strpos($apiKeyMainText, ' Warning: ');
                        if ($apiKeyWarningPos !== false) {
                            $apiKeyWarningText = trim(substr($apiKeyMainText, $apiKeyWarningPos + 1));
                            $apiKeyMainText    = substr($apiKeyMainText, 0, $apiKeyWarningPos);
                        }
                    }
                    ?>
                    <?php if ($apiKeyMessage !== null) { ?>
                    <div class="alert <?php echo $apiKeyMessage['success'] ? 'alert-success' : 'alert-danger'; ?>"
                         role="<?php echo $apiKeyMessage['success'] ? 'status' : 'alert'; ?>" id="api-key-message">
                        <i class="fa-solid <?php echo $apiKeyMessage['success'] ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($apiKeyMainText, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <?php if ($apiKeyWarningText !== '') { ?>
                    <div class="alert alert-warning" role="alert" id="api-key-warning">
                        <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($apiKeyWarningText, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>
                    <div id="api-key-ajax-alert" class="alert d-none" role="alert" aria-live="assertive"></div>

                    <?php if ($oneTimeApiKeySecret !== null) { ?>
                    <?php /* ♿ role="alert": a one-time secret must be impossible to miss and is NEVER retrievable again. */ ?>
                    <div class="alert alert-warning" role="alert" id="api-key-one-time-secret">
                        <p class="fw-bold mb-1">
                            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                            Copy this key now - you will not be able to see it again.
                        </p>
                        <div class="input-group">
                            <input type="text" class="form-control font-monospace" readonly
                                   id="api-key-one-time-value"
                                   value="<?php echo htmlspecialchars((string) $oneTimeApiKeySecret['api_key'], ENT_QUOTES, 'UTF-8'); ?>"
                                   aria-label="Your new API key - copy it now">
                            <button type="button" class="btn btn-outline-secondary" id="api-key-copy-btn"
                                    data-copy-target="api-key-one-time-value" aria-label="Copy API key to clipboard">
                                <i class="fa-solid fa-copy me-1" aria-hidden="true"></i> Copy
                            </button>
                        </div>
                        <p class="form-text mb-0 mt-1">
                            Name: <strong><?php echo htmlspecialchars((string) $oneTimeApiKeySecret['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            &middot; Prefix: <code><?php echo htmlspecialchars((string) $oneTimeApiKeySecret['prefix'], ENT_QUOTES, 'UTF-8'); ?></code>
                        </p>
                    </div>
                    <?php } ?>

                    <?php if ($atApiKeysCap) { ?>
                    <?php /* ♿ Upgrade prompt: visible/announced, never silently hidden */ ?>
                    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2" role="alert">
                        <span>
                            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                            You have reached your plan's API key limit.
                        </span>
                        <a href="<?php echo htmlspecialchars($upgradeUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-primary">
                            See plans
                        </a>
                    </div>
                    <?php } else { ?>
                    <form method="POST" action="/account/#api-keys-section" class="row g-3 mb-4" id="api-key-create-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="api_key_create_submit" value="1">
                        <div class="col-md-6">
                            <label for="api-key-name" class="form-label">Key name</label>
                            <input type="text" class="form-control" id="api-key-name" name="api_key_name" maxlength="100" required
                                   placeholder="e.g. My CMS integration">
                        </div>
                        <div class="col-12">
                            <fieldset>
                                <legend class="form-label h6">Scopes</legend>
                                <?php foreach (CUERCODE_API_KEY_SCOPE_ALLOWLIST as $scopeOption) { ?>
                                <?php
                                // 🔗 Decision 0047: the dynamic-code permission is drawn on its own below,
                                //    with what it allows, so it is only ever chosen deliberately.
                                if ($scopeOption === CUERCODE_API_KEY_DYNAMIC_SCOPE) {
                                    continue;
                                }
                                ?>
                                <?php $scopeCheckboxId = 'api-key-scope-' . str_replace(':', '-', $scopeOption); ?>
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="checkbox" name="api_key_scopes[]"
                                           id="<?php echo htmlspecialchars($scopeCheckboxId, ENT_QUOTES, 'UTF-8'); ?>"
                                           value="<?php echo htmlspecialchars($scopeOption, ENT_QUOTES, 'UTF-8'); ?>">
                                    <label class="form-check-label" for="<?php echo htmlspecialchars($scopeCheckboxId, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars(apiKeyScopeLabel($scopeOption), ENT_QUOTES, 'UTF-8'); ?>
                                    </label>
                                </div>
                                <?php } ?>
                                <div class="form-text">Tick at least one. A key with no scopes ticked cannot call any scoped endpoint (403 INSUFFICIENT_SCOPE); open endpoints such as /types, /formats, /health and /auth/* still work. For a simple integration that makes QR codes, tick Generate (and Download to fetch the image). Scopes cannot be changed later; to change them, revoke the key and create a new one.</div>
                                <?php $dynamicScopeId = 'api-key-scope-' . CUERCODE_API_KEY_DYNAMIC_SCOPE; ?>
                                <div class="form-check mt-3">
                                    <input class="form-check-input" type="checkbox" name="api_key_scopes[]"
                                           id="<?php echo htmlspecialchars($dynamicScopeId, ENT_QUOTES, 'UTF-8'); ?>"
                                           value="<?php echo htmlspecialchars(CUERCODE_API_KEY_DYNAMIC_SCOPE, ENT_QUOTES, 'UTF-8'); ?>"
                                           aria-describedby="<?php echo htmlspecialchars($dynamicScopeId . '-help', ENT_QUOTES, 'UTF-8'); ?>">
                                    <label class="form-check-label fw-semibold" for="<?php echo htmlspecialchars($dynamicScopeId, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars(apiKeyScopeLabel(CUERCODE_API_KEY_DYNAMIC_SCOPE), ENT_QUOTES, 'UTF-8'); ?>
                                    </label>
                                    <div class="form-text" id="<?php echo htmlspecialchars($dynamicScopeId . '-help', ENT_QUOTES, 'UTF-8'); ?>">Only tick this if the program using the key should manage your dynamic codes. With it, the key can make dynamic codes (each one uses up a place in your limit for good), send any of your printed dynamic codes to a different website, and switch them off. Without it, the key cannot touch your dynamic codes at all. Keys you made before this option existed do not have it.</div>
                                </div>
                            </fieldset>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary" id="api-key-create-btn">
                                <i class="fa-solid fa-plus me-1" aria-hidden="true"></i> Create key
                            </button>
                        </div>
                    </form>
                    <?php } ?>

                    <h3 class="h6 fw-bold">Your keys</h3>
                    <?php if (empty($userApiKeys)) { ?>
                    <?php /* 📭 Empty state. cuercode-account-dashboard.js renders the same markup
                             (renderApiKeysList) if the list ever becomes empty again. */ ?>
                    <div class="text-center py-4" id="api-keys-list-empty">
                        <p class="mb-3">
                            <i class="fa-solid fa-key fa-2x text-cuercode-primary opacity-75" aria-hidden="true"></i>
                        </p>
                        <p class="fw-semibold mb-1">You have not created any API keys yet.</p>
                        <p class="text-body-secondary mb-3">
                            An API key lets your own software create QR codes through the CueRCode API.
                        </p>
                        <?php if (!$atApiKeysCap) { ?>
                        <a href="#api-key-name" class="btn btn-primary">
                            <i class="fa-solid fa-plus me-1" aria-hidden="true"></i> Name your first key
                        </a>
                        <?php } ?>
                    </div>
                    <?php } else { ?>
                    <div class="d-flex flex-column gap-2" id="api-keys-list">
                        <?php foreach ($userApiKeys as $apiKeyItem) { ?>
                        <div class="border rounded p-3" data-api-key-id="<?php echo (int) $apiKeyItem['id']; ?>">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                <?php /* 📱 #235: a key's name may have no spaces. */ ?>
                                <div class="cuercode-wrap-anywhere">
                                    <div class="fw-semibold">
                                        <?php echo htmlspecialchars((string) $apiKeyItem['name'], ENT_QUOTES, 'UTF-8'); ?>
                                        <?php if ($apiKeyItem['status'] === 'active') { ?>
                                        <span class="badge text-bg-success ms-1">Active</span>
                                        <?php } elseif ($apiKeyItem['status'] === 'replaced') { ?>
                                        <span class="badge text-bg-warning ms-1">Old key, still working</span>
                                        <?php } elseif ($apiKeyItem['status'] === 'expired') { ?>
                                        <span class="badge text-bg-secondary ms-1">Ended</span>
                                        <?php } else { ?>
                                        <span class="badge text-bg-secondary ms-1">Revoked</span>
                                        <?php } ?>
                                    </div>
                                    <div class="small text-body-secondary">
                                        <code><?php echo htmlspecialchars((string) $apiKeyItem['prefix'], ENT_QUOTES, 'UTF-8'); ?>&hellip;</code>
                                        &middot; Created <?php echo htmlspecialchars(siteFormatDatabaseTime((string) $apiKeyItem['created_at'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?>
                                        &middot; Last used
                                        <?php
                                        if ($apiKeyItem['last_used_at'] !== null) {
                                            echo htmlspecialchars(siteFormatDatabaseTime((string) $apiKeyItem['last_used_at'], 'j M Y H:i'), ENT_QUOTES, 'UTF-8');
                                        } else {
                                            echo 'never';
                                        }
                                        ?>
                                        &middot; <?php echo (int) $apiKeyItem['rate_limits']['per_min']; ?>/min, <?php echo (int) $apiKeyItem['rate_limits']['per_day']; ?>/day
                                    </div>
                                    <?php $apiKeyEndWords = accountApiKeyEndWords($apiKeyItem); ?>
                                    <?php if ($apiKeyEndWords !== '') { ?>
                                    <div class="small text-body-secondary"><?php echo htmlspecialchars($apiKeyEndWords, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php } ?>
                                    <?php $apiKeyUseWords = accountApiKeyUseWords($apiKeyItem); ?>
                                    <?php if ($apiKeyUseWords !== '') { ?>
                                    <div class="small text-body-secondary"><?php echo htmlspecialchars($apiKeyUseWords, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php } ?>
                                    <div class="mt-1">
                                        <?php if (empty($apiKeyItem['scopes'])) { ?>
                                        <span class="badge bg-body-tertiary border text-body-secondary">No scopes granted</span>
                                        <?php } else { ?>
                                        <?php foreach ($apiKeyItem['scopes'] as $grantedScope) { ?>
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle me-1"><?php echo htmlspecialchars($grantedScope, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php } ?>
                                        <?php } ?>
                                    </div>
                                </div>
                                <?php if ($apiKeyItem['is_active']) { ?>
                                <div class="d-flex gap-2 flex-wrap">
                                    <form method="POST" action="/account/#api-keys-section" class="d-inline revoke-api-key-form">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="api_key_revoke_submit" value="1">
                                        <input type="hidden" name="api_key_id" value="<?php echo (int) $apiKeyItem['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                            <i class="fa-solid fa-trash me-1" aria-hidden="true"></i> Revoke
                                        </button>
                                    </form>
                                </div>
                                <?php } ?>
                            </div>
                            <?php /* 🔄 #236: replacing asks what happens to the old key. It opens
                                     without JavaScript. An ended key has nothing to choose. */ ?>
                            <?php if ($apiKeyItem['status'] === 'active' || ($apiKeyItem['status'] === 'expired' && $apiKeyItem['replaced_by'] === null && $apiKeysCanEnd)) { ?>
                            <details class="mt-2">
                                <summary class="small">Replace this key<span class="visually-hidden">: <?php echo htmlspecialchars((string) $apiKeyItem['name'], ENT_QUOTES, 'UTF-8'); ?></span></summary>
                                <form method="POST" action="/account/#api-keys-section" class="mt-2 rotate-api-key-form">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="api_key_rotate_submit" value="1">
                                    <input type="hidden" name="api_key_id" value="<?php echo (int) $apiKeyItem['id']; ?>">
                                    <?php if ($apiKeyItem['status'] === 'expired') { ?>
                                    <p class="small mb-2">You get a new key with the same name, scopes and limits. The old key has ended and will not work again.</p>
                                    <?php } elseif ($apiKeyOverlapDays === 0) { ?>
                                    <p class="small mb-2">You get a new key with the same name, scopes and limits. The old key stops working at once.</p>
                                    <?php } else { ?>
                                    <fieldset>
                                        <legend class="small mb-2">You get a new key with the same name, scopes and limits. What should happen to the old key?</legend>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="old_key" value="keep" checked id="old-key-keep-<?php echo (int) $apiKeyItem['id']; ?>">
                                            <label class="form-check-label small" for="old-key-keep-<?php echo (int) $apiKeyItem['id']; ?>">Keep the old key working for <?php echo htmlspecialchars($apiKeyOverlapWords, ENT_QUOTES, 'UTF-8'); ?>, so you have time to change your program</label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="old_key" value="now" id="old-key-now-<?php echo (int) $apiKeyItem['id']; ?>">
                                            <label class="form-check-label small" for="old-key-now-<?php echo (int) $apiKeyItem['id']; ?>">Stop the old key now. Choose this if someone else may have it</label>
                                        </div>
                                    </fieldset>
                                    <?php } ?>
                                    <button type="submit" class="btn btn-sm btn-outline-primary mt-2">
                                        <i class="fa-solid fa-arrows-rotate me-1" aria-hidden="true"></i> Replace key
                                    </button>
                                </form>
                            </details>
                            <?php } ?>
                        </div>
                        <?php } ?>
                    </div>
                    <?php } ?>
                </div>
            </div>

            <?php /* ================================================================
                 📦 Your Data Section (GDPR/CCPA data-subject rights, #37/#52)
                 ================================================================ */ ?>
            <div class="card shadow-sm mb-4" id="data-section">
                <div class="card-header bg-transparent">
                    <h2 class="h5 mb-0"><i class="fa-solid fa-database me-2" aria-hidden="true"></i>Your data</h2>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Under GDPR, CCPA, and similar privacy laws you have the right to access a copy of your
                        data and to have your account erased. See our
                        <a href="/privacy#rights">Privacy Policy</a> for the full details, including the
                        limited retention exceptions for financial/audit records described below.
                    </p>

                    <?php /* ============================================================
                         📤 Download my data (access / export / portability)
                         ============================================================ */ ?>
                    <h3 class="h6 fw-bold">Download my data</h3>
                    <p class="text-body-secondary">
                        Get a complete, machine-readable (JSON) copy of your profile, saved QR codes,
                        codes you made but have not saved, dynamic QR codes, active sessions, subscriptions and payment history, linked sign-in
                        providers, and API keys. Secrets, password hashes, session tokens, and SSO access/refresh tokens are
                        never included.
                    </p>
                    <a href="/account/export/" class="btn btn-outline-primary mb-4" id="download-data-btn">
                        <i class="fa-solid fa-download me-1" aria-hidden="true"></i> Download my data
                    </a>

                    <?php /* ============================================================
                         🗑️ Delete my account (erasure)
                         ============================================================ */ ?>
                    <h3 class="h6 fw-bold text-danger">Delete my account</h3>

                    <?php if ($eraseMessage !== null) { ?>
                    <div class="alert alert-danger" role="alert" id="erase-message">
                        <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($eraseMessage['text'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php } ?>

                    <div class="alert alert-warning" role="alert">
                        <p class="fw-bold mb-1">
                            <i class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>
                            This action is permanent and cannot be undone.
                        </p>
                        <p class="mb-0">
                            Deleting your account immediately: replaces your email address and display name
                            with an anonymous placeholder and permanently clears your password (you will
                            never be able to sign back in); signs you out of every device; deactivates every
                            API key; unlinks every SSO provider (Microsoft&nbsp;365, Google); and removes every
                            saved QR code from your library. Subscription and payment records are kept
                            (detached from your identity) for the legally-required financial/audit retention
                            period - see <a href="/privacy#retention" class="alert-link">Section&nbsp;7 of our Privacy Policy</a>.
                        </p>
                        <?php if ($eraseHeldWords !== '') { ?>
                        <p class="mb-0 mt-2">
                            You choose below what happens to your <?php echo htmlspecialchars($eraseHeldWords, ENT_QUOTES, 'UTF-8'); ?>.
                        </p>
                        <?php } ?>
                    </div>

                    <form method="POST" action="/account/#data-section" id="erase-account-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="erase_account_submit" value="1">

                        <div class="mb-3">
                            <label for="erase-current-password" class="form-label">Current password</label>
                            <input type="password" class="form-control" id="erase-current-password"
                                   name="erase_current_password" autocomplete="current-password" required maxlength="256">
                        </div>

                        <?php if ($eraseHeldWords !== '') { ?>
                        <?php /* 🔗 Decision 0050: one choice for ALL the member's dynamic codes,
                                 and for their web-link codes that use a short link,
                                 "switch off" ticked by default. */ ?>
                        <fieldset class="mb-3" id="erase-dynamic-codes" aria-describedby="erase-dynamic-codes-help">
                            <legend class="form-label h6">
                                What should happen to your <?php echo htmlspecialchars($eraseHeldWords, ENT_QUOTES, 'UTF-8'); ?>?
                            </legend>
                            <?php foreach (dynamicQrErasureChoiceLabels() as $eraseChoiceKey => $eraseChoiceText) { ?>
                            <?php $eraseChoiceId = 'erase-dynamic-' . str_replace('_', '-', $eraseChoiceKey); ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="erase_dynamic_codes"
                                       id="<?php echo htmlspecialchars($eraseChoiceId, ENT_QUOTES, 'UTF-8'); ?>"
                                       value="<?php echo htmlspecialchars($eraseChoiceKey, ENT_QUOTES, 'UTF-8'); ?>"
                                       aria-describedby="<?php echo htmlspecialchars($eraseChoiceId . '-help', ENT_QUOTES, 'UTF-8'); ?>"
                                       <?php if ($eraseChoiceKey === CUERCODE_ERASURE_DYNAMIC_DEFAULT) { ?>checked<?php } ?>>
                                <label class="form-check-label" for="<?php echo htmlspecialchars($eraseChoiceId, ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo htmlspecialchars($eraseChoiceText['label'], ENT_QUOTES, 'UTF-8'); ?>
                                </label>
                                <div class="form-text mt-0" id="<?php echo htmlspecialchars($eraseChoiceId . '-help', ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo htmlspecialchars($eraseChoiceText['help'], ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            </div>
                            <?php } ?>
                            <div class="form-text" id="erase-dynamic-codes-help">
                                Codes we have suspended stay suspended whatever you choose. Codes kept working can still be
                                reported, we keep checking their destinations for harmful pages, and we may suspend them.
                                We keep only what is needed to send people on: the short address and the destination. When a
                                code is switched off, its destination is removed. See
                                <a href="/privacy#dynamic-codes-deleted">our Privacy Policy</a>.
                            </div>
                        </fieldset>
                        <?php } ?>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="erase-acknowledge"
                                   name="erase_acknowledge" value="1" required>
                            <label class="form-check-label" for="erase-acknowledge">
                                I understand this action is irreversible and permanently anonymises my account.
                            </label>
                        </div>

                        <div class="mb-3">
                            <label for="erase-confirm-phrase" class="form-label">
                                Type <strong>DELETE</strong> to confirm
                            </label>
                            <input type="text" class="form-control" id="erase-confirm-phrase"
                                   name="erase_confirm_phrase" required pattern="DELETE"
                                   autocomplete="off" aria-describedby="erase-confirm-phrase-help">
                            <div class="form-text" id="erase-confirm-phrase-help">
                                Type the word DELETE in capital letters exactly as shown.
                            </div>
                        </div>

                        <button type="submit" class="btn btn-danger" id="erase-account-btn">
                            <i class="fa-solid fa-user-slash me-1" aria-hidden="true"></i> Permanently delete my account
                        </button>
                    </form>
                </div>
            </div>

            <?php /* ================================================================
                 🚪 Logout
                 ================================================================ */ ?>
            <form method="POST" action="/account/">
                <?php echo csrfField(); ?>
                <input type="hidden" name="logout_submit" value="1">
                <button type="submit" class="btn btn-outline-secondary" id="logout-btn">
                    <i class="fa-solid fa-right-from-bracket me-1" aria-hidden="true"></i> Sign out
                </button>
            </form>
        </div>
    </section>

    <script>
        <?php /* 📊 Config for cuercode-account-dashboard.js */ ?>
        var CueRCodeAccountConfig = {
            apiBase: '/api/v1',
            savedCodesLimit: <?php echo json_encode($savedCodesLimit); ?>,
            savedCodesCount: <?php echo json_encode($savedCodesCount); ?>,
            apiKeysLimit: <?php echo json_encode($apiKeysLimit); ?>,
            apiKeysCount: <?php echo json_encode($apiKeysActiveCount); ?>,
            apiKeyScopeAllowlist: <?php echo json_encode(CUERCODE_API_KEY_SCOPE_ALLOWLIST); ?>,
            upgradeUrl: <?php echo json_encode($upgradeUrl); ?>,
            apiKeysCanEnd: <?php echo json_encode($apiKeysCanEnd); ?>,
            apiKeyOverlapDays: <?php echo json_encode($apiKeyOverlapDays); ?>,
            timeZone: <?php echo json_encode(date_default_timezone_get()); ?>
        };
    </script>

<?php
require_once CUERCODE_INCLUDES_DIR . 'footer.php';
