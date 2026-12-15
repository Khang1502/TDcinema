# Đối soát bản sao dữ liệu ngày 27/11/2026

Nguồn là bản backup ngày 19/11/2026 restore vào `tdcinema_backfill_fixed_20261127` trên MySQL thử nghiệm cổng 3309. **Không có thao tác ghi lên database đang dùng `tdcinema` cổng 3308.** Bản backup này không bảo đảm nhất quán nếu nguồn MyISAM có giao dịch ghi trong lúc dump.

## Kết quả migration và backfill trên clone

| Chỉ số | Trước | Sau |
| --- | ---: | ---: |
| Vé | 132 | 132 |
| Đơn bắp nước | 35 | 35 |
| Dòng bắp nước | 9 | 9 |
| Payment | 138 | 138 |
| Invoice | 42 | 42 |
| Tổng payment `paid` | 55.325.200,03 đ | 55.325.200,03 đ |
| Tổng invoice | 50.459.450,00 đ | 50.459.450,00 đ |

Migration `000000`–`000012` chạy xong. Backfill tạo 77 order, lần chạy thứ hai tạo 0 order. Sau backfill không còn vé/đơn bắp nước thiếu `order_id`. Dashboard render được trên clone đã migrate và trên bản restore legacy riêng chưa migrate với code tương thích truy vấn mới.

## Invoice khác tiền đã thanh toán

Backfill sau sửa báo **8 lượt** có invoice khác tổng payment `paid`, khớp **8 order** dưới đây. Trước sửa, phép tính float coi chênh lệch đúng `0,01 đ` của order ID `36` (invoice `575.000,00 đ`, payment `575.000,01 đ`) là lớn hơn ngưỡng `0,01 đ`, nên báo nhầm 9 lượt. Test hồi quy xác nhận ngưỡng đúng trên SQLite và MySQL thử nghiệm.

| Order ID | Invoice (đ) | Payment `paid` (đ) | Chênh lệch (đ) |
| ---: | ---: | ---: | ---: |
| 6 | 987.000,00 | 90.000,00 | 897.000,00 |
| 7 | 1.334.000,00 | 166.750,00 | 1.167.250,00 |
| 8 | 1.272.000,00 | 159.000,00 | 1.113.000,00 |
| 16 | 1.590.000,00 | 227.142,86 | 1.362.857,14 |
| 26 | 3.170.000,00 | 2.773.750,00 | 396.250,00 |
| 51 | 389.000,00 | 189.000,00 | 200.000,00 |
| 54 | 240.000,00 | 80.000,00 | 160.000,00 |
| 57 | 11.400.000,00 | 10.560.000,00 | 840.000,00 |

Giá trị invoice có thể bao gồm hoặc thiếu khoản khác; bảng trên chỉ nêu sai lệch, không gán nguyên nhân. Đối chiếu chứng từ gốc, chính sách giảm giá và lịch sử thu/hoàn trước khi chốt `orders.total_amount` trên dữ liệu thật.

## Tham chiếu thiếu trong dữ liệu cũ

| Loại | ID bản ghi | Tham chiếu thiếu |
| --- | --- | --- |
| Payment chưa gắn order | 21, 22, 44, 45 | Vé 25, 26, 48, 49 |
| Invoice chưa gắn order | 8, 14 | Vé 25, 48 |
| Vé thiếu ghế | 1, 2, 50, 51, 78 | Ghế 1, 146, 3999, 3998, 5444 tương ứng |
| Ghế thiếu phòng | 36 ghế | Phòng 14 |

Không tự tạo ghế/phòng/vé thay thế và không xóa các giao dịch mồ côi. Cần xác minh dữ liệu gốc hoặc chứng từ trước khi quyết định sửa tham chiếu. Hai FK `tickets.seat_id → seats` và `seats.room_id → rooms` chưa thể siết RESTRICT trên clone vì những bản ghi này.

## Điều kiện trước khi nâng cấp nguồn

1. Dừng ghi, backup lại nguồn MyISAM nhất quán và restore kiểm tra.
2. Đối soát 8 order lệch và các payment/invoice mồ côi.
3. Xác minh cách xử lý các tham chiếu ghế/phòng thiếu mà vẫn giữ lịch sử đúng.
4. Chạy lại migration/backfill trên bản restore mới, so số lượng, tổng tiền, mã cũ và idempotency; thử dashboard, POS, check-in, báo cáo trên clone.
5. Chỉ sau đó mới lên lịch nâng cấp database thật; không dùng `migrate:fresh` hoặc chạy test `RefreshDatabase` trên nguồn/clone.
