# CANDIDATE-README

## Task 0 — Baseline setup

**Environment:** WSL2 (Ubuntu 26.04), PHP 8.5.4, Composer 2.9.5, MariaDB 11.8.6, PHPUnit 10.5.64.

### PHP version decision
The locked toolchain (PHPUnit `^10.5`, Brain Monkey `^2.7`, Patchwork) targets the PHP 8.1–8.3 era, so I expected friction on 8.5 and was prepared to drop to 8.3. Instead I verified empirically: `composer install` resolved with no platform conflicts, and the **full suite executed** under 8.5.4 with zero Patchwork/function-redefinition errors. I therefore stayed on 8.5.4 rather than pre-emptively downgrading — the decision is backed by an actual run, not caution.

### Baseline is not fully green — root cause identified
`composer test:unit` → 342 tests, 15 errors, 14 failures. This is a **pre-existing test-harness inconsistency in the provided code** — not caused by PHP 8.5 or by my changes, and unrelated to the task areas:

- Five test files (`MenuItemActiveWindowTest`, `CategoryVisibilityTest`, `CategoryVisibilityRenderableSlugSetTest`, `SaveProductActiveDateMetaTest`, `SaveProductImageVerificationTest`) define their own WP function stubs guarded by `if (! function_exists(...))` — i.e. they are written for a **minimal** bootstrap with WordPress not loaded.
- But `tests/bootstrap.php` loads the **full** WordPress test library. The real `get_post_meta()` / `get_option()` / `get_transient()` then run and reach into those tests' hand-rolled `$wpdb` stub, which implements only `prepare()` / `get_var()` — so `$wpdb->get_results()` / `get_row()` are undefined (the 15 errors). The 14 failures share the same cause: the stub DB returns nothing, so the code under test returns `false` / `null` / `0`.
- Version-independent: the `$wpdb->get_results` call in `update_meta_cache` is long-standing, so pinning a different WordPress version does not change it.

Per the Task 0 allowance to document-and-continue, and the ground rule to keep diffs reviewable and not refactor beyond task scope, I documented this rather than altering shared test infrastructure. Tests relevant to my tasks pass in isolation.

### Other setup notes
- `install-wp-tests.sh ... latest` resolved to `WordPress 7.1-beta2-src`, a pre-release development build. For a representative baseline I would pin a stable tag; it does not affect the failures above.
- Used a dedicated `wp_test` MariaDB user rather than `root` (root uses password-less native auth on this box, and tests should not run as superuser).
- The provided `install-wp-tests.sh` `download()` helper leaves a stray file named `-` in the working directory during version detection — removed.
- The WP test library installs under `/tmp/wordpress-tests-lib`, which WSL clears on restart; if the suite stops booting with "WordPress test library not found", re-run `install-wp-tests.sh` (the `wp_test` DB user survives, only the library needs restoring).
- `tests/bootstrap.php` loads the full WP library even for pure-math tests (e.g. ComponentFreeRules needs no WP), coupling every test to a live WP+DB harness. Noted, not changed.

## Task 1 — FreeEvery

Implemented in `inc/Helpers/ComponentFreeRules.php` as a single OR-branch in `isInstanceFree()`: `$position % (int) $rule['FreeEvery'] === 0`. It frees every Nth selected instance counting by absolute selection position (positions N, 2N, 3N), and is a no-op when N is 0 or absent (guarded by `! empty()`).

**Precedence / interaction.** All rules are OR-combined, so an instance qualifying under any rule is free and — because "free" is a boolean — an instance covered by multiple rules is counted free exactly once (never double-discounted). FreeEvery is evaluated on absolute position, independent of the others. I implemented the spec's worked example literally (count ALL selected positions); I noted in the docblock that a "count only paid instances" reading would combine differently with FreeUpTo, and I would confirm the intended semantics with Product before assuming it.

**Keeping PHP and `src/product-detail/view.js` in sync.** Two implementations exist because the server computes the authoritative free set for the ECM order payload while the browser computes the customer-facing price; if they disagree, the customer sees one price and is charged another. To keep them aligned I would: (1) mirror the same FreeEvery branch in view.js's `isInstanceFree()` / `calculateCategoryTotal()`; (2) drive both suites from a shared fixture — a JSON table of `{ ordered, rules, expectedFreeKeys }` cases consumed by both `ComponentFreeRulesTest` (PHP) and a Jest test — so any divergence fails a test; (3) at minimum, mirror the four scenarios (basic every-Nth, multi-quantity, FreeUpTo interaction, 0/absent no-op) in `tests/js`. The JS tests should assert parity: identical inputs produce the identical free set and the identical displayed total.

Tests: `tests/unit/Helpers/ComponentFreeRulesTest.php` — `OK (28 tests, 28 assertions)`.

## Task 2 — HPOS-compatible order meta

Introduced `CBSNorthStar\\Order\\CbsOrderMeta` as the single owner of the four CBS order meta keys (`cbs_orderid`, `cbs_siteid`, `cbs_checknumber`, `cbs_orderFinalized`). Reads and writes go through the `WC_Order` CRUD API (`wc_get_order()` + `update_meta_data()`/`get_meta()` + `save()`) instead of `update_post_meta()`/`get_post_meta()`, so the values land in the right place whether orders live in `wp_posts` or in HPOS custom order tables. The key names are class constants (single source of truth), and the escaping (`esc_attr(htmlspecialchars())`) is preserved inside the class so behaviour is unchanged.

Refactored the three write sites in `OrderProcess.php` (`submitOrder()`, `sendPaymentOnly()`, `finalizeOrder()`) and the order-completion fallback in `woocommerce_hooks.php` to call the class. Declared `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility()` on `before_woocommerce_init` in the plugin entry file. Tests: `tests/unit/Order/CbsOrderMetaTest.php` — `OK (5 tests)` (Brain Monkey fakes `wc_get_order`/`esc_attr`; a Mockery `WC_Order` double asserts the CRUD calls).

**Disagreement noted (per ground rules).** Escaping on write rather than on output is unusual — escaping belongs at render time. I preserved it only to keep behaviour identical; I'd revisit it separately.

**What else needs auditing before enabling HPOS in production.** The four keys above are only part of the picture. From what I saw while working: (1) `OrderProcess::getDeliveryDate()` still reads order meta with `get_post_meta()` (`_orddd_*`, `_olo_time_slot_*`) — those are third-party delivery-date plugin keys, so migrating them means confirming how that plugin stores/reads them under HPOS (it must be HPOS-aware too, or those reads break). (2) Any direct `$wpdb` SQL against `wp_posts`/`wp_postmeta` filtered by orders would silently miss HPOS orders and must be found and rewritten via the CRUD/`wc_get_orders()` APIs. (3) The webhook listeners (`webhooks/listener_order.php`) should be checked for old-style order reads. (4) A full-store audit should grep the whole plugin for `get_post_meta`/`update_post_meta`/`wp_posts` keyed by order id — this task only covered the CBS keys and the sites named in the brief. Enabling HPOS should be gated on that broader audit plus integration testing against a real store, not just these unit tests.

## Task 3 — Transient-failure resilience on order submit

Added a bounded inline retry that `submitOrder()` opts into, implemented at the `wp_remote_request()` seam in `RemoteRequestAbstract` (`requestWithRetry()` + `isRetryableTransportFailure()`), wired in via `WoapiRequest::processRequest()`. The submit opts in through `postData(..., $retryTransient = true)` -> `post(..., true)`, which sets `maxAttempts = SUBMIT_MAX_ATTEMPTS`. Every other request keeps `maxAttempts = 1`, so their behaviour is unchanged.

**Why the seam is `wp_remote_request`, not `submitOrder`.** By the time a failure reaches `submitOrder()`, the information needed to classify it is gone: `getResponse()` does `json_decode(wp_remote_retrieve_body($result))`, which turns a `WP_Error` into `null` and discards the HTTP status. Classifying transient-vs-permanent — and, critically, timeout-vs-connection-failure — requires the raw `wp_remote_request()` result, which only exists at that seam.

**1. What is retried (classification).** The guiding rule is: retry only failures that *prove the request never reached the POS*, so a retry can never create a duplicate check.
- Retryable: WP transport errors that are NOT timeouts (connection refused, DNS failure, cURL connect errors) — the connection was never established; and HTTP `503` (Service Unavailable: the POS explicitly did not process the request).
- Not retried: timeouts (the request may have reached the POS and only the response was lost — ambiguous); `500`/`502`/`504` (ambiguous for a submit); and `4xx`/business errors (`Ok=false`) which are permanent and would fail identically on retry.

**2. Attempts and backoff.** This runs inside the customer-facing checkout request, so the ceiling is deliberately low: 3 attempts total with a short `250ms`/`750ms` backoff (worst case ~1s added). A larger budget risks exhausting the PHP request/gateway timeout and leaving the shopper watching a spinner. I considered deferring the submit to a queue (Action Scheduler) and rejected it *for the submit specifically*: the customer needs to know at checkout whether the order was accepted, and deferral leaves that outcome invisible. Bounded inline retry for proven-non-delivery, plus failing fast on ambiguity, fits the interaction better.

**3. Double-submission safety (idempotency).** The dangerous case is: the request reaches the POS, is processed, but the response is lost — a naive retry then sends a second kitchen ticket. My defence is *by construction*: ambiguous outcomes (timeouts, 5xx that may have been processed) are never retried, so we never re-send something that might have landed. The per-session `TransactionReference` header could in principle let the POS dedupe and make even ambiguous retries safe, but it is unsuitable as-is: it is generated once per browser session and reused across genuinely distinct orders, so the POS cannot use it alone to dedupe without also keying on check content; and the first submit carries the all-zeros `CHECK_ID` (the server assigns the real id in the response), so a retry of a lost-response first submit would likely create a second check.

**4. Assumptions to confirm with the API team.** The conservative classification above is what I would ship *without* knowing the server contract. To retry more aggressively (timeouts, 5xx) safely, I would need to confirm: (a) does the POS treat `POST /checks/{id}/submit` idempotently for a given `TransactionReference`? (b) is submitting the same `checkId` twice a no-op or a duplicate? (c) on the first submit with the zero GUID, does a retry create a second check? (d) is there a "has this submit already been received?" query to check before retrying? Until confirmed, ambiguous outcomes fail rather than risk a duplicate, because double-submission is worse than failure.

Tests: `tests/unit/Helpers/WoapiRequestRetryTest.php` — `OK (6 tests)`, faking `wp_remote_request` to cover the classifier (connection error and 503 retry; timeout, 500, 200 do not) and the loop (retry-then-succeed, no-retry-on-timeout, give-up-at-ceiling, no-retry-when-not-opted-in).

## Task 4 — Production-readiness review

Five most significant issues in the reviewed files, ranked by risk.

### 1. SQL injection in `inc/Set_sessions_for_site.php` (critical)
Several queries interpolate request-controlled input straight into SQL with no `$wpdb->prepare()`. The clearest is `get_paylater()` (line 86): `... where siteid='".$_COOKIE['siteid']."'`, using an attacker-controlled cookie verbatim. Same pattern in `getSiteName()` (l.25), `get_site_details()` (l.77) and `get_instance_url()` (l.69). Note `set_site_id()` runs `sanitize_text_field()`, which does NOT stop SQL injection — it strips tags/whitespace but leaves quotes intact.
- *Exploitation:* a kiosk/OLO shopper edits their `siteid` cookie to `x' UNION SELECT token, instance FROM cbs_configure_details -- `. That returns the POS API token (the credential the site uses to authenticate to the register), giving full DB read and credential/PII exfiltration; a destructive payload could drop tables.
- *Fix:* use parameterized queries everywhere — `$wpdb->get_results($wpdb->prepare("... WHERE siteid = %s", $siteId))`. The placeholder forces the value to be treated as data, never SQL. `set_location()`/`set_area()` (l.41/44) additionally read `$_GET` with no `isset`/sanitization and should be guarded and sanitized too.

### 2. Order↔POS metadata sourced from cookies in `inc/woocommerce_hooks.php` (high)
The order-completion fallback writes the order's POS identifiers (`cbs_orderid`, `cbs_siteid`, `cbs_checknumber`) from `$_COOKIE['checkid']`/`['siteid']`/`['checknumber']`, not from the authoritative POS response. The client controls which check is bound to their order.
- *Exploitation:* an attacker sets their `checknumber` cookie to a check already paid by someone else, binding that payment to their own order — the kitchen fulfils food they never paid for — or poisons the order/POS linkage to cause reconciliation chaos.
- *Fix:* derive these values only from the authoritative API response (as `submitOrder()` does), never from client cookies. Treat cookies as untrusted and validate server-side against the actual submission.

### 3. `display_errors` enabled in production in `northstaronlineordering.php` (medium-high)
Lines 10-11 set `error_reporting(E_ALL)` and `ini_set('display_errors', 1)` at the top; line 55 lowers `error_reporting(1)` but leaves `display_errors` on. Separately, the `ABSPATH` direct-access guard (l.50-53) sits AFTER several `include`s, so it runs too late to prevent anything.
- *Exploitation:* any PHP notice/warning/fatal renders on the customer-facing (kiosk) screen — server paths, SQL fragments, and any secrets that appear in error messages — handing an attacker a map of the internals; on a physical kiosk, bystanders see it too.
- *Fix:* never enable `display_errors` in production; set `log_errors` on and `display_errors` off, and gate any debug output behind `WP_DEBUG`. Move the `ABSPATH` guard to the very top of the file, before any includes.

### 4. Unsanitized cookie written to logs in `inc/Helpers/WoapiRequest.php` (medium)
In the error path, the ELK payload includes `'siteId' => $_COOKIE['siteid']` (l.48) raw — no `isset`, no sanitization. Two problems: log forging / stored XSS in the admin log viewer if the value is rendered unescaped; and an undefined-index notice when the cookie is absent — inside the error handler itself, so one failure spawns another and can mask the original.
- *Exploitation:* the attacker puts HTML/`<script>` (or newlines) in their `siteid` cookie; on any API error (frequent on flaky networks) it is logged verbatim, injecting script that executes when an admin opens the log viewer.
- *Fix:* sanitize/validate the cookie before logging (`isset` guard + `sanitize_text_field`), and escape on render in the log viewer.

### 5. WordPress bootstrapped from an autoloaded class in `inc/Woapi/Connection.php` (medium)
Lines 8-16 compute `$root = dirname(__FILE__) . "/../../../../../"` and `require_once` `wp-load.php`/`wp-config.php` at file scope, inside a PSR-4-autoloaded class file. The relative path is fragile (breaks on a different install depth or symlink), the file has no `ABSPATH` guard, and an autoloaded class should have no side effects like loading WordPress.
- *Exploitation:* a deploy change (relocation/symlink) silently breaks the path, so every POS connection fails and no order reaches the kitchen; and a direct HTTP hit on `inc/Woapi/Connection.php` boots all of WordPress outside normal routing/security.
- *Fix:* remove the bootstrap from the class entirely (the plugin already runs inside WordPress) and add an `ABSPATH` guard at the top of the file. Never `require` `wp-load` from a library class.
