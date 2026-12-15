# Food Standard Cost Plan

**Goal:** Configure a product's standard cost and preserve that cost on each new food sale without inventing historical values.

**Design:** Add nullable decimal unit cost to the global food catalog and nullable unit cost snapshot to each food order item. Only super admin can edit the catalog cost. Sales through standalone counter food, counter ticket combos, and online combos copy the locked product's current cost into the new order item. Existing rows remain null. Sale price, payment, and revenue remain unchanged. Financial reports may only calculate margin for rows with a cost snapshot.

**Constraints:** Do not migrate source MySQL without a consistent backup and independent QA clone. No historical backfill. Preserve sold-item snapshots when catalog cost changes. Validate monetary input as a decimal string with no float math.

## Steps

- [x] RED: test admin cost permission/validation and snapshot immutability across all three sale paths.
- [x] Add migration and model fields; refuse rollback when cost data exists.
- [x] Add super admin editor and controller with decimal validation.
- [x] Copy cost snapshot in three paid sale paths.
- [x] Run focused tests, full SQLite suite, Blade cache, build and QA browser review. MySQL QA remains a separate gate.
