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
 *       secret. Until each copy has its own files, only main may upload.
 *
 *   NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P0)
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

// 🚧 P0: until each copy has its own files, anything but main stops first.
$dcJobs = deployCopiesJobs($dcDeployText);
$dcDeployJob = $dcJobs['deploy'] ?? '';
$dcRefusePos = strpos($dcDeployJob, 'if [[ "${DEPLOY_REF}" != "refs/heads/main" ]]; then');
$dcCheckout  = strpos($dcDeployJob, 'uses: actions/checkout');
assertTrue($dcRefusePos !== false && $dcCheckout !== false && $dcRefusePos < $dcCheckout, 'P0: the upload job refuses every branch except main before it does anything else');
