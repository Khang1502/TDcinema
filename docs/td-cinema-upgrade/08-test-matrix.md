# Ma trận kiểm thử TD Cinema

Kết quả cập nhật theo từng lần chạy. Các test dùng SQLite in-memory và MySQL **thử nghiệm riêng** ở `127.0.0.1:3309`, không phải database người dùng tại `3308`.

| Mảng | Test chính | Bằng chứng hiện có | Giới hạn |
| --- | --- | --- | --- |
| Tài khoản bị khóa, quyền Customer | `BlockedAccountSessionTest`, `AdminPermissionsTest` | Feature test qua middleware và route admin. | Chưa kiểm mọi route bằng browser. |
| Demo payment/idempotency | `PromotionCheckoutTest`, `MembershipProgramTest` | Tự tạo return URL bị từ chối; gửi lại cùng khóa không nhân đôi vé/Stars. | Chưa đo race đồng thời MySQL. |
| Ghế hủy bán lại | `SeatResaleAfterCancellationTest` | Unique active claim và lịch sử vé cũ trong SQLite/MySQL. | Cần kiểm trực tiếp trên clone dữ liệu cũ. |
| POS, thu tiền và ca | `CounterSalesTest`, `CashierShiftTest` | Thiếu tiền bị chặn; tiền thối tách doanh thu; đóng ca có giải trình; SQLite/MySQL. | Chưa có POS chung một màn hình. |
| Một QR, vé và đồ | `CounterSalesTest`, `OrderBackfillTest` | Một order cho vé + đồ; backfill idempotent trên test fixture và clone dữ liệu cũ. | Clone còn sai lệch tiền và bản ghi mồ côi; chưa áp trên nguồn thật. |
| Check-in ghế, giao đồ | `AdminTicketCheckinTest`, `CounterSalesTest`, `FoodComponentCatalogTest` | Từng ghế/dòng/thành phần combo, snapshot khi sửa menu, actor/thời gian, chống thao tác lặp; SQLite/MySQL. | Chưa test hai nhân viên đồng thời. |
| Hoàn tiền và Stars | `RefundWorkflowTest`, `AdminRevenueReportTest` | Yêu cầu, duyệt, tiền hoàn theo ngày duyệt, ca trừ tiền, Stars/debt đúng một lần; SQLite/MySQL. | Chưa có hoàn đồ, hủy suất, điều chỉnh ngoại lệ. |
| Phạm vi rạp | `AdminTicketCheckinTest`, `CounterSalesTest`, `AdminPaymentManagementTest`, `AdminRevenueReportTest`, `AssignedCinema*Test` | Không xem/thao tác vé, đồ, payment, báo cáo, suất chiếu, phòng và ghế rạp khác. | Cần audit controller nội dung và API khác. |
| Bảo vệ lịch sử | `RoomHistoryProtectionTest` | Sửa phòng giữ ID; chặn giảm ghế có vé/hold; FK RESTRICT; SQLite/MySQL. | Cần audit các API layout còn lại. |
| Bảo vệ đơn bắp nước | `FoodHistoryProtectionTest` | FK RESTRICT chặn xóa sản phẩm đã bán và đơn có dòng hàng; SQLite/MySQL. | SQL có quyền DELETE vẫn xóa được dòng trực tiếp; cần audit các FK và quyền DB còn lại. |

## Lần kiểm tra gần nhất trước khi viết tài liệu

- `php artisan test --compact`: 384 passed, 3.940 assertions sau bổ sung test dashboard đọc schema legacy, so sánh tiền backfill và thay đổi engine migration.
- `npm.cmd run build`: build Vite thành công. Có cảnh báo dữ liệu Browserslist cũ; không ảnh hưởng kết quả build nhưng chưa kiểm tương thích trình duyệt.
- Migration `000000`–`000012` đã chạy trên clone dữ liệu cũ cổng 3309. Nhóm MySQL gần nhất `RoomHistoryProtectionTest`, `FoodHistoryProtectionTest`, `CounterSalesTest`, `OrderBackfillTest`: 36 passed, 403 assertions. Bản QA mới với session MyISAM chạy hết migration và năm bảng có quan hệ mới là InnoDB.
- `git diff --check`: không có lỗi whitespace; có cảnh báo chuyển dòng CRLF/LF ở một file PHP.

## Kiểm thử bắt buộc còn mở

1. MySQL race: hai checkout cùng ghế; hai check-in cùng ghế; hai lượt giao cùng dòng hàng.
2. Đối soát chín lượt chênh lệch tiền, bốn payment và hai invoice mồ côi, năm vé thiếu ghế và 36 ghế thiếu phòng trên clone; chuẩn bị backup nhất quán khi dừng ghi.
3. Playwright: đăng nhập, online checkout demo, POS tablet, scan/check-in mobile, form lỗi và hoàn tiền; keyboard/focus/contrast/responsive.
4. Bổ sung test cho hoàn phần đồ chưa giao, hủy cả đơn/suất và các API vận hành còn lại theo rạp.
