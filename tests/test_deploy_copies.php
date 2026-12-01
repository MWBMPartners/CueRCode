<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The upload's safety switch and secrets (#210 P0)
 * ==============================================================================
 *
 * Path: tests/test_deploy_copies.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   P0  The upload workflow (.github/workflows/deploy.yml) is armed ONLY by
 *       the new repository variable CUERCODE_DEPLOY_ENABLED. The old switch
 *       SFTP_ENABLED is still read by older copies of the workflow on other
 *       branches, which would upload alpha's code into the live site's
 *       folders, so this file must never read it. Every job carries the new
 *       switch, the job that uploads takes its secrets from the GitHub
 *       Environment `sftp-deploy` (which older copies, having no
 *       `environment:` line, can never read), and no other job reads a
 *       secret.
 *
 *   P2  Each branch goes to its OWN copy through tools/deploy/sftp-deploy.sh
 *       (main -> live, alpha, beta; release-candidate -> rc by a manual run
 *       only), nothing falls back to live, a manual run is dry unless the box
 *       is unticked, stale files go only from the four code folders, and
 *       credentials, the installer lock, password files, pictures, backups,
 *       logs and markers are never uploaded or removed. The real script is
 *       run with each wrong setting and must stop, saying why, before any
 *       connection. (A real SFTP server and Apache: test-sftp-deploy.sh.)
 *
 *   R22 Round twenty-two's upload findings: every checkout drops the GitHub
 *       token and every action is pinned to a commit (M4); decision 0084:
 *       nothing is minified or rewritten before upload and no outside tool
 *       runs in the upload job (only the build information is filled in);
 *       the script's own .htaccess rule (run here with
 *       awk) refuses every access line but a plain refusal (M2); and the
 *       script carries its symlink, checkout and replace-in-one-step guards
 *       (M1, M3, L1, L7, L8; each proved for real by test-sftp-deploy.sh).
 *
 *   NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P0)
 * @since       2026-11-30 (#210 P2) - one copy per branch, the upload script
 * @since       2026-11-30 (#210 round 22) - the upload's review findings
 * @see         .github/workflows/deploy.yml
 * @see         .claude/plans/test-copies-plan.md
 */

$dcWorkflowDir = CUERCODE_TEST_REPO_ROOT . '.github' . DIRECTORY_SEPARATOR . 'workflows' . DIRECTORY_SEPARATOR;
$dcDeployText  = (string) file_get_contents($dcWorkflowDir . 'deploy.yml');

/**
 * 🧩 Split a workflow into its jobs: job name => the job's own lines.
 *
 * @param string $workflowText The text of a workflow file
 * @return array<string, string>
 */
function deployCopiesJobs(string $workflowText): array
{
    $jobs = [];
    $jobsStart = strpos($workflowText, "\njobs:\n");
    if ($jobsStart === false) {
        return $jobs;
    }
    $body = substr($workflowText, $jobsStart + strlen("\njobs:\n"));

    // ✂️ A job starts with exactly two spaces, a name and a colon.
    $parts = preg_split('/^  ([A-Za-z0-9_-]+):\n/m', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $jobs;
    }
    for ($index = 1; $index < count($parts) - 1; $index += 2) {
        $jobs[$parts[$index]] = $parts[$index + 1];
    }

    return $jobs;
}

/**
 * 🚦 Problems with the deploy switch and secrets in a deploy workflow text
 *    ([] = safe). Kept as a function so each weakening can be shown caught.
 *
 * @param string $workflowText The text of deploy.yml
 * @return array<int, string>
 */
function deployCopiesSwitchProblems(string $workflowText): array
{
    $problems = [];

    if (preg_match('/vars\.SFTP_ENABLED/', $workflowText) === 1) {
        $problems[] = 'the old switch vars.SFTP_ENABLED is read';
    }

    $jobs = deployCopiesJobs($workflowText);
    if (!isset($jobs['deploy'])) {
        $problems[] = 'no deploy job';
        return $problems;
    }

    foreach ($jobs as $name => $job) {
        // 🔑 Every job, gate jobs included, waits for the new switch.
        if (preg_match('/^    if: \$\{\{ vars\.CUERCODE_DEPLOY_ENABLED == \'true\' \}\}$/m', $job) !== 1) {
            $problems[] = $name . ': not armed by exactly vars.CUERCODE_DEPLOY_ENABLED == \'true\'';
        }
        // 🔐 Only the upload job may read a secret, and it must take them
        //    from the sftp-deploy environment.
        if ($name !== 'deploy' && str_contains($job, 'secrets.')) {
            $problems[] = $name . ': reads a secret outside the upload job';
        }
    }

    if (preg_match('/^    environment: sftp-deploy$/m', $jobs['deploy']) !== 1) {
        $problems[] = 'deploy: secrets are not taken from the sftp-deploy environment';
    }

    return $problems;
}

assertEquals([], deployCopiesSwitchProblems($dcDeployText), 'P0: deploy.yml is armed only by CUERCODE_DEPLOY_ENABLED and reads secrets only from the sftp-deploy environment: ' . implode(' | ', deployCopiesSwitchProblems($dcDeployText)));
assertContains('NEVER create the old switch SFTP_ENABLED', $dcDeployText, 'P0: the workflow says plainly never to create SFTP_ENABLED');

// 🧬 Each weakening must be caught.
$dcWeakenings = [
    'the old switch on the upload job' => static function (string $text): string {
        return (string) preg_replace("/(\n  deploy:\n(?:    .*\n|\s*\n)*?)    if: \\$\\{\\{ vars\\.CUERCODE_DEPLOY_ENABLED == 'true' \\}\\}\n/", "\$1    if: \${{ vars.SFTP_ENABLED == 'true' }}\n", $text, 1);
    },
    'either switch accepted'           => static function (string $text): string {
        return str_replace("    if: \${{ vars.CUERCODE_DEPLOY_ENABLED == 'true' }}\n", "    if: \${{ vars.CUERCODE_DEPLOY_ENABLED == 'true' || vars.SFTP_ENABLED == 'true' }}\n", $text);
    },
    'environment line removed'         => static function (string $text): string {
        return str_replace("    environment: sftp-deploy\n", '', $text);
    },
    'a gate job unarmed'               => static function (string $text): string {
        return (string) preg_replace("/(\n  tests:\n(?:    .*\n|\s*\n)*?)    if: .*\n/", '$1', $text, 1);
    },
];
foreach ($dcWeakenings as $dcLabel => $dcWeaken) {
    $dcWeakened = $dcWeaken($dcDeployText);
    assertTrue($dcWeakened !== $dcDeployText, 'P0 mutation applied: ' . $dcLabel);
    assertTrue(deployCopiesSwitchProblems($dcWeakened) !== [], 'P0: the switch test catches ' . $dcLabel);
}

// ==============================================================================
// ✅ P2: every branch goes to its OWN copy, through tools/deploy/sftp-deploy.sh
// ==============================================================================
$dcJobs      = deployCopiesJobs($dcDeployText);
$dcDeployJob = '';
if (isset($dcJobs['deploy'])) {
    $dcDeployJob = $dcJobs['deploy'];
}
$dcScriptPath = CUERCODE_TEST_REPO_ROOT . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'sftp-deploy.sh';
$dcScript     = (string) file_get_contents($dcScriptPath);

assertEquals(1, preg_match('/^        run: bash tools\/deploy\/sftp-deploy\.sh$/m', $dcDeployJob), 'P2: the upload job runs the tested script as its whole command');
foreach (['DEPLOY_REF: ${{ github.ref }}', 'DEPLOY_EVENT: ${{ github.event_name }}', 'DEPLOY_DRY_INPUT: ${{ github.event.inputs.dry_run }}', 'SFTP_SERVICE_PATH: ${{ secrets.SFTP_SERVICE_PATH }}', 'SFTP_KNOWN_HOSTS: ${{ secrets.SFTP_KNOWN_HOSTS }}'] as $dcEnvLine) {
    assertContains($dcEnvLine, $dcDeployJob, 'P2: the script gets ' . strtok($dcEnvLine, ':') . ' as an environment value, never in the command text');
}
assertEquals(1, preg_match("/^  push:\n    branches:\n      - main\n      - beta\n      - alpha\n(?:\s*#.*\n)*  workflow_dispatch:/m", $dcDeployText), 'P2: pushes to main, beta and alpha upload; release-candidate only by a manual run (decision 0081)');
assertEquals(1, preg_match("/      dry_run:\n(?:        .*\n)*?        default: true\n/", $dcDeployText), 'P2: a manual run is a dry run unless the box is unticked');
assertFalse(str_contains($dcDeployText, 'public_html_suffix') || str_contains($dcDeployText, 'public_html_dev_alpha'), 'P2: the workflow no longer picks a public_html_dev_* folder per branch');

// 🗺️ The map from branch to copy, and nothing falls back to live.
foreach (['refs/heads/main)              COPY="live"', 'refs/heads/alpha)             COPY="alpha"', 'refs/heads/beta)              COPY="beta"', 'refs/heads/release-candidate) COPY="rc"'] as $dcMap) {
    assertContains($dcMap, $dcScript, 'P2 script map: ' . $dcMap);
}
assertEquals(1, substr_count($dcScript, 'COPY="live"'), 'P2: only main maps to the live copy (no fall-back to live)');

// 📂 Stale files are removed only inside the four code folders.
assertEquals(1, preg_match('/OWNED_FOLDERS=\(\n    "CueRCode\.net\/_functions"\n    "CueRCode\.net\/_includes"\n    "CueRCode\.net\/_libraries"\n    "CueRCode\.net\/public_html"\n\)/', $dcScript), 'P2: removal happens only in _functions, _includes, _libraries and public_html');

// 🚫 Never uploaded and never removed.
foreach ([
    "'(^|/)auth_creds\\.php\$'"          => 'credentials',
    "'(^|/)_auth_keys/[^/]*\\.php\$'"    => 'any PHP file in _auth_keys',
    "'(^|/)\\.installed\\.lock\$'"       => 'the installer lock',
    "'(^|/)\\.htpasswd[^/]*\$'"          => 'password files',
    "'(^|/)_uploads/.'"                  => 'uploaded pictures',
    "'(^|/)_backups/.'"                  => 'backups',
    "'(^|/)_logs/'"                      => 'logs',
    "'(^|/)error_log\$'"                 => 'the PHP error log',
    "'(^|/)\\.cuercode-copy\$'"          => 'the copy marker',
    "'(^|/)\\.cuercode-service-folder\$'" => 'the service marker',
    "'(^|/)\\.well-known/'"              => 'certificate checks',
] as $dcPattern => $dcWhat) {
    assertContains($dcPattern, $dcScript, 'P2: never uploaded or removed: ' . $dcWhat);
}

// 🔒 Test copies are locked to everyone (decisions 0073 and 0077) and the
//    installer reaches alpha only until it is installed (decision 0082).
assertContains("    Require all denied\n", $dcScript, 'P2: the test copy lock denies everyone');
assertContains('if [[ "${COPY}" != "live" ]]; then', $dcScript, 'P2: every copy but live gets the lock');
assertContains('if [[ "${COPY}" == "alpha" ]]; then', $dcScript, 'P2: only alpha may get the installer');
assertContains('_auth_keys/.installed.lock', $dcScript, 'P2: ...until alpha\'s installer lock exists');
assertFalse(preg_match('/^\s*set\s+-[a-z]*x/m', $dcScript) === 1, 'P2: the script never echoes its commands (which would print secrets)');

// 🛑 Wrong settings stop the run before any connection (the real script, run
//    here with stand-in values; it fails before it needs lftp or a server).
$dcRun = static function (array $dcEnv) use ($dcScriptPath): array {
    $dcBase = [
        'PATH'              => (string) getenv('PATH'),
        'DEPLOY_REF'        => 'refs/heads/main',
        'DEPLOY_EVENT'      => 'push',
        'DEPLOY_DRY_INPUT'  => '',
        'SFTP_HOST'         => 'sftp.example.test',
        'SFTP_PORT'         => '22',
        'SFTP_USER'         => 'deployer',
        'SFTP_SERVICE_PATH' => '/home/deployer/cuercode',
        'SFTP_KNOWN_HOSTS'  => 'sftp.example.test ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIStandInOnly',
        'SFTP_KEY'          => 'stand-in key text',
        'SFTP_PASSWORD'     => '',
    ];
    $dcPipes   = [];
    $dcProcess = proc_open(['bash', $dcScriptPath], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $dcPipes, null, array_merge($dcBase, $dcEnv));
    if (!is_resource($dcProcess)) {
        return ['exit' => -1, 'out' => ''];
    }
    fclose($dcPipes[0]);
    $dcOut = (string) stream_get_contents($dcPipes[1]);
    fclose($dcPipes[1]);
    return ['exit' => proc_close($dcProcess), 'out' => $dcOut];
};
$dcRefusals = [
    'a feature branch'                    => [['DEPLOY_REF' => 'refs/heads/feature'], 'No copy on the server belongs to'],
    'a tag'                               => [['DEPLOY_REF' => 'refs/tags/v1.0.0'], 'No copy on the server belongs to'],
    'release-candidate on a push'         => [['DEPLOY_REF' => 'refs/heads/release-candidate'], 'manual run only'],
    'a scheduled run'                     => [['DEPLOY_EVENT' => 'schedule'], 'Unexpected event'],
    'no server name'                      => [['SFTP_HOST' => ''], 'SFTP_HOST is missing'],
    'a server name with a ;'              => [['SFTP_HOST' => 'a;b'], 'SFTP_HOST is missing'],
    'a user name with a space'            => [['SFTP_USER' => 'de ployer'], 'SFTP_USER'],
    'a port that is a word'               => [['SFTP_PORT' => 'ssh'], 'SFTP_PORT is not a port number'],
    'a port above 65535'                  => [['SFTP_PORT' => '70000'], 'SFTP_PORT is not a port number'],
    'no service path'                     => [['SFTP_SERVICE_PATH' => ''], 'is not a full folder path'],
    'a relative service path'             => [['SFTP_SERVICE_PATH' => 'home/deployer/cuercode'], 'is not a full folder path'],
    'the server root'                     => [['SFTP_SERVICE_PATH' => '/'], 'is not a full folder path'],
    'a whole home folder'                 => [['SFTP_SERVICE_PATH' => '/home/deployer'], 'whole home folder'],
    'a top-level folder'                  => [['SFTP_SERVICE_PATH' => '/srv'], 'whole home folder'],
    'a ".." part'                         => [['SFTP_SERVICE_PATH' => '/home/deployer/cuercode/../x'], "'..'"],
    'a "." part'                          => [['SFTP_SERVICE_PATH' => '/home/deployer/./cuercode'], "'.'"],
    'a "//"'                              => [['SFTP_SERVICE_PATH' => '/home/deployer//cuercode'], "'//'"],
    'a space in the path'                 => [['SFTP_SERVICE_PATH' => '/home/deployer/cue rcode'], 'is not a full folder path'],
    'no pinned host key'                  => [['SFTP_KNOWN_HOSTS' => " \n "], 'SFTP_KNOWN_HOSTS is missing'],
    'no key and no password'              => [['SFTP_KEY' => '', 'SFTP_PASSWORD' => ''], 'Neither SFTP_KEY nor SFTP_PASSWORD'],
    'a password with a double quote'      => [['SFTP_KEY' => '', 'SFTP_PASSWORD' => 'pa"ss'], 'cannot be passed safely'],
];
foreach ($dcRefusals as $dcLabel => [$dcEnv, $dcMessage]) {
    $dcResult = $dcRun($dcEnv);
    assertEquals(1, $dcResult['exit'], 'P2 refuses ' . $dcLabel . ' (exit ' . $dcResult['exit'] . ')');
    assertContains($dcMessage, $dcResult['out'], 'P2: ...and says why (' . $dcLabel . ')');
    assertContains('Nothing was uploaded', $dcResult['out'], 'P2: ...and that nothing was uploaded (' . $dcLabel . ')');
    assertFalse(str_contains($dcResult['out'], 'stand-in key text'), 'P2: ...without printing the key (' . $dcLabel . ')');
}

// 🐳 The full behaviour (a real SFTP server, real Apache) is proved by
//    tools/deploy/test-sftp-deploy.sh, which needs Docker; it is not part of
//    this suite. This only checks it exists and covers each promise.
$dcHarness = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'test-sftp-deploy.sh');
foreach (['== A. Wrong settings', '== B. A manual run is a dry run', '== C. The live copy: server-owned files survive, stale code goes', '== D. Alpha: locked', '== F. An empty source folder', '== G. Visitors: who gets into the test copies'] as $dcSection) {
    assertContains($dcSection, $dcHarness, 'P2 Docker proof covers: ' . $dcSection);
}

// ==============================================================================
// ✅ Round 22 M4: the job that holds the SSH key runs no unpinned outside code
// ==============================================================================
assertEquals(substr_count($dcDeployText, 'uses: actions/checkout@'), substr_count($dcDeployText, "persist-credentials: false\n"), 'M4: every checkout in deploy.yml leaves no GitHub token behind');
assertEquals(0, preg_match('/^\s+(?:-\s+)?uses:\s+[^@\s]+@(?![0-9a-f]{40}\b)/m', $dcDeployText), 'M4: every action in deploy.yml is pinned to a full commit');
// ==============================================================================
// ✅ Decision 0084: no file is shrunk or otherwise rewritten before upload
// ==============================================================================
// The files on the server must be exactly the tested ones, and no outside
// tool may run in the job that later holds the SSH key. The ONLY in-place
// edit allowed is the build information in infoAppVer.php. This fails if a
// minifying (or any other file-rewriting) step comes back.
foreach (['npm ', 'npx ', 'node:', 'docker run', 'terser', 'cleancss', 'clean-css', 'html-minifier', 'uglify', 'esbuild', 'MINIFY', 'Minify'] as $dcTool) {
    assertFalse(str_contains($dcDeployText, $dcTool), 'Decision 0084: deploy.yml has no "' . trim($dcTool) . '" (no file is minified or rewritten before upload)');
}
$dcInPlace = [];
preg_match_all('/^.*\b(?:sed|perl|awk|gawk|ruby|python3?)\b[^\n]*\s-(?:i|pi|pie)\b.*$/m', $dcDeployText, $dcInPlace);
$dcEdits = $dcInPlace[0];
assertEquals(4, count($dcEdits), 'Decision 0084: exactly the four build-information lines edit a file in place');
foreach ($dcEdits as $dcEdit) {
    assertTrue(str_contains($dcEdit, '"${VERFILE}"') && str_contains($dcEdit, '// @build-info: '), 'Decision 0084: an in-place edit only fills in a build-information line: ' . trim($dcEdit));
}
assertEquals(1, substr_count($dcDeployText, 'VERFILE="web/CueRCode.net/public_html/infoAppVer.php"'), 'Decision 0084: the one file edited in place is infoAppVer.php');
assertFalse(str_contains($dcDeployText, '> "${file}"') || str_contains($dcDeployText, '-o "${file}"') || str_contains($dcDeployText, '--output "${file}"'), 'Decision 0084: no step writes a file back over itself');

// ==============================================================================
// ✅ Round 22 M2: the script's own .htaccess rule, run with awk
// ==============================================================================
$dcAwk = '';
if (preg_match("/^HTACCESS_CHECK='\n(.*?)'\$/ms", $dcScript, $dcMatch) === 1) {
    $dcAwk = $dcMatch[1];
}
assertTrue($dcAwk !== '', 'M2: the .htaccess rule is found in the script');

/**
 * 🚪 Run the script's .htaccess rule on one file's text; returns what it
 *    reports ('' = only plain refusals, so the upload would go ahead).
 *
 * @param string $awkProgram The rule from sftp-deploy.sh
 * @param string $text       The .htaccess text
 * @return string
 */
function deployCopiesHtaccessReport(string $awkProgram, string $text): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'cuer-htaccess-');
    file_put_contents($file, $text);
    $pipes   = [];
    $process = proc_open(['awk', $awkProgram, $file], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out     = '';
    if (is_resource($process)) {
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
    unlink($file);
    return trim($out);
}

$dcOpeners = [
    'Require all granted'               => "Require all granted\n",
    'Require method (round 22)'         => "Require method GET POST\n",
    'lower case, extra spaces'          => "  require    all   granted  \n",
    'a line split with a backslash'     => "Require all \\\ngranted\n",
    'a <RequireAny> block'              => "<RequireAny>\n  Require all denied\n  Require ip 192.0.2.1\n</RequireAny>\n",
    'Require not'                       => "Require not ip 192.0.2.1\n",
    'Satisfy any'                       => "Satisfy Any\n",
    'AuthType'                          => "AuthType Basic\n",
    'AuthMerging'                       => "AuthMerging Or\n",
    'a <Limit> block'                   => "<Limit GET>\nRequire all denied\n</Limit>\n",
    'a <LimitExcept> block'             => "<LimitExcept POST>\nRequire all denied\n</LimitExcept>\n",
    'Order deny,allow'                  => "Order deny,allow\n",
    'Allow from'                        => "Allow from all\n",
    'Windows line endings'              => "Require all granted\r\n",
    'a split line at the end'           => "Require all \\",
];
foreach ($dcOpeners as $dcLabel => $dcText) {
    assertTrue(deployCopiesHtaccessReport($dcAwk, $dcText) !== '', 'M2: the upload is stopped by ' . $dcLabel);
}
$dcShut = [
    'no access lines at all'            => "RewriteEngine On\nHeader set X-Test 1\nLimitRequestBody 1000\n",
    'Require all denied'                => "Require all denied\n",
    'odd spacing and case'              => "\t REQUIRE   all   DENIED \n",
    'the old 2.2 refusal pair'          => "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
    'a comment mentioning granted'      => "# Require all granted would reopen it\nRequire all denied\n",
];
foreach ($dcShut as $dcLabel => $dcText) {
    assertEquals('', deployCopiesHtaccessReport($dcAwk, $dcText), 'M2: allowed: ' . $dcLabel);
}
assertEquals('', deployCopiesHtaccessReport($dcAwk, (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'web/CueRCode.net/public_html/install/.htaccess')), 'M2: the installer folder\'s own .htaccess passes');

// ==============================================================================
// ✅ Round 22 M1, M3, L1, L2, L7, L8: the guards are in the script
//    (each is proved for real against an SFTP server by test-sftp-deploy.sh)
// ==============================================================================
foreach ([
    'find . ! -type f ! -type d -print'          => 'M1: symlinks and special files in the staged files stop the upload',
    'copy folder on the server is a symlink'     => 'M3: a copy folder that is a symlink stops the upload',
    'does not say \'${COPY}\''                   => 'M3: a copy folder marked for another copy stops the upload',
    'echo "find -l \"${TARGET}\""'               => 'M3: the copy folder is searched for symlinks before writing',
    'echo "set xfer:use-temp-file yes"'          => 'L1: changed files are written under a temporary name, then renamed',
    'utime($when, $when, $file)'                 => 'L1: unchanged files carry their last commit\'s time, so they are not sent again',
    'git_here ls-files -z -- web'                => 'L7: only files git knows about are staged',
    'missing from this checkout'                 => 'L7: a partial checkout stops the upload',
    'mktemp -d /tmp/cuercode-deploy.XXXXXXXX'    => 'L7: the working folder never has spaces in its path',
    'keep-on-server'                             => 'L8: the owner can keep server-only files in public_html',
    'google[0-9a-f]+\\.html'                     => 'L8: search engines\' site check files are kept',
    'public_html/install/.installed.lock'        => 'the older installer lock place also counts as installed',
] as $dcNeedle => $dcWhat) {
    assertContains($dcNeedle, $dcScript, $dcWhat);
}
foreach (['== F2. Only a complete checkout', '== F3. Any .htaccess access line', '== I. A copy folder that is not its own'] as $dcSection) {
    assertContains($dcSection, $dcHarness, 'Round 22 Docker proof covers: ' . $dcSection);
}
