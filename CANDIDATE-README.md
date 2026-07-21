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

Per the Task 0 allowance to document-and-continue, and the ground rule to keep diffs reviewable and not refactor beyond task scope, I documented this rather than altering shared test infrastructure. Tests relevant to my tasks pass in isolation — e.g. `ComponentFreeRulesTest` (Task 1): `OK (19 tests, 19 assertions)`.

### Other setup notes
- `install-wp-tests.sh ... latest` resolved to `WordPress 7.1-beta2-src`, a pre-release development build. For a representative baseline I would pin a stable tag; it does not affect the failures above.
- Used a dedicated `wp_test` MariaDB user rather than `root` (root uses password-less native auth on this box, and tests should not run as superuser).
- The provided `install-wp-tests.sh` `download()` helper leaves a stray file named `-` in the working directory during version detection — removed.
- `tests/bootstrap.php` loads the full WP library even for pure-math tests (e.g. ComponentFreeRules needs no WP), coupling every test to a live WP+DB harness. Noted, not changed.

## Task 1 — FreeEvery
_(to be completed)_

## Task 2 — HPOS-compatible order meta
_(to be completed)_

## Task 3 — Transient-failure resilience on order submit
_(to be completed)_

## Task 4 — Production-readiness review
_(to be completed)_
