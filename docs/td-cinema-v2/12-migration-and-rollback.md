# Migration, backup và rollback

Nhóm DB-01 **không thêm hoặc chạy migration**. Thay đổi chỉ gồm mã báo cáo và phép tính của backfill khi được gọi. Lệnh `cinema:reconcile` chạy transaction chỉ đọc; lệnh `cinema:backfill-orders --dry-run` chỉ kiểm đếm và cũng không ghi.

## Migration REF-01 chưa áp dụng trên MySQL nguồn

`2026_12_04_000000_add_refund_settlement_evidence.php` thêm ba cột nullable để giữ nguyên các yêu cầu cũ. Không tự chuyển `approved` sang `succeeded`. Chạy trên clone QA sau backup/restore và đối soát; kiểm thao tác duyệt, xác nhận chi và tổng báo cáo trước khi áp dụng nguồn. Rollback migration bị chặn nếu có dòng `succeeded`, vì xóa cột sẽ mất chứng cứ chi tiền. Với dữ liệu lịch sử `succeeded` thiếu chứng cứ, phải đối soát thủ công; báo cáo mới không trừ chúng.

`2026_12_07_000002_add_food_refund_target.php` cho `refund_requests.ticket_id` nullable và thêm `food_order_id` nullable có khóa ngoại để lưu hoàn đơn bắp nước độc lập. Đã chạy trên clone MySQL QA độc lập ngày 07/12/2026; nguồn vẫn chưa áp dụng. Rollback từ chối nếu có bất kỳ yêu cầu hoàn food, vì xóa đích sẽ mất lịch sử. Browser QA đã thử yêu cầu, duyệt và xác nhận chi khoản food được phân bổ; chưa diễn tập rollback trên clone đã có dữ liệu.

`2026_12_07_000003_track_cancellation_issue_resolution.php` thêm người/thời điểm/lý do/chứng từ giải quyết ngoại lệ và bảng nối nhiều food order với một ngoại lệ hủy suất. Ngoại lệ cũ không tự nhận food order khi không đủ căn cứ; phải đối soát thủ công. Rollback từ chối khi đã có bất kỳ dòng nối hoặc ngoại lệ resolved. Đã chạy migration trên clone MySQL QA độc lập; chưa diễn tập đóng ngoại lệ và rollback trên clone, nguồn chưa áp dụng.

`2026_12_07_000004_create_payment_allocations.php` tạo sổ phân bổ khoản thu cũ: mỗi dòng có đích vé hoặc bắp nước, số tiền, người phân bổ, thời điểm và tham chiếu/diễn giải chứng từ. Migration không backfill hoặc đổi `payments`, `orders`, vé hay hóa đơn; rollback từ chối khi đã có dòng phân bổ. Service, route và form quản lý đã nối hoàn vé/food, báo cáo và dashboard theo phần được chứng minh. Clone MySQL QA đã migrate và thử hai tiến trình tranh phân bổ/duyệt/chi, cùng luồng browser; nguồn chưa áp dụng. Khoản chưa phân bổ vẫn phải đối soát thủ công.

Clone QA ngày 07/12 được restore từ dump có SHA-256 `E8393C95CEBE2763DA7E48542729D0FA602C880823B56260790486A19CA827CE`; sáu migration mới chạy trên database `tdcinema_qa_allocation_20261207` tại cổng localhost 3318. Báo cáo `storage/app/qa/allocation-postmigration-reconcile-20261207.json` khớp counts/amounts/issues/engines của báo cáo sau migration trước đó trước khi tạo fixture. Đây chỉ là bằng chứng clone; không suy diễn dữ liệu nguồn đã sạch hoặc migration đã được phép chạy trên nguồn.

## Trước migration/sửa dữ liệu tương lai

1. Dừng ghi và tạo backup MySQL nhất quán; ghi checksum, thời điểm, schema/row count và kiểm restore trên clone mới.
2. Chạy đối soát nguồn và clone; so số dòng, tổng theo xu, mã QR/legacy, FK, engine và index.
3. Tạo migration thuận/đảo cho từng nhóm nhỏ; nêu rõ trường hợp không thể rollback vì đã có lịch sử.
4. Chạy trên QA/clone độc lập; thử MySQL transaction, constraint, idempotency và nghiệp vụ web/POS.
5. Lên lịch áp dụng trên nguồn sau khi có bằng chứng và quyết định nghiệp vụ. Không dùng `migrate:fresh`, `migrate:reset`, `db:wipe`.

## Rollback nhóm DB-01

Có thể bỏ lệnh báo cáo và phục hồi code trước nhóm này vì không đổi schema. Nếu đã dùng phiên bản backfill mới trên một clone, rollback code **không** đảo các order đã tạo; phải đối chiếu theo ID/mã và phục hồi từ backup clone nếu cần. Không chạy backfill ghi trên nguồn khi chưa xử lý các lỗi lịch sử ở `06-database-upgrade.md`.

## Áp dụng kho và chứng từ ca trên MySQL nguồn ngày 12/12/2026

Yêu cầu trực tiếp là làm trang kho và ca thu ngân hoạt động. Backup `storage/app/qa/source-pre-inventory-shifts-20261212.sql` được tạo với khóa đọc toàn cục, 31.774.918 byte, SHA-256 `D54F8712577CDCF29B644E03D4925E9A214A89F230D46C9FBB17A20CB9A2ACBC`. Bản này đã restore thành `tdcinema_qa_inventory_shifts_20261212`; báo cáo đối soát trước migration bằng nguồn và sau migration clone không đổi. Clone HTTP đã kiểm ghi phiếu nhập và đối soát ca.

Trong maintenance mode, nguồn chỉ chạy `2026_12_04_000000`, `2026_12_06_000000` đến `2026_12_06_000004`, và `2026_12_11_000001` bằng `migrate --path`, không chạy các migration còn lại hoặc backfill. Cả 7 `Ran`; ứng dụng đã `up`. Báo cáo nguồn trước/sau khớp. Không rollback tự động sau khi admin bắt đầu ghi nguyên liệu/chứng từ vì có thể mất bằng chứng; khi cần phục hồi phải kiểm báo cáo, đối chiếu giao dịch sau backup và diễn tập trên clone mới trước.
