# Tiến độ theo nhiệm vụ

Trạng thái hợp lệ: `TODO`, `IN_PROGRESS`, `IMPLEMENTED`, `VERIFIED`, `BLOCKED`. `VERIFIED` chỉ áp dụng cho phần có bằng chứng đúng môi trường và phạm vi nêu rõ.

| Mã | Trạng thái | Phạm vi, bằng chứng và bước tiếp |
| --- | --- | --- |
| DB-01 | IN_PROGRESS | Báo cáo chỉ đọc đã mở rộng orphan và đơn bắp nước thiếu căn cứ rạp. Đã chạy lại trên MySQL nguồn 3308 và clone nhất quán ngày 06/12: 8 order lệch invoice/payment, 4 payment và 2 invoice thiếu order, 5 vé thiếu ghế, 36 ghế thiếu phòng. Không sửa lịch sử; cần chứng từ gốc. |
| DB-02 | IN_PROGRESS | Đã tạo dump nguồn nhất quán bằng khóa đọc toàn bộ và restore clone MySQL QA mới; counts/amounts/issues/engines khớp trước migration, counts/amounts/issues giữ nguyên sau 13 migration đầu. Hai migration payment attempt/invoice tiếp theo cũng đã chạy trên QA sau backup riêng. Còn đối chiếu chứng từ và diễn tập phục hồi trước triển khai nguồn. |
| DB-03 | IMPLEMENTED | Backfill dùng số nguyên xu; full SQLite đạt. Dry-run trên MySQL nguồn hiện báo 0 order cần tạo nhưng 4 payment/2 invoice mồ côi; không chạy backfill ghi cho đến khi xác định liên kết đúng theo chứng từ. |
| BK-01 | IN_PROGRESS | SQLite xác nhận ghế quầy bị chặn online và ghế giữ online bị chặn tại quầy; không chọn/giữ ghế cho suất quá giờ. MySQL QA hai tiến trình cùng chèn vé active vào một ghế: một thành công, một đợi khóa unique rồi bị từ chối. Check-in nay nhận diện lần đã thu hợp lệ dù cùng vé còn lần thanh toán thất bại, kể cả giao combo legacy; đã kiểm hai thứ tự ghi giao dịch trên SQLite. Sau duyệt hoàn thật, finalizer online bán lại ghế cho đơn mới mà vẫn giữ capture/refund cũ; trước duyệt chặn đơn mới. Còn race toàn luồng HTTP quầy/online, checkout đối đầu hoàn tiền và giữ ghế. |
| BK-02 | IMPLEMENTED | Vé đã thu quá giờ chuyển `no_show`, vé chưa thu chuyển `cancelled` với lý do quá hạn; không sửa vé hủy cũ. Admin/khách/báo cáo phân biệt và doanh thu giữ nguyên; SQLite 439 test đạt, migration MySQL nguồn chưa chạy. |
| ETK-01 | IN_PROGRESS | Email xác nhận vé cho đơn online đã chốt và đơn quầy có thành viên được gửi sau commit, chỉ một lần ở nhánh tạo mới; retry không gửi lặp, khách vãng lai không có email thì không gửi. Khách đăng nhập có thể gửi lại từ lịch sử vé, giới hạn 3 lần/10 phút, chỉ cho đơn của mình còn vé đã thu và chưa hủy; email gồm phim/rạp/phòng/suất/ghế/combo còn hiệu lực, mã công khai và liên kết xem QR. Khoản thu chung được phân bổ cho bắp nước nay cũng được nhận là đã trả; tổng đơn được ghi là lúc thanh toán để không nhầm sau hoàn một phần. In/in PDF vé và camera quét QR đã triển khai, check-in trùng qua hai HTTP server trên MySQL QA đã kiểm. Còn cấu hình và giao nhận SMTP thật, camera phần cứng, nhiều trình duyệt và kiểm dữ liệu nguồn. |
| PAY-01 | IN_PROGRESS | Demo chỉ hoạt động khi bật ở local/testing. VNPay đã có checkout sau cờ cấu hình/merchant/HTTPS, attempt chờ, IPN kiểm chữ ký và chốt đơn, return chỉ đọc trạng thái. Callback trùng, đến muộn sau thất bại và mã 07 bị nghi ngờ trừ tiền được ghi nghĩa vụ xử lý; mã giao dịch thiếu có thể bổ sung từ IPN/QueryDr ký hợp lệ mà không phát vé. QueryDr mặc định chỉ đọc. MySQL QA HTTP đã kiểm hai IPN cùng lúc (`00`/`02`), hai POST mở checkout cùng phiên dùng một reference, và IPN tranh checkout: deadlock 1213 được retry, không còn 500, chỉ một đơn/vé/khoản thu. Chưa có merchant sandbox, đối đầu hoàn tiền và audit production nên phương thức thật vẫn tắt. Nguồn chưa migrate. |
| REF-01 | IN_PROGRESS | Tách duyệt/xác nhận chi và giữ chứng từ. Khoản thu gộp có sổ phân bổ bất biến, form quản lý kèm chứng cứ, giới hạn hoàn theo từng vé/đơn bắp nước, nghĩa vụ khi hủy suất và báo cáo doanh thu theo từng phần. Hai ghế cùng khoản thu nay được nhận là đã thanh toán ở admin/khách, check-in và no-show. Khoản thu cũ chưa phân bổ được phát hiện chuyển sang nhóm chờ đối soát thay vì gán hết cho phim neo. MySQL QA HTTP đã kiểm cả duyệt hoàn tranh check-in vé và duyệt hoàn tranh giao một món bắp nước với hai thứ tự thắng; không có trạng thái kép. Còn chứng từ nguồn, merchant sandbox và audit toàn tuyến. |
| POS-01 | IN_PROGRESS | Màn hình bán vé có chế độ chỉ bắp nước, bán vé, hoặc vé kèm combo; giỏ chỉ bắp nước không tạo vé và đã có thành viên/ưu đãi/Stars/hóa đơn. Tiền mặt và chuyển khoản VietQR dùng được; chuyển khoản kiểm tài khoản/số tiền/xác nhận và không vào két tiền mặt. Giá xu chính xác ở giỏ bắp nước riêng, giá kèm vé làm tròn theo backend vé; QR chặn tổng lẻ dưới 1 đ. Phiếu nhận bắp nước độc lập có QR/snapshot món/giá, chỉ in khi đã thanh toán và số tiền khớp. PDF QA một trang, mobile 390 px không tràn ngang, console sạch; browser QA đã tạo đơn thành viên giảm mã và cộng Stars đúng. Còn service giỏ chung và MySQL QA HTTP. |
| FOOD-01 | VERIFIED | Giao toàn đơn, giao một món và giao thành phần đều khóa đơn rồi dòng hàng, kiểm số lượng trước khi ghi sổ. SQLite kiểm 2 combo gồm 1 bắp + 2 nước/đơn vị, giao từng phần và chặn vượt. MySQL QA kiểm hai tiến trình controller và ba vòng HTTP hai web server cho cả ba thao tác: một thành công, một bị từ chối, mỗi ca chỉ 1 dòng sổ và giao 1/1; vòng cuối thấy hai transaction thực sự chờ khóa cùng đơn. HTTP quyền rạp 403, thiếu CSRF 419. Phạm vi VERIFIED là giao hàng đồng thời trên QA, không bao gồm toàn bộ kho/giá vốn của giai đoạn 8. |
| INV-01 | IN_PROGRESS | Có ledger và số dư theo rạp, công thức đã xác nhận, trừ tồn trong ba luồng bán, nhập/xuất/hao hụt/kiểm kê/điều chuyển, giá vốn chuẩn và snapshot. Ngưỡng cảnh báo tồn thấp riêng từng rạp/SKU. Báo cáo chỉ đọc so số dư với ledger và nguồn đơn/điều chuyển. SQLite 536 bài và browser QA kho đạt; MySQL QA hai tiến trình tranh một đơn vị tồn: một thành công, một bị từ chối. Còn giá vốn thực theo phiếu nhập, hoàn tồn có điều kiện, chứng từ giấy và race toàn luồng checkout. |
| MEM-01 | IN_PROGRESS | Đã tách điểm xét hạng khỏi Stars khả dụng, lưu điểm hạng/đơn vị tích điểm trên invoice và thu hồi riêng khi hoàn. Trang thành viên hiển thị số lượt mua vé đã thanh toán và tổng chi tiêu hợp lệ sau hoàn. Lệnh đối soát Stars lịch sử chỉ đọc đã kiểm trên SQLite và MySQL QA. Schema lô/sự kiện Stars đã tạo trên QA, tắt mặc định, không đổi số dư cũ; migration chặn MyISAM và khóa chính sai kiểu trước DDL, rollback chặn khi có lô. Full SQLite 709 test/6.153 assertion trước khi thêm test uniqueness sự kiện (test tập trung 4/18 đạt); chưa đối chiếu MySQL nguồn, chưa tạo opening lots, chu kỳ hạng/đổi điểm/hết hạn và các quyền lợi còn thiếu. |
| PRO-01 | IN_PROGRESS | Đã thêm đơn tối thiểu, trần giảm, rạp, ngân sách, ưu tiên và quyền cộng dồn ưu đãi hạng cho một mã/đơn. Quote chung online/quầy; invoice tách giảm hạng/mã; online ghi payment combo riêng. Đơn quầy 0 đ ghi `complimentary`. MySQL QA hai tiến trình tranh một lượt và ngân sách: một thành công, một bị từ chối. Còn race toàn luồng checkout, đối chiếu dữ liệu nguồn trước triển khai và chính sách hoàn mã. |
| SHOW-01 | IN_PROGRESS | Tạo/sửa/sao chép suất chiếu kiểm phòng hoạt động, đủ thời lượng phim và khóa phòng khi kiểm trùng lịch. Hủy suất có vé nay tạo yêu cầu hoàn rõ phân bổ hoặc ngoại lệ cần đối soát; chặn check-in/no-show sai, chặn mở lại. Còn hoàn food, ngoại lệ khoản thu legacy, quy tắc quảng cáo/dọn phòng/giờ hoạt động và MySQL QA race. |
| PRICE-01 | IN_PROGRESS | Đã có bảng quy tắc giá, ưu tiên/cộng dồn, phạm vi rạp/phòng/định dạng/ghế/ngày/giờ/ngày lễ/thành viên và bán trước; website/quầy dùng cùng engine và vé mới lưu snapshot. Quầy từ chối số tiền preview cũ. Còn xác minh nhóm trẻ em, học sinh/sinh viên, U22 theo chứng cứ, preview đầy đủ, audit hiệu năng và MySQL QA. |
| RBAC-01 | IN_PROGRESS | Dashboard/XLSX, payment cũ, quyền sửa tài khoản VietQR và ca thu ngân sau khi chuyển rạp đã sửa. Đơn bắp nước legacy không có `order_id`/`ticket_id` còn phụ thuộc rạp hiện tại của người bán; cần đối soát nguồn trước khi gán rạp cố định và siết quyền/báo cáo. |
| REP-01 | IN_PROGRESS | Dashboard thẻ/biểu đồ/rạp/phương thức/XLSX trừ refund có chứng từ, cộng bắp nước, fallback ngày tạo. Khoản thu có phân bổ được chia đúng vé và bắp nước, không cộng đúp capture; báo cáo đếm capture duy nhất dù có hai ghế. Khoản thu gộp chưa phân bổ có nhóm chờ đối soát riêng trên báo cáo/dashboard/XLSX, không gán nhầm doanh thu phim neo; dashboard vẫn đếm giao dịch đã trả. Lọc phim ở lịch sử thanh toán tìm cả vé thứ hai được phân bổ. MySQL QA chứng minh 120.000 đ chưa phân bổ không vào vé/food/phim; sau phân bổ và hoàn vé 80.000 đ + food 40.000 đ ròng 0. Còn giao dịch mồ côi khó nhận diện và audit XLSX nhiều phạm vi. |
| UI-01 | IN_PROGRESS | Browser QA SQLite riêng đã kiểm luồng quầy thành viên + vé 0 đ và trang kho với giá vốn, đối soát, ngưỡng cảnh báo tồn thấp. Trang kho ở viewport 390×844 không tràn ngang, console của luồng kho sạch. Còn các luồng desktop/mobile và accessibility khác. |
| SEC-01 | IN_PROGRESS | Đã phát hiện và chặn tên phim thoát khỏi JSON-LD script ở trang chủ bằng mã hóa ký tự HTML; test đỏ/xanh và full SQLite 581 test/5.240 assertion đạt. Còn audit SQL injection, upload, IDOR, session, rate limit, dependencies và audit log tài chính. |
| QA-01 | IN_PROGRESS | Full SQLite suite ngày 10/12: 702 test/6.090 assertion sau ca bán lại ghế. MySQL QA cổng 3318 đã kiểm tranh check-in, giao bắp nước, IPN và mở checkout qua hai web server HTTP; hai POST cùng phiên dùng một pending attempt, IPN tranh checkout phát sinh deadlock thật nhưng retry trả về nghiệp vụ và chỉ một đơn/vé/khoản thu. Check-in vé và giao một món bắp nước, mỗi luồng tranh duyệt hoàn đã kiểm hai chiều thắng/thua qua HTTP, không có trạng thái kép. Clone từ dump trước đó đã kiểm race phân bổ/duyệt/chi, báo cáo/dashboard và browser hoàn tiền. Còn merchant sandbox, checkout đối đầu refund và audit production. Nguồn chưa migrate. |

## Ưu tiên giao diện khách và inventory ngày 11/12/2026

- Theo yêu cầu nghiệm thu từng phần, kế hoạch `docs/superpowers/plans/2026-12-11-customer-ui-and-inventory-priority.md` ưu tiên UI khách và kho trước các nhóm khác. Phần Stars mới có schema tắt mặc định; test mở lô chưa triển khai đã được dọn, không để test đỏ trong repo.
- Header khách thay `div role=button` chứa liên kết bằng nút tài khoản thật và menu cùng cấp; JS giữ `aria-expanded`, đóng Escape, trả focus. Playwright trên SQLite QA riêng xác nhận click, Enter và Escape; mobile 390 px có `scrollWidth=375`, menu không tràn ngang. Tải lại trang sau đăng nhập có 0 lỗi console. Đây mới là một checkpoint UI, chưa nghiệm thu toàn bộ website khách.
- InventoryService nay từ chối biến động `return` chưa có nghiệp vụ xác minh hàng chưa chế biến; báo cáo lịch sử vẫn đọc dòng hoàn tồn cũ. Test đỏ→xanh; `InventoryServiceTest` 13/50, Blade cache, JS/PHP syntax và diff check đạt. Chưa xây luồng hoàn tồn có chứng từ, giá vốn phiếu nhập hoặc race toàn checkout; INV-01 vẫn IN_PROGRESS.

## Nhật ký PRICE-01 ngày 05/12/2026

- Migration `2026_12_05_000005_create_ticket_price_rules.php` và `2026_12_05_000006_add_ticket_pricing_snapshot.php` chỉ áp dụng trong SQLite test/QA riêng; chưa chạy MySQL nguồn. Rule mặc định tắt, không backfill giá vé cũ. Rollback snapshot từ chối nếu đã có dữ liệu.
- Engine trả giá theo số nguyên xu, chọn quy tắc ưu tiên cao rồi cộng các quy tắc đánh dấu `stackable`; quy tắc có điều kiện lạ bị bỏ qua an toàn. Điểm bán và website làm tròn từng giá ghế về VND trước khi cộng để khớp QR/tổng thu hiện có.
- Admin có trang bảng giá, giới hạn manager ở rạp được phân công. Browser QA phát hiện ô ngày lễ rỗng chặn lưu; đã thêm test đỏ rồi sửa. Bước combo online trước đây còn tính `số ghế × giá cơ bản`; nay lấy cùng `BookingService` với checkout.
- Giá được tính lại ở transaction cuối; vé mới lưu base, phụ thu, điều chỉnh, rule IDs và giá VND đã quote. Trang chi tiết dùng phụ thu snapshot thay vì phụ thu ghế hiện tại. Quầy gửi `quoted_amount` và từ chối nếu giá/ưu đãi đổi trước khi thu.
- Test liên quan 103 passed/1.005 assertion; full SQLite sau tích hợp 488 passed/4.826 assertion. Blade cache, PHP/JS lint, Vite build và `git diff --check` đạt. Browser QA SQLite riêng bật rule 50.000 đ cho TD Cinema Cao Lỗ; ghế A2 trên quầy hiện 50.000 đ và hidden quoted amount 50.000; console 0 lỗi.
- Còn thiếu: xác minh điều kiện tuổi/học sinh/U22 trước khi cấp giá ưu đãi; màn hình preview thứ tự rule rõ hơn, xét giá theo thời điểm giao dịch so với suất, test đổi giá giữa bước thanh toán online và callback thật, MySQL QA/race test, đối soát và hiệu năng. Không tuyên bố Stage 4 hoàn tất.

## Nhật ký browser QA ngày 05/12/2026

- Dùng database `storage/app/qa/browser.sqlite` độc lập với MySQL nguồn; kiểm `database.default=sqlite` và đường dẫn connection trước khi migrate/seed demo. PHP built-in server chạy trên `127.0.0.1:8788` với session/cache file và cờ demo chỉ trong tiến trình QA.
- Trên trình duyệt, admin demo mở ca tại TD Cinema Cao Lỗ, tạo mã QA100 giảm 100% trong QA, chọn phim Kung Fu Panda 4, suất 06/12/2026 10:00, ghế A1, thành viên Nguyễn Văn A và áp mã. Giao diện chọn rạp đang trực tự động; tổng 80.000 đ giảm về 0 đ, không đòi thu tiền.
- Xác nhận tạo vé #2 thành công. Chi tiết vé ghi phương thức `Đơn 0 đ (ưu đãi)`, mã QA100 giảm 80.000 đ, tổng 0 đ. Browser console sau luồng 0 lỗi/0 cảnh báo; viewport 390×844 tại trang chi tiết không tràn ngang. Chưa kiểm MySQL QA hoặc nhiều người bán đồng thời.

## Nhật ký PRO-01 ưu tiên và cộng dồn ngày 05/12/2026

- Migration `2026_12_05_000004_add_promotion_stacking_priority.php` thêm `priority`, `stack_with_membership` (mặc định không cộng dồn), snapshot giảm hạng/mã trên invoice. Chưa chạy trên MySQL nguồn. Mã ưu tiên cao được gợi ý trước; tối đa một mã mỗi đơn.
- Hàm quote chung áp dụng ưu đãi hạng trên tổng vé + combo; nếu mã cho cộng dồn, mã giảm trên phần còn lại. Đơn tối thiểu kiểm trên giá gốc, ngân sách chỉ trừ phần giảm của mã. Online và quầy đều kiểm lại trong transaction cuối.
- Rà độc lập phát hiện online gán cả tiền combo vào payment vé và chi tiết vé quầy mất hiển thị giảm giá. Đã thêm payment bắp nước riêng, tách số thu vé/food theo cùng quote; chi tiết vé hiện snapshot hai khoản giảm. Test kiểm doanh thu vé 43.200 đ + food 14.400 đ = 57.600 đ cho đơn online mẫu, và chi tiết quầy 9.000 đ + 16.200 đ giảm.
- Full SQLite 469 test/4.711 assertion đạt sau cập nhật test cũ vốn đòi food order không có payment riêng. Sau đó thêm luồng đơn 0 đ: quầy không đòi QR/chứng nhận chuyển khoản và ghi payment `complimentary` 0 đ, ngân sách voucher vẫn trừ đúng; full SQLite 470 test/4.717 assertion. Giao diện thông báo rõ không cần thu tiền khi tổng sau ưu đãi bằng 0. Chưa kiểm tra tương tác giao diện trên trình duyệt với MySQL QA.

## Nhật ký rà doanh thu và hoàn lẻ ngày 05/12/2026

- Báo cáo lọc phim từng cộng food payment của phim khác và bắp nước không gắn phim; nay chỉ tính food payment có vé thuộc phim được lọc. Nhãn giao dịch/giá trị combo không còn gọi nhầm mọi đơn là “độc lập” hoặc mọi tổng combo là trước giảm.
- Đơn quầy 0 đ không chấp nhận khoản tiền mặt/chuyển khoản dương còn sót từ preview cũ; thu ngân phải đối chiếu lại. Hủy vé đã thu 0 đ chuyển thẳng trạng thái, không tạo yêu cầu hoàn 0 đ không thể duyệt.
- Giá vé online với nhiều ghế nay lưu giá thật của từng ghế và chia khoản thanh toán vé theo tỷ lệ giá ghế, giữ phần dư ở vé cuối; hoàn lẻ ghế phụ thu lấy đúng khoản đã thu. Quote không tạo khoản food âm khi giá thành phần có số lẻ xu; tổng phần thu vẫn bằng tổng đơn đã làm tròn VND.
- Chi tiết vé quầy cũ chưa có snapshot khuyến mãi vẫn hiển thị khoản ưu đãi hạng đã được lưu. Full SQLite 473 test/4.754 assertion; Blade cache, Vite build, JS/PHP syntax và `git diff --check` đạt. Chưa chạy trên MySQL QA/source.

## Nhật ký nhóm DB-01

- File: `app/Services/DataReconciliationService.php`, `app/Support/MoneyAmount.php`, `app/Services/OrderBackfillService.php`, `routes/console.php`, `tests/Feature/DataReconciliationTest.php`, `tests/Feature/OrderBackfillTest.php`, tài liệu thư mục này.
- Lý do: cần báo cáo dữ liệu lịch sử lặp lại được và loại phép tính tiền bằng `float` trong backfill.
- Migration mới: không có. Dữ liệu nguồn: chỉ đọc, không sửa.
- Kết quả: xem `13-final-verification.md`.
- Vấn đề mở: 8 order lệch, orphan, 2 order invoice chưa thu, backup nhất quán, MySQL QA và các P0 còn lại.

## Nhật ký BK-01 ngày 05/12/2026

- `BookingController::checkout` và `hold` từ chối suất đã qua giờ bắt đầu, khớp với bước xác nhận thanh toán và luồng tại quầy.
- `PromotionCheckoutTest` chạy đỏ (trang chọn ghế trả 200 thay vì 404) rồi xanh sau sửa. `CounterSalesTest` mới kiểm tra xung đột ghế giữa hai kênh theo thứ tự tuần tự.
- Full PHPUnit trên SQLite `:memory:`: 435 test, 4.473 assertion đạt. Đây chưa phải bằng chứng an toàn khi hai giao dịch MySQL đồng thời; ràng buộc unique/transaction đã được rà mã nhưng vẫn cần race test trên QA clone.

## Nhật ký BK-02 ngày 05/12/2026

- Migration mới chỉ thêm giá trị enum `no_show`; không tự cập nhật vé lịch sử và chặn rollback nếu đã có vé `no_show`.
- `TicketExpiryService` chuyển vé có payment paid (kể cả ticket còn `pending`) sang `no_show` sau suất, giữ `active_claim=1`; vé chưa thu chuyển `cancelled` với ghi chú quá hạn. Vé đã check-in và vé hủy lịch sử không đổi.
- Admin có lọc/đếm riêng; khách thấy “Không đến”; dashboard, báo cáo và phim lưu trữ vẫn tính vé đã thu, báo cáo có thêm số vé không đến.
- Test đỏ/xanh cho chuyển trạng thái và báo cáo; full PHPUnit SQLite 439 test/4.498 assertion, Blade cache, PHP lint và `git diff --check` đạt. Chưa áp dụng migration hoặc xác minh trên MySQL nguồn/QA.

## Nhật ký DB-01 mở rộng ngày 05/12/2026

- `DataReconciliationService` thêm kiểm tham chiếu thiếu ở `tickets.showtime_id`, `payments.food_order_id` và các liên kết chính của order, phim, rạp, suất, người dùng. Báo cáo chỉ đọc và trả tối đa 100 ID ví dụ mỗi loại.
- Test SQLite tạo orphan có chủ đích bằng FK hoãn trong transaction test, xác nhận hai tham chiếu mới được báo và không có ghi sửa. Full PHPUnit 440 test/4.502 assertion đạt.
- Lệnh `cinema:reconcile --json` trên nguồn cổng 3308 thất bại vì kết nối bị từ chối; chưa có số liệu MySQL mới. Không chạy migration hay backfill nguồn.

## Nhật ký RBAC-01 ca thu ngân ngày 05/12/2026

- Khi nhân viên chuyển rạp trong lúc ca cũ còn mở, trang ca thu ngân trước đây hiển thị tên rạp cũ và số tiền trong két. Hai form bán vé/bắp nước cũng hiển thị ca cũ, dù backend không cho dùng ca đó tại rạp mới.
- Ba trang nay chỉ nhận ca đang mở thuộc rạp được phân công. Nếu ca cũ chưa đóng, chúng hiển thị thông báo liên hệ quản trị viên và khóa thao tác bán hàng; quản trị viên đối soát/đóng ca cũ theo luồng hiện có. Không tự đóng ca hoặc thay đổi tiền.
- Test `CashierShiftTest::test_reassigned_cashier_cannot_view_the_previous_cinemas_open_shift` tái hiện lỗi đỏ trước sửa, sau đó đạt trên SQLite. Quyền đóng ca cũ vẫn trả 403; mở ca mới bị chặn cho đến khi ca cũ được đóng.
- Full SQLite suite sau sửa đạt 441 test/4.518 assertion; Blade cache, PHP lint và `git diff --check` đạt.

## Nhật ký POS-01 tiền bắp nước độc lập ngày 05/12/2026

- Luồng bán bắp nước tại quầy trước đây cộng giá bằng `float`. Nay cộng từng đơn giá theo số nguyên xu, so tiền khách đưa theo xu, lưu tổng/thối/giá dòng hàng theo chuỗi thập phân chuẩn. Không thay đổi bản ghi cũ.
- Test mới xác nhận hai sản phẩm giá lẻ vẫn tạo tổng đơn, payment, đơn bắp nước và tiền thối đúng đến xu. Bộ `CounterSalesTest` đạt 39 test/479 assertion; full SQLite suite 442 test/4.524 assertion, Blade cache, PHP lint và `git diff --check` đạt.

## Nhật ký DB-01 đơn bắp nước thiếu căn cứ rạp ngày 05/12/2026

- Các đơn cũ không có `order_id` lẫn `ticket_id` đang được phân rạp bằng `seller.cinema_id`, một trường thay đổi khi nhân viên chuyển rạp. Quy tắc này hiện ảnh hưởng danh sách, chi tiết, thanh toán, báo cáo và dashboard.
- Báo cáo đối soát chỉ đọc thêm `food_orders_without_cinema_anchor` với tổng số và tối đa 100 ID ví dụ. Test đỏ/xanh xác nhận phát hiện đơn loại này mà không thay dữ liệu. Chưa gán rạp tự động hoặc siết quyền vì điều đó có thể làm mất doanh thu khỏi báo cáo rạp trước khi xác minh lịch sử nguồn.
- Bước tiếp: lấy snapshot MySQL nhất quán, đối chiếu mỗi đơn với chứng từ/ca/fulfillment nếu có; lưu rạp gốc bất biến sau khi QA clone chứng minh được mapping; với đơn không chứng minh được, tách danh sách cần xử lý thủ công trước khi đổi bộ lọc vận hành.
- Full SQLite suite sau thay đổi đạt 443 test/4.526 assertion; PHP lint và `git diff --check` đạt.

## Nhật ký MEM-01 schema vòng đời Stars ngày 11/12/2026

- Thêm policy `point_lifecycle_enabled=false`, `pending_days=0`, hạn dùng để trống; lot và event có khóa nguồn duy nhất. Không thay `users.points`, `tier_points` hoặc nghiệp vụ tích/tiêu điểm hiện tại. Rollback từ chối nếu có lot/event hoặc policy khác mặc định.
- SQLite `MembershipPointSchemaTest` 4 test/18 assertion kiểm giá trị mặc định, nguồn duy nhất và rollback. MySQL QA clone giữ 120 user, tổng Stars/tier cùng 1.040 trước-sau migration, 0 lot/event; fixture MyISAM hoặc khóa signed bị từ chối trước DDL. Sau sửa fixture, migration thành công, rollback khi có lot bị từ chối mà vẫn giữ lot và record migration. QA MySQL đã tắt.
- Full SQLite 709 test/6.153 assertion trước khi thêm một test event uniqueness; test tập trung mới đạt. Pint 3 file, `php -l` migration, `git diff --check` đạt. Còn opening lots trên clone, logic pending/release/expiry/refund/redemption, và đối soát MySQL nguồn; MEM-01 vẫn IN_PROGRESS.

## Nhật ký MEM-01 đối soát Stars lịch sử ngày 11/12/2026

- Thêm `membership:audit-points --json` và `MembershipPointReconciliationService` chỉ đọc để đối chiếu số dư `users.points` với tổng ledger theo tài khoản, phân loại chênh dương/âm và invoice có `points_earned` nhưng thiếu dòng ledger, kể cả invoice thiếu chủ. Không gán chênh thành opening lot hoặc suy diễn hạn dùng.
- Review phát hiện và đã sửa ba điểm: hỗ trợ kiểm isolation trên MySQL/MariaDB, từ chối nếu một trong ba bảng không phải InnoDB, truy vấn ledger theo từng lô tối đa 500 user ID để tránh tổng hợp lại toàn bảng mỗi trang. SQLite kiểm 501 thành viên qua hai trang và đầu ra JSON; full 706 test/6.136 assertion.
- MySQL QA riêng cổng 3318: 41 khách, 1.040 Stars số dư và 1.040 Stars ledger, 0 chênh, 0 invoice thiếu ledger; các tổng users/ledger/invoices trước-sau không đổi. Runner yêu cầu cờ riêng và datadir QA; READ COMMITTED, MyISAM bị từ chối; fixture QA InnoDB chạy. `EXPLAIN` dùng index user_id. QA server đã tắt. Chưa đối chiếu nguồn 3308 hoặc tạo lô điểm lịch sử.

## Nhật ký MEM-01 tổng chi tiêu hợp lệ ngày 11/12/2026

- Trang thành viên đọc số dư `users.total_spent` qua `MembershipService::summary`, chuyển sang số nguyên xu và hiển thị đến phần lẻ nếu có. Không cộng lại payment thô để tránh đếm đôi khoản thu gộp hoặc bỏ sót hoàn tiền/bắp nước.
- Test checkout thật xác nhận chưa thu không cộng, sau thu 133.000 đ; duyệt hoàn giảm 80.000 đ về 0; định dạng 120.000,25 đ và trang guest được kiểm. Bộ liên quan 45 test/404 assertion, full SQLite 704/6.112 sau xử lý model mới chưa nạp default database; Blade cache, Vite build, PHP lint và diff check đạt. Review độc lập không có lỗi cần xử lý trong phạm vi này.
- Chưa đối chiếu `users.total_spent` lịch sử MySQL nguồn với chứng từ/payment/refund; không tuyên bố số dư nguồn đã sạch.

## Nhật ký MEM-01 lượt mua vé ngày 11/12/2026

- `MembershipService::paidBookingCount` đếm lượt mua vé đã thanh toán theo `order_id`; vé legacy thiếu order tính từng vé. Chỉ vé của thành viên có payment `paid`/`refunded` trực tiếp hoặc capture tương ứng được phân bổ cho vé mới được tính. Vé hoàn sau khi mua vẫn nằm trong lịch sử mua, kể cả payment legacy đổi thành `refunded`.
- Trang thành viên hiển thị chỉ số riêng cạnh Stars và chú thích phạm vi thời gian; khách chưa đăng nhập không thấy chỉ số. Test đỏ trước sửa rồi xanh, bộ thành viên 17 test/168 assertion, full SQLite 703 test/6.096 assertion; Blade cache, Vite build, PHP lint và diff check đạt.
- Chưa đối chiếu dữ liệu lịch sử MySQL nguồn; chưa xử lý chu kỳ hạng, Stars chờ/hết hạn, đổi điểm, quà sinh nhật và voucher cá nhân.

## Nhật ký MEM-01 rà mã ngày 05/12/2026

- `MembershipService::award` khóa dòng user trong transaction trước khi kiểm ledger và cộng điểm; migration tạo unique `membership_transactions.invoice_id`. `reverseForRefund` được gọi bên trong transaction duyệt hoàn, khóa dòng user và ledger có unique `refund_request_id`.
- Tại thời điểm rà, hạng còn phụ thuộc số điểm khả dụng và thiếu snapshot tỷ lệ tích điểm; nhóm sửa ngay bên dưới giải quyết phần mã nguồn đó. Chưa kết luận an toàn cạnh tranh thực tế trên MySQL vì chưa có QA clone/race test.

## Nhật ký MEM-01 tách điểm xét hạng ngày 05/12/2026

- Migration `2026_12_05_000001_separate_membership_tier_points.php` thêm `users.tier_points` (có thể âm nội bộ để ghi nợ điểm hạng), `invoices.tier_points_earned`, `invoices.membership_earn_unit` và `refund_requests.tier_points_reversed`. Dữ liệu cũ được khởi tạo điểm hạng bằng số dư Stars hiện tại để giữ nguyên hạng; refund cũ chuyển số điểm đã thu hồi. Không chạy migration trên MySQL nguồn.
- Hạng, giảm giá theo hạng và quà theo mốc hạng đọc chỉ số mới; số dư Stars vẫn hiển thị riêng. Cộng điểm/hoàn tiền cập nhật hai chỉ số trong transaction, lưu đơn vị tích điểm tại lúc mua để hoàn một phần không phụ thuộc cấu hình mới. Schema cũ chưa có cột tiếp tục dùng hành vi cũ; schema cập nhật dở sẽ từ chối giao dịch.
- Test đỏ/xanh cho hạng/ưu đãi khi hai số điểm khác nhau, snapshot khi cộng, hoàn một phần sau đổi tỷ lệ, rollback an toàn. Full SQLite suite sau sửa cuối 447 test/4.561 assertion đạt; Blade cache, PHP lint và `git diff --check` đạt.
- Giới hạn: invoice cũ không có snapshot `membership_earn_unit` nên hoàn một phần vẫn dùng tỷ lệ hiện hành cho bản ghi cũ; phải đối chiếu lịch sử trên QA clone trước khi gán giá trị. Chưa hỗ trợ dùng điểm, điểm hết hạn, chu kỳ hạng và kiểm thử MySQL đồng thời.


## Nhật ký PRICE-01: số tiền xác nhận và snapshot vé ngày 06/12/2026

- Online lưu số tiền xác nhận trong phiên demo và đối chiếu lại bên trong transaction cuối trước khi tạo Order. Nếu bảng giá, giá combo hoặc ưu đãi đổi, giao dịch dừng với thông báo kiểm tra lại tiền; không phát vé theo giá mới âm thầm. Form gửi thêm tổng tiền khách đã thấy và backend kiểm lại khi xác nhận.
- Vé online và quầy mới lưu paid_cents, discount_cents theo từng ghế cùng snapshot quy tắc giá. Lưu khoản giảm hạng/mã ở cấp đơn với tên order_* để không nhầm với phần phân bổ vé khi đơn có bắp nước. Chi tiết admin hiển thị giá gốc, giảm được phân bổ và thực thu.
- Test đỏ trước sửa cho giá đổi sau xác nhận và snapshot thiếu tiền thực thu; sau sửa hai bộ checkout/quầy đạt 97 bài/992 assertion. Full PHPUnit SQLite in-memory đạt 495 bài/4.862 assertion; php -l 3 controller, node --check, Blade cache, Vite build và git diff --check đạt. Build có cảnh báo dữ liệu Browserslist/Baseline cũ.
- Chưa chạy migration mới trên MySQL nguồn, chưa có MySQL QA clone/race test. Adapter payment thật vẫn chưa triển khai; online hiện chỉ là demo trong local/testing.

## Nhật ký SHOW-01 ngày 06/12/2026

- Đã kiểm tra bằng test đỏ rồi sửa: phòng bảo trì bị từ chối khi tạo suất active; suất ngắn hơn thời lượng phim bị từ chối; suất cancelled không còn chiếm phòng; sao chép lịch bỏ qua phòng mới chuyển bảo trì.
- Tạo/sửa/sao chép lấy khóa dòng phòng, sau đó kiểm trùng lịch bằng locking read và ghi trong cùng transaction. Sửa lịch còn đọc lại suất dưới khóa và kiểm vé đã phát hành. Bộ lịch liên quan 9 bài/60 assertion; full SQLite 499 bài/4.875 assertion, PHP lint và diff check đạt.
- Chưa có MySQL QA clone để kiểm hai quản trị viên chạy đồng thời. Chưa hoàn tất buffer quảng cáo/dọn phòng, giờ rạp, tương thích định dạng và quy trình hủy suất có giao dịch; giữ SHOW-01 đang triển khai.

## Nhật ký INV-01 bước đầu ngày 06/12/2026

- Thêm mã nguyên liệu, số dư theo rạp, ledger biến động bất biến trong model và định lượng sản phẩm; dùng số nguyên phần nghìn đơn vị, không dùng float để trừ tồn. Migration mới chỉ chạy trên SQLite kiểm thử; không áp dụng MySQL nguồn.
- Đơn bắp nước riêng tại quầy, combo kèm vé quầy và combo online dùng chung InventoryService trong transaction tạo đơn. Thiếu nguyên liệu làm rollback đơn, vé, payment và biến động. Dòng hàng mới lưu recipe_snapshot; đổi định lượng sau bán không sửa snapshot cũ.
- Admin có trang Quản lý kho theo nhận diện trang hiện tại: xem tồn/lịch sử theo rạp, nhập/xuất/hao hụt có người-lý do-thời gian, thêm nguyên liệu và cấu hình định lượng cho đơn mới. Quyền inventory.manage mặc định cho quản lý, không mở cho nhân viên thường; chỉ super admin đổi danh mục/định lượng dùng chung.
- Sản phẩm cũ chưa có recipe vẫn bán như trước, không suy đoán tồn lịch sử. Cần cấu hình định lượng và số đầu kỳ có chứng từ trước khi bật theo dõi đầy đủ. Chưa có kiểm kê, điều chuyển, ngưỡng cảnh báo, giá vốn, giới hạn vận hành theo rạp cho mọi SKU và kiểm thử MySQL đồng thời.
- Test nền kho/admin/ba luồng bán đỏ→xanh. Full SQLite 512 bài/4.946 assertion; Blade cache, Vite build, PHP lint và diff check đạt. Review độc lập đang thực hiện.
- Rà INV-01: migration kho mới chỉ định InnoDB để khóa hàng trên MySQL; tên SKU có unique index. Công thức sản phẩm được thay toàn bộ trong một transaction và đánh dấu đã xác nhận. Sản phẩm có công thức chưa xác nhận hoặc rạp chưa có tồn đầu kỳ bị chặn khi thanh toán. Kiểm kê nhập số thực đếm, ghi chênh lệch có dấu vết, hỗ trợ chênh lệch 0 và chống gửi lại cùng mã. Full SQLite 518 test/4.972 assertion, Blade cache và diff check đạt. Chưa kiểm tra MySQL QA/race và browser QA.

- INV-01 điều chuyển: hai biến động chuyển ra/chuyển vào ghi trong một transaction, khóa hai kho theo thứ tự rạp; thiếu tồn thì rollback cả hai, gửi lại cùng mã không trừ lần hai. Chỉ super admin được điều chuyển giữa rạp. 19 test kho/84 assertion, full SQLite 521 test/4.989 assertion, Blade cache và Vite build đạt. MySQL QA/race và browser QA còn mở.

- INV-01 cảnh báo: trang kho theo rạp phân biệt chưa ghi tồn đầu kỳ, còn hàng và tồn 0; khi tồn 0 hiện cảnh báo số nguyên liệu đã hết. Full SQLite 522 test/4.994 assertion, Blade cache đạt. Chưa có ngưỡng tồn thấp tùy chỉnh hay kiểm tra giao diện browser thực tế.

## Nhật ký giá vốn chuẩn ngày 06/12/2026

- Super admin cấu hình giá vốn chuẩn cho từng sản phẩm ở trang kho. Giá trị được xác thực theo số nguyên xu; để trống khi chưa có chứng từ, không suy đoán dữ liệu cũ. Ba luồng bán bắp nước chốt giá vốn vào từng dòng đơn. Đổi giá vốn danh mục sau bán không thay snapshot cũ.
- Chi tiết đơn bắp nước chỉ hiện tổng giá vốn khi mọi dòng đều có snapshot, nếu thiếu sẽ hiện “Chưa đủ dữ liệu giá vốn”; chỉ super admin xem. Đây là giá vốn chuẩn do quản trị nhập, chưa phải giá vốn thực tế theo lô nhập nguyên liệu.
- RED trước thay đổi, sau sửa 109 test liên quan/1.075 assertion và full SQLite 524 test/5.014 assertion đạt. Blade cache, Vite build, JS syntax và diff check đạt. MySQL QA/browser QA chưa chạy cho phần này.

## Nhật ký đối soát kho và cảnh báo tồn thấp ngày 06/12/2026

- `InventoryReconciliationService` so số dư, tổng ledger và số dư bút toán cuối trong một SELECT, chỉ báo chênh lệch, không sửa dữ liệu. Rà nguồn phát sinh theo yêu cầu đối chiếu snapshot định lượng đơn bắp nước đã thu với bút toán xuất bán, hai vế điều chuyển và biến động thủ công thiếu lý do. Không thể xác minh tính thật của phiếu giấy bên ngoài chỉ bằng dữ liệu hệ thống. Rà chứng từ chạy trong transaction đọc nhất quán trên MySQL khi mở transaction riêng; chưa xác minh race thực tế trên MySQL QA.
- Migration `2026_12_06_000004_add_cinema_low_stock_threshold.php` thêm ngưỡng nullable trên số dư rạp/SKU; null là tắt cảnh báo, tồn 0 luôn là “Hết hàng”. Manager chỉ đặt cho rạp được phân công, không tạo số dư chưa ghi đầu kỳ và không ghi bút toán kho. Rollback từ chối xóa ngưỡng đã cấu hình.
- Test RED cho route cảnh báo, sau sửa 19 test kho/admin kho liên quan đạt 109 assertion. Full PHPUnit SQLite in-memory 536 test/5.073 assertion; Blade cache, Vite build, JS syntax và diff check đạt. Build vẫn cảnh báo bộ dữ liệu trình duyệt cũ, không lỗi biên dịch.
- Browser QA chỉ dùng `storage/app/qa/browser.sqlite`: kiểm migration pending, sao lưu thành `browser-before-threshold-20261206.sqlite`, sau đó mới migrate **SQLite QA**. Qua giao diện nhập QA Bắp Hạt 3 g, đặt ngưỡng 3 g; cảnh báo và dòng trạng thái đều hiện “Sắp hết hàng”. Viewport 390×844 có `scrollWidth=375`, console luồng kho 0 lỗi/0 cảnh báo. Ảnh: `output/playwright/inventory-low-alert-mobile-2026-12-06.png`, `output/playwright/inventory-threshold-form-mobile-2026-12-06.png`. Server QA đã dừng; MySQL nguồn không được migrate/ghi.

## Nhật ký MySQL QA độc lập ngày 06/12/2026

- Nguồn `tdcinema` cổng 3308 đã kết nối lại; chỉ đọc cho thấy 18 bảng MyISAM và 22 bảng InnoDB. Lấy dump nhất quán bằng `mysqldump --lock-all-tables` để tạm dừng ghi trong lúc sao lưu; file `storage/app/qa/source-consistent-20261206.sql` dài 31.771.193 byte, SHA-256 `4f1a9eddfa1f4d2c934fb0c64810b8dc276d39364125faf6a0d3cb913bda7cb9`, được `.gitignore` che. Không đưa mật khẩu vào tham số lệnh/log.
- Restore vào database **mới** `tdcinema_qa_upgrade_20261206`. Báo cáo `cinema:reconcile --json` trên nguồn và QA khớp chính xác `counts`, `amounts`, `issues`, `engines` trước migration. Dry-run migration không thay trạng thái; 13 migration từ 04–06/12 chạy thành công chỉ trên QA. Sau migration, `counts`, `amounts`, `issues` vẫn khớp baseline. Kiểm lại nguồn cho thấy các migration mới vẫn `Pending`.
- Runner `tests/qa/mysql_race.php` từ chối chạy nếu không bật cờ `TD_QA_RACE=1` và database không mang tên `tdcinema_qa_*`. Trên QA, hai tiến trình tranh 1.000 milli-unit tồn (rạp #32, SKU #1): tiến trình giữ khóa thành công 2.046 ms, tiến trình còn lại đợi 1.639 ms rồi bị từ chối; số dư cuối 0, ledger có đúng phiếu nhập và một phiếu xuất. Hai tiến trình tranh một lượt/10.000 đ ngân sách mã (#55): một thành công 2.041 ms, một đợi 1.553 ms rồi bị từ chối; lượt còn 0, ngân sách đã chi 10.000 đ. Các ID này là fixture **chỉ trên QA**, phiếu xuất thử được giữ để truy vết và sẽ hiện là nguồn bán không có đơn trong báo cáo QA sau phép thử.
- Đây là chứng cứ khóa hàng và điều kiện cập nhật trên MySQL QA cho hai điểm tranh chấp tồn/ngân sách; chưa thay thế race test HTTP toàn bộ đặt ghế, thanh toán, check-in và giao từng thành phần. Không chạy `RefreshDatabase` trên clone, không migrate hoặc ghi MySQL nguồn.
- Bổ sung MySQL QA race ghế sau đó: holder chèn vé active nhưng giữ transaction chưa commit, contender chèn cùng suất/ghế và chờ unique lock 1.451 ms rồi bị MySQL từ chối; cuối cùng chỉ một vé active. Lần chạy cuối của runner (sau khi thêm mã thoát lỗi rõ ràng) dùng fixture QA rạp #36/SKU #5/mã #59/suất #249347/ghế #15712, cả ba case đạt. Những lần chạy thử trước để lại fixture QA khác; baseline clone trước race được giữ riêng trong các file JSON. Chưa thử HTTP checkout hai người dùng song song.
- Đối soát nguồn hiện tại và dry-run backfill được ghi đầy đủ ở `docs/td-cinema-upgrade/12-live-reconciliation-2026-12-06.md`. Nguồn vẫn có 8 order invoice khác payment đã thu, 4 payment/2 invoice thiếu order, 5 vé thiếu ghế và 36 ghế thiếu phòng. Không tự sửa các bản ghi này.
- Smoke browser trên MySQL QA đã tải dashboard, ca thu ngân, quản lý vé, bắp nước và kho. Lượt tiếp theo ở `/admin/reports` trả 500 vì MySQL cổng 3308 từ chối kết nối ngay khi đọc bảng `sessions` (SQLSTATE 2002); các service WAMP MySQL/MariaDB đều dừng. Tài khoản hiện tại không mở được service `wampmysqld64`; đã đóng browser/server QA. Đây là gián đoạn hạ tầng, chưa kết luận lỗi truy vấn báo cáo. Cần thử lại báo cáo và phương thức thanh toán khi MySQL hoạt động, không chạy lại migration nguồn.

## Nhật ký POS QA thành viên và migration clone ngày 06/12/2026

- Trên browser SQLite QA riêng, thành viên #4 mua một combo 89.000 đ với HAPPYDAY giảm 17.800 đ: xem trước và invoice đều 71.200 đ, nhận 72.000 đ/thối 800 đ, payment #4 gắn food order #3 mà không gắn vé, Stars và điểm hạng cùng tăng 71. Console 0 lỗi. Không ghi DB nguồn.
- Nhãn “Khách vãng lai” trên POS đã đổi theo chế độ vé/bắp nước; test HTTP thất bại trước sửa rồi đạt, thao tác đổi chế độ browser cho đúng nhãn và action.
- Dịch vụ MySQL đã chạy lại. Sao lưu clone QA trước migration vào `storage/app/qa/mysql-qa-before-pos-migration-20261206.sql` (31.790.575 byte, SHA-256 `e8393c95cebe2763da7e48542729d0fa602c880823b56260790486a19ca827ce`), rồi chạy thành công hai migration `2026_12_06_000005` và `000006` **chỉ trên clone**. `cinema:reconcile --json` sau migration clone ghi ở `storage/app/qa/reconcile-after-pos-migration-20261206.json`. Kiểm `migrate:status` trên nguồn cho thấy cả hai vẫn Pending.
- Còn phải kiểm giao dịch POS qua HTTP trên MySQL QA và rà báo cáo/phương thức thanh toán sau gián đoạn kết nối; không suy rộng từ browser SQLite sang production.

## Nhật ký PAY-01 checkout ngày 07/12/2026

- Tách cổng thật khỏi demo. VNPay chỉ xuất hiện cho khách khi cờ `VNPAY_CHECKOUT_ENABLED` bật, merchant code/secret và URL thanh toán hợp lệ, `APP_URL` HTTPS và phương thức trong admin đã bật. Cờ mặc định tắt; demo tiếp tục chỉ ở môi trường local/testing được bật riêng. Không ghi credential vào source.
- POST thanh toán thật đọc lại giá combo, báo giá vé/ưu đãi, ghế đã bán và giờ bắt đầu trước khi tạo `payment_attempt`. Chuyển tới URL VNPay ký bằng adapter; lặp POST cùng quote dùng cùng reference, attempt đã verified không thể mở thêm lượt thu cho cùng hold. Đơn 0 đ không đi qua VNPay.
- Route browser return yêu cầu đúng khách và chỉ đọc trạng thái attempt/order, không phát hành vé từ tham số redirect. IPN đã xác thực vẫn là đường chốt duy nhất; test mock xác nhận giả responseCode thành công vẫn 0 vé, còn IPN ký đúng mới tạo vé.
- Rà độc lập phát hiện và đã sửa bốn điểm: giá combo có phần lẻ phải gửi đúng số VND đã làm tròn, IPN thành công đến sau callback thất bại phải lưu nghĩa vụ xử lý, hold ghế phải kiểm lại trong transaction mở attempt, và pending không được có link xem vé. Trang web cũng chặn sandbox URL khi `APP_ENV=production`. Theo [bảng mã chính thức VNPay](https://sandbox.vnpayment.vn/apis/docs/bang-ma-loi/), mã `07` báo đã trừ tiền nhưng nghi ngờ gian lận; hệ thống không phát vé và ghi trạng thái cần đối soát thủ công.
- TDD đỏ→xanh; full PHPUnit SQLite `:memory:` 610 test/5.461 assertion, PHP/JS lint, Blade cache, Vite build, route list và `git diff --check` đạt. Browser SQLite QA mở trang pending ở 390×844, `scrollWidth=375`, không link xem vé, console 0 lỗi; fixture đã dọn và server đã dừng. Ảnh `output/playwright/vnpay-pending-mobile-2026-12-07.png`. Chưa có merchant sandbox hoặc HTTP race trên MySQL QA; MySQL service dừng và tài khoản hiện tại không mở được service Windows. Không thay database nguồn.
- Mã VNPay `07` có thể đến mà không có mã giao dịch cổng. Lưu ngay `refund_required` để giữ nghĩa vụ đối soát; bản tin IPN hoặc QueryDr ký hợp lệ đến sau chỉ bổ sung mã giao dịch, không phát vé. Lệnh đối soát chọn cả hồ sơ thiếu mã này, tối đa 3 lần với khoảng chờ; `--run` và scheduler vẫn mặc định tắt. Test riêng đỏ→xanh, nhóm VNPay 56 test/258 assertion đạt; rà độc lập không thấy vấn đề P0/P1 trong phạm vi này.

## Nhật ký BK-002 ngày 07/12/2026

- Tái hiện lỗi bằng test đỏ: khi vé có cả lần thanh toán thất bại và lần đã thu hợp lệ, admin/khách có thể thấy vé “chưa thanh toán”, nút check-in biến mất, hoặc endpoint từ chối; bắp nước gắn vé cũng bị chặn giao. Lỗi phụ thuộc thứ tự hai payment.
- `Ticket::paidPayment` chọn payment `paid` mới nhất trong chính tập payment đã thu; trang vé admin/khách, bộ lọc trạng thái, check-in và kiểm tra giao bắp nước dùng cùng điều kiện. Giữ nguyên các payment lịch sử, không thay tổng tiền hay tự hoàn.
- Test mới kiểm hai thứ tự, lọc “thất bại”, giao combo và check-in. Đơn bắp nước riêng có lần `failed` trước `paid` cũng được đọc đúng ở danh sách, chi tiết, phiếu nhận và thao tác giao; đã tái hiện đỏ→xanh. Full SQLite 612 test/5.492 assertion; Blade cache, Vite build, PHP lint và diff check đạt. Dịch vụ MySQL QA đang dừng nên chưa thử HTTP/race và chưa đụng database nguồn.

## Nhật ký REF-004 ngày 07/12/2026

- Một `RefundRequest` thuộc vé và payment cùng `order_id` trước đây có thể dùng nhầm tiền bắp nước hoặc tiền của ghế khác. Test HTTP đỏ chứng minh admin nhận 302 thành công thay vì 422.
- Review phát hiện thêm ghế chưa thu vẫn mượn được payment ghế khác và khoản thu legacy gộp vé+bắp nước có thể bị hoàn cả phần food. Test đỏ→xanh; duyệt, xác nhận chi và tạo yêu cầu hoàn đều chặn quan hệ sai hoặc khoản chưa phân bổ.
- Khoản thu dùng chung nhiều ghế hiện được giữ để đối soát thủ công; chưa có luồng phân bổ chứng từ để hoàn từng ghế. Đây là P1 còn mở, không tuyên bố REF-01 hoàn tất. `RefundWorkflowTest` 20 test/140 assertion; full SQLite sau SHOW-002 là 618 test/5.527 assertion, Blade cache, Vite build, diff check đạt. Nguồn không bị thay đổi.

## Nhật ký SHOW-002 ngày 07/12/2026

- Suất đã hủy trước đây vẫn cho check-in và vé đã thu bị chuyển sang `no_show` sau giờ kết thúc. Test đỏ→xanh xác nhận chặn thao tác ở backend và không làm sai trạng thái vé khi expiry chạy.
- Danh sách/chi tiết admin và lịch sử khách hiển thị “Suất chiếu đã hủy”, không đưa ra thao tác check-in sẵn sàng. `AdminTicketCheckinTest` + `RefundWorkflowTest` 37 test/333 assertion; full SQLite 618 test/5.527 assertion, Blade cache, Vite build, diff check đạt.
- Kế hoạch tạo nghĩa vụ hoàn và danh sách ngoại lệ cho suất có vé ở `docs/superpowers/plans/2026-12-07-cancelled-showtime-refunds.md`; phần này chưa hoàn tất. MySQL nguồn chưa đổi.

## Nhật ký SHOW-003 ngày 07/12/2026

- `ShowtimeCancellationService` dùng transaction và khóa suất/vé/payment theo thứ tự; update/destroy/đồng bộ lịch cùng gọi service. Vé đã thu rõ phân bổ tạo `RefundRequest` pending với `cause=showtime_cancelled`; vé chưa thu hủy không đòi hoàn; ghế đã check-in và khoản thu gộp vào bảng ngoại lệ mới. Food chưa giao đủ có ngoại lệ riêng, chưa tự hoàn tiền hoặc nhập lại kho. Gọi lặp không nhân đôi yêu cầu/ngoại lệ.
- Yêu cầu hoàn đã chờ từ trước được nâng nguyên nhân hủy suất khi đủ căn cứ, để có thể duyệt sau giờ chiếu; yêu cầu hủy thông thường sau giờ vẫn bị từ chối. Suất đã hủy có vé không được mở bán lại. Danh sách pending/approved và ngoại lệ có phân trang theo rạp, liên kết tới chi tiết vé; trạng thái approved không bị gọi là đã trả tiền.
- Migration `2026_12_07_000001_track_showtime_cancellation_obligations.php` thêm cause và ngoại lệ, chỉ chạy SQLite test; chưa chạy MySQL QA/source. Full SQLite 627 test/5.574 assertion, Blade cache, Vite build, PHP lint, diff check đạt. Review độc lập xác nhận ba P1 về yêu cầu cũ, mở lại suất và giới hạn 20 ngoại lệ đã đóng.
- Vẫn mở: luồng hoàn food chưa giao/đã giao một phần, công cụ phân bổ khoản thu legacy dùng chung nhiều ghế, xử lý/đóng ngoại lệ bằng chứng từ, race MySQL QA đồng thời và kiểm tra browser của hàng chờ. Không coi SHOW-01/REF-01 là hoàn tất.

## Nhật ký REF-01 bắp nước ngày 07/12/2026

- Thêm đích `food_order_id` vào yêu cầu hoàn và cho `ticket_id` nullable; migration chỉ chạy trong SQLite test, chưa áp dụng MySQL nguồn hay clone. Đơn bắp nước đã thu riêng, chưa giao, rõ rạp/đơn và chỉ có một capture paid có thể gửi yêu cầu. Quản lý duyệt sau khi khóa và kiểm lại giao hàng/tiền; xác nhận đã chi cần người, thời gian và mã chứng từ. Tiền mặt cần ca đang mở tại rạp.
- Duyệt giữ nguyên payment `paid`, hủy trạng thái food và đảo Stars/điểm hạng theo invoice đúng một lần; chỉ lúc xác nhận chi mới trừ doanh thu/két. Dashboard, biểu đồ, doanh thu theo rạp/phương thức, XLSX và summary báo cáo trừ khoản hoàn food đã chi. Test kiểm giao hàng phát sinh sau yêu cầu sẽ chặn duyệt, và tổng ca tiền mặt đối soát đúng.
- Full SQLite 634 test/5.641 assertion đạt; Blade cache, Vite build, PHP lint hai controller và diff check đạt. Build có cảnh báo dữ liệu trình duyệt cũ. TCP MySQL QA 127.0.0.1:3308 thất bại, chưa chạy migration/race/browser QA cho luồng mới; không sửa MySQL nguồn.
- Còn mở: khoản thu gộp vé/food, đơn đã giao một phần, danh sách và quyết định thủ công cho ngoại lệ hủy suất, đối chiếu chi tiết doanh thu food theo ngày/phương thức/rạp trong trang báo cáo, quyền và HTTP concurrency toàn luồng. Không coi REF-01 hoàn tất.
- Báo cáo quản trị đã ghi riêng “Tiền bắp nước đã hoàn” ở trang và sheet tổng quan XLSX; các thẻ/biểu đồ/phương thức chỉ tính vé được đặt tên rõ để tránh hiểu nhầm là tổng cả food. Test HTTP trang và XLSX cho khoản hoàn food đạt; bộ food refund sau chỉnh sửa cuối 6 test/63 assertion. Các bảng ngày/phương thức/rạp vẫn chỉ chi tiết vé, cần bổ sung breakdown food trước nghiệm thu.
- Lịch sử thanh toán hiển thị tiền đã hoàn và mã chứng từ của food; test quyền xác nhận nhân viên bị từ chối, quản lý rạp khác bị chặn, route hoàn vé không duyệt được yêu cầu food. Nhóm food/dashboard/report/payment sau các thay đổi giao diện đạt 49 test/410 assertion; Blade cache, PHP lint và diff check đạt. Full suite 634/5.641 được chạy ngay trước các điều chỉnh giao diện và test bổ sung này, cần chạy lại khi kết thúc REF-01.

## Nhật ký báo cáo bắp nước ngày 07/12/2026

- `RevenueReportService` có ba tập riêng `foodDaily`, `foodMethods`, `foodCinemas`; mỗi tập phân biệt khoản đã thu, đã hoàn và doanh thu còn lại. Refund mới chỉ trừ theo ngày thực chi; payment legacy `refunded` hiện bằng nhau ở tổng thu và đã hoàn, doanh thu ròng 0. Trang báo cáo thêm hai thẻ chi tiết food, bảng theo rạp có cột food và tổng vé + food, XLSX thêm ba sheet food.
- Combo gắn vé lịch sử không có `order_id`/seller được gán rạp từ phòng chiếu của vé trong báo cáo và dashboard. Khoản food không có căn cứ rạp vẫn ở tổng và dòng “Chưa xác định rạp”; không tự gán dữ liệu nguồn.
- Test RED→GREEN cho breakdown và rạp legacy; full SQLite 638 test/5.689 assertion đạt. Sau full suite, test HTTP dòng không rõ rạp 1 test/9 assertion đạt; Blade cache, PHP lint và diff check đạt. TCP MySQL QA 3308 vẫn False, chưa xác minh SQL trên MySQL clone hoặc giao diện browser. Còn luồng đóng ngoại lệ hủy suất/hoàn food gộp, MySQL race và QA thực tế.

## Nhật ký đóng ngoại lệ hủy suất ngày 07/12/2026

- Migration `2026_12_07_000003` lưu chứng cứ đóng ngoại lệ và pivot nhiều food order. Hủy suất gắn các food order vào một ngoại lệ; sau khi xác nhận chi đủ toàn bộ food liên quan, ngoại lệ được đóng với người/thời điểm/tham chiếu. Duyệt chưa chi và chỉ chi một phần lượt đặt không đóng. Ngoại lệ cũ thiếu mapping giữ mở cho xử lý thủ công.
- Quản lý/admin của đúng rạp có form quyết định thủ công chỉ cho “không phát sinh hoàn” hoặc “ngoại lệ trùng”, bắt buộc lý do tối thiểu 20 ký tự và mã chứng từ; không được đóng khi food refund đang pending/approved. Không tạo bút toán hoàn từ quyết định này. Nhân viên và quản lý rạp khác bị chặn.
- TDD đỏ→xanh ba ca mới; full SQLite 641 test/5.725 assertion, Blade cache, Vite build, PHP lint và `git diff --check` đạt. `route:list` xác nhận endpoint; lần chạy đầu có `--compact` không được hỗ trợ, đã chạy lại đúng lệnh. MySQL QA 3308 còn đóng, migration mới chưa chạy trên clone hay nguồn. Còn xử lý phân bổ payment gộp, test đồng thời và rà UI browser.
- Trang suất chiếu có thêm lịch sử ngoại lệ đã đối soát, chỉ hiện trong phạm vi rạp được phân công, cùng người giải quyết, thời gian, lý do và chứng từ; việc đóng không làm mất dấu vết trên giao diện. Test RED→GREEN cho hiển thị lịch sử, nhóm `ShowtimeCancellationTest` sau thay đổi đạt 12 test/82 assertion; Blade cache, Vite build và diff check đạt. Full suite 641/5.725 được chạy trước thay đổi giao diện cuối; chưa chạy lại full sau mục lịch sử.

## Nhật ký phân bổ khoản thu gộp ngày 07/12/2026

- Kế hoạch `docs/superpowers/plans/2026-12-07-shared-capture-allocation.md` chốt một chứng từ phân bổ đủ 100% khoản thu theo vé/bắp nước; không suy ra phần chia từ `payment.ticket_id` hoặc giá niêm yết. Migration `2026_12_07_000004` tạo sổ, không sửa payment/order/hoá đơn lịch sử; rollback từ chối nếu đã có phân bổ.
- `PaymentAllocationService` khóa khoản thu và đích, kiểm cùng đơn/rạp, đích gốc, giá tối đa, capture/refund cạnh tranh, quyền quản lý và chứng từ trước khi ghi. Sổ chỉ có service nội bộ, chưa có route/UI; các controller hoàn gộp vẫn từ chối cho tới khi refund và báo cáo cùng dùng phân bổ.
- Kiểm thử RED→GREEN; 12 test phân bổ/25 assertion đạt riêng. Full SQLite sau hai test cuối đạt 653 test/5.754 assertion (78,12 giây); Blade cache, PHP lint các file mới và `git diff --check` đạt. MySQL QA 3308 còn đóng; không chạy migration trên clone hoặc nguồn. Phần việc tiếp: Task 2–4 của kế hoạch, gồm refund/report, giao diện, MySQL QA race/browser.

## Nhật ký REF-006 cập nhật kiểm chứng ngày 07/12/2026

- Đã nối sổ phân bổ vào yêu cầu, duyệt và xác nhận chi hoàn từng vé hoặc đơn food, giữ khóa capture và trần từng phần. Admin payment có form chứng từ phân bổ một lần và lịch sử chỉ đọc; vé thứ hai trong capture cũng được nhận là đã trả tiền.
- Báo cáo phân chia khoản thu theo đích, đếm transaction theo `payments.id` duy nhất thay vì đếm dòng phân bổ. Test đỏ→xanh cho hai ghế, một capture và hai dòng chi tiết XLSX; sau hoàn một ghế 60.000 đ, tổng đã thu 120.000 đ, đã hoàn 60.000 đ, ròng 60.000 đ. Full SQLite 663 test/5.865 assertion; 347 file PHP lint đạt, Blade cache, Vite build, route list và diff check đạt.
- Restore dump SHA-256 `E8393C95CEBE2763DA7E48542729D0FA602C880823B56260790486A19CA827CE` vào clone MySQL QA độc lập cổng 3318; sáu migration sau dump chạy thành công, counts/amounts/issues/engines trước fixture vẫn khớp báo cáo gốc. Hai vòng race hai tiến trình phân bổ, duyệt và xác nhận chi: một thắng, một bị từ chối sau khóa; không hoàn vượt 120.000 đ.
- Browser QA manager: nhập tổng phân bổ sai bị từ chối, nhập đúng vé 80.000 đ + food 40.000 đ lưu thành công; mobile 390×844 không tràn ngang, console 0 lỗi/cảnh báo. Yêu cầu → duyệt → xác nhận chi food 40.000 đ, sau đó vé 80.000 đ; báo cáo rạp QA ngày 07/12 cho doanh thu vé/food còn lại đều 0. Các chứng từ chỉ là fixture QA; không có tiền thật và không sửa MySQL nguồn.
- Chưa nghiệm thu 100%: capture legacy thiếu chứng từ phân bổ vẫn bị giữ để đối soát; ngoại lệ hủy suất và race HTTP checkout/IPN/check-in/giao đồ chưa kiểm đầy đủ; audit quyền toàn tuyến, merchant sandbox, phục hồi và dữ liệu nguồn còn mở.

## Nhật ký review và QA bổ sung ngày 09/12/2026

- Review độc lập phát hiện hai sai lệch: capture legacy chưa phân bổ bị gán toàn bộ cho phim của vé neo; bộ lọc phim trong lịch sử thanh toán/CSV không tìm được capture đã phân bổ cho vé của phim thứ hai. Cả hai được tái hiện bằng test đỏ, sửa rồi test xanh.
- Khoản thu dùng chung có order và nhiều đích, chưa phân bổ, được tách vào “Chờ đối soát khoản thu”; không cộng vào vé, food hoặc phim/rạp khi chưa có chứng từ. Một capture vẫn tính là một giao dịch đã trả trên dashboard. Báo cáo và XLSX hiển thị giá trị này riêng; hai capture riêng cùng order không bị gom nhầm. Dữ liệu thiếu quan hệ order/đích vẫn phải đối soát thủ công.
- Full SQLite 667 test/5.893 assertion đạt; nhóm report/dashboard/payment 52/457. Lint 359 file PHP không lỗi, Blade cache, Vite build và `git diff --check` đạt. MySQL QA clone cổng 3318: probe read-only rạp #40 thấy 1 capture 120.000 đ chờ đối soát, vé/food/phim 0, dashboard đếm 1 giao dịch trả tiền.
- Browser manager trên clone hủy suất tương lai gắn capture chưa phân bổ: hệ thống tạo 0 yêu cầu hoàn tự động và 2 ngoại lệ chờ xử lý (vé và bắp nước), không tự ghi tiền hoàn. Màn hình hàng chờ ở 390×844 có `scrollWidth=375`, console 0 lỗi/cảnh báo. Chỉ thử trên fixture QA, không động MySQL nguồn.

## Nhật ký FOOD-01 race trên MySQL QA ngày 09/12/2026

- `tests/qa/mysql_food_fulfillment_race.php` bắt buộc cờ riêng, MySQL, tên database `tdcinema_qa_*` và cổng 3318. Script tạo ba đơn food đã thanh toán chỉ trên clone, dùng hai tiến trình độc lập cho `fulfill`, `fulfillItem`, `fulfillComponent`; tiến trình đầu giữ khóa đơn khoảng 2 giây trước khi xử lý để ép tiến trình sau tranh khóa.
- Cả ba ca: tiến trình đầu thành công, tiến trình sau chờ 1.724–2.213 ms rồi bị từ chối; mỗi đơn còn đúng một dòng `food_fulfillments` số lượng 1, item giao 1/1, đơn có thời điểm giao. Không có giao trùng hoặc số lượng vượt. `php -l` script đạt. Bộ SQLite full gần nhất vẫn 667 test/5.893 assertion, chạy trước script QA chỉ kiểm chứng này.

## Nhật ký in vé điện tử ngày 09/12/2026

- Khách có thể mở bản in từ lịch sử vé hoặc trang xác nhận thanh toán, rồi dùng chức năng In / lưu PDF của trình duyệt. Route theo `order_id` kiểm đúng chủ đơn, trạng thái đã trả và ghế còn hợp lệ; vé đã dùng được xem lại nhưng không có QR check-in đang hoạt động. Vé hủy/không thu không xuất hiện trong bản in.
- Review phát hiện fallback từ `public_code` thiếu sang `qr_token` nội bộ. Đã thêm `publicReceiptCode()` và chặn bản in/email khi thiếu mã công khai; lịch sử vé, xác nhận demo và VNPay return không còn hiển thị token nội bộ. Số combo đã giao hiện theo từng item (ví dụ 1/2), không suy từ trạng thái cả đơn.
- TDD đỏ→xanh cho quyền truy cập, trạng thái tiền/vé, hủy một phần, mã công khai thiếu và bắp nước giao một phần. Nhóm bản in/email/VNPay 25 test/130 assertion; full SQLite 688 test/5.979 assertion (53,23 giây), Blade cache, PHP lint file liên quan và `git diff --check` đạt.
- QA visual dùng dữ liệu giả riêng, không ghi DB: Chromium ở viewport 390×844 có `innerWidth=390`, `scrollWidth=390`; bản in PDF 1 trang A4, QR và chữ rõ. Ảnh/PDF QA nằm trong `storage/app/qa` (ignored). Chưa thử SMTP thật, merchant sandbox hoặc dữ liệu MySQL nguồn. Không push/deploy hay migrate nguồn.

## Nhật ký quét QR vé ngày 09/12/2026

- Trang quản lý vé có ô nhập mã cho nhân viên hoặc máy quét cầm tay và nút bật camera. Decoder QR được bundle cục bộ; camera chỉ mở khi bấm, dừng khi bấm Dừng hoặc rời trang. Mã đọc được gửi POST tới route `tickets.lookup` rồi mở chi tiết lượt đặt, **không tự check-in**.
- Backend tra chính xác mã công khai, QR legacy hiện còn trên vé và mã vé cũ được `OrderBackfillService` lưu vào `orders.legacy_ticket_code`. Staff/manager chỉ tra trong rạp được phân công. Mã không tìm thấy, trùng hai lượt, hoặc trùng namespace public/legacy bị từ chối. Nhóm check-in theo khách để không gộp nhầm vé; guest có order nhiều ghế vẫn được nhóm đúng. Guest legacy chưa gắn order và dùng chung mã không thể phân biệt an toàn nên phải tra từng vé.
- TDD đỏ→xanh cho mã cũ sau backfill, va chạm cùng suất khác khách, guest không có order, va chạm public/legacy và đơn guest nhiều ghế. Review cuối không còn phát hiện Critical/Important. `AdminTicketCheckinTest` 30 test/265 assertion; full SQLite 699 test/6.035 assertion. Blade cache, PHP/JS lint, Vite build, route list và `git diff --check` đạt; npm audit production 0 lỗ hổng.
- QA trình duyệt trên **SQLite QA riêng** ở 390×844: `innerWidth=390`, `scrollWidth=375`; camera Chromium dùng video giả lập chứa QR công khai đã chuyển tới chi tiết vé #1. Sau quét, DB còn `status=confirmed`, `ticket_checkins=0`. QR chỉ chứa khoảng trắng báo lỗi và vẫn cho quét tiếp; nút Dừng đóng video. Dữ liệu và video QA chỉ ở `storage/app/qa` bị ignore, public SVG tạm đã dọn; server và Chrome QA đã dừng. Chưa kiểm camera phần cứng, Safari/Firefox hoặc MySQL QA HTTP; cần HTTPS/localhost để dùng camera. Không sửa MySQL nguồn, không push/deploy.
- Sau kiểm tra chéo, danh sách vé cũng nhóm khách vãng lai theo `order_id` và suất như trang chi tiết; hai ghế trong cùng đơn hiện `2 vé` và `2 còn lại`, trong khi vé legacy chưa có order không bị gộp tùy tiện. Test đỏ→xanh; full SQLite sau sửa đạt 699 test/6.038 assertion, Blade cache, PHP lint và diff check đạt.

## Nhật ký race check-in vé ngày 09/12/2026

- MySQL 8.4.7 được khởi tạo mới với datadir riêng trong `storage/app/qa/mysql-ticket-race-data`, chỉ bind `127.0.0.1:3318`; database `tdcinema_qa_ticket_race_20261209` được migrate từ đầu. Không kết nối hoặc migrate MySQL nguồn. Runner `tests/qa/mysql_ticket_checkin_race.php` kiểm tên database `tdcinema_qa_*`, driver MySQL, host/port thật và cờ riêng trước khi tạo fixture.
- Test đỏ lặp hai lần: khi worker A giữ khóa suất, worker B chạy `expireOverdue()` và giữ khóa vé qua lệnh `UPDATE` dù suất còn tương lai; InnoDB ghi deadlock 1213 giữa suất và vé. Đã bỏ expiry ghi khỏi thao tác check-in; chốt thời gian vẫn kiểm sau khi khóa suất. Dịch vụ expiry giờ kiểm read-only trước và không phát `UPDATE` khi vé chưa tới hạn; regression đỏ thấy 2 lệnh, xanh thấy 0.
- Hai vòng QA sau sửa, mỗi vòng gồm `selected` một ghế và `all` hai ghế: worker đầu thành công, worker sau chờ khoảng 1,76–1,81 giây rồi bị từ chối nghiệp vụ; ledger đúng 1/2 dòng và tất cả ghế tương ứng `used`. Nhóm `AdminTicketCheckinTest` 31 test/270 assertion; full SQLite 700 test/6.040 assertion. PHP lint và `git diff --check` đạt. Đây là concurrency ở tầng controller/DB bằng hai PHP process, **chưa** phải hai HTTP request đã xác thực qua web server.
- Review phát hiện check-in khóa vé trước payment, ngược với duyệt hoàn; ca MySQL QA dùng `RefundController::approve` thật tái hiện deadlock 1213 ở check-in. Transaction check-in nay thử lại tối đa 3 lần, refresh vé và kiểm trạng thái trong mỗi lần. Hai vòng sau sửa: duyệt hoàn thành công, check-in nhận từ chối nghiệp vụ, vé `cancelled`, refund `approved`, không có ledger check-in. Vẫn cần race HTTP qua hai web server để nghiệm thu toàn luồng.

## Nhật ký HTTP race check-in ngày 10/12/2026

- Runner `tests/qa/mysql_ticket_http_race.php` buộc CLI, cờ riêng, driver MySQL, tên database `tdcinema_qa_*`, host `127.0.0.1`, cổng 3318 và đường dẫn datadir thực nằm trong `storage/app/qa/mysql-ticket-race-data` trước khi tạo fixture. Thiếu cờ bị từ chối với exit 2. Tài khoản thử, mật khẩu ngẫu nhiên và vé thử chỉ ở QA; không ghi mật khẩu vào tài liệu/log.
- Hai vòng đạt trên MySQL QA mới: mỗi vòng khởi động hai web server PHP độc lập ở 8783/8784, hai nhân viên đăng nhập qua `/login` và CSRF token thật. Giữ khóa suất đến khi cả hai POST check-in cùng chờ. Cả `selected` một ghế và `all` hai ghế đều trả đúng một HTTP 302 và một HTTP 422 lỗi nghiệp vụ; ledger 1/2 dòng và toàn bộ ghế tương ứng `used`. GET vé của rạp khác trả HTTP 403; POST đã đăng nhập nhưng thiếu CSRF trả HTTP 419 ở vòng cuối. Lần chạy đầu bị runner từ chối vì đối chiếu thông báo lỗi quá hẹp, đã sửa bộ kiểm trước hai vòng đạt. Hai web server đều dừng sau chạy.
- Phạm vi ở thời điểm kiểm này: HTTP check-in trùng giữa hai nhân viên/tiến trình; check-in so với duyệt hoàn mới kiểm ở tầng controller/DB. HTTP giao đồ được kiểm tiếp ở mục ngày 10/12 bên dưới. Race HTTP checkout, IPN, check-in so với hoàn tiền, SMTP/merchant sandbox và audit bảo mật vẫn mở. Không sửa MySQL nguồn.

## Nhật ký HTTP race giao bắp nước ngày 10/12/2026

- Runner `tests/qa/mysql_food_http_race.php` dùng cùng chốt an toàn với runner vé: CLI, cờ riêng, database `tdcinema_qa_*`, localhost:3318 và datadir QA được kiểm theo đường dẫn thực. Thiếu cờ thoát mã 2. Hai web server riêng 8785/8786, hai staff login và CSRF qua route thật; staff xem đơn khác rạp HTTP 403, POST không có CSRF HTTP 419.
- Bốn vòng đạt trên MySQL QA cô lập cho `fulfill`, `fulfillItem`, `fulfillComponent`. Mỗi ca một phiên nhận `success`, phiên còn lại nhận `error`; ledger đúng một dòng với quantity 1, item giao 1/1, thành phần (nếu có) giao 1/1 và đơn có `fulfilled_at`. Vòng cuối kiểm `performance_schema.data_lock_waits` thấy **hai transaction** chờ đúng primary key của `food_orders` trước khi nhả khóa, có lọc schema/bảng/ID; kết quả tránh giao trùng ở tầng HTTP thật. Helper HTTP QA dùng chung nằm ở `tests/qa/http_race_support.php`; runner check-in vé vẫn đạt sau tách helper, cũng có hai waiter trên đúng suất.
- Review độc lập phát hiện chốt cờ QA đặt sau truy vấn `@@datadir` và `exit()` trong `try/catch` có thể bỏ qua `finally`. Đã chuyển cờ CLI trước bootstrap, kiểm driver/tên DB/host/port trước mọi SQL, chỉ sau đó mới hỏi datadir thật; `exit()` chuyển ra sau `finally`. Hai runner đều từ chối với exit 2 trong dưới 1 giây khi thiếu cờ hoặc dùng cấu hình nguồn `.env`; sau sửa, food và ticket HTTP QA đều chạy đạt. Không có thay đổi mã nghiệp vụ ở lượt này.
- Chưa kiểm race HTTP checkout/IPN hoặc giao bắp nước tranh với hoàn tiền; không suy diễn kết quả từ fixture QA thành dữ liệu nguồn hay production. Các web server QA được dừng sau từng vòng; MySQL QA cổng 3318 được tắt sau lượt kiểm cuối.

## Nhật ký HTTP race IPN VNPay ngày 10/12/2026

- Runner `tests/qa/mysql_vnpay_ipn_http_race.php` yêu cầu cờ `TD_QA_IPN_HTTP_RACE=1` và chốt MySQL QA `tdcinema_qa_*`, localhost:3318, datadir cô lập. Hai server 8787/8788 dùng mã merchant thử và bí mật HMAC ngẫu nhiên chỉ trong tiến trình QA. Sai chữ ký trả `97`, số tiền ký hợp lệ nhưng sai trả `04`, attempt vẫn pending và chưa có đơn.
- Ca đỏ MySQL thật tái hiện hai IPN cùng chờ bản ghi attempt nhưng đều trả `00`; controller đã đọc cờ “đã ghi nhận” trước khóa. `PaymentNotificationService::recordWithOutcome()` nay xác định cờ dưới khóa attempt, controller dùng kết quả đó sau khi chốt đơn. Năm vòng xanh sau sửa (gồm chạy lại sau chốt an toàn và chuẩn hóa định dạng) trả `00` và `02`, `performance_schema` thấy hai transaction chờ đúng khóa primary/unique của cùng attempt. Đơn `paid` 80.000 đ, một vé, một payment VNPay 80.000 đ, attempt `finalized` gắn đúng đơn; callback đã thu sau khi attempt hết hạn thành `refund_required` và không thêm vé/payment. Đây là callback có chữ ký QA, không phải merchant sandbox.
- Rà độc lập phát hiện harness có thể bị `DB_URL`/`DB_SOCKET` của web server con ghi đè và đối chiếu payment quá lỏng. Đã ép hai biến rỗng, đưa `tests/qa/http_guard_router.php` vào từng server để kiểm database/host/port/datadir trước xử lý request, và đếm đúng toàn bộ payment/ticket khi chốt và sau callback quá hạn. IPN, check-in vé và giao bắp nước đều chạy lại đạt qua router mới. Full SQLite sau thay đổi: 701 test/6.045 assertion. Còn race HTTP mở checkout, callback đối đầu hoàn tiền, merchant sandbox, dữ liệu nguồn và audit vận hành.

## Nhật ký HTTP race mở checkout VNPay ngày 10/12/2026

- Runner `tests/qa/mysql_vnpay_checkout_http_race.php` dùng chốt CLI/cờ QA/database/datadir như runner IPN; hai server 8789/8790 chạy cờ VNPay chỉ trong tiến trình QA, `APP_URL` HTTPS giả để qua kiểm cấu hình, nhưng không gửi request tới sandbox/cổng thật. Khách QA đăng nhập, giữ ghế và mở trang thanh toán qua HTTP thật.
- Hai POST cùng session cùng chờ khóa `users` rồi đều redirect 302 tới URL cổng có số tiền 80.000 đ và cùng reference. Database còn đúng một attempt `pending`, chưa có đơn/vé/payment. Báo giá sai và ghế đã bán được trả về trang thanh toán cùng thông báo đúng; không mở attempt khác.
- Ca tiếp theo ép IPN ký hợp lệ giữ attempt và chờ suất, trong khi checkout giữ người dùng và chờ attempt. Bản cũ trả HTTP 500 ở checkout do MySQL deadlock 1213, còn IPN chốt đơn. `PaymentAttemptService::open()` nay thử lại toàn transaction tối đa ba lần; lượt xanh ghi `lock_deadlocks` tăng một, IPN `00`, checkout 302 với lỗi nghiệp vụ, một đơn `paid`, một vé, một payment VNPay 80.000 đ. Đây là retry có giới hạn, không giả định deadlock không thể lặp dưới tải cao.
- Full SQLite sau sửa: 701 test/6.045 assertion; nhóm payment 26/143, Pint và PHP lint file liên quan đạt. Rà độc lập yêu cầu kiểm thêm payment `paid`/method và đúng thông báo ghế/báo giá; runner đã bổ sung và chạy lại đạt. Không có merchant sandbox thật, chưa kiểm checkout đối đầu hoàn tiền hay dữ liệu MySQL nguồn. Không push/deploy/migrate nguồn.

## Nhật ký HTTP race check-in đối đầu duyệt hoàn ngày 10/12/2026

- Runner `tests/qa/mysql_ticket_refund_http_race.php` chỉ chạy với cờ CLI QA, tên database `tdcinema_qa_*`, localhost:3318 và datadir cô lập. Hai web server 8791/8792 dùng phiên staff và admin đăng nhập thật, token CSRF thật. POST thiếu CSRF trả 419; nhân viên rạp khác POST check-in trả 403. Thiếu cờ hoặc cấu hình DB nguồn thoát mã PHP 2 trước khi tạo fixture.
- Giữ khóa vé, cho duyệt hoàn vào hàng chờ trước rồi cho check-in: `performance_schema` thấy hai transaction chờ đúng vé; duyệt hoàn 302, check-in 422, vé `cancelled`, yêu cầu `approved`, sổ check-in 0. Giữ khóa payment, cho check-in vào trước rồi cho duyệt hoàn: hai transaction chờ đúng payment; check-in 302, duyệt hoàn 422, vé `used`, yêu cầu còn `pending`, sổ check-in đúng một dòng. Không có trạng thái kép hay lỗi HTTP 500. Đây là **duyệt hoàn**, chưa ghi tiền đã chi (`succeeded`).
- Lần đầu runner tự gây 419 vì dùng token sau một request cố ý thiếu CSRF; đã tải lại trang để lấy token mới trước cuộc đua. Sau sửa, hai chiều đạt nhiều vòng, kể cả sau Pint. Nhóm SQLite liên quan `AdminTicketCheckinTest|RefundWorkflowTest`: 61 test/512 assertion; full suite gần nhất vẫn là 701/6.045 từ trước lượt QA chỉ thêm runner. Còn giao bắp nước đối đầu hoàn tiền, merchant sandbox, dữ liệu nguồn và audit vận hành.

## Nhật ký HTTP race giao bắp nước đối đầu duyệt hoàn ngày 10/12/2026

- Runner `tests/qa/mysql_food_refund_http_race.php` chỉ tạo fixture sau khi xác nhận CLI opt-in, MySQL QA `tdcinema_qa_*`, localhost:3318 và datadir cô lập; thiếu cờ hoặc trỏ DB nguồn thoát 2. Hai server 8793/8794 dùng staff/manager đăng nhập thật. Hai request cùng chờ đúng primary key `food_orders`, không chỉ gửi gần nhau. Duyệt hoàn thắng: food `cancelled`, refund `approved`, sổ giao 0; giao thắng: food `completed`, refund `pending`, sổ giao 1/1, refund 422. Khoản thu gốc không đổi, chưa ghi đã chi tiền.
- Lượt đầu và hai vòng lặp đạt. Sau đó thêm ca giao 1/2 phần thắng duyệt hoàn: chưa ghi giao đủ, sổ giao một phần và refund 422 với lý do đã giao; cả ba ca đạt một vòng. Review phát hiện chỉ kiểm loại thông báo flash còn có thể nhận nhầm; đã so khớp nguyên văn thông báo giao thành công/thất bại và chạy lại đạt. Thiếu CSRF 419. Kiểm quyền rạp có positive control: staff/manager rạp khác giao và duyệt đơn của chính họ thành công, còn cùng POST vào đơn rạp đang xét trả 403. `FoodRefundWorkflowTest|CounterSalesTest` 72 test/777 assertion; runner PHP lint/Pint và diff check đạt sau mở rộng. Review lại không còn Critical/Important. QA MySQL và hai server đã đóng; fixture có tiền tố QA ở database disposable phục vụ điều tra, MySQL nguồn không ghi.
- Lệnh khởi động QA đầu tiên dùng `--skip-grant-tables` khiến MySQL Windows tắt TCP và abort; bỏ cờ đó, kiểm datadir/port, các lượt chạy sau đạt. Đây là lỗi khởi động QA, không phải lỗi nghiệp vụ. Còn capture gộp legacy, ngoại lệ hủy suất, checkout đối đầu refund, merchant sandbox và đối soát dữ liệu nguồn. Xem `docs/superpowers/plans/2026-12-10-mysql-food-refund-http-race.md`.

## Khôi phục trang khách ngày 12/12/2026

- Trang chủ từng trả 500 vì schema `promotions` nguồn chưa có hai cột ngân sách. Scope khuyến mãi nay chỉ dùng điều kiện ngân sách khi đủ cột. Server đang chạy ở cổng 8777 trả 200; browser 390/1440 px không tràn ngang, nút ưu đãi mở modal đăng nhập, console 0 lỗi sau khi thêm favicon. `CustomerSiteManagementTest` đạt 9/147.
- `/account/tickets` từng trả 500 vì schema `tickets.status` nguồn chưa cho `no_show`. Trên enum cũ, service không ghi trạng thái này vào vé đã trả tiền; trang suy ra “Không đến” khi hiển thị. Vé paid và payment giữ nguyên; trên schema mới vẫn ghi `no_show` như trước. Test route legacy và no-show chuẩn đạt 3/19. MySQL nguồn chỉ được kiểm schema đọc; chưa chạy migration hay browser đăng nhập nguồn.
- Full SQLite sau cả hai sửa lỗi và bằng chứng inventory đang làm dở: 716 test/6.184 assertion. Cần áp migration `2026_12_05_000000` trên nguồn theo quy trình dữ liệu riêng trước khi lưu `no_show` lâu dài.

## Kho và ca thu ngân ngày 12/12/2026

- Nguồn MySQL đọc trạng thái migration: bảng kho và cột `refund_requests.settled_at` chưa có; các migration tương ứng còn Pending. Trang kho nay trả giao diện 503 hướng dẫn thiết lập thay cho SQL 500 và chặn POST khi schema thiếu. Bán bắp nước trên schema hoàn toàn chưa lắp kho giữ tương thích; schema lắp dở sẽ chặn giao dịch để không bỏ qua kiểm tồn.
- Phiếu nhập lưu tổng giá trị và mã chứng từ bất biến, trang lịch sử hiển thị giá nhập trên một đơn vị từ lượng đã nhập; dòng cũ hiện chưa có chứng từ. SQLite kiểm nhập số lẻ, quyền rạp, sai dữ liệu, rollback và idempotency; MySQL QA clone đã kiểm giao dịch nhập 125000.25 đ/2500 milli và rollback. Chưa tính giá vốn thực theo lô xuất bán, chưa có luồng hoàn tồn hàng chưa chế biến hoặc chứng từ giấy.
- Ca thu ngân xử lý schema hoàn tiền cũ mà không sập trang; khoản hoàn thiếu chứng cứ không âm thầm trừ két, ca có khoản hoàn đã chi thiếu chứng cứ bị chặn đóng ngay cả khi cột chứng từ đã tồn tại. Trang hiện số khoản thiếu. Tiền mặt dự kiến lấy từ payment tiền mặt thực thu trừ khoản hoàn tiền mặt đã chi; chuyển khoản thu/hoàn tách riêng. Browser SQLite QA xác nhận layout 6 số liệu, mở/đóng ca và lịch sử; kho nhập 1,250 gram/125.000,25 đ, sổ và số dư khớp. MySQL nguồn không được migrate hoặc ghi.
- Full PHPUnit SQLite sau cập nhật: 723 test/6.215 assertion; Blade cache và `git diff --check` đạt. Migration nguồn vẫn Pending, chưa nghiệm thu nghiệp vụ trên dữ liệu nguồn.

## Kích hoạt kho và ca thu ngân trên MySQL nguồn ngày 12/12/2026

- Người dùng yêu cầu hai trang trong ảnh hoạt động trên dữ liệu hiện tại. Trước khi ghi nguồn, đã sao lưu nhất quán bằng `mysqldump --lock-all-tables` vì nguồn còn MyISAM: `storage/app/qa/source-pre-inventory-shifts-20261212.sql`, 31.774.918 byte, SHA-256 `D54F8712577CDCF29B644E03D4925E9A214A89F230D46C9FBB17A20CB9A2ACBC`. Restore thành database QA riêng `tdcinema_qa_inventory_shifts_20261212` trên máy cục bộ; báo cáo `cinema:reconcile --json` nguồn/clone bằng nhau từng byte trước migration.
- Chỉ áp dụng 7 migration cần cho hai trang: chứng từ hoàn tiền `2026_12_04_000000`, ledger/recipe/giá vốn chuẩn/ngưỡng kho `2026_12_06_000000` đến `000004`, và chứng từ phiếu nhập `2026_12_11_000001`. Diễn tập trên clone trước; báo cáo đối soát clone trước/sau khớp từng byte. HTTP clone dùng tài khoản QA riêng: tạo mã nguyên liệu, phiếu nhập 1,250 gram/125.000,25 đ, giá nhập 100.000,20 đ/gram; mở/đóng ca 100.000 đ, chênh 0. Các fixture chỉ có trên clone.
- Tạm dừng ứng dụng khoảng 13 giây khi áp đúng 7 migration trên nguồn rồi mở lại. `migrate:status` hiển thị cả 7 `Ran`; `storage/framework/down` không tồn tại. Báo cáo đối soát nguồn trước/sau khớp từng byte, nguồn không có khoản hoàn `succeeded` phải tự suy diễn chứng từ. Chạy render controller với admin hiện có, chỉ đọc: trang kho 47.524 byte và ca thu ngân 34.050 byte, không còn cảnh báo thiếu schema. Nguồn có 0 mã nguyên liệu; quản trị phải nhập danh mục và tồn đầu kỳ thực tế, không seed số lượng giả. Các migration khác vẫn Pending.

## Khởi tạo kho có hướng dẫn trên dữ liệu thật

- Trang kho hiện đặt form tạo nguyên liệu đầu tiên ở đầu trang khi danh mục trống; quản lý rạp thấy rõ cần quản trị viên tạo danh mục dùng chung. Các form nhập/xuất/kiểm kê/điều chuyển chưa có nguyên liệu được ẩn đến khi tạo mã đầu tiên. Giá vốn chuẩn vẫn có thể nhập theo sản phẩm hiện có.
- Trang liệt kê 14 sản phẩm bắp nước đang có trên MySQL nguồn, cho quản trị viên mở trực tiếp phần định lượng; trạng thái chưa xác nhận được ghi rõ. Không tự suy ra nguyên liệu, định lượng hoặc số tồn từ mô tả combo. Nguồn vẫn 0 mã nguyên liệu và chưa có tồn đầu kỳ; cần nhập số thực tế trước khi nghiệp vụ trừ kho hoạt động đầy đủ.
- Kiểm thử `AdminInventoryTest`, `InventoryServiceTest`, `InventoryReconciliationTest`: 40 test/203 assertion; Blade cache và render trang kho/ca trên nguồn đều đạt. HTTP clone ở mốc trước đã chứng minh POST tạo mã, phiếu nhập và mở/đóng ca; lượt này không ghi dữ liệu kho giả lên nguồn.

## Danh mục nguyên liệu thử nghiệm cho menu hiện có

- Theo yêu cầu tạo nguyên liệu để thử kho, thêm `InventoryCatalogSeeder`: đối chiếu đúng tên 14 sản phẩm bắp nước hiện có và tạo 14 mã thành phần duy nhất từ mô tả menu, đơn vị `piece`. Có thể chạy lại mà không nhân bản mã hoặc sửa mã đã tồn tại. `Capybara Set` chỉ có bắp ngọt và nước size L được nêu rõ trong mô tả; không tự thêm vật phẩm Capybara chưa được mô tả là thành phần.
- Đã chạy seeder trên MySQL nguồn `tdcinema`: trước 0 mã, sau 14 mã, cả 14 sản phẩm menu được đối chiếu. Chạy lại vẫn 14 mã không trùng. `cinema_stocks = 0`, `food_recipe_ingredients = 0`, `inventory_recipe_verified_at = 0`: chưa ghi số tồn/định lượng giả và chưa thay đổi việc trừ kho khi bán. Render trang kho nguồn sau tạo danh mục thành công, 14 sản phẩm và 14 mã hiện ra. Test seeder cùng AdminInventory/InventoryService/InventoryReconciliation: 41 test/209 assertion.

## Sửa luồng mở thiết lập định lượng sản phẩm

- Người dùng báo bấm “Thiết lập” chỉ tải lại trang kho và không thấy form. GET với `food_item_id` trên nguồn thực tế render form, nhưng nút chọn sản phẩm trong form và redirect sau lưu không giữ fragment; điều hướng mặc định đưa người dùng về đầu trang dài. Trang nay cuộn tới phần định lượng sau khi tải đầy đủ, đánh dấu sản phẩm đang chọn, giữ fragment khi chọn hoặc lưu. Bài test tái hiện luồng GET và POST đã đỏ trước sửa, xanh sau sửa. 42 test/216 assertion của inventory đạt; Blade cache, JavaScript syntax và render nguồn có sản phẩm được chọn đạt. Browser CUA không có quyền truy cập trong chat này nên chưa xác nhận thao tác click trực tiếp trên Chrome của người dùng.

## Thiết lập định lượng 14 combo trên dữ liệu hiện tại

- Theo yêu cầu người dùng, sao lưu trạng thái trước khi ghi tại `storage/app/qa/inventory-recipes-preseed-20261212.json` (14 món, 0 dòng công thức, SHA-256 `6FF63F071821D37ED39A338085540DEF96934DA90083635EC5D226B24F66319A`), diễn tập `InventoryRecipeSeeder` trên clone MySQL rồi áp vào `tdcinema`. Mỗi thành phần ở mức phần/cái; số lượng theo mô tả menu, ví dụ Combo Friends 2 Big = 2 bắp rang bơ + 4 Pepsi + 2 snack. Seeder không ghi đè công thức đã được chỉnh thủ công.
- Rà lại Capybara Set giá 350.000đ theo trang sản phẩm gốc `https://www.galaxycine.vn/product/capybara/`: ngoài bắp ngọt và nước size L, còn ly Capybara, bộ topper 4 món, balo ếch xanh, dây đeo và ống hút. Sao lưu trạng thái sau lần seed đầu tại `storage/app/qa/inventory-recipes-pre-capybara-correction-20261212.json` (38 dòng, 14 SKU, SHA-256 `D104B792E0E704D808BDC95F893B1AF029331556BCCF528DA987172D48D15746`). Diễn tập bổ sung trên clone trước, sau đó thêm đúng 5 SKU và 5 dòng công thức Capybara trên nguồn; thao tác lặp an toàn, không ghi đè chỉnh sửa khác.
- Kết quả nguồn: 14/14 món đã xác nhận định lượng, 43 dòng công thức, 19 SKU, 0 dòng tồn kho. Vì chưa có tồn đầu kỳ tại rạp, các combo này sẽ bị chặn khi bán theo kiểm tồn; giao diện kho có cảnh báo rõ. Không tạo số tồn giả. Kiểm thử inventory/catalog/recipe/reconciliation: 45 test/235 assertion; render kho nguồn có sản phẩm được chọn và Blade cache đạt.
