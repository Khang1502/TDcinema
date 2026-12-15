# Kiểm kê hiện trạng TD Cinema (18/11/2026)

## Phạm vi và bằng chứng

- Mã nguồn: Laravel 12, Blade, Vite, MySQL trong `.env` tại `127.0.0.1:3308`; bộ test PHPUnit dùng SQLite in-memory.
- Baseline trước thay đổi: `php artisan test` đạt 339 test, 3.547 assertion. Đây chỉ là bằng chứng hồi quy hiện tại, không chứng minh đủ các nghiệp vụ mới.
- `php artisan migrate:status` không kết nối được MySQL trong `.env`; dịch vụ `wampmysqld64` đang dừng. Chưa chạy migration hoặc sửa dữ liệu trên DB thật. Đã khởi tạo MySQL test độc lập ở cổng 3309, chỉ dùng để kiểm migration và test; đây không phải bản sao dữ liệu thật.
- 209 route, trong đó 156 route dưới `/admin`. Có 57 migration, 57 file test, 148 file Blade/view.

## Đã có và có thể kế thừa

| Mảng | Hiện trạng xác minh trong code |
| --- | --- |
| Tài khoản | `users.role`, `users.cinema_id`, `admin_permissions`, `status`, `is_active`; đăng nhập kiểm tra active; route Customer có `role:customer`. |
| Bán vé | POS hỗ trợ chọn nhiều ghế, bắp nước kèm vé, khách vãng lai/thành viên; có `sale_token` chống gửi trùng một phần. |
| Bắp nước | Đơn online hoặc tại quầy; `food_order_items.fulfilled_quantity`; giao từng dòng hàng hoặc toàn bộ, có khóa hàng trong transaction. Đã thêm ledger `food_fulfillments` cho các lượt giao mới. |
| Ghế | Online dùng cache hold 10 phút; POS kiểm tra hold online; migration mới thay unique cố định bằng unique cho vé còn chiếm ghế để bán lại ghế hủy. |
| Khuyến mãi và thành viên | Có service ưu đãi, tích điểm theo invoice, kiểm tra trong transaction; test hiện có cho rollback. |
| Quá hạn | `TicketExpiryService` chuyển vé chưa dùng sang cancelled và giữ payment paid; không tự hoàn tiền. |

## Sai hoặc thiếu so với yêu cầu mới

| Mức | Phát hiện và bằng chứng | Tác động |
| --- | --- | --- |
| Nghiêm trọng | `AdminAccess::allows` trước đây tin `admin_permissions` cả khi `role=customer`. | Customer có dữ liệu quyền cũ có thể vào admin. Đã sửa và có test đỏ → xanh. |
| Nghiêm trọng | Route công khai và Customer không kiểm tra trạng thái tài khoản sau đăng nhập. | Tài khoản bị khóa vẫn giữ phiên. Đã thêm middleware và test đỏ → xanh. |
| Nghiêm trọng | `FakePaymentController::return` trước đây nhận `resultCode=0` từ query string nếu session đang pending. | Có thể tự nhận thanh toán mô phỏng mà không qua đường dẫn do server tạo. Đã dùng chữ ký URL có hạn và test đỏ → xanh. |
| Nghiêm trọng | `TicketController::checkinBooking` trước đây cập nhật mọi ghế confirmed/paid trong cùng lượt. | Đã thay bằng chọn ghế rõ ràng hoặc nút check-in tất cả riêng; có `ticket_checkins` ghi actor/thời gian. Chưa kiểm race hai nhân viên trên MySQL. |
| Nghiêm trọng | `tickets` trước đây unique cố định `(showtime_id, seat_id)`, kể cả vé cancelled. | Đã thêm `active_claim` nullable và unique `(showtime_id, seat_id, active_claim)`; test SQLite/MySQL xác nhận giữ vé hủy và bán lại, đồng thời chặn hai vé còn hiệu lực. |
| Cao | POS vé và POS bắp nước vẫn là hai controller/giỏ; trước đây ticket có mã `POS-...`, food có `F<id>`. | Ghi mới hiện tạo `orders` và token QR chung cho vé + bắp nước hoặc chỉ bắp nước. Giao diện/giỏ POS thống nhất chưa hoàn tất. |
| Cao | Online cũ có `WEB-...` cho vé nhưng food có pickup code riêng; payment online chia trên vé và có thể chứa tiền combo. | Luồng mới tạo một order/QR; backfill có đối soát và lưu mã cũ để tra cứu. Chưa áp lên dữ liệu thật. |
| Cao | `momoPayment` trước đây còn nhánh gọi gateway HTTP thật. | Đã xóa nhánh này; mọi phương thức online hiện đi qua mô phỏng nội bộ và test không phát sinh HTTP outbound. |
| Cao | Các truy vấn vận hành trước đây chưa áp phạm vi `cinema_id` của Staff/Manager. | Đã áp scope cho vé và bắp nước (danh sách, chi tiết, thao tác, POS suất). Thanh toán, báo cáo, suất chiếu/ghế và các API còn cần audit tiếp. |
| Cao | Combo trước đây chỉ lưu `food_item_id`, số lượng, giá. | Đã thêm snapshot tên sản phẩm/thành phần lúc bán và tiến độ giao từng thành phần. Đơn cũ không được suy diễn thành phần từ menu hiện tại. |
| Cao | Không có ca thu ngân, tiền khách đưa/tiền thối, luồng hoàn tiền có nguyên nhân/phê duyệt. | Đã thêm ca thu ngân, ghi tiền khách đưa/thối trên order và yêu cầu hoàn vé có duyệt, lý do, người thực hiện, điều chỉnh Stars. Hoàn bắp nước và ngoại lệ hủy suất vẫn thiếu. |
| Nghiêm trọng | Hai controller sửa phòng xóa toàn bộ ghế rồi tạo lại; FK vé → ghế dùng cascade. | Đã đồng bộ ghế theo vị trí giữ ID, chặn giảm sức chứa khi ghế còn vé/hold, đổi FK ghế/suất sang RESTRICT. Test SQLite và MySQL. |
| Cao | FK dòng bắp nước → sản phẩm/đơn trước đây dùng CASCADE. | Đã đổi sang RESTRICT để xóa parent không làm mất dòng đã bán; test SQLite và MySQL. SQL có quyền xóa dòng trực tiếp vẫn cần kiểm soát bằng phân quyền DB. |
| Trung bình | Reload URL xác nhận thanh toán trước đây trả 403 sau khi hold được xóa. | Đã lưu receipt đã commit trong session; cùng URL ký hợp lệ mở lại biên nhận, không tạo thêm vé/điểm. Lưu lâu dài qua tài khoản/order vẫn cần làm. |

## Rủi ro migration

1. Không chạy `migrate:fresh`, xóa vé hoặc reset database. Chụp bản sao DB và kiểm tra số bản ghi/tổng thanh toán trước và sau.
2. Gom vé cũ theo cặp `(showtime_id, qr_code)` khi mã có thật; vé không mã cần khóa riêng. Không gom chỉ theo mã vì cùng mã có thể xuất hiện nhiều suất.
3. Food order gắn `ticket_id` phải theo order của vé đó; food độc lập thành order riêng. Payment online hiện có thể đã chứa tiền combo trên các vé, nên `orders.total_amount` phải lấy từ invoice hoặc một nguồn duy nhất, không cộng thêm food order một lần nữa.
4. Mã `F<id>` cũ chỉ là mã tra cứu, không được dùng làm bí mật xác thực QR mới. Legacy cần cấp token ngẫu nhiên và lưu mapping; giữ nguyên mã lịch sử để tra cứu.
5. MySQL chưa sẵn sàng; tất cả thay đổi schema phải được xác minh trên bản sao DB MySQL trước khi chạy với dữ liệu thật.

## Quyết định kỹ thuật đã chốt

- Dùng `users` và 4 vai trò hiện có; không thêm bảng nhân viên/quyền mới.
- Thêm order làm nguồn chung cho checkout, POS, QR và doanh thu; ticket/food vẫn là các dòng nghiệp vụ riêng.
- Mọi check-in/giao đồ và hoàn tiền đi qua transaction, khóa bản ghi và append-only ledger; không xóa lịch sử.
- Thanh toán online chỉ mô phỏng, không nhận kết quả từ query string trần.
- Duy trì nhận diện cam, font tiếng Việt và kiến trúc Laravel hiện tại; thiết kế giao diện dựa trên inventory/test thực tế.
