# Nhật ký thay đổi

## [Chưa phát hành] — 2.0.0-dev

### Giai đoạn 9 · Agent in tự động (Windows)
- **Agent in tự động** (`AnhTrongNgayAgent.exe`, Windows 10/11): hỏi web mỗi 10 giây, nhận tờ in A4 của đơn đã thanh toán, in **đúng kích thước thật** (áp số đo canh chỉnh của máy in, tỉ lệ 100 %, kiểm preset là A4), báo kết quả về web. Giao diện tiếng Việt, biểu tượng ở khay hệ thống, cửa sổ nhật ký, tự chạy cùng Windows.
- **3 chế độ**: Tự động (chỉ trong giờ mở cửa, cần máy in đã canh chỉnh), Hỏi trước (mặc định — chọn tờ rồi bấm In), Tạm dừng.
- **Chỉ in đúng chất liệu đang nạp**; có tờ Decal chờ thì agent và Telegram báo "đổi giấy rồi bấm Tiếp tục".
- **Thuê có hạn**: agent giữ tờ tối đa 10 phút; không báo kết quả kịp thì tờ quay lại hàng đợi với nhãn **"Có thể đã in một phần — kiểm tra trước khi in lại"** và **không bao giờ tự in lại**. Đơn tự chuyển "Đang in" / "Đã in".
- **In trang canh chỉnh** từ agent; **chạy thử** ghi PDF ra thư mục (bản gốc + bản đã áp canh chỉnh); **tải bản sao lưu CSDL** mỗi ngày về máy (giữ 30 bản); **tự cập nhật** có kiểm SHA-256, hỏi trước khi thay.
- Bảo mật: ghép nối bằng **mã dùng một lần** (10 phút, có mã QR), token riêng lưu bằng **Windows DPAPI**, server chỉ lưu băm SHA-256, **thu hồi** được ngay, chỉ HTTPS, giới hạn số lần gọi, nhật ký mọi thao tác.
- Admin › **Thiết bị in** (chủ tiệm): tạo thiết bị, mã ghép nối + QR, trạng thái (đang kết nối, chế độ, chất liệu, máy in, phiên bản), nhật ký, sửa, thu hồi, **công bố bản agent mới**. Trang đơn hiện tờ agent đang in và nút "Đã kiểm tra, cho agent in lại". Kiểm tra hệ thống có dòng "Agent in tự động".
- Telegram mới: **agent mất kết nối > 10 phút trong giờ mở cửa** (và khi kết nối lại), tờ hết hạn thuê, có tờ chất liệu khác đang chờ.

### Giai đoạn 8 · Thông báo cho khách, Telegram, admin tự làm mới
- **Khách chọn cách nhận thông báo** khi đặt: Zalo, SMS (chỉ số Việt Nam), Email (khi có nhập email) — chỉ hiện kênh tiệm đang bật.
- **Web Push** (miễn phí): nút "Bật thông báo" ở trang theo dõi đơn; bấm thông báo mở đúng đơn. iPhone: tự hướng dẫn "Thêm vào MH chính" (trang đơn có manifest riêng để mở đúng đơn).
- **Zalo ZNS** (mẫu đã duyệt, tham số khai báo theo mẫu, tự làm mới access token), **SMS** (eSMS.vn hoặc nhà cung cấp khác qua HTTP; tin không dấu), **Email** SMTP (SSL / STARTTLS).
- Sự kiện: đã nhận tiền, đã nhận đơn tiền mặt, **sắp hết giữ chỗ (trước 5 phút)**, đã hết hạn, sẵn sàng nhận, đang giao, hoàn tất, **cần thu thêm / sẽ hoàn tiền** khi sửa đơn. Nội dung theo ngôn ngữ khách, mẫu sửa được theo từng ngôn ngữ.
- Gửi qua **hàng đợi**: không gửi trùng, thử lại khi lỗi (1, 5, 15, 60 phút), **giờ im lặng 22:00–07:00** trừ tin khẩn, Zalo chỉ 06:00–22:00. Nhật ký gửi che số điện thoại / email.
- **Telegram nhiều chat ID**; tin mới cho tiệm: tờ in lỗi, tạo file in lỗi, cron không chạy, sao lưu lỗi.
- Admin › **Thông báo** (chủ tiệm): cấu hình từng kênh, nút "Gửi thử", mẫu tin 5 ngôn ngữ, nhật ký gửi. Token / mật khẩu **lưu mã hoá**, không hiện lại.
- Admin › Đơn hàng **tự làm mới mỗi 15 giây** (không tải lại cả trang), **tiếng "ting"** và **thông báo trình duyệt** khi có đơn mới đã thanh toán (bật/tắt theo từng tài khoản). Chi tiết đơn hiện các thông báo đã gửi.

### Giai đoạn 7 · Polaroid, collage, sticker
- **Ảnh kiểu Polaroid**: 2 kiểu mặc định — vuông cổ điển 88×107 mm (vùng ảnh 79×79) và mini 54×86 mm (vùng ảnh 46×62). Khách kéo / phóng ảnh trong vùng ảnh (chuột, ngón tay, bàn phím), gõ chú thích (giới hạn ký tự theo kiểu), chọn 3 kiểu chữ tự host (viết tay, đơn giản, cổ điển) phủ đủ chữ Việt, Nga, Trung, Hàn; "Ghi ngày chụp". Ký tự phông không in được (vd emoji) **được báo trước khi đặt**.
- **Collage (ghép nhiều ảnh)**: 9 bố cục mặc định (lưới 2, 3, 4, 6, 9 ô và 4 bố cục không đều), khổ 10×15, 13×18, 15×21, A4, dọc hoặc ngang. Chọn nhiều ảnh một lần, chạm ô để chọn, kéo / phóng ảnh trong từng ô, đổi chỗ ô (nút hoặc kéo thả), khoảng cách 0–5 mm, bo góc 0–3 mm, 6 màu nền, chú thích. Cảnh báo ô có ảnh nhỏ.
- **Sticker / decal ảnh**: cỡ 3×3, 4×4, 5×5, 5×7 cm; hình vuông / chữ nhật, bo góc, tròn / bầu dục. In trên **Decal A4** (tờ riêng), có **đường cắt xám nhạt** bám theo hình để cắt bằng kéo.
- Bản in do **máy chủ dựng** từ tham số (đúng 300 DPI, chữ vẽ bằng phông tự host); nút **"Xem bản in"** trong công cụ hiện đúng ảnh sẽ in. Ghép chung tờ A4 với ảnh thường (cùng chất liệu), có vạch cắt và phần tràn.
- Sản phẩm hiện trên trang đặt in (mỗi loại một khối, sửa / xoá / số lượng / tuỳ chọn thêm), trong giỏ, trang theo dõi đơn (kèm chú thích), phiếu in, chi tiết đơn của admin (xem trước từng dòng). Giữ nguyên khi tải lại trang; "In lại đơn này" giữ cả collage. Trang chủ có bảng giá và nút "Tạo ngay"; mở thẳng bằng `/dat-in#polaroid`, `#collage`, `#sticker`.
- **Admin** › Sản phẩm & giá: **Kiểu polaroid** (thẻ, viền 4 cạnh, màu, kiểu chữ, cỡ chữ, số ký tự, giá), **Bố cục collage** (ô JSON + hình xem trước, tên 5 ngôn ngữ), **Hình dạng sticker**; khổ collage / cỡ sticker sửa ở "Khổ & giá". Kiểm tra hệ thống báo phông chú thích.

### Giai đoạn 6 · Ảnh thẻ
- **Ảnh thẻ** trên trang đặt in (cùng giỏ với ảnh thường): chọn mẫu, **chụp** bằng máy ảnh điện thoại hoặc chọn ảnh có sẵn (cả HEIC).
- **Tự căn theo khuôn mặt** (MediaPipe Face Landmarker, tự host, chỉ tải khi mở công cụ, có % tiến trình): xoay cho hai mắt nằm ngang, co và đặt đầu đúng tỉ lệ / vị trí của mẫu; vạch hướng dẫn đỉnh đầu, dải cằm, trục giữa.
- **Thay nền** (MediaPipe Selfie Segmenter): chọn màu nền mẫu cho phép (trắng, xanh nhạt, xanh…), chỉnh độ mềm mép tóc. Kéo, phóng to/thu nhỏ, xoay bằng tay, ngón tay hoặc bàn phím.
- **Kiểm tra tự động** (chỉ cảnh báo): không thấy mặt, nhiều mặt, mặt nghiêng, ảnh tối, thiếu độ phân giải, đầu to/nhỏ, đỉnh đầu sai vị trí, chưa thay được nền. Máy không chạy được AI → chế độ chỉnh tay.
- **9 mẫu mặc định**: ảnh thẻ 3×4, 4×6, hộ chiếu VN 4×6, visa Trung Quốc 33×48, Hàn / Nga / Schengen / Nhật 35×45, Mỹ 51×51 — gắn nhãn "Cần chủ tiệm kiểm tra thông số". Giá tính **theo bộ** (số tấm mỗi bộ theo mẫu), ép plastic áp dụng được. Lưu ý 5 ngôn ngữ: tiệm làm đúng thông số mẫu, cơ quan nhận hay không do cơ quan quyết định.
- Bộ ảnh thẻ được **ghép lên A4 có vạch cắt** cùng các ảnh khác; tấm ảnh thẻ in khít đúng kích thước (không phóng), phần tràn là màu nền.
- **Admin**: mục **Mẫu ảnh thẻ** trong Sản phẩm & giá (kích thước, tỉ lệ đầu, khoảng đỉnh đầu, màu nền, số tấm/bộ, giá/bộ, lưu ý 5 ngôn ngữ, "Đã kiểm tra"); chi tiết đơn hiện **ảnh gốc và ảnh đã xử lý cạnh nhau**; **mở lại công cụ** (cùng code với khách) để sửa trước khi in — lưu xong file in tự tạo lại, có ghi lịch sử.
- **Ảnh thẻ xoá sớm hơn**: mặc định 3 ngày sau khi đơn xong hoặc huỷ (Cài đặt › Chất lượng ảnh, 0–7 ngày); trang quyền riêng tư ghi rõ. Trang chủ có bảng giá ảnh thẻ.

### Giai đoạn 5 · 5 ngôn ngữ, khách nước ngoài, trả tiền mặt
- **5 ngôn ngữ** cho mọi trang khách: Tiếng Việt, English, 简体中文, Русский, 한국어. Tự nhận ngôn ngữ của trình duyệt, nút đổi ngôn ngữ, nhớ lựa chọn. Tên khổ, tuỳ chọn, khu vực giao, mô tả sản phẩm theo ngôn ngữ. Bản dịch cần người bản xứ đọc lại (`docs/I18N.md`).
- **Tiền luôn dạng 1.500.000 ₫**; ngày giờ theo ngôn ngữ, ghi rõ "giờ Việt Nam" cho khách nước ngoài.
- **Phông chữ tự host** (Be Vietnam Pro, Space Grotesk, JetBrains Mono, Noto Sans cho tiếng Nga); bỏ Google Fonts — dấu tiếng Việt hiện đúng cả khi Google bị chặn. Tiếng Trung/Hàn dùng phông của máy.
- **Liên hệ**: email (không bắt buộc) và ứng dụng liên lạc ưu tiên (Zalo, WhatsApp, WeChat, KakaoTalk, Telegram, LINE, Viber) kèm ID; admin bấm mở đúng ứng dụng.
- **Trả tiền mặt khi nhận tại tiệm** (bật trong Cài đặt, mặc định tắt): giới hạn tổng đơn, in ngay hoặc chỉ in trước giờ hẹn, nút "Đã nhận tiền mặt & giao ảnh", "Không tới nhận" (huỷ đơn, tắt tiền mặt cho số đó), báo Telegram đơn tiền mặt. Trang đặt in nhắc khách du lịch chọn tiền mặt khi không chuyển khoản được.
- **Biên nhận thanh toán**: trang in được và PDF tải về, theo ngôn ngữ của khách, ghi rõ "không phải hoá đơn GTGT".
- **SEO**: hreflang 5 ngôn ngữ, Open Graph, dữ liệu LocalBusiness, `sitemap.xml`, `robots.txt`; trang đơn của khách không cho máy tìm kiếm lập chỉ mục.
- Trang **Chính sách quyền riêng tư** (bản nháp, 5 ngôn ngữ).

### Giai đoạn 4 · Chất lượng ảnh
- **Màu đúng**: ảnh Display P3 / Adobe RGB (iPhone, máy ảnh) được chuyển sang sRGB khi tải lên (máy chủ có Imagick) hoặc ngay trong trình duyệt (không có Imagick). Mọi file in và PDF được đánh dấu sRGB. Admin cảnh báo ảnh chưa chuyển được.
- **Cắt thông minh**: trình duyệt phát hiện khuôn mặt (MediaPipe tự host) và đặt khung mặc định giữ trọn khuôn mặt; tắt được trong admin.
- **Chỉnh ảnh từng dòng**: xoay 90°, đổi giấy dọc/ngang, đen trắng / nâu cổ điển, viền trắng 3 / 5 mm, ghi ngày chụp màu cam kiểu máy phim.
- **Xem bản in**: khách bấm "Xem bản in" để thấy ảnh do máy chủ dựng bằng chính code tạo file in; admin thấy bản xem trước từng dòng.
- Làm nét nhẹ khi in (tắt được), thu nhỏ nhiều bước chống răng cưa, lưu ảnh đủ điểm ảnh cho A4 ở 300 DPI.

### Giai đoạn 3 · Ghép khổ A4 và file in
- **File in PDF** cho mỗi đơn: mỗi trang một tờ A4 đúng 210×297 mm, ảnh JPEG 300 DPI chất lượng 95, **phần tràn** 1 mm cho tấm in tràn, **vạch cắt** vector thẳng hàng mọi đường cắt (không đè lên ảnh), **dải nhãn** ghi mã đơn, số tờ x/y, chất liệu, các khổ. Tấm A4 in không lề (hoặc thu nhỏ có lề khi tắt không lề — khách được báo trước khi đặt).
- Tự tạo file in khi đơn **đã trả tiền** qua hàng đợi do cron xử lý từng phần (có khoá chống chạy trùng, thử lại khi lỗi); admin bấm **Tạo file in ngay** hoặc tải PDF là tạo luôn. File in bị xoá cùng ảnh sau 7 ngày; sửa đơn thì tự ghép lại.
- Chi tiết đơn có khu **Tờ in A4**: xem trước từng tờ, tải PDF cả đơn / từng tờ, trạng thái tờ (chờ in, đang in, đã in, lỗi), **in lại tờ** hoặc **in lại một số tấm của một dòng** (bắt buộc lý do, ghi lịch sử), **Ghép lại** theo thông số mới (chủ tiệm, khi chưa in).
- Trang **Máy in** (chủ tiệm): thông số ghép khổ mỗi máy (lề, dải nhãn, khe cắt, phần tràn, không lề), bảng số tấm mỗi tờ của từng khổ, **trang canh chỉnh** PDF (thước 100 mm, dấu chữ thập 4 góc, hướng dẫn 5 ngôn ngữ), nhập số đo → hệ số co giãn và độ lệch X/Y cho agent.
- `PHIEU-IN.txt` trong zip có thêm danh sách tờ ghép. Tài liệu `docs/IMPOSITION.md` có hình minh hoạ sinh từ test.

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
