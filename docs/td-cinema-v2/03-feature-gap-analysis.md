# Khoảng cách chức năng

| Mã | Phân hệ | Trạng thái | Ưu tiên | Bằng chứng hiện tại / khoảng cách cần xử lý |
| --- | --- | --- | --- | --- |
| DB-01 | Đối soát lịch sử | ADD | P0 | `cinema:reconcile` mới báo lỗi tiền và tham chiếu, không sửa dữ liệu. Cần chứng từ để kết luận nguyên nhân |
| DB-02 | Backup/restore nhất quán | VERIFY | P0 | Backup cũ có nguy cơ không nhất quán do MyISAM ở thời điểm dump; chưa có bản mới sau migration |
| BK-01 | Chống trùng ghế | VERIFY | P0 | Có hold, transaction và unique claim; thiếu bằng chứng race web/POS trên MySQL hiện tại |
| BK-02 | Vé đã trả tiền nhưng không đến | IMPLEMENTED | P1 | Đã thêm `no_show` cho vé paid quá giờ, giữ payment và doanh thu, UI/bộ lọc/báo cáo tách khỏi hủy; legacy cancelled giữ nguyên; cần migration/QA MySQL |
| PAY-01 | Thanh toán production | UPGRADE | P0 | Nhiều cổng đang ở chế độ demo; chưa chứng minh webhook/chữ ký/đối soát production |
| REF-01 | Hoàn tiền | IN_PROGRESS | P0 | Đã tách duyệt khỏi xác nhận chi và chặn phân bổ sai; còn capture dùng chung, food refund, hủy suất có vé và QA MySQL |
| REP-01 | Báo cáo | VERIFY | P0 | Cần so dashboard/CSV với ledger payment/refund, giải thích các order lệch |
| POS-01 | Một giỏ POS | UPGRADE | P1 | Có bán vé kèm combo và bán bắp nước riêng; giỏ thống nhất ba chế độ chưa hoàn chỉnh |
| INV-01 | Quản lý kho | ADD | P1 | Chưa xác minh mô hình tồn kho và chặn bán vượt tồn |
| UI-01 | Trải nghiệm đa thiết bị | VERIFY | P2 | Có giao diện riêng khách/admin; cần audit hệ thống theo kích thước và bàn phím |

Không có đề xuất REMOVE khi chưa chứng minh chức năng thừa. Danh mục mở rộng trong master prompt gồm pricing engine, lịch dạng timeline, trạng thái chuẩn, CMS, thông báo, bảo mật và hiệu năng sẽ được tách thành các nhóm nhỏ sau P0/P1.
