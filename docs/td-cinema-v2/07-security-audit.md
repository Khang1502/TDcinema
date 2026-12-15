# Security audit — trạng thái ban đầu

**Chưa hoàn tất.** Không coi kết quả test hiện tại là chứng nhận an toàn production.

| Nhóm | Bằng chứng hiện tại | Việc tiếp theo |
| --- | --- | --- |
| Phân quyền chi nhánh | Phát hiện dashboard và XLSX dashboard chưa ép rạp phân công; lịch sử payment bỏ sót giao dịch đồ cũ. Đã thêm phạm vi server-side và test đỏ/xanh. | Chạy full regression, review và kiểm IDOR trên mọi route còn lại |
| Thanh toán | Cổng online có luồng demo; POS VietQR yêu cầu thu ngân xác nhận | Tách demo/sandbox/production, xác thực callback, idempotency và số tiền |
| Dữ liệu lịch sử | Có orphan nên một số FK chưa thể siết | Đối soát chứng từ và kiểm constraint trên clone |
| Upload, XSS, CSRF, rate limit, secrets | Trang chủ từng xuất JSON-LD của phim với dấu `<` thô, cho phép tên phim chứa `</script>` thoát khỏi thẻ script. Ngày 06/12 đã mã hóa ký tự HTML trong cả ba JSON-LD và thêm test tái hiện; full SQLite 581 test/5.240 assertion đạt. | Tiếp tục audit từng controller/form/request, inline script, upload và dependency; không đưa secret vào tài liệu |
| Audit log tài chính | Chưa xác minh đủ thao tác đổi giá/quyền/hoàn/đóng ca | Thiết kế bản ghi actor, thời điểm, lý do, trước/sau không chứa bí mật |

Không công bố kết luận PASS cho các mục chưa kiểm.
