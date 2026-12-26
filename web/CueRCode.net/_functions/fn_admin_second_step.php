<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - The second sign-in step, for Global Admins (#218, 0139)
 * ==============================================================================
 *
 * Path: _functions/fn_admin_second_step.php
 *
 * Three things a Global Admin, or the owner at the command line, can do:
 *   - see which Global Admins have the step on, before requiring it;
 *   - require it (the setting admin_second_step_required; its guard is here);
 *   - turn the step off for a MEMBER who lost their phone and codes, or, only
 *     from the command line, for anybody.
 * One admin can never turn off another admin's step on the website: a single
 * stolen admin account would otherwise open the others.
 *
 * Loading this file defines functions only.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         fn_second_step.php
 * @see         ../public_html/admin/second-step/index.php
 * @see         ../_includes/cli/second_step.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $adminStepScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $adminStepScriptFilename = '';
}
if (basename($adminStepScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_second_step.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';

/**
 * 🚦 May Global Admins be required to have the step? Only when whoever switches
 *    it on has it, with a spare way in, so that at least one admin is known to
 *    get through.
 *
 * @param int $adminUserID Who is saving the setting
 * @return string '' = yes, otherwise the reason in plain words
 */
function adminSecondStepSwitchOnProblem(int $adminUserID): string
{
    if (recordColumnReady('tblUsers', 'secondStepOnAt') !== true) {
        return 'Database upgrade 0072 is needed before the second sign-in step can be required.';
    }
    $methods = secondStepMethods($adminUserID);
    $isOn    = secondStepIsOn($adminUserID);
    if ($methods === null || $isOn === null) {
        return 'Your own second sign-in step could not be read, so nothing was changed. Please try again.';
    }
    if (!$isOn || count($methods['apps']) + count($methods['passkeys']) === 0) {
        return 'Turn on the second sign-in step for your own account first (Your account, Second sign-in step), so that you are not locked out.';
    }
    if ($methods['codesLeft'] === 0) {
        return 'You have no recovery codes left. Make new ones first (Your account, Second sign-in step), so that you are not locked out.';
    }

    return '';
}

/**
 * 📋 Every Global Admin account, and whether it has the step.
 *
 * @return array<int, array{userID: int, email: string, status: string, onSince: string|null}>|null Null when it could not be read
 */
function adminSecondStepAdmins(): ?array
{
    if (recordColumnReady('tblUsers', 'secondStepOnAt') !== true) {
        return null;
    }
    try {
        $stmt = dbQuery(
            "SELECT `userID`, `email`, `status`, `secondStepOnAt` FROM `tblUsers` WHERE `roleID` = ? AND `status` IN ('active', 'pending', 'suspended') ORDER BY `userID`",
            'i',
            [CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    $admins = [];
    foreach ($rows as $row) {
        $admins[] = ['userID' => (int) $row['userID'], 'email' => (string) $row['email'], 'status' => (string) $row['status'], 'onSince' => $row['secondStepOnAt']];
    }

    return $admins;
}

/**
 * 📴 Turn one account's step off, sign it out everywhere and write it down, all
 *    in one transaction; then tell its owner.
 *
 * @param int                  $userID
 * @param string               $reasonCode   'admin_help' or 'access_reset'
 * @param int|null             $byUserID     The admin (null = the command line)
 * @param bool                 $refuseAdmins Refuse a Global Admin's account
 * @param array<string, mixed> $auditEntry   For adminAuditWrite(); its changes are filled in here
 * @return array{ok: bool, message: string}
 */
function adminSecondStepReset(int $userID, string $reasonCode, ?int $byUserID, bool $refuseAdmins, array $auditEntry): array
{
    if (recordColumnReady('tblUsers', 'secondStepOnAt') !== true || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be done yet.'];
    }
    $db = getDB();
    try {
        $db->begin_transaction();
        $stmt = dbQuery('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE', 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            $db->rollback();
            return ['ok' => false, 'message' => 'That account was not found, so nothing was changed.'];
        }
        if ($refuseAdmins && adminUserHoldsGlobalAdminRole($userID)) {
            $db->rollback();
            return ['ok' => false, 'message' => 'That is a Global Admin. Their second step can only be turned off by themselves, with the emergency recovery file, or at the command line of the server. Nothing was changed.'];
        }
        if ($row['secondStepOnAt'] === null) {
            $db->rollback();
            return ['ok' => false, 'message' => 'That account does not have the second step on, so there is nothing to turn off.'];
        }

        secondStepEndEverything($userID, $reasonCode, $byUserID);
        $stmt = dbQuery('UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `userID` = ? AND `revokedAt` IS NULL', 'i', [$userID]);
        $stmt->close();

        $auditEntry['changes'] = ['secondStepOn' => ['old' => 1, 'new' => 0]];
        if (!adminAuditWrite($auditEntry)) {
            throw new \RuntimeException('the admin change log could not be written');
        }
        $db->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly($db);
        if (function_exists('logError')) {
            logError('error', 'A second sign-in step could not be turned off for somebody', 'userID ' . $userID . ' | ' . get_class($e));
        }
        return ['ok' => false, 'message' => 'That could not be done. Nothing was changed. Please try again.'];
    }

    secondStepNotify($userID, 'The second sign-in step of your CueRCode account was turned off', [
        'Our team turned off the second sign-in step of your account and signed you out everywhere. Your apps, passkeys and recovery codes for it no longer work. Your password was not changed.',
        'If you asked for this, sign in and turn it on again under "Second sign-in step" on your account page.',
        'If you did not ask, reset your password now with "Forgot password" on the sign-in page, and tell us.',
    ]);

    return ['ok' => true, 'message' => 'The second sign-in step of account ' . $userID . ' is off, and the account was signed out everywhere.'];
}

/**
 * 🤝 A Global Admin helps a member who lost their app and codes.
 *
 * @param array<string, mixed> $admin   From requireGlobalAdminPage() (the page checks the fresh password)
 * @param int                  $userID
 * @param string               $reason  As typed
 * @param bool                 $checked "I have checked that this is the owner"
 * @return array{ok: bool, message: string}
 */
function adminSecondStepHelpMember(array $admin, int $userID, string $reason, bool $checked): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin_api_keys.php';
    $reasonCheck = adminApiKeyReasonCheck($reason);
    if (!$reasonCheck['ok']) {
        return ['ok' => false, 'message' => $reasonCheck['error']];
    }
    if (!$checked) {
        return ['ok' => false, 'message' => 'First make sure the person asking is the owner of the account, then tick the box. Nothing was changed.'];
    }
    $adminUserID = (int) $admin['userID'];
    if (adminAccessDecision(['userID' => $adminUserID], adminLoadAccessRow($adminUserID)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can do this, so nothing was changed.'];
    }
    // 🧪 Decisions 0078 and 0085: on a test site only test accounts; an unknown
    //    copy changes nothing.
    $copyRefusal = adminApiKeyEndRefusal($userID);
    if ($copyRefusal !== '') {
        return ['ok' => false, 'message' => $copyRefusal];
    }

    return adminSecondStepReset(
        $userID,
        'admin_help',
        $adminUserID,
        true,
        adminAuditEntryForAdmin($admin, 'account.second_step_off', 'user', (string) $userID, 'success', [], $reasonCheck['reason'])
    );
}

// ==============================================================================
// 💻 Command line
// ==============================================================================

/**
 * 🧾 What was asked at the command line? PURE.
 *
 * @param array<int, mixed> $arguments Without the script's own name
 * @return array{action: string, email: string, error: string}
 */
function adminSecondStepCliParse(array $arguments): array
{
    $asked = ['action' => 'status', 'email' => '', 'error' => ''];
    if ($arguments === [] || $arguments === ['status']) {
        return $asked;
    }
    if ($arguments === ['--help'] || $arguments === ['-h']) {
        $asked['action'] = 'help';
        return $asked;
    }
    if ($arguments === ['not-required']) {
        $asked['action'] = 'not-required';
        return $asked;
    }
    if ($arguments[0] === 'reset' && count($arguments) === 2 && is_string($arguments[1]) && $arguments[1] !== '') {
        return ['action' => 'reset', 'email' => $arguments[1], 'error' => ''];
    }
    $asked['error'] = 'That was not understood.';

    return $asked;
}

/**
 * 🧾 An entry for the admin change log, made at the command line. PURE.
 *
 * @param string $actor      From adminCliActorLabel()
 * @param string $action
 * @param string $entityType
 * @param string $entityKey
 * @return array<string, mixed>
 */
function adminSecondStepCliAudit(string $actor, string $action, string $entityType, string $entityKey): array
{
    return [
        'actorType'   => 'cli',
        'actorUserID' => null,
        'actorLabel'  => $actor,
        'action'      => $action,
        'entityType'  => $entityType,
        'entityKey'   => $entityKey,
        'outcome'     => 'success',
        'changes'     => [],
        'reason'      => 'Changed with _includes/cli/second_step.php',
        'requestIP'   => null,
        'userAgent'   => null,
    ];
}

/**
 * 📴 `reset <email>`: turn the step off for any account, Global Admins too.
 *
 * @param string $email
 * @param string $actor
 * @return array{ok: bool, message: string}
 */
function adminSecondStepCliReset(string $email, string $actor): array
{
    // 🏷️ Accounts are shared by every copy: a test site's folder changes only
    //    test accounts, and an unknown copy nothing.
    $rows = adminCliFindAccounts(adminNormaliseEmail($email));
    if (!is_array($rows) || count($rows) !== 1) {
        return ['ok' => false, 'message' => 'No single account has exactly that email address. Nothing was changed.'];
    }
    $userID = (int) $rows[0]['userID'];
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin_api_keys.php';
    $copyRefusal = adminApiKeyEndRefusal($userID);
    if ($copyRefusal !== '') {
        return ['ok' => false, 'message' => $copyRefusal];
    }

    return adminSecondStepReset($userID, 'access_reset', null, false, adminSecondStepCliAudit($actor, 'account.second_step_off', 'user', (string) $userID));
}

/**
 * 🔓 `not-required`: Global Admins need not have the step any more. Accounts that
 *    have it on keep it.
 *
 * @param string $actor
 * @return array{ok: bool, message: string}
 */
function adminSecondStepCliNotRequired(string $actor): array
{
    $copyRefusal = siteCopySettingSaveRefusal(CUERCODE_SETTING_ADMIN_SECOND_STEP, '0');
    if ($copyRefusal !== '') {
        return ['ok' => false, 'message' => $copyRefusal . ' Nothing was changed.'];
    }
    if (!secondStepRequiredForAdmins()) {
        return ['ok' => true, 'message' => 'Nothing to change: the second step is not required.'];
    }
    if (!adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so nothing was changed.'];
    }

    $db = getDB();
    try {
        $db->begin_transaction();
        $saved = setConfig(CUERCODE_SETTING_ADMIN_SECOND_STEP, '0', ['group' => 'security', 'type' => 'boolean', 'isSensitive' => false, 'description' => 'Global Admins must have the second sign-in step']);
        $entry = adminSecondStepCliAudit($actor, 'setting.update', 'setting', CUERCODE_SETTING_ADMIN_SECOND_STEP);
        $entry['changes'] = [CUERCODE_SETTING_ADMIN_SECOND_STEP => ['old' => '1', 'new' => '0']];
        if (!$saved || !adminAuditWrite($entry)) {
            throw new \RuntimeException('the setting or the admin change log could not be written');
        }
        $db->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly($db);
        clearConfigCache(CUERCODE_SETTING_ADMIN_SECOND_STEP);
        return ['ok' => false, 'message' => 'The change could not be saved, so nothing was changed. Please run it again.'];
    }
    clearConfigCache(CUERCODE_SETTING_ADMIN_SECOND_STEP);

    return ['ok' => true, 'message' => 'Saved: Global Admins need not have the second step any more.'];
}
