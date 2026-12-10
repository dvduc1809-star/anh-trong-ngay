# SPEC — "Ảnh Trong Ngày" bản chuyên gia

Đọc cùng Project instructions. Về cách làm việc thì theo Project instructions; về chức năng thì theo SPEC này.

---

## 0. Bối cảnh

- Tiệm in ảnh nhỏ ở Nha Trang. Chủ tiệm tự vận hành, có 1-2 nhân viên.
- Thiết bị: máy in phun Epson L8050 nối với một máy tính Windows; máy ép plastic. **Chỉ dùng giấy A4**: giấy ảnh A4 cho ảnh, decal A4 in phun cho sticker. Mọi sản phẩm nhỏ hơn A4 được ghép nhiều tấm lên một tờ A4 rồi cắt tay bằng bàn cắt.
- Khách: người Việt và khách du lịch (Trung, Nga, Hàn, nói tiếng Anh). Khách đặt online rồi nhận tại tiệm hoặc nhận giao trong khu vực. Không có chế độ gửi ảnh tại quầy.
- Hosting: shared hosting AZDIGI, đứng sau Cloudflare.
- Web chưa chạy thật.

### 0.1 Những gì v1 đã có (giữ lại và nâng cấp, không làm mất)
Tải ảnh JPEG/PNG/WebP/HEIC (HEIC chuyển đổi trong trình duyệt), tự gửi lại khi mạng chập chờn, khôi phục khi tải lại trang; một khổ cho cả đơn; cắt khung từng ảnh; chế độ in tràn hoặc giữ trọn ảnh; ép plastic; số lượng từng ảnh; cảnh báo ảnh nhỏ dưới 150 DPI; nhận tại tiệm hoặc giao theo khu vực có phí; khung giờ trả ảnh theo giờ mở cửa, giờ chốt đơn, thời gian chuẩn bị và công suất ngày; giữ chỗ chờ tiền; VietQR; tự khớp tiền qua webhook SePay (xử lý thiếu, thừa, trả hai lần, tiền về trễ, webhook gửi trùng); báo Telegram; trang theo dõi đơn bằng token; tra cứu bằng mã đơn + số điện thoại; tiếng Việt và tiếng Anh; admin có danh sách đơn theo tab, chi tiết đơn, nút chuyển bước, file in 300 DPI, zip (mỗi tấm một file hoặc ghi SL), PHIEU-IN.txt, bảng giá, khu vực giao, giờ, tài khoản nhận tiền, Telegram, tạm ngưng nhận đơn, Kiểm tra hệ thống; cron huỷ đơn quá hạn, xoá ảnh sau 7 ngày, sao lưu CSDL hằng đêm; 98 test PHP và test Playwright ở 5 cỡ màn hình.

### 0.2 "Mức chuyên gia" nghĩa là gì (đo được)
1. **In đúng kích thước**: mọi sản phẩm in ra đúng kích thước danh nghĩa, sai lệch không quá ±0,5 mm sau khi canh chỉnh máy in; file in đúng 300 DPI tính theo điểm ảnh.
2. **Màu đúng**: ảnh có hồ sơ màu Display P3 hoặc Adobe RGB (ảnh iPhone) được chuyển sang sRGB trước khi in; không còn hiện tượng màu nhạt hay lệch màu do bỏ qua hồ sơ màu.
3. **Không cắt mất đầu**: khung cắt mặc định ưu tiên giữ khuôn mặt.
4. **Tiết kiệm giấy**: xếp ảnh lên A4 tốn ít tờ nhất trong giới hạn cắt bằng bàn cắt, đạt ít nhất bảng số tấm/tờ ở mục 8.3.
5. **Ít thao tác cho chủ tiệm**: đơn đã thanh toán được tự ghép khổ và tự in qua agent; chủ tiệm chỉ còn cắt, ép, đóng gói, giao.
6. **Chạy được trên điện thoại tầm trung**: tải 100 ảnh 12 MP qua 4G không treo trình duyệt; trang chủ đạt Lighthouse mobile Performance ≥ 90, Accessibility ≥ 95, Best Practices ≥ 95, SEO ≥ 95.
7. **Đủ 5 ngôn ngữ**, không thiếu chuỗi, không vỡ bố cục.
8. **Không lỗ hổng** mức high/critical; mọi đường dữ liệu khách đều có test phân quyền.

---

## 1. Danh mục sản phẩm (admin quản lý toàn bộ)

### 1.1 Loại sản phẩm
| Mã | Tên hiển thị | Ghi chú |
|---|---|---|
| print | In ảnh | Như v1, nhưng mỗi dòng trong đơn được chọn khổ riêng |
| id_photo | Ảnh thẻ | Mục 4 |
| polaroid | Ảnh kiểu Polaroid | Mục 5 |
| collage | Ghép nhiều ảnh | Mục 6 |
| sticker | Sticker / decal ảnh | Mục 7 |

Mỗi loại bật/tắt được. Khi tắt thì loại đó biến mất khỏi luồng đặt.

### 1.2 Khổ (variant)
Gồm: loại sản phẩm, tên hiển thị theo 5 ngôn ngữ, rộng × cao (mm), chất liệu mặc định, giá cơ bản, bật/tắt, thứ tự. Seed lấy từ v1 cho print: 6×9, 9×12, 10×15, 13×18, 15×21, A4, cùng giá của v1.

### 1.3 Chất liệu (media)
Gồm: tên (vd "Giấy ảnh bóng A4", "Giấy ảnh lụa A4", "Decal in phun A4"), kích thước tờ (mặc định 210×297), giá vốn mỗi tờ, tồn kho, ngưỡng cảnh báo, bật/tắt. Seed sẵn: Giấy ảnh bóng A4, Decal A4.

### 1.4 Tuỳ chọn thêm (add-on)
Gồm: tên theo 5 ngôn ngữ, giá mỗi tấm, áp dụng cho loại/khổ nào, vật tư tiêu hao kèm theo (vd ép plastic trừ 1 túi ép theo cỡ). Seed: "Ép plastic" (giá từ v1, áp dụng cho print và id_photo).

### 1.5 Giá theo bậc
Theo từng khổ: danh sách (số lượng tối thiểu → đơn giá). Số lượng tính theo tổng số tấm cùng khổ trong đơn. Ví dụ seed cho 10×15: 1–19 tấm giá v1; từ 20 tấm giảm 10%; từ 50 tấm giảm 20% (làm tròn đến 500 ₫). Admin sửa được.

### 1.6 Mã giảm giá
Gồm: mã, kiểu (giảm % / giảm số tiền / miễn phí giao), giá trị, mức giảm tối đa, giá trị đơn tối thiểu, áp dụng cho loại sản phẩm/khổ nào, ngày bắt đầu và kết thúc, tổng lượt dùng, lượt dùng trên mỗi số điện thoại, chỉ cho đơn đầu tiên (tuỳ chọn), bật/tắt. Mã đã gắn vào đơn đang giữ chỗ được tính là đã dùng; đơn hết hạn hoặc bị huỷ thì trả lượt. Có rate limit cho thao tác thử mã.

### 1.7 Thứ tự tính tiền (server là nguồn chuẩn)
Tiền mỗi dòng = đơn giá theo bậc × số lượng + tiền tuỳ chọn thêm → cộng lại thành tạm tính → trừ mã giảm giá → so ngưỡng miễn phí giao với số tiền sau giảm → cộng phí giao → tổng. Mọi số là số nguyên VND. Hàm tính thuần, có test bảng ca.

---

## 2. Đơn hàng nhiều dòng

- Mỗi đơn gồm nhiều **dòng (item)**. Mỗi dòng có: loại sản phẩm, khổ, chất liệu, các tuỳ chọn thêm, số lượng, và tham số dựng (với print là 1 ảnh + khung cắt + xoay + chế độ tràn/giữ trọn + lọc + viền + ghi ngày; với collage/polaroid/ảnh thẻ/sticker xem các mục riêng).
- Một ảnh dùng được cho nhiều dòng, vd 2 tấm 10×15 + 1 tấm 13×18 cùng một ảnh.
- Chuyển dữ liệu v1 (một khổ cho cả đơn) sang mô hình mới bằng migration. Web chưa chạy thật nhưng migration vẫn phải đúng trên dữ liệu mẫu v1.
- Trạng thái đơn: giữ của v1 (draft, pending, expired, review, paid, printing, ready, done, cancelled) và thêm:
  - `printed`: đã in xong tất cả tờ, đang cắt/ép/đóng gói. `printing → printed → ready`.
  - `shipping`: đang giao (chỉ đơn giao). `ready → shipping → done`.
  - Đơn trả tiền mặt (mục 3.8) đi từ `pending_cash` sang `paid` khi khách trả.
- Mỗi tờ in có trạng thái riêng: chờ ghép → sẵn sàng in → đã gửi agent → đã in → lỗi. In lại một dòng hoặc một tờ phải ghi lý do (lỗi máy, lỗi cắt, khách yêu cầu); số tờ in lại được tính vào hao hụt trong báo cáo.
- Sửa đơn trước khi in (chỉ chủ tiệm), vd khách nhờ đổi khổ: tính lại giá, ghi lịch sử. Chênh lệch tiền thì tạo khoản cần thu thêm (VietQR mới) hoặc khoản cần hoàn.
- Hoàn tiền: ghi nhận khoản hoàn (số tiền, lý do, ngày, mã giao dịch). Chủ tiệm chuyển tiền tay ngoài hệ thống.

---

## 3. Luồng đặt in cho khách

### 3.1 Chọn ảnh
- Giữ toàn bộ ưu điểm của v1: HEIC, hàng đợi 2 luồng, tự gửi lại, khôi phục khi tải lại trang.
- Giới hạn mặc định 200 ảnh mỗi đơn (chỉnh trong admin).
- Cảnh báo ảnh trùng: tính hash cảm nhận ngay trong trình duyệt, hỏi khách có muốn bỏ ảnh trùng không.
- PWA có Web Share Target: trên Android, khách chọn ảnh trong thư viện → Chia sẻ → Ảnh Trong Ngày → ảnh được đưa thẳng vào đơn nháp.
- Đọc ngày chụp từ EXIF (DateTimeOriginal) để dùng cho tuỳ chọn ghi ngày.

### 3.2 Gán sản phẩm
- Mặc định mỗi ảnh mới được gán 1 tấm khổ phổ biến nhất (10×15, chỉnh được trong admin).
- Chọn nhiều ảnh → "Áp dụng cho các ảnh đã chọn": khổ, số lượng, tuỳ chọn thêm, chế độ tràn/giữ trọn, lọc.
- Thêm dòng khác khổ cho cùng một ảnh bằng một nút.
- Thanh tóm tắt luôn hiện: số tấm theo từng khổ, tạm tính, gợi ý bậc giá ("Thêm 3 tấm 10×15 nữa để được 4.500 ₫/tấm").

### 3.3 Trình chỉnh ảnh cho dòng print
- Cắt: kéo và zoom bằng ngón tay/chuột, khoá đúng tỉ lệ khổ; nút đổi hướng giấy dọc/ngang; xoay 90°.
- Chế độ: in tràn (cắt khít khổ) hoặc giữ trọn ảnh (thêm viền trắng) như v1.
- Lọc: gốc / đen trắng / nâu cổ điển (sepia).
- Viền trắng tuỳ chọn (0, 3, 5 mm).
- Ghi ngày chụp ở góc (tuỳ chọn, màu cam kiểu máy phim, font tự host).
- **Cắt thông minh**: khi tạo khung mặc định, phát hiện khuôn mặt trong trình duyệt (MediaPipe) và dịch khung để giữ trọn các khuôn mặt; không có mặt thì đặt giữa như v1. Phải tắt được tính năng này trong admin.
- Cảnh báo ảnh nhỏ (giữ ngưỡng 150 DPI của v1), hiện ngay trên ảnh và ở bước xác nhận.
- Giao diện xem trước dùng cùng công thức hình học với server (xem Project instructions mục 6).

### 3.4 Xem trước bản in
- Với polaroid, collage, ảnh thẻ, sticker, và với ảnh thường khi khách bấm "Xem bản in": server dựng ảnh xem trước độ phân giải thấp bằng chính code dựng file in, nên khách thấy đúng thứ sẽ được in.
- Cache ảnh xem trước và xoá theo hạn lưu ảnh.

### 3.5 Giỏ, giá, mã giảm giá
- Bảng dòng gồm ảnh nhỏ, khổ, tuỳ chọn, số lượng, đơn giá, thành tiền; sửa hoặc xoá ngay tại bảng.
- Ô mã giảm giá báo kết quả rõ ràng (hợp lệ / hết hạn / chưa đủ giá trị tối thiểu...) bằng ngôn ngữ của khách.

### 3.6 Nhận ảnh, khung giờ, công suất
- Giữ nhận tại tiệm / giao theo khu vực của v1.
- **Công suất tính theo tờ A4**: ước lượng số tờ của đơn bằng chính thuật toán ghép khổ (mục 8). Công suất ngày tính theo tờ (`daily_cap_sheets`). Thời gian chuẩn bị = phút cơ bản + phút mỗi tờ (chỉnh được).
- Có lịch ngày nghỉ và giờ đặc biệt theo ngày (Tết, lễ). Trang chủ và trang đặt hiện thông báo khi hôm nay nghỉ hoặc đổi giờ.
- Giữ cơ chế giữ chỗ chờ tiền của v1.

### 3.7 Liên hệ và kênh nhận thông báo
- Tên, số điện thoại (VN hoặc quốc tế, giữ logic Phone của v1), email (không bắt buộc, gợi ý cho khách nước ngoài).
- Ứng dụng liên lạc ưu tiên: Zalo / WhatsApp / WeChat / KakaoTalk / Telegram / LINE / Viber, kèm ID hoặc số. Admin bấm vào để mở đúng ứng dụng khi có thể (dùng link sâu chuẩn của từng ứng dụng).
- Chọn cách nhận thông báo: chỉ hiện những kênh đang bật và hợp với số điện thoại (Zalo ZNS/SMS chỉ cho số VN).
- Ghi chú cho tiệm.

### 3.8 Thanh toán
- VietQR + tự khớp SePay: giữ nguyên logic v1, mở rộng cho khoản thu thêm khi sửa đơn.
- **Trả tiền mặt khi nhận tại tiệm** (Settings, mặc định TẮT):
  - Chỉ cho đơn nhận tại tiệm, tổng tiền không vượt `cash_max_total` (mặc định 200.000 ₫).
  - `cash_print_policy`: `print_now` (in ngay) hoặc `print_before_slot` (chỉ in trước giờ hẹn X phút).
  - Số điện thoại có đơn tiền mặt bị bỏ (quá giờ hẹn N giờ mà không tới, admin đánh dấu "Không tới nhận") sẽ bị tắt quyền trả tiền mặt.
  - Trên trang đặt hiện rõ: khách du lịch không chuyển khoản được ngân hàng Việt Nam thì chọn trả tiền mặt.
- Biên nhận thanh toán: trang in được và tải được (PDF), ghi rõ "Biên nhận, không phải hoá đơn GTGT", theo ngôn ngữ của khách.

### 3.9 Trang theo dõi đơn
- Giữ trang theo dõi của v1 (token, tự cập nhật khi tiền về) và thêm: timeline 5 ngôn ngữ, giờ dự kiến xong, nút bật thông báo Web Push, tải biên nhận, nút "In lại đơn này" (tạo đơn nháp mới từ ảnh còn lưu, chỉ trong hạn lưu ảnh), nút chỉ đường (link bản đồ trong Settings), và sau khi xong là lời mời đánh giá (link đánh giá Google trong Settings, ẩn nếu để trống).
- **"Đơn của tôi" trên thiết bị**: lưu danh sách token đơn trong localStorage (bọc try/catch); trang chủ hiện các đơn gần đây của thiết bị đó.

### 3.10 Tra cứu đơn
Giữ cách tra cứu bằng mã đơn + số điện thoại và rate limit của v1.

---

## 4. Ảnh thẻ

- **Mẫu (preset)** do admin quản lý: tên theo 5 ngôn ngữ, rộng × cao (mm), tỉ lệ chiều cao đầu so với ảnh (khoảng min–max), khoảng cách đỉnh đầu tới mép trên, màu nền cho phép (trắng, xanh nhạt...), số tấm mỗi bộ (vd 4/6/8/12), giá mỗi bộ, ghi chú yêu cầu.
- Seed sẵn các mẫu phổ biến: ảnh thẻ VN 3×4 và 4×6; hộ chiếu VN 4×6; visa thông dụng cho khách nước ngoài (Trung Quốc 33×48, Hàn Quốc 35×45, Nga 35×45, Schengen 35×45, Nhật 35×45, Mỹ 51×51). Mỗi mẫu seed gắn nhãn "Cần chủ tiệm kiểm tra thông số", vì quy định có thể đổi.
- Luồng làm trong trình duyệt:
  1. Khách chọn mẫu, tải hoặc chụp ảnh (cho phép dùng camera điện thoại).
  2. Phát hiện khuôn mặt và các điểm mốc (MediaPipe Face Landmarker), tự xoay cho thẳng, tự co và đặt vị trí theo thông số mẫu. Hiện đường hướng dẫn đỉnh đầu, cằm, trục giữa.
  3. Tách nền (MediaPipe Image Segmenter, model selfie) rồi thay bằng màu nền đã chọn; làm mềm mép tóc. Khách chỉnh tay được vị trí, cỡ, và độ mềm mép.
  4. Kiểm tra tự động, chỉ cảnh báo chứ không chặn: không thấy mặt, nhiều mặt, mặt nghiêng, ảnh tối, độ phân giải thiếu cho khổ.
  5. Tải lên cả ảnh gốc đã mã hoá lại lẫn ảnh đã xử lý (đúng điểm ảnh ở 300 DPI), kèm tham số.
- Trong admin, chủ tiệm xem ảnh gốc và ảnh đã xử lý cạnh nhau, có thể mở lại công cụ chỉnh (cùng code) để sửa trước khi in.
- Ghép bộ ảnh thẻ lên A4 có vạch cắt (mục 8). Thêm tuỳ chọn ép plastic.
- Ảnh thẻ xoá sớm hơn ảnh thường: mặc định 3 ngày sau khi đơn xong (chỉnh được).
- Câu lưu ý cho khách bằng 5 ngôn ngữ: tiệm làm đúng thông số của mẫu nhưng việc cơ quan nhận hay không do cơ quan đó quyết định.
- Model AI chỉ tải khi khách mở công cụ ảnh thẻ (hoặc khi cắt thông minh cần). Hiện tiến trình tải. Thiết bị không chạy được thì chuyển sang chế độ chỉnh tay.

---

## 5. Ảnh kiểu Polaroid

- Kiểu (admin quản lý): kích thước thẻ, vùng ảnh, độ dày viền từng cạnh, màu viền, font và cỡ chữ chú thích. Seed: "Vuông cổ điển" thẻ 88×107 mm, vùng ảnh 79×79; "Mini" thẻ 54×86 mm, vùng ảnh 46×62.
- Khách cắt ảnh vào vùng ảnh, gõ chú thích (giới hạn ký tự theo kiểu), có thể chọn tự điền ngày chụp. Chọn font trong 2–3 font tự host, phủ đủ chữ Việt, Nga (Cyrillic), Trung, Hàn (vd họ Noto, license OFL). Ký tự không có trong font thì báo trước khi đặt.
- Chữ được vẽ ở server (GD imagettftext hoặc Imagick) khi dựng file in và ảnh xem trước.
- Ghép lên A4 có vạch cắt (mục 8).

## 6. Collage (ghép nhiều ảnh một tấm)

- Mẫu bố cục (admin quản lý, dạng JSON: danh sách ô theo % kèm khoảng cách): seed sẵn lưới 2, 3, 4, 6, 9 ô và 4 bố cục không đều (1 lớn + 2 nhỏ, 1 lớn + 3 nhỏ...).
- Khổ ra: 10×15, 13×18, 15×21, A4 (theo các khổ print đang bật).
- Khách kéo ảnh vào ô, kéo/zoom ảnh trong từng ô, chọn khoảng cách (0–5 mm), màu nền/viền, góc bo (0–3 mm), chú thích tuỳ chọn.
- Server dựng từ tham số từng ô, đúng 300 DPI. Có cảnh báo DPI cho từng ô.

## 7. Sticker / decal ảnh

- In trên chất liệu Decal A4.
- Hình dạng: chữ nhật, bo góc, tròn, vuông. Kích thước seed: 3×3, 4×4, 5×5, 5×7 cm (admin chỉnh được).
- Khách chọn ảnh, hình dạng, cỡ, số lượng, cắt khung trong hình dạng đã chọn.
- Ghép lên tờ decal kèm đường cắt mảnh màu xám nhạt bám theo hình dạng (đường tròn với sticker tròn) để cắt bằng kéo hoặc dao.
- Tuỳ chọn thêm chỉ hiện những add-on admin cho phép với sticker.

---

## 8. Ghép khổ lên A4 và file in

### 8.1 Thông số (Settings, mỗi máy in một bộ)
- Tờ A4 210×297 mm. Lề không in được: mặc định 3 mm mỗi cạnh. Dải nhãn: mặc định 5 mm ở mép dưới vùng in để ghi mã đơn, số tờ x/y, chất liệu. Khe cắt giữa các tấm: mặc định 2 mm. Phần tràn (bleed) cho tấm in tràn: mặc định 1 mm, ảnh lấn sang khe cắt để lệch dao không lộ viền trắng.
- Vạch cắt ngắn ở mép vùng in, thẳng hàng với mọi đường cắt.

### 8.2 Thuật toán
- Xếp kiểu **cắt thẳng được bằng bàn cắt** (guillotine): mọi đường cắt chạy suốt tờ hoặc suốt một khối.
- Chỉ ghép trong cùng một đơn và cùng chất liệu. Các khổ khác nhau trong cùng đơn được ghép chung tờ để tận dụng chỗ trống.
- Thử cả hai hướng cho từng tấm; mục tiêu: ít tờ nhất, sau đó ít đường cắt nhất. Viết thành hàm thuần, có test.
- Khổ không vừa vùng in (A4 nguyên tờ) thì in một tấm mỗi tờ ở chế độ không lề của driver. Agent dùng preset không lề riêng. Nếu chủ tiệm tắt chế độ không lề thì tấm A4 được in thu nhỏ có lề trắng 3 mm, và khách được báo trước khi đặt.

### 8.3 Số tấm tối thiểu mỗi tờ (với thông số mặc định ở 8.1)
| Khổ | Tối thiểu |
|---|---|
| 6×9 | 9 |
| 9×12 | 4 |
| 10×15 | 3 |
| 13×18 | 2 |
| 15×21 | 1 |
| Ảnh thẻ 3×4 | 42 |
| Ảnh thẻ 4×6 | 18 |
| Polaroid vuông 88×107 | 5 |
| Polaroid mini 54×86 | 10 |
Test phải chứng minh thuật toán đạt ít nhất các con số này, và đạt bằng hoặc tốt hơn cách xếp lưới đơn giản cho mọi tổ hợp khổ thử nghiệm. Viết docs/IMPOSITION.md có hình minh hoạ (ảnh PNG sinh ra từ test) cho từng khổ.

### 8.4 File in
- Mỗi đơn có một PDF, mỗi trang là một tờ A4 đúng 210×297 mm. Trong trang: ảnh JPEG 300 DPI, chất lượng 95, sRGB, cộng vạch cắt dạng vector và dải nhãn chữ. Dùng thư viện PDF nhẹ không cần extension lạ (vd FPDF, kèm vendor/) hoặc tự viết bộ ghi PDF tối giản; ghi lựa chọn vào DECISIONS.md.
- Giữ chức năng zip ảnh rời của v1 (mỗi tấm một file / ghi SL) và PHIEU-IN.txt, mở rộng cho đơn nhiều dòng.
- Tạo file in qua hàng đợi: khi đơn sang `paid`, thêm việc vào bảng jobs. Cron xử lý từng phần cho kịp giới hạn thời gian, có khoá chống chạy trùng. Agent hoặc admin có thể yêu cầu tạo ngay (có khoá). Đã tạo rồi thì dùng lại; xoá cùng lúc xoá ảnh.
- **Trang canh chỉnh**: PDF A4 có thước 100 mm theo hai chiều, dấu chữ thập ở 4 góc, kèm hướng dẫn đo bằng 5 ngôn ngữ. Chủ tiệm nhập số đo thực tế; hệ thống tính hệ số co giãn và độ lệch X/Y cho từng máy in, và agent áp dụng khi in.

---

## 9. Chất lượng ảnh và màu

- Đọc hồ sơ màu ICC nhúng trong JPEG/PNG/WebP.
  - Có Imagick: chuyển sang sRGB ở server bằng hồ sơ sRGB chuẩn đi kèm repo (license cho phép phân phối lại).
  - Không có Imagick: trình duyệt luôn mã hoá lại qua canvas (trình duyệt tự quản lý màu về sRGB) với mọi ảnh có hồ sơ khác sRGB, kể cả JPEG nhỏ mà v1 đang gửi nguyên bản. Có test với ảnh mẫu Display P3.
  - Ảnh sau xử lý luôn được đánh dấu sRGB trong file in.
- Làm nét nhẹ cho in (unsharp mask nhẹ) theo kích thước in, bật/tắt trong admin, mặc định bật. Dùng Imagick nếu có, không có thì dùng tích chập GD.
- Chất lượng thu nhỏ: thu nhỏ theo nhiều bước để tránh răng cưa.
- Tăng cạnh dài tối đa khi lưu ảnh (v1 là 3600 px) theo khổ lớn nhất đang bật, sao cho A4 ở 300 DPI không bị thiếu điểm ảnh, đồng thời vẫn giữ được giới hạn bộ nhớ.
- Ảnh mẫu kiểm thử (tests/fixtures/): ảnh P3, ảnh xoay EXIF đủ 8 hướng, ảnh PNG trong suốt, HEIC, ảnh rất nhỏ, ảnh quá nhiều điểm ảnh, file giả ảnh.

---

## 10. Thông báo

### 10.1 Cho khách
- Kênh (mỗi kênh là một driver, bật/tắt và cấu hình trong admin, có nút "Gửi thử"):
  - **Web Push** (VAPID, miễn phí): xin quyền ở trang theo dõi sau khi đặt. Trên iPhone, hướng dẫn "Thêm vào màn hình chính" vì iOS chỉ cho thông báo với web đã cài như ứng dụng.
  - **Zalo ZNS**: cần Zalo OA đã xác thực và các mẫu tin đã duyệt. Admin nhập template ID cho từng sự kiện. Chỉ dùng cho số VN.
  - **SMS**: driver chung + một driver cho nhà cung cấp SMS phổ biến ở VN (viết theo tài liệu API công khai, có test với HTTP giả). Chỉ dùng cho số VN.
  - **Email** (SMTP): cho khách có nhập email.
- Sự kiện: đã nhận tiền / đơn tiền mặt đã được nhận; sắp hết hạn giữ chỗ (trước 5 phút); đã hết hạn; đã in xong, sẵn sàng nhận; đang giao; hoàn tất; có khoản cần thu thêm/hoàn tiền.
- Nội dung theo ngôn ngữ khách chọn khi đặt; mẫu sửa được trong admin.
- Gửi qua hàng đợi do cron xử lý, thử lại khi lỗi, không gửi trùng; ghi nhật ký gửi (che số điện thoại).
- Mặc định tắt thông báo trong khung 22:00–07:00 trừ sự kiện khẩn.

### 10.2 Cho tiệm
- Giữ Telegram của v1, thêm: nhiều chat ID; tin cho đơn tiền mặt; agent mất kết nối quá 10 phút trong giờ mở cửa; tờ in lỗi; chất liệu sắp hết; cron không chạy; sao lưu lỗi; tiền vào chưa khớp đơn (đã có).
- Trang admin: tự làm mới danh sách mỗi 15 giây bằng AJAX (thay cho tải lại cả trang mỗi 60 giây như v1), có tiếng "ting" và thông báo trình duyệt khi có đơn đã thanh toán mới (bật/tắt theo từng người dùng).

---

## 11. Đa ngôn ngữ và khách nước ngoài

- Ngôn ngữ: vi (mặc định), en, zh (giản thể), ru, ko. Tự nhận biết từ Accept-Language, có nút đổi ngôn ngữ, nhớ lựa chọn bằng cookie như v1.
- Mọi chuỗi giao diện, thông báo, PDF biên nhận, trang pháp lý, mô tả sản phẩm và mẫu ảnh thẻ đều có đủ 5 ngôn ngữ. Bản dịch do thread làm, gắn nhãn "cần người bản xứ rà soát" trong docs/I18N.md, kèm danh sách chuỗi để rà.
- Font: Be Vietnam Pro tự host cho Latin/Việt (subset); tiếng Nga dùng font có Cyrillic tự host (vd Noto Sans subset); tiếng Trung và Hàn dùng font hệ thống của máy (không tải font CJK nặng cho giao diện).
- Định dạng tiền luôn là VND (1.500.000 ₫). Định dạng ngày giờ theo ngôn ngữ, múi giờ Asia/Ho_Chi_Minh, ghi rõ "giờ Việt Nam" cho khách nước ngoài.
- SEO: hreflang cho 5 ngôn ngữ, schema.org LocalBusiness lấy từ Settings, sitemap.xml, meta/OG theo ngôn ngữ.
- Không dùng dịch vụ Google trên trang khách; link bản đồ chỉ là đường dẫn ngoài.

---

## 12. Agent in tự động (thư mục agent/)

### 12.1 Mục đích
Phần mềm nhỏ trên máy Windows nối với Epson L8050: tự nhận tờ in của các đơn đã thanh toán và in đúng kích thước, để chủ tiệm chỉ còn cắt và đóng gói.

### 12.2 Ghép nối và bảo mật
- Admin tạo "thiết bị in" và nhận mã ghép nối dùng một lần (hết hạn sau 10 phút, có mã QR). Agent nhập địa chỉ web + mã, rồi nhận token riêng. Server chỉ lưu token dạng băm. Thu hồi được trong admin.
- API agent nằm ở /api/agent/* (không nằm dưới /admin để không vướng Cloudflare Access), chỉ dùng HTTPS, xác thực bằng Bearer token, có rate limit, ghi nhật ký.
- Agent lưu token bằng Windows DPAPI (CryptProtectData), không lưu dạng chữ thường.

### 12.3 Hoạt động
- Hỏi server mỗi 10 giây (shared hosting không có websocket).
- Nhận việc theo cơ chế "thuê có hạn": việc được giao cho agent trong N phút. Agent báo kết quả từng tờ: đã in / lỗi. Hết hạn mà chưa báo thì việc trở lại hàng đợi với nhãn "Có thể đã in một phần, kiểm tra trước khi in lại". Không bao giờ tự in lại một cách âm thầm.
- **Chất liệu đang nạp**: người vận hành chọn trên agent (Giấy ảnh bóng A4 / Decal A4...). Agent chỉ in tờ đúng chất liệu đang nạp. Có tờ khác chất liệu đang chờ thì báo trên khay hệ thống và Telegram: "Có 3 tờ Decal chờ — đổi giấy rồi bấm Tiếp tục".
- 3 chế độ: **Tự động** (chỉ trong giờ mở cửa), **Hỏi trước** (hiện danh sách, bấm In), **Tạm dừng**. Mặc định: Hỏi trước, cho tới khi chủ tiệm đã chạy xong trang canh chỉnh.
- In: PDF đúng kích thước thật, không co giãn, khổ A4, dùng preset của driver mà chủ tiệm đã cài sẵn (bình thường / không lề). Áp dụng hệ số canh chỉnh của máy in đó (co giãn, lệch X/Y) trước khi in. Cách in cụ thể do thread chọn (vd SumatraPDF dòng lệnh đi kèm, hoặc Win32 GDI qua pywin32); bắt buộc có test chứng minh không bị co giãn ngoài ý muốn ở mức dựng lệnh/tham số. Ghi lựa chọn và license vào DECISIONS.md.
- Phát hiện máy in offline hoặc lệnh in lỗi qua hàng đợi in của Windows (win32print); báo về server.
- Chế độ chạy thử (dry-run): ghi PDF ra thư mục thay vì in, dùng cho test và lần cài đầu.
- Mỗi ngày tải bản sao lưu CSDL mới nhất về thư mục trên máy Windows (giữ 30 bản), coi như một bản sao lưu nằm ngoài server.
- Tự chạy khi Windows khởi động (tuỳ chọn). Có cửa sổ nhật ký. Có nút "In trang canh chỉnh".
- Cập nhật: agent kiểm tra phiên bản mới trên server, tải file .exe mới, kiểm tra SHA-256 do server công bố, rồi thay thế khi người dùng đồng ý.
- Giao diện agent bằng tiếng Việt.

### 12.4 Bàn giao agent
- File .exe build từ GitHub Actions; docs/AGENT.md hướng dẫn cài từng bước kèm ảnh chụp màn hình nếu có; docs/AGENT-TEST.md là checklist thử trên máy thật: cài driver, tạo preset bình thường và không lề, ghép nối, in trang canh chỉnh, đo, nhập số, in thử một đơn mẫu mỗi loại sản phẩm, kiểm tra đo bằng thước.

---

## 13. Admin

### 13.1 Tài khoản và quyền
- Nhiều tài khoản. Vai trò: **Chủ tiệm** (toàn quyền) và **Nhân viên** (xử lý đơn, in, xem khách nhưng số điện thoại bị che một phần, không vào được giá/cài đặt/báo cáo tiền/nhân viên). Chủ tiệm bật/tắt được từng quyền của vai trò Nhân viên.
- 2FA TOTP bắt buộc với mọi tài khoản, có 8 mã dự phòng. Trang phiên đăng nhập: xem và đăng xuất từng phiên.
- Nhật ký thao tác: mọi thay đổi đơn, giá, cài đặt, tài khoản, mã giảm giá, thiết bị in (ai, lúc nào, IP, trước/sau). Chỉ xem và xuất, không xoá được.
- Vẫn khuyến nghị đặt Cloudflare Access trước /admin như README v1.

### 13.2 Đơn hàng
- Giữ danh sách theo tab và nhãn GẤP của v1; thêm tab cho `printed`, `shipping`, `pending_cash`.
- Lọc theo loại sản phẩm, chất liệu, ngày hẹn, cách nhận, cách trả tiền; tìm theo mã/tên/số điện thoại.
- Chi tiết đơn: các dòng kèm ảnh xem trước, các tờ ghép kèm trạng thái, thanh toán, thông báo đã gửi, lịch sử. Thao tác: chuyển bước, sửa đơn, in lại dòng/tờ (ghi lý do), hoàn tiền, đánh dấu "Không tới nhận", tải PDF/zip, mở ứng dụng liên lạc của khách.
- Màn hình **Hàng chờ in**: nhóm theo chất liệu, hiện các tờ chờ in / đang in / lỗi, đơn nào gấp; gửi tờ cho agent hoặc tải về in tay.
- Màn hình **Cắt và đóng gói**: danh sách đơn `printed`, ảnh thu nhỏ từng tờ để đối chiếu khi cắt, nút "Đã đóng gói → Sẵn sàng".

### 13.3 Khách hàng
- Danh sách theo số điện thoại chuẩn hoá: tên gần nhất, số đơn, tổng chi, đơn đầu, đơn gần nhất, ngôn ngữ, khách quay lại hay không, ghi chú nội bộ, chặn (không cho đặt hoặc không cho trả tiền mặt).
- "Xoá dữ liệu khách" theo số điện thoại: xoá ảnh và thông tin cá nhân, giữ số liệu tiền ở dạng ẩn danh.

### 13.4 Sản phẩm và giá
Quản lý toàn bộ mục 1, cùng mẫu ảnh thẻ, kiểu polaroid, bố cục collage, hình dạng sticker. Có xem trước ngay khi sửa.

### 13.5 Khuyến mãi
Quản lý mã giảm giá (mục 1.6), xem lượt dùng và doanh thu mang lại.

### 13.6 Kho vật tư
- Chất liệu (tờ), túi ép theo cỡ, mực (ghi lần châm mực bằng tay, kèm chi phí).
- Tự trừ khi tờ được báo đã in (gồm cả in lại). Cảnh báo dưới ngưỡng qua Telegram và trong admin.
- Nhập kho kèm giá vốn để báo cáo tính được lãi gộp.

### 13.7 Báo cáo
- Doanh thu theo ngày/tuần/tháng, theo loại sản phẩm, theo khổ; số đơn; giá trị đơn trung bình; tỉ lệ đơn hết hạn không trả tiền; tỉ lệ tiền mặt không tới nhận.
- Khách mới và khách quay lại (theo số điện thoại), tỉ lệ quay lại trong 30/90 ngày.
- Hiệu quả mã giảm giá.
- Tờ đã dùng, hao hụt do in lại, giá vốn ước tính (giấy, túi ép, mực chia đều theo tờ), lãi gộp ước tính theo khổ. Bảng này giúp chủ tiệm thấy khổ nào lãi ít khi in trên A4.
- Giờ cao điểm đặt hàng.
- Xuất CSV. Báo cáo tiền chỉ Chủ tiệm xem được.

### 13.8 Cài đặt
- Giữ các mục của v1. Thêm: giờ theo ngày và ngày nghỉ, công suất theo tờ, phương thức thanh toán, kênh thông báo và mẫu tin, ngôn ngữ bật, thời hạn lưu ảnh (ảnh thường 7 ngày, ảnh thẻ 3 ngày sau khi xong, chỉnh được), thông số ghép khổ, thiết bị in, quản lý màu và làm nét, link đánh giá Google, sao lưu ngoài server.
- Mở rộng Kiểm tra hệ thống: Imagick, hồ sơ màu sRGB, font, tần suất cron thực tế, dung lượng storage, migration đang chờ, agent online, kênh thông báo.

### 13.9 Giao diện admin
Dùng tốt trên điện thoại (chủ tiệm hay xử lý bằng điện thoại). Tiếng Việt. Giữ phong cách gọn của v1.

---

## 14. Bảo mật và quyền riêng tư

- Giữ mọi biện pháp của v1 (xem Project instructions mục 8) và bổ sung:
- CSP: chuyển script inline sang file; bỏ 'unsafe-eval' nếu heic2any và MediaPipe chạy được với 'wasm-unsafe-eval'; nếu thư viện nào bắt buộc nới lỏng thì chỉ nới đúng trang cần, ghi lý do.
- Phân quyền ở server cho mọi route admin theo vai trò; test ma trận vai trò × route.
- Token: track 128 bit (giữ), draft token (giữ), token agent băm SHA-256, mã ghép nối dùng một lần.
- Webhook SePay: giữ kiểm khoá API; thêm tuỳ chọn chỉ nhận từ danh sách IP; mọi webhook idempotent (đã có).
- Upload: giữ mã hoá lại; thêm giới hạn tổng dung lượng mỗi đơn và mỗi IP mỗi giờ.
- Dữ liệu cá nhân: số điện thoại bị che trong log và Telegram (trừ tin đơn mới cho chủ tiệm); ảnh xoá đúng hạn; trang Chính sách quyền riêng tư (5 ngôn ngữ, bản nháp) nói rõ ảnh được giữ bao lâu và để làm gì.
- Sao lưu: file sao lưu nén và mã hoá (AES-256-GCM bằng khoá trong config.php); lưu trên server (giữ 14 bản như v1), agent kéo về máy Windows hằng ngày, và tuỳ chọn đẩy lên S3-compatible (vd Cloudflare R2) bằng ký SigV4 viết bằng PHP thuần.
- docs/SECURITY.md: những gì đã làm, checklist kiểm tra hằng tháng, cách xoay vòng khoá.

---

## 15. Hiệu năng

- Trang chủ và trang đặt: tải lần đầu nhẹ, tách code theo tính năng (công cụ ảnh thẻ, collage, MediaPipe, heic2any chỉ tải khi dùng). Ảnh lazy-load. Font subset.
- Trình duyệt: xử lý ảnh trong Web Worker / OffscreenCanvas khi trình duyệt hỗ trợ; giải phóng bộ nhớ canvas sau khi dùng (v1 đã làm, giữ lại).
- Server: dựng file in và ảnh xem trước qua hàng đợi và cache; truy vấn có index; trang admin không N+1.
- Thử tải: lệnh sinh dữ liệu mẫu (5.000 đơn, 100.000 ảnh dạng bản ghi) và đo thời gian trang admin; ghi kết quả vào docs/TESTING.md.
- Lighthouse mobile như mục 0.2.

---

## 16. Vận hành trên AZDIGI

- **Gói phát hành**: scripts/build-release.sh (và GitHub Actions) tạo file zip sạch (không có test, e2e, node_modules, file dev), kèm vendor/ và asset đã build, cùng file VERSION.
- **Cài lần đầu và cập nhật**: viết lại README theo kiểu từng bước cho cPanel/DirectAdmin như v1 (README v1 rất tốt, giữ giọng văn). Cập nhật bằng cách tải zip mới lên rồi bấm "Cập nhật CSDL" trong admin; không ghi đè config.php và storage/.
- **Cron**: một cron mỗi phút (nếu hosting cho phép) chạy cron/cron.php. Bên trong tự chia lịch: hết hạn giữ chỗ, hàng đợi ghép khổ, hàng đợi thông báo, dọn ảnh, sao lưu, cảnh báo. Có khoá chống chạy chồng.
- **Cloudflare**: cập nhật hướng dẫn trong README: Cache Rules bỏ qua cache cho /api/*, /admin*, /don/*, /dat-in; Access cho /admin*; không chặn /api/agent/* và /api/webhook/*.
- **docs/RUNBOOK.md** (tiếng Việt, từng bước): web lỗi 500; cron không chạy; tiền vào không khớp; agent không in; in lệch kích thước (canh chỉnh lại); hết giấy giữa chừng; khôi phục sao lưu; tạm ngưng nhận đơn; thêm khổ mới; đổi tài khoản nhận tiền; nhân viên nghỉ việc (khoá tài khoản, thu hồi thiết bị).

---

## 17. Kiểm thử bắt buộc

- **Giữ toàn bộ 98 test v1** (sửa cho hợp mô hình mới, không xoá nếu ý nghĩa vẫn còn) và toàn bộ test Playwright.
- **Unit**: tính tiền (bậc giá, mã giảm giá, miễn phí giao, làm tròn); khung giờ theo tờ, ngày nghỉ; ghép khổ (bảng 8.3, khổ trộn, không chồng lấn, nằm trong vùng in, đường cắt thẳng); hình học cắt/xoay (đối chiếu JS–PHP bằng bộ ca chung); chuyển màu (ảnh P3 → sRGB, có và không có Imagick); VietQR (giữ); khớp tiền (giữ, thêm khoản thu thêm); thông báo (chống trùng, giờ im lặng, chọn kênh theo số); chuẩn hoá số điện thoại (giữ); migration từ dữ liệu v1.
- **Ảnh mẫu vàng (golden)**: dựng file in và tờ ghép cho các ca chuẩn rồi so điểm ảnh với ảnh mẫu (cho phép sai số nhỏ); kiểm PDF đúng kích thước trang và đúng DPI.
- **HTTP**: mọi route × (khách, sai token, nhân viên, chủ tiệm, agent, agent đã bị thu hồi) × (tính năng bật/tắt).
- **Bảo mật**: IDOR trên track/draft/agent; XSS trong tên, ghi chú, chú thích polaroid, tên file; CSRF; upload file giả ảnh, ảnh bom giải nén, SVG; brute force đăng nhập, 2FA, mã giảm giá; webhook sai khoá.
- **E2E Playwright** (5 cỡ màn hình): (1) đơn nhiều khổ từ ảnh JPEG/PNG/HEIC + mã giảm giá + VietQR + tiền về qua webhook giả; (2) ảnh thẻ với ảnh mẫu có khuôn mặt (MediaPipe chạy trong Chromium headless; nếu không chạy được thì test chế độ chỉnh tay và ghi lý do); (3) polaroid có chú thích tiếng Việt và tiếng Trung; (4) collage 4 ô; (5) sticker tròn; (6) trả tiền mặt (bật cài đặt); (7) đổi đủ 5 ngôn ngữ, không tràn ngang; (8) admin: 2FA, xử lý đơn tới hoàn tất, in lại có lý do, báo cáo, kho; (9) nhân viên không vào được trang tiền/cài đặt; (10) ghép nối agent bằng mã và nhận việc qua API (agent giả).
- **Agent** (pytest): ghép nối, hỏi việc, thuê có hạn, chất liệu sai không in, dry-run tạo đúng PDF, áp hệ số canh chỉnh, báo lỗi máy in (giả), tải sao lưu, kiểm SHA-256 khi cập nhật. CI build .exe trên Windows và chạy được lệnh `--version` và `--self-test`.
- **Truy cập**: axe trên các trang khách chính, không còn lỗi serious/critical.
- **Ảnh chụp màn hình** các trang chính ở 375 và 1366, 5 ngôn ngữ, lưu vào docs/screenshots/.

---

## 18. Tài liệu bàn giao (tiếng Việt)

- README.md (cài đặt từng bước, như v1), CLAUDE.md, CHANGELOG.md.
- docs/SPEC.md, docs/DECISIONS.md, docs/V1-AUDIT.md, docs/IMPOSITION.md, docs/I18N.md, docs/SECURITY.md, docs/TESTING.md, docs/RUNBOOK.md, docs/AGENT.md, docs/AGENT-TEST.md.
- docs/ADMIN-GUIDE.md: một ngày làm việc của chủ tiệm và nhân viên trên web và agent (nhận đơn, đổi giấy, cắt theo vạch, ép, đóng gói, giao, in lại, hoàn tiền), kèm ảnh chụp màn hình.
- docs/HANDOFF.md:
  1. Anh cần điền: tài khoản ngân hàng, SePay, Telegram, Zalo OA/ZNS, nhà cung cấp SMS, SMTP, khoá VAPID (bấm nút sinh trong admin), link đánh giá Google, link bản đồ, thông số mẫu ảnh thẻ cần kiểm tra.
  2. Việc nên hỏi kế toán/luật sư trước khi mở bán online (thủ tục thông báo website bán hàng với cơ quan quản lý thương mại điện tử, biên nhận và hoá đơn). Chỉ liệt kê câu hỏi, không kết luận pháp lý.
  3. Việc còn lại.
  4. Thứ tự gợi ý khi lên chạy thật.

---

## 19. Tiêu chí hoàn thành (QA kiểm từng dòng)

1. Toàn bộ test v1 còn ý nghĩa vẫn xanh; toàn bộ test mới xanh; PHPStan không lỗi; build agent trên Windows thành công.
2. Trên màn hình 375 px, khách đặt được một đơn gồm 3 khổ khác nhau từ ảnh JPEG, PNG và HEIC, áp mã giảm giá, thanh toán VietQR, và đơn tự chuyển sang `paid` khi webhook báo tiền về.
3. File in PDF đúng kích thước trang A4 và đúng 300 DPI; bảng 8.3 đạt; tờ ghép có vạch cắt, phần tràn và dải nhãn đúng thông số.
4. Ảnh mẫu Display P3 cho ra file in sRGB có màu khớp ảnh mẫu vàng trong sai số cho phép, cả khi có và không có Imagick.
5. Cắt thông minh giữ trọn khuôn mặt trong bộ ảnh mẫu có người.
6. Ảnh thẻ: từ ảnh mẫu tạo được bộ 3×4 nền trắng đúng thông số mẫu, ghép lên A4 có vạch cắt.
7. Polaroid có chú thích tiếng Việt, Trung, Hàn, Nga hiển thị đúng chữ trong file in; collage và sticker dựng đúng.
8. Đủ 5 ngôn ngữ ở mọi trang khách, thông báo, biên nhận; test thiếu khoá xanh; không tràn ngang ở 320 px.
9. Trả tiền mặt hoạt động đúng giới hạn và chính sách in khi bật; bị ẩn hoàn toàn khi tắt.
10. Agent (giả lập trong test): ghép nối, nhận việc, chỉ in đúng chất liệu, báo kết quả; việc hết hạn thuê quay lại hàng đợi với nhãn cảnh báo; token bị thu hồi thì bị từ chối ngay.
11. Nhân viên không xem được báo cáo tiền, giá, cài đặt; mọi tài khoản bắt buộc 2FA; mọi thao tác admin có trong nhật ký.
12. Kho tự trừ đúng số tờ (kể cả in lại); cảnh báo khi dưới ngưỡng.
13. Báo cáo doanh thu, khách quay lại và lãi gộp ước tính khớp với dữ liệu mẫu có đáp án.
14. Thông báo khách: Web Push gửi được trong test (dịch vụ push giả); driver ZNS/SMS gửi đúng định dạng tới HTTP giả; không gửi trùng; giờ im lặng đúng.
15. Không còn lỗ hổng phụ thuộc high/critical; CSP chặt hơn v1 (hoặc có ghi lý do từng chỗ nới); test IDOR/XSS/CSRF/upload xanh.
16. Lighthouse mobile trang chủ đạt mục 0.2 (hoặc ghi rõ lý do không đo được và lệnh để đo local).
17. Gói phát hành cài được trên môi trường giống shared hosting (Apache + PHP-FPM, không SSH) từ README; "Cập nhật CSDL" chạy đúng; sao lưu mã hoá tạo được và khôi phục thử thành công.
18. Đủ tài liệu mục 18; HANDOFF liệt kê đủ những gì chủ tiệm cần điền và cần thử trên máy in thật.

---

## 20. Ngoài phạm vi

- Chế độ gửi ảnh tại quầy.
- Thanh toán thẻ quốc tế, Alipay, WeChat Pay.
- Kết nối hãng giao hàng (Grab, Ahamove...). Vẫn giữ giao theo khu vực của v1.
- Tài khoản đăng nhập cho khách (đã có "Đơn của tôi" trên thiết bị).
- Ghép nhiều đơn trên cùng một tờ.
- Ứng dụng di động native (đã có PWA).
- AI chỉnh ảnh nâng cao (khử nhiễu, làm nét bằng AI, phục chế ảnh cũ).
