# Cinema Inventory Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox syntax.

**Goal:** Track and protect food and ingredient stock per cinema with a traceable ledger, then connect it to paid sales and fulfillment without changing historical orders.

**Architecture:** Use immutable movement rows and a locked stock balance per cinema and SKU. A product recipe declares required stock for each sold unit; legacy products remain untracked until a manager configures a verified recipe and initial count. Deduct tracked stock only in the paid-order transaction, not at basket or unpaid hold. A declined checkout writes no movement. Any return to stock requires an explicit unprepared cancellation path with a reason and operator. Keep existing sold-combo snapshots.

**Tech Stack:** Laravel 12, MySQL/InnoDB, SQLite-only PHPUnit until independent MySQL QA exists.

**Spec:** MASTER PROMPT TDCINEMA 2.0 section 14 in the attached prompt.

## Global Constraints

- Do not infer legacy stock or alter paid historical orders.
- Do not run migration on source MySQL without consistent backup and independent QA clone.
- Keep money in decimal and inventory quantity in fixed integer milli-units; no floating arithmetic.
- Lock stock rows in stable SKU order inside the order transaction.
- Do not auto-restock prepared or delivered food.

## Review Focus

- Two paid orders competing for one remaining unit must allow only one; prove on MySQL QA.
- A failed payment or booking rollback must leave stock and ledger unchanged.
- Duplicate callbacks or sale tokens must not deduct stock twice.
- A recipe changed tomorrow must not rewrite an old order or its material consumption.
- Cinema A cannot issue, view or transfer Cinema B stock without permission.

---

### Task 1: Stock schema and movement service

**Files:** New inventory migration, InventoryItem, CinemaStock and InventoryMovement models, InventoryService, InventoryServiceTest.

- [ ] Test RED for receive, issue, no-negative balance, idempotent event key and rollback.
- [ ] Add schema with unique cinema+SKU stock and unique event key; signed quantity milli-units.
- [ ] Implement locked movement service and verify SQLite tests.
- [ ] Refuse rollback after movements exist.

### Task 2: Recipe and paid-sale integration

**Files:** Recipe model/migration; FoodItem management; counter food sale, counter ticket sale and online return; tests.

- [ ] Test RED for products with verified recipes: enough stock succeeds, insufficient fails with no order, competing product quantities aggregate by SKU.
- [ ] Store recipe snapshot in FoodOrderItem and stock movement reference to the paid order.
- [ ] Deduct only inside each sale transaction. Leave untracked legacy products explicitly marked.
- [ ] Verify online/counter parity and rollback.

### Task 3: Admin operations

**Files:** Inventory controller, routes, views, sidebar, authorization tests.

- [ ] Add cinema-scoped receive, issue, count adjustment, damage/waste and transfer with actor, reason, timestamp and reference.
- [ ] Show balance and immutable movement history; threshold alerts.
- [ ] Verify cinema scope, no negative stock and duplicate action behavior.

### Task 4: QA and reconciliation

- [x] Compare movement sum with balance and recorded source references in a read-only report. External paper documents remain manual.
- [x] Run full SQLite suite and browser checks.
- [x] Run a two-process MySQL QA clone stock-row race before any production migration. Broader checkout and return races remain open.
