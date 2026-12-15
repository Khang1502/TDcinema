# Changelog TDCinema 2.0

## 04/12/2026 — nhóm DB-01

- Thêm `DataReconciliationService` và lệnh `php artisan cinema:reconcile` (`--json`) chỉ đọc, liệt kê số dòng, tổng tiền theo xu, tham chiếu thiếu, invoice lệch tiền và invoice chưa có khoản `paid`.
- Thêm `MoneyAmount` chuyển decimal-string ↔ số nguyên xu, không dùng phép tính `float` trong PHP cho báo cáo.
- Chuyển phép tính tiền của `OrderBackfillService` sang số nguyên xu; so tổng payment trước/sau chính xác đến xu và giữ ngưỡng 1 xu cho thống kê mismatch invoice lịch sử.
- Thêm `DataReconciliationTest`, mở rộng `OrderBackfillTest` cho kết quả tiền chính xác.
- Sau review, bọc báo cáo trong transaction snapshot, yêu cầu isolation phù hợp trên MySQL; làm rõ dry-run backfill chỉ kiểm đếm, không dự báo mismatch; xử lý biên `PHP_INT_MIN` khi định dạng số xu.
- Tạo bộ tài liệu `docs/td-cinema-v2/` với trạng thái xác minh và handoff; không xóa tài liệu `docs/td-cinema-upgrade/`.

**Không có migration mới, không chạy backfill ghi dữ liệu, không sửa giao dịch hiện hữu.**

## 04/12/2026 — nhóm PAY-01, lớp bảo vệ demo

- Thêm cấu hình `payments.demo_enabled`; production luôn khóa demo dù cấu hình bật. Checkout ẩn phương thức online mô phỏng và signed return còn chờ không thể ghi vé/payment.
- Test khóa demo và production override đạt trên SQLite. Cổng thanh toán thật chưa tích hợp.
- Chỉ Super admin được đổi hoặc bật tài khoản VietQR chung tại quầy; manager không thấy form đổi tài khoản trong bán vé.
- Ca thu ngân tính đơn và hoàn tiền bằng số nguyên xu; đóng ca lưu số tiền kỳ vọng/chênh lệch dạng decimal.
- Dashboard thẻ, biểu đồ và xếp hạng theo phim/rạp/phương thức trừ refund có chứng từ; ngày chỉ có hoàn tiền hiện cột âm. XLSX trừ refund và dùng ngày tạo khi `paid_at` thiếu.
- Theo review, demo phải được bật rõ bằng `PAYMENT_DEMO_ENABLED=true` và chỉ chạy trong `local`/`testing`; môi trường không nhận diện như `prod` cũng bị khóa. Dashboard thẻ/biểu đồ/rạp/phương thức đã cộng bắp nước bán riêng để khớp tổng XLSX và báo cáo trên dữ liệu SQLite.

## 04/12/2026 — nhóm REF-01, triển khai trên SQLite

- Thêm migration chứng cứ hoàn tiền `settled_at`, `settled_by`, `settlement_reference` và chặn rollback khi đã có dòng `succeeded`.
- Duyệt yêu cầu chỉ hủy vé; người có quyền xác nhận đã chi bằng mã biên nhận hoặc tham chiếu. Hoàn tiền mặt yêu cầu ca đang mở tại đúng rạp.
- Báo cáo/két/lịch sử chỉ cộng trừ khoản `succeeded` đủ chứng cứ. Kiểm vé, đơn và payment cùng giao dịch; chặn vé nhiều lần thu cần đối soát.
- Test SQLite 424 bài/4.385 assertion; frontend build đạt. Chưa chạy migration hoặc MySQL QA trên dữ liệu nguồn.

## 04/12/2026 — nhóm RBAC-01, đang triển khai

- Giới hạn dashboard và XLSX dashboard theo rạp được phân công; từ chối bộ lọc rạp khác và tài khoản vận hành chưa có rạp.
- Giới hạn lịch sử thanh toán cũ cho bắp nước theo rạp người bán; ngăn payment không liên kết hiển thị giao dịch khác như payment liên quan.
- Bổ sung test tái hiện lỗi trước khi sửa, cập nhật fixture quyền để nhân viên/quản lý có rạp phân công hợp lệ.
- Không thay đổi dữ liệu nguồn hoặc migration.
