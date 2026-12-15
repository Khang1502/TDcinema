# Promotion Conditions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Apply configurable minimum order, discount cap and cinema restriction consistently at promotion preview and final checkout.

**Architecture:** Store nullable cinema and cap, plus zero-default minimum, on the promotion. Keep one server-side eligibility method in `PromotionService`; previews and both checkout paths use the same rules. Existing promotions retain current behavior. Do not mutate historic invoices or source MySQL data.

**Tech Stack:** Laravel, PHP, Blade, vanilla JS, PHPUnit with SQLite in memory.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, promotion section.

## Global Constraints

- No source MySQL migration or write before consistent backup and independent QA clone.
- One promo per order; current tier benefit is replaced by the promo. Stacking and campaign budget remain separate open tasks.
- All final prices and conditions are recalculated on the server during checkout.

## Review Focus

- A promo below its minimum must be rejected before order creation.
- A promo restricted to another cinema must not be offered or consumed.
- A percentage discount must never exceed its configured cap.
- If combo or seat prices change before payment, final validation uses current totals.
- Old promo rows with default settings keep their current value.

### Task 1: Persist and validate conditions

**Files:** migration, `Promotion`, `PromotionController`, admin promo form, `PromotionCheckoutTest`.

- [x] Write failing tests for model cap/minimum and admin validation.
- [x] Run targeted tests and confirm failure.
- [x] Add migration and admin fields with safe defaults; implement model rules.
- [x] Run targeted tests and confirm pass.

### Task 2: Enforce at customer and cashier checkout

**Files:** `PromotionService`, customer payment/promo controllers, cashier ticket controller and JS, `PromotionCheckoutTest`, cashier tests.

- [x] Write failing tests for online preview/commit and cashier server rejection.
- [x] Run targeted tests and confirm failure for condition absence; later commit checks were added before implementation and passed after wiring.
- [x] Wire contextual checks into preview, picker and final server transaction.
- [x] Run targeted tests, full SQLite suite, Blade cache, JS syntax and diff checks after final lock-order change.

### Task 3: Record limits

**Files:** `docs/td-cinema-v2/13-final-verification.md`, `14-progress.md`, `15-handoff.md`.

- [x] Record exact test evidence and remaining voucher concurrency, stacking, budget and MySQL QA work.
