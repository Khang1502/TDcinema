# MySQL QA ticket check-in race

## Scope

Verify that two staff operations cannot check in the same paid seat twice, whether a single seat or an entire booking is selected. Use a new isolated MySQL QA database on localhost:3318. Do not connect to or migrate the source database.

## Steps

1. Initialize a disposable MySQL datadir under `storage/app/qa` and migrate only `tdcinema_qa_ticket_race_20261209`.
2. Add a guarded QA runner that creates paid ticket fixtures, holds the showtime row in worker A, starts worker B, and checks exactly one successful check-in and one rejection. Also race check-in against actual refund approval with the opposite payment/ticket lock order.
3. Verify ticket status and the unique `ticket_checkins` ledger for one seat and for two seats in one order. For refund approval, verify cancelled ticket, approved request, and zero check-ins.
4. Run PHP lint, the QA runner, focused SQLite regression, and document the exact scope and limitations. Stop the QA database server after the run.

## Acceptance

The second worker waits for the first transaction, receives a business rejection, and creates no extra ledger row. A deadlock with refund approval is retried and rechecks the cancelled ticket before returning a business rejection. Source MySQL remains untouched. This transaction test does not by itself prove two authenticated HTTP requests through separate web servers.

## Follow-up: authenticated HTTP race

1. Start two independent PHP web servers against the same isolated MySQL QA database.
2. Create one paid booking with two seats and two staff sessions using the normal login route and CSRF tokens.
3. Hold the showtime row, submit two check-in requests through separate servers, then release the lock. Require one redirect success and one 422 business rejection; inspect the database ledger and seat states.
4. Repeat for a single seat, check staff scope, stop both web servers and the QA database, and record the exact evidence. Keep the HTTP fixture and any credentials inside ignored QA storage.

**Result, 10/12/2026:** `tests/qa/mysql_ticket_http_race.php` passed twice against `tdcinema_qa_ticket_race_20261209` on isolated MySQL 8.4.7. Each passing run started two PHP web servers on localhost ports 8783/8784, used separate staff logins with normal CSRF tokens, and held the showtime row until both requests were in flight. `selected` one seat and `all` two seats each returned one HTTP 302 and one HTTP 422; the 422 JSON carried a check-in business error. Ledger rows were exactly one/two, all selected seats were `used`. A ticket in a different cinema returned HTTP 403. The final run also confirmed an authenticated POST without a CSRF token returned HTTP 419. Missing QA opt-in returned exit 2. The first attempt failed due to an overly narrow assertion on the business error text; the runner was corrected before these two passing runs. Web servers stopped after each run. This does not cover HTTP checkout, payment IPN, food fulfillment, or check-in versus refund approval over HTTP; the latter was tested with separate PHP processes at the controller/DB layer.
