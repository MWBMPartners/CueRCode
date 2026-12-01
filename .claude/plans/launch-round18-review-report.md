# Round eighteen: independent Opus check of c41df6a..1b85870 (2026-11-30)

**Partial:** the Mac's disk filled at 12:22 and Docker stopped, so no database script, concurrency run or upgrade run was done by the reviewer. Findings come from reading the code, the unit suite and pure-PHP probes. The database scripts for this range were left to GitHub (pull request #202). Codex review still owed.

**Verdict:** probably safe for the `alpha` pull request with dynamic codes off, on reading; needs the database scripts to pass.

## Findings (no High or Medium)
- **Low 1** Every go-live-first link, including during an outage, uses one of the member's own daily checks first. Decision 0067 does not say so and it is in no decision record: owner to be asked.
- **Low 2** A database fault can leak one counted place or give one back wrongly (`linkTrustTakeLiveFirstPlace()`, `dynamicQrReserveRow()`, the create failure path).
- **Low 3** The "same harmful page" form treats `group%2Fproj` and `group/proj` as one page; matches Google's matching, but record it as a trade-off and soften SECURITY.md F-059.
- **I1** within one calendar day a member's draw can be about twice the bound. **I2** readiness checks re-query before upgrades. **I3** first lookup after upgrade 0022 fills fingerprints during a request. **I4** index carries "built" status. **I5** a re-check after an out-of-step record errs towards unsafe.

## Run by the reviewer
Unit 12324, 0 failed; lint 443 files; PHP 8.6 scan 0; polish 0 problems; IPv6 and address fuzzing without faults.
