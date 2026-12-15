# Membership Eligible Spend Display

**Goal:** Let members see their net eligible spend, consistent with the amount used for Stars after confirmed purchases and approved refunds.

**Spec:** MASTER PROMPT TDCINEMA 2.0, stage 10, “Tổng chi tiêu hợp lệ”.

**Implementation:** Read the existing transactional `users.total_spent` through `MembershipService::summary`; display it next to the lifetime paid booking count. Keep the presentation precise to cents for legacy data, and explain that approved refunds reduce the amount. Never derive it by summing raw payments, which can double-count grouped captures or ignore food/refunds.

## Checks

- [x] A real successful checkout updates the member page spend; a failed checkout does not.
- [x] An approved refund updates the member page spend.
- [x] The guest page shows neither private metric.
- [x] Run targeted/full SQLite tests, Blade/build/lint, review and update progress records.

**Constraints:** Do not alter historical source data, push or deploy. Preserve existing Stars and tier behavior.
