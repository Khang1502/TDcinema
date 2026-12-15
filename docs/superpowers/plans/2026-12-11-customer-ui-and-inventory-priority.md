# Customer UI and Inventory Priority Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Finish the customer website experience and cinema inventory before returning to the other MASTER PROMPT TDCINEMA 2.0 workstreams, with small reviewable releases.

**Architecture:** Keep Blade/CSS/JavaScript and the existing cinema brand. Reuse the shared booking state and inventory transaction services. Each checkpoint must work on its own and include a route or command the user can inspect, a focused test, and a desktop/mobile QA result.

**Tech Stack:** Laravel 12, Blade, CSS/JavaScript, PHPUnit, isolated SQLite/MySQL QA, Playwright/Chromium.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, sections 14 and 20.

## Global Constraints

- Preserve valid orders, sold combo snapshots, prices and existing QR codes.
- No migration or write test on the source MySQL database; do not push or deploy.
- Do not invent inventory receipt cost or restock prepared/delivered food.
- Keep keyboard access, visible focus, 44 px touch targets where feasible, and no page-level horizontal overflow at 390, 768 and 1440 px.
- Verify empty, error and success states through real routes, not appearance alone.

## Review Focus

- Seats and controls remain usable on a 390 px touchscreen without changing seat IDs or selling limits.
- Back navigation preserves independent choices and requotes after film/cinema/showtime changes.
- Missing poster/banner assets keep a stable layout and meaningful alternative text.
- Duplicate inventory callbacks never consume stock twice; two concurrent sales cannot oversell.
- A canceled prepared or partially delivered order never silently returns stock.

## Customer route recovery, 12/12/2026

- [x] `/` renders against the current MySQL schema without promotion budget columns. Promotion scopes apply the budget predicate when both columns exist. The running server returned HTTP 200; Playwright at 390 and 1440 px found no page overflow, and the guest promotion action opened the login modal. After adding the shared favicon, the home page console had zero errors.
- [x] `/account/tickets` no longer attempts to write `no_show` into the current four-value MySQL ticket enum. On that legacy schema, overdue paid tickets remain unchanged in storage and display as “Không đến”; unpaid overdue tickets can still expire. The normal five-value schema keeps persisted `no_show` behavior. A route regression test covers the legacy branch.
- [ ] Persist `no_show` on the source database only after the dedicated enum migration has been reviewed and applied in a separate data migration step. No source migration was run for this checkpoint.

---

### Task 1: Customer booking controls

**Files:** `app/Support/SeatMapLayout.php`, `resources/views/frontend/booking/*.blade.php`, `public/assets/css/booking/*.css`, `public/assets/js/booking/*.js`, `tests/Unit/SeatMapLayoutTest.php` and booking feature tests.

- [ ] Test seat map tap target/grid contract, then enlarge usable seats without overlap or layout loss.
- [ ] Inspect all five booking steps for price/order summary, errors, loading, back navigation and keyboard focus; fix observed defects one flow at a time.
- [ ] Browser QA at desktop/tablet/mobile, keyboard and reduced motion; record screenshot/route checks.

### Task 2: Customer discovery and account pages

**Files:** `resources/views/frontend`, `public/assets/css/frontend`, customer controllers/tests.

- [ ] Audit and correct home, movie lists/detail, showtimes, cinemas, Star Shop, promotions and editorial pages for responsive media, empty/error states and navigation.
- [ ] Audit and correct tickets, transactions, membership, profile and support pages for mobile, readable amounts, keyboard access and accessible feedback.
- [ ] Run route-level browser matrix and update `09-test-matrix.md`/`14-progress.md` with each passed page and remaining exceptions.

### Task 3: Inventory costs and documents

**Files:** inventory models/services/migrations, admin inventory controller/view and tests.

- [x] Record receipt purchase total and document reference on the immutable movement; derive its unit price from recorded quantity. Old movements remain unknown, and standard food cost is kept separate.
- [ ] Show receipt cost, traceable stock history and cost of goods using captured evidence; handle old rows as unknown.
- [x] Verify cinema scope, decimal precision, bad inputs and rollback on SQLite; receipt evidence/idempotency also passed on an isolated MySQL QA clone. Source database was not migrated.

### Task 4: Inventory return and sale races

- [x] Reject bare `return` movements with no verified unprepared cancellation evidence; preserve read-only reconciliation of historical return rows. SQLite `InventoryServiceTest` 13/50.
- [ ] Define and implement explicit unprepared return, with actor/reason and no auto-return of prepared or delivered combo components.
- [ ] Cover counter/online payment failure, duplicate callbacks, sale versus refund and competing stock transactions on isolated MySQL QA.
- [ ] Complete admin inventory and customer food availability browser QA; reconcile stock balances/movements and update handoff docs.
