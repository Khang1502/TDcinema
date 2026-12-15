# Ticket QR Lookup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an authorized cinema employee scan a ticket QR with a camera or handheld scanner, find the matching booking, and then review the existing seat check-in screen before changing any ticket state.

**Architecture:** A POST lookup route accepts the same plain booking code embedded in current QR images. It resolves a public order code or exact legacy QR code within the employee's cinema and redirects to the existing booking detail. A page-specific camera scanner decodes QR locally; manual and handheld input use the same form. Lookup never performs check-in.

**Tech Stack:** Laravel 12, Blade, existing Admin layout, JavaScript/Vite, locally bundled `html5-qrcode`, PHPUnit/SQLite.

**Spec:** MASTER PROMPT TDCINEMA 2.0 section 15, “Quét QR bằng camera”, “Hỗ trợ máy quét mã”, “Nhập mã thủ công”.

## Global Constraints

- Require `tickets.manage`, an active staff/manager/admin account, and the assigned cinema scope.
- Match exact codes; never use substring lookup for a scanned code. Do not send camera frames or scanned codes to a third-party service.
- Scanning/lookup must never change ticket state; existing check-in action keeps all payment, expiry, cinema, concurrency and actor checks.
- Preserve legacy QR codes and historical tickets. No source MySQL migration, push or deploy.
- Camera needs browser permission and a secure context; manual/handheld entry remains available when permission or camera support fails.

## Review Focus

- Code for another cinema must not open its booking or reveal whether it exists.
- One code used by two unrelated legacy bookings must not choose one silently.
- Camera detection must stop the stream on success, user stop and page exit.
- A malformed or unknown code shows recoverable feedback without state changes.
- Mobile layout and keyboard input must remain usable at 390 px.

### Task 1: Exact, scoped lookup

**Files:** `routes/web.php`, `app/Http/Controllers/Admin/TicketController.php`, `tests/Feature/AdminTicketCheckinTest.php`.

- [x] Add tests for public code, compact/spacing input, exact legacy QR, unknown/ambiguous codes, role and cinema scope, and no check-in side effect.
- [x] Run tests and observe route failure.
- [x] Implement POST lookup and redirect to existing ticket detail with check-in anchor.
- [x] Run focused tests.

### Task 2: Camera and manual scanner UI

**Files:** `resources/views/admin/tickets/index.blade.php`, `public/assets/css/admin/ticket-list.css`, `resources/js/admin/ticket-scanner.js`, `vite.config.js`, `package.json`, `package-lock.json`, tests.

- [x] Add render test for labeled manual field, lookup route, camera controls and page script.
- [x] Run and observe failure.
- [x] Build the UI and bundle a local QR decoder. Camera starts only on click, announces errors, stops on success/dismiss/page exit. Manual field accepts scanner Enter.
- [x] Run tests, build, Blade cache, browser mobile QA and visual check.

### Task 3: Verification and handoff

- [x] Review authorization, ambiguous codes and scanner lifecycle.
- [x] Run full SQLite suite, syntax/build and `git diff --check`.
- [x] Record results and remaining browser/camera limitations in TD Cinema docs.

**Kiểm chứng 09/12:** Review tìm QR cũ sau backfill, va chạm mã công khai/legacy, gộp nhầm khách và nhiều ghế khách vãng lai; tất cả có test đỏ→xanh. `AdminTicketCheckinTest` 30/265, full SQLite 699/6.035. Browser QA SQLite riêng ở 390 px: QR thật từ camera video giả lập mở `/admin/tickets/1#ticket-checkin-title`, vé còn `confirmed`, `ticket_checkins=0`; QR trống giữ camera chạy và báo lỗi; dừng camera đóng video. `scrollWidth=375` ở viewport 390. Production npm audit 0 lỗ hổng. Chưa thử camera phần cứng hoặc browser khác Chrome; camera cần HTTPS/localhost. Legacy guest chưa gắn order và dùng chung QR bị báo mơ hồ để tránh gộp nhầm, phải tra từng vé hoặc đối soát/backfill.
