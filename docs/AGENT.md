# Cài agent in tự động (máy tính Windows ở quầy)

Agent là phần mềm nhỏ chạy trên máy Windows 10/11 nối với máy in **Epson L8050**. Nó hỏi web mỗi 10 giây, nhận tờ in A4 của các đơn đã thanh toán, in **đúng kích thước thật** (áp số đo canh chỉnh của máy in), rồi báo kết quả về web. Anh chỉ còn cắt theo vạch và đóng gói.

> Chưa cài agent thì vẫn in tay được như trước: trang đơn › **Tải PDF in cả đơn**, in ở chế độ "Actual size / 100 %".

## 1. Chuẩn bị máy in trên Windows (một lần)

1. Cài driver Epson L8050 bản mới nhất từ trang Epson (có kèm "EPSON Status Monitor" để Windows biết máy in hết giấy / kẹt giấy).
2. Mở **Settings › Bluetooth & devices › Printers & scanners**. Máy in thường tên **Epson L8050 Series**.
3. Đặt **preset bình thường** cho máy in này: chọn máy in › **Printing preferences**:
   - Paper Size: **A4 210 x 297 mm**; Orientation: **Portrait** (dọc).
   - Paper Type: giấy ảnh anh dùng (vd *Epson Premium Glossy*); Quality: *High*.
   - **Tắt** "Borderless", **tắt** mọi tuỳ chọn tự phóng to / thu nhỏ ("Reduce/Enlarge", "Fit to Page").
   - Bấm **OK**.
4. Tạo **máy in thứ hai cho in không lề** (để agent in tờ A4 nguyên tờ không viền trắng):
   - Printers & scanners › **Add device** › *The printer that I want isn't listed* › **Add a local printer…** › *Use an existing port* (chọn đúng cổng USB của máy in, vd `USB001`) › chọn driver Epson L8050 › *Use the driver that is currently installed* › đặt tên **Epson L8050 Khong le**.
   - Printing preferences của máy in mới: giống bước 3 nhưng **bật Borderless**. Bấm OK.
5. In thử một trang từ Windows ở cả hai máy in để chắc chắn chạy được.

## 2. Tạo thiết bị trên web

1. Vào **Quản lý › Thiết bị in** (chỉ tài khoản chủ tiệm).
2. Ô **Tên thiết bị**: vd *Máy tính quầy*; **Máy in**: máy in mặc định (hoặc máy in đã tạo ở trang Máy in). Bấm **Tạo thiết bị và mã ghép nối**.
3. Trang hiện **địa chỉ web**, **mã ghép nối** (vd `K7QH-3MZP`) và **mã QR**. Mã dùng **một lần** và hết hạn sau **10 phút** — hết hạn thì bấm "Tạo mã ghép nối mới".

## 3. Cài agent trên máy Windows

1. Tải tệp **AnhTrongNgayAgent.exe** (bản đã qua kiểm tra: GitHub › Actions › lần chạy CI mới nhất của `main` › Artifacts › *agent-exe*; hoặc bản anh đã công bố trong Quản lý › Thiết bị in).
2. Chép vào một thư mục cố định, vd `C:\AnhTrongNgay\AnhTrongNgayAgent.exe`, rồi chạy. Windows SmartScreen có thể hỏi (tệp chưa ký số): bấm *More info › Run anyway*.
3. Cửa sổ **Ghép nối với web** hiện ra: nhập **Địa chỉ web** (vd `https://anhtrongngay.vn`) và **mã ghép nối**, hoặc dán nguyên chuỗi `ATN-PAIR|…` (chép từ ô dưới mã trên web). Bấm **Ghép nối**.
4. Bấm **Cài đặt…**:
   - *Máy in cho tờ thường*: chọn **Epson L8050 Series**.
   - *Máy in cho tờ không lề*: chọn **Epson L8050 Khong le**.
   - Tick **Tự chạy khi Windows khởi động** (agent mở thu nhỏ xuống khay hệ thống cạnh đồng hồ).
   - *Thư mục lưu bản sao lưu*: để mặc định hoặc chọn ổ khác / thư mục đồng bộ (OneDrive, Google Drive…). Agent giữ 30 bản gần nhất.
   - Bấm **Lưu**.
5. Chọn **Chất liệu đang nạp** (vd *Giấy ảnh bóng A4*) rồi bấm **Tiếp tục**.

Token của thiết bị được lưu mã hoá bằng Windows (DPAPI) trong `%APPDATA%\AnhTrongNgayAgent` — chép sang máy khác không dùng được, phải ghép nối lại.

## 4. Canh chỉnh máy in (bắt buộc trước khi bật chế độ Tự động)

1. Trên agent bấm **In trang canh chỉnh** (in "thô", không áp số đo cũ).
2. Đo bằng thước kẻ (thước thép tốt nhất) theo hướng dẫn in trên trang: **A** (thước ngang), **B** (thước dọc), **C**, **D** (mép giấy tới tâm chữ thập trên-trái).
3. Vào **Quản lý › Máy in** › khối *Canh chỉnh* › nhập A, B, C, D › **Lưu số đo**.
4. Agent tự nhận số đo trong vòng 10 phút (hoặc tắt / mở lại agent). Từ đó nút **Tự động** dùng được.

## 5. Dùng hằng ngày

- **Chế độ**:
  - **Hỏi trước** (mặc định): danh sách tờ chờ in hiện trong cửa sổ; chọn tờ rồi bấm **In tờ đã chọn** hoặc **In tất cả**.
  - **Tự động**: trong giờ mở cửa, agent tự in tờ mới (đơn gấp trước). Ngoài giờ không in.
  - **Tạm dừng**: không in gì (vd đang thay mực).
  - Đổi nhanh bằng chuột phải vào biểu tượng ở khay hệ thống.
- **Đổi giấy**: agent chỉ in tờ đúng **chất liệu đang nạp**. Khi có tờ Decal chờ, agent và Telegram báo *"Có 3 tờ Decal chờ — đổi giấy…"*: nạp decal, chọn *Decal A4* trong ô chất liệu, bấm **Tiếp tục**. Xong thì đổi lại giấy ảnh, chọn lại, bấm **Tiếp tục**.
- **Tờ ghi "Có thể đã in một phần"**: agent đã nhận tờ nhưng không báo được kết quả (mất điện, tắt máy…). Agent **không tự in lại** tờ này. Kiểm tra khay giấy: nếu chưa in hoặc in hỏng thì chọn tờ và bấm In (agent hỏi lại để xác nhận), hoặc bấm *Đã kiểm tra, cho agent in lại* trong trang đơn trên web; nếu đã in đẹp thì đánh dấu "Đã in" trong trang đơn.
- **Máy in báo lỗi** (hết giấy, kẹt giấy, offline): tờ chưa gửi được sẽ tự trả về hàng đợi; tờ đang in mà lỗi được đánh dấu *Lỗi* trên web và báo Telegram — xử lý máy in rồi in lại tờ đó trong trang đơn.
- Agent mất kết nối quá 10 phút trong giờ mở cửa → Telegram báo; kết nối lại → báo "đã kết nối lại".

## 6. Cập nhật agent

1. Tải bản mới (*agent-exe* trong GitHub Actions), vào **Quản lý › Thiết bị in › Bản agent mới**, nhập số phiên bản (xem bằng `AnhTrongNgayAgent.exe --version`) và chọn tệp, bấm **Tải lên và công bố**. Hosting giới hạn cỡ tải lên thì chép tệp bằng Trình quản lý tệp / FTP vào thư mục `storage/agent/` rồi chọn ở ô *Tệp đã có*.
2. Agent thấy bản mới sẽ hiện thanh **Có bản agent mới** → bấm **Cập nhật**: agent tải, **kiểm mã SHA-256**, tự thay và mở lại. *Bỏ qua bản này* thì không hỏi lại bản đó.

## 7. Thu hồi / đổi máy tính

- Máy tính hỏng, bị mất, nhân viên nghỉ việc: **Quản lý › Thiết bị in › Thu hồi**. Agent trên máy đó bị từ chối ngay; tờ nó đang in dở trở về hàng đợi với nhãn kiểm tra.
- Cài agent trên máy mới: tạo thiết bị mới (hoặc *Ghép nối lại (mã mới)* cho thiết bị cũ — token cũ hết dùng được).

## 8. Chạy thử không cần in (lần cài đầu)

- Cài đặt › tick **Chạy thử: ghi PDF ra thư mục thay vì in**. Mỗi tờ "in" ra 3 tệp: PDF gốc, PDF **đã áp canh chỉnh** (đúng như sẽ in) và tệp `.json` mô tả lệnh in. Trên web tờ được đánh dấu "Đã in" như thật — chỉ dùng với đơn thử.
- Dòng lệnh (cho người kỹ thuật): `AnhTrongNgayAgent.exe --self-test` (tự kiểm tra), `--version`, `--dry-run C:\in-thu`, `--headless`, `--pair MA --url https://…`.

## 9. Gỡ lỗi nhanh

| Hiện tượng | Cách xử lý |
| --- | --- |
| "Server từ chối agent" | Thiết bị đã bị thu hồi hoặc ghép nối lại ở máy khác → tạo mã mới, bấm Ghép nối… |
| "Khổ giấy trong cài đặt máy in là … không phải A4" | Sửa Printing preferences của máy in đó về A4, dọc (mục 1). |
| "Chưa chọn máy in không lề" | Cài đặt… › chọn *Máy in cho tờ không lề* (mục 1.4). |
| "Mất kết nối tới web" | Kiểm tra mạng / web còn chạy; agent tự thử lại (tối đa mỗi phút). |
| In lệch / sai kích thước | In lại trang canh chỉnh, đo lại, nhập lại (mục 4). Kiểm tra preset không bật "Fit to page". |
| Nhật ký chi tiết | `%APPDATA%\AnhTrongNgayAgent\agent.log` (không chứa token). |
