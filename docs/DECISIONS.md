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

---

## D-010 · 2026-12-11 · Giữ bảng `sizes` làm bảng "khổ" (variant) của mọi loại sản phẩm

- **Vấn đề:** SPEC 1.2 cần khổ có loại sản phẩm, tên 5 ngôn ngữ, chất liệu. v1 đã có bảng `sizes`.
- **Lựa chọn:** không tạo bảng `variants` mới mà thêm cột vào `sizes`: `product` (mặc định `print`), `names` (JSON `{"vi":…,"en":…,"zh":…,"ru":…,"ko":…}`, trống thì dùng `name`), `media_id`. Giá cơ bản vẫn là `price`. Giá theo bậc ở bảng riêng `price_tiers (size_id, min_qty, unit_price)`.
- **Lý do:** ít thay đổi nhất so với v1, người đọc PHP cơ bản vẫn hiểu "sizes" là "khổ"; tên nhiều ngôn ngữ để chung một cột JSON thì thêm ngôn ngữ không phải đổi cấu trúc.
- **Cách đổi lại:** muốn tách bảng thì tạo `variants` bằng migration mới và `INSERT … SELECT` từ `sizes`.

## D-011 · 2026-12-11 · Đơn nhiều dòng: chép giá và tên vào từng dòng; bỏ cột v1

- **Lựa chọn:** bảng `order_items` (loại, khổ, kích thước mm, chất liệu, ảnh, số lượng, chế độ tràn/giữ trọn, khung cắt, tuỳ chọn thêm, đơn giá, tiền tuỳ chọn, thành tiền). Tên khổ, kích thước, tên/giá tuỳ chọn thêm (JSON, có tên 5 ngôn ngữ và vật tư tiêu hao) được **chép lại lúc chốt đơn**, nên sửa bảng giá về sau không làm đổi đơn cũ. Migration 0005 chuyển đơn v1 (một khổ cho cả đơn, số tấm và khung cắt ở ảnh) thành các dòng; migration 0006 bỏ các cột v1 (`orders.size_*`, `fit_mode`, `laminate`, `unit_price`, `laminate_price`; `order_photos.qty`, `crop_*`, `landscape`, `low_res`) và chỉ bỏ khi mọi đơn v1 đã có dòng.
- **Lý do:** một nguồn dữ liệu duy nhất cho đơn; tách 0005/0006 để nếu chuyển dữ liệu lỗi thì chưa mất cột nào.
- **Ảnh không còn dòng nào** khi chốt đơn bị xoá khỏi đơn (giống v1 xoá ảnh đặt 0 tấm).
- **Cách đổi lại:** khôi phục bản sao lưu trước khi cập nhật (cột v1 còn nguyên trong bản sao lưu).

## D-012 · 2026-12-11 · Lượt dùng mã giảm giá đếm từ bảng `orders`

- **Vấn đề:** SPEC 1.6: mã gắn vào đơn đang giữ chỗ tính là đã dùng; đơn hết hạn / huỷ thì trả lượt.
- **Lựa chọn:** không lưu "số lượt đã dùng". Lượt dùng = số đơn có `coupon_id` ở trạng thái pending, review, paid, printing, printed, ready, shipping, done. Khi chốt đơn, dòng mã bị khoá `SELECT … FOR UPDATE` trong cùng giao dịch, nên hai đơn cùng lúc không vượt tổng lượt. "Chỉ đơn đầu tiên" = số điện thoại chưa có đơn nào ở các trạng thái trên. Thử mã sai bị giới hạn 10 lần / 10 phút mỗi IP (cả báo giá lẫn chốt đơn).
- **Lý do:** không bao giờ lệch số (đơn hết hạn rồi tiền về muộn → tự tính lại lượt), không cần cron trả lượt.
- **Cách đổi lại:** thêm cột đếm và cập nhật trong `Orders::transition()`.

## D-013 · 2026-12-11 · Tính tiền: làm tròn và phạm vi mã giảm giá

- **Lựa chọn:** đơn giá theo bậc dùng tổng số tấm **cùng khổ** trong đơn (mọi dòng cùng `size_id`). Giảm % làm tròn **xuống** tới đồng. "Giá trị đơn tối thiểu" so với **tạm tính cả đơn**; phần được giảm chỉ tính trên các dòng mã áp dụng (theo loại / khổ). Mã giảm số tiền không giảm quá phần được áp dụng. Mã miễn phí giao chỉ có tác dụng khi giao tận nơi (nhận tại tiệm thì báo "chỉ dùng khi giao"). Ngưỡng miễn phí giao so với **số tiền sau giảm** (SPEC 1.7).
- **Cùng một công thức ở hai nơi:** `App\Pricing` (chuẩn) và `public/assets/js/lib/pricing.js` (chỉ để hiện giá tức thì); bộ ca chung `tests/fixtures/pricing.json` chạy ở cả PHPUnit-runner và `node --test`. Máy chủ luôn tính lại khi báo giá (`/api/drafts/{t}/quote`) và khi chốt.
- **Cách đổi lại:** sửa cả hai file và bộ ca; test hai bên phải cùng xanh.

## D-014 · 2026-12-11 · Thuật toán ghép khổ có từ giai đoạn 2

- **Vấn đề:** SPEC 3.6 yêu cầu công suất tính theo tờ A4 "bằng chính thuật toán ghép khổ" (mục 8) — vốn thuộc giai đoạn 3.
- **Lựa chọn:** viết luôn `App\Imposition` (hàm thuần) ở giai đoạn 2: xếp kiểu bàn cắt (guillotine) bằng đệ quy "khối lưới + chia đôi phần còn lại", thử cả hai hướng, ghi nhớ kết quả theo (kích thước vùng, số tấm còn lại), giới hạn 40.000 nút mỗi tờ rồi chuyển sang chọn tham lam. Luôn so với xếp lưới đơn giản và lấy cách ít tờ hơn. Đạt đủ bảng 8.3 (kể cả ảnh thẻ 3×4: 42 tấm — 4 cột ngang × 9 hàng + 1 cột dọc × 6) với khe cắt 2 mm. Đơn 200 tấm chạy dưới 10 ms. Giai đoạn 3 dùng đúng hàm này để dựng PDF, vạch cắt, phần tràn, và viết `docs/IMPOSITION.md` kèm hình.
- **Ghép theo chất liệu:** số tờ của đơn = tổng số tờ của từng chất liệu (không ghép giấy ảnh với decal).
- **Phần tràn ở mép vùng in:** vùng đặt ảnh không trừ phần tràn (nếu trừ thì 3×4 chỉ còn 40 tấm/tờ); tấm nằm sát mép vùng in có phần tràn rơi vào lề không in được. Giai đoạn 3 xem lại khi dựng vạch cắt.
- **Cách đổi lại:** thông số lề / dải nhãn / khe cắt / phần tràn chỉnh trong Admin › Cài đặt › Ghép khổ lên A4.

## D-015 · 2026-12-11 · Công suất và ngày đặc biệt

- **Lựa chọn:** `daily_cap_sheets` (tờ A4/ngày, mặc định = công suất v1 ÷ 3), thời gian chuẩn bị = `lead_minutes` + `lead_per_sheet` × số tờ. Ngày nghỉ hằng tuần (`closed_weekdays`) và bảng `special_days` (nghỉ cả ngày hoặc giờ mở / đóng / chốt riêng, kèm ghi chú cho khách). Trang chủ và trang đặt hiện thông báo khi hôm nay nghỉ hoặc đổi giờ. Đơn giữ công suất: pending còn hạn + review, paid, printing, printed, ready, shipping.
- **Cách đổi lại:** công thức ở `Schedule::current()`.

## D-016 · 2026-12-11 · JavaScript dạng ES module, chưa gộp file

- **Lựa chọn:** `order.js` là ES module, nhập `lib/pricing.js`, `lib/geometry.js`, `lib/dhash.js` (cũng là module, test được bằng Node). `public/assets/js/package.json` chỉ để Node hiểu đây là module (bị loại khỏi gói phát hành). Vì file được `import` không kèm `?v=…`, `.htaccess` nay chỉ cho cache lâu (1 năm, immutable) khi đường dẫn có `?v=`; file khác cache 1 giờ; `sw.js` không cache. Giai đoạn 12 gộp và thu nhỏ bằng esbuild.
- **Cách đổi lại:** gộp bằng esbuild rồi trỏ `views/order.php` tới file gộp có `?v=`.

## D-017 · 2026-12-11 · Ảnh trùng, ngày chụp, chia sẻ ảnh vào web

- **Ảnh trùng:** tính trong trình duyệt từ ảnh thu nhỏ: difference hash 64 bit + màu trung bình + tỉ lệ khung; trùng khi lệch ≤ 5 bit, màu lệch ≤ 24 mỗi kênh, tỉ lệ lệch ≤ 3 %. Chỉ cảnh báo, khách tự chọn "Bỏ ảnh trùng" hoặc "Giữ cả".
- **Ngày chụp:** máy chủ đọc `DateTimeOriginal` từ file JPEG nhận được (trước khi mã hoá lại). Ảnh HEIC đổi sang JPEG trong trình duyệt nên mất EXIF → trình duyệt đọc chuỗi ngày trong 256 KB đầu file gốc và gửi kèm; máy chủ kiểm định dạng và bỏ ngày vô lý. Lưu ở `order_photos.taken_at` (dùng cho tuỳ chọn ghi ngày ở giai đoạn 4).
- **Chia sẻ ảnh (PWA Web Share Target):** `manifest.webmanifest` + `sw.js`. Service worker chỉ bắt `POST /chia-se`, cất ảnh vào Cache "share-inbox" rồi mở `/dat-in?share=1`; trang đặt lấy ảnh ra và tải lên như ảnh chọn bình thường (vẫn qua bản nháp, mã hoá lại ở máy chủ). Không cache trang / dữ liệu đơn. Máy chủ không nhận file ở `/chia-se` (chỉ chuyển về trang đặt) để mọi ảnh đều đi qua bản nháp có khoá.

## D-018 · 2026-12-11 · Trang Sản phẩm & giá, Khuyến mãi, Cài đặt chỉ cho chủ tiệm

- **Lựa chọn:** `/admin/san-pham`, `/admin/khuyen-mai`, `/admin/cai-dat` dùng `Auth::requireOwner()` (nhân viên nhận 403, menu ẩn), đúng SPEC 13.1. Riêng mục đổi mật khẩu vẫn cho mọi tài khoản qua POST; giao diện tài khoản riêng cho nhân viên làm ở giai đoạn 10. Bảng giá chuyển từ trang Cài đặt sang trang Sản phẩm & giá. Loại sản phẩm chưa có luồng đặt (`Catalog::IMPLEMENTED`) hiện "(sắp có)" và không bật được.
- **Cách đổi lại:** giai đoạn 10 thay bằng phân quyền chi tiết (chủ tiệm bật/tắt từng quyền của nhân viên).
