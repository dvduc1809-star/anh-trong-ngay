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

### Đã làm (SPEC 1, 2, 3 — trừ phần thuộc giai đoạn khác)
- Migration 0004 (bảng mới), 0005 (cột mới + `Seed::defaults`), 0006 (chuyển đơn v1 sang `order_items`, bỏ cột cũ). Đúng trên dữ liệu mẫu v1, chạy lại được.
- `Catalog`, `Pricing` (giá bậc, tuỳ chọn thêm, mã giảm giá, miễn phí giao sau giảm), `Coupons` (kiểm hạn, lượt, giữ/trả lượt, chống dò mã), `Cart`, `Imposition` (ghép khổ guillotine, đạt bảng 8.3, ≤ lưới đơn giản), `Schedule` theo tờ A4 + ngày nghỉ/giờ đặc biệt.
- Đơn nhiều dòng; trạng thái `printed`, `shipping`, `pending_cash`; sửa đơn (chủ tiệm) + thu thêm qua VietQR + ghi hoàn tiền; "In lại đơn này"; "Đơn của tôi"; PWA + Web Share Target; ngày chụp EXIF (trình duyệt + server).
- Trang đặt in viết lại thành ES module: nhiều khổ mỗi ảnh, chọn nhiều ảnh, gợi ý bậc giá, cảnh báo ảnh trùng, giỏ hàng sửa tại bảng, ô mã giảm giá.
- Admin: trang Sản phẩm & giá, Mã giảm giá (chỉ chủ tiệm), sửa đơn, hoàn tiền, tab/trạng thái mới, ngày nghỉ, công suất theo tờ, link đánh giá.
- Tài liệu: DECISIONS D-010…D-021, CHANGELOG, HANDOFF, CLAUDE.md.

### Kết quả test (sandbox)
- `php tests/run.php`: **161 test đạt, 0 lỗi** (10.519 phép kiểm).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 249 khoá.
- `npx playwright test`: **89 đạt**, 21 bỏ qua (chụp màn hình; test chạy một lần) ở 5 cỡ màn hình — gồm `e2e/order-model.spec.js` (SPEC 19.2: đơn 3 khổ JPEG/PNG/HEIC + mã giảm giá + VietQR + webhook ở 375 px) và `e2e/unit.spec.js` (JS khớp PHP qua ca mẫu chung).
- PHPStan 2.1.17 tại chỗ (tải phar): mã mới không lỗi.
- CI GitHub Actions (PR #2, commit db23928): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL, PHPStan, khoá dịch, audit, Playwright 5 cỡ màn hình, gói phát hành.
- **PR #2 chưa merge**: lệnh merge tự động bị chặn bởi bước kiểm tra an toàn của phiên làm việc. Chủ dự án merge tay (Squash and merge) trên GitHub. Phiên sau: nếu `main` chưa có giai đoạn 2 thì tạo nhánh giai đoạn 3 từ `feat/stage-2-order-model` và mở PR vào nhánh đó.
- Đã commit `composer.lock` (PHPStan 2.4.0) — việc dở của giai đoạn 1 xong.

### Lưu ý cho phiên sau
- Migration tiếp theo: **0007**.
- Giai đoạn 3 dùng `Imposition::pack()` (toạ độ mm tính từ góc trên trái VÙNG IN; tấm `full` = in không lề cả tờ) để dựng PDF, vạch cắt, phần tràn, dải nhãn; viết `docs/IMPOSITION.md` có hình PNG sinh từ test. Bảng tờ in (trạng thái từng tờ, in lại có lý do) cũng làm ở giai đoạn 3.
- Phông chữ mono lấy từ Google Fonts (như v1) nên dấu tiếng Việt hiển thị sai khi bị chặn — giai đoạn 5 tự host phông.
- Ô chọn khổ trong hộp thoại dùng nhãn `"<tên> · <giá>"` (test e2e chọn theo nhãn này).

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
