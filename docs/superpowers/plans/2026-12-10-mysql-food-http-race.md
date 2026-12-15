# MySQL QA food fulfillment through two HTTP servers

## Goal

Verify that two signed-in staff cannot deliver the same unit of food twice through real HTTP requests. Cover delivery of an entire order, one combo item, and one combo component. Keep source MySQL untouched.

## Steps

1. Reuse the isolated MySQL QA server on localhost:3318 and add a runner guarded by CLI opt-in, `tdcinema_qa_*`, loopback host, and the expected QA datadir.
2. Start two independent PHP web servers. Use normal staff login and CSRF tokens for separate sessions; verify cross-cinema access is forbidden.
3. Create one paid order for each delivery mode. Hold the food order row until both POST requests are in flight, then release it.
4. Read each session's result notification and verify one success, one business rejection. Query the fulfillment ledger, component snapshot, item quantity, and order completion time.
5. Repeat the run, check CSRF rejection, lint the runner, record evidence and limitations, and stop QA servers.

## Acceptance

Each mode delivers exactly one unit with exactly one ledger row. The losing staff request receives an error notification and cannot increase delivered quantity. Source MySQL remains untouched. This does not prove checkout/IPN race or business behavior against production data.

## QA result, 10/12/2026

`tests/qa/mysql_food_http_race.php` passed four runs against isolated MySQL QA `tdcinema_qa_ticket_race_20261209`. Each run used two independent PHP servers on localhost:8785/8786 and two staff logins with CSRF. For `all`, `item`, and `component`, one session received `success`, one received `error`, the fulfillment ledger had exactly one row/quantity 1, the item reached 1/1, and the order was completed. The final run confirmed two lock waiters for the **exact** `food_orders` primary key in `performance_schema.data_lock_waits`. Staff from another cinema received HTTP 403; an authenticated POST without CSRF received HTTP 419. Missing QA opt-in exited 2. Shared HTTP helpers were extracted into `tests/qa/http_race_support.php`; the ticket HTTP runner passed after the refactor with two lock waiters for the exact showtime row. Review then found and we fixed two runner safety issues: reject CLI opt-in before bootstrapping, reject wrong connection config before any SQL, and call `exit()` only after `finally` stops both servers. Both runners exited 2 in under a second with the source `.env` config, including when the opt-in flag was set. This verifies delivery concurrency through HTTP, not checkout/IPN or production data.
