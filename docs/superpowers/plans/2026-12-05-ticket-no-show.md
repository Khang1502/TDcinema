# Ticket No-show Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `executing-plans` to implement this plan task by task. Steps use checkbox syntax for tracking.

**Goal:** Preserve paid revenue and distinguish a paid ticket whose screening ended without check-in from a cancelled ticket.

**Architecture:** Add `no_show` to the ticket status enum without rewriting old rows. Expiry updates paid confirmed tickets to `no_show`; unpaid pending/confirmed tickets retain the existing expired cancellation behavior. Keep the active seat claim for `no_show`, and expose it in admin/customer views and operational reports.

**Tech Stack:** Laravel 12, MySQL enum migration, Blade, PHPUnit SQLite `:memory:`.

**Spec:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`, section 9.

## Global Constraints

- Do not migrate or rewrite source MySQL without a consistent backup and independent QA clone.
- Preserve old cancelled rows and QR codes; classify only newly expired paid tickets as `no_show`.
- The paid payment remains paid; no refund or points reversal is implied by absence.
- Keep SQLite verification separate from MySQL migration and concurrent race verification.

## Review Focus

- Multiple payment attempts for one ticket: any paid capture should classify an overdue confirmed ticket as `no_show`.
- Pending or failed payment after screening: still expires without being counted as a paid absence.
- Repeated expiry command and page views: do not change terminal states or duplicate financial effects.
- A ticket already checked in stays `used` even after the screening ends.
- Old `cancelled` rows with `Vé quá hạn` remain readable and are not silently rewritten.

---

### Task 1: State transition and schema

**Files:** `database/migrations/2026_12_05_000000_add_no_show_ticket_status.php`, `app/Services/TicketExpiryService.php`, `tests/Feature/AdminTicketCheckinTest.php`.

**Interfaces:** `TicketExpiryService::expireOverdue(?int $ticketId = null, ?int $userId = null, ?int $cinemaId = null): int` stays stable; new ticket status `no_show` has `active_claim=1`.

- [x] Write a failing test with paid confirmed, unpaid confirmed, pending, used, and legacy cancelled tickets; assert only the paid confirmed ticket becomes `no_show` and payment stays paid.
- [x] Run the focused test and confirm the wrong `cancelled` status is the failure.
- [x] Add the enum migration with a guarded rollback, then split the expiry update by paid status.
- [x] Run the focused tests and update old expectations to reflect the new business rule.

### Task 2: Admin and customer presentation

**Files:** `app/Http/Controllers/Admin/TicketController.php`, `resources/views/admin/tickets/index.blade.php`, `resources/views/admin/tickets/show.blade.php`, `resources/views/customer/tickets/index.blade.php`, `resources/views/admin/payments/show.blade.php`, feature tests.

**Interfaces:** `status=no_show` is a valid read filter and a separate quick count. Check-in and cancellation actions remain unavailable for no-show tickets.

- [x] Write tests for the separate admin filter/count and clear customer label.
- [x] Confirm failures, add labels and group summaries, then rerun focused tests.

### Task 3: Financial and operational counts

**Files:** `app/Services/RevenueReportService.php`, `app/Services/MovieArchiveService.php`, `app/Http/Controllers/Admin/DashboardController.php`, `app/Http/Controllers/Admin/RevenueReportController.php`, report views and tests.

**Interfaces:** `no_show` remains a paid sold ticket; `no_show_tickets` is an operational count, not a refund.

- [x] Write a failing test proving revenue, sold count and no-show count after expiry.
- [x] Update SQL status sets, report label/export and display; rerun focused tests.
- [x] Run full PHPUnit, Blade cache, lint and diff check; record limits of SQLite verification.
