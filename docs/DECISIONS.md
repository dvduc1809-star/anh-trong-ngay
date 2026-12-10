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
