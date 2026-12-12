# CLAUDE.md — hướng dẫn làm việc trong repo "Ảnh Trong Ngày"

Web đặt in ảnh lấy trong ngày (PHP thuần, MySQL/MariaDB, shared hosting AZDIGI) + agent in tự động trên Windows (`agent/`, Python, từ giai đoạn 9).
**Đặc tả chuẩn: `docs/SPEC.md`.** Đọc trước mỗi phiên cùng `docs/PROGRESS.md` (đang ở giai đoạn nào) và `docs/DECISIONS.md`.

## Lệnh thường dùng

```bash
bash scripts/cloud-setup.sh                 # dựng môi trường lần đầu (MariaDB, PHP ext, Playwright…). Chạy lại không sao
service mariadb start                       # sandbox khởi động lại thì MariaDB tắt — bật lại trước khi test
php tests/run.php                           # toàn bộ test PHP (unit + HTTP). Tự chạy migration cho CSDL test
php tests/run.php Migrator                  # chỉ file test có tên chứa "Migrator"
php scripts/check-i18n.php                  # khoá dịch đủ cho mọi ngôn ngữ, đúng biến {…}
npx playwright test                         # E2E 5 cỡ màn hình (320, 375, 414, 768, 1366)
npx playwright test --project=phone-375     # một cỡ màn hình
SHOTS=/tmp/shots npx playwright test shots  # chụp màn hình để rà giao diện
INANH_CONFIG=$PWD/config.test.php php cron/migrate.php   # chạy migration cho CSDL test
composer stan                               # PHPStan level 6 (cần vendor/; sandbox không tải được Packagist → chạy ở CI)
php -d memory_limit=1G /tmp/phpstan.phar analyse -c phpstan.neon   # PHPStan tại chỗ: curl -sSL -o /tmp/phpstan.phar https://github.com/phpstan/phpstan/releases/latest/download/phpstan.phar (dùng bản MỚI NHẤT như CI — bản cũ bỏ sót lỗi)
php scripts/gen-fixtures.php                # sinh lại ca mẫu dùng chung PHP↔JS (tests/fixtures/pricing.json, geometry.json) khi CỐ Ý đổi công thức
npx playwright test unit                    # so công thức JS (geometry.js, pricing.js) với ca mẫu
UPDATE_GOLDEN=1 php tests/run.php Golden     # dựng lại ảnh mẫu vàng (docs/imposition/*.png, tests/fixtures/golden/) khi CỐ Ý đổi tờ in
cd agent && python3.12 -m venv /tmp/av && /tmp/av/bin/pip install -e '.[dev]' && xvfb-run -a /tmp/av/bin/python -m pytest   # test agent (Linux: bỏ qua DPAPI)
python3 scripts/render-calibration-text.py  # dựng lại khối chữ 5 ngôn ngữ của trang canh chỉnh (sau khi sửa resources/calibration/instructions.json)
bash scripts/vendor-mediapipe.sh            # chép MediaPipe (npm) + tải model (khuôn mặt, điểm mốc, tách nền) vào public/assets/vendor/mediapipe (không commit)
python3 scripts/dev/make-color-fixtures.py  # dựng lại hồ sơ sRGB, ảnh mẫu P3, ảnh mẫu khuôn mặt, phông ghi ngày (xem đầu file)
python3 scripts/dev/build-fonts.py          # dựng lại phông tự host (web: public/assets/fonts + css/fonts.css + caption-*.woff2; máy chủ: resources/fonts/text-*, caption-*) khi CỐ Ý đổi phông
php tests/e2e-i18n.php set cash_enabled=1   # test trình duyệt: đổi cài đặt; "paid" tạo đơn đã trả tiền
bash scripts/build-release.sh               # gói phát hành dist/anh-trong-ngay-<VERSION>.zip
```

CI (`.github/workflows/ci.yml`): test PHP trên PHP 8.1 (không Imagick) / 8.4 (có Imagick) / MySQL 8, PHPStan, khoá dịch, composer audit, npm audit, Playwright, agent Windows (khi có `agent/pyproject.toml`), gói phát hành.

## Cấu trúc

```
public/index.php      router (bảng $routes) + chế độ bảo trì khi CSDL chậm hơn code
src/                  App\…: I18n (5 ngôn ngữ, tiền, ngày), Seo, Contact, Cash, Receipt, TextRender, Orders, Cart, Catalog, Coupons, Pricing, Imposition, Schedule, Payments, Images, Seed, VietQR, Backup, Migrator, Schema, Auth…
                      Catalog = đọc danh mục (bảng sizes = KHỔ, xem D-010); Cart = chuẩn hoá dòng khách gửi + báo giá; Seed = dữ liệu mặc định (D-011)
                      In (giai đoạn 3, docs/IMPOSITION.md): Imposition (ghép khổ) → SheetLayout (toạ độ tờ, phần tràn, vạch cắt, dải nhãn)
                      → PrintFiles (tờ in CSDL, ảnh từng tấm, PDF, xem trước, in lại) → Pdf (bộ ghi PDF); Jobs (hàng đợi cron);
                      Printers (thông số + canh chỉnh mỗi máy); Calibration (trang canh chỉnh, hệ số)
                      Ảnh thẻ (giai đoạn 6): IdPhoto (thông số mẫu, hình học đặt đầu, kiểm tham số, chỉnh lại)
                      Polaroid / collage / sticker (giai đoạn 7): Design (thông số, hình học, kiểm dòng khách gửi), DesignRender (dựng GD),
                      FontCmap (đọc cmap phông → TextRender::missing)
src/Controllers/      Site (trang khách), Api (JSON), Admin, AdminCatalog (sản phẩm & giá, mã giảm giá, mẫu ảnh thẻ), AdminPrint (tờ in, máy in), AdminIdPhoto (xem / chỉnh lại ảnh thẻ), AdminNotify (thông báo), AdminAgent (thiết bị in), AgentApi (API agent)
resources/            tài nguyên không public dùng khi chạy: khối chữ trang canh chỉnh, icc/sRGB.icc, fonts/date-stamp.ttf
public/assets/js/     order.js (ES module) + geometry.js, pricing.js, exif.js, phash.js, icc.js, faces.js (nạp qua import map, D-019); track.js, home.js, pwa.js
                      idgeo.js (hình học ảnh thẻ ↔ App\IdPhoto), idphoto.js (công cụ ảnh thẻ dùng chung khách + admin), admin-idphoto.js
                      designgeo.js (hình học ↔ App\Design), designdraw.js (vẽ xem trước), designs.js (khối trang đặt + giỏ), designer.js (công cụ, nạp khi mở)
public/manifest.webmanifest, public/sw.js   PWA + Web Share Target (POST /chia-se)
src/lang/<mã>.php     từ điển giao diện (khoá "js.*" được gửi sang JavaScript)
views/, views/admin/  giao diện PHP (biến truyền qua View::send)
database/migrations/  NNNN_ten.sql | NNNN_ten.php — nguồn DUY NHẤT của cấu trúc CSDL
database/seed.sql     khổ/khu vực/cài đặt kiểu v1 (0002 nạp khi CSDL trống) — CHỈ dùng cột có từ v1; mặc định mới ở App\Seed
cron/                 cron.php (mỗi lượt), migrate.php, install.php
tests/                run.php (bộ chạy), lib.php, http_lib.php, Unit/, Http/, fixtures/v1/ (schema + dữ liệu mẫu v1)
e2e/                  Playwright
scripts/              cloud-setup.sh, check-i18n.php, build-release.sh
docs/                 SPEC, PROGRESS, DECISIONS, V1-AUDIT, HANDOFF…
```

## Quy ước bắt buộc

- `declare(strict_types=1)`, lớp nhỏ; phần tính toán viết thành **hàm thuần có test** (Pricing, Schedule, Imposition, Geometry…). Tiền là **số nguyên VND**.
- Chạy được trên **PHP 8.1** (không dùng cú pháp 8.2+: readonly class, hằng có kiểu…). Chỉ cần **GD**; Imagick là tuỳ chọn. Không dùng exec/shell_exec trong code chạy trên web.
- **Mọi chuyển trạng thái đơn** đi qua `Orders::transition()` và ghi `order_events` (lượt mã giảm giá đổi theo, `Coupons::onOrderStatus`). Bước kế tiếp: `Orders::nextStatus()`.
- Đơn nhiều dòng: `order_items` (một ảnh nhiều dòng). Khách gửi `lines: [{photo_id, size_id, qty, addons, fit, crop}]`; server luôn qua `Cart::items()` + `Cart::quote()`.
- Chỉnh ảnh từng dòng (giai đoạn 4): tham số `rotate/landscape/filter/border/date` trong `order_items.params` (`Images::params`); hình học dòng `Images::lineGeometry` ↔ `geometry.js lineGeometry` (khung % theo ảnh ĐÃ XOAY, cắt thông minh `smartCrop` theo `order_photos.faces`). Mọi ảnh in / xem trước dựng qua `Images::lineImage()` rồi ghi bằng `Color::writeJpeg()` (nhúng sRGB).
- Màu (giai đoạn 4, D-031): ảnh lưu luôn là sRGB (`Color::toSrgb` khi tải lên nếu có Imagick; không có thì trình duyệt đổi qua canvas — `icc.js`). Test giả lập không Imagick: `Color::$forceNoImagick = true`.
- Tính tiền: `Pricing::quote` (PHP) ↔ `pricing.js`; hình học: `Images` ↔ `geometry.js`. Đổi một bên phải đổi bên kia và chạy `scripts/gen-fixtures.php`.
- Số tờ A4 / công suất: `Imposition::pack()` (hàm thuần, đạt bảng SPEC 8.3) theo **máy in mặc định** (`Printers`).
- File in: đơn sang `paid` → `PrintFiles::enqueue()` → cron `Jobs::run()`. Tạo ngay luôn bọc trong `PrintFiles::withLock()`. Đổi dòng đơn đã ghép thì gọi `PrintFiles::invalidate()`. Tệp in nằm `storage/print/<mã số đơn>/`, xoá cùng ảnh.
- Việc nền mới: thêm loại vào `Jobs::handler()`; bộ xử lý `fn (int $ref, float $deadline): bool` (false = làm tiếp lượt sau).
- **Server luôn tính lại** giá, khung cắt, công suất; không tin số client gửi.
- Ảnh tải lên luôn được **giải mã rồi mã hoá lại**; không lưu file gốc khách gửi.
- Hình học ảnh có nguồn chuẩn ở PHP; JS phải khớp, có test đối chiếu chung `tests/fixtures/geometry.json` (từ giai đoạn 2–4).
- **Mọi chuỗi giao diện** qua `t('khoa')` / `src/lang/*.php` (vi, en, zh, ru, ko — docs/I18N.md). Thêm khoá thì thêm cho mọi file ngôn ngữ (`php scripts/check-i18n.php` phải xanh; script cũng báo khoá dùng trong code mà thiếu ở từ điển).
- Tiền hiển thị: `vnd()` / `I18n::vnd()` ↔ `vnd` trong order.js — luôn `1.500.000 ₫` (NBSP). Ngày giờ: `I18n::date($d, 'daymonth'|'date')`, `I18n::time()` (kèm "giờ Việt Nam" cho ngôn ngữ khác vi) ↔ `fmtDate` trong order.js; mẫu nằm ở khoá `js.fmt_*`. Tên trong CSDL theo ngôn ngữ: `Catalog::name($row)` (cột `names` JSON, thiếu thì en rồi vi).
- Vẽ chữ lên ảnh (biên nhận, chú thích polaroid / collage): `TextRender::draw/wrap/width` (tham số kiểu chữ `$face`) — tự đổi phông cho chữ Trung/Hàn; tiếng Hàn ngắt ở khoảng trắng; ảnh GD → xám cho PDF: `TextRender::grayBytes`.
- Ảnh thẻ (D-043…D-051): mẫu = dòng `sizes` có `product_type = 'id_photo'` + `sizes.spec` (JSON, `IdPhoto::spec`); giá theo **bộ**, `order_items.pieces` = tấm/bộ, số tấm in = `Orders::pieceCount()`, `orders.qty_total` = tổng số tấm. Ảnh: cặp `order_photos` `kind = id_src` (gốc) / `id_out` (đã xử lý, `src_id`, `meta`); dòng giỏ trỏ `id_out` và đúng mẫu. Trình duyệt dựng ảnh đã xử lý; server `IdPhoto::sanitizeMeta` + tính lại cảnh báo hình học. In khít không phóng: `Images::idImage`. Đổi hình học thì sửa `IdPhoto` + `idgeo.js` + `gen-fixtures.php` (khoá `id_photo`). Chuỗi công cụ: khoá `js.id_*`.
- Polaroid / collage / sticker (D-052…D-056): kiểu polaroid = `sizes` `polaroid` + `spec` (`Design::polaroidSpec`); khổ collage / cỡ sticker = `sizes` thường (sticker trên chất liệu 2 = decal); bố cục = bảng `layouts`. Ảnh: `order_photos.kind = 'part'` (upload `kind=part`, `getDraft` trả `parts`). Dòng: `{photo_id, size_id, qty, addons, crop, params}` → `Design::line()` (server kiểm / dựng lại; lỗi `errors.design`), `order_items.params` JSON (polaroid `{caption, font, card}`, sticker `{shape, land}`, collage `{layout, land, gap, radius, bg, caption, font, cells:[{p,c,r}]}`). Mọi ảnh của dòng: `Design::photoIds()`. Dựng: `Images::lineImage(…, $photos)` → `DesignRender`; khổ theo hướng `Images::itemPaper()`. Chú thích: `TextRender` kiểu chữ `sans|serif|hand` (+ CJK tự đổi), `TextRender::missing()` + `POST /api/drafts/{t}/caption-check`. Đổi hình học thì sửa `Design` + `designgeo.js` + `gen-fixtures.php` (khoá `design`). Chuỗi: `js.d_*`. Test: `tests/Unit/DesignTest.php`, `tests/Http/DesignHttpTest.php`, `e2e/design.spec.js`.
- Thông báo (giai đoạn 8, D-057…D-067): `Notify` = hàng đợi + nhật ký (`notifications`, khoá `dedupe`). Sự kiện đơn xếp trong `Orders::transition()` (`Notify::onStatus`), `Notify::forOrder($o, $event, $key)` cho sự kiện khác; cron `scanExpiring`, `run`, `cleanup`. Kênh: `App\Channels\{WebPush, Zns, Sms, Mailer}`, `Telegram::deliverRow`; mỗi driver trả `{ok, retry, error, id}`. Gọi mạng chỉ qua `HttpClient` (test: `HttpClient::$fake`, `$log`; env test không bao giờ gọi mạng). Bí mật: `Settings::secret/setSecret` (`Settings::SECRETS`, `Crypto`). Mẫu tin mặc định: khoá `ntf.<sự kiện>` (+ `_subject`), biến `Notify::VARS`. Test: `enable_channel()` trong `tests/lib.php`, `tests/Unit/NotifyTest.php`, `tests/Http/NotifyHttpTest.php`, `e2e/notify.spec.js`, `php tests/e2e-notify.php enable|order|paid`. Admin tự làm mới: `Admin::ordersData()` + `views/admin/orders_list.php` + `admin-live.js`.
- Agent in (giai đoạn 9, D-068…D-071): server `App\Agents` (ghép nối, token băm, `poll` / `claim` / `report` / `giveBack`, `expireLeases` + `checkOffline` trong cron, cảnh báo qua `ShopAlerts`), API `Controllers\AgentApi` (`/api/agent/*`, Bearer, chỉ HTTPS ngoài dev), admin `Controllers\AdminAgent` + `views/admin/agents.php` + `admin-agents.js`. Tờ đang thuê: `print_sheets.agent_id / lease_until`; `needs_check = 1` = có thể đã in một phần (không phát cho chế độ Tự động). Đổi tay trạng thái tờ (`PrintFiles::setStatus`) bỏ hạn thuê. Test: `tests/Unit/AgentsTest.php`, `tests/Http/AgentHttpTest.php`, `e2e/agent.spec.js` (`php tests/e2e-agent-order.php`).
- Agent Windows (`agent/`, Python 3.12): `atn_agent/engine.py` (bộ máy, test được), `api.py` (urllib, chỉ HTTPS, không theo chuyển hướng), `printing.py` (`GdiBackend` PDFium + pywin32, `DryRunBackend`), `placement.py` (hình học in thuần — khớp `Calibration::apply`), `pdfcal.py`, `secret.py` (DPAPI), `backup.py`, `update.py`, `ui.py` (tkinter), `tray.py` (Shell_NotifyIcon), `selftest.py`. Test: `cd agent && python -m pytest` (server giả `tests/conftest.py::FakeServer`; giao diện chạy khi có màn hình: `xvfb-run -a python -m pytest`). Build .exe chỉ trên Windows (CI): `pyinstaller --noconfirm agent.spec`. Đổi API agent thì sửa cả `FakeServer`.
- Trả tiền mặt (D-039): `Cash` (check thuần, printAfter, releaseDue trong cron, collect, noShow). Đơn `pending_cash` được dựng file in.
- Trang khách mới gọi `View::send` với `'noindex' => true` nếu là trang riêng của khách (đơn, biên nhận); trang công khai thêm vào `Seo::PAGES` để có trong sitemap.
- Bí mật chỉ trong `config.php` (không commit) hoặc settings đã mã hoá. Không log mật khẩu, token, số điện thoại đầy đủ (`Phone::mask`).
- Không TODO trong code; việc còn lại ghi `docs/HANDOFF.md`. Quyết định ghi `docs/DECISIONS.md`.
- Không dùng CDN, Google Fonts hay dịch vụ Google trên trang khách; thư viện JS/model tự host trong `public/assets/vendor` (ghi phiên bản + giấy phép).

## Migration (xem DECISIONS D-001…D-003)

- Thêm file mới `database/migrations/NNNN_ten.sql|php`, số **liên tục** tiếp theo (đánh theo thứ tự merge). **Không sửa** file đã merge — sửa bằng migration mới (admin cảnh báo khi file đã chạy bị sửa).
- File `.sql`: chỉ `CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`, `DROP TABLE IF EXISTS`, `UPDATE`, `DELETE FROM`, `SET`, `CREATE OR REPLACE VIEW`.
- Thêm/xoá cột, index: file `.php` trả về `function (PDO $pdo): void` dùng `App\Schema::addColumnIfMissing / addIndexIfMissing / dropColumnIfExists`. Không dùng `ADD COLUMN IF NOT EXISTS` (MySQL không có).
- Migration dữ liệu nặng: chia lô, chạy trong `memory_limit 384M` / `max_execution_time 300`.
- Mọi migration phải **chạy lại được** (test `MigratorTest` chạy toàn bộ hai lần) và đúng trên dữ liệu mẫu v1 (`tests/fixtures/v1/`).
- Khi CSDL chậm hơn code: khách thấy 503 bảo trì, admin bị dẫn tới `/admin/cap-nhat-csdl` (nút chỉ cho chủ tiệm), webhook SePay vào hàng đợi `storage/webhook-queue/` và cron xử lý sau.

## Test

- Mỗi thay đổi có test: unit cho logic, HTTP cho route (gồm sai token, sai vai trò, tính năng tắt), Playwright cho luồng người dùng.
- `fresh_db()` chạy trước **mỗi** test: xoá dữ liệu mọi bảng (trừ `schema_migrations`), nạp `seed.sql` + `Seed::defaults()`, cố định giờ `2026-12-10 10:00:00`.
- `make_order(['lines' => fn ($photos) => [...]])`, `lines_for($orderId, $sizeId, $qty, $addons)`, `laminate_id()` trong `tests/lib.php`. Test trình duyệt tạo mã giảm giá bằng `php tests/e2e-coupon.php MA kieu gia_tri`.
- Test HTTP: `require_once __DIR__ . '/../http_lib.php'`; `req()`, `http_order()`, `admin_jar($user, $role)` (`'owner'` | `'staff'`), `csrf_of()`.
- Ảnh mẫu vàng: `tests/Unit/GoldenTest.php` (so điểm ảnh có sai số; PDF dựng lại bằng `pdftoppm` nếu có). Test PDF dùng `qpdf --check`, `pdfinfo` khi có (CI cài `poppler-utils qpdf`).
- Test ảnh thẻ: `tests/Unit/IdPhotoTest.php` (`id_preset()`, `id_processed_jpeg()`, `add_id_photo()`, `id_order()`), `tests/Http/IdPhotoHttpTest.php`; trình duyệt `e2e/idphoto.spec.js` (không có model → chế độ chỉnh tay; test tự căn chỉ chạy khi có model, CI có), `php tests/e2e-id-order.php` (đơn ảnh thẻ đã trả tiền), `php tests/e2e-pixel.php <id ảnh> x y`.
- Test file in: `fresh_db()` xoá thư mục `storage/print/*` (mã số đơn bắt đầu lại từ 1). `Jobs::$handlers['loai']` để giả bộ xử lý. Test trình duyệt tạo đơn đã trả tiền: `php tests/e2e-paid-order.php`.
- Test migration dùng CSDL riêng `<CSDL test>_mig` (hàm `mig_pdo()` trong `tests/Unit/MigratorTest.php`).
- Giao diện kiểm ở 5 cỡ màn hình, không tràn ngang (cả tiếng Nga, Trung, Hàn), có trạng thái tải/rỗng/lỗi, dùng được bằng bàn phím, tương phản WCAG AA, không lỗi console.

## Git

- Nhánh riêng mỗi giai đoạn `feat/<giai-doan>`; commit nhỏ, tiếng Anh, Conventional Commits; PR vào `main`, merge **squash** khi CI xanh. Không force-push `main`.
- Cuối mỗi phiên: push hết, cập nhật `docs/PROGRESS.md`, mở PR, chờ CI, merge.

## Lưu ý môi trường sandbox

- Packagist/GitHub API cho Composer bị chặn → PHPStan, `composer audit` chỉ chạy ở CI. npm, PyPI, apt dùng được.
- Không có PHP 8.1 trên Ubuntu 24.04 → CI kiểm PHP 8.1.
- Sandbox có thể khởi động lại giữa chừng: file còn, nhưng MariaDB và tiến trình nền bị tắt.
