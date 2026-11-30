# Round twenty-five: independent Opus check of 0d3e173..8316379 (2026-11-30)

Reviewer worked on an export, throwaway databases and SFTP server. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and automatic upload off; live behaves as before, with and without upgrade 0040. M1 and M2 block putting test sites on the server.

## Findings
- **M1** a test copy with email off still queues email that live sends with live's account (`queueEmail()`); the screens say email is off there.
- **M2** a test copy can loosen limits that act on shared data (for example one report suspends a real code); decision 0073 says the stricter applies (`siteCopySettingResolve()`).
- **L1** Enter on the test settings page presses "Use live value". **L2** an "unknown" copy still uses live's keys, email switch and payment mode (owner question). **L3** a test copy using live's Go2My.Link key ignores live's wait.
- **Info** human check off on a test site without keys; code defaults point at production addresses; setting keys not case-checked; decision 0083 index status; CHANGELOG database versions.

## Run by the reviewer
Unit 13425/13425 (Mac), 13392/13394 (Linux PHP 8.4, two flaky); the earlier GitHub memory failure does not recur (35 MB); lint 476; PHP 8.6 scan 0; polish 0 problems; upload harness 110/110; 17 database scripts on MySQL 8.4.13 and MariaDB 10.6.28. Not checked: real GitHub run, real host, browser, Codex.
