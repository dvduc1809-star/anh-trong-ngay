# Tiến độ

Mỗi phiên chat làm một giai đoạn (xem mục 5 của chỉ dẫn project). Phiên mới: đọc file này, `CLAUDE.md`, `docs/DECISIONS.md` rồi làm **giai đoạn chưa xong sớm nhất**.

| GĐ | Nội dung | Trạng thái |
| --- | --- | --- |
| 1 | Nền tảng: import v1, môi trường, test v1 xanh, CI, migration, CLAUDE.md, V1-AUDIT | **Xong** (11/12/2026) |
| 2 | Mô hình đơn mới: danh mục, khổ, chất liệu, tuỳ chọn, đơn nhiều dòng, giá bậc, mã giảm giá, công suất theo tờ | **Xong** (11/12/2026) |
| 3 | Ghép khổ A4, PDF in, vạch cắt, trang canh chỉnh | Chưa làm — **làm tiếp theo** (thuật toán ghép đã có từ GĐ 2) |
| 4 | Chất lượng ảnh: màu, cắt thông minh, chỉnh ảnh, xem trước bản in | Chưa làm |
| 5 | 5 ngôn ngữ, font, khách nước ngoài, trả tiền mặt | Chưa làm |
| 6 | Ảnh thẻ | Chưa làm |
| 7 | Polaroid, collage, sticker | Chưa làm |
| 8 | Thông báo khách + Telegram + admin tự làm mới | Chưa làm |
| 9 | Agent in tự động + API agent | Chưa làm |
| 10 | Admin: nhân viên, 2FA, nhật ký, đơn, hàng chờ in, khách, sản phẩm, khuyến mãi, kho, báo cáo, cài đặt | Chưa làm |
| 11 | Bảo mật & hiệu năng | Chưa làm |
| 12 | Vận hành: gói phát hành, cài/cập nhật AZDIGI, cron, sao lưu mã hoá, RUNBOOK | Chưa làm |
| 13 | QA độc lập (không sửa code) | Chưa làm |
| 14 | Sửa lỗi theo QA, hoàn thiện HANDOFF/ADMIN-GUIDE, báo cáo cuối | Chưa làm |

---

## Giai đoạn 2 · Mô hình đơn mới (xong)

### Đã làm
- **CSDL** (migration 0004–0006, `database/seeds/0005_catalog.sql`): `product_types` (5 loại, mới bật "In ảnh"), `media` (giấy ảnh bóng A4, decal A4), `price_tiers` (10×15: từ 20 tấm −10 %, từ 50 tấm −20 %, làm tròn 500đ), `addons` (ép plastic, giá lấy từ cài đặt v1), `coupons`, `order_items`, `special_days`; `sizes` thêm `product`, `names` (5 ngôn ngữ), `media_id`; `orders` thêm `coupon_id/code`, `discount`, `sheets_est`; `order_photos.taken_at`. Đơn v1 được chuyển thành các dòng rồi mới bỏ cột v1 (D-011). `max_photos` 100 → 200; `daily_cap` (tấm) → `daily_cap_sheets` (tờ).
- **Lõi (hàm thuần có test):** `App\Imposition` (ghép guillotine, đạt đủ bảng 8.3, D-014), `App\Pricing` mới (bậc giá, tuỳ chọn thêm, mã giảm giá, miễn phí giao sau giảm — D-013), `App\Coupons` (D-012), `App\Schedule` theo tờ + ngày nghỉ / giờ đặc biệt (D-015), `App\Catalog`.
- **Đơn nhiều dòng:** `Orders::parseItems/quote/submit`, một ảnh in được nhiều khổ (tối đa 6 dòng/ảnh), trạng thái mới `printed` (cắt & đóng gói) và `shipping` (đang giao), `Orders::next()` theo cách nhận. Zip file in, PHIEU-IN.txt, Telegram, trang theo dõi, admin đều theo dòng.
- **Trang đặt in** (`order.js` viết lại thành ES module, D-016): khổ / tràn-giữ trọn / tuỳ chọn thêm áp cho tất cả ảnh hoặc **ảnh đã chọn**; số tấm hàng loạt; nút "Khổ khác" thêm dòng; đổi khổ từng dòng; căn khung riêng cho từng dòng; cảnh báo **ảnh trùng** (D-017); thanh tóm tắt số tấm theo khổ + **gợi ý bậc giá**. Bước 2: **giỏ ảnh** sửa/xoá tại chỗ, **mã giảm giá** báo lý do bằng ngôn ngữ khách, giá do máy chủ báo (`POST /api/drafts/{t}/quote`), khung giờ theo số tờ.
- **Khác:** ngày chụp EXIF (`taken_at`), PWA + Web Share Target (`manifest.webmanifest`, `sw.js`, `/chia-se`), "**Đơn của tôi**" trên trang chủ (localStorage), "**In lại đơn này**" (`POST /api/orders/{t}/reorder`, chép ảnh sang bản nháp mới), chỉ đường và lời mời đánh giá Google trên trang theo dõi, bậc giá trên bảng giá trang chủ, thông báo hôm nay nghỉ / đổi giờ.
- **Admin:** trang **Sản phẩm & giá** (loại, khổ + tên 5 ngôn ngữ + chất liệu + bậc giá, khổ mặc định, tuỳ chọn thêm, chất liệu), trang **Khuyến mãi** (tạo/sửa mã, lượt dùng, doanh thu, tiền đã giảm), Cài đặt thêm: công suất theo tờ, phút mỗi tờ, nghỉ hằng tuần, ngày đặc biệt, thông số ghép khổ (kèm số tấm/tờ từng khổ), link đánh giá. Ba trang này chỉ chủ tiệm (D-018). Danh sách đơn có tab Cắt & đóng gói, Đang giao; cột ảnh ghi số tấm theo khổ + số tờ.
- `composer.lock` đã commit (PHPStan 2.4.0). PHPStan chạy được ngay trong sandbox (xem CLAUDE.md).

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **150 test đạt, 0 lỗi**, 7.360 phép kiểm (gồm toàn bộ test v1 đã chuyển sang mô hình nhiều dòng; mới: OrderItemsTest 16, ImpositionTest 6 (300 tổ hợp ngẫu nhiên: không chồng lấn, trong vùng in, cắt thẳng được, không tệ hơn xếp lưới), CatalogHttpTest 10, PricingTest theo bộ ca chung 20 ca, ScheduleTest +2, MigratorTest kiểm chuyển đơn v1).
- `npm run test:js`: **6 đạt** (tính tiền và hình học khớp PHP qua `tests/fixtures/pricing.json`, `geometry.json`; ảnh trùng; ngày EXIF).
- PHPStan level 6: **không lỗi**. `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 236 khoá.
- `npx playwright test`: **70 đạt**, 5 bỏ qua (chụp màn hình) ở 5 cỡ màn hình — mới: đơn 3 khổ từ JPEG/PNG/HEIC + mã giảm giá + VietQR + webhook (SPEC 19.2), mã sai + gợi ý bậc giá + Đơn của tôi + In lại đơn, ảnh trùng.

### Kết quả CI (GitHub Actions, PR #5) — **xanh toàn bộ**
| Job | Kết quả |
| --- | --- |
| PHP 8.1 · MariaDB 10.11 · không Imagick | đạt |
| PHP 8.4 · MariaDB 10.11 · có Imagick | đạt |
| PHP 8.4 · MySQL 8.0 | đạt |
| PHP 8.5 · MariaDB 10.11 (chạy thử) | đạt |
| PHPStan level 6 · khoá dịch · composer audit · cú pháp PHP 8.1 | đạt |
| Playwright 5 cỡ màn hình · test JS · npm audit | đạt |
| Gói phát hành | đạt |
| Agent Windows | bỏ qua (giai đoạn 9) |

### Trạng thái merge
- PR #5 (`feat/order-model`) **CI xanh nhưng chưa merge**: lệnh merge tự động bị một kiểm tra an toàn chặn. Phiên sau: nếu `main` chưa có giai đoạn 2 (không có `database/migrations/0004_catalog_and_items.sql`), merge PR #5 kiểu squash trước (hoặc anh bấm **Squash and merge** trên GitHub), rồi mới tạo nhánh giai đoạn 3 từ `main`.

### Để lại cho giai đoạn sau
- GĐ 3: PDF, vạch cắt, phần tràn, dải nhãn, trang canh chỉnh, `docs/IMPOSITION.md` + hình; bảng tờ in (trạng thái từng tờ, in lại có lý do) — dùng `App\Imposition::layout()` (đã trả toạ độ mm từng tấm, cờ xoay, tờ không lề).
- GĐ 4: trình chỉnh ảnh (xoay 90°, đổi hướng giấy, lọc, viền, ghi ngày dùng `order_photos.taken_at`), cắt thông minh theo khuôn mặt, xem trước bản in.
- GĐ 5: zh/ru/ko cho giao diện (tên khổ/loại/tuỳ chọn đã có cột 5 ngôn ngữ), `pending_cash`, biên nhận.
- GĐ 10: sửa đơn, hoàn tiền, phân quyền chi tiết, trang tài khoản cho nhân viên, kho (dùng `media.stock`, `addons.consumable`).

### Lưu ý cho phiên sau
- Migration tiếp theo: **0007**. Dữ liệu mặc định mới: thêm file `database/seeds/NNNN_*.sql` (chỉ `INSERT IGNORE` / `UPDATE` có điều kiện) và migration nạp nó; `fresh_db()` trong test tự nạp mọi file trong `database/seeds/`.
- Test kiểu v1 dùng `v1_items()` (tests/lib.php) để giữ nguyên ý nghĩa; test mới gửi thẳng `items`.
- Loại sản phẩm mới chỉ bật được khi thêm mã vào `Catalog::IMPLEMENTED` (và luồng đặt tương ứng).
- JS thuần dùng chung với PHP đặt ở `public/assets/js/lib/` và phải có bộ ca trong `tests/fixtures/*.json` + `tests/js/`.

---

## Giai đoạn 1 · Nền tảng (xong)

### Đã làm
- Import nguyên v1 lên `main` bằng commit `chore: import v1` (1759d60). Không sửa gì.
- Chạy test v1 trên sandbox (chưa sửa code): **98/98 test PHP đạt**; **Playwright 50 đạt, 5 bỏ qua** (chụp màn hình). Không có test đỏ.
- **Migration** (`App\Migrator`, `App\Schema`, `database/migrations/0001–0003`, `cron/migrate.php`, `install.php` chạy migrator). Bỏ `database/schema.sql` (đã thành `0001_baseline.sql`). Xem DECISIONS D-001…D-003.
- **Nút "Cập nhật CSDL"** `/admin/cap-nhat-csdl` (chỉ chủ tiệm). Khi CSDL chậm hơn code: khách thấy 503 bảo trì (vi/en), admin bị dẫn tới trang cập nhật, webhook SePay vào hàng đợi file và cron xử lý sau.
- **Vai trò tài khoản** `admins.role` (owner/staff), `Auth::role()`, `Auth::requireOwner()`, trang 403 cho admin (D-004).
- Sao lưu tự lấy mọi bảng (D-009). Kiểm tra hệ thống thêm Imagick + trạng thái CSDL.
- Sửa nhỏ v1: câu lỗi chung vào từ điển; trang lỗi có lại lề ngang trên điện thoại.
- **CI** `.github/workflows/ci.yml`; `phpstan.neon` (level 6); `scripts/check-i18n.php`; `scripts/cloud-setup.sh`; `scripts/build-release.sh` (bản đầu); `VERSION` = 2.0.0-dev.
- Tài liệu: `CLAUDE.md`, `docs/SPEC.md` (chép nguyên văn), `docs/V1-AUDIT.md`, `docs/DECISIONS.md`, `docs/HANDOFF.md` (khung), `CHANGELOG.md`, README (cài đặt + mục "Cập nhật lên bản mới").

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **116 test đạt, 0 lỗi**, 884 phép kiểm (98 test v1 + 18 test mới: migration, hàng đợi webhook, trang Cập nhật CSDL theo vai trò).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 183 khoá.
- `npx playwright test`: **55 đạt**, 5 bỏ qua (chụp màn hình) — gồm test mới `e2e/migrate.spec.js` ở 5 cỡ màn hình.
- CI trên GitHub: xem mục "Kết quả CI" bên dưới.

### Kết quả CI (GitHub Actions, PR #1, commit 74ccb47) — **xanh toàn bộ**
| Job | Kết quả |
| --- | --- |
| PHP 8.1 · MariaDB 10.11 · không Imagick | đạt (116 test) |
| PHP 8.4 · MariaDB 10.11 · có Imagick | đạt |
| PHP 8.4 · MySQL 8.0 | đạt |
| PHP 8.5 · MariaDB 10.11 (chạy thử, không chặn merge) | đạt |
| PHPStan level 6 · khoá dịch · composer audit · cú pháp PHP 8.1 | đạt |
| Playwright 5 cỡ màn hình · npm audit | đạt |
| Gói phát hành (kiểm không có file dev/bí mật) | đạt |
| Agent Windows | bỏ qua (chưa có `agent/`, giai đoạn 9) |

Lần chạy CI đầu đỏ ở hai chỗ, đã sửa: (1) test EXIF của v1 cần Python Pillow để tạo ảnh lúc chạy → thay bằng 8 ảnh mẫu `tests/fixtures/exif/` và kiểm đủ 8 hướng; (2) PHPStan báo 4 lỗi nhỏ trong code v1 (`Db::tx`, `Auth`, `index.php`) → đã sửa/ghi chú.

### Lưu ý cho phiên sau
- Sandbox: `bash scripts/cloud-setup.sh` dựng lại môi trường. Sandbox khởi động lại thì chạy `service mariadb start`.
- **Composer/Packagist bị chặn** trong sandbox → PHPStan và `composer audit` chỉ chạy ở CI (D-007). Viết code PHP 8.1; CI kiểm cú pháp 8.1 và PHPStan `phpVersion 80100`.
- Migration mới: số tiếp theo là **0004**. Cột/index thêm bằng `.php` + `App\Schema`. Test `MigratorTest` chạy toàn bộ migration hai lần và trên dữ liệu mẫu v1 (`tests/fixtures/v1/`) — giai đoạn 2 nên thêm kiểm tra chuyển đơn v1 (một khổ) sang mô hình nhiều dòng vào đúng test này.
- Test HTTP dùng `tests/http_lib.php` (`admin_jar($user, $role)`). Test Playwright mới dùng `e2e/helpers.js`.
- Từ điển: thêm khoá phải thêm cho mọi file `src/lang/*.php`.
- ~~Chưa commit được `composer.lock`~~ — đã commit ở giai đoạn 2.
