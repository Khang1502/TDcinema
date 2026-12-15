# Showtime Scheduling Safety Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox syntax.

**Goal:** Prevent invalid or overlapping active screenings in the same room, including concurrent admin writes.

**Architecture:** Keep existing routes. Validate movie duration and room status. Lock the room row and recheck conflicts inside each write transaction. Cancelled screenings release their interval. Keep ticket history.

**Tech Stack:** Laravel 12, Eloquent/MySQL, PHPUnit on independent SQLite.

**Spec:** MASTER PROMPT TDCINEMA 2.0 section 11 in the attached prompt.

## Global Constraints

- Do not migrate or write source MySQL without a consistent backup and QA clone.
- Do not delete a screening with ticket history.
- Do not assume an advertising or cleaning buffer without a configured value.
- SQLite tests do not prove MySQL locking behavior.

## Review Focus

- Overlapping active screenings conflict; adjacent intervals may coexist.
- Cancelled screenings do not reserve rooms.
- Maintenance or inactive room cannot receive an active screening.
- Active screening shorter than movie duration fails.
- MySQL transactions for the same room must serialize; prove in QA later.

---

### Task 1: Availability and duration

**Files:** ShowtimeController.php and AssignedCinemaShowtimeTest.php.

- [ ] Write failing tests for maintenance room, short interval, cancelled interval reuse.
- [ ] Run red tests.
- [ ] Implement minimal validation and active-only conflicts.
- [ ] Run focused suite.

### Task 2: Atomic scheduling writes

**Files:** ShowtimeController.php and AssignedCinemaShowtimeTest.php.

- [ ] Add regression tests for overlapping store, update, and clone.
- [ ] Lock room rows, then recheck conflicts in the write transaction.
- [ ] Run focused tests. Record MySQL concurrency as pending.

### Task 3: Verification

**Files:** td-cinema-v2 progress, verification, and handoff docs.

- [ ] Run full PHPUnit, syntax and diff checks.
- [ ] Record results and open schedule requirements.