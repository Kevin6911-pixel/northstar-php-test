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
_(to be completed)_

## Task 3 — Transient-failure resilience on order submit
_(to be completed)_

## Task 4 — Production-readiness review
_(to be completed)_
