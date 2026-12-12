# Bàn giao — Ảnh Trong Ngày

Tài liệu này được bổ sung dần qua từng giai đoạn và hoàn thiện ở giai đoạn 14.

## 1. Anh cần điền

Các mục dưới đây cần thông tin thật của anh. Code đã có chỗ nhập (trong admin hoặc `config.php`); khi chưa điền, web dùng chế độ giả (ghi log) hoặc ẩn tính năng đó.

| Mục | Điền ở đâu | Có từ giai đoạn |
| --- | --- | --- |
| Thông tin CSDL, `base_url`, `app_key` | `config.php` (chép từ `config.example.php`) | v1 |
| Tài khoản nhận tiền: mã BIN ngân hàng, số tài khoản, chủ tài khoản | Admin › Cài đặt › Tài khoản nhận tiền | v1 |
| Khoá webhook SePay | Admin › Tài khoản nhận tiền (tick "Tạo khoá ngẫu nhiên mới") + dán vào SePay | v1 |
| Bot token và **các** chat ID Telegram (chủ tiệm, nhân viên, nhóm — mỗi dòng một ID; nhớ nhắn /start cho bot hoặc thêm bot vào nhóm) | Admin › Thông báo › Telegram cho tiệm (nút "Gửi tin thử") | v1, 8 |
| Địa chỉ tiệm, số Zalo, link bản đồ | Admin › Thông tin tiệm | v1 |
| **Web Push** (miễn phí): bấm "Tạo khoá", nhập email liên hệ, tick bật, bấm "Gửi thử tới trình duyệt này" | Admin › Thông báo › Web Push | 8 |
| **Zalo ZNS**: Zalo OA đã xác thực, App ID + Secret key của ứng dụng Zalo liên kết OA, access token + refresh token OA, **template ID đã được Zalo duyệt cho từng sự kiện** và tên tham số của mẫu (`ten_tham_so={bien}`), nạp tiền ZNS | Admin › Thông báo › Zalo ZNS | 8 |
| **SMS**: tài khoản eSMS.vn (API key, Secret key), brandname đã đăng ký và **mẫu tin CSKH đã đăng ký với nhà mạng** — sửa "Mẫu tin cho khách" cho khớp từng chữ; hoặc địa chỉ API của nhà cung cấp khác | Admin › Thông báo › SMS (thử ở chế độ Sandbox trước) | 8 |
| **Email**: máy chủ SMTP, cổng, kiểu bảo mật, tài khoản / mật khẩu, email + tên người gửi (nên dùng hộp thư cùng tên miền web, cài SPF/DKIM để thư không vào spam) | Admin › Thông báo › Email | 8 |
| Giờ im lặng (mặc định 22:00–07:00) và đọc lại 9 mẫu tin cho khách ở 5 ngôn ngữ | Admin › Thông báo | 8 |
| Link đánh giá Google (hiện cho khách sau khi nhận ảnh) | Admin › Cài đặt › Thông tin tiệm › Link đánh giá | 2 |
| Giá vốn mỗi tờ, tồn kho, ngưỡng cảnh báo của từng chất liệu | Admin › Sản phẩm & giá › Chất liệu | 2 |
| Giá theo bậc cho các khổ khác 10×15 (nếu muốn) | Admin › Sản phẩm & giá › Khổ & giá | 2 |
| Ngày nghỉ, giờ lễ Tết | Admin › Cài đặt › Ngày nghỉ & giờ đặc biệt | 2 |
| Công suất mỗi ngày theo **tờ A4** (bản mới tự đổi từ số tấm của v1 ÷ 3) và số phút chuẩn bị mỗi tờ | Admin › Cài đặt › Giờ & công suất | 2 |
| Thông số máy in (lề, khe cắt, phần tràn) nếu khác mặc định Epson L8050, bật/tắt in không lề | Admin › Máy in | 3 |
| **Canh chỉnh máy in**: tải trang canh chỉnh, in thường 100%, đo A, B, C, D bằng thước, nhập vào | Admin › Máy in › Canh chỉnh | 3 |
| Lệnh cron chạy **mỗi phút** nếu hosting cho phép (hàng đợi tạo file in làm ~50 giây mỗi lượt) | cPanel › Cron Jobs | 3 |
| **Thông số 9 mẫu ảnh thẻ** (kích thước, tỉ lệ đầu, khoảng đỉnh đầu, màu nền, số tấm/bộ) — kiểm lại theo quy định hiện hành của từng cơ quan / lãnh sự rồi tick "Đã kiểm tra thông số" | Admin › Sản phẩm & giá › Mẫu ảnh thẻ | 6 |
| **Giá mỗi bộ ảnh thẻ** (mặc định chỉ là giá tạm: 30.000–60.000 ₫) | Admin › Sản phẩm & giá › Mẫu ảnh thẻ | 6 |
| Số ngày giữ ảnh thẻ sau khi đơn xong (mặc định 3) | Admin › Cài đặt › Chất lượng ảnh | 6 |
| **Giá polaroid, collage, sticker** (mặc định chỉ là giá tạm, DECISIONS D-056) và có cho ép plastic các loại này không | Admin › Sản phẩm & giá › Kiểu polaroid / Khổ & giá / Tuỳ chọn thêm | 7 |
| Kích thước viền / cỡ chữ của 2 kiểu polaroid nếu anh dùng giấy hoặc mẫu khác; bố cục collage, hình dạng sticker muốn bán | Admin › Sản phẩm & giá | 7 |
| **Trả tiền mặt khi nhận** (mặc định TẮT): bật/tắt, tổng đơn tối đa, in ngay hay chỉ in trước giờ hẹn X phút, số giờ chờ trước khi được bấm "Không tới nhận" | Admin › Cài đặt › Trả tiền mặt (chỉ chủ tiệm) | 5 |
| Điện thoại tiệm (hiện trên biên nhận và dữ liệu Google) | Admin › Cài đặt › Thông tin tiệm | 5 |
| Tên khu vực giao bằng 4 ngôn ngữ (đã điền sẵn cho 3 khu vực mặc định; khu vực mới cần điền) | Admin › Cài đặt › Phí giao › "Tên ở 4 ngôn ngữ khác" | 5 |
| **Nhờ người bản xứ đọc lại bản dịch** Trung / Nga / Hàn / Anh (danh sách ưu tiên trong `docs/I18N.md`) | Sửa trong `src/lang/<mã>.php` | 5 |
| **Rà trang Chính sách quyền riêng tư** (bản nháp 5 ngôn ngữ, khoá `legal.*`) với người có chuyên môn | `src/lang/*.php` | 5 |
| **Agent in tự động**: driver Epson, **hai máy in Windows** (preset thường + không lề), tạo thiết bị + ghép nối, chọn máy in trong Cài đặt của agent, tự chạy cùng Windows | Máy Windows ở quầy + Quản lý › Thiết bị in — làm theo `docs/AGENT.md` | 9 |
| **Thời hạn thuê một tờ** của agent (mặc định 10 phút) nếu máy in của anh in chậm hơn | Cài đặt `agent_lease_min` (sửa trong CSDL; giao diện ở giai đoạn 10) | 9 |
| Thư mục lưu bản sao lưu trên máy Windows (nên là ổ khác hoặc thư mục đồng bộ đám mây) | Agent › Cài đặt… | 9 |
| Bản PHP và loại CSDL (MariaDB hay MySQL) của gói hosting AZDIGI | Báo lại để chỉnh CI cho khớp (DECISIONS D-006) | 1 |

## 2. Nên hỏi kế toán / luật sư trước khi mở bán online

(Bổ sung ở giai đoạn 14. Chỉ liệt kê câu hỏi, không kết luận pháp lý.)

- Biên nhận ghi "Biên nhận, không phải hoá đơn GTGT" có đủ cho khách lẻ không; khi nào tiệm bắt buộc xuất hoá đơn điện tử, cho khách nước ngoài thì sao?
- Nhận tiền mặt và chuyển khoản cùng lúc: cách ghi sổ, đối chiếu doanh thu.
- Nội dung trang Chính sách quyền riêng tư (thời gian giữ ảnh, chia sẻ với ngân hàng/dịch vụ nhắn tin) đã đủ theo quy định bảo vệ dữ liệu cá nhân hiện hành chưa.

## 3. Việc còn lại

- Giai đoạn 2: ảnh HEIC chia sẻ thẳng từ thư viện ảnh (PWA, Android) bị bỏ qua vì server không đọc HEIC; khách chọn ảnh trong trang vẫn dùng HEIC bình thường (chuyển đổi trong trình duyệt).
- Giai đoạn 3: cần thử trên máy in thật — in một đơn mẫu, đo các tấm bằng thước (sai lệch ≤ 0,5 mm sau canh chỉnh), cắt theo vạch cắt; kiểm preset không lề cho khổ A4 (đã đưa vào docs/AGENT-TEST.md).
- Giai đoạn 3: hệ số canh chỉnh đã lưu nhưng chỉ có tác dụng khi in bằng agent (giai đoạn 9); in tay từ PDF thì in "Thực tế / 100%", không co giãn.
- Giai đoạn 3: dải nhãn tờ in ghi chữ không dấu (DECISIONS D-024).
- Giai đoạn 4: cắt thông minh chỉ chạy khi có model khuôn mặt — gói phát hành dựng ở GitHub Actions đã có sẵn; nếu tự dựng gói trên máy không vào được storage.googleapis.com thì cắt thông minh tự tắt (Kiểm tra hệ thống báo "thiếu model").
- Giai đoạn 4: nên in thử ảnh mẫu `tests/fixtures/color/p3.jpg` trên Epson L8050 để so màu với màn hình (máy in dùng hồ sơ màu của driver; web chỉ bảo đảm file in là sRGB).
- Giai đoạn 5: biên nhận PDF chỉ có chữ Hán giản thể thông dụng (GB2312) — tên khách viết chữ phồn thể hiếm có thể hiện ô trống trên PDF (trang biên nhận HTML vẫn đúng). Xem DECISIONS D-038.
- Giai đoạn 5: mô tả loại sản phẩm (5 ngôn ngữ) chưa sửa được trong admin — sửa ở `src/Seed.php` hoặc cột `product_types.descs`; trang Sản phẩm của admin làm ở giai đoạn 10.
- Giai đoạn 5: trang Cài đặt (trừ khối Trả tiền mặt) vẫn mở cho nhân viên như v1; phân quyền đầy đủ theo vai trò làm ở giai đoạn 10.
- Giai đoạn 5: ô chọn kênh nhận thông báo — đã làm ở giai đoạn 8.
- Giai đoạn 6: **in thử bộ ảnh thẻ** trên Epson L8050 và đo bằng thước (vd 3×4 phải đúng 30×40 mm, đầu đúng tỉ lệ mẫu) — đã đưa vào docs/AGENT-TEST.md. Nên thử công cụ ảnh thẻ trên vài điện thoại tầm trung (Android, iPhone): lần đầu tải ~13 MB (WASM + 2 model).
- Giai đoạn 6: đỉnh đầu được ước lượng bằng mặt nạ tách nền (tóc bồng / búi cao có thể làm đỉnh đầu cao hơn quy định của một số cơ quan — khách và chủ tiệm chỉnh tay được). Viền tóc mảnh trên nền rối có thể còn sót nền cũ: khuyên khách chụp trước nền trơn (đã có trong lời nhắc).
- Giai đoạn 6: ảnh thẻ do trình duyệt dựng (DECISIONS D-044); máy chủ không dựng lại được từ ảnh gốc nếu không có trình duyệt — chủ tiệm sửa bằng công cụ trong admin.
- Giai đoạn 7: **in thử** một tờ polaroid (đo vùng ảnh 79×79 mm, cắt theo vạch), một tờ collage và một tờ **sticker trên decal** (cắt theo đường xám bằng kéo; nếu đường cắt quá mờ / quá đậm trên decal của anh thì báo lại để chỉnh `Design::CUT_COLOR`) — đã đưa vào docs/AGENT-TEST.md.
- Giai đoạn 7: chủ tiệm chưa mở lại được công cụ polaroid / collage / sticker trong admin để sửa thay khách (chỉ sửa số lượng, tuỳ chọn thêm); muốn đổi ảnh / chú thích thì nhờ khách đặt lại hoặc dùng "In lại đơn này". Khung chỉnh trên trình duyệt là xem trước gần đúng (chữ Trung/Hàn dùng phông của máy khách); bản in đúng xem bằng "Xem bản in".
- Giai đoạn 7: chú thích chỉ dùng Hán giản thể thông dụng (GB2312) và Hangul — chữ ngoài bộ phông bị báo "không in được" ngay khi gõ (khách đổi chữ khác).
- Giai đoạn 8: driver **Zalo ZNS, eSMS, SMTP chưa thử với tài khoản thật** (chỉ test với HTTP giả / máy chủ SMTP giả theo tài liệu công khai). Khi có tài khoản: bấm "Gửi thử" từng kênh, xem cột lỗi trong Nhật ký gửi. Nếu Zalo đổi địa chỉ API (đang chuyển sang Zalo Cloud / ZBS) thì sửa "Địa chỉ API gửi tin" trong admin.
- Giai đoạn 8: **thử Web Push trên điện thoại thật**: Android Chrome (bật ở trang đơn), iPhone iOS ≥ 16.4 (Chia sẻ › Thêm vào MH chính › mở từ biểu tượng › Bật thông báo). Web phải chạy HTTPS.
- Giai đoạn 8: cảnh báo Telegram "agent mất kết nối > 10 phút" — đã làm ở giai đoạn 9; "chất liệu sắp hết" ở giai đoạn 10 (kho).
- Giai đoạn 8: tin "đã nhận tiền" gửi ngay sau khi trả trang chỉ khi hosting chạy PHP-FPM hoặc LiteSpeed; nếu không, tin đi ở lượt cron kế tiếp (nên đặt cron **mỗi phút**).

- Giai đoạn 9: **thử agent trên máy in thật** theo `docs/AGENT-TEST.md` (canh chỉnh, đo từng loại sản phẩm, hết giấy, tắt máy in, mất điện giữa chừng, đổi giấy decal, mất mạng, thu hồi, sao lưu, cập nhật). Mới thử được trong CI với máy in giả và "Microsoft Print to PDF".
- Giai đoạn 9: tệp `AnhTrongNgayAgent.exe` **chưa ký số** (Authenticode) — Windows SmartScreen sẽ hỏi lần đầu. Muốn bỏ cảnh báo cần mua chứng chỉ ký mã và thêm bước ký vào CI.
- Giai đoạn 9: nhiều máy in USB không báo "offline" qua spooler Windows khi tắt nguồn — agent khi đó chờ tối đa 8 phút rồi báo lỗi (D-070). Ghi lại hành vi thật của L8050 khi thử.
- Giai đoạn 9: bản sao lưu agent tải về **chưa mã hoá** (mã hoá làm ở giai đoạn 12) — để thư mục sao lưu trên máy có mật khẩu Windows.
- Giai đoạn 9: màn hình **Hàng chờ in** (nhóm theo chất liệu, gửi tờ cho agent / tải về in tay) và trang sửa `agent_lease_min` làm ở giai đoạn 10.

## 4. Thứ tự gợi ý khi lên chạy thật

(Bổ sung ở giai đoạn 12–14.)
