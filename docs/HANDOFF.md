# Bàn giao — Ảnh Trong Ngày

Tài liệu này được bổ sung dần qua từng giai đoạn và hoàn thiện ở giai đoạn 14.

## 1. Anh cần điền

Các mục dưới đây cần thông tin thật của anh. Code đã có chỗ nhập (trong admin hoặc `config.php`); khi chưa điền, web dùng chế độ giả (ghi log) hoặc ẩn tính năng đó.

| Mục | Điền ở đâu | Có từ giai đoạn |
| --- | --- | --- |
| Thông tin CSDL, `base_url`, `app_key` | `config.php` (chép từ `config.example.php`) | v1 |
| Tài khoản nhận tiền: mã BIN ngân hàng, số tài khoản, chủ tài khoản | Admin › Cài đặt › Tài khoản nhận tiền | v1 |
| Khoá webhook SePay | Admin › Tài khoản nhận tiền (tick "Tạo khoá ngẫu nhiên mới") + dán vào SePay | v1 |
| Bot token và chat ID Telegram | Admin › Báo đơn mới qua Telegram | v1 |
| Địa chỉ tiệm, số Zalo, link bản đồ | Admin › Thông tin tiệm | v1 |
| Zalo OA / mẫu tin ZNS, nhà cung cấp SMS, SMTP, khoá VAPID (Web Push) | Admin (giai đoạn 8) | 8 |
| Link đánh giá Google | Admin › Cài đặt › Thông tin tiệm | 2 |
| Bảng giá thật: giá từng khổ, bậc giá (mặc định 10×15: từ 20 tấm −10 %, từ 50 tấm −20 %), giá ép plastic, giá vốn và tồn giấy | Admin › Sản phẩm & giá | 2 |
| Công suất thật (tờ A4/ngày), phút chuẩn bị mỗi tờ, ngày nghỉ hằng tuần, ngày Tết / lễ | Admin › Cài đặt › Giờ & công suất, Ngày nghỉ & giờ đặc biệt | 2 |
| Đo lại lề không in được, khe cắt của máy Epson L8050 nếu khác 3 mm / 2 mm | Admin › Cài đặt › Ghép khổ lên A4 | 2 |
| Thông số các mẫu ảnh thẻ (kiểm lại theo quy định hiện hành) | Admin › Sản phẩm (giai đoạn 6) | 6 |
| Bản PHP và loại CSDL (MariaDB hay MySQL) của gói hosting AZDIGI | Báo lại để chỉnh CI cho khớp (DECISIONS D-006) | 1 |

## 2. Nên hỏi kế toán / luật sư trước khi mở bán online

(Bổ sung ở giai đoạn 14. Chỉ liệt kê câu hỏi, không kết luận pháp lý.)

## 3. Việc còn lại

- Thử trên điện thoại Android thật: Chia sẻ ảnh từ thư viện → "Ảnh Trong Ngày" (cần cài web ra màn hình chính trước; trình duyệt test không giả lập được bước chia sẻ của hệ điều hành).
- Cảnh báo ảnh trùng là ước lượng (so dấu vân tay ảnh thu nhỏ): khách luôn tự quyết bỏ hay giữ.

## 4. Thứ tự gợi ý khi lên chạy thật

(Bổ sung ở giai đoạn 12–14.)
