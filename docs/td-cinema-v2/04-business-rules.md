# Quy tắc nghiệp vụ và điểm cần chốt

## Đã thấy trong code

- `OrderBackfillService` liên kết vé/đồ/payment/invoice theo mã cũ, giữ `legacy_*_code` và chạy lại không tạo thêm order theo test hiện tại. Chưa dùng trên nguồn trong nhóm này.
- `TicketExpiryService` đang đánh dấu vé `pending` và `confirmed` quá giờ kết thúc thành `cancelled` với lý do `Vé quá hạn`.
- POS chuyển khoản chỉ tạo vé sau khi thu ngân đánh dấu đã kiểm tra tiền; mã VietQR tự nó không chứng minh đã nhận tiền.
- `cinema:reconcile` xem invoice không có payment `paid` là nhóm riêng; chênh không quá 1 xu được liệt kê riêng theo chính sách so sánh cũ.

## Cần quyết định trước thay đổi dữ liệu hoặc chính sách

1. Vé đã thanh toán nhưng khách không đến: tên trạng thái, thời điểm chốt, xử lý điểm và quyền hoàn tiền. Không tự chuyển lịch sử `cancelled` sang trạng thái khác.
2. Tám order lệch invoice/payment: cần chứng từ, phí, giảm giá, giao dịch hoàn và quy tắc làm tròn từng thời kỳ.
3. Invoice chưa có payment `paid`: xác định đang chờ, thất bại hay lỗi liên kết trước khi ghi nhận doanh thu.
4. Ghế/phòng bị mất: cần nguồn sơ đồ và lịch sử thật; không tạo placeholder đoán dữ liệu.
5. Điều kiện hoàn đồ, hủy suất, giá đặc biệt, tồn kho, điểm và ưu đãi cộng dồn: cần chính sách có hiệu lực và ghi snapshot tại giao dịch.
