# Tách điểm xét hạng khỏi số dư Stars

## Mục tiêu

Giữ nguyên số dư và lịch sử Stars hiện có, thêm chỉ số xét hạng độc lập để việc dùng Stars về sau không tự hạ hạng. Không chạy migration trên MySQL nguồn khi chưa có backup nhất quán và QA clone.

## Quy tắc

1. `users.points` là số dư Stars khả dụng; `users.tier_points` là điểm xét hạng. Dữ liệu cũ khởi tạo `tier_points = points` để giữ nguyên hạng hiện tại; không suy đoán điểm từ giao dịch thiếu chứng từ.
2. Đơn thanh toán hợp lệ cộng cả hai chỉ số; tiền hoàn hợp lệ thu hồi cả hai theo phần hoàn, có snapshot riêng trên invoice/refund. Điều chỉnh thủ công hiện có thay đổi cả hai để giữ hành vi cũ, ghi ledger như trước.
3. Giảm số dư Stars để đổi quà/vé về sau chỉ giảm `points`. Cấp hạng, ưu đãi hạng và quà theo hạng đọc `tier_points`.
4. Giao diện thành viên phân biệt số dư Stars và điểm xét hạng. Dữ liệu cũ chưa có cột vẫn cần đọc an toàn cho đến khi migration được áp dụng.

## Triển khai

- [x] Viết test cho hạng/ưu đãi khi số dư Stars khác điểm xét hạng, cộng điểm và hoàn tiền.
- [x] Thêm migration bảo toàn dữ liệu, không chạy trên nguồn; cập nhật model/service và các điểm đọc quyền lợi.
- [x] Sửa giao diện thành viên và quản trị để hiển thị rõ hai chỉ số.
- [x] Chạy lại full SQLite sau các sửa cuối, Blade cache, lint, diff check; cập nhật tài liệu và giới hạn MySQL QA.

## Rủi ro cần kiểm

- Dữ liệu thật có thể có điều chỉnh thủ công và hoàn tiền lịch sử; chỉ số mới giữ hạng hiện tại, không khôi phục lịch sử không đủ chứng từ.
- Migration ghi `users`/`refund_requests`; chỉ chạy trên QA clone sau backup, sau đó đối soát phân bố hạng trước/sau.
