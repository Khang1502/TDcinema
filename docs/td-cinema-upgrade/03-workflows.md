# Luồng nghiệp vụ hiện tại

## Online: vé và đồ đi kèm

```mermaid
flowchart LR
    A[Chọn suất và ghế] --> B[Giữ ghế trong cache 10 phút]
    B --> C[Chọn đồ và ưu đãi]
    C --> D[Chọn thanh toán demo]
    D --> E{Server kiểm lại suất, ghế, giá, ưu đãi}
    E -- Hợp lệ --> F[Transaction: Order + vé + đồ + payment + invoice + Stars]
    E -- Lỗi --> G[Rollback, hiển thị lý do]
    F --> H[Một QR và biên nhận]
```

Làm mới URL demo sau commit tìm lại order theo khóa idempotency, không ghi thêm vé/điểm. Bất kỳ phương thức online đang bật nào cũng chỉ chạy mô phỏng nội bộ.

## Quầy: vé, đồ độc lập và kết hợp

1. Thu ngân mở ca tại rạp được phân công, nhập tiền đầu ca. Admin chọn rạp khi mở ca.
2. Với vé: chọn phim đang chiếu, suất còn mở, ghế, khách vãng lai/thành viên, ưu đãi và đồ tùy chọn. Với đồ độc lập: chọn sản phẩm và số lượng. Hai form hiện còn riêng.
3. Nhập tiền khách đưa. Server khóa ca, xác minh giá, hold, tồn tại sản phẩm và số tiền; tạo một order, payment tiền mặt và QR trong transaction. Tiền thối không được cộng doanh thu.
4. Xem vé/đơn đồ để đối chiếu tiền đưa, tiền thối. Khi đóng ca, nhập tiền đếm thực tế; chênh lệch cần giải trình.

## Phục vụ

- Vé: mở lượt đặt bằng mã chung, chọn ghế hoặc toàn bộ ghế còn chờ; ghi `ticket_checkins` từng ghế. Vé đã dùng không được dùng lại.
- Bắp nước: mở đơn cùng QR; với combo mới, xem snapshot thành phần và giao riêng từng thành phần theo số lượng hoặc giao toàn bộ còn lại. Với món/đơn cũ không có snapshot, giao theo số phần. Mỗi lần ghi `food_fulfillments`; danh sách báo đang giao thành phần ngay cả khi chưa đủ một combo.
- Lỗi/quét sai: server không cập nhật một phần khi một điều kiện không hợp lệ. Nhật ký quét thất bại và UI camera vẫn chưa có.

## Hoàn vé tiền mặt

```mermaid
flowchart LR
    A[Staff/Manager nhập lý do] --> B[Yêu cầu pending]
    B --> C{Manager/Admin đúng rạp duyệt trước giờ chiếu}
    C -- Không đủ điều kiện --> D[Giữ vé và payment]
    C -- Hợp lệ và có ca --> E[Hủy vé, ghi khoản hoàn, trừ Stars]
    E --> F[Báo cáo ghi âm ngày duyệt, ca trừ tiền hoàn]
```

Vé quá hạn không tự đi vào luồng hoàn. Hoàn sản phẩm, cả lượt đặt và hủy suất cần luồng riêng trước nghiệm thu.
