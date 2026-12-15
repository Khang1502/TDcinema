# TDCinema 2.0 — kế hoạch triển khai

> **Trạng thái 04/12/2026:** Đang audit và triển khai theo nhóm nhỏ. Tài liệu này không xác nhận hệ thống đã sẵn sàng production.

**Mục tiêu:** Bảo toàn dữ liệu lịch sử, xác minh và sửa các lỗi tiền, vé, quyền và vận hành; tiếp tục nâng cấp mà không viết lại Laravel/Blade.

**Nền tảng:** Laravel 12, PHP 8.4, MySQL cho ứng dụng, SQLite `:memory:` cho PHPUnit, JavaScript/Vite.

**Nguồn yêu cầu:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`; đối chiếu với `docs/td-cinema-upgrade/` và mã nguồn hiện tại.

## Quy tắc an toàn

- Giữ nguyên working tree chưa commit. Không push/deploy, không sửa dữ liệu thật, không chạy migration trên `tdcinema` nếu chưa có backup nhất quán và clone nghiệm thu.
- Mọi truy vấn đối soát trên nguồn là chỉ đọc. PHPUnit dùng SQLite bộ nhớ theo `phpunit.xml`; không chạy `RefreshDatabase` trên MySQL nguồn hoặc clone.
- Không tự tạo dữ liệu thay thế cho bản ghi mồ côi, không sửa số tiền thiếu chứng từ.
- Không công bố `VERIFIED` nếu chưa có kết quả kiểm thử đúng môi trường.

## Thứ tự công việc

| Mã | Ưu tiên | Đầu ra kiểm tra được | Trạng thái |
| --- | --- | --- | --- |
| DB-01 | P0 | Báo cáo đối soát chỉ đọc cho tiền và tham chiếu; có lệnh chạy lại, phân biệt invoice lệch với invoice chưa có payment `paid` | VERIFIED trong phạm vi báo cáo/SQLite/MySQL chỉ đọc sau review |
| DB-02 | P0 | Backup nguồn nhất quán, restore clone và so sánh checksum/số lượng/mã lịch sử trước mọi migration hoặc sửa dữ liệu | BLOCKED: cần cửa sổ dừng ghi và bản sao nhất quán |
| BK-01 | P0 | Kiểm chứng chống bán trùng ghế Website/POS trên MySQL bằng các tác vụ đồng thời | IN_PROGRESS: đã kiểm tuần tự SQLite, còn MySQL QA race test |
| RBAC-01 | P0 | Kiểm tra phạm vi rạp và quyền đọc/ghi vé, tiền, hoàn tiền | IN_PROGRESS: dashboard và lịch sử payment đã sửa, còn các route khác |
| PAY-01 | P0 | Tách rõ cổng demo/sandbox/production, chặn phát hành vé khi chưa xác thực giao dịch | IN_PROGRESS: fail-closed luồng demo ở production; adapter thật chưa có |
| REF-01 | P0 | Phân biệt duyệt hoàn với tiền đã hoàn, đối soát giới hạn hoàn từng phần | IN_PROGRESS: tách duyệt/chi đã kiểm SQLite; còn phân bổ capture dùng chung, food refund, hủy suất có vé và MySQL QA |
| REP-01 | P0 | Đối chiếu dashboard/CSV với payment, refund và order nguồn | IN_PROGRESS: dashboard/XLSX đã trừ refund có chứng từ và gồm bắp nước độc lập; còn MySQL nguồn và các giao dịch mồ côi |
| BK-02 | P1 | Phân biệt vé đã trả tiền nhưng không đến với vé hủy, giữ tương thích dữ liệu cũ | IMPLEMENTED trên SQLite; migration MySQL nguồn chưa chạy |
| POS-01 | P1 | Một giỏ bán vé, bắp nước và combo có giá backend thống nhất | TODO |
| INV-01 | P1 | Định nghĩa kho và kiểm tra tồn theo giao dịch đồng thời | TODO |
| UI-01 | P2 | Kiểm tra và chỉnh luồng khách hàng/quản trị ở desktop và mobile | TODO |

Các phân hệ phim, suất, giá, thành viên, khuyến mãi, nội dung, thông báo, hiệu năng và các mục còn lại trong master prompt được đưa vào `03-feature-gap-analysis.md` sau khi kiểm kê; không tự gắn nhãn hoàn thành theo tài liệu cũ.

## Nhóm hiện tại: DB-01

**Kiến trúc:** `DataReconciliationService` chỉ đọc trong một transaction snapshot, tổng tiền bằng số nguyên xu; `cinema:reconcile` xuất JSON để so sánh giữa nguồn và clone. MySQL phải dùng isolation `REPEATABLE READ` hoặc `SERIALIZABLE`. Không dùng model event hoặc backfill khi chạy báo cáo.

**Files:** `app/Services/DataReconciliationService.php`, `app/Support/MoneyAmount.php`, `routes/console.php`, `tests/Feature/DataReconciliationTest.php`, tài liệu `01`, `06`, `09`, `10`, `13`–`15`.

- [x] Viết test cho invoice lệch tiền đã thu, invoice chưa có payment `paid`, chênh đúng 0,01 đ, tham chiếu thiếu và tính chỉ đọc.
- [x] Chạy test để quan sát lỗi trước khi triển khai.
- [x] Xây dựng chuyển đổi decimal-string ↔ số xu và báo cáo chỉ đọc.
- [x] Thêm lệnh CLI JSON, chạy lại test SQLite và thử truy vấn trên MySQL nguồn chỉ đọc.
- [x] Đối chiếu kết quả với báo cáo clone cũ, ghi các khác biệt và phần cần chứng từ.
- [x] Review diff, cập nhật tiến độ và handoff.

**Tiêu chí nghiệm thu:** Lệnh không có thao tác ghi, tổng tiền giữ đủ 2 chữ số thập phân, phân biệt invoice không có payment đã thu khỏi chênh lệch thực, ID mồ côi được báo riêng, không tiết lộ dữ liệu cá nhân.

## Trọng tâm review

1. Invoice có payment chưa `paid` không bị gán là lệch tiền đã thu.
2. Chênh đúng 1 xu được báo theo ngưỡng cũ nhưng không tính là lỗi cần sửa tự động.
3. Tổng tiền không qua `float` trong PHP.
4. Báo cáo vẫn chạy lại được và không sửa bất kỳ bảng nào.
5. Dữ liệu có nhiều payment/invoice trên một order không nhân bản tổng qua JOIN.
