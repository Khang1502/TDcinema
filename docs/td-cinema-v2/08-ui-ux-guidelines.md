# Hướng dẫn UI/UX tạm thời

Giữ nhận diện TD Cinema hiện có. Các thay đổi giao diện phải thể hiện trạng thái nghiệp vụ thật từ backend, dùng cùng tên/trạng thái giữa khách hàng và admin.

- Hiển thị rõ giá gốc, ưu đãi, tiền cuối, phương thức và trạng thái nhận tiền; không phát hành vé từ trạng thái demo như giao dịch thật.
- Ở POS, ưu tiên rạp đang trực, thao tác chọn suất/ghế/combo ít bước và có phản hồi khi dữ liệu thay đổi.
- Vé và bắp nước có QR/tên/mã dự phòng phân biệt; màn hình nhỏ không tràn ngang, thao tác check-in/giao đồ có mục tiêu bấm đủ lớn.
- Form có nhãn, lỗi gần trường, focus và điều khiển bàn phím; loading/empty/error/success không mâu thuẫn trạng thái server.
- Kiểm tra thực tế ở desktop và mobile trước khi đánh dấu UI-01 VERIFIED. Chưa làm audit toàn bộ trang trong nhóm DB-01.
