# Hệ thống giao diện TD Cinema: trạng thái hiện tại

## Nền tảng đang dùng

- Laravel Blade và CSS/JavaScript hiện có; font Be Vietnam Pro có tệp local để hiển thị tiếng Việt. Khách hàng dùng nền sáng; vận hành admin/POS dùng nền xanh navy, điểm nhấn xanh/cam đã có trong `public/assets/css/admin/base.css`.
- Các card vé và bắp nước hiển thị poster/ảnh món từ model, dùng placeholder SVG khi thiếu ảnh. Nút thao tác phân biệt hành động chính, hủy và trạng thái thành công.
- Trên form POS, nhập tiền khách đưa là number với giới hạn và server xác thực lại; trạng thái ca đang mở và link mở ca hiển thị trước form. Trên chi tiết vé, lý do hủy/hoàn dùng textarea có nhãn và trạng thái pending/approved; chi tiết đồ ghi từng lượt giao.
- Màn ca thu ngân mới dùng card tổng quan, số tiền dự kiến nổi bật, form đối soát và bảng lịch sử cuộn ngang khi màn hình hẹp; focus dùng outline rõ.
- Màn bắp nước hiển thị trạng thái “Đang giao thành phần” nếu đã giao bắp/nước nhưng chưa đủ một combo. Tên đơn ngắn ở tiêu đề, mã nhận đồ đầy đủ ở khối đối chiếu; nút và ô số lượng giao có chiều cao tối thiểu 44px, focus rõ. Ở 390px, dòng sản phẩm chuyển thành grid để giá không chèn lên nút giao thành phần.

## Quy tắc cần thống nhất trước nghiệm thu UI

| Thành phần | Quy tắc đề xuất cần áp dụng đồng bộ | Tình trạng |
| --- | --- | --- |
| Cỡ chữ | Nội dung thường ≥14px; mô tả tối thiểu 12px; tiêu đề phân bậc rõ. | Nhiều màn admin cũ còn 9–11px. |
| Điều hướng | Một mục trong sidebar cho mỗi luồng, back link đầu trang chi tiết, active state theo route. | Có ở vé/đồ/ca; cần rà soát toàn admin. |
| Trạng thái | Mỗi đối tượng ghi rõ trạng thái, số đã xử lý/tổng và thao tác tiếp theo. | Vé/đồ có; refund và order tổng hợp còn thiếu. |
| Form | Nhãn hiển thị, lỗi sát trường, focus rõ, khóa nút sau submit, server vẫn kiểm tra. | POS có một phần; cần kiểm bàn phím và mobile. |
| Responsive | POS desktop/tablet, scan mobile, bảng có vùng cuộn và nhãn rõ. | Đã smoke test chi tiết bắp nước ở 390px, còn cần rà toàn hệ thống. |

Skill `ui-ux-pro-max` đã được cài ở `.agents/skills/ui-ux-pro-max`; đã đọc quy tắc về touch target, focus và cỡ chữ. Script tra cứu chưa chạy được vì máy hiện chỉ có lối tắt Python của Windows, không có Python 3 thực thi; không coi phần tra cứu là hoàn thành. Đã đọc `web-design-guidelines` và kiểm màn bắp nước theo quy tắc vùng bấm, nhãn form, focus, ảnh có kích thước và xử lý chữ dài. Playwright đã xác minh trang chi tiết đơn giao một phần ở viewport 390px: `documentElement.scrollWidth=375`, `innerWidth=390`; ảnh tại `output/playwright/food-partial-mobile-fixed2-top.png`. Audit toàn hệ thống vẫn còn mở.
