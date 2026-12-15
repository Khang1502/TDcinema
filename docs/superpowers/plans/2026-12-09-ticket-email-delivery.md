# Ticket Email Delivery Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Send a usable booking confirmation after a paid online or member counter sale is committed and let its owner resend the ticket from their account.

**Architecture:** A ticket mail service reads the committed order and its paid, active seats, then builds a plain HTML receipt containing the public check-in code and a link to the QR in the customer's account. The online finalizer registers one after-commit callback only for a newly created order; manual resend uses an authenticated, throttled account route. Mail transport failure never reverses payment.

**Tech Stack:** Laravel 12, Blade mail view, PHPUnit/SQLite.

**Spec:** MASTER PROMPT TDCINEMA 2.0, section 15 (electronic tickets and check-in).

## Global Constraints

- Never email an unpaid, refunded or cancelled ticket as usable.
- Never expose the internal `qr_token` in an email; use the public receipt code.
- Do not change the source database or deploy/push.

## Review Focus

- Duplicate payment callback must send only one automatic confirmation.
- Mail transport failure must leave the paid order intact.
- Resend must not leak an order to another account.
- A fully cancelled booking must not be resent as usable.
- The mail must include movie, cinema, room, showtime, seats, combo and status.
- A partially refunded booking must omit cancelled seats/food and label the original order total accurately.
- A shared capture allocated to ticket and food must mark both as paid.

---

### Task 1: Mail content and eligibility

**Files:** Create `app/Mail/TicketConfirmationMail.php`, `app/Services/TicketEmailService.php`, `resources/views/emails/ticket-confirmation.blade.php`; test `tests/Feature/TicketEmailDeliveryTest.php`.

**Interfaces:** `TicketEmailService::send(Order $order): bool` returns false if no eligible paid seat, and otherwise sends to the order owner. The mailable accepts the derived view data.

- [x] Write tests for paid active booking content, missing/failed capture and cancelled booking.
- [x] Run the tests and confirm expected failure.
- [x] Implement the service, mailable and view.
- [x] Run the focused tests and confirm pass.

### Task 2: Customer resend

**Files:** Modify `routes/web.php`, `app/Http/Controllers/Customer/HomeController.php`, `resources/views/customer/tickets/index.blade.php`; test `tests/Feature/TicketEmailDeliveryTest.php`.

**Interfaces:** `POST /account/tickets/{order}/resend` under customer auth, throttled; no arbitrary recipient parameter.

- [x] Write tests for owner success, cross-account denial, and ineligible booking.
- [x] Run the tests and confirm expected failure.
- [x] Add route, controller action and account button.
- [x] Run the focused tests and confirm pass.

### Task 3: One automatic confirmation after commit

**Files:** Modify `app/Services/OnlineOrderFinalizer.php`; test `tests/Feature/TicketEmailDeliveryTest.php` with a non-transactional migration harness.

**Interfaces:** Register an after-commit callback only in the new-order branch. Catch mail transport exceptions in the callback and log the order ID.

- [x] Write tests for successful auto mail, duplicate idempotency call and transport failure.
- [x] Run the tests and confirm expected failure.
- [x] Register after-commit delivery and error logging.
- [x] Run full regression and update TD Cinema progress docs.

### Task 4: Member counter-sale confirmation

**Files:** Modify `app/Http/Controllers/Admin/TicketController.php`; test `tests/Feature/TicketEmailAutoDeliveryTest.php`.

**Interfaces:** Schedule email only for a new paid counter sale linked to a customer account; guest and idempotent retry send none.

- [x] Write and run the failing counter-sale test.
- [x] Register delivery through the shared after-commit service.
- [x] Run the focused tests; member sends once, guest sends none.

### Task 5: Refund and allocation review fixes

**Files:** Modify `app/Models/FoodOrder.php`, `app/Services/TicketEmailService.php`, `resources/views/emails/ticket-confirmation.blade.php`; test `tests/Feature/TicketEmailDeliveryTest.php`.

**Interfaces:** Paid food is recognized through a direct capture or documented allocation; resent email lists only completed paid food and active paid seats, while total is labeled as the original checkout amount.

- [x] Reproduce cancelled food, one refunded seat and shared allocated capture with failing tests.
- [x] Filter food and correct amount wording; recognize allocated food payments in model scope and instance check.
- [x] Run focused/full tests and obtain independent review of the fix.
