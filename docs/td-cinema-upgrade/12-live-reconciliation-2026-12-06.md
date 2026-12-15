# Đối soát nguồn và bản sao nhất quán ngày 06/12/2026

## Phạm vi và bảo vệ dữ liệu

- MySQL nguồn: `tdcinema` tại `127.0.0.1:3308`, chỉ dùng truy vấn đọc và `cinema:backfill-orders --dry-run`. Không chạy migration, backfill ghi hoặc PHPUnit `RefreshDatabase` trên nguồn.
- Nguồn có 18 bảng MyISAM và 22 bảng InnoDB. Sao lưu bằng `mysqldump --lock-all-tables` để giữ cùng một thời điểm đọc. File `storage/app/qa/source-consistent-20261206.sql` có 31.771.193 byte, SHA-256 `4f1a9eddfa1f4d2c934fb0c64810b8dc276d39364125faf6a0d3cb913bda7cb9`; nằm dưới thư mục bị Git ignore.
- Restore vào database mới `tdcinema_qa_upgrade_20261206`. Báo cáo `cinema:reconcile --json` ở nguồn và clone **khớp hoàn toàn** về số lượng, tiền, vấn đề và engine trước migration. Dry-run migration không ghi. Sau 13 migration chỉ trên clone, số lượng, tiền và vấn đề vẫn khớp baseline; migration mới trên nguồn vẫn `Pending`.

## Số liệu nguồn được xác minh lại

| Chỉ số | Giá trị |
| --- | ---: |
| Order | 81 |
| Vé | 143 |
| Đơn bắp nước | 39 |
| Payment | 153 |
| Invoice | 46 |
| Tổng payment `paid` | 58.767.800,03 đ |
| Tổng invoice | 53.902.050,00 đ |

`cinema:backfill-orders --dry-run` báo 0 vé/đơn bắp nước chưa gắn order, 4 payment và 2 invoice chưa gắn order, tổng tiền đã thu trước dry-run 58.767.800,03 đ, số order dự kiến tạo 0. Đây là kết quả đọc, không ghi.

## Các khoản cần chứng từ trước khi sửa

| Order | Invoice (đ) | Payment `paid` (đ) | Chênh lệch (đ) |
| ---: | ---: | ---: | ---: |
| 6 | 987.000,00 | 90.000,00 | 897.000,00 |
| 7 | 1.334.000,00 | 166.750,00 | 1.167.250,00 |
| 8 | 1.272.000,00 | 159.000,00 | 1.113.000,00 |
| 16 | 1.590.000,00 | 227.142,86 | 1.362.857,14 |
| 26 | 3.170.000,00 | 2.773.750,00 | 396.250,00 |
| 51 | 389.000,00 | 189.000,00 | 200.000,00 |
| 54 | 240.000,00 | 80.000,00 | 160.000,00 |
| 57 | 11.400.000,00 | 10.560.000,00 | 840.000,00 |

- Payment thiếu order: 21, 22, 44, 45; invoice thiếu order: 8, 14.
- Vé thiếu ghế: 1, 2, 50, 51, 78. Ghế thiếu phòng: 36 bản ghi, ID 967–1002. Hai invoice #3 và #4 chưa có payment `paid` tương ứng. Order #36 lệch đúng 0,01 đ và được phân loại riêng theo ngưỡng đối soát, không gộp vào 8 mismatch.
- Không suy đoán invoice hay payment nào đúng từ chênh lệch. Cần chứng từ thu, hóa đơn, hoàn tiền, lịch sử ghế/phòng và chính sách giá tại thời điểm giao dịch. Những trường hợp không có chứng từ được giữ trong danh sách cần xử lý thủ công; không tự chỉnh tiền hoặc tạo ghế/phòng giả.

## Kiểm thử trên clone

`tests/qa/mysql_race.php` chỉ nhận database tên `tdcinema_qa_*` và cờ `TD_QA_RACE=1`. Lần chạy cuối trên fixture QA rạp #36/SKU #5/mã #59/suất #249347/ghế #15712: hai tiến trình tranh một đơn vị tồn, một xuất và một đợi 1.624 ms rồi bị từ chối; tồn cuối 0, ledger đúng 2 bút toán kể cả nhập đầu kỳ. Tranh một lượt và 10.000 đ ngân sách mã: một consume, một đợi 1.534 ms rồi bị từ chối; lượt còn 0, chi 10.000 đ. Tranh cùng một ghế active: holder giữ vé chưa commit, contender đợi unique lock 1.451 ms rồi bị từ chối; chỉ một vé active. Fixture chỉ có trên QA và được giữ để truy vết. Các lần chạy thử trước cũng để lại fixture QA; baseline clone trước race được lưu riêng. Chưa chứng minh race ở toàn bộ HTTP checkout, check-in, giao đồ; cần các phép thử tiếp theo.
