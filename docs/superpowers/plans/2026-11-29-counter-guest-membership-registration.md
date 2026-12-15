# Counter Guest Membership Registration Implementation Plan

> **For agentic workers:** Execute this plan task by task with TDD in the current workspace; preserve existing counter-sale state and normal customer registration behavior.

**Goal:** Let a walk-in customer create a normal customer account during counter ticket checkout and use it in the current sale.

**Architecture:** Extract shared customer registration validation and creation into one service used by both public registration and a permission-protected counter endpoint. The counter page shows an optional registration panel under walk-in customers, submits it asynchronously, and selects the new member without reloading the sale or logging out the cashier.

**Tech Stack:** Laravel, Blade, vanilla JavaScript, PHP feature tests.

**Spec:** User request in this chat, 2026-11-29.

## Tasks

### 1. Shared account creation

- [x] Test counter registration creates an active customer with the default membership level, hashed password, and unchanged cashier session.
- [x] Test duplicate email/phone and invalid password against the same rules as public registration.
- [x] Implement shared validation and creation; retain public registration login behavior.

### 2. Counter sale interface

- [x] Test the walk-in option exposes a registration choice and fields, and the endpoint requires ticket management permission.
- [x] Add inline registration panel, field errors, loading and success states.
- [x] After success, select the new member and load available promotions in the current sale without losing selected seats, combo quantities, or payment state.
- [x] Prevent submitting a sale while registration is requested but unfinished.

### 3. Verification

- [x] Run focused registration and counter sales tests, full suite, Blade cache, JavaScript syntax check, and diff check.
