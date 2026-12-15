# MySQL QA Food Delivery Versus Refund HTTP Race Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prove that a paid food order cannot be delivered in full or in part and approved for refund when staff and manager act at the same time.

**Architecture:** Add a CLI opted-in runner for an isolated MySQL QA database. Start two guarded PHP servers, authenticate staff and manager independently, lock the exact food order row in a parent transaction, and queue the first then second HTTP POST. Use `performance_schema` to prove both wait on that row. Test each winner order and read both responses plus persisted ledgers.

**Tech Stack:** Laravel 12, MySQL 8.4, PHP cURL multi, existing `tests/qa/http_race_support.php`.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, food/refund stages; `docs/td-cinema-v2/14-progress.md` REF-01 and FOOD-01.

## Global Constraints

- Never write to source MySQL: only localhost:3318, an effective `tdcinema_qa_*` database, the isolated datadir, and explicit CLI opt-in.
- Approval records a refund obligation, not evidence that cash has been paid out. Preserve the original paid capture.
- No push, deployment, or source migration.

## Review Focus

- Assert two actual waiters on the exact `food_orders` primary key, not just overlapping HTTP calls.
- Cover approval-first, full-delivery-first, and partial-delivery-first results, including the fulfillment flash message because that endpoint redirects for both success and rejection.
- Confirm food order status, item quantity, fulfillment ledger, refund status, unchanged paid capture and no settlement evidence.
- Verify CSRF and cinema authorization separately; stop both web servers on every exit.

### Task 1: HTTP race runner

**Files:** `tests/qa/mysql_food_refund_http_race.php`, existing QA helpers.

- [x] Build guarded fixture with paid food, item and pending refund.
- [x] Authenticate staff/manager on two guarded servers and obtain CSRF tokens.
- [x] Force both waiters on food order and run approval-first, full-delivery-first and partial-delivery-first races.
- [x] Check HTTP success/rejection, exact flash message, and database invariants.
- [x] Run both cases repeatedly, safety refusals and focused SQLite tests.

### Task 2: Repair and record

**Files:** Owning controller/tests only if a defect reproduces; `docs/td-cinema-v2/{09-test-matrix,13-final-verification,14-progress,15-handoff}.md`.

- [x] Trace QA server startup failure to `--skip-grant-tables` disabling networking on Windows. Remove that flag; no production code defect reproduced in the food/refund race, so no production edit or red regression was needed.
- [x] Record observed QA result and remaining production-data/sandbox gaps.
- [x] Review, run final checks and stop MySQL QA.
