# TD Cinema

Ứng dụng đặt vé và quản lý rạp chiếu phim xây dựng bằng Laravel 12. Khách có thể xem phim, chọn suất, giữ ghế, đặt vé và bắp nước; nhân viên quản lý bán tại quầy, check-in và báo cáo.

## Chức năng chính

- Trang khách: phim đang chiếu/sắp chiếu, Phim hay tháng, rạp và suất chiếu, ưu đãi, thành viên, lịch sử vé và mã check-in.
- Đặt vé: tối đa 8 ghế mỗi lượt, tối đa 10 phần cho mỗi sản phẩm bắp nước. Các ghế cùng lượt dùng chung mã check-in; đơn bắp nước có mã nhận riêng.
- Vé & check-in: quản lý vé và bắp nước online/tại quầy, bán tại quầy, check-in cả lượt vé, giao từng phần hoặc toàn bộ đơn bắp nước.
- Quản trị: phim, thể loại, rạp, phòng, ghế, suất chiếu, Phim hay tháng, ưu đãi, phương thức thanh toán, lịch sử thanh toán, báo cáo, tài khoản/quyền và nội dung website.

## Yêu cầu môi trường

- PHP 8.2 trở lên cùng các extension theo `composer check-platform-reqs`
- Composer, Node.js và npm
- Database được cấu hình trong `.env` (file mẫu dùng SQLite; có thể cấu hình MySQL)

## Cài đặt trên Windows PowerShell

```powershell
cd D:\TDcinema
composer install
npm.cmd ci
Copy-Item .env.example .env
php artisan key:generate
```

Chỉnh `APP_URL` và các biến `DB_*` trong `.env` theo máy. Nếu dùng SQLite, tạo file `database/database.sqlite` trước khi migrate. Với database đã có dữ liệu, sao lưu và kiểm tra trạng thái migration trước khi chạy tiếp; không tạo lại `APP_KEY` của bản đang dùng.

```powershell
php artisan migrate:status
php artisan migrate
php artisan storage:link
npm.cmd run build
php artisan serve --host=127.0.0.1 --port=8765
```

Mở `http://127.0.0.1:8765/`. Nếu cổng 8765 đang được dùng, chọn cổng khác và cập nhật `APP_URL`. Để phát triển giao diện, chạy `npm.cmd run dev` trong một terminal khác.

Để vé chưa check-in tự hết hiệu lực sau khi suất chiếu kết thúc, cần chạy bộ lập lịch trong một terminal riêng khi dùng `php artisan serve`:

```powershell
php artisan schedule:work
```

Có thể dùng `composer run dev` để khởi động server, queue, Vite và bộ lập lịch cùng lúc. Trên máy chủ, cấu hình cron gọi `php artisan schedule:run` mỗi phút. Lịch sử vé và trang thông báo cũng kiểm tra vé quá hạn khi khách mở trang.

## Kiểm tra

```powershell
php artisan test
npm.cmd run build
```

Bộ test dùng cấu hình riêng trong `phpunit.xml`; kết quả test không thay thế việc kiểm tra migration và thanh toán trên database/môi trường vận hành. Seeder có thể thay đổi dữ liệu mẫu, vì vậy cần xem nội dung seeder trước khi chạy trên database đang sử dụng.

Quản trị viên có thể mở **Đối soát dữ liệu** trên menu admin để xem các hóa đơn lệch tiền và tham chiếu lịch sử bị thiếu. Trang chỉ đọc, không tự sửa số liệu. Khi đối chiếu bằng dòng lệnh, dùng `php artisan cinema:reconcile` và `php artisan membership:audit-points`.

Trong **Thành viên & quyền lợi → Nội dung & tích điểm**, quản trị viên đặt giá trị của 1 Star và bật hoặc tạm dừng đổi điểm. Khách chọn số Stars muốn dùng ở bước thanh toán vé mô phỏng; số điểm và mức giảm được ghi vào hóa đơn. Khi hoàn tiền được duyệt, hệ thống trả lại phần Stars tương ứng. Giá trị quy đổi mới chỉ áp dụng cho đơn tạo sau khi lưu cấu hình.

## Tài liệu

Tài liệu hướng dẫn, khảo sát và minh chứng thử nghiệm của máy phát triển được lưu riêng tại `D:\hướng dẫn\TDcinema`; chúng không cần thiết để chạy ứng dụng.

Kho Git có mã nguồn, bản build giao diện hiện tại và ảnh công khai của phim, rạp, khuyến mãi trong `storage/app/public`. Sau khi clone, chạy `php artisan storage:link` để các ảnh này hiển thị qua `/storage`.

`.env`, thư viện cài đặt, log, cache, cơ sở dữ liệu cục bộ và mã QR của vé đã phát hành được loại khỏi Git. Các ảnh hoặc tệp tải lên sau này cần được kiểm tra trước khi thêm vào Git; không đưa dữ liệu khách hàng hoặc khóa truy cập lên kho công khai.
