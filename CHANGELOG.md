# Nhật ký thay đổi

## [Chưa phát hành] — 2.0.0-dev

### Giai đoạn 1 · Nền tảng
- Hệ thống cập nhật CSDL (migration): `database/migrations/`, bảng `schema_migrations`, `php cron/migrate.php`, nút **Cập nhật CSDL** trong admin (chỉ chủ tiệm). CSDL v1 có sẵn nâng cấp được, giữ nguyên dữ liệu.
- Khi vừa tải code mới mà chưa cập nhật CSDL: trang khách báo bảo trì, tin báo tiền về từ SePay được giữ lại và xử lý sau.
- Tài khoản quản lý có vai trò (chủ tiệm / nhân viên), làm nền cho quản lý nhân viên ở giai đoạn 10.
- Sao lưu tự gồm mọi bảng mới.
- Kiểm tra hệ thống: thêm dòng Imagick và trạng thái cấu trúc CSDL.
- CI GitHub Actions, PHPStan level 6, kiểm khoá dịch, gói phát hành `scripts/build-release.sh`.
- Tài liệu: `CLAUDE.md`, `docs/SPEC.md`, `docs/V1-AUDIT.md`, `docs/DECISIONS.md`, `docs/PROGRESS.md`, `docs/HANDOFF.md`.

## 1.0 — v1
Bản gốc (commit `chore: import v1`).
