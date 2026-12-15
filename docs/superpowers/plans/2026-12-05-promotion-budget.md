# Promotion Budget Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prevent promotions from spending beyond a configured campaign budget across online and cashier sales.

**Architecture:** Store a nullable VND budget limit and monotonically increasing spent amount. Preview only offers a promotion when the intended discount fits the remainder; final checkout locks the row and atomically updates spent amount and usage count in the same transaction. A settled sale consumes budget permanently, including if its ticket is later refunded; this explicit policy prevents voucher replay and matches the existing usage-count behavior.

**Tech Stack:** Laravel PHP, Blade, vanilla JS, PHPUnit SQLite in memory; MySQL concurrency confirmation remains a separate QA gate.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, section 17.

## Global Constraints

- No source MySQL writes or migrations before consistent backup and independent QA clone.
- Do not modify historic invoices or reset spent amounts on an edit.
- One voucher per order; member tier discount is replaced when a voucher is used.

## Review Focus

- Budget one đồng below intended discount rejects the code and creates no order.
- Remaining budget equal to discount permits exactly one successful redemption.
- A promo limit edit below already spent amount is rejected.
- An unlimited-budget existing promo still works and has its spend tracked after migration.
- A failed checkout does not consume usage or budget.

### Task 1: Persist budget and validate admin edits

**Files:** `database/migrations/2026_12_05_000003_add_promotion_budget.php`, `Promotion`, `PromotionController`, admin form, tests.

- [x] Write failing model/admin/rollback tests.
- [x] Confirm red.
- [x] Add columns, rules and admin presentation.
- [x] Confirm green.

### Task 2: Apply budget in both sale paths

**Files:** `PromotionService`, customer checkout and cashier checkout callers, cashier JS, tests.

- [x] Write failing preview/final/failed-sale tests.
- [x] Confirm red.
- [x] Atomically consume budget and usage in one conditional write inside sale transaction.
- [x] Confirm targeted and full regression, syntax and Blade checks.

### Task 3: Record policy and remaining QA gate

**Files:** `docs/td-cinema-v2/13-final-verification.md`, `14-progress.md`, `15-handoff.md`.

- [x] Record evidence and the no-replenishment-on-refund policy.

## Review addendum

- Independent review found a stale cashier redemption count overwritten by an admin budget form and a zero-discount affected-row ambiguity on MySQL.
- Both were fixed with failing tests before changes. The form now submits its original remaining-use value as an atomic update predicate; zero discount performs no database write. Uploaded images are removed if the conditional edit fails.
- Final SQLite regression: 463 passed, 4,650 assertions. MySQL QA concurrency remains unverified.
- A zero-discount order is now ineligible for the code, avoiding an invoice with a promotion but no redemption. Relevant 89 tests passed after that narrow change.
