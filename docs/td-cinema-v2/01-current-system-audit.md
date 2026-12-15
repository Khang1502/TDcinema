# Audit hệ thống hiện tại

**Ảnh chụp:** 04/12/2026, workspace `D:\TDcinema`, nhánh `codex/td-cinema-upgrade`. Working tree có nhiều thay đổi chưa commit từ các lượt trước; không reset hay ghi đè. Đây là audit bước đầu, không phải kiểm kê đã hoàn tất mọi file.

## Môi trường được xác minh

| Thành phần | Kết quả |
| --- | --- |
| PHP | 8.4.24 CLI |
| Laravel | 12.40.2 |
| Node.js | 22.19.0 |
| MySQL đang dùng | 8.4.7; connection `mysql`, database `tdcinema`, `127.0.0.1:3308` |
| PHPUnit | `phpunit.xml` ép SQLite `:memory:`, cache/session `array` |
| Composer CLI | Không có trong PATH ở phiên kiểm tra; vendor hiện có và `php artisan` chạy được |
| Routes | 162 `admin/*`, 7 `account/*`, 11 booking/showtime, 35 route khác |

`php artisan migrate:status` cho thấy migration đến `2026_11_28_000001_configure_counter_bank_transfer` đã chạy trên connection hiện tại. Đây là trạng thái quan sát, không phải quyết định chạy thêm migration. Trạng thái khác với tài liệu handoff 27/11; ưu tiên bằng chứng mới hơn.

## Kiểm kê theo luồng quan trọng

| Chức năng | Vai trò | Code/route chính | Dữ liệu | Phân loại | Ưu tiên và phát hiện |
| --- | --- | --- | --- | --- | --- |
| Đặt vé/giữ ghế | Khách, thu ngân | `BookingHoldService`, `BookingService`, `BookingController`, `Admin/TicketController`, `booking.*`, `admin.tickets.*` | tickets, seats, showtimes, orders | VERIFY | P0: cần race test MySQL giữa web/POS; chưa tuyên bố chống trùng hoàn toàn |
| Thu tiền/đối soát | Khách, thu ngân, admin | `Customer/PaymentController`, `Admin/PaymentController`, `RevenueReportService`, `cinema:reconcile` | payments, invoices, orders, refund_requests | FIX | P0: 8 order lệch invoice/paid; 2 invoice chưa có payment `paid` |
| Hoàn tiền | Admin, quản lý | `Admin/RefundController`, `RefundRequest` | refund_requests, payments, membership_transactions | VERIFY | P0: cần kiểm trạng thái tiền đã trả và giới hạn hoàn theo từng vé |
| Check-in vé | Staff, admin | `Admin/TicketController`, `TicketCheckin` | tickets, ticket_checkins | KEEP/VERIFY | P1: có mã lượt đặt và ledger; cần race test quét đồng thời |
| Bắp nước | Staff, admin | `CounterFoodOrderController`, `FoodFulfillment` | food_orders, food_order_items, food_fulfillments | KEEP/VERIFY | P1: có giao từng phần; cần test đồng thời và tồn kho |
| Ca thu ngân | Staff, admin | `CashierShiftController`, `CashierShift` | cashier_shifts, orders | KEEP/VERIFY | P1: cần đối chiếu tiền thực tế với nguồn thanh toán |
| Quản trị rạp/suất | Manager, admin | `CinemaController`, `RoomController`, `ShowtimeController`, `AssignedCinema` | cinemas, rooms, showtimes | VERIFY | P0/P1: kiểm phân quyền chi nhánh, trùng suất đồng thời |
| Thành viên/ưu đãi | Khách, admin | `MembershipService`, `PromotionCheckoutTest` | users, promotions, membership_transactions | KEEP/VERIFY | P1: kiểm tích điểm và voucher dưới cạnh tranh |

Các phần giao diện, CMS, pricing engine, kho, thông báo và hiệu năng chưa được audit đủ để gắn nhãn KEEP. Xem `03-feature-gap-analysis.md`.

## Database hiện tại: chỉ đọc

Kết quả chính ở `06-database-upgrade.md`. `orders` 81, `tickets` 143, `payments` 153, `invoices` 46. Các bảng nghiệp vụ được kiểm đều InnoDB, nhưng dữ liệu lịch sử còn 5 ticket thiếu seat, 36 seat thiếu room, 4 payment và 2 invoice chưa gắn order. FK `tickets.seat_id → seats` và `seats.room_id → rooms` không hiện trong `information_schema` của nguồn. Không tự siết FK khi dữ liệu chưa được giải quyết.

## Giới hạn audit

- Chưa có backup nhất quán và restore mới sau thời điểm khảo sát.
- Chưa kiểm toàn bộ route, middleware, model, JS/CSS và query performance.
- Chưa chạy test đồng thời trên MySQL QA độc lập.
- Không suy diễn hệ thống quản trị của rạp khác từ website công khai.
