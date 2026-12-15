# Ticket Reprint Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a customer reopen and print a paid electronic ticket from their account, with a browser option to save the print as PDF.

**Architecture:** An authenticated order route loads only the customer's paid, non-cancelled seats. A dedicated Blade document prints movie, cinema, room, showtime, seats, food and the public booking code; the QR is shown only while a paid confirmed seat can still check in. Account history links to this view, and the confirmation page's dead E-Ticket link opens the account history.

**Tech Stack:** Laravel 12, Blade, existing SVG QR provider, print CSS, PHPUnit/SQLite.

**Spec:** MASTER PROMPT TDCINEMA 2.0 section 15, “Tải hoặc in vé”.

## Global Constraints

- Preserve paid/cancelled/refunded history; do not issue a usable QR for invalid seats.
- Only the order owner may access this document; no secret `qr_token` in HTML.
- Use the browser print/save-PDF flow; no new PDF dependency.
- Do not mutate source MySQL or push/deploy.

## Review Focus

- Cross-account order IDs return 404.
- Fully unpaid/cancelled bookings cannot render a usable print.
- Partial refund prints only remaining paid seats and labels original order total.
- Fully used tickets show their history but no usable check-in QR.
- Desktop, mobile and paper layouts keep text and QR readable.

---

### Task 1: Authorized print document

**Files:** Create `app/Http/Controllers/Customer/TicketPrintController.php`, `resources/views/customer/tickets/print.blade.php`, `public/assets/css/frontend/ticket-print.css`; modify `routes/web.php`; test `tests/Feature/TicketPrintTest.php`.

**Interfaces:** `GET /account/tickets/{order}/print` under customer auth; 404 for another owner, 404 when no paid active or used seat. Print QR only when at least one confirmed paid seat belongs to an active unfinished showtime.

- [x] Write tests for owner print, cross-account denial, unpaid/cancelled denial, partial refund and used-only no QR.
- [x] Run and observe missing-route failure.
- [x] Add route/controller/view/CSS using public receipt code.
- [x] Run focused tests, Blade cache and visual checks.

### Task 2: Entry points

**Files:** Modify `resources/views/customer/tickets/index.blade.php`, `resources/views/frontend/booking/confirm.blade.php`; test `tests/Feature/TicketPrintTest.php`.

**Interfaces:** History shows “In / lưu PDF” only for an order that can print; confirmation E-Ticket action goes to `customer.tickets` rather than `#`.

- [x] Write tests for visible account link and non-placeholder confirmation link.
- [x] Run and observe failure.
- [x] Add links and accessible print action.
- [x] Run focused/full regression and update TD Cinema docs.

**Kiểm chứng 09/12:** 9 test bản in đạt; full SQLite 688 test/5.979 assertion. Bản in có 1 trang A4; QA Chromium mobile 390 px có `scrollWidth=390`. Bản in không lộ `qr_token` nếu thiếu `public_code`; lịch sử, email, xác nhận demo và VNPay return cũng dùng mã công khai. Người dùng tự chọn In / lưu PDF trong trình duyệt.
