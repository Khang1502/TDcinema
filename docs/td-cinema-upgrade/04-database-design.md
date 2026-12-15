# Thiết kế dữ liệu giao dịch TD Cinema

Ngày rà soát: 18/11/2026. Tài liệu này mô tả schema đã triển khai ở nhánh hiện tại và ghi rõ phần chưa triển khai.

## Quan hệ đang dùng

```mermaid
erDiagram
    ORDERS ||--o{ TICKETS : contains
    ORDERS ||--o{ FOOD_ORDERS : contains
    ORDERS ||--o{ PAYMENTS : records
    ORDERS ||--o{ INVOICES : records
    SHOWTIMES ||--o{ TICKETS : screens
    SEATS ||--o{ TICKETS : occupies
    TICKETS ||--o| TICKET_CHECKINS : admits
    FOOD_ORDERS ||--o{ FOOD_ORDER_ITEMS : contains
    FOOD_ORDER_ITEMS ||--o{ FOOD_FULFILLMENTS : delivered_in
    TICKETS ||--o{ REFUND_REQUESTS : refund_requested
    CASHIER_SHIFTS ||--o{ ORDERS : cash_sales
    CASHIER_SHIFTS ||--o{ REFUND_REQUESTS : cash_refunds
```

`orders` là giao dịch gốc. `tickets` biểu diễn quyền vào từng ghế; `food_orders` và `food_order_items` biểu diễn quyền nhận đồ. Từng vé và dòng đồ giữ trạng thái riêng dù cùng QR. Các cột `order_id` trên bảng cũ vẫn nullable để migration và backfill chạy theo giai đoạn. Không xóa vé, payment hoặc invoice lịch sử.

| Bảng/cột | Mục đích | Ràng buộc hiện tại |
| --- | --- | --- |
| `orders.qr_token` | Token QR chung, 192 bit ngẫu nhiên, tiền tố `TD-` | Unique, không phải ID tuần tự. |
| `orders.idempotency_key` | Khóa gửi lại POS | Nullable unique. |
| `orders.user_id`, `sold_by`, `cinema_id` | Người mua, nhân viên bán và rạp giao dịch | FK; khách vãng lai để `user_id` null. |
| `orders.legacy_ticket_code`, `legacy_food_code` | Tra cứu mã cũ sau khi cấp QR mới | Index; không được chấp nhận như token QR mới. |
| `tickets.active_claim` | Vé còn quyền chiếm ghế | `1` cho vé còn hiệu lực, null cho vé cancelled; unique `(showtime_id, seat_id, active_claim)`. |
| `ticket_checkins.ticket_id` | Lịch sử soát một ghế | Unique, không check-in cùng vé hai lần; có `checked_in_by`, `checked_in_at`, `selection_type`. |
| `food_order_items.fulfilled_quantity` | Số phần đã giao theo dòng hàng | Giữ sẵn từ code trước; được đối chiếu với ledger mới cho các lần giao sau migration. |
| `food_items.components` | Cấu hình thành phần menu | JSON gồm tên và số lượng của từng thành phần trong một combo. |
| `food_order_items.product_name`, `components_snapshot` | Tên và thành phần lúc bán | Snapshot JSON lưu tên, số lượng mỗi combo, số đã giao; đơn cũ để null nếu không có dữ liệu gốc. |
| `food_fulfillments` | Một sự kiện giao dòng hàng/thành phần | Có `quantity`, `fulfilled_by`, `cinema_id`, `fulfilled_at`, `mode`, `component_index`, `component_name`; chỉ ghi tăng, không xóa sự kiện. |
| `orders.cash_received`, `cash_change` | Tiền khách đưa và tiền thối | Chỉ có ở đơn quầy; `total_amount` và payment giữ số phải trả. |
| `cashier_shifts` | Mở/đóng ca và đối chiếu két | Một ca mở cho mỗi thu ngân qua unique `(cashier_id, active_claim)`; lưu đầu ca, dự kiến, thực đếm, chênh lệch, giải trình. |
| `refund_requests` | Yêu cầu hoàn từng vé | Giữ payment thu gốc; có lý do, người gửi, người duyệt, số tiền, ngày duyệt và ca chi tiền mặt. |
| `users.points_debt`, `refund_requests.points_reversed` | Stars đã tích nhưng khách đã dùng trước khi hoàn | Trừ Stars còn có, ghi phần cần bù và trừ dần từ lần tích sau; không cho số dư âm. |
| FK vé/ghế/suất | Chặn xóa dây chuyền lịch sử | `tickets.seat_id`, `tickets.showtime_id`, `showtimes.room_id`, `showtimes.movie_id`, `seats.room_id` dùng RESTRICT. |
| FK dòng bắp nước | Chặn xóa dây chuyền lịch sử | `food_order_items.food_order_id` và `food_order_items.food_item_id` dùng RESTRICT. |

## Bất biến nghiệp vụ

1. Một lần checkout thành công tạo một `orders`; toàn bộ vé và đồ trong lần đó dùng `orders.qr_token`. Tạo order, vé, đồ, payment và invoice trong cùng transaction.
2. Không được có hai vé chưa hủy chiếm cùng cặp suất/ghế. Vé hủy giữ lịch sử nhưng `active_claim` null để bán lại. Trạng thái vé phải đổi qua code nghiệp vụ, vì cập nhật SQL trực tiếp phải đồng bộ `active_claim`.
3. Check-in chỉ nhận vé confirmed, đã thanh toán, đúng lượt và suất chưa kết thúc. Nhân viên chọn ghế; thao tác “toàn bộ” là form riêng. Lock các vé và payment trong transaction, cập nhật vé rồi ghi `ticket_checkins`.
4. `orders.total_amount` là giá trị giao dịch lúc mua. Với dữ liệu cũ, lấy invoice nếu có, nếu không lấy tổng payment đã trả; không cộng food lần nữa khi payment vé online đã bao gồm food.
5. Payment gốc không được xóa hoặc đổi thành tiền khách đưa. Hoàn vé đã thanh toán ghi `refund_requests` ở trạng thái pending; Manager/Admin duyệt trước giờ chiếu mới hủy vé, ghi khoản hoàn ngày duyệt. Quá hạn không tự hoàn.
6. Ca tiền mặt: `expected_cash = opening_cash + SUM(orders.total_amount của ca) - SUM(refund_requests.amount đã duyệt và chi trong ca)`. Chênh lệch với tiền đếm thực tế phải có giải trình.
7. Sửa số ghế không tạo lại ID. Vị trí ngoài sức chứa chuyển inactive; nếu còn vé hiệu lực cho suất tương lai hoặc hold online thì không được giảm. Khóa ngoại RESTRICT chặn xóa ghế/suất đang có lịch sử.
8. Với combo có snapshot, `fulfilled_quantity` chỉ tăng khi đã đủ mọi thành phần của một phần combo. Các thành phần có thể giao ở nhiều lượt; từng lần ghi ledger và không vượt `quantity` của thành phần nhân số combo. Tên/số lượng thành phần đã bán không phụ thuộc menu sau đó.
9. Xóa trực tiếp sản phẩm đã bán hoặc đơn có dòng hàng bị FK từ chối. Sản phẩm cần ngừng kinh doanh phải chuyển `unavailable`.

## Giới hạn hiện tại phải giải quyết trước nghiệm thu

- `ticket_checkins` chỉ lưu lần check-in thành công. Cần thêm nhật ký quét bị từ chối, cấp lại QR và hoàn tác có phê duyệt.
- Combo vẫn là một dòng `food_order_items`; đơn cũ không có snapshot không thể khôi phục chính xác thành phần từ menu hiện hành. Cần đối soát riêng nếu muốn nhập lịch sử thành phần.
- Với dòng cũ chưa có `product_name`, UI ghi rõ tên đang hiển thị là **tên menu hiện tại**, không giả định đó là tên lúc bán; giao theo số phần và đối chiếu với khách. Không backfill thành phần hoặc tên lúc bán bằng suy đoán.
- FK RESTRICT chặn xóa sản phẩm/đơn khi còn dòng hàng, nhưng không ngăn tài khoản SQL có quyền DELETE xóa trực tiếp dòng hàng hoặc đơn cũ không có dòng. Cần giới hạn quyền SQL và audit mọi lệnh xóa dữ liệu giao dịch trước production; đây chưa phải ledger bất biến ở tầng DB.
- Hold ghế online còn ở cache. Unique ticket chặn bán trùng sau checkout, nhưng cần chứng minh race POS/online trên MySQL và thống nhất hold ở một nguồn.
- Đơn bắp nước mới do admin bán tại quầy lấy rạp từ ca đang mở; đơn cũ có thể thiếu `cinema_id`, cần đối soát khi backfill.
- Hoàn bắp nước, hoàn một phần combo, hủy cả lượt đặt, hủy suất và duyệt ngoại lệ sau giờ chiếu chưa triển khai.
- Điều chỉnh Stars dùng mức `earn_unit` hiện hành khi hoàn, trong khi invoice cũ chưa lưu snapshot mức tích điểm tại lúc mua; cần backfill/snapshot trước khi kết luận chính xác cho lịch sử có thay đổi cấu hình.
- MySQL thật tại cổng 3308 chưa kết nối được trong lần kiểm tra này. MySQL test độc lập ở cổng 3309 xác minh migration trên schema trống; chưa thay thế kiểm thử trên bản sao dữ liệu thật.
