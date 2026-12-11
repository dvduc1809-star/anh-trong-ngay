# Ảnh Trong Ngày — web đặt in ảnh lấy trong ngày

Khách chọn ảnh trên điện thoại hoặc máy tính, chọn khổ, căn khung, quét VietQR để thanh toán, rồi theo dõi đơn đến lúc nhận ảnh.
Anh quản lý đơn, tải file in đúng khổ và chỉnh giá trong trang `/admin`.

- **Công nghệ:** PHP 8.1+ và MySQL/MariaDB, không framework và không cần Composer khi chạy thật.
- **Hosting:** chạy được trên shared hosting AZDIGI (cPanel hoặc DirectAdmin).

---

## 1. Hosting cần có

| Mục | Yêu cầu |
| --- | --- |
| PHP | 8.1 trở lên, bật `gd`, `pdo_mysql`, `zip`, `mbstring`; nên bật thêm `exif`, `intl` |
| CSDL | MySQL 5.7+ hoặc MariaDB 10.3+ |
| Giới hạn PHP | `upload_max_filesize ≥ 20M`, `post_max_size ≥ 25M`, `memory_limit ≥ 256M`. File `public/.user.ini` đã đặt sẵn các giá trị này |
| Cron | Chạy được lệnh PHP mỗi 5 phút |
| HTTPS | Bắt buộc. Dùng Cloudflare (SSL Full) hoặc SSL miễn phí của hosting |

Sau khi cài xong, mở **Admin › Cài đặt › Kiểm tra hệ thống**. Mục nào chưa đạt sẽ có dấu `!` kèm cách sửa.

## 2. Cài đặt lần đầu

1. **Tạo CSDL** trong cPanel/DirectAdmin (MySQL Databases). Tạo database và user, rồi cấp toàn quyền cho user trên database đó.
2. **Tải code lên**, ví dụ vào `/home/<user>/inanh/`. Nên đặt cả thư mục **ngoài** `public_html`.
3. **Trỏ tên miền vào thư mục `public`.** Đặt Document Root của tên miền (hoặc tên miền con) thành `/home/<user>/inanh/public`.
   - Nếu hosting không cho đổi Document Root: chép **nội dung** thư mục `public` vào `public_html`. Sau đó tạo file `public_html/app-path.php` với nội dung:
     ```php
     <?php return '/home/<user>/inanh';
     ```
4. **Tạo `config.php`**: sao chép `config.example.php` thành `config.php` rồi điền thông tin CSDL, `base_url`, `app_key`. Tạo `app_key` bằng lệnh `php -r "echo bin2hex(random_bytes(32));"` hoặc bất kỳ chuỗi ngẫu nhiên dài nào.
5. **Tạo bảng và tài khoản admin.** Lệnh này chạy toàn bộ các bước tạo CSDL (`database/migrations`), nạp giá mặc định và tạo tài khoản chủ tiệm. Chạy một lần, qua SSH/Terminal của cPanel:
   ```bash
   cd /home/<user>/inanh
   php cron/install.php admin            # hỏi mật khẩu (≥ 10 ký tự)
   ```
   Nếu hosting không có SSH, thêm một Cron Job chạy **một lần**, chạy xong thì xoá ngay:
   ```
   ADMIN_PASSWORD='mat-khau-cua-anh' /usr/local/bin/php /home/<user>/inanh/cron/install.php admin
   ```
6. **Đặt cron 5 phút/lần.** Cron này lo việc huỷ đơn quá hạn, xoá ảnh sau 7 ngày và sao lưu CSDL mỗi đêm:
   ```
   */5 * * * * /usr/local/bin/php /home/<user>/inanh/cron/cron.php >/dev/null 2>&1
   ```
7. **Đăng nhập `https://<tên-miền>/admin`** rồi điền:
   - **Tài khoản nhận tiền**: tên ngân hàng, mã BIN 6 số, số tài khoản, chủ tài khoản. Chưa điền phần này thì khách không đặt được đơn.
   - **Thông tin tiệm**: địa chỉ, số Zalo, link Google Maps.
   - **Sản phẩm & giá**: giá từng khổ, giá theo bậc, ép plastic, khổ mặc định.
   - **Cài đặt**: phí giao, giờ chốt đơn, công suất (tờ A4 mỗi ngày), ngày nghỉ.
   - **Khuyến mãi** (nếu cần): mã giảm giá.

> Thư mục `storage/` chứa ảnh khách, file in, nhật ký lỗi và bản sao lưu. Thư mục này đã có `.htaccess` chặn truy cập từ web. Nên để nó ngoài `public_html`.

## 2b. Cập nhật lên bản mới

1. Tải file zip bản mới, giải nén rồi tải lên **đè** lên thư mục code cũ. **Không** xoá `config.php` và thư mục `storage/` (chứa ảnh khách và bản sao lưu).
2. Đăng nhập `https://<tên-miền>/admin` bằng tài khoản **chủ tiệm**. Web tự đưa anh tới trang **Cập nhật CSDL**; bấm nút **Cập nhật CSDL**.
   - Có SSH thì chạy lệnh thay cho bước bấm nút: `php cron/migrate.php`.
   - Chạy lại nhiều lần không sao: bước nào đã chạy sẽ được bỏ qua.
3. Trong lúc chưa bấm nút, trang khách hiện **"Đang cập nhật hệ thống"**. Tin báo tiền về từ SePay vẫn được giữ lại và tự xử lý sau khi cập nhật xong.
4. Nếu cập nhật báo lỗi: web khách vẫn ở chế độ bảo trì, dữ liệu không mất. Chụp đoạn nhật ký trên trang và gửi người hỗ trợ.

## 3. Tự khớp tiền (webhook SePay)

1. Đăng ký SePay và liên kết tài khoản ngân hàng nhận tiền.
2. Trong admin, mục **Tài khoản nhận tiền**, tick **Tạo khoá ngẫu nhiên mới** rồi bấm Lưu. Chép lại khoá vừa tạo.
3. Trong SePay › Webhooks, thêm webhook mới:
   - URL: `https://<tên-miền>/api/webhook/sepay`. Trang admin có hiện sẵn URL này.
   - Kiểu chứng thực: **API Key**, dán khoá ở bước 2.
4. Chuyển thử một khoản nhỏ có nội dung là mã đơn (ví dụ `IA0001`). Đơn sẽ tự chuyển sang **Cần in**.

Web xử lý các trường hợp đặc biệt như sau:

| Trường hợp | Web xử lý |
| --- | --- |
| Chuyển thiếu hoặc thừa | Đơn chuyển sang **Cần kiểm**, anh nhận tin Telegram |
| Chuyển hai lần | Giữ nguyên trạng thái, ghi chú "nhận thêm" |
| Tiền về sau khi đơn đã hết hạn | Đơn tự mở lại, có ghi chú kiểm tra lại giờ hẹn |
| Webhook gửi trùng | Chỉ tính một lần |
| Không có webhook | Anh bấm **Đã nhận tiền** trong trang đơn |

## 4. Báo đơn mới qua Telegram

1. Nhắn `@BotFather`, gửi lệnh `/newbot`, rồi lấy **bot token**.
2. Nhắn một tin bất kỳ cho bot vừa tạo. Sau đó mở `https://api.telegram.org/bot<token>/getUpdates` và lấy số `chat.id`.
3. Điền token và chat ID vào admin › **Báo đơn mới qua Telegram**, rồi bấm **Gửi tin thử**.

## 5. Cloudflare (khuyên dùng)

- SSL/TLS: **Full (strict)**.
- Thêm Cache Rule **Bypass cache** cho các đường dẫn `/api/*`, `/admin*`, `/don/*`, `/dat-in`.
- Zero Trust › Access: bảo vệ đường dẫn `/admin*` bằng OTP email, giống cách anh đang làm ở web du lịch.
- Trong `config.php`, giữ `trust_cf_ip => true` để web đọc đúng IP khách khi chống spam.

## 6. Hằng ngày

1. Vào `/admin`. Đơn được xếp theo giờ khách nhận; đơn còn dưới 2 giờ có nhãn **GẤP**.
2. Mỗi đơn đi qua các bước bằng một nút: **Bắt đầu in → In xong → Đã đóng gói → Khách đã nhận** (đơn giao: **Bắt đầu giao → Đã giao xong**).
3. Có hai cách tải file in:
   - **Tải file in (đủ số tấm)**: mỗi tấm là một file. Anh mở thư mục, chọn hết rồi in, là đúng số lượng.
   - **Zip mỗi ảnh 1 tệp**: tên file ghi số lượng (`SL2`), anh tự đặt số bản khi in.
   - Cả hai đều có file `PHIEU-IN.txt` ghi từng khổ, số tấm, ép plastic, số tờ A4 dự kiến và ghi chú của khách. Một đơn có thể có nhiều khổ; tên mỗi file ghi rõ khổ.
4. File in được cắt đúng khung khách đã chọn, đúng số điểm ảnh ở 300 DPI. Ví dụ khổ 10×15 là 1772×1181 px. Khi in, đặt **không co giãn (100%)** và đúng khổ giấy.
5. Khi hết mực, hết giấy hoặc tiệm nghỉ, bấm **Tạm ngưng nhận đơn** ở đầu trang cài đặt.

## 7. Kiểm thử

```bash
# Dựng môi trường test trên Ubuntu (MariaDB, PHP, Playwright…), chạy lại không sao
bash scripts/cloud-setup.sh

# Test PHP: giá, khung giờ, VietQR, ảnh, đơn, thanh toán, bảo mật, sao lưu, cập nhật CSDL, HTTP
php tests/run.php
php scripts/check-i18n.php               # từ điển các ngôn ngữ đủ khoá như nhau

# Test trình duyệt thật (Chromium) ở 5 cỡ màn hình: 320, 375, 414, 768, 1366 px
npm install
npx playwright install chromium
npx playwright test
```

## 8. Cấu trúc thư mục

```
public/            gốc web: index.php, .htaccess, .user.ini, assets/ (css, js, thư viện QR và HEIC)
src/               mã PHP: Orders, Payments, Images, Schedule, Pricing, VietQR, Backup…
src/Controllers/   Site (trang khách), Api (JSON), Admin
src/lang/          vi.php, en.php
views/             giao diện khách + views/admin
database/          migrations/ (các bước tạo/cập nhật CSDL), seed.sql (giá mặc định)
cron/              install.php, cron.php, migrate.php
docs/              đặc tả, quyết định, đánh giá v1, tiến độ, bàn giao
storage/           ảnh, file in, log, sao lưu (không được truy cập từ web)
tests/, e2e/       test PHP và test trình duyệt
```

## 9. Khôi phục từ bản sao lưu

Bản sao lưu nằm trong `storage/backups/db-YYYYMMDD-HHMMSS.sql.gz`, giữ 14 bản gần nhất. Có hai cách khôi phục:

- Qua phpMyAdmin: giải nén file rồi Import.
- Qua SSH:
  ```bash
  php -r 'require "src/bootstrap.php"; App\Backup::restore("storage/backups/<file>.sql.gz");'
  ```
