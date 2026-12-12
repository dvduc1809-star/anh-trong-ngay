# Nhật ký quyết định

Mỗi mục ghi: ngày, vấn đề, lựa chọn, lý do, cách đổi lại. Quy tắc chọn khi SPEC không nói rõ: (1) an toàn hơn, (2) dễ bảo trì hơn với người đọc được PHP cơ bản, (3) dễ đổi lại sau.

---

## D-001 · 2026-12-11 · Cách làm migration

- **Vấn đề:** v1 tạo bảng bằng một file `schema.sql` (cài bằng `install.php`), không có cách nâng cấp CSDL mà vẫn giữ dữ liệu.
- **Lựa chọn:** file đánh số `database/migrations/NNNN_ten.sql` hoặc `NNNN_ten.php` (file `.php` trả về `function (PDO $pdo): void`). Lớp `App\Migrator` chạy các file chưa chạy theo thứ tự, ghi vào bảng `schema_migrations` (số, tên, mã băm SHA-256 của file, thời điểm, số mili-giây). Có khoá `GET_LOCK('inanh_migrate')` để cron, dòng lệnh và nút trong admin không chạy chồng. Gặp lỗi thì dừng ngay, không ghi nhận bước lỗi, không chạy bước sau.
  - `0001_baseline.sql` chính là `schema.sql` của v1 (mọi bảng đều `CREATE TABLE IF NOT EXISTS`), nên chạy trên CSDL v1 có sẵn thì không đổi gì. File `database/schema.sql` bị bỏ để chỉ còn **một nguồn** cấu trúc CSDL.
  - `0002_seed_defaults.php` nạp `database/seed.sql` chỉ khi bảng `sizes` còn trống.
  - `install.php` giờ chỉ chạy migrator rồi tạo tài khoản admin.
- **Lý do:** đơn giản, đọc được bằng PHP cơ bản, không cần thư viện ngoài; chạy được trên shared hosting không SSH (qua nút trong admin).
- **Cách đổi lại:** muốn dùng thư viện migration khác thì giữ bảng `schema_migrations` làm mốc, chuyển từng file sang định dạng mới.

## D-002 · 2026-12-11 · Mọi migration phải chạy lại được

- **Vấn đề:** MySQL/MariaDB tự commit sau mỗi câu `ALTER`/`CREATE`, nên migration lỗi giữa chừng có thể để lại một phần thay đổi. MySQL không có `ADD COLUMN IF NOT EXISTS` (chỉ MariaDB có), mà chưa chắc hosting AZDIGI dùng loại nào.
- **Lựa chọn:** file `.sql` chỉ được dùng câu lệnh chạy lại được: `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`, `DROP TABLE IF EXISTS`, `UPDATE`, `DELETE FROM`, `SET`, `CREATE OR REPLACE VIEW`. Thêm/xoá cột và index thì viết bằng `.php`, dùng `App\Schema::addColumnIfMissing / addIndexIfMissing / dropColumnIfExists` (kiểm qua `information_schema`, chạy được cả MySQL 5.7+ lẫn MariaDB 10.3+). Test `MigratorTest` bắt buộc quy ước này: chạy toàn bộ migration hai lần trên cùng CSDL và rà từng câu lệnh trong file `.sql`.
- **Lý do:** an toàn khi lỗi giữa chừng hoặc khi khôi phục bản sao lưu cũ (xem D-009); chạy được trên cả hai loại CSDL.
- **Cách đổi lại:** nếu chắc chắn hosting là MariaDB thì có thể nới quy ước, nhưng nên giữ để còn đổi hosting được.

## D-003 · 2026-12-11 · Khi code mới hơn CSDL (vừa tải bản mới lên)

- **Vấn đề:** cập nhật bằng cách tải zip mới lên rồi bấm nút. Trong khoảng giữa hai việc đó, code mới chạy trên CSDL cũ có thể gây lỗi 500 hoặc ghi sai dữ liệu.
- **Lựa chọn:**
  - Trang khách trả **503 "Đang cập nhật hệ thống"** (theo ngôn ngữ khách, có `Retry-After: 300`). API trả `{"error":"maintenance"}`.
  - Mọi trang `/admin` dẫn tới `/admin/cap-nhat-csdl`. Chỉ tài khoản **chủ tiệm** bấm được nút cập nhật; nhân viên chỉ thấy hướng dẫn.
  - **Webhook SePay vẫn được nhận:** kiểm đúng khoá rồi cất nội dung vào `storage/webhook-queue/`, trả 200. Cron xử lý hàng đợi này sau khi CSDL đã cập nhật (việc ghi nhận tiền vẫn chống trùng theo mã giao dịch). Nhờ vậy không mất tin báo tiền về trong lúc bảo trì.
  - Cron **không tự chạy migration**; khi CSDL đang chờ thì cron chỉ ghi "còn sống" rồi thoát.
- **Lý do:** an toàn hơn để chủ tiệm chủ động chọn lúc cập nhật (đọc được thông báo lỗi nếu có), không có lúc nào code mới chạy trên CSDL cũ.
- **Cách đổi lại:** muốn cron tự cập nhật thì gọi `App\Migrator::default()->run()` ở đầu `cron/cron.php`.

## D-004 · 2026-12-11 · Thêm vai trò tài khoản ngay từ giai đoạn 1

- **Vấn đề:** nút "Cập nhật CSDL" phải chỉ dành cho chủ tiệm, nhưng v1 chưa có vai trò. Phần quản lý nhân viên đầy đủ thuộc giai đoạn 10.
- **Lựa chọn:** migration `0003_admin_roles.php` thêm cột `admins.role` (`owner` | `staff`, mặc định `owner`): mọi tài khoản v1 là chủ tiệm. `Auth::role()` và `Auth::requireOwner()` (trả 403). Phiên đăng nhập từ trước khi có cột này thì đọc lại vai trò từ CSDL; nếu CSDL chưa có cột thì coi là chủ tiệm.
- **Lý do:** an toàn hơn (nhân viên không chạm được vào cấu trúc CSDL) và là nền cho giai đoạn 10.
- **Cách đổi lại:** giai đoạn 10 có thể chuyển vai trò sang bảng riêng; chỉ cần giữ hàm `Auth::role()`.

## D-005 · 2026-12-11 · PHPStan

- **Lựa chọn:** PHPStan 2.x **level 6**, `phpVersion: 80100` (bắt lỗi dùng cú pháp mới hơn PHP 8.1), phân tích `src`, `public/index.php`, `cron`, `database/migrations`, `scripts`. Bỏ qua đúng một loại lỗi: `missingType.iterableValue` (không bắt khai báo kiểu từng phần tử mảng), vì code trả về rất nhiều mảng dòng CSDL; khai báo hết sẽ làm code khó đọc mà ít lợi. Thư mục `views/` không phân tích (biến được truyền bằng `extract`).
- **Lý do:** đạt mức level 6 như chỉ dẫn mà vẫn giữ code dễ đọc.
- **Cách đổi lại:** xoá dòng `ignoreErrors` trong `phpstan.neon` rồi thêm `@param array<…>` cho các hàm báo lỗi.

## D-006 · 2026-12-11 · Phiên bản PHP và CSDL trong CI

- **Vấn đề:** chưa xác định được bản PHP mới nhất mà AZDIGI hỗ trợ (trang hướng dẫn của AZDIGI không ghi rõ). Cũng chưa rõ hosting dùng MariaDB hay MySQL.
- **Lựa chọn:** CI chạy toàn bộ test PHP trên: PHP 8.1 + MariaDB 10.11 **không Imagick**; PHP 8.4 + MariaDB 10.11 **có Imagick**; PHP 8.4 + MySQL 8.0. PHP 8.5 chạy thử, không chặn merge.
- **Lý do:** phủ được bản thấp nhất, bản mới phổ biến, cả hai loại CSDL, và cả hai trường hợp có/không Imagick.
- **Cách đổi lại:** khi biết chính xác hosting của anh, sửa `matrix` trong `.github/workflows/ci.yml` (vào cPanel › Select PHP Version để xem danh sách).

## D-007 · 2026-12-11 · Composer khi máy làm việc không tải được Packagist

- **Vấn đề:** sandbox của Claude không cài được gói Composer (bước xác thực với GitHub bị chặn), nên không chạy được PHPStan tại chỗ.
- **Lựa chọn:** web vẫn không cần Composer để chạy (giống v1). PHPStan và `composer audit` chạy trên GitHub Actions. Khi repo chưa có `composer.lock`, CI tự tạo và lưu thành artifact `composer-lock` để commit lại. `config.platform.php = 8.1.0` để bản khoá luôn hợp với PHP 8.1.
- **Cách đổi lại:** khi mạng cho phép, chạy `composer install` tại chỗ là xong.

## D-008 · 2026-12-11 · Giữ bộ chạy test của v1

- **Lựa chọn:** giữ `tests/run.php` (không chuyển sang PHPUnit). Thêm `ensure_schema()` (chạy migration trước khi test) và `tests/http_lib.php` (hàm dùng chung cho test HTTP, `admin_jar($user, $role)` đăng nhập theo vai trò). `fresh_db()` xoá dữ liệu **mọi bảng** (trừ `schema_migrations`) thay vì danh sách viết cứng. Test migration dùng một CSDL riêng tên `<CSDL test>_mig`, được tạo lại cho mỗi test (tài khoản test cần quyền CREATE/DROP database có tiền tố `inanh_test`).
- **Lý do:** bộ chạy v1 nhanh, không phụ thuộc gì, đủ dùng.

## D-009 · 2026-12-11 · Sao lưu tự lấy mọi bảng

- **Lựa chọn:** `Backup::tables()` lấy mọi bảng trong CSDL trừ `rate_limits`, **gồm cả `schema_migrations`**. Khôi phục một bản sao lưu cũ vào code mới sẽ đưa `schema_migrations` về trạng thái cũ; các bước cập nhật sau đó hiện là "đang chờ", và vì mọi migration chạy lại được (D-002) nên bấm "Cập nhật CSDL" là đồng bộ lại.
- **Lý do:** bảng mới do các giai đoạn sau thêm vào tự được sao lưu, không ai phải nhớ sửa danh sách.

## D-010 · 2026-12-11 · Bảng "sizes" của v1 trở thành bảng KHỔ (variant) của mọi loại sản phẩm

- **Vấn đề:** SPEC 1.2 cần bảng khổ có loại sản phẩm, tên 5 ngôn ngữ, chất liệu mặc định. Migration 0002 (đã merge, không được sửa) kiểm bảng `sizes` để biết CSDL còn trống.
- **Lựa chọn:** giữ tên bảng `sizes`, thêm cột `product_type`, `names` (JSON các ngôn ngữ khác; tiếng Việt ở `name`), `media_id` (0005). Bảng mới: `product_types`, `media`, `price_tiers`, `addons`, `coupons`, `coupon_uses`, `order_items`, `special_days`, `refunds` (0004). Đơn v1 được chuyển sang `order_items` (0006) rồi bỏ các cột cũ của `orders` (size_*, fit_mode, laminate, unit_price, laminate_price) và `order_photos` (qty, crop_*, landscape, low_res).
- **Lý do:** 0002 vẫn đúng mãi mãi; ít đổi tên nhất; khổ có id cố định nên đơn cũ trỏ đúng khổ.
- **Cách đổi lại:** đổi tên bảng bằng migration mới (`RENAME TABLE sizes TO variants`) và sửa `Catalog`.

## D-011 · 2026-12-11 · Dữ liệu mặc định mới nằm ở `App\Seed`, không ở `seed.sql`

- **Vấn đề:** 0002 nạp `database/seed.sql` ngay sau 0001, nên file này chỉ được dùng cột có từ v1.
- **Lựa chọn:** `seed.sql` chỉ còn khổ / khu vực / cài đặt kiểu v1. Danh mục mới (loại sản phẩm, chất liệu, ép plastic, giá bậc 10×15, cài đặt mới) ở `App\Seed::defaults()` — chỉ thêm thứ còn thiếu, không ghi đè. 0005 gọi hàm này; test (`fresh_db`) cũng gọi. Giai đoạn sau thêm dữ liệu mặc định thì thêm hàm mới vào `Seed` và gọi trong một migration mới.
- **Cách đổi lại:** chuyển dữ liệu mặc định thành file `.sql` riêng do một migration mới nạp.

## D-012 · 2026-12-11 · Quy tắc tính tiền chi tiết (SPEC 1.7)

- Đơn giá bậc theo **tổng số tấm cùng khổ trong cả đơn**; tuỳ chọn thêm cộng theo tấm.
- Mã %: `floor(giá trị dòng được áp dụng × % / 100)`, giới hạn bởi "giảm tối đa" (chỉ dùng cho kiểu %). Mã số tiền: không vượt giá trị các dòng được áp dụng. Mã giới hạn loại/khổ chỉ giảm trên các dòng đó. "Đơn tối thiểu" so với **tạm tính cả đơn**. Mã miễn phí giao chỉ nhận khi chọn giao tận nơi (báo `needs_ship`), không tốn lượt khi lấy tại tiệm.
- Ngưỡng miễn phí giao so với số tiền **sau** giảm giá (đúng SPEC).
- Hàm thuần `Pricing::quote` có bản JavaScript `pricing.js` (không gồm mã giảm giá — mã luôn do server tính); bộ ca mẫu chung `tests/fixtures/pricing.json`, sinh lại bằng `php scripts/gen-fixtures.php`.
- **Cách đổi lại:** sửa `Pricing::quote` + `pricing.js`, chạy lại `scripts/gen-fixtures.php`, test hai bên phải xanh.

## D-013 · 2026-12-11 · Lượt dùng mã giảm giá và chống dò mã

- Mỗi đơn có tối đa một dòng `coupon_uses`: `held` khi chốt đơn (tính là đã dùng), `used` khi trả tiền, `released` khi hết hạn / huỷ (trả lượt). Đơn hết hạn mà tiền về muộn thì thành `used` lại.
- Khi chốt đơn, dòng mã bị khoá `SELECT … FOR UPDATE` rồi kiểm lại, nên hai đơn cùng lúc không vượt tổng lượt.
- "Chỉ đơn đầu tiên": số điện thoại chưa có đơn nào đang chờ / đã trả / đã xong.
- Thử mã **không tồn tại** bị giới hạn 15 lần / 10 phút mỗi IP (cả ở báo giá lẫn chốt đơn); thử lại mã đúng không bị tính.
- **Cách đổi lại:** sửa số trong `Api::quote` / `Api::submit`.

## D-014 · 2026-12-11 · Ghép khổ (Imposition) làm ngay ở giai đoạn 2 để tính công suất theo tờ

- **Vấn đề:** SPEC 3.6 cần ước lượng số tờ A4 "bằng chính thuật toán ghép khổ" (SPEC 8), vốn thuộc giai đoạn 3.
- **Lựa chọn:** viết `App\Imposition` (hàm thuần) ngay: cộng khe cắt vào mỗi tấm để các tấm "chạm nhau"; ba ứng viên — (1) mỗi khổ dùng mẫu xếp tối ưu bằng quy hoạch động trên các vị trí cắt chuẩn (đạt bảng 8.3: 3×4 được 42, 4×6 được 19, 10×15 được 3…), phần lẻ của các khổ ghép chung bằng thuật toán vùng trống guillotine; (2) xếp lưới đơn giản (mốc so sánh); (3) vùng trống cho toàn bộ (đơn ≤ 400 tấm). Chọn ít tờ nhất rồi ít đường cắt nhất, nên không bao giờ tệ hơn lưới. Giai đoạn 3 dùng lại kết quả này để dựng PDF, vạch cắt, phần tràn.
- Công suất v1 `daily_cap` (tấm) đổi sang `daily_cap_sheets` = ⌈daily_cap / 3⌉ (≈ 3 tấm 10×15 mỗi tờ). Thời gian chuẩn bị = `lead_minutes` + `lead_per_sheet` × số tờ (mặc định 2 phút/tờ).
- **Cách đổi lại:** thông số ở trang Cài đặt (giờ & công suất) và `imp_*_mm` trong bảng settings.

## D-015 · 2026-12-11 · Dòng đơn lưu "ảnh chụp" khổ, giá, tuỳ chọn

- `order_items` lưu tên khổ, kích thước, chất liệu, đơn giá, giá tuỳ chọn, thành tiền tại lúc đặt; tuỳ chọn thêm lưu JSON `[{id, code, name, price}]` (kho vật tư ở giai đoạn 10 đọc `code`/`consumable`). Đổi bảng giá không làm sai đơn cũ.
- Một ảnh dùng được cho nhiều dòng; ảnh không còn dòng nào thì bị xoá khỏi đơn khi chốt (như v1 với ảnh 0 tấm).

## D-016 · 2026-12-11 · Sửa đơn, thu thêm, hoàn tiền

- Chỉ chủ tiệm, chỉ khi đơn ở `pending`, `pending_cash`, `review`, `paid` (trước khi in). Giá tính lại theo bảng giá hiện tại; mã giảm giá đã gắn được giữ (không kiểm lại hạn), chỉ tính lại số tiền giảm. Lịch sử ghi lý do, tóm tắt trước → sau và chênh lệch.
- "Khoản cần thu thêm" không cần bảng riêng: `còn thiếu = total − (paid_amount − refunded_amount)`. Trang theo dõi đơn hiện VietQR phần còn thiếu với **cùng nội dung mã đơn**; webhook khớp như thường (kết quả `topup`). Hoàn tiền ghi ở bảng `refunds` và cột `orders.refunded_amount`; không cho hoàn quá số đã nhận.
- **Cách đổi lại:** nếu cần nhiều khoản thu riêng, thêm bảng `order_charges` và mã nội dung riêng (vd `IA0001T1`).

## D-017 · 2026-12-11 · Trạng thái mới

- Thêm `printed` (`printing → printed → ready`), `shipping` (chỉ đơn giao: `ready → shipping → done`), `pending_cash` (chuyển được sang `paid` / `cancelled`; luồng đặt trả tiền mặt làm ở giai đoạn 5). Nút "việc tiếp theo" của admin tính theo `Orders::nextStatus()` (đơn giao đi qua "Đang giao").

## D-018 · 2026-12-11 · Áp dụng hàng loạt trên trang đặt in

- Khổ và số tấm ở thanh chọn khổ / thanh "Chọn nhiều" áp cho **dòng đầu** của mỗi ảnh được chọn (không chọn ảnh nào = mọi ảnh), giữ nguyên các dòng khổ thêm. Chế độ in (tràn / giữ trọn) và tuỳ chọn thêm áp cho **mọi dòng** của ảnh được chọn.
- Gợi ý bậc giá chỉ hiện khi đã gần bậc (thiếu ≤ 5 tấm hoặc ≤ 25% số tấm của bậc) để đơn nhỏ không bị làm phiền.
- Cảnh báo ảnh trùng: dHash 64 bit + tỉ lệ khung + màu trung bình (ảnh ít chi tiết có dHash gần giống nhau nên phải khớp cả ba). Chỉ so ảnh tải lên trong phiên này.

## D-019 · 2026-12-11 · JavaScript dạng ES module + import map

- Trang đặt in tách thành module (`order.js`, `geometry.js`, `pricing.js`, `exif.js`, `phash.js`). Tệp `.js` được lưu đệm 1 năm (`.htaccess`), nên trang in một import map gắn `?v=` theo thời gian sửa cho từng module (`import_map()` trong `helpers.php`). Giai đoạn 12 gộp/thu nhỏ bằng esbuild khi đóng gói.

## D-020 · 2026-12-11 · Chia sẻ ảnh (PWA) và "In lại đơn này"

- `POST /chia-se` (Web Share Target) không cần CSRF: chỉ tạo bản nháp mới, có giới hạn số lần theo IP. Ảnh HEIC chia sẻ vào bị bỏ qua (server không đọc được HEIC; Android hiếm khi chia sẻ HEIC). Bản nháp mở trang đặt in qua `#nhap=<track>.<khoá>` (phần sau `#` không gửi lên server, không lưu log).
- "In lại đơn này" chép tệp ảnh sang tên mới (hạn xoá độc lập) và chép các dòng còn khổ đang bật vào bản nháp; chỉ khi đơn đã trả tiền và ảnh còn lưu.
- Service worker tối giản, không lưu đệm trang (tránh lộ / hiện đơn cũ).

## D-021 · 2026-12-11 · Trang "Sản phẩm & giá", "Mã giảm giá" chỉ cho chủ tiệm ngay từ giai đoạn 2

- SPEC 13.1: nhân viên không vào được giá. Phân quyền chi tiết làm ở giai đoạn 10; tạm thời `Auth::requireOwner()` cho các trang này, sửa đơn và hoàn tiền. Loại sản phẩm chưa có luồng đặt (`Catalog::IMPLEMENTED`) không bật được.
- Giá bậc mặc định chỉ nạp cho 10×15 (đúng ví dụ SPEC 1.5); khổ khác chủ tiệm tự thêm.

## D-022 · 2026-12-11 · Thông số ghép khổ theo máy in (bảng `printers`)

- **Vấn đề:** SPEC 8.1 ghi "mỗi máy in một bộ" thông số; giai đoạn 2 để thông số trong cài đặt chung (`imp_*_mm`). Canh chỉnh (SPEC 8.4) cũng theo từng máy.
- **Lựa chọn:** bảng `printers` (lề, dải nhãn, khe cắt, phần tràn, in không lề, số đo + hệ số canh chỉnh). Ghép khổ luôn theo **máy mặc định**; thông số được chép vào từng tờ (`print_sheets.spec`) lúc ghép. Migration 0008 tạo máy "Epson L8050" từ `imp_*_mm` cũ; các cài đặt đó được giữ nhưng không còn dùng.
- **Lý do:** tờ đã ghép không đổi khi chủ tiệm sửa thông số (an toàn khi đang in dở); chuẩn bị cho agent gắn với một máy (giai đoạn 9).
- **Cách đổi lại:** muốn ghép theo máy khác cho từng đơn thì truyền thông số máy đó vào `PrintFiles::layoutFor()`.

## D-023 · 2026-12-11 · Bộ ghi PDF tự viết (`App\Pdf`)

- **Vấn đề:** SPEC 8.4 cho chọn FPDF (kèm vendor/) hoặc tự viết bộ ghi tối giản.
- **Lựa chọn:** tự viết (~250 dòng): trang kích thước bất kỳ, ảnh JPEG nhúng nguyên byte (DCTDecode, không giải mã/nén lại → nhanh, ít bộ nhớ, đúng chất lượng 95), ảnh xám nén zlib, nét vector, chữ Helvetica. Ghi thẳng ra file từng đối tượng; ảnh dùng nhiều lần chỉ nhúng một lần.
- **Lý do:** không thêm phụ thuộc Composer (hosting không cần vendor/ cho phần này), chỉ cần ext zlib có sẵn; đủ đơn giản để đọc hiểu; test bằng `qpdf --check`, `pdfinfo`, `pdftoppm` trong CI.
- **Cách đổi lại:** thay `App\Pdf` bằng lớp bọc FPDF có cùng các hàm `page/jpeg/line/text/close`.

## D-024 · 2026-12-11 · Chữ trong PDF: dải nhãn không dấu; hướng dẫn 5 ngôn ngữ là ảnh dựng sẵn

- **Vấn đề:** chữ có dấu tiếng Việt, chữ Trung/Hàn/Nga trong PDF cần nhúng phông (TrueType/CID, bảng ToUnicode) — phức tạp, nặng (phông CJK hàng chục MB), và GD trên hosting chưa chắc có FreeType.
- **Lựa chọn:** dải nhãn tờ in (chỉ chủ tiệm đọc) dùng Helvetica chuẩn, chữ **không dấu** (`IA-0012 | To 2/5 | Giay anh bong A4 | 10x15 x3`). Khối hướng dẫn 5 ngôn ngữ của trang canh chỉnh được **dựng sẵn thành ảnh xám** trên máy phát triển (`scripts/render-calibration-text.py`, phông DejaVu Sans + Noto Sans CJK), commit vào `resources/calibration/` và nhúng thẳng vào PDF.
- **Lý do:** an toàn (không phụ thuộc phông trên server), nhẹ (ảnh ~100 KB), chữ in ra rõ ở 200 DPI.
- **Cách đổi lại:** chú thích polaroid (giai đoạn 7) cần chữ khách nhập nên sẽ dựng chữ vào ảnh tấm (GD + phông tự host); khi đó có thể dùng cùng cách cho dải nhãn có dấu.

## D-025 · 2026-12-11 · Vạch cắt không bao giờ đè lên ảnh

- **Vấn đề:** vùng in có lề không in được 3 mm, tấm xếp sát mép vùng in (cần thế để đạt bảng 8.3), nên nhiều chỗ không còn trống để vẽ vạch cắt "ở mép vùng in".
- **Lựa chọn:** vạch chỉ vẽ ở chỗ trống, cách ảnh ≥ 0,5 mm, dài 1–4 mm. Đường cắt dọc luôn có vạch trong **làn vạch cắt** ở đầu dải nhãn (ảnh không lấn xuống dải nhãn). Đường cắt ngang có vạch ở mép trái/phải khi còn chỗ: phần thừa nhỏ thì dồn hết sang trái, và bỏ phần tràn cạnh ngoài nếu bỏ đi thì có chỗ vẽ vạch. Kết quả: mọi khổ trong bảng 8.3 đều đủ vạch; khổ trộn ngẫu nhiên ≥ 97 % đường cắt có vạch (test).
- **Lý do:** vạch đè lên ảnh sẽ để lại nét đen trên mép sản phẩm khi cắt lệch dao; giảm số tấm/tờ để có chỗ vẽ vạch thì tốn giấy.
- **Cách đổi lại:** hằng số `SheetLayout::MARK_*`, `LANE_*`, `MAX_SHIFT`.

## D-026 · 2026-12-11 · Ảnh từng tấm dựng sẵn đúng hướng ô, không xoay trong PDF

- **Lựa chọn:** `Images::renderPiece()` dựng ảnh mỗi tấm theo đúng hướng ô trên tờ (xoay điểm ảnh 90° theo chiều kim đồng hồ khi cần) và kèm phần tràn **theo từng cạnh**; PDF chỉ đặt ảnh, không dùng ma trận xoay. Khung cắt sát mép ảnh không đủ ảnh để lấy phần tràn thì phóng nhẹ quanh tâm khung (`Images::bleedSource`, ~1–2 %).
- **Lý do:** dễ kiểm (ảnh tấm xem được bằng mắt, test ảnh mẫu vàng), agent/trình xem PDF nào cũng hiển thị giống nhau, phần tràn từng cạnh khác nhau được.
- **Cách đổi lại:** đặt ảnh với ma trận xoay trong `Pdf::jpeg()` nếu cần tiết kiệm thời gian dựng.

## D-027 · 2026-12-11 · Hàng đợi việc nền chung (`jobs`)

- **Lựa chọn:** bảng `jobs` dùng chung cho mọi việc nền (giai đoạn 3: tạo file in; sau này: thông báo, ảnh xem trước…). Mỗi (loại, mã) chỉ một việc đang chờ (UNIQUE trên cột `open`). Cron chạy tối đa ~50 giây/lượt (cron 1 phút không chạy chồng; có `GET_LOCK` phòng khi chồng). Việc "thuê" 10 phút; tiến trình chết giữa chừng thì lượt sau làm lại. Lỗi: thử lại sau 1/5/15/60 phút, quá 5 lần thì dừng và báo ở đơn.
- **Lý do:** shared hosting không có tiến trình nền; việc nặng phải chia nhỏ để nằm trong `max_execution_time 300`.
- **Cách đổi lại:** đổi thời gian mỗi lượt bằng biến môi trường `INANH_JOB_SECONDS` trong lệnh cron.

## D-028 · 2026-12-11 · Tờ in: lưu bố cục, sửa đơn thì ghép lại, trạng thái tờ không tự đổi trạng thái đơn

- **Lựa chọn:** `print_sheets` lưu bố cục (toạ độ tuyệt đối từng tấm) và thông số. Sửa đơn (chỉ được trước khi in) → bỏ tờ và tệp cũ, tạo lại. "Ghép lại" theo thông số máy in hiện tại chỉ cho chủ tiệm và chỉ khi chưa có tờ nào đang/đã in. In lại (tờ hoặc một số tấm của một dòng) luôn tạo tờ mới có lý do. Đổi trạng thái tờ **không** tự chuyển trạng thái đơn ở giai đoạn này.
- **Lý do:** không bao giờ âm thầm in lại hay mất dấu tờ đã in (SPEC 12.3); việc tự chuyển đơn sang "đã in" khi agent báo đủ tờ sẽ quyết ở giai đoạn 9 cùng agent.
- **Cách đổi lại:** thêm vào `PrintFiles::setStatus()` lệnh `Orders::transition(..., 'printed')` khi mọi tờ gốc đã in.

## D-029 · 2026-12-11 · Quyền: tờ in cho mọi tài khoản, máy in/canh chỉnh chỉ chủ tiệm

- **Lựa chọn:** nhân viên xem/tải PDF, đổi trạng thái tờ, in lại có lý do (đúng việc "xử lý đơn, in" của SPEC 13.1). Trang Máy in (thông số, canh chỉnh) và "Ghép lại" chỉ chủ tiệm (là cài đặt).
- **Cách đổi lại:** giai đoạn 10 chuyển sang quyền bật/tắt theo vai trò.

## D-030 · 2026-12-11 · Màu trong PDF: DeviceRGB ở giai đoạn 3

- **Lựa chọn:** ảnh trong PDF khai báo DeviceRGB (ảnh đã là sRGB sau khi GD mã hoá lại). Gắn hồ sơ sRGB chuẩn (ICCBased) và chuyển màu P3 → sRGB là việc của giai đoạn 4 (SPEC 9).
- **Cách đổi lại:** `Pdf::jpeg()` đổi `/DeviceRGB` thành `[/ICCBased n 0 R]` với hồ sơ sRGB đi kèm repo.

## D-031 · 2026-12-11 · Quản lý màu: hồ sơ sRGB tự dựng, chuyển màu khi tải lên

- **Vấn đề:** SPEC 9 cần hồ sơ sRGB "license cho phép phân phối lại" và chuyển ảnh Display P3 / Adobe RGB sang sRGB.
- **Lựa chọn:** `resources/icc/sRGB.icc` do Little CMS dựng (Pillow `ImageCms.createProfile('sRGB')`, không có bản quyền bên thứ ba; tạo lại bằng `scripts/dev/make-color-fixtures.py`). Chuyển màu làm **một lần khi tải ảnh lên** (`Images::store` → `Color::toSrgb`, Imagick + Little CMS, ý định Perceptual), không làm lại lúc dựng file in. Không có Imagick: trình duyệt luôn mã hoá lại qua canvas mọi ảnh có hồ sơ khác sRGB (`icc.js`); ảnh vẫn tới server với hồ sơ lạ (khách dùng trình duyệt cũ) thì ghi `order_photos.color = 'unconverted'` và admin hiện cảnh báo. Mọi file in (tấm JPEG, file rời, ảnh xem trước) nhúng hồ sơ sRGB; PDF dùng `[/ICCBased …]` thay cho DeviceRGB (thay D-030).
- **Lý do:** đúng màu với chi phí thấp nhất trên shared hosting; ảnh đã lưu luôn là sRGB nên mọi bước sau không cần biết hồ sơ gốc.
- **Cách đổi lại:** muốn dùng hồ sơ sRGB2014 của ICC thì thay file `resources/icc/sRGB.icc` (giữ tên).

## D-032 · 2026-12-11 · Tham số chỉnh ảnh lưu trong order_items.params

- **Lựa chọn:** xoay (0/90/180/270, theo chiều kim đồng hồ), hướng giấy (`landscape`: null = theo chiều ảnh đã xoay), lọc (`none|bw|sepia`), viền trắng (0/3/5 mm), ghi ngày chụp — JSON trong cột `params` có sẵn từ 0004 (không thêm cột). Khung cắt tính theo % ảnh **đã xoay**. Nguồn chuẩn `Images::params / lineGeometry` ↔ `geometry.js lineGeometry`, có ca mẫu chung (`geometry.json` khoá `lines`). Viền trắng: tấm không có phần tràn (mép là màu trắng), khung cắt thu quanh tâm cho đúng tỉ lệ phần trong viền. Ghi ngày chỉ khi ảnh có ngày chụp; chữ `'YY M D` màu cam, phông DejaVu Sans Mono Bold rút gọn (`resources/fonts/date-stamp.ttf`, giấy phép kèm theo).
- **Cách đổi lại:** thêm tham số mới vào `Images::params()` (mặc định giữ nguyên đơn cũ) và `geometry.js`.

## D-033 · 2026-12-11 · Cắt thông minh: MediaPipe tự host, model tải lúc dựng gói

- **Vấn đề:** model BlazeFace chỉ phát hành ở storage.googleapis.com (sandbox bị chặn); model trong gói npm cũ `@mediapipe/face_detection` không có metadata nên Tasks API không nạp được (đã thử).
- **Lựa chọn:** `@mediapipe/tasks-vision` 1.3.0 (npm, Apache-2.0) + model `blaze_face_short_range` float16 v1 (URL có số phiên bản) được `scripts/vendor-mediapipe.sh` chép/tải vào `public/assets/vendor/mediapipe/` (không commit, ~15 MB). CI Playwright và gói phát hành chạy script này; gói phát hành **bắt buộc** có model (`REQUIRE_FACE_MODEL=1`). Thiếu model → web vẫn chạy, khung đặt giữa, Kiểm tra hệ thống báo. Trình duyệt phát hiện mặt trên ảnh nhỏ 640 px lúc chuẩn bị tải lên, gửi hộp mặt (tỉ lệ 0…1) cùng ảnh; server kiểm và lưu `order_photos.faces`; khung mặc định ở cả hai phía dùng cùng công thức `smartCrop` (giữ trọn các mặt kèm tóc, mặt hơi cao hơn giữa khung). Tắt trong admin › Cài đặt › Chất lượng ảnh.
- **Cách đổi lại:** đổi phiên bản trong `package.json` và URL model trong script; tắt hẳn bằng cài đặt `smart_crop = 0`.

## D-034 · 2026-12-11 · Làm nét, thu nhỏ nhiều bước, cạnh dài tối đa

- **Lựa chọn:** làm nét nhẹ (unsharp mask, sigma 0,5–1,5 theo cạnh ngắn giấy, lượng 0,6) ở bước dựng ảnh ≥ 200 DPI; Imagick nếu có, không thì tích chập GD 3×3 nhẹ; tắt được trong admin. Thu nhỏ: mỗi bước một nửa rồi mới về đúng cỡ (`Images::resample`). Cạnh dài khi lưu ảnh = điểm ảnh của khổ lớn nhất đang bật ở 300 DPI (+2 mm), trong khoảng 3600–4800 px (A4 = 3508 px nên giữ 3600 như v1 khi chỉ có A4).
- **Lý do:** đủ điểm ảnh cho A4, giữ trong `memory_limit` 384 MB (ảnh 4800×3600 ≈ 70 MB trên GD).

## D-035 · 2026-12-11 · Xem bản in

- **Lựa chọn:** `POST /api/drafts/{track}/preview` (khoá bản nháp, giới hạn 240 lần/giờ/IP) dựng một dòng ở 80 DPI bằng chính `Images::lineImage` của file in; cache `storage/preview/<ảnh>-<băm tham số>.jpg`, xoá cùng ảnh (`Images::delete`). Admin xem từng dòng qua `/admin/dong/{id}/xem-truoc` (cùng hàm).


## D-036 · 2026-12-11 · Ngôn ngữ: nhận biết, ghi nhớ, URL

- **Lựa chọn:** 5 ngôn ngữ vi (mặc định), en, zh (giản thể, `lang="zh-Hans"`), ru, ko. Thứ tự chọn: `?lang=` (ghi cookie `lang` 1 năm) → cookie → `Accept-Language` theo trọng số q (so phần đầu: `zh-TW` → zh) → vi. Có tiêu đề nhưng không ngôn ngữ nào hỗ trợ (vd tiếng Đức) → **en** (khách nước ngoài đọc tiếng Anh dễ hơn tiếng Việt). Mỗi ngôn ngữ là cùng đường dẫn + `?lang=` (không tách thư mục `/en/`), trang gửi `Vary: Accept-Language, Cookie`. Nút đổi ngôn ngữ là `<details>` (chạy không cần JavaScript, dùng được bằng bàn phím). Admin giữ tiếng Việt (SPEC 13.9).
- **Lý do:** không phải đổi router và link cũ; hreflang vẫn trỏ đúng từng bản; ít mã nhất.
- **Cách đổi lại:** thêm ngôn ngữ: thêm mã vào `I18n::LANGS` (+ `NAMES`, `SHORT`, `HTML_LANG`, `LOCALE`), tạo `src/lang/<mã>.php`, chạy `php scripts/check-i18n.php`.

## D-037 · 2026-12-11 · Định dạng tiền và ngày giờ không cần intl

- **Lựa chọn:** tiền mọi ngôn ngữ là `1.500.000 ₫` (dấu chấm hàng nghìn, khoảng trắng không ngắt dòng, ký hiệu ₫) — `I18n::vnd` ↔ `order.js vnd` (thay `5.000đ` / `5,000₫` của v1, kể cả trong admin và ghi chú lịch sử đơn). Ngày theo **mẫu trong từ điển** (`js.fmt_wd`, `js.fmt_mon`, `js.fmt_daymonth`, `js.fmt_date`), dùng chung cho PHP (`I18n::date`) và JavaScript (`fmtDate`). Giờ luôn là giờ Việt Nam (Asia/Ho_Chi_Minh), khách không dùng tiếng Việt thấy kèm "(Vietnam time / 越南时间 …)".
- **Lý do:** không phụ thuộc phần mở rộng `intl` (hosting có thể không bật), PHP và trình duyệt cho cùng một chuỗi.

## D-038 · 2026-12-11 · Phông chữ

- **Lựa chọn:** trình duyệt dùng woff2 tự host (Fontsource 5.3.1, SIL OFL) trong `public/assets/fonts/` + `public/assets/css/fonts.css`, chia theo bảng chữ bằng `unicode-range`: Be Vietnam Pro / Space Grotesk / JetBrains Mono (latin, latin-ext, vietnamese), **Noto Sans Cyrillic gắn vào họ "Be Vietnam Pro" và "Space Grotesk"** (chỉ tải khi trang có chữ Nga), JetBrains Mono có sẵn Cyrillic. Trung/Hàn: phông hệ thống (PingFang, Microsoft YaHei, Apple SD Gothic Neo, Malgun Gothic…), không tải phông CJK. Bỏ hẳn Google Fonts ở trang khách và admin; CSP `font-src 'self'`.
  Máy chủ (vẽ chữ vào biên nhận PDF, sau này polaroid): `resources/fonts/text-sans*.ttf` (Noto Sans cắt gọn Latin + Việt + Cyrillic) và `text-cjk.otf` (Noto Sans CJK SC cắt gọn: 6.763 chữ Hán GB2312, đủ 11.172 âm tiết Hangul, kana; ~4 MB). Dựng lại bằng `scripts/dev/build-fonts.py`.
- **Giới hạn:** chữ Hán phồn thể / hiếm ngoài GB2312 hiện ô trống trên biên nhận PDF (trang HTML vẫn đúng vì dùng phông máy khách). Muốn đủ: bỏ bước cắt CJK trong script (phông ~16 MB).

## D-039 · 2026-12-11 · Trả tiền mặt khi nhận tại tiệm

- **Lựa chọn:** cài đặt `cash_enabled` (mặc định 0), `cash_max_total` (200.000), `cash_print_policy` (`print_now` | `print_before_slot`), `cash_print_before_min` (60), `cash_noshow_hours` (2) — chỉ chủ tiệm sửa. Đơn tiền mặt: `orders.pay_method = 'cash'`, trạng thái `pending_cash` (không hết hạn giữ chỗ, vẫn tính công suất), `orders.print_after` = giờ bắt đầu in; cron `Cash::releaseDue()` xếp việc tạo file in khi tới giờ (đơn `pending_cash` được dựng file in: `PrintFiles::BUILDABLE`). Admin: **"Đã nhận … ₫ tiền mặt & giao ảnh"** (`pending_cash → done`, ghi `paid_amount`, `paid_at`; nhân viên làm được vì đứng quầy), **"In ngay"**, **"Không tới nhận"** (chỉ hiện sau giờ hẹn + N giờ → huỷ đơn, ghi `cash_blocks`; số đó không chọn tiền mặt được nữa, chủ tiệm bỏ chặn trong Cài đặt). Vẫn bấm được "Khách đã trả tiền mặt" (`pending_cash → paid`) nếu khách trả trước. Không cần tài khoản ngân hàng để nhận đơn tiền mặt.
- **Lý do:** in sẵn nhưng chưa thu tiền là rủi ro của tiệm, nên có giới hạn tổng tiền, chính sách in trước giờ hẹn và chặn số đã bỏ đơn.
- **Cách đổi lại:** tắt hẳn bằng `cash_enabled = 0` (lựa chọn biến mất hoàn toàn ở trang khách).

## D-040 · 2026-12-11 · Biên nhận: HTML in được + PDF vẽ bằng GD

- **Lựa chọn:** `/don/{track}/bien-nhan` (trang in được, khổ A5 khi in) và `/bien-nhan.pdf`, chỉ khi đơn đã nhận tiền (`paid_amount > 0`), theo ngôn ngữ của đơn (đổi bằng `?lang=`). Ghi rõ "Biên nhận, không phải hoá đơn GTGT" bằng ngôn ngữ của khách **kèm câu tiếng Việt**. Số điện thoại bị che. PDF: A5, chữ vẽ bằng `TextRender` (GD + FreeType, phông tự host, đoạn CJK tự đổi phông) thành ảnh xám 200 dpi, nhúng nén Flate (không mất nét); dòng cùng khổ/tuỳ chọn/đơn giá được gộp; nhiều dòng thì sang trang.
- **Lý do:** bộ ghi PDF tự viết chỉ có Helvetica (ASCII); nhúng phông TrueType/CID cho Việt/Nga/Trung/Hàn phức tạp hơn nhiều. Biên nhận không cần chọn được chữ.
- **Cách đổi lại:** thay phần `Receipt::pdf` bằng thư viện PDF có nhúng phông (vd TCPDF/mPDF qua Composer) nếu cần chữ chọn được.

## D-041 · 2026-12-11 · Liên hệ khách và kênh thông báo

- **Lựa chọn:** đơn có `email` (không bắt buộc, gợi ý cho khách nước ngoài), `contact_app` (zalo, whatsapp, wechat, kakao, telegram, line, viber) + `contact_id` (bỏ trống = số điện thoại của đơn). Admin bấm mở chat bằng link chuẩn: `zalo.me/<số>`, `wa.me/<số quốc tế>`, `viber://chat?number=`, `t.me/<tên>` hoặc `t.me/+<số>`, `line.me/R/ti/p/~<id>`; WeChat và KakaoTalk không có link công khai mở chat theo ID nên admin thấy ID để tìm trong ứng dụng. Danh sách ứng dụng trên trang đặt xếp theo ngôn ngữ (zh: WeChat đầu, ko: KakaoTalk đầu…). Ô **chọn kênh nhận thông báo** (Web Push / ZNS / SMS / email) làm ở giai đoạn 8 cùng các driver: khi chưa có kênh nào bật thì không hiện ô chọn (SPEC 3.7: "chỉ hiện kênh đang bật").

## D-042 · 2026-12-11 · SEO và trang quyền riêng tư

- **Lựa chọn:** mọi trang công khai có `canonical` (kèm `?lang=`), `hreflang` 5 ngôn ngữ + `x-default`, Open Graph theo ngôn ngữ (`og:locale` + `alternate`); trang chủ có JSON-LD `LocalBusiness` lấy từ Cài đặt (tên, địa chỉ, điện thoại, giờ mở cửa, link bản đồ, link đánh giá). `/sitemap.xml` và `/robots.txt` sinh động theo `base_url` (chặn `/admin`, `/api/`, `/don/`). Trang theo dõi đơn, biên nhận, lỗi: `noindex`. Trang `/chinh-sach-rieng-tu` 5 ngôn ngữ (bản nháp, số ngày giữ ảnh lấy từ code dọn ảnh) — **chủ tiệm cần người có chuyên môn rà soát** trước khi chạy thật.

## D-043 · 2026-12-11 · Mẫu ảnh thẻ là một "khổ" (bảng sizes), giá tính theo bộ

- **Vấn đề:** SPEC 4 cần mẫu ảnh thẻ (tên 5 ngôn ngữ, kích thước, tỉ lệ đầu, khoảng đỉnh đầu, màu nền, số tấm mỗi bộ, giá mỗi bộ, lưu ý) và phải đi qua cùng giỏ, mã giảm giá, tuỳ chọn thêm (ép plastic), ghép khổ như ảnh thường.
- **Lựa chọn:** mỗi mẫu là một dòng `sizes` với `product_type = 'id_photo'`; `price` = giá **mỗi bộ**; thông số riêng nằm trong cột mới `sizes.spec` (JSON: `head` [min, max] tỉ lệ, `top` [min, max] mm, `bgs` màu nền, `per_set`, `notes` 5 ngôn ngữ, `checked`). Dòng đơn ảnh thẻ: `qty` = số bộ, cột mới `order_items.pieces` = số tấm mỗi bộ (ảnh thường = 1); ghép khổ / in lại / zip dùng `Orders::pieceCount()` = bộ × tấm. `orders.qty_total` từ nay là **tổng số tấm in** (ảnh thẻ tính theo tấm) cho đúng nghĩa "N tấm" ở admin, Telegram, phiếu in. Admin có mục riêng "Mẫu ảnh thẻ" (bảng "Khổ & giá" chỉ còn khổ thường). 9 mẫu mặc định (`Seed::ID_PRESETS`) gắn `checked: false` → admin hiện "CẦN CHỦ TIỆM KIỂM TRA THÔNG SỐ".
- **Lý do:** dùng lại toàn bộ Pricing / Coupons / Imposition / PrintFiles không phải viết nhánh riêng; giá bậc, mã giảm giá giới hạn theo loại "id_photo" chạy luôn.
- **Cách đổi lại:** muốn bảng riêng thì tạo `id_presets` và giữ `size_id` của dòng đơn trỏ sang (đơn cũ giữ ảnh chụp tên/giá ở `order_items`).

## D-044 · 2026-12-11 · Ảnh thẻ: trình duyệt dựng ảnh đã xử lý, server mã hoá lại và kiểm

- **Vấn đề:** tách nền và tìm điểm mốc khuôn mặt chỉ làm được trong trình duyệt (MediaPipe, không có Python/Node trên hosting); nhưng quy ước là "server luôn tính lại".
- **Lựa chọn:** khách gửi **ảnh gốc** (đã mã hoá lại trong trình duyệt, như ảnh thường) + **ảnh đã xử lý** đúng điểm ảnh 300 DPI của mẫu + tham số (`POST /api/drafts/{t}/id-photos`). Server: mã hoá lại cả hai (`Images::store`), từ chối ảnh ra sai kích thước quá ±2 px, chuẩn hoá tham số (`IdPhoto::sanitizeMeta`: phép đặt trong giới hạn, màu nền phải thuộc mẫu, chỉ nhận các cảnh báo "cần nhìn ảnh" từ khách) và **tự tính lại** cảnh báo hình học (thiếu độ phân giải, cỡ đầu, vị trí đỉnh đầu) bằng `App\IdPhoto` (nguồn chuẩn, khớp `idgeo.js` qua `geometry.json` khoá `id_photo`). Lưu hai dòng `order_photos`: `kind = 'id_src'` và `kind = 'id_out'` (`src_id` trỏ ảnh gốc, `meta` = tham số). Dòng giỏ trỏ ảnh đã xử lý và phải đúng mẫu đã dùng để xử lý (đổi mẫu = làm lại ảnh). Xoá một trong hai thì xoá cả cặp. Ảnh gốc luôn được giữ khi chốt đơn để chủ tiệm đối chiếu / chỉnh lại.
- **Lý do:** SPEC 4 bước 5 ghi rõ tải lên cả hai; server không cần thư viện AI; ảnh khách gửi vẫn không bao giờ được lưu nguyên.
- **Cách đổi lại:** nếu sau này server dựng được (gửi thêm mặt nạ tách nền), thêm bước dựng lại từ ảnh gốc + `meta` + mặt nạ và bỏ ảnh do trình duyệt dựng.

## D-045 · 2026-12-11 · Hình học đặt đầu và ước lượng đỉnh đầu

- **Lựa chọn:** phép đặt `{cx, cy, s, a}` tính theo **tỉ lệ** ảnh gốc (không phụ thuộc ảnh đã thu nhỏ bao nhiêu): tâm khung, chiều cao khung / chiều cao ảnh, góc nghiêng khung = góc đường nối hai mắt (để mắt nằm ngang). Tự căn (`autoLayout`): chiều cao đầu (đỉnh đầu → cằm) = **giữa** khoảng tỉ lệ cho phép, đỉnh đầu cách mép trên = **giữa** khoảng cho phép, trục giữa qua điểm giữa hai mắt. Điểm mốc: mắt = trung bình góc mắt (33/133, 362/263), cằm = 152, trán = 10 của Face Landmarker. Đỉnh đầu (gồm tóc): đi từ trán theo hướng cằm → trán trên **mặt nạ tách nền** tới khi ra khỏi vùng người; không có mặt nạ thì lấy 0,28 × (cằm → trán) phía trên trán. Phần ước lượng này chỉ ở JavaScript (cần ảnh); hàm thuần dùng chung chỉ nhận các điểm đã có.
- Kiểm tra tự động (chỉ cảnh báo): `no_face`, `multi_face`, `tilted` (nghiêng > 12° hoặc mũi lệch > 18 % khoảng hai mắt), `dark` (độ sáng trung bình vùng mặt < 75/255), `low_res` (< 150 DPI tính theo ảnh gốc), `head_size` (lệch khoảng > 1 điểm %), `head_position` (lệch > 0,5 mm), `no_bg` (không tách được nền).
- **Cách đổi lại:** sửa `App\IdPhoto` + `idgeo.js`, chạy `php scripts/gen-fixtures.php`; ngưỡng cảnh báo trình duyệt ở đầu `idphoto.js`.

## D-046 · 2026-12-11 · In tấm ảnh thẻ: đặt khít, không phóng; phần tràn kéo dài mép

- **Vấn đề:** cách in tràn của ảnh thường phóng nhẹ ảnh (~1–5 %) để lấy phần tràn → làm sai tỉ lệ đầu của ảnh thẻ.
- **Lựa chọn:** `Images::idImage()`: ảnh đã xử lý đặt đúng ô (pw × ph mm ở 300 DPI), phần tràn mỗi cạnh lấy bằng cách kéo dài hàng / cột điểm ảnh ở mép (mép ảnh thẻ là màu nền) → cắt lệch dao vẫn ra màu nền, kích thước đầu giữ đúng.

## D-047 · 2026-12-11 · Model ảnh thẻ tự host, thiếu model thì chỉnh tay

- **Lựa chọn:** `face_landmarker.task` (float16 v1) và `selfie_segmenter.tflite` (float16 v1) do `scripts/vendor-mediapipe.sh` tải vào `public/assets/vendor/mediapipe/` (không commit, Apache-2.0). Chỉ tải khi khách mở công cụ ảnh thẻ, có thanh tiến trình (% byte model). CI Playwright (`REQUIRE_ID_MODELS=1`) và gói phát hành (`REQUIRE_FACE_MODEL=1`) bắt buộc có model. Thiếu model / máy không chạy được / quá 90 giây → chế độ **chỉnh tay**: khung đặt giữa, vạch hướng dẫn, kéo / phóng / xoay, giữ nền gốc (cảnh báo `no_bg`). Kiểm tra hệ thống báo thiếu model.
- **Cách đổi lại:** đổi phiên bản model trong `scripts/vendor-mediapipe.sh` (URL có số phiên bản).

## D-048 · 2026-12-11 · Xoá ảnh thẻ sớm

- **Lựa chọn:** cài đặt `id_keep_days` (mặc định 3, 0–7, Cài đặt › Chất lượng ảnh). Cron xoá ảnh gốc + ảnh đã xử lý của đơn **xong** hoặc **huỷ** sau số ngày đó, tính từ lúc đơn chuyển sang trạng thái hiện tại (`order_events`); xoá luôn thư mục file in của đơn (tờ in chứa ảnh thẻ). Ảnh thường cùng đơn vẫn theo hạn 7 ngày. Đơn chưa xong theo hạn 7 ngày chung. Trang chính sách quyền riêng tư ghi số ngày này (đọc từ cài đặt, 5 ngôn ngữ).

## D-049 · 2026-12-11 · Admin chỉnh lại ảnh thẻ trước khi in

- **Lựa chọn:** `/admin/dong/{id}/anh-the`: ảnh gốc và ảnh đã xử lý cạnh nhau, chế độ (tự căn / chỉnh tay), DPI, cảnh báo; mở lại **cùng** `idphoto.js` (gắn trong trang, không có nút "Đổi ảnh") với ảnh gốc + tham số đã lưu. Chủ tiệm và nhân viên đều làm được (việc xử lý đơn, như in lại — D-029). Chỉ khi đơn còn trước khi in (`pending`, `pending_cash`, `expired`, `review`, `paid`) và chưa có tờ nào đang / đã in. Lưu: thay ảnh đã xử lý, ghi lịch sử (người sửa, nền, cảnh báo), bỏ tờ in cũ, xếp tạo lại file in nếu đơn đã trả tiền. Lỗi trả JSON để công cụ báo đúng lý do. "Sửa đơn" không cho đổi mẫu của dòng ảnh thẻ (chỉ số bộ, tuỳ chọn).

## D-050 · 2026-12-11 · Bật loại "Ảnh thẻ" mặc định; giá mẫu là giá tạm

- **Lựa chọn:** migration 0011 bật loại "Ảnh thẻ" **một lần** (cài đặt `id_type_enabled_once`), chủ tiệm tắt lại được. Giá mỗi bộ mặc định (30.000–60.000 ₫) và thông số mẫu chỉ là giá trị khởi đầu — HANDOFF "Anh cần điền". Khách luôn thấy câu lưu ý 5 ngôn ngữ: tiệm làm đúng thông số mẫu, cơ quan nhận hay không do cơ quan quyết định.
- **Lý do:** web chưa chạy thật; bật sẵn để thử và QA được toàn bộ luồng; trước khi mở bán chủ tiệm kiểm thông số theo HANDOFF.

## D-051 · 2026-12-11 · Chụp ảnh bằng ô chọn tệp `capture="user"`

- **Lựa chọn:** nút "Chụp ảnh" là `<input type="file" accept="image/*" capture="user">` (mở ứng dụng máy ảnh của điện thoại), không dùng `getUserMedia`. Giữ nguyên `Permissions-Policy: camera=()`; ảnh chụp đi qua cùng bước đọc ảnh (HEIC, hồ sơ màu) như ảnh thường.

## D-052 · 2026-12-12 · Polaroid / collage / sticker do SERVER dựng từ tham số

- **Vấn đề:** ảnh thẻ do trình duyệt dựng (D-044) vì cần AI tách nền. Ba sản phẩm giai đoạn 7 chỉ cần cắt ảnh, ghép ô, vẽ chữ, che hình — SPEC 5–6 yêu cầu server vẽ chữ và dựng collage từ tham số từng ô.
- **Lựa chọn:** khách gửi ảnh gốc (mã hoá lại như ảnh thường) + khung cắt (% ảnh, như dòng in thường) + tham số. Server (`App\Design::line`) kiểm và dựng lại mọi thứ (khung cắt đúng tỉ lệ khung, khung sai → khung mặc định / cắt thông minh theo khuôn mặt; giới hạn khoảng cách, bo góc, màu nền, độ dài chú thích, ký tự phông có), rồi `App\DesignRender` dựng tấm in / ảnh xem trước bằng GD qua cùng đường `Images::lineImage` (tờ ghép, file rời, "Xem bản in"). Khung chỉnh trên trình duyệt (`designdraw.js`) chỉ là xem trước gần đúng; "Xem bản in" là ảnh server dựng.
- **Lý do:** an toàn (không tin ảnh client dựng), một nguồn chuẩn cho bản in, sửa thông số in không cần khách làm lại.
- **Cách đổi lại:** muốn trình duyệt dựng sẵn thì làm như ảnh thẻ (cặp ảnh gốc / ảnh đã dựng) — không khuyến khích.

## D-053 · 2026-12-12 · Lưu sản phẩm thiết kế trong bảng có sẵn

- **Lựa chọn:**
  - **Kiểu polaroid** = dòng `sizes` `product_type = 'polaroid'` + `sizes.spec` (JSON: viền 4 cạnh, màu viền, màu chữ, phông mặc định / cho chọn, cỡ chữ mm, số ký tự) — như mẫu ảnh thẻ. **Khổ collage** (`collage`) và **cỡ sticker** (`sticker`, chất liệu Decal A4) là dòng `sizes` thường, sửa ở bảng "Khổ & giá". **Bố cục collage**: bảng mới `layouts` (ô theo % khổ, JSON).
  - Ảnh của các sản phẩm này: `order_photos.kind = 'part'` (không hiện ở lưới ảnh in thường; vẫn xoá sau 7 ngày như ảnh thường).
  - Dòng đơn: `order_items.photo_id` = ảnh chính (collage: ảnh ô đầu), `crop_*` = khung cắt ảnh chính, `params` = JSON riêng của loại: polaroid `{caption, font, card}`, sticker `{shape, land}`, collage `{layout, land, gap, radius, bg, caption, font, cells: [{p, c, r}]}`. `card` (thông số thẻ) và `r` (ô bố cục) được **chụp lại lúc đặt** để chủ tiệm sửa kiểu / bố cục sau này không làm đổi đơn đã đặt.
  - Mọi ảnh một dòng dùng: `Design::photoIds()` (giữ ảnh khi chốt đơn, kiểm ảnh trước khi dựng, "In lại đơn này" nối lại ô collage với bản sao ảnh).
- **Lý do:** không thêm bảng dòng–ảnh nhiều-nhiều chỉ vì collage; mọi đường in (ghép tờ, PDF, zip, in lại) dùng được ngay.
- **Cách đổi lại:** nếu sau này cần truy vấn ảnh theo ô, thêm bảng `order_item_photos` và chuyển `params.cells[].p` sang bảng đó bằng một migration.

## D-054 · 2026-12-12 · Phông chú thích và kiểm ký tự trước khi đặt

- **Lựa chọn:** 3 kiểu chữ tự host (OFL): **Viết tay** = Pangolin, **Đơn giản** = Noto Sans, **Cổ điển** = Noto Serif — cả ba phủ Latin, tiếng Việt, tiếng Nga. Chữ Trung / Hàn luôn vẽ bằng Noto Sans CJK SC (GB2312 + Hangul) như biên nhận (D-038); không thêm phông CJK serif / viết tay vì mỗi phông CJK nặng vài MB. Bản máy chủ `resources/fonts/caption-*.ttf`, bản trình duyệt `public/assets/fonts/caption-*.woff2` dựng từ chính bản máy chủ (`scripts/dev/build-fonts.py`), chỉ tải khi mở công cụ.
  - Ký tự phông không vẽ được (emoji, Hán phồn thể hiếm…): `App\FontCmap` đọc bảng `cmap` của phông (PHP thuần), `TextRender::missing()` báo theo đúng cách TextRender chia đoạn phông. Trình duyệt hỏi `POST /api/drafts/{t}/caption-check` khi khách gõ → báo ngay, không cho thêm vào đơn; báo giá / đặt đơn cũng từ chối (`errors.design = caption_glyphs`).
  - Polaroid: chú thích canh giữa ở viền dưới, tối đa 2 dòng; dài quá thì chữ tự nhỏ dần tới 55 % rồi mới cắt "…". "Ghi ngày chụp" = điền ngày chụp (EXIF) vào ô chú thích. Collage: chú thích 1 dòng ở dải dưới (cao 8 % cạnh ngắn, tối thiểu 7 mm), chữ sáng trên nền tối.
  - Tiếng Hàn ngắt dòng ở khoảng trắng (trước đây ngắt giữa hai âm tiết) — áp dụng cả biên nhận.
- **Cách đổi lại:** đổi phông trong `build-fonts.py` + `TextRender::font()`; thêm kiểu chữ: thêm vào `TextRender::FACES`, `designdraw.js FONT_FAMILY` và khoá `js.d_font_*`.

## D-055 · 2026-12-12 · Hình học collage và sticker

- **Lựa chọn:**
  - Collage: ô theo % khổ; khoảng cách `gap` (0–5 mm, bước 0,5) **bằng nhau giữa hai ô và tới mép** (cạnh ngoài thụt `gap`, cạnh giáp ô khác thụt `gap/2`) — `Design::cellRects` ↔ `designgeo.js` (ca mẫu chung khoá `design`). Bo góc 0–3 mm (khử răng cưa). Màu nền chọn trong 6 màu cố định (`Design::COLLAGE_BGS`). Khách chọn dọc / ngang; bố cục % áp vào khổ theo hướng đã chọn. Mọi ô phải có ảnh mới thêm vào đơn được. Phần tràn khi ghép tờ là màu nền.
  - Sticker: hình dạng **vuông góc** (gọi "Vuông" với cỡ vuông, "Chữ nhật" với cỡ chữ nhật), **bo góc** (bán kính 12 % cạnh ngắn), **tròn** (bầu dục với cỡ chữ nhật) — chủ tiệm bật / tắt từng hình (cài đặt `sticker_shapes`); cỡ chữ nhật cho chọn ngang. Ảnh tràn qua đường cắt 1 mm (phần tràn của tờ ghép), ngoài nữa để trắng (decal không in); **đường cắt xám nhạt** (#b0b0b0, 0,2 mm) vẽ vào ảnh tấm theo đúng mép hình (cả hình vuông góc). Vạch cắt guillotine ở mép tờ vẫn có.
  - Polaroid: luôn in dọc như kiểu đã định; phần tràn là màu viền thẻ.
- **Lý do:** đơn giản, cắt tay dễ; đường cắt vẽ trong ảnh tấm (không phải vector trong PDF) để dùng chung đường dựng ảnh tấm; 0,2 mm ở 300 DPI đủ nét.
- **Cách đổi lại:** bán kính bo góc `Design::ROUND_K`; màu / độ dày đường cắt `Design::CUT_COLOR`, `CUT_MM`.

## D-056 · 2026-12-12 · Giá mặc định và bật sẵn ba loại

- **Lựa chọn:** migration 0012 tạo dữ liệu mặc định một lần (`design_seeded`) và **bật ba loại một lần** (`design_types_enabled_once`), như ảnh thẻ (D-050). Giá tạm: polaroid vuông 15.000, mini 10.000; collage 10×15 15.000, 13×18 25.000, 15×21 30.000, A4 50.000; sticker 3×3 4.000, 4×4 5.000, 5×5 6.000, 5×7 8.000 ₫ — HANDOFF "Anh cần điền". Ép plastic mặc định chỉ áp dụng ảnh in và ảnh thẻ (chủ tiệm thêm loại khác ở "Tuỳ chọn thêm").
- **Sửa đơn:** dòng polaroid / collage / sticker chỉ đổi được số lượng và tuỳ chọn thêm (giữ kiểu, ảnh, khung cắt, chú thích) — như ảnh thẻ.

---

# Giai đoạn 8 · Thông báo (SPEC 10)

## D-057 · 2026-12-12 · Hàng đợi thông báo ("outbox") trong CSDL, xếp trong cùng giao dịch đổi trạng thái

- **Vấn đề:** gửi tin ngay lúc đổi trạng thái làm chậm webhook / trang admin (mỗi kênh vài giây), mất tin khi nhà cung cấp lỗi, và có thể gửi tin cho trạng thái bị huỷ (rollback).
- **Lựa chọn:** bảng `notifications` vừa là hàng đợi vừa là nhật ký. `Orders::transition()` gọi `Notify::onStatus()` **trong cùng giao dịch**; cron gửi (`Notify::run`, tối đa ~10 giây mỗi lượt). Mỗi dòng có khoá `dedupe` UNIQUE = sha1(đơn | sự kiện | kênh | người nhận | khoá phụ) → `INSERT IGNORE`, không gửi trùng dù bấm hai lần / webhook gửi lại. Lỗi tạm thời (mạng, 429, 5xx) thử lại sau 1, 5, 15, 60 phút, quá 5 lần thì "Lỗi"; lỗi cấu hình (sai khoá, sai brandname, 400/401/403) dừng ngay. Gửi xong / bỏ hẳn thì **che số điện thoại, email** trong nhật ký (SPEC 14) và xoá dữ liệu mẫu ZNS / nội dung Web Push. Nhật ký giữ 90 ngày.
- **Gửi ngay sau khi trả trang:** nếu máy chủ có `fastcgi_finish_request` (PHP-FPM) hoặc `litespeed_finish_request` (LiteSpeed — AZDIGI hay dùng) thì cuối yêu cầu web gửi luôn tối đa 10 tin (8 giây) sau khi khách đã nhận trang; không có thì chờ cron.
- **Cách đổi lại:** muốn gửi đồng bộ thì gọi `Notify::run()` ngay sau `Orders::transition()`; muốn bỏ hàng đợi một kênh thì thêm driver gửi thẳng.

## D-058 · 2026-12-12 · Sự kiện, tin khẩn, giờ im lặng

- **Sự kiện gửi khách:** `paid` (đã nhận tiền), `cash_accepted` (đã nhận đơn tiền mặt), `expiring` (còn ≤ 5 phút giữ chỗ — cron quét, bỏ qua nếu lúc gửi đơn đã trả tiền), `expired`, `ready` (chỉ đơn **nhận tại tiệm**; đơn giao báo ở `shipping`), `shipping`, `done`, `topup` / `refund` (sửa đơn sau khi khách đã trả: cần thu thêm / tiệm sẽ hoàn). Đơn **huỷ** không gửi tin (tiệm huỷ thường đã nói chuyện với khách).
- **Tin khẩn** (vẫn gửi trong giờ im lặng): `paid`, `cash_accepted`, `expiring`, `expired` — đều là kết quả của việc khách vừa làm, khách đang chờ. Tin khác trong giờ im lặng (mặc định 22:00–07:00, sửa được, đặt hai giờ bằng nhau để tắt) được hẹn tới hết giờ im lặng.
- **ZNS** luôn chỉ gửi 06:00–22:00 (quy định của Zalo), kể cả tin khẩn → hẹn tới 06:00. Telegram cho tiệm không có giờ im lặng.
- **Cách đổi lại:** `Notify::URGENT`, `Notify::eventFor()`.

## D-059 · 2026-12-12 · Web Push viết bằng PHP thuần, chỉ gửi tới máy chủ push của trình duyệt lớn

- **Lựa chọn:** không dùng thư viện (minishlink/web-push kéo theo nhiều gói, sandbox không cài được Composer). Tự viết theo RFC 8291/8188 (aes128gcm: ECDH P-256 bằng `openssl_pkey_derive`, HKDF bằng `hash_hkdf`, AES-128-GCM) và RFC 8292 (VAPID: JWT ES256 bằng `openssl_sign`, đổi chữ ký DER → r||s). Test giải mã lại bằng khoá "trình duyệt" và kiểm chữ ký JWT.
- **Chống SSRF:** địa chỉ push do trình duyệt khách gửi lên; máy chủ chỉ POST tới `fcm.googleapis.com`, `android.googleapis.com`, `*.push.services.mozilla.com`, `*.push.apple.com`, `*.notify.windows.com` (https, cổng 443). Kiểm khoá p256dh nằm trên đường cong. Tối đa 5 thiết bị mỗi đơn, giới hạn 20 lần đăng ký / IP / giờ. Quyền = biết track token (128 bit, như trang theo dõi).
- **iPhone:** Web Push chỉ chạy khi web đã "Thêm vào MH chính" (iOS ≥ 16.4). Trang theo dõi có **manifest riêng** (`/don/<token>/manifest.webmanifest`, `start_url` = trang đơn) vì ứng dụng đã cài có bộ nhớ tách khỏi Safari — mở từ biểu tượng là thấy đúng đơn. Trình duyệt không hỗ trợ: hiện hướng dẫn (iPhone) hoặc báo "chưa hỗ trợ".
- **Tạo khoá VAPID mới** xoá mọi đăng ký cũ (không dùng được với khoá mới); trình duyệt khách tự huỷ và đăng ký lại khi bấm bật.
- **Cách đổi lại:** thêm máy chủ push vào `WebPush::HOSTS` nếu một trình duyệt dùng máy chủ khác (nhật ký sẽ báo "Địa chỉ push không được phép").

## D-060 · 2026-12-12 · Kênh khách chọn khi đặt

- **Lựa chọn:** trang đặt hiện ô chọn Zalo / SMS (chỉ khi số Việt Nam) và Email (khi có nhập email), chỉ kênh đang bật và đủ cấu hình. Mặc định tick **Zalo nếu bật, không thì SMS** (không tick cả hai để tiệm không trả hai lần phí) và **Email** nếu có email. Máy chủ lọc lại (`Notify::offered`, `Notify::chosen`) và lưu `orders.notify`. Web Push không chọn ở đây mà bật ở trang theo dõi (cần quyền của trình duyệt).
- **Cách đổi lại:** `Notify::chosen()` + `notifyDefault()` trong `order.js`.

## D-061 · 2026-12-12 · Zalo ZNS: mẫu theo sự kiện, tham số khai báo, tự làm mới token

- **Lựa chọn:** mỗi sự kiện một template ID (chữ số) + danh sách tham số `ten_tham_so={bien}` (tên tham số theo mẫu đã duyệt trên Zalo — mỗi OA đặt tên khác nhau nên không viết cứng). Sự kiện chưa có template ID thì không gửi Zalo. Access token OA (~25 giờ) được làm mới bằng refresh token (dùng một lần, lưu cả cặp mới, mã hoá) khi sắp hết hạn hoặc khi Zalo báo token sai (-124/-216) rồi gửi lại một lần. Địa chỉ API sửa được trong admin (Zalo đang chuyển tên miền sang Zalo Cloud / ZBS).
- **Chưa thử với Zalo thật** (cần OA đã xác thực): định dạng theo tài liệu công khai, có test với HTTP giả — xem HANDOFF.

## D-062 · 2026-12-12 · SMS: eSMS.vn + kiểu HTTP JSON chung; tin không dấu

- **Lựa chọn:** driver eSMS (API công khai `SendMultipleMessage_V4_post_json`, tin CSKH `SmsType 2`, `IsUnicode 0`, có chế độ Sandbox, `RequestId` theo dòng + lần thử để không bị trừ tiền hai lần khi thử lại) và driver HTTP chung (POST `{"to","message","ref"}` + header Authorization) cho nhà cung cấp khác. Tin SMS bỏ dấu (`Text::ascii`), đổi ₫ → "d", tối đa 459 ký tự (3 tin ghép).
- **Lưu ý:** tin CSKH qua brandname phải khớp mẫu đã đăng ký với nhà mạng — chủ tiệm sửa mẫu tin trong admin cho khớp (HANDOFF).

## D-063 · 2026-12-12 · Email: máy khách SMTP tự viết

- **Lựa chọn:** không dùng PHPMailer (thêm phụ thuộc cho ~150 dòng cần dùng). Hỗ trợ SSL (465), STARTTLS (587, **bắt buộc thành công** nếu chọn), không mã hoá (chỉ máy chủ nội bộ); AUTH LOGIN; thư văn bản UTF-8 base64, tiêu đề RFC 2047; kiểm chứng chỉ máy chủ. Chống chèn header: bỏ CR/LF ở tiêu đề / tên người gửi; email người nhận đã kiểm khi đặt. Test chạy với máy chủ SMTP giả (`tests/fixtures/fake-smtp.php`).

## D-064 · 2026-12-12 · Bí mật trong settings được mã hoá

- **Lựa chọn:** `App\Crypto` (AES-256-GCM, khoá = HKDF-SHA256 từ `app_key` trong config.php). `Settings::secret()` / `setSecret()` cho token Telegram, khoá VAPID bí mật, secret / token Zalo, khoá SMS, mật khẩu SMTP. Bản sao lưu CSDL không đủ để đọc bí mật. Giá trị cũ chưa mã hoá (token Telegram của v1) vẫn đọc được và được mã hoá ở lần lưu sau. Admin không bao giờ in lại bí mật: ô để trống = giữ, tick "Xoá" = xoá.
- **Hệ quả:** đổi `app_key` thì phải nhập lại các bí mật (ghi vào SECURITY.md ở giai đoạn 11).

## D-065 · 2026-12-12 · Telegram cho tiệm và các cảnh báo

- **Lựa chọn:** nhiều chat ID (tối đa 10, số hoặc @kênh). `Telegram::send()` xếp một tin mỗi chat vào cùng hàng đợi (thử lại khi Telegram lỗi / 429). Tin mới: tờ in lỗi (khi tờ chuyển sang "lỗi", không báo trùng), tạo file in lỗi (sau 5 lần thử), sao lưu lỗi (một lần mỗi ngày), **cron không chạy** (> 15 phút; kiểm khi admin mở / tự làm mới trang đơn, nhắc lại tối đa 3 giờ một lần — cron không tự báo được việc chính nó không chạy). Số điện thoại khách chỉ có trong tin đơn mới / đơn tiền mặt cho chủ tiệm (SPEC 14); nhật ký gửi vẫn che.
- **Chưa làm ở giai đoạn này:** "agent mất kết nối > 10 phút trong giờ mở cửa" (giai đoạn 9 — chưa có agent) và "chất liệu sắp hết" (giai đoạn 10 — kho). Hai cảnh báo này dùng `ShopAlerts` / `Telegram::send` sẵn có.
- **Cách đổi lại:** `ShopAlerts::CRON_STALE`, `CRON_REPEAT`.

## D-066 · 2026-12-12 · Admin tự làm mới mỗi 15 giây

- **Lựa chọn:** trang Đơn hàng gọi `GET /admin/api/don?tab=&q=&since=` mỗi 15 giây; máy chủ dựng lại phần danh sách (`views/admin/orders_list.php`, dùng chung với trang) và trả các đơn vừa sang "đã thanh toán" sau mốc `since` (id lớn nhất của `order_events` → `paid` lúc mở trang). Không thay danh sách khi người dùng đang gõ / chọn trong đó; lỗi mạng thì giãn dần (tối đa 2 phút) và báo trên thanh trạng thái; hết phiên đăng nhập thì báo tải lại. Bỏ `location.reload()` 60 giây của v1. Nút "Đã nhận tiền" dùng `data-confirm` thay cho `onclick` nội dòng (chuẩn bị CSP chặt hơn ở giai đoạn 11).
- **Tiếng "ting"** dựng bằng Web Audio (không cần tệp); trình duyệt chỉ cho phát sau khi người dùng bấm vào trang một lần — thanh trạng thái nhắc nếu chưa bấm. **Thông báo trình duyệt** (Notification API của trang, không phải Web Push). Bật / tắt lưu theo từng tài khoản (`admins.alert_sound`, `alert_browser`; mặc định có tiếng, không thông báo).

## D-067 · 2026-12-12 · Trang Thông báo riêng, chỉ chủ tiệm

- **Lựa chọn:** `/admin/thong-bao` (chủ tiệm): Telegram, giờ im lặng, Web Push (tạo khoá, gửi thử tới chính trình duyệt), email, Zalo ZNS, SMS, mẫu tin 9 sự kiện × 5 ngôn ngữ (mặc định trong `src/lang/*.php`, khoá `ntf.*`; bản sửa lưu ở `notify_templates`; để trống nội dung = không gửi; kiểm biến lạ), nhật ký 200 tin gần nhất có lọc. Khối Telegram ở trang Cài đặt được thay bằng liên kết; route `/admin/telegram-test` cũ bỏ. Chi tiết đơn (mọi vai trò) hiện kênh khách chọn và các tin đã gửi (đã che người nhận). Kiểm tra hệ thống thêm dòng "Kênh thông báo".

## D-068 · 2026-12-12 · API agent, ghép nối, token, thu hồi

- **Ghép nối:** chủ tiệm tạo "thiết bị in" ở Admin › Thiết bị in → mã 8 ký tự (bảng chữ 32 ký tự bỏ O/0/I/1 ⇒ 40 bit), dùng một lần, hết hạn 10 phút; CSDL chỉ lưu SHA-256 của mã. Mã hiện **một lần** (giữ trong phiên tới lần mở trang kế tiếp) kèm mã QR chứa chuỗi `ATN-PAIR|<địa chỉ web>|<mã>` (dán thẳng vào agent được). Thử sai bị giới hạn 10 lần / IP / giờ; mã sai, hết hạn, đã dùng trả cùng một lỗi `bad_code`.
- **Token:** `atn_` + 64 hex (256 bit), server lưu SHA-256 + 4 ký tự cuối để nhận diện. Thu hồi = xoá băm (từ chối ngay ở yêu cầu kế tiếp); ghép nối lại bằng mã mới thay token cũ. Sai token: 60 lần / IP / giờ thì chặn. Giới hạn 120 yêu cầu / phút / agent.
- **API ở `/api/agent/*`** (không dưới `/admin` để không vướng Cloudflare Access): `pair`, `config`, `poll`, `claim`, `sheets/{id}.pdf`, `sheets/{id}/result`, `sheets/{id}/release`, `calibration.pdf`, `backup`, `backup/{tên}`, `release`, `release/file`. Chỉ HTTPS (trừ môi trường dev/test; sau Cloudflare chỉ tin `X-Forwarded-Proto` / `CF-Visitor` khi `trust_cf_ip`). Header `Authorization: Bearer`; dự phòng `X-Agent-Token` khi hosting bỏ header Authorization (`.htaccess` đã chuyển sẵn). Agent không nhận thông tin cá nhân của khách (chỉ mã đơn, tên tờ, chất liệu, giờ hẹn).
- **Nhật ký:** bảng `agent_events` (ghép nối, nhận tờ, in xong, lỗi, trả tờ, hết hạn, đổi chế độ, máy in lỗi, tải sao lưu, cập nhật, thu hồi) — không có chức năng xoá; thay đổi tờ in ghi vào `order_events` với người thực hiện `agent: <tên>`.
- **Cách đổi lại:** `Agents::PAIR_TTL`, `AgentApi::RATE_PER_MIN`, `PAIR_PER_HOUR`.

## D-069 · 2026-12-12 · Thuê tờ có hạn, chất liệu, chế độ, trạng thái đơn

- **Thuê có hạn:** `claim` đặt tờ `printing` + `agent_id` + `lease_until` (mặc định 10 phút, cài đặt `agent_lease_min`). Agent báo `printed` / `failed`, hoặc `release` khi **chưa gửi gì** tới máy in (máy in offline, PDF hỏng…) — tờ về hàng đợi, không bị tính là lỗi. Cron `Agents::expireLeases()`: hết hạn mà chưa báo → tờ về `queued` với `needs_check = 1` ("Có thể đã in một phần, kiểm tra trước khi in lại") + Telegram. Chế độ Tự động **không bao giờ** nhận tờ `needs_check`; chỉ in lại khi người vận hành xác nhận trên agent (Hỏi trước, hộp hỏi lại) hoặc bấm "Đã kiểm tra, cho agent in lại" trong trang đơn. Báo kết quả trễ (sau khi hết hạn) vẫn được nhận nếu chưa ai khác nhận tờ — kết quả thật quan trọng hơn hạn thuê. Thu hồi thiết bị khi đang giữ tờ → tờ về hàng đợi có nhãn kiểm tra.
- **Chỉ đúng chất liệu:** agent báo chất liệu đang nạp mỗi lần hỏi việc; server chỉ trả / cho nhận tờ đúng chất liệu đó. Có tờ chất liệu khác chờ mà không còn tờ đúng chất liệu → Telegram "Có N tờ Decal chờ — đổi giấy…" một lần mỗi đợt (nhắc lại khi số tờ tăng và đã qua 30 phút) + bong bóng trên khay. Đổi chất liệu trên agent thì phải bấm **Tiếp tục** (xác nhận đã nạp giấy) chế độ Tự động mới in.
- **Chế độ:** Tự động (chỉ trong giờ mở cửa — `Schedule::isOpen` theo giờ thường / ngày đặc biệt; server cũng kiểm), Hỏi trước, Tạm dừng. Tự động cần máy in **đã canh chỉnh** (server từ chối `not_calibrated`; agent tự chạy như Hỏi trước). Mặc định Hỏi trước.
- **Trạng thái đơn:** agent nhận tờ đầu tiên của đơn "Đã thanh toán" → "Đang in"; mọi tờ gốc đã in và không còn tờ chờ / đang in → "Đã in" (qua `Orders::transition`, có ghi người thực hiện). Đơn đã in xong vẫn nhận tờ in lại. Chỉ phát tờ của đơn đã có file in (`print_state = ready`).
- **Mất kết nối:** cron `Agents::checkOffline()` báo Telegram khi agent không hỏi server > 10 phút **trong giờ mở cửa**, một lần mỗi lần mất; hỏi lại được thì báo "đã kết nối lại". Kiểm tra hệ thống có dòng "Agent in tự động".
- **Cách đổi lại:** `Agents::MAX_CLAIM`, `OFFLINE_AFTER`, `MEDIA_ALERT_REPEAT`, `PRINTABLE_ORDER`; bỏ tự chuyển trạng thái đơn ở `Agents::claim()` / `maybePrinted()`.

## D-070 · 2026-12-12 · Cách in trên Windows: PDFium + GDI (pywin32), preset = máy in Windows riêng

- **Vấn đề:** SPEC 12.3 cho chọn SumatraPDF dòng lệnh hoặc Win32 GDI. SumatraPDF là GPLv3 (phải kèm mã nguồn khi phân phối), không áp được hệ số canh chỉnh (phải dựng PDF mới) và khó biết lệnh in nào lỗi.
- **Lựa chọn:** agent dựng trang PDF thành ảnh bằng **PDFium** (`pypdfium2`, Apache-2.0 / BSD-3) ở 300 DPI (sửa được 150–600), mở DC máy in bằng **pywin32** (PSF), đọc DPI và lề cứng thật của máy in (`GetDeviceCaps`), rồi vẽ ảnh vào đúng khung `placement.device_rect()` = trang 210×297 mm × hệ số canh chỉnh, đặt tại `offset` (giống `Calibration::apply` của web). Driver được ép **hướng dọc, tỉ lệ 100 %**; khổ giấy giữ nguyên theo preset của chủ tiệm nhưng **phải là A4** (sai lệch > 3 mm thì dừng, không gửi gì, báo "preset không phải A4"). Không còn co giãn nào khác: test chứng minh khung đúng 210×297 mm (sai ≤ 1 điểm ảnh) ở 300–5760 DPI, mọi lề cứng, có / không canh chỉnh, và CI in thật qua spooler Windows ra "Microsoft Print to PDF" rồi đo lại ô mẫu 10 mm.
- **Preset bình thường / không lề:** Windows cho mỗi "máy in" một bộ Printing Preferences, nên chủ tiệm thêm máy in Epson L8050 **hai lần** (vd "Epson L8050" và "Epson L8050 Khong le"), đặt preset tương ứng; agent in tờ không lề (khổ A4 nguyên tờ, máy in cho phép không lề) vào máy thứ hai. Hướng dẫn trong docs/AGENT.md.
- **Lỗi máy in:** đọc cờ `GetPrinter` (offline, hết giấy, kẹt giấy, nắp mở…) trước khi in — lỗi thì trả tờ lại; theo dõi lệnh trong hàng đợi (`EnumJobs`) tới khi rời hàng đợi = đã in; lệnh báo lỗi kéo dài > 45 giây hoặc treo quá 8 phút → báo "lỗi" (lệnh vẫn nằm trong hàng đợi Windows để người vận hành xử lý). Nhiều máy in USB không báo offline qua spooler khi tắt nguồn: khi đó lệnh treo → báo lỗi theo thời gian chờ.
- **Thư viện:** pypdf (BSD-3) chỉ để ghi PDF "đã áp canh chỉnh" ở chế độ chạy thử; Pillow (MIT-CMU) vẽ ảnh lên DC (`ImageWin.Dib`); giao diện tkinter (thư viện chuẩn); khay hệ thống tự viết bằng `Shell_NotifyIcon` của pywin32 — **không** dùng pystray (LGPL) để tệp .exe một-tệp không vướng điều khoản LGPL. Không có thành phần GPL/LGPL trong .exe.
- **Cách đổi lại:** thay `GdiBackend` bằng backend khác cùng giao diện (`status`, `print_pdf`) trong `atn_agent/printing.py`.

## D-071 · 2026-12-12 · Agent: lưu token, sao lưu, cập nhật, đóng gói

- **Token** lưu bằng **DPAPI** (`CryptProtectData`, theo tài khoản Windows, có entropy riêng) trong `%APPDATA%\AnhTrongNgayAgent\token.bin`; không có đường lưu dạng chữ thường (bộ bảo vệ không mã hoá bị từ chối). Cài đặt khác ở `config.json` cùng thư mục. Nhật ký `agent.log` (xoay vòng 4 × 1 MB) che token.
- **Chỉ HTTPS** (`http://localhost` khi phát triển); **không theo chuyển hướng** (tránh rò token sang địa chỉ khác, tránh POST bị đổi thành GET).
- **Kết quả in không bao giờ mất:** báo `printed` / `failed` / `release` mà mất mạng hoặc server 5xx → giữ trong bộ nhớ, báo lại ở lượt sau trước khi nhận việc mới. Agent tắt hẳn trước khi báo được → hết hạn thuê → tờ có nhãn kiểm tra (an toàn).
- **Sao lưu:** mỗi ngày (sau 03:00, web sao lưu sau 02:00) tải bản mới nhất qua API, kiểm SHA-256, giữ 30 bản (`backup_keep`); tắt được cho từng thiết bị trong admin ("Cho agent tải bản sao lưu"). Bản sao lưu hiện chưa mã hoá — mã hoá AES-256-GCM làm ở giai đoạn 12 (agent chỉ tải tệp, không cần đổi).
- **Cập nhật:** chủ tiệm tải `AnhTrongNgayAgent.exe` (artifact của CI) lên Admin › Thiết bị in (hoặc FTP vào `storage/agent/` rồi chọn) và nhập số phiên bản; server tính SHA-256 và công bố. Agent thấy bản mới hơn → hỏi người dùng → tải, kiểm SHA-256 và chữ ký tệp `MZ` → tệp `.cmd` chờ agent thoát, chép đè, chạy lại. Từ chối thì không hỏi lại bản đó.
- **Đóng gói:** PyInstaller một tệp, không cửa sổ dòng lệnh, có biểu tượng; `--version` / `--self-test` ghi kết quả ra cửa sổ dòng lệnh đã gọi (AttachConsole) hoặc tệp `--report`. CI build trên `windows-latest`, chạy pytest (gồm DPAPI, giao diện), `pip-audit`, rồi chạy chính tệp .exe với `--version` và `--self-test`.
- **Tự chạy cùng Windows:** khoá `HKCU\Software\Microsoft\Windows\CurrentVersion\Run` (tuỳ chọn trong Cài đặt của agent), mở thu nhỏ xuống khay.
