# Tiến độ

Mỗi phiên chat làm một giai đoạn (xem mục 5 của chỉ dẫn project). Phiên mới: đọc file này, `CLAUDE.md`, `docs/DECISIONS.md` rồi làm **giai đoạn chưa xong sớm nhất**.

| GĐ | Nội dung | Trạng thái |
| --- | --- | --- |
| 1 | Nền tảng: import v1, môi trường, test v1 xanh, CI, migration, CLAUDE.md, V1-AUDIT | **Xong** (11/12/2026) |
| 2 | Mô hình đơn mới: danh mục, khổ, chất liệu, tuỳ chọn, đơn nhiều dòng, giá bậc, mã giảm giá, công suất theo tờ | Chưa làm — **làm tiếp theo** |
| 3 | Ghép khổ A4, PDF in, vạch cắt, trang canh chỉnh | Chưa làm |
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
