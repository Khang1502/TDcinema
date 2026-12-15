# Kiểm kê màn hình và mức hoàn thiện

Ngày 18/11/2026. Trạng thái **có** nghĩa route/view hoạt động trong feature test; **cần QA** nghĩa chưa kiểm bằng trình duyệt thật.

| Luồng | Route chính | Dữ liệu và thao tác đã có | Việc còn lại |
| --- | --- | --- | --- |
| Đặt vé online | Trang phim → đặt ghế → `/booking/payment` | Hold, đồ kèm vé, demo payment, một order/QR, idempotency, snapshot combo. | Mobile/browser QA và luồng lỗi. |
| Mã của khách | Tài khoản/vé của tôi | QR chung, ghế và mã nhận đồ. | Kiểm QR scan bằng thiết bị, nút in phiếu. |
| Bán vé quầy | `/admin/tickets/create` | Phim/suất/ghế, thành viên, combo, tiền đưa/thối, ca mở. | Gộp với bán đồ thành một giỏ/ba chế độ; tablet QA. |
| Bán đồ quầy | `/admin/food-orders/create` | Số lượng, thu tiền mặt, ca mở, một order/QR. | Thành viên/ưu đãi và giỏ POS chung. |
| Quản lý vé | `/admin/tickets`, `/admin/tickets/{id}` | Lọc, chi tiết phim/ghế/đồ, check-in từng ghế, yêu cầu/duyệt hoàn. | Tìm theo QR, camera scan, hủy cả lượt. |
| Quản lý bắp nước | `/admin/food-orders`, `/admin/food-orders/{id}` | Online + quầy, giao từng dòng/thành phần combo hoặc cả đơn, lịch sử giao và tìm theo tên món lúc bán; chi tiết đã smoke test ở mobile 390px. | Xử lý hoàn đồ, QA các cỡ màn còn lại. |
| Lịch sử thanh toán | `/admin/payments` | Lọc rạp, tra cứu, CSV; manager/staff theo rạp; đơn food-only hiện sản phẩm/mã/rạp, khoản hoàn duyệt hiện ở tổng quan và chi tiết. | Đối soát CSV khoản hoàn theo ngày duyệt và browser QA. |
| Doanh thu & báo cáo | `/admin/reports` | Vé, đồ độc lập, ngày duyệt hoàn, phạm vi rạp, XLSX. | Đối soát dữ liệu thật và toàn bộ ngoại lệ hoàn đồ/ca. |
| Ca thu ngân | `/admin/cashier-shifts` | Mở/đóng ca, số dự kiến/thực đếm/chênh lệch/giải trình, lịch sử. | Browser QA, in bảng giao ca, đối soát thu theo ngày. |
| Rạp/phòng/ghế | `/admin/cinemas`, `/admin/rooms`, `/admin/seats` | Sửa số ghế giữ ID; FK chặn mất vé; phòng có lịch sử chuyển inactive; thao tác Staff/Manager theo rạp. | Audit custom layout và các API liên quan. |
| Quản trị nội dung | Phim, suất, banner, bài, ưu đãi, phương thức | Các route/view cũ còn hoạt động trong suite. | Rà soát quyền từng màn, responsive và guideline. |

Chưa có danh sách order gốc riêng, chi tiết order gộp, lịch sử quét thất bại, màn hoàn đồ và màn in phiếu riêng. Những mục này không được tính là đã hoàn thiện.
