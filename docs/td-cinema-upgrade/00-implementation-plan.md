# TD Cinema Upgrade Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `executing-plans` to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Hoàn thiện một đơn/một QR, POS thống nhất, phân quyền đúng rạp, soát vé và giao đồ từng phần, hoàn tiền/ca thu ngân có lịch sử, và UI/UX có kiểm chứng.

**Architecture:** Giữ Laravel/Blade và các bảng giao dịch hiện tại; thêm order làm gốc giao dịch và các bảng ledger/snapshot đúng nhu cầu. Mở rộng schema trước, backfill có đối soát, sau đó chuyển luồng đọc/ghi và cuối cùng bỏ sự phụ thuộc vào mã legacy.

**Tech Stack:** PHP 8.2+, Laravel 12, MySQL, SQLite test, Blade, Vite, PHPUnit, Playwright.

**Spec:** Hai tệp yêu cầu người dùng đính kèm ngày 18/11/2026; kết quả audit ở `docs/td-cinema-upgrade/01-audit.md`.

## Global Constraints

- Giữ dữ liệu và lịch sử cũ; không `migrate:fresh` trên dữ liệu thật.
- Một tài khoản chỉ có một trong bốn vai trò Customer/Staff/Manager/Admin.
- Mỗi giao dịch là một order với một QR ngẫu nhiên; vé và thành phần đồ ăn vẫn theo dõi riêng.
- Chỉ thanh toán online mô phỏng; không gọi cổng thật hoặc cần API key.
- Nhân viên chỉ thao tác trong rạp được phân công.
- Không push/deploy khi chưa được yêu cầu rõ trong nhiệm vụ hiện tại.
- Ruling: FK RESTRICT bảo vệ xóa parent khi có dòng bắp nước, nhưng không làm mọi bản ghi giao dịch bất biến trước tài khoản SQL có quyền DELETE. Không thêm trigger riêng cho một bảng khi các bảng vé/payment còn cùng rủi ro; cần phân quyền DB và audit toàn bộ thao tác xóa lịch sử trước production. Đổi lại, SQL quyền cao vẫn có thể xóa dòng trực tiếp.

## Review Focus

- Hai request cùng bán một ghế: chỉ một giao dịch chiếm ghế và không tạo tiền/điểm cho request thất bại.
- Hai nhân viên cùng quét/giao: không check-in hai lần hoặc giao quá số lượng.
- Mất mạng sau commit: gửi lại cùng khóa idempotency phải trả về đúng order trước.
- Voucher hết hạn/hết lượt khi checkout: toàn bộ DB rollback, không trừ điểm hoặc ghi doanh thu.
- Backfill online có combo: tổng `orders` bằng nguồn kế toán gốc, không cộng tiền combo hai lần.

## Tasks và bằng chứng hoàn tất

### Task 1: Khóa quyền truy cập và thanh toán mô phỏng

**Files:** `bootstrap/app.php`, `app/Http/Middleware/EnsureAccountIsActive.php`, `app/Support/AdminAccess.php`, `app/Http/Controllers/Customer/{PaymentController,FakePaymentController}.php`; test trong `tests/Feature`.

- [x] Test đỏ: tài khoản bị khóa vẫn dùng session, Customer có `admin_permissions` vào admin.
- [x] Chặn trên server, làm mới trạng thái/vai trò từ DB mỗi request; test xanh.
- [x] Test đỏ: URL return tự tạo có `resultCode=0` tạo vé khi session đang pending.
- [x] Ký URL demo có hạn và từ chối kết quả không có chữ ký; test xanh.
- [x] Chuyển mọi phương thức online về demo nội bộ và xóa nhánh gọi gateway; test không có HTTP outbound.
- [x] Hỗ trợ reload biên nhận cùng order, không ghi lại vé/điểm.

### Task 2: Giới hạn nhân viên theo rạp

**Files:** service phạm vi rạp và các controller admin quản lý vé, đồ ăn, thanh toán, báo cáo, suất chiếu, ghế; test xuyên rạp.

- [x] Test Staff rạp A không thấy/check-in vé hoặc giao đơn bắp nước rạp B qua URL trực tiếp; tài khoản thiếu rạp bị chặn ở hai luồng.
- [x] Mở rộng test Manager và scope sang rạp, suất chiếu, phòng và ghế. Thanh toán và báo cáo đã giới hạn theo rạp.
- [ ] Audit các API vận hành và controller nội dung còn lại theo rạp.
- [x] Áp scope vào query danh sách, chi tiết, form suất POS và mutation vé/bắp nước; kiểm tra `cinema_id` bắt buộc.
- [x] Chạy hồi quy quyền và test giao dịch trên SQLite; nhóm MySQL trọng điểm đã đạt.

### Task 3: Order chung và chuyển dữ liệu an toàn

**Files:** migration `orders`, FK nullable trên ticket/food/payment/invoice, `Order` model, backfill command và test migration.

- [x] Test schema, mã QR ngẫu nhiên unique, idempotency key và đơn vé, đồ riêng, vé kèm đồ.
- [x] Mở rộng schema không xóa cột legacy; backfill nhóm vé theo `(showtime_id, qr_code)`, liên kết food và payment.
- [ ] Đối soát số vé, food, payment, invoice, tổng paid và các bản ghi không ghép được.
- [x] Chạy migration và backfill bằng test SQLite và MySQL test độc lập; tài liệu quy trình backup ở `07-migration-plan.md`.
- [ ] Đã chạy trên bản sao dữ liệu MySQL thật; cần xử lý 8 lượt chênh lệch tiền và các tham chiếu thiếu ghi ở `11-clone-reconciliation-2026-11-27.md` trước khi chạy dữ liệu thật.

### Task 4: Giữ và bán ghế thống nhất

**Files:** migration trạng thái ghế theo suất, `BookingHoldService`, POS/online checkout service, test race/cancel.

- [ ] Test giữ ghế, hết hạn, POS và online tranh chấp, bán lại sau hủy, ghế đôi/giá/suất đóng.
- [ ] Dùng transaction/khóa/ràng buộc DB; không xóa vé lịch sử; mọi checkout chung một nguồn giá.
- [ ] Test đồng thời trên MySQL, không dùng SQLite làm bằng chứng cuối cho race.

### Task 5: POS thống nhất, tiền mặt và ca

**Files:** POS controller/service/view, order/payment, migration `cashier_shifts`, test 3 mode, idempotency và tiền thối.

- [x] Test vé riêng, đồ riêng, kết hợp; khách vãng lai/thành viên; tiền thiếu/đủ/thối.
- [ ] Một giỏ, một order, một QR và biên nhận; ghi doanh thu bằng tiền thực trả, không bằng tiền khách đưa.
- [x] Mở/đóng ca, dự kiến/thực đếm/chênh lệch/giải trình; test hoàn tiền trong ca.

### Task 6: Check-in và giao bắp nước có lịch sử

**Files:** migration ledger check-in và thành phần combo snapshot, service check-in/fulfillment, UI scan; test cạnh tranh.

- [x] Test một QR soát từng ghế ở nhiều thời điểm, chống quét trùng, ghế khác lượt, chưa trả, đã hủy và rạp khác.
- [x] Ghi từng lượt giao bắp nước theo số lượng, sản phẩm, nhân viên và thời điểm; test SQLite/MySQL.
- [x] Chặn xóa trực tiếp dòng bắp nước lịch sử qua FK RESTRICT, kiểm SQLite/MySQL.
- [ ] Test cửa sổ vào rạp, hai nhân viên quét đồng thời trên MySQL, hoàn tác nhầm có phê duyệt và scan QR thật.
- [x] Test nhận từng thành phần combo, nhận từng phần/nhiều lượt và giữ snapshot khi sửa menu trên SQLite/MySQL.
- [ ] Test hai nhân viên giao cùng thành phần đồng thời trên MySQL.
- [ ] Ghi actor, cinema, thời gian, kết quả và thao tác điều chỉnh; không xóa lịch sử.

### Task 7: Hủy, hoàn và đối soát thành viên

**Files:** refund/adjustment ledger, service/approval, test payment/member/promotion.

- [ ] Test no-show không tự hoàn và hủy một vé đã có; hủy suất, hoàn phần chưa dùng/đồ ăn chưa triển khai.
- [x] Giữ payment gốc, thêm yêu cầu hoàn vé và lý do/người làm/người duyệt; điều chỉnh Stars đúng một lần cho vé thường.
- [ ] Báo cáo doanh thu ròng, tiền mặt và lịch sử order khớp ledger.

### Task 8: Thiết kế UI và kiểm chứng trình duyệt

**Files:** `resources/css`, `resources/views`, `resources/js`, docs design system và screen inventory.

- [ ] Audit màn hình; nghiên cứu rạp/POS; chốt token, typography, components, trạng thái và responsive.
- [ ] Triển khai customer, POS, scan, admin theo luồng nghiệp vụ mới.
- [ ] Chạy Playwright desktop/mobile, keyboard, focus, contrast, lỗi form, QR, in phiếu; sửa vấn đề tìm thấy.

### Task 9: Nghiệm thu

- [ ] `php artisan test`, build Vite, migrate/backfill MySQL clone và test route/QA đều xanh.
- [ ] Hoàn thiện `02`–`09` tài liệu bằng quan hệ DB, flow, ma trận test và bằng chứng thực tế.
- [ ] Review toàn nhánh; sửa lỗi mức nghiêm trọng/cao; ghi rõ giới hạn còn lại.
