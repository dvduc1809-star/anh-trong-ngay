# Bàn giao — Ảnh Trong Ngày

Tài liệu này được bổ sung dần qua từng giai đoạn và hoàn thiện ở giai đoạn 14.

## 1. Anh cần điền

Các mục dưới đây cần thông tin thật của anh. Code đã có chỗ nhập (trong admin hoặc `config.php`); khi chưa điền, web dùng chế độ giả (ghi log) hoặc ẩn tính năng đó.

| Mục | Điền ở đâu | Có từ giai đoạn |
| --- | --- | --- |
| Thông tin CSDL, `base_url`, `app_key` | `config.php` (chép từ `config.example.php`) | v1 |
| Tài khoản nhận tiền: mã BIN ngân hàng, số tài khoản, chủ tài khoản | Admin › Bảng giá & cài đặt › Tài khoản nhận tiền | v1 |
| Khoá webhook SePay | Admin › Tài khoản nhận tiền (tick "Tạo khoá ngẫu nhiên mới") + dán vào SePay | v1 |
| Bot token và chat ID Telegram | Admin › Báo đơn mới qua Telegram | v1 |
| Địa chỉ tiệm, số Zalo, link bản đồ | Admin › Thông tin tiệm | v1 |
| Zalo OA / mẫu tin ZNS, nhà cung cấp SMS, SMTP, khoá VAPID (Web Push) | Admin (giai đoạn 8) | 8 |
| Link đánh giá Google | Admin (giai đoạn 5/8) | 5 |
| Thông số các mẫu ảnh thẻ (kiểm lại theo quy định hiện hành) | Admin › Sản phẩm (giai đoạn 6) | 6 |
| Bản PHP và loại CSDL (MariaDB hay MySQL) của gói hosting AZDIGI | Báo lại để chỉnh CI cho khớp (DECISIONS D-006) | 1 |

## 2. Nên hỏi kế toán / luật sư trước khi mở bán online

(Bổ sung ở giai đoạn 14. Chỉ liệt kê câu hỏi, không kết luận pháp lý.)

## 3. Việc còn lại

- Giai đoạn 1: commit `composer.lock` vào repo (CI đã tạo sẵn thành artifact `composer-lock`; xem `docs/PROGRESS.md`).

## 4. Thứ tự gợi ý khi lên chạy thật

(Bổ sung ở giai đoạn 12–14.)
