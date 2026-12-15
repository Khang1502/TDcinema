# POS-01: Một màn hình bán vé và bắp nước

## Hiện trạng xác minh ngày 06/12/2026

- `admin.tickets.create` và `TicketController::store` đã bán vé cùng combo trong một `Order`, tách `Payment` vé/food và trừ kho trong transaction.
- `admin.food-orders.create` và `CounterFoodOrderController::store` bán bắp nước riêng, có `Order`/`Payment` và trừ kho; màn hình POS chung đã gọi backend này cho giỏ chỉ bắp nước.
- Ca thu ngân, giới hạn ghế/sản phẩm, idempotency và quyền chi nhánh đã có ở hai backend. Không được thay thế các kiểm tra này bằng JavaScript.

## Đích nghiệm thu

1. Một URL POS có ba giỏ: chỉ vé, chỉ bắp nước, vé cùng bắp nước. Chọn chế độ, sản phẩm, khách và thanh toán không buộc rời màn hình. Chế độ không cho thu cùng các trường ẩn không liên quan.
2. Cùng engine giá, ưu đãi, tồn kho và thanh toán cho cả ba giỏ. Tiền khách đưa, tiền thối, hóa đơn và payment khớp tổng đơn. Gửi lại cùng token không tạo trùng.
3. Thành viên, mã ưu đãi, Stars, tiền mặt/chuyển khoản và phiếu in được xử lý theo quy tắc chung hoặc hiện rõ điều kiện chưa hỗ trợ; không hiển thị lựa chọn mà backend bỏ qua.
4. Kiểm thử quyền, giỏ rỗng, thay giá, tồn kho hết, chuyển ca, gửi trùng, thanh toán 0 đ, mobile và bàn phím.

## Trình tự

- [ ] Tách quote/checkout quầy thành service chung cho giỏ, giữ transaction và bản ghi hiện có.
- [ ] Cho giỏ chỉ bắp nước chọn thành viên/ưu đãi và hai phương thức thanh toán bằng cùng service, thêm test đỏ/xanh trước sửa. Thành viên/ưu đãi/Stars, hóa đơn và chuyển khoản đã có qua hai backend hiện hữu; service chung còn thiếu.
- [ ] Dùng một trang POS có chuyển chế độ với form/nhãn/validation tường minh; giữ route cũ chuyển tiếp hoặc tương thích.
- [ ] Test HTTP SQLite, MySQL QA hai tiến trình và browser desktop/mobile. Đối soát invoice/payment/inventory trước khi đánh dấu `VERIFIED`.

## Bước giao diện đã kiểm

- `admin.tickets.create` có lựa chọn vé cùng bắp nước hoặc chỉ bắp nước. Chế độ chỉ bắp nước dùng `admin.food-orders.store`, ẩn các trường vé/chuyển khoản và kiểm giỏ/tiền mặt trước gửi. Server bán vé từ chối `sale_mode=food` gửi nhầm route. Link “Bán tại quầy” từ quản lý bắp nước mở chế độ này khi tài khoản có quyền vé; tài khoản chỉ có quyền bắp nước vẫn vào trang cũ.
- HTTP test đỏ→xanh, browser QA SQLite bán một combo 89.000 đ với tiền đưa 100.000 đ, ra đơn bắp nước #2 và tiền thối 11.000 đ. Chuyển chế độ hai chiều đạt; viewport 390 px không tràn ngang và console 0 lỗi. Ảnh `output/playwright/pos-food-only-mobile-2026-12-06.png`.
- Giỏ chỉ bắp nước đã có chọn thành viên, báo giá ưu đãi, tính lại lúc thu, hóa đơn không gắn vé và cộng Stars trong cùng transaction. Đơn sau giảm 0 đ ghi `complimentary`; nếu đã tắt tiền mặt, đơn miễn thu vẫn được tạo, còn đơn có tiền bị chặn. Test đỏ/xanh cho giảm mã cố định, giá preview cũ, gửi trùng và đơn 0 đ; full SQLite cuối đạt 585 test/5.284 assertion.
- Giỏ chỉ bắp nước đã nhận chuyển khoản VietQR với số tiền trong QR, tài khoản lấy từ trang phương thức thanh toán, xác nhận thủ công tiền đã về và không cộng vào két tiền mặt. Backend chặn cấu hình tắt, tài khoản đổi sau khi quét, xác nhận thiếu, số tiền QR cũ và tổng có phần lẻ dưới 1 đ không thể biểu diễn trong QR. Test đỏ/xanh ba trường hợp; trang chi tiết hiện “Chuyển khoản”.
- POS giữ giá sản phẩm chính xác theo xu cho đơn bắp nước riêng; giỏ kèm vé tiếp tục làm tròn từng phần về VND như backend vé hiện hành. Màn hình đổi giá đơn vị và tổng theo chế độ; khi tổng chuyển khoản có phần lẻ dưới 1 đ, ẩn QR và khóa xác nhận với hướng dẫn chọn tiền mặt. Test đỏ/xanh cho dữ liệu giá chính xác và test vé có giá lẻ cũ đều đạt; full SQLite 589 test/5.313 assertion, cú pháp PHP/JS, Blade cache và diff check đạt.
- Browser QA SQLite riêng: chỉ bật chuyển khoản, tắt tiền mặt; giỏ chỉ bắp nước hiển thị QR tải thành công với `amount=89000`, báo giá và transfer amount đều 89.000 đ, viewport 390 px có `scrollWidth=380`, console 0 lỗi. Ảnh `output/playwright/pos-food-transfer-qr-mobile-2026-12-06.png`. Chỉ thay cấu hình trên QA rồi trả về trạng thái cũ; không ghi đơn giả nhận tiền. Server/browser QA đã đóng.
- Browser QA SQLite riêng cho món thử 0,1 đ: tạm tính/tổng hiện 0,1 đ; chọn chuyển khoản thì hướng dẫn phần lẻ hiện, QR ẩn và nút xác nhận khóa; chuyển về tiền mặt thì có thể tiếp tục. Console 0 lỗi. Món thử đã xóa khỏi QA, cấu hình chuyển khoản đã trả về tắt, server/browser đã đóng.
- Đơn bắp nước độc lập đã thanh toán có trang phiếu in riêng từ trang chi tiết; phiếu dùng snapshot tên/giá món, mã nhận và QR, rạp, phương thức, ưu đãi, số đã thu và tiền thối. Route giữ quyền rạp, từ chối đơn chưa thanh toán. Rà độc lập phát hiện đơn cũ có thể thiếu `order_id`/tên món lúc bán hoặc lệch payment; link in nay chỉ hiện khi đủ snapshot và subtotal − ưu đãi = payment = food order = order. Nếu thiếu chứng cứ, trang chi tiết yêu cầu đối soát, không in tên menu hiện tại hay tổng tiền ước đoán. Browser QA SQLite mở phiếu đơn #2, QR tải được; PDF in ra một trang 80 × 297 mm, đã render và nhìn lại, nút thao tác ẩn khi in; mobile 390 px không tràn ngang, console 0 lỗi. Ảnh `output/playwright/food-counter-receipt-print-2026-12-06.png`, PDF QA cùng tên. PHPUnit toàn bộ sau rà: 592 test/5.344 assertion.
- Browser QA SQLite riêng cho thành viên Nguyễn Văn A mua một combo 89.000 đ với mã HAPPYDAY giảm 17.800 đ: màn hình báo 71.200 đ, thu 72.000 đ/thối 800 đ; đơn #3, payment 71.200 đ, invoice không gắn vé, promo #8 và 71 Stars đều khớp. Console 0 lỗi/0 cảnh báo. Đã sửa nhãn khách vãng lai theo chế độ bán; HTTP test đỏ→xanh và browser đổi chế độ hai chiều đạt.
- MySQL QA clone `tdcinema_qa_upgrade_20261206` đã sao lưu riêng trước khi chạy migration payment attempts và invoice bắp nước; hai migration đạt, nguồn vẫn Pending. Chưa thực hiện checkout HTTP/race trên MySQL QA cho giỏ bắp nước.
- Còn service checkout chung, browser QA chuyển khoản thành viên trên MySQL QA và race/đối soát invoice/payment/inventory cuối luồng.

**Trạng thái:** `IN_PROGRESS`. Ba dạng giỏ và hai phương thức thanh toán đã có trên cùng màn hình với hai backend hiện hữu; phiếu in riêng cho bắp nước độc lập đã có. Cần service chung và kiểm tra MySQL QA cuối luồng trước khi nghiệm thu.
