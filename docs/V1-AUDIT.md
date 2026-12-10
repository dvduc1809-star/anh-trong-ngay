# Đánh giá bản v1 (giai đoạn 1, 11/12/2026)

Phạm vi: đọc toàn bộ code v1 (khoảng 6.500 dòng PHP/JS/CSS) và chạy lại toàn bộ test trên máy làm việc (Ubuntu 24.04, PHP 8.3, MariaDB 10.11, Chromium của Playwright 1.63).

## Kết quả chạy test v1 (chưa sửa gì)

| Bộ test | Kết quả |
| --- | --- |
| Test PHP (`php tests/run.php`) | **98 đạt, 0 lỗi**, 751 phép kiểm, 22 giây |
| Playwright, 5 cỡ màn hình 320/375/414/768/1366 | **50 đạt**, 5 bỏ qua (`shots.spec.js` chỉ chạy khi cần chụp màn hình) |

Không có test đỏ nên giai đoạn 1 không phải sửa lỗi nào để test xanh.

## Điểm mạnh (giữ nguyên khi nâng cấp)

- **Kiến trúc gọn, dễ đọc.** PHP thuần, mỗi lớp một việc. Phần tính toán là hàm thuần có test: `Pricing`, `Schedule`, `VietQR`, `Phone`, hình học khung cắt trong `Images`.
- **Trạng thái đơn đi qua một hàm duy nhất** (`Orders::transition`), khoá dòng bằng `SELECT … FOR UPDATE`, mỗi lần đổi đều ghi `order_events`. Có bảng chuyển trạng thái hợp lệ (`TRANSITIONS`).
- **Thanh toán chắc chắn.** Khớp mã đơn theo nhiều cách viết; xử lý chuyển thiếu, chuyển thừa, chuyển hai lần, tiền về sau khi hết hạn; webhook gửi trùng chỉ tính một lần (khoá duy nhất `provider + provider_txn_id`); kiểm khoá API bằng `hash_equals`.
- **Bảo mật nền tốt.** CSRF cho mọi form admin; phiên gắn với trình duyệt; khoá tài khoản sau 5 lần sai, cộng giới hạn theo IP; giới hạn tần suất cho tạo nháp, tải ảnh, chốt đơn, tra cứu, webhook. PDO tắt giả lập prepared statement. Token theo dõi 128 bit, bản nháp có khoá bí mật riêng. Ảnh tải lên luôn được giải mã rồi mã hoá lại thành JPEG, tên file ngẫu nhiên, thư mục `storage/` bị chặn bằng `.htaccess`.
- **Giao dịch CSDL** có thử lại khi gặp deadlock (`Db::tx`).
- **Ảnh phía trình duyệt**: chuyển HEIC trong trình duyệt, hàng đợi tải 2 luồng, tự gửi lại khi lỗi, khôi phục bản nháp khi tải lại trang, cảnh báo ảnh dưới 150 DPI.
- **Test tốt**: test HTTP thật (server `php -S`), test Playwright ở 5 cỡ màn hình có kiểm tràn ngang và chữ trên nút bị xuống dòng.
- **README viết rõ, từng bước** cho cPanel/DirectAdmin.

## Lỗi và rủi ro

Mức độ: **Cao** = phải sửa trước khi chạy thật; **TB** = nên sửa; **Thấp** = ghi nhận. Cột cuối là giai đoạn sẽ xử lý (theo mục 5 của chỉ dẫn project).

| # | Mức | Vấn đề | Giai đoạn |
| --- | --- | --- | --- |
| 1 | Cao | **Dùng Google Fonts** trên mọi trang khách và admin (`views/layout.php`, `views/admin/layout.php`, `views/admin/login.php`). Khách Trung Quốc thường không tải được, trang chậm; CSP phải mở cho `fonts.googleapis.com`. | 5 |
| 2 | Cao | **CSP lỏng**: `script-src 'unsafe-inline' 'unsafe-eval'`, `style-src 'unsafe-inline'`. Trang danh sách đơn admin còn script inline (tự tải lại 60 giây). | 11 |
| 3 | Cao | **Admin chỉ có một loại tài khoản**, không có 2FA, không có nhật ký thao tác. Đổi tài khoản nhận tiền hay khoá webhook không để lại dấu vết. | 10 |
| 4 | Cao | **Bí mật lưu dạng chữ thường** trong bảng `settings` (khoá webhook SePay, token Telegram) và trong **bản sao lưu không mã hoá** (`storage/backups/*.sql.gz` chứa cả dữ liệu khách). | 11, 12 |
| 5 | Cao | **Bỏ hồ sơ màu ICC.** GD không giữ hồ sơ màu khi mã hoá lại, nên ảnh iPhone (Display P3) in ra nhạt hoặc lệch màu. Trình duyệt chỉ mã hoá lại ảnh lớn hoặc HEIC; JPEG nhỏ được gửi nguyên. | 4 |
| 6 | Cao | **Cron không có khoá chống chạy chồng.** Hai lượt chạy trùng nhau có thể sao lưu hai lần, dọn ảnh song song. Riêng chuyển trạng thái thì vẫn an toàn nhờ khoá dòng. | 12 |
| 7 | TB | **Người ngoài có thể khoá tài khoản admin**: nhập sai 5 lần (từ bất kỳ IP nào) là khoá 15 phút. | 10 |
| 8 | TB | Phiên admin chỉ gắn với User-Agent; không có trang xem/đăng xuất từng phiên. | 10 |
| 9 | TB | **Ảnh bị xoá tính theo ngày tạo nháp** (7 ngày), không theo ngày đơn xong. Đơn hết hạn hoặc bị huỷ vẫn giữ ảnh đủ 7 ngày. Chưa có hạn riêng cho ảnh thẻ. | 6, 11 |
| 10 | TB | **File in và zip được tạo ngay trong request** của admin (`set_time_limit(0)`), không có hàng đợi. Đơn nhiều ảnh có thể vượt giới hạn thời gian/bộ nhớ của shared hosting. | 3 |
| 11 | TB | Ảnh lưu tối đa 3600 px cạnh dài: vừa đủ cho A4 ở 300 DPI (3508 px) nhưng không còn dư cho phần tràn. Ảnh 25 MP khi xoay EXIF + làm phẳng nền có thể dùng gần 300 MB RAM (giới hạn 384 MB). | 4 |
| 12 | TB | Định dạng tiền `5.000đ`, trong khi SPEC yêu cầu `5.000 ₫`. Chỉ có tiếng Việt và tiếng Anh. | 5 |
| 13 | TB | Công suất ngày tính theo **số tấm**, chưa theo số tờ A4. Một khổ cho cả đơn. | 2 |
| 14 | TB | `heic2any.min.js` 0.4.5 (1,35 MB) được kèm sẵn nhưng không ghi phiên bản/giấy phép. Thư viện này đóng gói libheif (LGPL) biên dịch bằng Emscripten và có gọi `new Function(...)` (em đã kiểm trong file), nên đây là lý do phải giữ `'unsafe-eval'` nếu vẫn dùng nó. | 11 |
| 15 | TB | Upload chỉ giới hạn số lần (600 ảnh/giờ/IP), chưa giới hạn **tổng dung lượng** mỗi đơn và mỗi IP. | 11 |
| 16 | TB | Danh sách đơn admin: tối đa 300 dòng, không phân trang; tìm số điện thoại bằng `LIKE '%…%'`; tự tải lại cả trang mỗi 60 giây. | 8, 10 |
| 17 | Thấp | Form tra cứu `/tra-cuu` không có CSRF. Rủi ro thấp vì chỉ chuyển hướng tới trang đơn, nhưng nên thêm cho đồng bộ. | 11 |
| 18 | Thấp | Webhook SePay chưa có tuỳ chọn chỉ nhận từ danh sách IP. | 11 |
| 19 | Thấp | Xoay ảnh theo EXIF chỉ áp dụng cho JPEG (HEIC đã được trình duyệt chuyển sang JPEG). Test v1 chỉ thử 3 hướng và cần Python Pillow để tạo ảnh lúc chạy. | 1 (đã làm) |
| 20 | Thấp | Chưa có phân tích tĩnh (PHPStan), chưa có CI. | 1 (đã làm) |
| 21 | Thấp | Cấu trúc CSDL nằm trong một file `schema.sql`, cài bằng `install.php`, **không có migration**: nâng cấp về sau không có cách giữ dữ liệu an toàn. | 1 (đã làm) |
| 22 | Thấp | Sao lưu dùng danh sách bảng viết cứng (`Backup::TABLES`): bảng mới thêm sau này sẽ bị bỏ sót. | 1 (đã làm) |
| 23 | Thấp | Trang lỗi có câu tiếng Việt viết cứng ("Có lỗi xảy ra"), không qua từ điển. | 1 (đã làm) |
| 24 | Thấp | Trang lỗi (404…) mất lề ngang trên điện thoại: `.err-page` ghi đè `padding` của `.narrow`, chữ sát mép màn hình. | 1 (đã làm) |

## Đã sửa trong giai đoạn 1

- Mục 20: thêm PHPStan level 6 và CI GitHub Actions (PHP 8.1 không Imagick, PHP 8.4 có Imagick, MySQL 8, Playwright, khoá dịch, audit phụ thuộc, gói phát hành).
- Mục 21: hệ thống migration (`database/migrations`, bảng `schema_migrations`, `cron/migrate.php`, nút **Cập nhật CSDL** chỉ cho chủ tiệm). CSDL v1 có sẵn nâng cấp được mà không mất dữ liệu; có test với dữ liệu mẫu v1.
- Mục 22: sao lưu tự lấy mọi bảng trong CSDL (trừ bảng tạm `rate_limits`).
- Mục 23: câu lỗi chung đưa vào từ điển (`err.generic_title`).
- Mục 19: thêm 8 ảnh mẫu `tests/fixtures/exif/orientation-1..8.jpg`; test giờ kiểm đủ 8 hướng EXIF và không cần Python. Kết quả: code v1 xoay/lật đúng cả 8 hướng.
- Mục 24: trả lại lề ngang 20 px cho trang lỗi (dùng chung cho trang bảo trì mới).
- Thêm vào trang Kiểm tra hệ thống: có Imagick hay không, và trạng thái cấu trúc CSDL.
