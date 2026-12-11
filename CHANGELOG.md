# Nhật ký thay đổi

## [Chưa phát hành] — 2.0.0-dev

### Giai đoạn 2 · Mô hình đơn mới
- Một đơn in được nhiều khổ; một ảnh in được nhiều khổ. Chọn nhiều ảnh để đổi khổ, số tấm, ép plastic, in tràn / giữ trọn hàng loạt.
- Giá theo bậc (in nhiều rẻ hơn), gợi ý "thêm N tấm để được giá X"; mã giảm giá (%, số tiền, miễn phí giao; hạn dùng, lượt dùng, lượt theo số điện thoại, chỉ đơn đầu).
- Giỏ ảnh ở bước 2: sửa số tấm, xoá dòng, nhập mã. Giá do máy chủ báo.
- Công suất tính theo tờ A4 sau khi ghép khổ (thuật toán ghép kiểu bàn cắt, đạt bảng 8.3 của SPEC); ngày nghỉ, giờ đặc biệt, nghỉ hằng tuần.
- Trạng thái mới: Cắt & đóng gói, Đang giao.
- Cảnh báo ảnh trùng; đọc ngày chụp; chia sẻ ảnh từ thư viện vào web (Android); "Đơn của tôi"; "In lại đơn này"; chỉ đường và mời đánh giá Google.
- Admin: Sản phẩm & giá, Khuyến mãi; cài đặt công suất theo tờ, ngày đặc biệt, thông số ghép khổ. Ba trang này chỉ chủ tiệm.
- Giới hạn ảnh mỗi đơn: 200.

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
