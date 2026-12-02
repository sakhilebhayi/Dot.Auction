# Enterprise readiness audit: final report (Dot.Auction)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0, `eb40732`) | **5.7 / 10**, Critical gate failed (C-01), 6 High |
| Independent re-score (EA-8, `70e5744`) | **7.6 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | Their findings that code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. All six baseline Highs were closed in code (EA-1 to EA-5). The reviewers raised one new High (N-O1, no scheduled
in-app backup), which depends on the owner's host and cron order.

**Why the target is not reached.** Four things hold the score down. None is fixable in code alone:

1. **Backups (N-O1, High).** Production is SQLite and holds bid and money evidence. The only in-app restore point is the snapshot taken at
   deploy time. The off-host copy is InfoDot's `backups.yml`; whether it covers `auction` on a schedule was not verifiable from the code.
2. **Housekeeping is paused by the essential-only cron order (N-S2).** The notice retention the privacy policy promises (180 days read, 365
   unread), failed-job pruning and password-reset clean-up do not run. The four settlement jobs do run.
3. **Email catalogue (N-E2).** Only outbid, won, sold and ending-soon are emailed. Payment opened, overdue, paid, cancelled and refunded are
   in-app only unless the owner sets `NOTIFY_EVENTS`. A winner who does not sign in can go overdue without an email.
4. **Database-backed session and cache on SQLite (N-P1)** make every live-bidding poll a write. Not measured on the host.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #44 | Baseline 5.7, findings register, plan |
| EA-1 settlement cron | #45 | C-01 and H-02: the settlement, repair and overdue jobs run under essential-only |
| EA-2 SQLite and operations | #46 | H-01: WAL, busy timeout, immediate transactions; `auction:db-check` |
| EA-3 privacy | #47 | H-03, H-04, M-03, M-04: erasure removes the InfoDot link, SSO people can delete, accurate policy, data export |
| EA-4 integrity | #48 | M-01, M-02: shill guard, bid provenance, refunds and chargebacks, operator resolution, audit trail |
| EA-5 communication | #49 | H-06: settlement notices by email through Dot.Notify, private bid feed, notice retention |
| CI faster deploys | #50 | The deploy reuses a green CI run for the exact commit |
| EA-6 UX and accessibility gate | #51 | Browser sweep in CI: every buyer, seller and operator page at 390/768/1440, light and dark, axe, overflow, console, keyboard walk (264 checks) |
| EA-7 quality gates | #52 | PHPStan 74 to 0 with no baseline, Pint, composer and npm audit, front-end build in CI, paratest, deploy gate cannot be cancelled, safe `.env.example` |
| EA-8 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `70e5744`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.5** | Security and operations | Webhook HMAC, row-locked recorder, consistent authorisation, enforced nonce CSP; one replay defect reproduced (N-S1); `unsafe-eval` in the CSP |
| Functional correctness | 15% | **8.0** | Functional | 16 simultaneous bids on file-backed SQLite: 2 accepted, 14 clean refusals, no lock error, one winning bid |
| UX/UI quality | 15% | **8.0** | UX and code | Screenshots read at 1440 and 390, light and dark; 768 was never viewed by eye |
| Accessibility | 10% | **8.0** | UX and code | axe zero serious or critical; contrast computed from tokens; no screen-reader pass |
| Email and notifications | 10% | **6.5** | Functional | All mail through Dot.Notify; narrow default catalogue; no-bid close tells the seller nothing |
| Performance and scalability | 10% | **7.5** | Functional | Query counts flat from 3 to 25 lots; session and cache writes per poll on SQLite |
| Code quality and architecture | 10% | **8.0** | UX and code | PHPStan, Pint, composer audit clean; 1,430 tests; large `BidPlacer`, `BidPanel`, `LotOutcome` |
| Infrastructure and operations | 10% | **6.8** | Security and operations | Mature, pinned, backed-up deploy; no scheduled in-app backup; actions pinned by tag |
| **Weighted total** | 100% | **7.6** | | 5.7 at baseline |

## 4. New findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| N-S1 | Medium | A late or replayed `charge.success` after a refund turned the sale back to paid (reproduced) | **Fixed** in EA-8: refunded and resolved payments are terminal. Test added |
| N-F1 | Medium | A running lot with under an hour left could not have a typo fixed | **Fixed**: the minimum run is measured from the real opening time. Test added |
| N-F3 | Low | A failing notice after commit surfaced as an error to the bidder, to Paystack's retry, or aborted the overdue loop | **Fixed**: `SafeNotify` reports and logs it, never throws. Test added |
| N-E1 | Medium | If the seller's "sold" notice threw, a retry never resent it | **Mitigated**: the notice failure is now logged with the auction id and no longer aborts the listener. A resend is not built |
| N-C2 | Medium | README and wiki said Laravel 12 and PHP 8.4 | **Fixed** (Laravel 13, PHP 8.5) |
| N-U3 | Low | Result bar read "22 lots : 2 closing..." | **Fixed** |
| N-O1 | High | No scheduled in-app database backup | **Owner**: confirm InfoDot `backups.yml` runs for `auction` (`mode=inventory`), then decide the schedule and an off-host copy |
| N-S2 | Medium | Notice retention, failed-job pruning and reset clean-up are paused | **Owner**: the essential-only cron scope |
| N-E2 | Medium | Settlement-stage emails are off by default | **Owner**: set `NOTIFY_EVENTS` to the events to email |
| N-P1 | Medium | Session and cache on the database make polls writes | **Owner/host**: consider a file or Redis store for session and cache; measure first |
| N-F2 | Medium | A reserve decision has no deadline; rejecting tells bidders nothing | **Owner**: decision rule (this is the earlier R-42 F-09) |
| N-O2 | Medium | A failed deploy after maintenance mode leaves the site down; adopt mode without migrate has no consistent snapshot | Open; documented behaviour |
| N-C1 | Medium | Local spec `b8` is stale against the new shell, so the phone bid journey and drawer focus return have no passing browser test | **Open**: rewrite `b8` against the current shell |
| N-U1 | Medium | Mobile sold-winner panel states the win three times; the route to pay is a small link above a Pay button below the fold | **Open**: a design change, to go through the design skills |
| N-S3, N-S4, N-S5 | Low | Entitlement fails open when InfoDot is down; `unsafe-eval` in the CSP; webhook throttle keys on `ip()` with no trusted proxies | Open, documented |
| N-O3 to N-O6 | Low | Actions pinned by tag; unrotated log; `/up` never touches the database; CI never exercises SQLite concurrency | Open |
| N-E3, N-E4 | Low | One outbid email per bid; a no-bid close sends the seller nothing | Open |
| N-P2, N-P3, N-C3, N-C4 | Low | Unindexed title search; photos written inside the lock; duplicate check ordering; large presentation classes | Open |
| N-U2, N-U4, N-A1, N-A2 | Low | Sparse team-create form; decorative home glyph; no test for drawer focus return; live-region chattiness needs a screen-reader check | Open |

## 5. Regression check

The one risk named in the earlier Dot.Design lesson (a fix that holds a SQLite write lock) was checked: none of the EA-8 changes opens a
transaction or adds a write on the hot path. The notice change moves code that already ran after commit inside a try/catch. The recorder
change adds an early return before any write. The full suite (1,433 tests), PHPStan, Pint and the browser sweep pass.

## 6. What the owner needs to do

1. Confirm InfoDot `backups.yml mode=inventory` lists `auction`, then decide a schedule and an off-host copy (N-O1).
2. Decide which paused housekeeping jobs may run (N-S2), and which settlement events to email (N-E2).
3. Decide the reserve-decision deadline rule (N-F2).
4. Run a screen-reader pass (VoiceOver or NVDA) on the lot page, and confirm real Paystack refund ordering with a test-mode refund.
5. Confirm the production `.env`: session and cache driver, `TRUSTED_HOSTS`, `DOT_CRON_ESSENTIAL_ONLY`, a queue worker.
