# Per-Cinema Low-Stock Alert Plan

**Goal:** Let each cinema set a minimum warning quantity per ingredient and show a clear warning before stock reaches zero.

**Design:** Add nullable `low_stock_threshold_milli` to the existing cinema/SKU balance row. Null disables the threshold; zero means only the existing out-of-stock warning applies. Do not create a balance row merely to set a threshold, because a missing row means opening stock has not been counted. Manager edits only their assigned cinema; super admin can edit any cinema. Store integer milli-units using the current quantity parser. Display a warning for positive balances at or below the threshold, keeping zero as the stronger out-of-stock state.

**Safety:** This is alert configuration, not a stock movement. No ledger entry or historical sale changes. A migration rollback refuses to discard non-null thresholds. Only run migrations on independent SQLite QA until a consistent MySQL backup and clone exist.

## Steps

- [x] Add failing authorization, validation, boundary and no-ledger-write tests.
- [x] Add guarded migration, model cast and scoped controller route.
- [x] Add the threshold form and distinct warning/status to the inventory page.
- [x] Run focused/full SQLite tests, Blade/build checks and mobile browser QA on independent SQLite.
