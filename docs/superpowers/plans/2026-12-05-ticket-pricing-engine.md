# Ticket Pricing Engine Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Cấu hình giá vé theo rạp, phòng, định dạng, thời điểm, ghế và nhóm khách; website và quầy tính cùng giá trên backend và vé lưu snapshot bất biến.

**Architecture:** Giá cơ bản của suất và phụ thu ghế vẫn là fallback. Quy tắc có điều kiện JSON được lọc theo hiệu lực và phạm vi, sắp theo ưu tiên rồi ID; engine trả giá, phụ thu và danh sách quy tắc đã áp dụng. Promotion và membership discount chạy sau giá vé, không bị trộn vào quy tắc giá. Hai kênh dùng cùng engine ở preview và transaction cuối, nhưng transaction cuối luôn đọc lại giá và điều kiện.

**Tech Stack:** Laravel 12, PHP 8.4, MySQL production, PHPUnit trên SQLite độc lập, Blade/JS hiện có.

**Spec:** Master prompt mục 10 tại `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`.

**Tiến độ 05/12/2026:** Task 1 đến Task 4 đã có phần chạy được trên SQLite, nhưng chưa đóng vì còn chính sách nhóm tuổi/học sinh/U22, preview rule, MySQL QA và kiểm toán giá lịch sử. Task 5 chưa thực hiện. Quyết định: giá cuối của từng ghế làm tròn đến VND ở cả website và POS; engine/snapshot giữ số nguyên xu để không mất nguồn giá. Không đánh dấu Stage 4 hoàn tất.

## Global Constraints

- Không sửa dữ liệu MySQL nguồn hay chạy migration nguồn trước backup nhất quán và MySQL QA clone.
- Không làm thay đổi giá vé/đơn lịch sử; thêm schema và snapshot nullable, không backfill suy đoán.
- Giá cuối cùng tính lại ở backend; preview và xác nhận phải khớp hoặc yêu cầu khách/thu ngân kiểm tra lại.
- Không để số âm, giá trị `float` sai lệch hoặc quy tắc giá cũ ghi đè giao dịch đang mở.

## Review Focus

- Hai quy tắc cùng ưu tiên: ID nhỏ hơn thắng khi không cộng dồn; test thứ tự ổn định.
- Biên thời gian hiệu lực và múi giờ rạp: test đúng tại thời điểm bắt đầu/kết thúc.
- Ghế phụ thu và quy tắc thay giá: test giá ghế không bị cộng hai lần.
- Thành viên/nhóm tuổi không có chứng cứ: test không tự áp giá ưu đãi theo khai báo thiếu xác thực.
- Giá thay đổi giữa preview và checkout: test transaction dùng giá mới và từ chối xác nhận số tiền/QR cũ.

---

### Task 1: Schema, evaluator và chính sách xung đột

**Files:** Create `database/migrations/*_create_ticket_price_rules.php`, `app/Models/TicketPriceRule.php`, `app/Services/TicketPricingService.php`, `tests/Feature/TicketPricingRuleTest.php`.

**Interfaces:** `TicketPricingService::quote(Showtime $showtime, Seat $seat, ?User $customer = null, ?string $verifiedAudience = null): array` trả `base_price`, `seat_surcharge`, `rule_adjustment`, `final_price`, `rule_ids` dưới dạng số nguyên xu/chuỗi thập phân rõ ràng. Không ghi database. Rule có `conditions` JSON, `priority`, `effect` (`fixed_price`/`surcharge`/`discount`), `amount`, `stackable`, `starts_at`, `ends_at`, `active`.

- [ ] Viết test đỏ cho fallback, phạm vi rạp/phòng/định dạng/ghế, ngày giờ/cuối tuần/ngày lễ, nhóm khách, ưu tiên và cộng dồn; chạy `php artisan test --compact tests/Feature/TicketPricingRuleTest.php`.
- [ ] Tạo schema/model/evaluator nhỏ nhất qua test; query quy tắc chỉ theo hiệu lực và trạng thái, khớp điều kiện bằng dữ liệu đã load.
- [ ] Chạy test riêng, rollback migration trên SQLite và kiểm `php -l`/`git diff --check`.

### Task 2: Giao diện quản lý quy tắc giá

**Files:** Create controller/view/form/admin routes và `tests/Feature/AdminTicketPricingRuleTest.php`; cập nhật sidebar admin.

- [ ] Test đỏ quyền rạp, tạo/sửa/tắt rule, validation điều kiện và chặn xóa rule đã xuất hiện trong snapshot.
- [ ] Làm form có preview thứ tự áp dụng, hiệu lực, mức ưu tiên, giá hoặc phụ thu và quy tắc cộng dồn; giữ style admin hiện tại.
- [ ] Test riêng, Blade cache và browser desktop/mobile trong QA SQLite.

### Task 3: Website và POS dùng chung engine

**Files:** Modify `BookingService`, `BookingController`, `PaymentController`, `FakePaymentController`, admin `TicketController` và hai view checkout; tests online/quầy.

- [ ] Test đỏ một rule trên cùng suất/ghế tạo cùng giá ở hai kênh, và giá đổi sau preview phải được phát hiện.
- [ ] Thay tính trực tiếp `base_price + extra_price` bằng engine ở sơ đồ ghế, preview, promotion quote và transaction cuối.
- [ ] Test riêng cả hai kênh, race/locking MySQL QA khi đã có clone.

### Task 4: Snapshot vé và lịch sử

**Files:** Migration thêm `tickets.pricing_snapshot`, model Ticket, hai luồng tạo vé, chi tiết vé/in vé, tests lịch sử.

- [ ] Test đỏ: vé đã mua giữ giá, phụ thu và rule IDs cũ sau sửa/tắt rule; vé mới dùng giá mới.
- [ ] Lưu snapshot của engine cùng khoản giảm promotion/membership hiện có; trang chi tiết chỉ đọc snapshot của giao dịch cũ.
- [ ] Test SQLite, kiểm migration/rollback trên MySQL QA clone rồi mới xem xét nguồn.

### Task 5: Đối soát và tài liệu

- [ ] Đối chiếu tổng giá vé theo từng ghế, payment, invoice, refund, báo cáo; bổ sung test giá lẻ xu và đơn nhiều ghế.
- [ ] Chạy full suite, build, view cache, browser desktop/mobile, security/IDOR; ghi bằng chứng và giới hạn môi trường vào `docs/td-cinema-v2/13-final-verification.md`.
