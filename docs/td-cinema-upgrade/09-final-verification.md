# Nhật ký nghiệm thu đang mở

**Trạng thái: CHƯA NGHIỆM THU TOÀN BỘ.** Tệp này lưu bằng chứng đã có và các điều kiện còn thiếu; không thay cho biên bản hoàn thành.

## Đã kiểm được

- Bộ feature/unit SQLite sau sửa dashboard và backfill: 384 test, 3.940 assertion. Test hồi quy dashboard chứng minh truy vấn vẫn chạy khi schema cũ chưa có `refund_requests` và `payments.order_id`.
- MySQL test độc lập cổng 3309: nhóm bảo vệ lịch sử phòng/đồ, POS và backfill đạt 36 test, 403 assertion sau sửa engine migration và so sánh tiền. Trên database QA riêng đã chạy toàn bộ migration với `default_storage_engine=MYISAM`; cả năm bảng mới có quan hệ đều được tạo bằng InnoDB.
- Build Vite thành công. `git diff --check` không ghi lỗi whitespace; cảnh báo line ending ở `FakePaymentController.php` cần xử lý nếu đưa vào commit.
- Không chạy `migrate:fresh`, `backfill` hoặc thao tác ghi lên MySQL thật tại cổng 3308. Chưa push GitHub.
- Đã restore backup vào clone `tdcinema_upgrade_clone_20261119`; migration `000000`–`000012` thành công. Backfill trên clone tạo 77 order, chạy lại tạo 0. Số bản ghi và tổng paid/invoice trước và sau không đổi. Dashboard render được trên clone đã migrate và trên bản restore legacy riêng chưa migrate; website dùng database thật chưa được kiểm sau thay đổi vì WAMP đang dừng.
- Seeder cũ dùng `truncate()` được thay bằng lệnh chỉ thêm dữ liệu; `db:seed` mặc định đã chạy trên MySQL test có dữ liệu mà không xóa vé/thanh toán. Dữ liệu demo được kiểm trên database QA trống riêng tại cổng 3309.
- Playwright CLI trên `127.0.0.1:8777` đã thử: khách chưa đăng nhập chọn ưu đãi hiện modal đăng nhập và thông báo; admin mở ca; bán 1 vé + 1 combo, thu 200.000 đ cho tổng 169.000 đ, thối 31.000 đ; giao 1 combo; check-in 1 ghế. Đây là smoke test trên dữ liệu mẫu, chưa thay thế kiểm đủ các nhánh nghiệp vụ.
- Playwright CLI trên database QA riêng đã thử sửa cấu hình combo, bán 2 combo rồi giao riêng 1 bắp. Chi tiết đơn hiển thị bắp `1/2`, nước `0/4` và lịch sử `1 × Bắp lớn`. Nhãn danh sách cho đơn mới giao thành phần và tìm đơn bằng tên món lúc bán được kiểm thêm bằng feature test.
- Playwright CLI kiểm tiếp đơn giao một phần: danh sách hiện “Đang giao thành phần”; ảnh chi tiết 390×844 phát hiện mã dài gây cuộn ngang và giá chèn vùng giao. Sau sửa, tiêu đề dùng số đơn ngắn, dòng sản phẩm xếp grid; trình duyệt đo `scrollWidth=375` với viewport 390. Ảnh kiểm tại `output/playwright/food-partial-mobile-fixed2-top.png`.

## Chưa đủ bằng chứng để kết luận PASS

- Bản clone mới sau sửa so sánh tiền còn 8 order có invoice khác tổng paid, 4 payment và 2 invoice mồ côi, 5 vé trỏ ghế không tồn tại và 36 ghế trỏ phòng không tồn tại. Tám order đã được liệt kê trong `11-clone-reconciliation-2026-11-27.md`. Backup đã restore nhưng do nguồn có MyISAM và dump dùng `--single-transaction`, cần backup nhất quán khi dừng ghi trước khi áp lên nguồn thật.
- POS chưa gộp ba chế độ vào một giỏ/màn. Combo mới đã có snapshot và giao từng thành phần; đơn cũ thiếu dữ liệu thành phần gốc vẫn được xử lý theo số phần, tên menu hiện tại được ghi rõ là tham chiếu chứ không phải tên lúc bán.
- FK bắp nước chặn xóa parent khi có dòng hàng, nhưng chưa ngăn SQL có quyền DELETE xóa trực tiếp dòng hàng hoặc đơn legacy không có dòng; cần chính sách quyền DB và audit lịch sử giao dịch trước production.
- Phạm vi rạp đã phủ các controller rạp, suất chiếu, phòng và ghế, còn thiếu các controller nội dung; lịch sử thanh toán đã hiển thị khoản hoàn mới nhưng CSV vẫn cần đối soát theo ngày duyệt.
- Chưa có kiểm thử đồng thời MySQL cho ghế, check-in và giao đồ; chưa kiểm browser đủ các nhánh, responsive, keyboard, focus, scan QR hoặc in phiếu.
- Chưa có nghiệp vụ hoàn đồ, hủy toàn bộ order và hủy suất có vé; mức tích Stars tại thời điểm bán chưa được snapshot trên invoice cũ.

Chỉ đổi trạng thái tài liệu này sau khi các mục mở có code, migration trên clone dữ liệu thật, test, browser QA và đối soát phù hợp.
