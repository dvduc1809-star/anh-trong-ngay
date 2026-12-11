# Tiến độ

Mỗi phiên chat làm một giai đoạn (xem mục 5 của chỉ dẫn project). Phiên mới: đọc file này, `CLAUDE.md`, `docs/DECISIONS.md` rồi làm **giai đoạn chưa xong sớm nhất**.

| GĐ | Nội dung | Trạng thái |
| --- | --- | --- |
| 1 | Nền tảng: import v1, môi trường, test v1 xanh, CI, migration, CLAUDE.md, V1-AUDIT | **Xong** (11/12/2026) |
| 2 | Mô hình đơn mới: danh mục, khổ, chất liệu, tuỳ chọn, đơn nhiều dòng, giá bậc, mã giảm giá, công suất theo tờ | **Xong** (11/12/2026) |
| 3 | Ghép khổ A4, PDF in, vạch cắt, trang canh chỉnh | Chưa làm — **làm tiếp theo** |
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
- **CSDL** (migration 0004–0006, dữ liệu mặc định `database/seeds/0006_catalog.sql`): loại sản phẩm, khổ (bảng `sizes` mở rộng: loại, tên 5 ngôn ngữ, chất liệu), chất liệu, tuỳ chọn thêm (ép plastic), giá theo bậc (seed 10×15: từ 20 tấm −10%, từ 50 tấm −20%, làm tròn 500 ₫), mã giảm giá, dòng đơn `order_items`, khoản thu thêm/hoàn `order_adjustments`, ngày nghỉ/giờ đặc biệt. Đơn v1 được chuyển thành dòng (test trên dữ liệu mẫu v1). Giới hạn ảnh mặc định 200.
- **Lớp mới:** `Catalog`, `Coupons`, `Imposition` (ghép khổ guillotine, đạt đủ bảng 8.3), `Pricing::compute` (thứ tự SPEC 1.7), `Schedule` (công suất theo tờ, giờ chuẩn bị theo tờ, ngày nghỉ, thứ nghỉ).
- **Đơn nhiều dòng:** một ảnh nhiều khổ; trạng thái mới `printed`, `shipping`, `pending_cash` (luồng tiền mặt dùng ở giai đoạn 5); chủ tiệm sửa dòng trước khi in, khoản thu thêm (VietQR mới, webhook tự khớp) / cần hoàn, ghi nhận hoàn tiền.
- **Trang đặt:** nhãn khổ trên từng ảnh + cửa sổ "Khổ & số tấm", chọn nhiều ảnh → áp dụng, thanh tóm tắt theo khổ, gợi ý bậc giá, giỏ ở bước 2 (sửa/xoá), mã giảm giá, thông báo ngày nghỉ/giờ đặc biệt. `calc.js` dùng chung phép tính (đối chiếu với PHP bằng bộ ca mẫu).
- **Trang theo dõi:** liệt kê các dòng, tạm tính/giảm giá/phí giao, khoản cần chuyển thêm kèm QR.
- **Admin:** trang **Sản phẩm & giá** (loại, khổ, bậc giá, tên 5 ngôn ngữ, khổ mặc định, chất liệu, tuỳ chọn), **Khuyến mãi** (tạo/sửa/tắt mã, lượt dùng, doanh thu), chi tiết đơn theo dòng (sửa dòng, thu thêm, hoàn tiền), danh sách đơn có tóm tắt + số tờ, tab mới; Cài đặt: công suất theo tờ, phút mỗi tờ, ảnh tối đa, thứ nghỉ, ngày nghỉ/giờ đặc biệt. Zip file in theo dòng, PHIEU-IN.txt theo dòng.
- Quyết định: DECISIONS D-010 … D-018.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **150 test đạt, 0 lỗi**, 10.006 phép kiểm (gồm test v1 đã sửa theo mô hình mới; mới: Imposition, Coupons, Pricing bảng ca, đối chiếu PHP↔JS, đơn nhiều dòng, sửa đơn/thu thêm/hoàn tiền, migration v1 → dòng, HTTP phân quyền chủ tiệm/nhân viên/khách, thử mã có rate limit).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 234 khoá.
- `npx playwright test`: **80 đạt**, 5 bỏ qua (chụp màn hình) ở 5 cỡ màn hình — gồm luồng SPEC 19.2 (3 khổ từ JPEG/PNG/HEIC + mã giảm giá + VietQR + webhook → đã nhận tiền).

### Kết quả CI (GitHub Actions, PR #6) — **xanh toàn bộ**
PHP 8.1 / 8.4 + Imagick / 8.4 + MySQL 8 / 8.5, PHPStan level 6 + khoá dịch + audit, Playwright 5 cỡ màn hình, gói phát hành: đạt.

### Trạng thái PR
- **PR #6 chưa merge**: CI xanh nhưng lệnh merge tự động bị chặn bởi kiểm tra an toàn của phiên làm việc (không phải lỗi code). Phiên sau: nếu PR #6 vẫn mở thì merge (squash) trước; nếu vẫn không merge được thì tạo nhánh giai đoạn 3 từ `feat/stage2-order-model` và mở PR nối tiếp.

### Việc của SPEC 1–3 chuyển sang giai đoạn sau (ghi rõ để không sót)
- SPEC 2 "mỗi tờ in có trạng thái riêng, in lại dòng/tờ có lý do, hao hụt" → **giai đoạn 3** (bảng tờ in khi dựng PDF).
- SPEC 3.1 cảnh báo ảnh trùng (hash cảm nhận), PWA Web Share Target, đọc ngày chụp EXIF → **giai đoạn 4** (xử lý ảnh trong trình duyệt). Giới hạn 200 ảnh đã làm.
- SPEC 3.3 xoay, đổi hướng giấy, lọc, viền, ghi ngày, cắt thông minh; SPEC 3.4 xem trước bản in → **giai đoạn 4** (cột tham số dựng sẽ thêm vào `order_items` bằng migration mới).
- SPEC 3.7 ứng dụng liên lạc/email/kênh thông báo; 3.8 tiền mặt + biên nhận; 3.9 timeline 5 ngôn ngữ → **giai đoạn 5**; 3.9 Web Push, "In lại đơn này", "Đơn của tôi", link đánh giá → **giai đoạn 8**.
- Kho vật tư tự trừ (cột `consumable` của tuỳ chọn, tồn kho chất liệu đã có) → **giai đoạn 10**.

### Lưu ý cho phiên sau (giai đoạn 3)
- Dùng lại `App\Imposition::pack()` (trả về toạ độ mm từ góc vùng xếp ảnh, cờ `rot`, `oversize`). Thông số đọc từ `Settings::imposition()` (cài đặt `imp_*`, chưa có ô nhập trong admin).
- `Orders::items()` trả dòng kèm `file`, `w_px`, `h_px` của ảnh; `Images::renderItem()` dựng tệp in một dòng. Mỗi dòng có `media_id` để ghép theo chất liệu.
- Migration tiếp theo: **0007**. Seed mới (nếu có) đặt trong `database/seeds/` và nạp từ migration cùng số.
- Bộ ca mẫu PHP↔JS: sửa công thức thì chạy `php scripts/make-fixtures.php` rồi commit.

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
- **Chưa commit được `composer.lock`**: CI tạo và lưu thành artifact `composer-lock`, nhưng sandbox không tải được artifact (tên miền `*.blob.core.windows.net` chưa được phép). Không chặn việc gì vì PHPStan chỉ là công cụ dev. Khi có thể: tải artifact `composer-lock` của lần chạy CI mới nhất trên `main` và commit vào gốc repo.
