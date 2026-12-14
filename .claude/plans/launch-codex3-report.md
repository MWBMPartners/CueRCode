# Codex review, third round (2026-11-28)

Ranges: 87ecdae..1dba97d (fixes) and 1dba97d..82855d0 (dynamic QR foundations). Account default model, effort high, read-only. No tests run by Codex.

## fixes

- **Medium — [fn_human_check.php:388](web/CueRCode.net/_functions/fn_human_check.php:388)**  
  If one configured provider’s saved keys are unreadable and another provider has readable keys but is down, the plan excludes the unreadable provider. The outage check can then conclude that *every* configured provider is down and let sign-in through without a human check, although it could not establish the unreadable provider’s health. Treat unreadable configured providers as a reason to refuse the outage bypass, and test this mixed-provider case.

- **Low — [sw.js:174](web/CueRCode.net/public_html/sw.js:174)**  
  Installation uses `cache.addAll()` without checking `Cache-Control`. If a precached asset is served with `no-store` or `private`, the worker still stores it. The claim in [test_offline_worker_privacy.php:16](tests/test_offline_worker_privacy.php:16) that every stored copy is checked is therefore untrue: the test counts `cache.put()` calls but misses `addAll()`. Fetch and check precache responses before storing them, and cover that path in the test.

**NOT RUN:** The test suite, real-database tests, and browser checks. This was a read-only review of committed content; the working tree was not used for testing.

## dynamic QR foundations

- **High — A gateway’s 503 can hide a successful create.** [fn_go2mylink.php](web/CueRCode.net/_functions/fn_go2mylink.php:1012) treats every 503 as proof that no work ran. A proxy can return 503 after forwarding a create that Go2My.Link completes, so the result becomes `failed` and can be retried without recovery. Treat 503 as an unknown outcome for changes unless the response reliably proves it came from Go2My.Link’s pre-work rejection. The test expecting every 503 to be definitive has the same gap.

- **High — A retry can discard an unresolved first create.** [fn_go2mylink.php](web/CueRCode.net/_functions/fn_go2mylink.php:1407) retries after a lookup returns 404, but the original timed-out request may still be running. If the retry then returns, for example, a rate limit or code-taken response, that definitive result is returned even though the first request can still create the link. Preserve the unknown state until the first request’s outcome can be reconciled; do not allow a fresh-code retry on the strength of the second response alone.

- **High — Recovery can claim or change an unrelated link.** [fn_go2mylink.php](web/CueRCode.net/_functions/fn_go2mylink.php:1343) assumes a lookup by locally unique short code proves ownership. A code can already exist remotely without appearing in `tblQRRedirects`; after a lost create response or an `already_linked` response, a lookup that includes `short_url` can cause this code to change that unrelated link’s destination or report it as recovered. Require the lookup to confirm the QR’s external UUID before claiming or updating the link; otherwise hold it for review. The recovery test that asserts the found code is necessarily ours is also untrue.

**NOT RUN:** Tests, real-database checks, secret scanning and browser checks. This was a read-only review of committed content; the working tree was not used or changed.

## Lead triage

All five: fix. For the third dynamic QR finding, until Go2My.Link returns the QR id (its issue 276), a found link is held for review and never claimed or changed.
