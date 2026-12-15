# MySQL QA Ticket Check-in Versus Refund HTTP Race Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prove that authenticated check-in and refund approval cannot both succeed for one paid seat when they race over HTTP.

**Architecture:** Reuse the guarded isolated MySQL QA server, create a paid ticket and pending refund, log in a staff member and an admin on separate PHP servers, then hold the ticket row for a refund-first case and the payment row for a check-in-first case. After releasing each lock, inspect responses and the ticket/check-in/refund ledger as one consistent outcome.

**Tech Stack:** Laravel 12, MySQL 8.4, PHP cURL multi and performance_schema lock metadata.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, check-in and refund stages; `docs/superpowers/plans/2026-12-09-mysql-ticket-checkin-race.md`.

## Global Constraints

- No migration or write on source MySQL; use only localhost:3318, `tdcinema_qa_*`, the isolated datadir and explicit CLI opt-in.
- Preserve paid capture history; approval is not settlement of money.
- Never mark a seat both checked in and approved for refund.
- No push or deploy.

## Review Focus

- Both transactions actually wait on the exact target ticket or payment row, rather than merely starting at similar times.
- A refund winner leaves ticket cancelled, refund approved and no check-in ledger; a check-in winner leaves ticket used, refund pending and one ledger row.
- The losing request returns a business rejection, not HTTP 500 or a misleading success flash.
- Cross-cinema staff cannot check in, and missing CSRF cannot mutate the booking.
- The QA runner refuses unsafe config before writes and stops both web servers on failure.

---

### Task 1: Authenticated HTTP race runner

**Files:** Create `tests/qa/mysql_ticket_refund_http_race.php`, reuse `tests/qa/http_race_support.php`.

- [x] Add CLI opt-in and effective MySQL QA/datadir guard.
- [x] Create one paid seat with its own order/payment and a pending refund request.
- [x] Log in staff/admin on two independent PHP servers and obtain CSRF tokens.
- [x] Hold the ticket or payment row, start refund approval and check-in, require both exact-row waiters, then release.
- [x] Assert one successful HTTP response, one business rejection, consistent ticket/refund/check-in state, and unchanged paid capture to the cent.
- [x] Repeat the race, check source-config refusal and CSRF/authorization, review, and stop QA services.

### Task 2: Repair observed failures and document

**Files:** Owning controller/service and feature tests only if the HTTP runner reproduces a defect; update QA progress and handoff docs.

- [x] Trace locks, HTTP responses and persisted state. No production defect appeared in this race, so no production edit was needed.
- [x] Run focused SQLite and MySQL QA. Full SQLite 701/6,045 was run before this QA-only runner; no production code changed afterward.
- [x] Record the precise scope, remaining food/refund and production-data gaps.
