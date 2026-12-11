# Nhật ký thay đổi

## [Chưa phát hành] — 2.0.0-dev

### Giai đoạn 2 · Mô hình đơn mới
- Danh mục sản phẩm: loại (In ảnh; Ảnh thẻ, Polaroid, Ghép ảnh, Sticker có ở bản sau), khổ có tên 5 ngôn ngữ và chất liệu mặc định, chất liệu (giấy ảnh bóng A4, decal A4), tuỳ chọn thêm (ép plastic), **giá theo bậc** (10×15: từ 20 tấm 4.500, từ 50 tấm 4.000). Trang admin **Sản phẩm & giá** (chỉ chủ tiệm).
- **Mã giảm giá** (giảm %, giảm tiền, miễn phí giao; đơn tối thiểu, giới hạn loại/khổ, thời hạn, tổng lượt, lượt mỗi số điện thoại, chỉ đơn đầu). Trang admin **Mã giảm giá** có lượt dùng và doanh thu mang lại. Chống dò mã.
- **Đơn nhiều dòng**: mỗi ảnh in được nhiều khổ, mỗi dòng có khổ, số tấm, chế độ in, tuỳ chọn, khung cắt riêng. Đơn v1 tự chuyển sang dạng mới.
- Trang đặt in: chọn nhiều ảnh để áp khổ / số tấm / chế độ / ép plastic, thêm khổ khác cho cùng ảnh, thanh tóm tắt số tấm theo khổ và gợi ý bậc giá, cảnh báo ảnh trùng, đọc ngày chụp, giỏ hàng sửa được ngay tại bảng, ô mã giảm giá. Tối đa 200 ảnh mỗi đơn.
- **Công suất theo tờ A4** bằng thuật toán ghép khổ (đạt bảng SPEC 8.3), thời gian chuẩn bị theo số tờ, **ngày nghỉ và giờ đặc biệt** (trang chủ báo khi hôm nay nghỉ / đổi giờ).
- Trạng thái mới: đã in (chờ cắt), đang giao, chờ trả tiền mặt. Chủ tiệm **sửa đơn** trước khi in (khách trả thêm qua VietQR trên trang theo dõi), **ghi nhận hoàn tiền**.
- Trang theo dõi đơn: liệt kê từng dòng, nút chỉ đường, **In lại đơn này**, lời mời đánh giá; trang chủ có **Đơn của tôi** trên máy. PWA: cài như ứng dụng, chia sẻ ảnh từ thư viện Android vào thẳng đơn.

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
