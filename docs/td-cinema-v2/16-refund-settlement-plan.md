# REF-01 — tách duyệt yêu cầu và xác nhận tiền đã hoàn

## Bằng chứng lỗi

Hiện tại `RefundController::approve` chuyển yêu cầu sang `approved`, còn `RevenueReportService`, `PaymentController` và `CashierShift` xem chính trạng thái này là tiền đã chi. Vì thế một quyết định duyệt có thể giảm doanh thu/tiền két trước khi khách thực nhận tiền.

## Quy tắc chuyển tiếp

- `pending` → `approved`: quản lý duyệt hủy vé, lưu người/thời gian; chưa ghi nhận dòng tiền hoàn.
- `approved` → `succeeded`: người có quyền xác nhận đã chi; lưu người, thời gian và mã biên nhận/tham chiếu bắt buộc. Hoàn tiền mặt yêu cầu ca đang mở của người xác nhận tại đúng rạp.
- Những dòng `approved` lịch sử giữ nguyên; không tự suy đoán đã chi. Báo cáo tài chính chỉ trừ dòng có chứng cứ `succeeded`; cần đối soát thủ công trước khi xác nhận dòng cũ.
- Tổng yêu cầu đã duyệt/đã chi của cùng payment không vượt số tiền `paid`. Yêu cầu `pending` được xét khi duyệt, nên có thể bị từ chối nếu các yêu cầu khác đã chiếm hết số dư. Lock payment và refund trong transaction.
- Hành động xác nhận lặp không tạo thêm dòng tiền hoặc đảo điểm lần hai.

## Các bước triển khai

1. Test đỏ cho duyệt chưa trừ doanh thu/két, xác nhận chi đúng một lần, dữ liệu lịch sử `approved` chưa được coi là đã hoàn.
2. Migration cộng thêm cột `settled_at`, `settled_by`, `settlement_reference` nullable, không backfill đoán dữ liệu.
3. Controller/route/model và UI để xác nhận chi, cập nhật tài chính theo `succeeded`.
4. Test SQLite liên quan, full suite, build, review; MySQL QA và migration nguồn chỉ sau backup/clone được xác nhận.

**Không chạy migration trên MySQL nguồn trong nhóm này.**

## Kết quả hiện tại

Code và test SQLite đã triển khai. Báo cáo chỉ trừ dòng `succeeded` đủ người, thời gian, chứng từ; bản ghi thiếu chứng cứ hiện trạng thái cần đối soát. Ticket/payment phải thuộc cùng vé hoặc cùng order; vé legacy có nhiều lần thu được chặn để đối soát. Full suite ngày 05/12 đạt 440 test/4.502 assertion, build đạt ở lần kiểm trước. Chưa kiểm MySQL QA/migration.
