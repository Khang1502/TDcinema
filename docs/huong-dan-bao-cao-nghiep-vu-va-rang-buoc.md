# TD Cinema — nghiệp vụ, ràng buộc và cách trình bày đồ án

Tài liệu này đối chiếu với mã nguồn hiện tại. Mục tiêu là giúp trình bày **hệ thống đang làm gì, kiểm tra điều kiện ở đâu, lưu dữ liệu ra sao và chứng minh bằng kịch bản nào**. Đây là bản đồ theo **nhóm nghiệp vụ**, không phải bản chép mọi dòng `validate()`; khi cần đọc đúng giới hạn của một ô nhập, mở phương thức được chỉ ra ở cột mã nguồn. Thanh toán qua cổng ngân hàng trực tuyến chưa nằm trong phạm vi demo; thanh toán tại quầy và thanh toán mô phỏng được phân biệt rõ bên dưới.

## 1. Cách đọc một chức năng trong project

Luồng chung: **route → middleware/quyền → controller (kiểm tra dữ liệu) → service (quy tắc nghiệp vụ) → model/database (lưu) → view (hiển thị) → feature test (chứng minh)**.

| Lớp | Nhiệm vụ | Nơi xem |
| --- | --- | --- |
| Route | URL, phương thức GET/POST, tên route, middleware | `routes/web.php`, `routes/auth.php`, `routes/console.php` |
| Phân quyền | Vai trò, quyền từng chức năng, phạm vi rạp | `config/admin_permissions.php`, `app/Http/Middleware/EnsureAdminPermission.php`, `app/Support/AssignedCinema.php`, `app/Policies/UserPolicy.php` |
| Controller | Nhận dữ liệu, `validate`, điều hướng, mở transaction | `app/Http/Controllers/Admin/`, `app/Http/Controllers/Customer/` |
| Service | Giá, giữ ghế, ưu đãi, hoàn tiền, thành viên, tồn kho, báo cáo | `app/Services/` |
| Model và database | Quan hệ, trạng thái, unique, khóa ngoại, lịch sử | `app/Models/`, `database/migrations/` |
| View và JS | Biểu mẫu, trạng thái, lỗi nhập, thao tác nhanh | `resources/views/`, `public/assets/js/` |
| Test | Ví dụ đầu vào hợp lệ/sai và kết quả mong muốn | `tests/Feature/`, `tests/Unit/` |

**Ba tầng ràng buộc:** JS chỉ hỗ trợ nhập liệu và báo đỏ; `validate()` cùng kiểm tra nghiệp vụ trong controller/service là nguồn quyết định; unique/foreign key trong DB bảo vệ khi hai yêu cầu đến đồng thời. Không trình bày chặn chữ ở trình duyệt như cơ chế bảo mật duy nhất.

## 2. Danh mục nghiệp vụ đang có

| Nhóm | Luồng và kết quả | Mã nguồn nên mở khi báo cáo |
| --- | --- | --- |
| Tài khoản | Đăng ký, đăng nhập, xác minh email, đổi/quên mật khẩu, sửa hồ sơ; tài khoản khóa không được hoạt động. | `routes/auth.php`, `app/Services/CustomerRegistrationService.php`, `app/Http/Controllers/Auth/`, `app/Http/Middleware/EnsureAccountIsActive.php` |
| Quyền quản trị | Staff, manager, admin có quyền khác nhau; manager/staff chỉ thao tác trong phạm vi rạp được gán. | `config/admin_permissions.php`, `app/Http/Middleware/EnsureAdminPermission.php`, `app/Support/AssignedCinema.php` |
| Nội dung khách | Trang chủ, danh sách/chi tiết phim, tìm phim, lọc rạp; banner, Góc Điện Ảnh, Star Shop, header/footer do admin cấu hình. | `app/Http/Controllers/Customer/HomeController.php`, `MovieController.php`, `app/Http/Controllers/Admin/{Banner,Header,Footer,CinemaCorner}Controller.php` |
| Phim hay tháng | Chỉ phim `now_showing`, được đánh dấu, đủ điểm và lượt đánh giá; xếp giảm dần theo điểm rồi lượt. | `app/Services/MonthlyMovieService.php`, `app/Http/Controllers/Admin/MonthlyMovieController.php` |
| Phim/thể loại | Admin tạo, sửa, lưu trữ phim; thể loại được quản lý và kiểm tra đang bật. | `app/Http/Controllers/Admin/{Movie,MovieArchive,Genre}Controller.php`, `app/Support/MovieGenres.php` |
| Rạp/phòng/ghế | Quản lý rạp, phòng, sơ đồ ghế, loại ghế, phụ thu; bảo vệ lịch sử đã bán. | `app/Http/Controllers/Admin/{Cinema,Room,Seat}Controller.php`, `app/Services/RoomSeatSyncService.php` |
| Lịch chiếu/suất chiếu | Tạo suất theo phim, phòng, giờ; lọc/nhân bản lịch theo ngày; xử lý xung đột và hủy suất có vé. | `app/Http/Controllers/Admin/ShowtimeController.php`, `app/Services/{MovieSchedule,ShowtimeCancellation}Service.php` |
| Bảng giá vé | Giá gốc + phụ thu ghế + quy tắc theo ngày/giờ/rạp/phòng/đối tượng; có cuối tuần và ngày lễ Việt Nam. | `app/Services/TicketPricingService.php`, `app/Http/Controllers/Admin/TicketPricingRuleController.php`, `app/Support/VietnamHolidayCalendar.php` |
| Đặt vé khách | Chọn suất, giữ ghế 10 phút, chọn combo/mã, tính lại giá và tạo đơn/vé/hóa đơn qua thanh toán mô phỏng. | `app/Http/Controllers/Customer/{Booking,Payment,FakePayment}Controller.php`, `app/Services/{BookingHold,Booking,OnlineOrderFinalizer}Service.php` |
| Bán vé tại quầy | Chọn suất/ghế/combo, khách vãng lai hoặc thành viên, ưu đãi, tiền mặt hoặc chuyển khoản QR; gắn ca làm. | `app/Http/Controllers/Admin/TicketController.php`, `app/Support/{CounterSaleShift,BankTransferQr}.php` |
| Bắp nước | Admin đổi trạng thái còn/hết/ngưng bán, có thể ẩn khi ngưng; bán riêng tại quầy, bán kèm vé, nhận từng món bằng mã/QR. | `app/Http/Controllers/Admin/{FoodItem,CounterFoodOrder}Controller.php`, `app/Models/FoodItem.php`, `app/Support/FoodPickupQr.php` |
| Nguyên liệu nội bộ | Khi sản phẩm có định lượng đã xác nhận, kiểm tra số lượng theo rạp và trừ nguyên liệu trong transaction khi bán. **Menu quản lý kho đã bỏ theo yêu cầu trước đó; phần mã kiểm soát bán vẫn còn.** | `app/Services/{InventoryAvailability,Inventory}Service.php`, `app/Models/{FoodRecipeIngredient,CinemaStock,InventoryMovement}.php` |
| Ca thu ngân | Manager/admin tạo khung ca; staff chọn khung đúng rạp/ngày/giờ, nhập đầu ca; đóng ca nhập tiền thực đếm, đối soát chênh lệch. | `app/Http/Controllers/Admin/{CashierShiftAssignment,CashierShift,CashierShiftReport}Controller.php`, `app/Models/CashierShift.php` |
| Soát vé/đồ | Tìm nhanh bằng mã, check-in vé theo ghế; nhận bắp nước theo đơn/món; không ghi nhận lại món đã giao. | `app/Http/Controllers/Admin/{Ticket,CounterFoodOrder}Controller.php`, `app/Models/{TicketCheckin,FoodFulfillment}.php` |
| Hủy và hoàn | Chọn vé hoặc bắp nước cần hủy; yêu cầu duyệt, từ chối có lý do, hoặc duyệt rồi xác nhận đã hoàn tiền với chứng từ. | `app/Http/Controllers/Admin/{Ticket,Refund,FoodRefund,RefundReceipt}Controller.php`, `app/Models/RefundRequest.php` |
| Thông báo yêu cầu | Yêu cầu chưa xử lý xuất hiện cho manager/admin đúng quyền và đúng rạp, có đường dẫn tới vé/đơn liên quan. | `app/Support/StaffRequestInbox.php`, `app/Http/Controllers/Admin/StaffRequestController.php` |
| Thành viên/Stars | Tích Stars theo hóa đơn, xếp hạng, giảm theo hạng; đổi Stars ở bước thanh toán mô phỏng; hoàn tiền đảo điểm đã tích và trả điểm đã dùng theo phần hoàn. | `app/Services/MembershipService.php`, `app/Http/Controllers/Admin/MembershipController.php`, `app/Models/MembershipTransaction.php` |
| Khuyến mãi/quà | Kiểm tra ngày hiệu lực, lượt, ngân sách, rạp, mức đơn tối thiểu, hạng thành viên; ưu tiên và quy tắc cộng dồn. | `app/Models/Promotion.php`, `app/Services/PromotionService.php`, `app/Http/Controllers/Admin/{Promotion,Gift}Controller.php` |
| Tài khoản khách | Tổng quan, lịch sử vé, xem/in/gửi lại vé, thông báo, quà và chính sách. | `app/Http/Controllers/Customer/{Account,Home,TicketPrint}Controller.php`, `app/Services/{TicketEmail,TicketExpiry}Service.php` |
| Doanh thu và đối soát | Tách khoản đã thu, đã hoàn, doanh thu; lọc kỳ/phim/rạp; xuất XLSX; liệt kê hóa đơn hoặc tham chiếu lịch sử lệch. | `app/Services/{RevenueReport,DataReconciliation}Service.php`, `app/Http/Controllers/Admin/{RevenueReport,DataIntegrity}Controller.php` |

## 3. Ràng buộc đầu vào và dữ liệu

### 3.1 Tài khoản, chữ và số

- Tên người, phim, đạo diễn, diễn viên, combo, rạp/phòng, tiêu đề nội dung và nhiều tên quản trị dùng `StartsWithLetterOrNumber`: ký tự đầu phải là chữ Unicode hoặc số; tên diễn viên được kiểm tra từng mục ngăn bằng dấu phẩy. Xem `app/Rules/StartsWithLetterOrNumber.php`.
- Ô số được hỗ trợ chặn chữ, lọc dữ liệu dán và hiển thị lỗi đỏ tại `public/assets/js/numeric-inputs.js`, `public/assets/js/form-validation.js`, `public/assets/css/input-validation.css`. Phía server vẫn áp `integer`, `numeric`, `regex`, `min/max/between` riêng theo từng trường.
- Tài khoản quản trị: email và điện thoại không được trùng; điện thoại admin theo mẫu di động Việt Nam `0[35789]` + 8 số; ngày sinh không vượt hôm nay; mật khẩu tối thiểu 8 ký tự và xác nhận; staff/manager phải chọn rạp **đang hoạt động**. Xem `Admin/UserController.php`.
- Đăng ký khách dùng quy tắc riêng: email duy nhất, điện thoại nếu nhập phải toàn số và duy nhất, mật khẩu xác nhận theo `Rules\Password::defaults()`. Cùng service được dùng khi tạo tài khoản cho khách vãng lai tại quầy. Xem `CustomerRegistrationService.php`.
- Không tự xóa/khóa/hạ quyền Super admin cuối cùng; người dùng không tự xóa hoặc đổi quyền/trạng thái chính mình. Xem `Admin/UserController.php` và `UserPolicy.php`.

### 3.2 Danh mục và lịch chiếu

- Phim: thời lượng số nguyên 1–600 phút; độ tuổi chỉ `P/K/T13/T16/T18`; trạng thái chỉ đang chiếu/sắp chiếu/ngưng; điểm 0–5 và phải có lượt đánh giá nếu điểm > 0; ảnh poster tối đa 2 MB, banner 4 MB; trailer là video cho phép tối đa 50 MB. Xem `Admin/MovieController.php`.
- Rạp: tên duy nhất; trạng thái active/inactive/maintenance; phòng: tên duy nhất **trong cùng rạp**, 0–260 ghế, định dạng 2D/3D/IMAX/VIP. Không tắt phòng còn suất tương lai; không xóa phòng có lịch sử suất chiếu. Xem `Admin/CinemaController.php`, `Admin/RoomController.php`.
- Ghế: hàng A–Z hoặc hai chữ in hoa, số 1–260, loại normal/vip/sweetbox; không giảm sơ đồ ghế đã bán hoặc đang được giữ. Khi thay số ghế, ghế lịch sử ngoài sơ đồ được vô hiệu thay vì xóa. Xem `Admin/SeatController.php`, `RoomSeatSyncService.php`.
- Suất chiếu mới phải bắt đầu **sau thời điểm hiện tại**, kết thúc sau bắt đầu và đủ thời lượng phim; phim phải đang chiếu, rạp/phòng hoạt động, phòng có ghế, không trùng thời gian phòng. Suất đã có vé không được đổi phim, phòng, giờ hoặc giá; hủy suất tạo nghĩa vụ hoàn/ngoại lệ thay vì xóa lịch sử. Xem `Admin/ShowtimeController.php`, `ShowtimeCancellationService.php`.
- Phim hay tháng: chỉ phim đang chiếu đã bật nổi bật, đạt ngưỡng điểm và ít nhất một lượt đánh giá; thứ tự điểm giảm → lượt giảm → ngày ra mắt giảm. Xem `MonthlyMovieService.php`.

### 3.3 Giá, đặt vé và combo

- Quy tắc giá hỗ trợ giá cố định, cộng và trừ; chỉ áp khi hiệu lực thời gian và điều kiện khớp. Ưu tiên cao xét trước; quy tắc sau chỉ được cộng nếu `stackable`; giá cuối không âm và không vượt giới hạn lưu trữ. Cuối tuần và ngày lễ do điều kiện của quy tắc quyết định. Xem `TicketPricingService.php`, `TicketPricingRuleController.php`.
- Một lượt đặt tối đa `config/booking_limits.php` quy định số ghế và số lượng mỗi món. Giữ ghế 10 phút, đổi ghế **không gia hạn** mốc ban đầu. Chỉ ghế thuộc phòng, đang bật, chưa bán và chưa bị giữ mới chọn được. Xem `BookingController.php`, `BookingHoldService.php`.
- Database dùng unique `(showtime_id, seat_id, active_claim)` để tránh hai vé còn hiệu lực cùng ghế; vé đã hủy có `active_claim = NULL` để ghế có thể bán lại. Xem migration `2026_11_18_000001_allow_resale_of_cancelled_ticket_seats.php`.
- Khi chốt đơn phải **tính lại** giá vé, giá combo, ưu đãi, tồn và thời gian suất trong transaction. Nếu giá/QR/ghế thay đổi so với báo giá, báo lỗi và yêu cầu xác nhận lại. Xem `OnlineOrderFinalizer.php`, `Admin/TicketController.php`.
- Sản phẩm bắp nước có 3 trạng thái: còn hàng, hết hàng, ngưng bán. Chỉ sản phẩm `available`, không ẩn mới được tạo đơn; chỉ sản phẩm ngưng bán mới được ẩn. Nếu có định lượng xác nhận, tồn nguyên liệu theo rạp giới hạn số lượng; nhiều combo dùng chung nguyên liệu phải cộng nhu cầu trước khi bán. Xem `FoodItem.php`, `Admin/FoodItemController.php`, `InventoryAvailabilityService.php`.

### 3.4 Khuyến mãi, Stars, thanh toán tại quầy

- Mã khuyến mãi viết hoa, chỉ chữ A–Z, số, gạch ngang/gạch dưới; duy nhất. Giảm phần trăm 1–100 hoặc số tiền dương; ngày kết thúc không trước ngày bắt đầu; giới hạn lượt và ngân sách không được vượt; khi sửa ngân sách không thấp hơn số đã dùng. Xem `Admin/PromotionController.php`, `PromotionService.php`.
- Mức giảm áp theo đơn đủ điều kiện, rạp và thành viên. Số tiền phải trả = tổng gốc − giảm hạng − giảm mã; hệ thống chặn dùng khi lượt/ngân sách vừa hết bằng cập nhật có điều kiện trong DB. Xem `PromotionService::quote/consume()`.
- Stars dùng được = số dư; điểm quy đổi phải là số nguyên không âm; không thể giảm đơn xuống 0 đ (giữ ít nhất 1 đ để có chứng từ). Điểm đã dùng được ghi vào hóa đơn/ledger; hoàn tiền đảo điểm kiếm được và trả điểm đã dùng theo tỷ lệ phần hoàn. Xem `MembershipService.php`, migration `2026_12_20_000000_add_membership_point_redemption.php`.
- Bán tại quầy phải có ca phù hợp. Tiền mặt: tiền khách đưa đủ. Chuyển khoản QR: phương thức phải bật và cấu hình hợp lệ, tài khoản/BIN và số tiền QR phải còn khớp khi chốt, nhân viên xác nhận đã nhận tiền. **Đây là xác nhận thủ công tại quầy, không phải webhook xác nhận ngân hàng.** Xem `Admin/TicketController.php`, `Admin/CounterFoodOrderController.php`, `Admin/PaymentMethodController.php`.

### 3.5 Ca, check-in, hủy và báo cáo

- Khung ca: manager/admin tạo cho rạp đang hoạt động, ngày không trong quá khứ, giờ kết thúc sau bắt đầu và không chồng giờ cùng rạp. Staff chỉ tham gia khung ca hôm nay của rạp mình, từ tối đa 30 phút trước bắt đầu đến trước kết thúc; mỗi staff chỉ có một ca đang mở. Xem `CashierShiftAssignmentController.php`, `CashierShiftController.php`.
- Đóng ca cần số tiền thực đếm. Tiền dự kiến = đầu ca + **thu tiền mặt** − **hoàn tiền mặt đã xác nhận**; khoản ngân hàng không cộng vào két. Nếu chênh lệch, bắt buộc giải trình. Chưa đủ chứng từ hoàn thì không đóng ca. Xem `CashierShift.php`, `CashierShiftController::close()`.
- Check-in vé chỉ với suất còn hoạt động/chưa kết thúc, ghế trong lượt đặt và đã trả tiền, chưa check-in; ghi nhận người soát và chống thao tác lặp trong transaction. Nhận bắp nước kiểm tra đúng đơn/rạp và trạng thái từng món. Xem `Admin/TicketController::checkinBooking()`, `Admin/CounterFoodOrderController::fulfill*()`.
- Yêu cầu hoàn vé đã thanh toán chỉ gửi một lần; manager/admin duyệt hoặc từ chối kèm lý do 5–500 ký tự; hoàn tiền là **hai bước**: duyệt yêu cầu rồi xác nhận đã chi. Tiền mặt do staff của ca đúng rạp xác nhận và cấp phiếu chi; phương thức khác cần mã tham chiếu giao dịch hoàn, không thể chỉ bấm “duyệt” để coi là đã trả. Xem `Admin/{Ticket,Refund,FoodRefund}Controller.php`, `RefundRequest.php`.
- Khi suất đã kết thúc: vé chưa thu tiền chuyển `cancelled`; vé đã thu nhưng chưa check-in chuyển `no_show` và giữ thông tin thanh toán. Lệnh `tickets:expire` chạy mỗi phút qua scheduler; trang vé/thông báo còn gọi kiểm tra khi mở. Xem `TicketExpiryService.php`, `routes/console.php`, `Customer/AccountController.php`.
- Báo cáo doanh thu phân biệt khoản thu, khoản hoàn, doanh thu ròng, vé đã bán/check-in/không đến/hủy; giới hạn dữ liệu theo rạp quản lý và khoảng ngày. XLSX tạo nhiều sheet. Dữ liệu lịch sử thiếu liên kết được đưa vào mục đối soát chỉ đọc, **không tự bịa lại tiền hoặc khóa ngoại**. Xem `RevenueReportService.php`, `RevenueReportController.php`, `DataReconciliationService.php`.

## 4. Hướng dẫn code lại từng nhóm chức năng

Các bước dưới đây là thứ tự triển khai và cách giải thích code; không cần chép nguyên project lên slide.

1. **Tài khoản và quyền:** tạo bảng `users` có role, status, cinema_id; viết quy tắc đăng ký trong `CustomerRegistrationService::rules`; hash mật khẩu khi tạo; khai báo quyền trong `config/admin_permissions.php`; gắn `auth`, `verified`, `admin.permission:*` ở route; kiểm tra `AssignedCinema` trong controller/service. Test khách không vào admin, staff không sửa lịch, manager không sang rạp khác.
2. **Phim, rạp, phòng, ghế:** tạo bảng cha trước con; thêm unique tên rạp/tên phòng theo rạp và khóa ngoại; trong controller `validate()` trạng thái/định dạng/số ghế; dùng `RoomSeatSyncService` sinh ghế; khi giảm số ghế, kiểm tra vé và lượt giữ rồi vô hiệu ghế ngoài sơ đồ. Test phòng còn vé không bị xóa.
3. **Suất chiếu:** lưu movie_id, room_id, start/end, status, base_price; trong `ShowtimeController` kiểm tra thời gian tương lai, đủ thời lượng, phòng/rạp hoạt động; query giao nhau dùng điều kiện `existing.start < new.end AND existing.end > new.start`; khóa phòng trong transaction rồi mới insert. Test ngày quá khứ, trùng giờ và suất đã có vé.
4. **Giá vé:** lưu bảng `ticket_price_rules` gồm effect, amount, priority, stackable và JSON conditions; `TicketPricingService::quote()` lấy giá gốc, cộng phụ thu ghế, lọc quy tắc, cộng/trừ theo ưu tiên, chặn kết quả âm. Dùng `MoneyAmount` để tính bằng đơn vị nhỏ nhất rồi mới định dạng. Test cuối tuần/ngày lễ, quy tắc chồng, giá cố định.
5. **Giữ ghế:** `BookingHoldService` tạo token/cache key theo suất + ghế, thời hạn 10 phút; `Cache::add` giúp chỉ một người giữ; lưu token và thời hạn trong session; đổi ghế giữ thời hạn cũ. Khi thanh toán kiểm tra token lại, khóa ghế và dựa unique DB chống bán trùng. Test hai khách chọn cùng ghế và hết hạn giữ.
6. **Đơn tại quầy/đơn mô phỏng:** nhận mã gửi lại (`sale_token` hoặc tương đương) để chống tạo trùng; trong `DB::transaction` khóa suất, ghế, sản phẩm, ca, ưu đãi; tính lại giá; lưu `orders → tickets/food_orders → payments → invoices`; chỉ đánh dấu thành công sau khi dữ liệu đồng bộ. Bán chuyển khoản tại quầy cần nhân viên đối chiếu tiền thật trước khi xác nhận. Test giá đổi giữa lúc chọn và lúc lưu.
7. **Bắp nước và định lượng:** lưu danh mục `food_items` với 3 trạng thái, công thức `food_recipe_ingredients`, tồn `cinema_stocks` và lịch sử `inventory_movements`; trước khi bán dùng `InventoryAvailabilityService::assertAvailable`; trong transaction dùng `InventoryService::consumeForOrder` để trừ. Nếu demo không dùng màn quản lý kho, vẫn phải nói phần kiểm soát tồn là dịch vụ nội bộ còn tồn tại trong mã.
8. **Khuyến mãi:** bảng promotion có ngày, loại, giá trị, lượt, ngân sách, rạp, điều kiện thành viên; `Promotion::available/eligibleFor` lọc; `PromotionService::quote` tính mức giảm; `consume` giảm lượt và tăng ngân sách đã dùng bằng cập nhật có điều kiện để tránh hai đơn cùng dùng lượt cuối. Test hết hạn, rạp sai và ngân sách cạn.
9. **Thành viên:** bảng mức hạng, cấu hình, ledger giao dịch điểm; `MembershipService::award` tích sau hóa đơn và chống cộng lặp bằng invoice_id; `redeem` khóa user, trừ điểm và ghi ledger; `reverseForRefund` hoàn tác tỷ lệ. Tách **điểm dùng được** và **điểm xét hạng**. Test mua, hoàn một phần, hoàn hết và gửi lại request.
10. **Ca thu ngân:** lưu khung ca theo rạp/ngày/giờ, rồi bản ghi ca thực tế gắn staff; kiểm tra không chồng giờ và một ca mở/staff; tiền đầu ca + thu cash − hoàn cash = dự kiến; đóng ca lưu thực đếm và lý do chênh. Test staff không tự tạo khung, không mở hai ca, không đóng khi thiếu chứng từ.
11. **Check-in và hoàn:** quét mã chỉ dùng để tra cứu, không tự đổi trạng thái; người xử lý kiểm tra vé/đơn và bấm xác nhận. Hoàn tiền lưu request `pending → approved/rejected → succeeded`; duyệt không đồng nghĩa đã chi; khóa payment và request khi đổi trạng thái, chặn hoàn quá khoản đã thu. Test duyệt lặp, từ chối thiếu lý do, mã tham chiếu sai.
12. **Báo cáo:** truy vấn `payments` theo khoảng ngày và phạm vi rạp; tách paid/refund, ghép ticket/food để tránh nhân đôi giao dịch; tính doanh thu ròng rồi xuất XLSX. Chạy `cinema:reconcile` để phát hiện dữ liệu cũ lệch; không sửa tự động khi thiếu chứng từ.

### Mẫu code ngắn để giải thích trước hội đồng

```php
// 1. Ràng buộc dữ liệu ở server (ví dụ suất chiếu)
$data = $request->validate([
    'start_time' => ['required', 'date_format:Y-m-d\\TH:i'],
    'end_time' => ['required', 'date_format:Y-m-d\\TH:i', 'after:start_time'],
]);
if (Carbon::parse($data['start_time']) <= now()) {
    throw ValidationException::withMessages(['start_time' => 'Giờ chiếu phải ở tương lai.']);
}

// 2. Bảo vệ thao tác đồng thời (mẫu rút gọn)
DB::transaction(function () use ($id) {
    $record = Model::whereKey($id)->lockForUpdate()->firstOrFail();
    // Kiểm tra lại trạng thái/giá/số dư tại thời điểm khóa.
    // Chỉ sau đó mới cập nhật và ghi chứng từ.
});
```

Đây là **mẫu giải thích**, không phải đoạn thay thế trực tiếp; code thật còn kiểm tra quyền, rạp, số tiền, idempotency và ngoại lệ từng nghiệp vụ.

## 5. Cách báo cáo đồ án

### Bố cục gợi ý cho báo cáo viết

1. **Tổng quan:** bài toán đặt vé và bán bắp nước, các vai trò, phạm vi demo (không xác nhận ngân hàng tự động).
2. **Khảo sát và yêu cầu:** use case theo khách, staff, manager, admin; bảng chức năng ở mục 2.
3. **Phân tích nghiệp vụ:** sơ đồ quy trình đặt vé, bán tại quầy, hoàn tiền và ca; bảng điều kiện trước/sau thao tác ở mục 3.
4. **Thiết kế:** kiến trúc route/controller/service/model/view, ERD các bảng `users`, `cinemas`, `rooms`, `seats`, `movies`, `showtimes`, `orders`, `tickets`, `food_orders`, `payments`, `invoices`, `refund_requests`, `cashier_shifts`, `promotions`, `membership_transactions`. Chỉ vẽ khóa chính/ngoại và quan hệ quan trọng, tránh ảnh chụp toàn bộ schema.
5. **Cài đặt:** chọn 4 thuật toán tiêu biểu để đi sâu: chống bán trùng ghế, tính giá và ưu đãi, đối soát ca, hoàn tiền hai bước. Với mỗi thuật toán: đầu vào → kiểm tra → transaction → dữ liệu ghi → lỗi trả về.
6. **Kiểm thử:** bảng trường hợp thành công/thất bại, dẫn test tương ứng; kèm ảnh màn hình thật. Nêu rõ test tự động dùng DB riêng và kiểm tra dữ liệu thật bằng lệnh đối soát.
7. **Giới hạn và hướng phát triển:** chưa có xác nhận thanh toán ngân hàng tự động; dữ liệu lịch sử có bản ghi cần đối chiếu; quản lý kho không còn trên menu nhưng dịch vụ định lượng vẫn tồn tại.

### Demo 12–15 phút

1. Đăng nhập theo vai trò và chỉ ra menu/quyền khác nhau.
2. Tạo hoặc xem phim, suất chiếu và bảng giá; cố nhập giờ quá khứ hoặc trùng phòng để thấy lỗi.
3. Khách chọn ghế; mở hai phiên để chứng minh ghế đã giữ không chọn được; chọn combo và mã ưu đãi.
4. Staff tham gia ca, bán tại quầy; cho xem tính tiền mặt/QR chuyển khoản **xác nhận thủ công**.
5. Quét mã check-in, gửi yêu cầu hoàn; manager xem thông báo, duyệt hoặc từ chối có lý do; nếu duyệt, xác nhận đã chi.
6. Đóng ca với số thực đếm, xem chênh lệch; mở báo cáo doanh thu và trang đối soát.

Mỗi màn chỉ nói **đầu vào → ràng buộc → kết quả**, sau đó mở đúng file ở bảng mục 2 khi hội đồng hỏi. Không cần đọc mọi dòng code.

### Bảng chứng minh bằng test

| Điều cần chứng minh | Test nên chạy riêng |
| --- | --- |
| Ràng buộc biểu mẫu admin, chữ/số và ngày chiếu quá khứ | `tests/Feature/AdminInputValidationTest.php`, `AdminBusinessConstraintsTest.php`, `AdminShowtimePastGuardTest.php` |
| Phim hay tháng, lịch chiếu và lịch sử phòng | `MonthlyMovieManagementTest.php`, `ShowtimeCancellationTest.php`, `RoomHistoryProtectionTest.php` |
| Giá vé theo quy tắc | `TicketPricingRuleTest.php`, `AdminTicketPricingRuleTest.php` |
| Giữ ghế và bán tại quầy | `BookingHoldDeadlineTest.php`, `CounterSalesTest.php` |
| Phân ca, mở/đóng/đối soát | `CashierShiftAssignmentTest.php`, `CashierShiftTest.php` |
| Soát vé, hủy chọn từng mục, hoàn tiền | `AdminTicketCheckinTest.php`, `BookingCancellationSelectionTest.php`, `RefundWorkflowTest.php`, `FoodRefundWorkflowTest.php` |
| Ưu đãi, Stars, doanh thu | `PromotionCheckoutTest.php`, `MembershipRewardsTest.php`, `MembershipPointReconciliationTest.php`, `AdminRevenueReportTest.php` |

Ví dụ chạy một nhóm: `php artisan test tests/Feature/CashierShiftTest.php`. Khi trình bày, chọn **một test thành công và một test từ chối** cho mỗi nghiệp vụ tiêu biểu; toàn bộ suite dùng `php artisan test`.

### Câu hỏi thường gặp và câu trả lời ngắn

- **Vì sao không bán trùng ghế?** Cache giữ ghế tạm 10 phút; khi chốt transaction khóa bản ghi, kiểm tra lại; unique DB bảo vệ lớp cuối.
- **Vì sao không tin số tiền trên trình duyệt?** Server tính lại giá, ưu đãi và tồn khi giao dịch; giá khác thì yêu cầu khách/thu ngân xác nhận lại.
- **Duyệt hoàn có phải đã hoàn tiền?** Không; trạng thái approved là quyết định, succeeded chỉ sau khi ghi chứng từ đã chi.
- **Chuyển khoản tại quầy có tự kiểm tra ngân hàng?** Không; QR chứa thông tin/số tiền, nhân viên xác nhận tiền đã về rồi hệ thống ghi giao dịch.
- **Vé quá giờ chiếu có biến mất?** Không; chưa trả tiền bị hủy, đã trả nhưng không check-in là `no_show` để giữ lịch sử doanh thu.
- **Tại sao báo cáo doanh thu khác tổng hóa đơn lịch sử?** Hóa đơn và khoản thu là hai tập chứng từ; các bản ghi cũ thiếu liên kết phải đối soát từng ID, không tự sửa số.

## 6. Lệnh dùng để chứng minh

```powershell
php artisan migrate:status
php artisan route:list
php artisan test
npm.cmd run build
php artisan cinema:reconcile --json
php artisan membership:audit-points --json
php artisan schedule:work
```

`schedule:work` cần chạy riêng khi demo xử lý vé quá giờ chiếu. Lệnh đối soát là **chỉ đọc**. Không chạy seeder trên cơ sở dữ liệu đang dùng để trình diễn nếu chưa kiểm tra nội dung seeder.

## 7. Giới hạn xác nhận hiện tại

Lần kiểm tra gần nhất: 779 test đạt, build đạt, migration hiện tại đã chạy. Cơ sở dữ liệu mẫu vẫn có 8 đơn lệch hóa đơn/khoản thu, 2 hóa đơn chưa có khoản thu thành công và một số tham chiếu lịch sử bị thiếu. Xem `/admin/data-integrity` hoặc chạy `php artisan cinema:reconcile --json`. Các sai lệch đó không thể kết luận là doanh thu đúng/sai nếu thiếu chứng từ gốc; chỉ nên trình bày là mục cần đối soát. Không mô tả cổng thanh toán trực tuyến như một chức năng đã tích hợp vận hành thực tế.
