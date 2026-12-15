# Membership Stars Lifecycle and Redemption Plan

**Spec:** MASTER PROMPT TDCINEMA 2.0, stage 10. This plan covers pending, available and expired Stars, tier cycles, birthday and personal rewards, ticket/food/discount redemption, and refund interactions. The current code has only one spendable `users.points` balance, an independent `tier_points` score and an invoice/refund ledger.

**Safety:** Preserve existing balances and all historical rows. Migrations and write tests run on isolated SQLite/MySQL QA only. No source MySQL writes, push or deploy. New behavior must remain disabled until a verified backfill and policy configuration are present. Do not infer old expiry dates or old member cycle starts from missing evidence.

## Policy decisions to encode and show in admin

- Pending period and Star validity are configurable; defaults preserve current immediate earning with no expiry. Snapshot both values per earned lot at payment time.
- Tier score is separate from spendable Stars. Redemption/expiration cannot lower tier score. Approved refund may lower both according to the invoice snapshot.
- Expiry applies to unused, available Stars; pending Stars cannot expire before release. Consume available lots oldest-expiring first. Keep immutable events for earn, release, spend, expire and refund.
- A refund first cancels the unvested Stars from that invoice, then reverses its available contribution. If the member already spent those Stars, record debt and offset future earnings; never create a negative visible balance.
- A paid transaction must have one earn record by invoice key. Retry, concurrent scheduler and concurrent redemption must lock the member and affected lots in a consistent order.

## Task 1 — Schema and historical reconciliation

**Ruling (11/12):** Run the read-only historical audit before creating opening lots or enabling the new schema. Historical balances may have incomplete ledger provenance; treating every positive gap as earned points would invent expiry policy and could corrupt refunds. The cost is an extra audit gate before the schema/backfill work.

**Schema ruling:** Add an inert `point_lifecycle_enabled=false` setting with `pending_days=0` and no validity limit. Each lot has a unique `(source_type, source_id)` and optional invoice key, immutable credited amount plus pending/available balances. Events record later release, spend, expire and refund references. Opening lots receive no invented expiry date. The migration refuses rollback once any lot/event or nondefault policy exists. This preserves the current `users.points` behavior until the backfill and lifecycle services are verified and explicitly enabled.

- [x] Add policy settings, earned lot/ledger tables and unique source keys with safe rollback guards. SQLite schema tests 4/18; MySQL QA migration preserved 120 user balances (1,040 Stars), created zero historical lots/events, rejected MyISAM and signed ID fixture before DDL, and rejected rollback with an existing lot.
- [x] Add a read-only audit comparing current user balances, invoice earns and adjustments; classify ambiguous history instead of silently assigning expiry. SQLite 2/24 and isolated MySQL QA passed; MySQL source remains unexamined.
- [ ] Create opening lots for existing positive balances only on verified QA clone; prove totals before/after and idempotency.

## Task 2 — Earn, release, expire and refund

- [ ] TDD for immediate/default earn, pending earn, release exactly once, expiry exactly once, redemption before expiry and refund before/after release or spend.
- [ ] Integrate with current `MembershipService::award`, `reverseForRefund` and `adjust` in existing transactions; preserve invoice policy snapshots and tier independence.
- [ ] Schedule release/expiry command with bounded batches and concurrency tests on MySQL QA.

## Task 3 — Redemption and rewards

- [ ] Add a single atomic redemption service for ticket, food and invoice discount, with quote/requote and rollback on checkout failure; test zero/partial payment and refund restoration policy.
- [ ] Add birthday and personal reward eligibility, single yearly issue/claim keys, expiry and member-only authorization. Record voucher use/refund snapshots without recycling ambiguous historical usage.
- [ ] Add explicit tier cycle policy and immutable cycle boundaries; do not auto-reset existing members without a documented migration decision.

## Task 4 — Interface, QA and handoff

- [ ] Show available, pending, expiring/expired and redeemed history on member/admin pages, with clear dates and rules; prevent displaying a fabricated zero when schema is absent.
- [ ] Verify checkout, food, counter, refunds and email/receipt totals on SQLite and isolated MySQL QA, including concurrent spend vs refund/expiry; check desktop/mobile accessibility.
- [ ] Update test matrix, reconciliation, operator configuration and rollback docs. Keep MEM-01 IN_PROGRESS until each stage-10 requirement is evidenced.
