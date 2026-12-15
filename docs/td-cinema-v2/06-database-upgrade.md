# Database: dữ liệu, ràng buộc và kế hoạch an toàn

## Snapshot chỉ đọc ngày 04/12/2026

Nguồn: MySQL `tdcinema` cổng 3308, lệnh `php artisan cinema:reconcile --json` và truy vấn độc lập. Lệnh đối soát mới chạy trong một transaction snapshot ở isolation `REPEATABLE READ` (nguồn hiện tại); nó không khóa ghi. Số đếm từ các truy vấn độc lập được thực hiện ở thời điểm khác nên có thể thay đổi khi phát sinh giao dịch.

| Bảng | Số dòng |
| --- | ---: |
| orders | 81 |
| tickets | 143 |
| food_orders | 39 |
| payments | 153 |
| invoices | 46 |
| rooms | 116 |
| seats | 13.509 |

Tổng `payment.status=paid`: **58.767.800,03 đ**; tổng invoice: **53.902.050,00 đ**. Không lấy hiệu của hai tổng này làm khoản phải sửa vì chúng có phạm vi khác nhau. Bảng `orders`, `tickets`, `seats`, `rooms`, `payments`, `invoices`, `food_orders`, `refund_requests`, `cashier_shifts` đều báo InnoDB trong `information_schema`.

| Loại | Số lượng | ID/ghi chú |
| --- | ---: | --- |
| Vé thiếu ghế | 5 | 1, 2, 50, 51, 78 |
| Ghế thiếu phòng | 36 | 967–1002, cùng tham chiếu phòng cũ cần xác minh |
| Payment chưa gắn order / thiếu vé | 4 | 21, 22, 44, 45 |
| Invoice chưa gắn order / thiếu vé | 2 | 8, 14 |
| Food order thiếu vé tham chiếu | 2 | 3, 8 |
| Invoice lệch tổng payment `paid` hơn 1 xu | 8 | Order 6, 7, 8, 16, 26, 51, 54, 57 |
| Invoice có order nhưng chưa có payment `paid` | 2 | Order 3, 4; báo riêng, chưa kết luận lỗi tiền |
| Chênh đúng 1 xu | 1 | Order 36; chưa đưa vào 8 order cần điều tra |

Các FK `tickets.seat_id → seats` và `seats.room_id → rooms` chưa hiện ở nguồn; dữ liệu mồ côi ngăn việc siết an toàn. FK order của tickets/food_orders/payments/invoices đã hiện. Không được sửa bằng cách xóa lịch sử hoặc tạo bản ghi giả.

Ngày 05/12, lệnh đối soát được mở rộng để báo thêm tham chiếu thiếu của suất, phim, rạp, người dùng, order và `payments.food_order_id`. Test SQLite tạo orphan có chủ đích, xác nhận báo đúng ID mà không sửa dòng. Lần thử đọc MySQL nguồn sau thay đổi bị từ chối kết nối ở `127.0.0.1:3308`; các số đếm phía trên vẫn là snapshot 04/12, chưa thể cập nhật.

## Trước bất kỳ migration/sửa dữ liệu tiếp theo

1. Tạo backup nhất quán trong cửa sổ dừng ghi, kiểm checksum và thử restore trên clone độc lập.
2. Chạy `cinema:reconcile --json` ở nguồn và clone, so số lượng, tổng tiền, mã order/vé/QR cũ và danh sách lỗi.
3. Lấy chứng từ cho các order lệch và tham chiếu mồ côi; chỉ đề xuất bản sửa có căn cứ, dry-run và rollback.
4. Chạy migration mới trên QA/clone trước; kiểm FK, engine, index và test MySQL đồng thời.
5. Không chạy `migrate:fresh`, `migrate:reset`, `db:wipe`, seeder phá dữ liệu trên nguồn hoặc clone đối soát.

Xem báo cáo clone cũ tại `docs/td-cinema-upgrade/11-clone-reconciliation-2026-11-27.md`; số đếm 27/11 không thay thế kết quả mới.
