# Counter Bank Transfer QR Implementation Plan

> **For agentic workers:** Execute this plan task by task with TDD; do not replace existing payment or order history.

**Goal:** Add cash and bank transfer choices to counter ticket sales and show a VietQR image with the final payable amount.

**Architecture:** Configure one bank transfer method in `payment_methods` with a bank BIN, account number, and holder name. The counter page uses those settings to display a dynamic VietQR Quick Link as its quote changes. The server recalculates the payable amount, validates the displayed QR amount, and records `bank_transfer` payments only after the cashier confirms receipt. Cashier shift reconciliation counts only cash sales.

**Tech Stack:** Laravel, Blade, vanilla JavaScript, MySQL/SQLite tests.

**Spec:** User request in this chat, 2026-11-28. User will enter bank details in the admin payment-method settings.

## Tasks

### 1. Bank transfer configuration

- [x] Add failing tests for configured and unconfigured transfer methods.
- [x] Add nullable bank fields, a disabled default `bank_transfer` method, validation, and editor fields.
- [x] Verify a method cannot be enabled without valid bank details.

### 2. Counter ticket checkout

- [x] Add failing tests for cash, transfer, unavailable method, incorrect QR amount, and manual receipt confirmation.
- [x] Add the two payment choices and dynamic amount-bearing VietQR image.
- [x] Verify the server records the chosen method and the exact recalculated amount.

### 3. Cashier reconciliation and regression

- [x] Add a failing test proving transfer sales do not enter the physical cash drawer.
- [x] Restrict shift cash calculations to cash payments and verify refund behavior.
- [x] Run focused and full tests, Blade cache, JavaScript syntax, and migration check.
