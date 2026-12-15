# VNPay Checkout Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a configured online VNPay method redirect a customer to the provider, persist an immutable payment attempt, and show the provider return as a database status only; only verified IPN may issue tickets.

**Architecture:** Keep demo methods gated to local/testing. Gate real VNPay separately behind an explicit flag, HTTPS app URL, merchant configuration and the enabled payment-method row. Reuse `PaymentAttemptService`, `VnPayGateway`, IPN and `OnlineOrderFinalizer`; preserve their hold, quote and idempotency checks.

**Tech Stack:** Laravel 12, Blade, PHPUnit, SQLite in-memory; later MySQL QA clone and merchant sandbox.

**Spec:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`, stage 6; `docs/td-cinema-v2/15-handoff.md`.

## Global Constraints

- No migration or write on source MySQL; destructive tests only in isolated QA.
- No credential in source, logs or docs; checkout flag defaults false.
- Browser return never proves payment or issues a ticket; IPN verifies signature, amount, currency and transaction id.
- Keep existing demo behavior under its explicit local/testing flag.

## Review Focus

- Forged success return before IPN: remain pending, zero tickets/payments.
- Changed seat/combo/discount after quote: do not charge a stale amount.
- Duplicate checkout POST: reuse one pending reference; changed quote supersedes the old attempt.
- Configuration disabled or HTTP app URL: no real method displayed or accepted.
- Paid IPN after expiry: preserve refund obligation, not a ticket.

---

### Task 1: Separate real and demo availability

**Files:** `config/payments.php`, `.env.example`, `app/Models/PaymentMethod.php`, `tests/Feature/PaymentAttemptTest.php`.

- [x] Add failing test for production with demo off: no demo methods; valid, enabled VNPay config exposes only VNPay as real; missing config or HTTP app URL hides it.
- [x] Implement `PaymentMethod::realVnpayAvailable()` and adjust `availableOnline()`, `isDemo()` and `onlineEnabled()` without changing existing local demo behavior.
- [x] Run focused tests: 1 passed/6 assertions after RED on method availability.

### Task 2: Open a real attempt and redirect

**Files:** `app/Http/Controllers/Customer/PaymentController.php`, `tests/Feature/VnPayCheckoutTest.php`.

- [x] Add failing HTTP tests for valid hold/quote, duplicate POST, changed combo price and already-sold/started showtime. Configuration gate is covered by Task 1.
- [x] In `processPayment()`, recompute current combo prices and full quote before charging; normalize snapshot prices as decimal strings, open a payment attempt, then generate the provider URL with the server-configured HTTPS return URL.
- [x] Keep amount zero out of the gateway path and report that no payment is required; never create a fake paid provider event.
- [x] Run focused tests: checkout tests 6 passed/51 assertions, attempt tests plus checkout 13 passed/74 assertions before full-suite run.

### Task 3: Show return status without finalizing

**Files:** `routes/web.php`, new customer return controller and Blade view, `tests/Feature/VnPayCheckoutTest.php`.

- [x] Add failing tests for forged/unsigned provider return, foreign attempt, pending attempt and verified IPN followed by return. Existing notification tests cover failed and refund-required outcomes; status view branches still need direct browser QA.
- [x] Build authenticated status view; show order link only when attempt is finalized. Do not call finalizer from the browser route.
- [x] Run focused tests: 6 checkout tests passed/51 assertions after RED on missing return route.

### Task 4: Verify and document

**Files:** `docs/td-cinema-v2/{09-test-matrix,13-final-verification,14-progress,15-handoff}.md`.

- [x] Run full SQLite suite (610 passed/5.461 assertions), Blade cache, Vite build, PHP/JS syntax, route list and `git diff --check`.
- [x] Browser SQLite QA pending status: 390×844, no horizontal overflow or ticket link, console 0 errors; synthetic attempt removed and server stopped. Screenshot `output/playwright/vnpay-pending-mobile-2026-12-07.png`.
- [ ] Run MySQL QA/browser and merchant sandbox checks only when the services and credentials are available; do not mark them complete based on mocks.
- [x] Document remaining production gates and source DB status in `docs/td-cinema-v2/13-final-verification.md` and `15-handoff.md`.
