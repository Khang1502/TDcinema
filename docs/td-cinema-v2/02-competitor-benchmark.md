# Đối chiếu nghiệp vụ công khai

**Phạm vi:** Chỉ dùng nội dung công khai kiểm tra ngày 04/12/2026. Đây là nguồn tham khảo cho yêu cầu sản phẩm, không sao chép giao diện, thương hiệu hay giả định về hệ thống admin nội bộ.

| Nguồn công khai | Điều kiểm chứng được | Ứng dụng cho TDCinema |
| --- | --- | --- |
| [Galaxy — hỏi đáp đặt vé](https://www.galaxycine.vn/hoi-dap/) | Hướng dẫn chọn phim, rạp, suất, ghế, combo và thanh toán trong cùng luồng; có mã thành viên/quà tặng | Kiểm tra độ liền mạch của giỏ vé + bắp nước và điều kiện ưu đãi; không sao chép giới hạn số ghế |
| [BHD Star — khuyến mãi](https://www.bhdstar.vn/khuyen-mai-su-kien) | Công khai ưu đãi U22, combo và quyền lợi thành viên theo điều kiện cụ thể | Tách điều kiện áp dụng, thời gian, nhóm khách và phạm vi rạp thành dữ liệu có thể quản lý |
| [Lotte — đặt hàng/thanh toán](https://www.lottecinemavn.com/LCHS/Contents/ticketing/order-settlement.aspx) | Mô tả xác nhận mã đặt vé và các trường hợp xử lý khi bị trừ tiền nhưng không có vé | Thiết kế trạng thái thanh toán/đối soát riêng với vé và hỗ trợ tra cứu giao dịch lỗi |
| CGV | `https://www.cgv.vn/` không truy cập được qua công cụ kiểm chứng lần này | Chưa đưa kết luận so sánh CGV vào quyết định thiết kế |

**Khoảng cách cần kiểm tiếp trong TDCinema:** lưu giỏ hàng xuyên bước, chính sách ưu đãi có cấu hình, đối soát giao dịch lỗi, phân biệt demo với thanh toán thực. Các ví dụ trên chỉ chứng minh trải nghiệm khách hàng công khai; không chứng minh cách họ triển khai backend.
