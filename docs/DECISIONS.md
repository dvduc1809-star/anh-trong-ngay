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

## D-010 · 2026-12-11 · Mô hình danh mục: giữ bảng `sizes` làm "khổ"

- **Lựa chọn:** bảng `sizes` của v1 được mở rộng thành khổ (variant) của SPEC 1.2: thêm `product_type`, `names` (JSON 5 ngôn ngữ), `media_id`. Thêm bảng `product_types`, `media`, `addons`, `price_tiers`, `coupons`, `order_items`, `order_adjustments`, `special_days` (migration 0004–0006). Tên loại sản phẩm nằm trong từ điển (`ptype.*`) vì mã loại cố định. Ép plastic của v1 thành tuỳ chọn thêm `laminate` (giá lấy từ cài đặt `laminate_price`; sửa giá tuỳ chọn này thì cài đặt cũ được cập nhật theo).
- **Lý do:** ít thay đổi nhất so với v1, giữ nguyên id khổ (đơn cũ, test cũ vẫn đúng).
- **Chỉ loại `print` bật được** (`Catalog::IMPLEMENTED`). Các loại khác hiện trong admin nhưng khoá, tới giai đoạn 6–7 mới thêm vào danh sách này.
- **Cách đổi lại:** đổi tên bảng thành `variants` bằng một migration nếu muốn; mọi code đọc khổ đi qua `App\Catalog`.

## D-011 · 2026-12-11 · Dữ liệu mặc định do migration nạp nằm trong `database/seeds/`

- **Vấn đề:** test xoá sạch dữ liệu rồi nạp lại `seed.sql` trước mỗi test; dữ liệu mặc định của bảng mới (danh mục) cũng phải được nạp lại, và phải chạy được trên CSDL v1 đang có dữ liệu.
- **Lựa chọn:** `database/seeds/NNNN_ten.sql` chỉ gồm `INSERT IGNORE` / `UPDATE` có điều kiện. Migration cùng số nạp file đó (vd 0006), và `fresh_db()` trong test nạp `seed.sql` rồi mọi file trong `seeds/`. Không sửa file seed đã merge (giống migration).

## D-012 · 2026-12-11 · Thuật toán ghép khổ (dùng cho ước tính số tờ; giai đoạn 3 dùng lại để dựng PDF)

- **Lựa chọn:** `App\Imposition` (hàm thuần, đơn vị 0,1 mm). Mỗi tờ: đặt một khối lưới các tấm cùng khổ, cùng hướng vào góc vùng trống, chia phần còn lại bằng một đường cắt suốt (2 cách), đệ quy trên hai dải; thử mọi khổ, hai hướng, nhiều cỡ khối; chọn cách xếp nhiều diện tích nhất, hoà thì ít khối hơn. Có ghi nhớ kết quả và giới hạn 40.000 lần thử mỗi tờ. Cuối cùng so với cách xếp lưới đơn giản (mỗi khổ một tờ riêng) và lấy cách tốn ít tờ hơn — nên không bao giờ kém lưới đơn giản.
- **Thông số mặc định** (SPEC 8.1): lề 3 mm, dải nhãn 5 mm ở mép dưới, khe cắt 2 mm, tràn 1 mm. Vùng xếp ảnh 204×286 mm. Phần tràn của tấm in tràn lấn vào khe cắt (1 + 1 = 2 mm); ở mép ngoài vùng in, tấm chạm sát mép vùng in (không chừa thêm) — nếu chừa thêm 1 mm mỗi phía thì ảnh thẻ 3×4 chỉ còn 36 tấm/tờ, không đạt bảng 8.3. Kết quả: đạt mọi số trong bảng 8.3 (ảnh thẻ 3×4: 42, polaroid mini: 11).
- **Khổ không vừa vùng xếp ảnh** (A4 nguyên tờ): mỗi tấm một tờ, không ghép chung (in không lề).
- **Cách đổi lại:** thông số đọc từ cài đặt `imp_margin`, `imp_label`, `imp_gap`, `imp_bleed` (`Settings::imposition()`), giai đoạn 3 thêm ô nhập trong admin.

## D-013 · 2026-12-11 · Công suất theo tờ A4

- **Lựa chọn:** mỗi đơn lưu `sheets_est` (số tờ ước tính, ghép theo từng chất liệu). Công suất ngày `daily_cap_sheets` (mặc định 100 tờ ≈ 300 tấm 10×15 như v1). Thời gian chuẩn bị = `lead_minutes` (phút cơ bản, giữ của v1) + `lead_per_sheet` (mặc định 1 phút) × số tờ. Thêm thứ nghỉ hằng tuần (`closed_weekdays`) và bảng ngày nghỉ / giờ đặc biệt.
- **Đơn lớn hơn cả công suất một ngày** vẫn được nhận, nhưng chỉ vào ngày chưa có đơn nào (nếu không, đơn này không bao giờ đặt được). Chủ tiệm có thể tăng công suất hoặc từ chối bằng tay.
- `daily_cap` (theo tấm) của v1 không còn dùng nhưng vẫn giữ trong bảng cài đặt.

## D-014 · 2026-12-11 · Mã giảm giá: đếm lượt dùng từ đơn, không dùng bộ đếm

- **Lựa chọn:** lượt đã dùng = số đơn có `coupon_id` mà trạng thái không phải nháp / hết hạn / huỷ. Nhờ vậy đơn giữ chỗ được tính là đã dùng, còn hết hạn hoặc huỷ thì tự trả lượt (SPEC 1.6) mà không phải nhớ cộng/trừ. Khi chốt đơn, dòng mã bị khoá `FOR UPDATE` rồi đếm lại, nên hai khách dùng lượt cuối cùng lúc chỉ một người được.
- Giảm % làm tròn xuống tới đồng; "giảm tối đa" áp cho cả kiểu miễn phí giao. "Đơn tối thiểu" so với tạm tính trước giảm.
- **Giới hạn đã biết:** đơn đã hết hạn (đã trả lượt) mà sau đó tiền vẫn về thì đơn lại giữ lượt, có thể vượt tổng lượt 1 lần. Chấp nhận được vì tiền đã nhận.
- Thử mã: `POST /api/coupon`, giới hạn 20 lần / 10 phút mỗi IP. Có cài đặt `coupons_enabled` để tắt hẳn.

## D-015 · 2026-12-11 · Sửa đơn, khoản thu thêm, hoàn tiền

- **Lựa chọn:** chỉ chủ tiệm, chỉ trước khi in (trạng thái chờ tiền / hết hạn / cần kiểm / đã trả tiền). Sửa từng dòng (khổ, số lượng; 0 = bỏ dòng, không bỏ được dòng cuối). Giá tính lại theo bảng giá hiện tại (bậc giá tính lại cho cả đơn), mã giảm giá cũ áp lại, **phí giao giữ như lúc đặt**. Mỗi lần sửa ghi `order_events` (trước → sau, lý do, tổng cũ → mới).
- Đơn đã trả tiền: chênh lệch thành khoản `charge` (cần thu thêm — trang theo dõi hiện VietQR mới cùng nội dung mã đơn; webhook tự đóng khoản khi đủ tiền) hoặc `refund` (cần hoàn — chủ tiệm chuyển tay rồi bấm "Ghi nhận hoàn tiền"). Sửa nhiều lần thì khoản cũ bị huỷ, tạo khoản mới đúng chênh lệch.
- **Đổi so với v1:** khi admin bấm "Đã nhận tiền" bằng tay, `paid_amount` được ghi bằng tổng đơn (v1 để 0). Nhờ vậy "tiền đã trả" luôn đúng để tính chênh lệch / hoàn tiền.

## D-016 · 2026-12-11 · Giao diện đặt nhiều khổ

- Bảng khổ ở trên (như v1) = **đổi khổ dòng chính của mọi ảnh** và là khổ mặc định cho ảnh thêm sau; nút In tràn/Giữ trọn và Ép plastic ở dưới cũng áp cho mọi dòng. Như vậy đơn đơn giản vẫn thao tác y như v1.
- Mỗi ảnh có nhãn khổ (vd "10×15 +1"); bấm vào mở cửa sổ "Khổ & số tấm" để đổi khổ, số tấm, chế độ in, tuỳ chọn, căn khung từng dòng, thêm/bỏ khổ.
- "Chọn nhiều" → chọn ảnh → "Áp dụng cho N ảnh" (đổi dòng chính, hoặc bật "Thêm thành khổ mới").
- Gợi ý bậc giá chỉ hiện khi còn thiếu ≤ 10 tấm (tránh thúc khách mua quá nhiều).
- Bước 2 có giỏ (sửa số lượng, xoá dòng) và ô mã giảm giá.
- Máy chủ vẫn nhận dữ liệu kiểu v1 (`size_id` + `photos[]` + `laminate`) và tự đổi sang dòng (`Orders::legacyItems`), để link/app cũ không gãy.

## D-017 · 2026-12-11 · Phép tính dùng chung PHP ↔ JavaScript

- `public/assets/js/calc.js` (hình học khung cắt, DPI, tính tiền) là bản JavaScript của `Images` và `Pricing`. Bộ ca mẫu `tests/fixtures/geometry.json` và `pricing.json` sinh bằng `php scripts/make-fixtures.php` (kết quả lấy từ PHP); `tests/Unit/SharedFixturesTest.php` kiểm PHP và `e2e/calc.spec.js` kiểm trình duyệt với cùng file.

## D-018 · 2026-12-11 · Trang Sản phẩm & giá, Khuyến mãi chỉ cho chủ tiệm

- Nhân viên nhận 403 và không thấy menu (SPEC 13.1: nhân viên không vào được giá). Phân quyền chi tiết theo từng quyền làm ở giai đoạn 10.
- Bậc giá nhập dạng chữ `20=4.500; 50=4.000` cho gọn trên điện thoại.
