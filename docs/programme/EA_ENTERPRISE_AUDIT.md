# Dot.Auction: enterprise readiness audit (EA-0 baseline)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner brief 2026-11-26), run on Dot.Auction on 2026-12-01.
**Status:** Phase 1 baseline. It is read-only: nothing in the application was changed, and nothing was merged or deployed.
**Target:** 9.5–10, earned only with evidence. The baseline is far from that, and one Critical finding blocks any high score.

## 0. What was audited, and why

| Item | Value |
|---|---|
| Repository | `sakhilebhayi/Dot.Auction` (public) |
| Default branch | `main`, checked with `gh repo view`. Production deploys `main` only (`deploy.yml`). |
| Commit audited | `eb40732` (merge of #43, re-sync of dot-sso-client 0.1.1) |
| Live release | `eb40732`, deploy run 46029588506 on 2026-11-27, which reported "Deployed: eb40732" |
| R-42 rebuild (PR #34) | **Merged on 2026-11-08**, not open as last recorded. Everything R-42 built is in `main` and live, so there is no separate #34 branch to audit. |
| Live host | `auction.infodot.co.za`: `/up` returns 200, and `/login` returns 302 to `/sso/login` (checked 2026-12-01 from outside the runner) |
| Production database | **SQLite**. The deploy log line reads "Database: sqlite. The database file is inside the rollback copy." `docs/R42_REPORT.md:21` and `docs/R42_E2E_BUYER.md:26` say PostgreSQL. They are wrong about production, and several R-42 concurrency proofs were run on PostgreSQL only. |
| Stack | Laravel 13 (`composer.json`), Livewire 3, Jetstream, PHP 8.5. InfoDot is the OIDC provider (`packages/dot-sso-client`, `DOTSSO_ENABLED`). |
| Deploy | Manual `workflow_dispatch`, `main` only, with a CI gate first. |

Evidence types used: code reading (three independent read-only review passes plus my own), the local toolchain (PHPUnit, Pint, PHPStan,
`composer audit`, `npm audit`, `npm run build`), a **measured concurrency test on SQLite** using the repository's own
`tests/Support/parallel-bid.php` harness, the deploy run log, and live HTTP probes. No production data was read and no production
write was made.

## 1. Executive summary

Dot.Auction's bidding and payment code is careful.
- Bids are decided under a lock and re-read inside the transaction.
- A partial unique index allows only one winning bid.
- Anti-snipe extensions are written in the same update as the bid.
- The Paystack webhook is HMAC-SHA512 verified on the raw body with `hash_equals`.
- Payments are amount- and currency-checked against the settlement row, and are idempotent on the reference and on the transaction id.
- Settlement pages and photos are strictly limited to the two parties.

Two production facts undo much of that:

1. **Timed auctions do not close in production (Critical).** The owner's essential-only cron order of 2026-11-27 (#42, deployed)
   keeps only `auction:notify-ending-soon`. `auction:settle-ended`, `auction:repair-unsettled` and
   `auction:mark-overdue-payments` are skipped, and nothing else settles a lot. A lot that reaches its end time stays "Closed, being
   settled" indefinitely:
   - no winner is declared;
   - neither the "you won" notice nor the "sold" notice is sent;
   - no reserve decision reaches the seller;
   - no payment can start.

   Only Buy Now settles, because it settles inline. The pause was meant to keep "work that sends email and notifications". Settlement is
   that work, so it was classified wrongly.
2. **Production is SQLite with default transaction settings (High).** The bid lock (`lockForUpdate`) does nothing on SQLite, and
   transactions are `DEFERRED` with no busy timeout. Measured: **12 valid bids placed at the same moment → 1 accepted, 11 failed with
   "database is locked"**, which the bidder sees as an error. With `IMMEDIATE` transactions and a 5 s busy timeout, the same test
   serialised cleanly: 6 accepted, 6 correctly refused as below the new minimum, and exactly one winning bid. Integrity held in both runs.
   Availability under contention did not, and contention is highest in an auction's closing seconds.

The other High findings:
- account erasure leaves the InfoDot link, so a "deleted" account can be signed back into;
- people created through SSO cannot delete their own account;
- there is no consistent database backup before migrations (the rollback tar copies a live SQLite file);
- settlement-stage notices (payment opened, overdue, paid, cancelled) are in-app only, never emailed.

**Baseline: 5.7 / 10 weighted.** The Critical gate fails (C-01). The plan below is eight phases, one PR each, EA-1 to EA-8.

## 2. Severity scale (from the brief)

- **Critical:** immediate security, data-integrity or production-failure risk.
- **High:** a serious vulnerability, broken functionality or significant operational risk.
- **Medium:** a material usability, maintainability or reliability issue.
- **Low:** a minor defect or improvement.

Evidence labels used below: **V** verified (measured or reproduced), **C** confirmed by reading the code, **I** inferred (needs a
host-side check that only the owner, or a deploy step, can do).

## 3. Findings

### Critical

| ID | Finding | Evidence | Where |
|---|---|---|---|
| C-01 | **Ended auctions never settle while the cron pause holds.** No winner, no won or sold notice, no reserve review, no payment. Only Buy Now works. `EssentialCronTest` asserts the skip, so the tests lock the defect in. | C. Host value of `DOT_CRON_ESSENTIAL_ONLY` is I: the default is `true` and #42 is deployed. Confirm with `php artisan dot:cron-status` on the host. | `config/dot_cron.php:19-21`, `routes/console.php:23-46`, `app/Support/EssentialCron.php:28-35`; the only `settle(` callers are the two commands and `BuyNowPurchaser.php:88` |

### High

| ID | Finding | Evidence | Where |
|---|---|---|---|
| H-01 | **SQLite contention fails bids.** `DEFERRED`, no `busy_timeout`, no WAL. 11 of 12 simultaneous bids failed with "database is locked". Row locks do nothing on SQLite, and the bids delete-guard trigger is PostgreSQL-only. | V (measured, §6) | `config/database.php:41-46`; `make_bids_append_only` migration |
| H-02 | **The safety sweep and the payment clock are paused** (part of C-01). Lost settlement hand-offs are never repaired. Overdue is never marked, so a seller can never cancel a sale the buyer did not pay for. | C | `routes/console.php:31,43`; `SettlementLifecycle.php:150` |
| H-03 | **Account erasure keeps `infodot_user_uuid` and the SSO claims.** The next InfoDot sign-in lands back in the "Former member" row, with its bids and wins attached. The data is pseudonymised, not erased, which contradicts the privacy policy. | C | `app/Services/Auctions/AccountEraser.php:135-146`; `ProvisionUserFromInfoDot.php:44` |
| H-04 | **SSO-provisioned people cannot delete their account.** They get a random password they never learn, deletion asks for the current password, and password reset is intercepted under SSO. | C | `ProvisionUserFromInfoDot.php:84`; `profile/delete-user-form.blade.php`; `InterceptLocalAuth.php` |
| H-05 | **No consistent database backup before `migrate --force`.** The rollback tar copies the live SQLite file, which can be torn if a write lands mid-copy. Nightly backups are paused ecosystem-wide, and no backup is kept off the host. | C, partly I: whether InfoDot `backups.yml` covers `auction` must be confirmed with `mode=inventory` | `deploy.yml:264-273,470-472` |
| H-06 | **Settlement-stage notices never leave the app.** Payment opened, overdue, paid and cancelled use the database channel only, so a winner who does not sign in misses the payment deadline. | C | `app/Notifications/Concerns/DescribesSettlement.php:12-14` |

### Medium

| ID | Finding | Where |
|---|---|---|
| M-01 | **Shill bidding.** The only guard is bidder ≠ seller. Members of the seller's team or company can bid, and bids record no IP or user agent, so a pattern cannot be investigated afterwards. | `BidPlacer.php:61`, `BuyNowPurchaser.php:50`, bids migration |
| M-02 | **Refunds and chargebacks are ignored.** Only `charge.success` is handled. A refund or dispute leaves the sale `paid`. Held duplicate or cancelled-sale money has no "resolved" state, and the operator page is read-only. | `PaystackWebhookController.php:41`, `SettlementPaymentRecorder.php:94,98` |
| M-03 | **The privacy policy is inaccurate.** It says the winner is disclosed to the seller (the code does not do this, and the owner must decide which is intended). It does not mention masked bidder names shown to all signed-in users, or that data is shared with Paystack, Dot.Notify and Dot.Analytics. It says deletion when the code anonymises. `/contact` is a 404. The legal entity name needs confirming. | `resources/markdown/policy.md` |
| M-04 | **No data export** for POPIA s23 access requests: there is no tooling, only email. | none in `app/`, `routes/` |
| M-05 | **Deploy is not pinned to the tested SHA.** The host runs `git reset --hard origin/main`, so a merge between dispatch and the SSH step ships untested code beside an older frontend build. | `deploy.yml:354-356` |
| M-06 | **The paid Paystack call happens inside the settlement lock.** About 10 s of HTTP runs inside the transaction. On SQLite this blocks every writer, bids included. | `SettlementPayer.php:46,90` |
| M-07 | **Housekeeping is paused**: `queue:prune-failed`, `auth:clear-resets` and metrics. Nothing has a retention schedule for notifications, sessions or settlement events. | `routes/console.php:52-66` |
| M-08 | **The docs mislead operators.** `R42_REPORT`/`R42_E2E_BUYER` say production is PostgreSQL. `deploy.yml:7-11` and `docs/deployment.md` still call the pipeline "INERT" and untested. | as listed |
| M-09 | **CI gates PHPUnit only.** No Pint, no PHPStan (54 errors at level 5, several real ones such as possibly-undefined `$path`/`$mime` in `AuctionImageController.php:58-70`), no frontend build, no `composer audit`, no a11y scan. | `.github/workflows/ci.yml` |
| M-10 | **Dependency advisory**: `symfony/routing` CVE-2026-133754 (UrlGenerator host placeholder). `npm audit --omit=dev` is clean. | `composer.lock` |

### Low

| ID | Finding | Where |
|---|---|---|
| L-01 | An "early" payment callback can open a second checkout. If both are paid, the duplicate is held for a manual refund (see M-02). | `SettlementPayer.php:148-158` |
| L-02 | Audit-trail gaps: the reserve decision records no decider; settlement creation writes no `created` event. | `ReserveDecisionPanel.php:68`, `RecordSettlementForPayment.php:62` |
| L-03 | Lock order: the reserve decision locks proposal → auction, while every other path locks auction first. There is no deadlock today; it is a trap for future code. | `ReserveDecisionPanel.php:59,65` |
| L-04 | `BidPlaced` broadcasts on a public channel. It is moot while `BROADCAST_CONNECTION=log`, but would expose masked names to anyone without sign-in once Reverb is on. Outbid also queues a broadcast job that does nothing. | `app/Events/BidPlaced.php` |
| L-05 | The masked bidder name ("Jane D.") is a stable pseudonym across lots. | `User::maskedName()` |
| L-06 | Lot visibility uses a deny-list (only `draft` is hidden), while the browse list uses an allow-list. A future internal status would leak by direct URL. | `AuctionPolicy.php:34-40` |
| L-07 | `POST /auth/ecosystem` has no throttle, and each call makes an outbound redeem call to InfoDot. | `routes/web.php:35` |
| L-08 | The SSO claim-code email is sent synchronously, so a slow SMTP server fails the request. | `AuctionProvisioner.php:63` |
| L-09 | On Buy Now, the displaced high bidder gets "outbid" wording (already flagged in the code as an owner item). | `OutbidNotification.php:103-105` |
| L-10 | `WatchToggle::$auctionId` and `NotificationBell::$userId` are not `#[Locked]`. They are re-authorised on use, so there is no exploit today. | Livewire components |
| L-11 | CI `cancel-in-progress` can cancel a deploy's CI gate when someone pushes to `main` during a deploy. It fails safely. | `ci.yml:15` |
| L-12 | `.env.example` ships `APP_DEBUG=true`, `BROADCAST_CONNECTION=reverb`. The deploy overrides debug; hand installs would not. | `.env.example` |

### Verified sound (evidence the other way)

- **Bidding:**
  - auction row lock, with status, window and price re-read under it (`BidPlacer.php:50-84`);
  - duplicate-amount check and a hashed idempotency token;
  - partial unique index allowing one winning bid per auction, on both engines;
  - anti-snipe written in the same update, with configured window, extension and maximum (`BidPlacer.php:108-111,145-163`);
  - amount parsing that refuses INF, NaN, more than 2 decimals and anything over the ceiling;
  - a bid is accepted only while `now ≤ ends_at`, and settlement requires `ends_at` to have passed, under the same lock.

  On SQLite the single-winner rule still held in the measured test.
- **Payments:**
  - HMAC-SHA512 on the raw body, compared with `hash_equals`, checked before parsing, with the same 401 for every failure;
  - the secret is null unless payments are allowed, and a live key needs `PAYSTACK_ALLOW_LIVE`;
  - amount, currency and metadata are checked against both the settlement and the attempt;
  - unique `reference` and `(provider, provider_transaction_id)`;
  - the callback ignores the query string and verifies server-side;
  - the callback URL is built from `APP_URL`;
  - a second success is held as a duplicate, never applied twice.
- **Settlement:** idempotent under the lock. The repair sweep skips rejected reserves. The settlement is unique per auction.
- **Isolation:**
  - drafts are a 404 to anyone but their seller;
  - photos sit on a private disk, with scoped bindings and a policy check;
  - settlement pages are limited to the two parties: only the winner pays, only the seller cancels, everyone else gets a 404;
  - the reserve price never reaches the view or the Livewire snapshot;
  - notifications are scoped to their owner, and redirects go through `Destination::safe`;
  - the E2E fake clients are bound only when the environment is local or testing and the flag is on.

  `RouteSweepTest` covers these.
- **Authentication:**
  - the SSO token is read from the POST body only and used once, with an exact-origin login-CSRF check;
  - password login is refused under SSO, and break-glass is env-only;
  - rate limits: login 5/min, 2FA 5/min, writes, uploads, Livewire, webhook;
  - the session cookie is http-only, `lax`, and secure on https.
- **Headers (live):** CSP is enforced with a nonce, HSTS `max-age=15552000`, `X-Frame-Options: SAMEORIGIN`.
- **Logs:** no email, name or body is logged. CSP reports keep only the directive and host. Analytics sends per-company aggregates only.
- **Mass assignment:** `Bid`, `AuctionSettlement` and `SettlementPayment` have empty fillables. `Auction` excludes status, price and seller.
- **Deploy:**
  - CI gate first;
  - rollback tar, keeping three;
  - maintenance mode with an error trap;
  - `APP_DEBUG` and `APP_ENV` forced;
  - a smoke test checks that `.env`, the SQLite file and logs are not served;
  - no runtime files are tracked in git;
  - the queue worker runs from its own crontab line every 2 minutes, outside the pause.

## 4. Cron and notification reliability

The essential list in `config/dot_cron.php` is **not empty**, but it is **incomplete**.

| Scheduled job | Sends notices? | Currently |
|---|---|---|
| `auction:notify-ending-soon` | ending-soon (in-app plus Notify email) | runs |
| `auction:settle-ended` | won (in-app plus email), sold and reserve-not-met (through queued listeners) | **paused** |
| `auction:repair-unsettled` | sold (on repair) | **paused** |
| `auction:mark-overdue-payments` | payment-opened, overdue (in-app) | **paused** |
| `auction:publish-metrics`, `queue:prune-failed`, `auth:clear-resets` | no | paused (owner's call) |
| `queue:work` (crontab line, not scheduled) | delivers queued Notify emails | runs |

Notification inventory:

| Notice | Trigger | Channels | Reaches the person while the pause holds? |
|---|---|---|---|
| Outbid | `BidPlacer` after commit; Buy Now | database, broadcast, Notify (email) | yes |
| Ending soon | scheduled | database, Notify | yes |
| You won | `AuctionSettler`; reserve accepted | database, Notify | **no**, except Buy Now |
| Sold (seller) | queued listener after `AuctionSettled` | database, Notify | **no**, except Buy Now |
| Reserve not met (seller) | queued listener | database, Notify (behind a flag) | **no** |
| Payment opened / overdue | scheduled | database only | **no** |
| Paid | Paystack recorder | database only | only for Buy Now sales |
| Cancelled | seller cancel (needs overdue) | database only | **no** |
| SSO claim code, team invite, password reset | inline | mail | yes |

Email for platform notices goes through Dot.Notify. Notification classes have no `mail` channel. The Notify job is queued,
dispatched after commit, retried 3 times with backoff, has an idempotency key, and never throws into the request. **Delivery itself
was not verified in this baseline.** A queued Notify job is not proof of delivery; EA-5 must prove it end to end.

## 5. Weighted scorecard (baseline)

| Area | Weight | Baseline | Basis |
|---|---:|---:|---|
| Security and data protection | 20% | 6.5 | Strong authorisation, webhook and headers, with no Critical. Two High privacy and erasure defects, an inaccurate policy, no export, one dependency CVE. |
| Functional correctness and regression stability | 15% | 4.0 | Core flows are well tested in CI, but in production every timed auction stops at its end time (C-01). |
| UX/UI quality and usability | 15% | 7.0 | R-42 jury score 7.1 (`docs/R42_DESIGN_JURY_2.md`). **Not re-verified in a browser at EA-0** (partially verified). |
| Accessibility | 10% | 6.5 | Prior a11y PRs (#29-#31: labels, focus, reduced motion). No automated scan in CI. **Not re-tested at EA-0.** |
| Email and notification reliability | 10% | 4.0 | Won, sold, reserve and payment notices do not reach people. Settlement notices are in-app only. Delivery is unproven. |
| Performance and scalability | 10% | 4.5 | Measured bid failure under contention on production's engine (H-01). Paystack HTTP runs inside the lock. |
| Code quality and architecture | 10% | 7.0 | Clean service layer, Pint passes. PHPStan: 54 errors, not gated. Tests: see §6. |
| Infrastructure and operational reliability | 10% | 5.5 | Careful deploy script, but no consistent DB backup, not SHA-pinned, misleading docs, housekeeping paused. |
| **Weighted total** | 100% | **5.7** | **Critical gate: FAIL (C-01).** No score above this can be claimed until C-01 is closed. |

## 6. Tests and checks run (2026-12-01, local, on `eb40732`)

| Check | Result |
|---|---|
| `php artisan test` (SQLite, local) | **1,396 tests: 1,376 passed, 20 skipped, 0 failed** (10,131 assertions). CI on PR #44 passed both the SQLite job (1,396 tests, 21 skipped) and the PostgreSQL job. |
| `php artisan test --parallel` | cannot run: `brianium/paratest` is not installed (M-09) |
| `vendor/bin/pint --test` | passed |
| `vendor/bin/phpstan analyse` (level 5, `app/`) | **54 errors** |
| `composer audit` | 1 advisory (`symfony/routing`, M-10) |
| `npm audit --omit=dev` | 0 vulnerabilities |
| `npm run build` | ok |
| Live `/up` | 200 |
| Live `/login` | 302 → `/sso/login` |
| Live security headers | CSP enforced with nonce, HSTS, XFO |
| Concurrency, SQLite, production settings (`DEFERRED`, no busy timeout): 12 simultaneous valid bids, distinct amounts | **1 ok, 11 "database is locked"** |
| Same with `DB_TRANSACTION_MODE=IMMEDIATE`, `DB_BUSY_TIMEOUT=5000` | 6 ok, 6 correctly refused (below the new minimum), 0 errors, exactly 1 winning bid |

Not tested at EA-0, to be covered in the phases below: browser and visual QA at 9 widths, keyboard and screen reader, the axe scan,
real email delivery, a restore test, and a load test beyond the 12-bid burst.

## 7. Remediation plan (one PR per phase)

Ordered by the brief's priority list. Each phase is merged on green CI with the owner's go-ahead. Deploys are one at a time, never
overlapping another Dot deploy, and each comes after an InfoDot `backups.yml` run (`mode=run`, then `mode=verify`; confirm the key
with `mode=inventory` first).

| Phase | Scope | Closes |
|---|---|---|
| **EA-1: auctions close again** | Add `auction:settle-ended`, `auction:repair-unsettled` and `auction:mark-overdue-payments` to `dot_cron.essential`, since they are the notification work the order keeps. Add a test asserting that every scheduled command that sends notices is essential. After deploy, settle the backlog of lots that closed during the pause, so winners are notified late rather than never. Needs the owner's OK, because it narrows the 2026-11-27 order. | C-01, H-02 |
| **EA-2: SQLite done properly** | `IMMEDIATE` transactions, `busy_timeout`, WAL, with a preflight check that fails the deploy if they are missing. A SQLite version of the parallel-bid proof in CI. The Paystack HTTP call moves out of the lock. A bids delete-guard trigger on SQLite. A consistent `VACUUM INTO` restore point taken after `artisan down` and before `migrate`. Deploy pinned to the tested SHA. Docs corrected: production is SQLite, and the pipeline is live. | H-01, H-05, M-05, M-06, M-08 |
| **EA-3: privacy and POPIA** | Erasure clears the InfoDot uuid and SSO claims. SSO users can delete their account (confirm by re-authenticating through InfoDot, not with a password). Self-service data export. Privacy policy rewrite (the owner approves the wording). Lot visibility becomes an allow-list. Throttle on `/auth/ecosystem`. `symfony/routing` updated. | H-03, H-04, M-03, M-04, M-10, L-06, L-07 |
| **EA-4: bidding and payment integrity** | Shill guard: no bidding by members of the seller's team or company. Bid provenance recorded (hashed IP and user agent). Decider and `created` events in the audit trail, and a consistent lock order. Paystack refund and dispute handling, plus an operator state for resolving held money. The early-callback double checkout. | M-01, M-02, L-01, L-02, L-03 |
| **EA-5: communications** | Settlement-stage notices also go by email through Notify. The Buy Now displaced-bidder wording. The SSO claim mail queued. Retention schedule. Broadcast made private (or removed while Reverb is off). End-to-end delivery proof with a controlled account, recording delivery or failure, not just the dispatch. | H-06, M-07 (retention part), L-04, L-08, L-09 |
| **EA-6: UX and accessibility verification** | Browser QA at 9 widths of the buyer, seller, settlement and operator journeys. Keyboard and screen-reader pass. An axe scan as a CI gate. Fixes go through the installed design skills inside the control-room direction, with the Impeccable check before calling it done. | UX and a11y rows |
| **EA-7: quality gates** | Fix the 54 PHPStan errors and gate PHPStan, Pint, `composer audit` and the frontend build in CI. Add paratest. Fix the CI concurrency so it cannot cancel a deploy gate. Lock the Livewire props. Safe `.env.example`. | M-09, L-10, L-11, L-12 |
| **EA-8: independent re-score** | Fresh reviewers who have not seen this report re-score from evidence. A regression check that no EA fix introduced a new problem (lesson from Dot.Design, where a fix held a SQLite write lock). `EA_FINAL_REPORT.md` covering the brief's Phase 13 deliverables. | scorecard |

## 8. Owner items (not done by this audit; listed with the exact action)

1. **Approve EA-1 narrowing the cron pause** for settlement, repair and overdue marking. Optionally also re-enable `queue:prune-failed` and `auth:clear-resets`.
2. **Confirm the live value**: on the host, run `php artisan dot:cron-status` in the Dot.Auction folder, or allow a deploy step to print it.
3. **Mail on the host**: confirm `.env` has `MAIL_MAILER=smtp` with the infodot.co.za sender, and that Dot.Notify ingest is configured (`NOTIFY_*`). Set `MAIL_TEST_TO` for the delivery proof in EA-5.
4. **Paystack**: test or live keys, `PAYSTACK_ALLOW_LIVE`, and the webhook URL `https://auction.infodot.co.za/webhooks/paystack` in the Paystack dashboard. Decide the refund policy for held money (EA-4).
5. **Privacy policy**: confirm the legal entity name ("BluePin Inc" today), the Information Officer, and whether the winner's identity should be shared with the seller for delivery. Approve the EA-3 wording before it is deployed.
6. **Backups**: confirm that InfoDot `backups.yml` has an `auction` key (`mode=inventory`) and decide on an off-host copy.
7. **Branch protection on `main`**, Dependabot, and the GitHub secrets used by the deploy. All are repository settings that are the owner's.
8. **Reverb** stays off on the shared host; decide whether real-time bidding is wanted elsewhere.
