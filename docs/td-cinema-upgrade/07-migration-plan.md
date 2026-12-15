# Kế hoạch migration và đối soát dữ liệu thật

Ngày cập nhật 27/11/2026. **Chưa chạy các lệnh ghi dưới đây trên database thật.** `.env` trỏ MySQL `127.0.0.1:3308`; dịch vụ `wampmysqld64` đang dừng khi kiểm tra. MySQL `3309` là instance test độc lập, có cả bản restore từ dữ liệu thật để đối soát.

## Trình tự an toàn

1. Dừng checkout/POS/check-in trong thời gian chuyển dữ liệu để không có giao dịch mới chen vào. Ghi lại thời gian bắt đầu và người thực hiện.
2. Xác định đúng host, port, tên database và engine từng bảng. Bản nguồn có bảng MyISAM nên `mysqldump --single-transaction` **không bảo đảm ảnh chụp nhất quán khi đang có ghi**. Tạo backup khi đã dừng ghi hoặc khóa bảng phù hợp, kèm `--routines --triggers`; kiểm tra file không rỗng và thử restore vào **database clone**. Không lưu mật khẩu trong lệnh hoặc tài liệu.
3. Chụp đối soát trước migration: số `tickets`, `food_orders`, `food_order_items`, `payments`, `invoices`; số vé theo trạng thái; tổng `payments.amount` với `status=paid`; tổng invoice; số cặp suất/ghế có vé cancelled; số mã QR trùng giữa các suất. Lưu kết quả và bản backup cùng một phiên bản code.
4. Trên clone: chạy `php artisan migrate --force`, sau đó `php artisan cinema:backfill-orders --dry-run`. Chế độ dry-run hiện chỉ đếm bản ghi chưa liên kết và tổng paid, chưa mô phỏng ghép nhóm; phải chạy bản ghi thật trên **clone** để phát hiện mã khách/mã đồ/hóa đơn mơ hồ.
5. Trên clone: chạy `php artisan cinema:backfill-orders`. Service chạy trong transaction; nếu phát hiện nhiều người mua, nhiều invoice hoặc nhiều mã đồ trong một lượt, nó dừng với lỗi để đối soát thủ công. Không sửa trực tiếp dữ liệu thật để “ép” qua lỗi.
   `php artisan db:seed` mặc định chỉ thêm quyền lợi thành viên/ưu đãi còn thiếu, không tạo giao dịch mẫu và không xóa dữ liệu. Dữ liệu demo cần `TD_CINEMA_SEED_DEMO=1`, chỉ chạy local/testing trên database trống; không dùng cờ này trên clone dữ liệu thật.
6. Kiểm tra sau backfill: số vé/đồ/payment/invoice bằng trước; tổng paid bằng trước; `order_id` không còn null trừ orphan cần điều tra; QR mới trên vé/đồ bằng `orders.qr_token`; `legacy_*_code` giữ mã cũ; order total đối chiếu invoice/payment; chạy lại lệnh backfill phải tạo `0` order mới.
7. Chạy test nghiệp vụ trên **database MySQL test riêng** vì `RefreshDatabase` xóa dữ liệu; trên clone dữ liệu thật chỉ dùng truy vấn đối soát và thử luồng thủ công có kiểm soát. Kiểm trực tiếp đơn vé đơn lẻ, nhiều vé, chỉ đồ, vé kèm đồ, đơn đã giao một phần, vé đã hủy và payment refunded. Kiểm tra InnoDB cho bảng tham gia transaction. Chỉ khi các sai lệch được xác minh và xử lý mới áp cùng trình tự lên dữ liệu thật trong maintenance window.
8. Sau khi mở lại bán hàng, theo dõi mã lỗi checkout/check-in, order chưa liên kết và chênh lệch doanh thu. Giữ backup nguyên trạng theo chính sách lưu trữ của nhóm.

## Khôi phục khi có lỗi

- Trước khi mở lại bán hàng, nếu đối soát sai: dừng ứng dụng, khôi phục **toàn bộ** backup vào database sạch, dùng đúng phiên bản code trước migration. Không rollback riêng bảng `orders` trong khi bảng vé/payment đã ghi, và không dùng `migrate:fresh` trên dữ liệu thật.
- Sau khi đã có giao dịch mới: không restore đè lên database đang vận hành vì sẽ mất giao dịch sau mốc backup. Đóng POS/checkout, backup thêm trạng thái hiện tại, đối soát từng giao dịch rồi lập migration sửa dữ liệu có kiểm thử.
- Migration `active_claim` không rollback được nếu đã bán lại một ghế từng có vé hủy; migration `orders` cố ý chặn rollback khi đã có order. Khôi phục dữ liệu phải dùng bản backup nhất quán.

## Bằng chứng hiện có và cổng còn thiếu

- Backup ngày 19/11/2026 đã restore thành công vào `tdcinema_upgrade_clone_20261119` ở cổng 3309. Clone chạy hết migration `000000`–`000012`; các bảng mới `orders`, `ticket_checkins`, `food_fulfillments`, `refund_requests`, `cashier_shifts` là InnoDB ngay cả khi session MySQL mặc định MyISAM. `000010` đổi FK ghế/suất/phòng/phim sang RESTRICT khi dữ liệu cho phép; `000011` snapshot thành phần combo; `000012` đổi FK dòng bắp nước → đơn/sản phẩm sang RESTRICT.
- Trước và sau migrate/backfill trên clone: 132 vé, 35 đơn đồ ăn, 9 dòng đồ ăn, 138 payment, 42 invoice; tổng payment paid `55.325.200,03`, tổng invoice `50.459.450,00` không đổi. Backfill tạo 77 order; chạy lần hai tạo 0 order mới. Dashboard render được trên clone sau migration và trên bản restore legacy chưa migration sau bản sửa tương thích truy vấn.
- **Chưa đạt cổng dữ liệu:** bản restore mới `tdcinema_backfill_fixed_20261127` sau sửa so sánh tiền báo đúng 8 lượt có chênh lệch, khớp 8 order ID `6,7,8,16,26,51,54,57` cần đối chiếu chứng từ. Lượt thứ chín trước đó chỉ lệch 0,01 đ và bị số thực làm tròn sai khi so ngưỡng. Còn 4 payment ID `21,22,44,45` và 2 invoice ID `8,14` không gắn order do trỏ vé đã mất. Có 5 vé ID `1,2,50,51,78` trỏ ghế đã mất (seat ID `1,146,3999,3998,5444` theo từng vé) và 36 ghế trỏ phòng ID `14` đã mất. Chi tiết từng khoản trong `11-clone-reconciliation-2026-11-27.md`. Không tạo dữ liệu thay thế theo suy đoán.
- Sau sửa so sánh tiền và cập nhật engine, SQLite đạt 384 test/3.940 assertion và nhóm MySQL độc lập đạt 36 test/403 assertion. **Chưa có** backup nhất quán trong maintenance window, phương án xử lý sai lệch được duyệt hoặc lịch maintenance. Clone không phải bằng chứng để ghi ngay lên database thật.
- Đơn cũ thiếu snapshot tên/thành phần bắp nước phải được đánh dấu là dữ liệu legacy khi hiển thị. Không chép tên menu hiện tại vào cột “tên lúc bán” nếu không có chứng cứ. Tài khoản SQL vận hành cần hạn chế quyền DELETE trên bảng giao dịch; FK không bảo vệ khi xóa trực tiếp từng dòng.
