# MySQL QA Race Verification

**Goal:** Prove that competing transactions cannot oversell one unit of stock, consume one promotion beyond its remaining use/budget, or issue two active tickets for one seat.

**Environment:** A new `tdcinema_qa_*` database restored from a full-lock consistent source dump, migrated independently. The source database stays read-only. Never use PHPUnit `RefreshDatabase` against this clone.

**Method:** Create uniquely named QA fixtures. For inventory and promotion, one worker locks the target row; for tickets, it inserts one uncommitted active ticket. It signals a barrier and holds briefly while a second independent PHP process attempts the same operation. Expect exactly one success and one rejected contender; assert stock/ledger, promotion uses/budget and active ticket count. A standalone runner refuses to start unless explicitly enabled and connected to a MySQL database named `tdcinema_qa_*`.

## Steps

- [x] Verify source engine mix, create a full-lock dump, restore a new QA database and compare read-only reconciliation results.
- [x] Dry-run and apply pending migrations only on the QA clone; compare post-migration reconciliation and verify source migrations remain pending.
- [x] Implement and run reproducible concurrent stock/promotion/seat tests on the QA clone.
- [x] Record result, fixture identifiers, limitations and follow-up HTTP checkout/check-in races in the verification log.
