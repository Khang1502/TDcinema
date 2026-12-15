# Quy tắc nghiệp vụ TD Cinema

Ngày rà soát: 18/11/2026. Dấu **đã có** chỉ chức năng đã có code và test; mục **còn thiếu** chưa được xem là nghiệm thu.

## Vai trò và phạm vi

- Tài khoản dùng một vai trò trong `customer`, `staff`, `manager`, `admin`. Tài khoản bị khóa, ngưng hoạt động hoặc xóa mềm bị kết thúc phiên ở request kế tiếp. Customer không được dùng quyền admin cũ còn lưu trên tài khoản.
- Staff/Manager phải có `cinema_id`; danh sách và thao tác vé, bắp nước, lịch sử thanh toán, báo cáo, suất chiếu, phòng và ghế được lọc theo rạp. **Còn thiếu:** audit phạm vi cho các API và controller nội dung khác.

## Đặt vé, thanh toán và POS

- Mỗi lần mua thành công có một `orders` và một QR ngẫu nhiên. Vé từng ghế, dòng đồ, payment và invoice vẫn có ID riêng để truy vết. Mã cũ được giữ để tra cứu sau backfill.
- Một cặp suất/ghế chỉ có một vé còn hiệu lực. Ghế của vé đã hủy có thể bán lại, lịch sử vé cũ vẫn tồn tại. Hold online có hạn 10 phút; POS từ chối ghế đang được giữ. Giá ghế, đồ và ưu đãi được kiểm tra lại trên server khi xác nhận.
- Tất cả phương thức online hiện là mô phỏng nội bộ, không dùng khóa hay gọi cổng thật. URL xác nhận demo được ký và có hạn. Gửi lại cùng khóa idempotency trả về order đã tạo.
- Bán tại quầy cần ca thu ngân đang mở, nhập tiền khách đưa đủ số phải trả. `total_amount` và payment lưu số phải trả; `cash_received` và `cash_change` lưu số đưa/thối riêng. Ca đóng ghi số dự kiến, thực đếm, chênh lệch và giải trình bắt buộc khi chênh lệch.
- Combo mới lưu tên sản phẩm và cấu hình thành phần tại lúc bán. Sửa tên hoặc thành phần trong menu không thay đổi đơn đã bán.
- **Còn thiếu:** POS một màn hình với ba chế độ vé, đồ, kết hợp.

## Check-in và nhận bắp nước

- Vé trong một lượt đặt dùng cùng QR; nhân viên chọn ghế cần vào hoặc chọn toàn bộ ghế còn lại. Mỗi ghế chỉ check-in thành công một lần và ghi người, thời gian, cách chọn.
- Đồ có thể giao theo dòng hàng từng phần hoặc toàn bộ còn lại. Combo có cấu hình thành phần được giao từng bắp/nước hoặc toàn bộ; chỉ tính một combo hoàn tất khi mọi thành phần tương ứng đã giao. Tổng từng thành phần không vượt số lượng đặt; mỗi lượt giao ghi số lượng, nhân viên, thời gian và rạp. Đơn cũ không có snapshot vẫn giao theo số combo.
- Vé chưa dùng khi suất đã kết thúc chuyển sang hủy với lý do `Vé quá hạn`; khoản thu đã thanh toán giữ nguyên và không tự hoàn.
- **Còn thiếu:** cửa sổ nhận khách trước giờ chiếu, scan QR bằng thiết bị, nhật ký quét thất bại, hoàn tác sai có duyệt.

## Hủy, hoàn, Stars và lịch sử

- Vé đã trả tiền trước giờ chiếu tạo yêu cầu hoàn có lý do. Staff gửi; Manager/Admin đúng rạp duyệt. Chỉ khi duyệt mới hủy vé, giải phóng ghế và ghi khoản hoàn riêng. Payment thu ban đầu không bị sửa hay xóa. Hoàn tiền mặt phải gắn với ca của người duyệt.
- Khoản hoàn được ghi vào báo cáo theo ngày duyệt. Stars đã tích được trừ một lần; nếu số dư đã dùng, phần thiếu vào `points_debt` và được bù bởi lần tích sau. Tổng chi tiêu được giảm tương ứng.
- **Còn thiếu:** hoàn đồ chưa giao, combo giao một phần, hủy cả lượt/hoặc cả suất, ngoại lệ sau giờ chiếu, snapshot mức tích Stars ở thời điểm mua.

## Bảo toàn lịch sử rạp, phòng, ghế

- Cập nhật sức chứa không xóa/tạo lại ghế cũ; vị trí ngoài sức chứa chuyển inactive. Không giảm sức chứa nếu ghế ngoài phạm vi đã bán cho suất sắp tới hoặc còn hold online.
- Phòng có suất/vé được chuyển inactive khi yêu cầu xóa. FK vé → ghế/suất và suất → phòng/phim dùng RESTRICT để tránh xóa dây chuyền ở tầng DB.
- Phòng/rạp không có lịch sử có thể xóa sau khi dọn ghế không có vé.
- Sản phẩm bắp nước đã có dòng bán và đơn bắp nước có dòng hàng không thể xóa trực tiếp ở tầng DB; ngừng cung cấp sản phẩm đã bán thay vì xóa lịch sử.
