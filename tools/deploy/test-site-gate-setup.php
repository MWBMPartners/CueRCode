<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Fill the upload test's throwaway database (#210 P8)
 * ==============================================================================
 *
 * Path: tools/deploy/test-site-gate-setup.php
 *
 * Used ONLY by tools/deploy/test-sftp-deploy.sh, inside its own throwaway
 * web-server container, against its own throwaway database container. It
 * sets up just enough for real Apache with PHP to show who gets into a test
 * site: the tables and every database upgrade, then three accounts, each
 * with an API key (the gate checks the owner of an X-API-Key header the same
 * way as a signed-in person):
 *
 *   admin   - a Global Admin (always let in);
 *   tester  - an ordinary member ticked for the alpha test site only;
 *   member  - an ordinary member, ticked for nothing.
 *
 * Usage (inside the harness's web container):
 *   php test-site-gate-setup.php <site folder> <database host> <database name> <encryption key>
 * It prints one line per account: "<name> <API key>", then (round 30 L1)
 * "admin-session <session id>" for a signed-in session of the admin. The
 * keys and the session are made here, used once by the harness and thrown
 * away with the containers.
 *
 * Refuses any database name that does not start with "cuercode_gate_".
 *
 * @package     CueRCode
 * @subpackage  Tools
 * @copyright   2025-2026 MWBM Partners Ltd
 * @since       2026-12-01 (#210 P8)
 * @see         tools/deploy/test-sftp-deploy.sh - section G
 */

if (PHP_SAPI !== 'cli' || $argc !== 5) {
    fwrite(STDERR, 'Usage: php test-site-gate-setup.php <site folder> <database host> <database name> <encryption key>' . PHP_EOL);
    exit(2);
}

$gsSite = rtrim($argv[1], '/') . DIRECTORY_SEPARATOR;
$gsHost = $argv[2];
$gsName = $argv[3];
$gsKey  = $argv[4];

if (preg_match('/^cuercode_gate_[a-z0-9_]+$/', $gsName) !== 1) {
    fwrite(STDERR, 'Refusing: the database name must start with cuercode_gate_.' . PHP_EOL);
    exit(2);
}

// ⏳ The database container takes a little while to start.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$gsConn     = null;
$gsDeadline = microtime(true) + 120;
while ($gsConn === null && microtime(true) < $gsDeadline) {
    try {
        $gsConn = new \mysqli($gsHost, 'root', '', '');
    } catch (\Throwable $gsError) {
        usleep(500000);
    }
}
if ($gsConn === null) {
    fwrite(STDERR, 'The database did not answer within 120 seconds.' . PHP_EOL);
    exit(1);
}

// 🏗️ The starting tables and data, as the installer loads them.
$gsConn->query('CREATE DATABASE `' . $gsName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$gsConn->select_db($gsName);
foreach (['install.sql', 'seed_data.sql'] as $gsFile) {
    $gsConn->multi_query((string) file_get_contents($gsSite . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $gsFile));
    do {
        $gsResult = $gsConn->store_result();
        if ($gsResult instanceof \mysqli_result) {
            $gsResult->free();
        }
    } while ($gsConn->more_results() && $gsConn->next_result());
}

// ⬆️ Every database upgrade, with the site's own code.
define('DB_HOST', $gsHost);
define('DB_NAME', $gsName);
define('DB_USER', 'root');
define('DB_PASS', '');
define('ENCRYPTION_KEY', $gsKey);
require_once $gsSite . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $gsSite . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
$gsUpgrade = migrationApplyPending(getDB(), 'cli:harness', false);
if ($gsUpgrade['status'] === 'failed') {
    fwrite(STDERR, 'The database upgrades did not apply: ' . $gsUpgrade['error'] . PHP_EOL);
    exit(1);
}

// 👥 The three accounts and their keys.
$gsAccounts = [
    'admin'  => ['roleID' => 1, 'sites' => ''],
    'tester' => ['roleID' => 3, 'sites' => 'alpha'],
    'member' => ['roleID' => 3, 'sites' => ''],
];
foreach ($gsAccounts as $gsWho => $gsAccount) {
    $gsStmt = dbQuery(
        "INSERT INTO `tblUsers` (`email`, `emailVerifiedAt`, `passwordHash`, `displayName`, `status`, `roleID`, `testerSites`) VALUES (?, '2026-11-01 09:00:00', ?, ?, 'active', ?, ?)",
        'sssis',
        [$gsWho . '@example.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'Harness ' . $gsWho, $gsAccount['roleID'], $gsAccount['sites']]
    );
    $gsUserId = (int) getDB()->insert_id;
    $gsStmt->close();

    $gsApiKey = 'cuercode_' . bin2hex(random_bytes(20));
    $gsStmt   = dbQuery(
        'INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `isActive`) VALUES (?, ?, ?, 1)',
        'ssi',
        [hashAPIKey($gsApiKey), substr($gsApiKey, 0, 12), $gsUserId]
    );
    $gsStmt->close();

    echo $gsWho . ' ' . $gsApiKey . PHP_EOL;

    // 🍪 Round 30 L1 (#210): the admin is also signed in, as a browser would
    //    be: one row in the sessions table (the harness writes the matching
    //    PHP session file in the web container). It proves the gate judges
    //    the owner of an X-API-Key header too, not only the signed-in person.
    if ($gsWho === 'admin') {
        $gsSessionId = bin2hex(random_bytes(32));
        $gsStmt      = dbQuery(
            'INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))',
            'si',
            [$gsSessionId, $gsUserId]
        );
        $gsStmt->close();

        echo 'admin-session ' . $gsSessionId . PHP_EOL;
    }
}
