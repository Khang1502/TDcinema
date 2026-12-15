# Kiến trúc hiện tại và hướng nâng cấp

## Hiện tại

Laravel 12 nhận request qua `routes/web.php` và `routes/console.php`; controller ở `app/Http/Controllers/{Admin,Customer,Auth}`, nghiệp vụ quan trọng nằm tại `app/Services`, model Eloquent tại `app/Models`. Giao diện Blade và JS/CSS tĩnh dùng Vite cùng `public/assets`. MySQL `tdcinema` là nguồn dữ liệu đang dùng; PHPUnit cấu hình SQLite bộ nhớ.

Luồng chính: booking hold → xác nhận tiền → Order/Ticket/Payment/Invoice → check-in/nhận đồ → báo cáo/hoàn tiền. Nhiều phân hệ đã có service riêng (`BookingHoldService`, `BookingService`, `OrderBackfillService`, `RevenueReportService`, `RoomSeatSyncService`). Không thay thế chúng khi chưa có lỗi được chứng minh.

## Ranh giới đề xuất

- Database và constraint là lớp cuối chống bán trùng; UI/cache chỉ hỗ trợ trải nghiệm.
- Tiền, vé, đồ, điểm, hoàn và ca thu ngân phải có ghi nhận độc lập, trạng thái chuyển hợp lệ và thao tác idempotent.
- Báo cáo đối soát `DataReconciliationService` chỉ đọc; tuyệt đối không dùng nó để tự sửa dữ liệu.
- Adapter cổng thanh toán demo/sandbox/production là công việc PAY-01, chưa triển khai trong nhóm DB-01.

Sơ đồ chi tiết transaction/queue sẽ được bổ sung sau khi audit đủ các callback và chính sách trạng thái.
