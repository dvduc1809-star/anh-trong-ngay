# Ghép khổ lên A4 và file in

Tài liệu cho SPEC mục 8. Mọi số liệu và hình ở đây sinh ra từ chính code (test `tests/Unit/GoldenTest.php`):
hình trong `docs/imposition/` là **ảnh mẫu vàng** — đổi thuật toán mà hình khác đi thì test báo lỗi.
Cố ý đổi thì dựng lại hình bằng:

```bash
UPDATE_GOLDEN=1 php tests/run.php Golden
```

## 1. Thông số (mỗi máy in một bộ — Quản lý › Máy in)

| Thông số | Mặc định | Ý nghĩa |
|---|---|---|
| Tờ | 210 × 297 mm | Chỉ dùng A4 |
| Lề không in được | 3 mm mỗi cạnh | Máy không in tới mép giấy ở chế độ thường |
| Dải nhãn | 5 mm ở mép dưới vùng in | Chữ: mã đơn, số tờ x/y, chất liệu, các khổ trên tờ; làn vạch cắt |
| Khe cắt | 2 mm | Khoảng giữa hai tấm |
| Phần tràn | 1 mm | Ảnh tấm in tràn lấn ra ngoài khung cắt để lệch dao không lộ viền trắng. Tối đa = nửa khe cắt |
| In không lề | Bật | Khổ không vừa vùng in (A4) in một tấm mỗi tờ bằng preset không lề. Tắt: tấm A4 in thu nhỏ, lề trắng ≥ 3 mm, khách được báo trước khi đặt |

Vùng in (đặt tấm) = 204 × 286 mm. Ghép khổ dùng **máy in mặc định**; thông số được lưu kèm từng tờ
(`print_sheets.spec`) nên đổi thông số sau đó không làm sai tờ đã ghép (bấm "Ghép lại" trong đơn nếu muốn ghép theo thông số mới).

## 2. Thuật toán (`App\Imposition`, hàm thuần)

- Xếp kiểu **cắt thẳng bằng bàn cắt** (guillotine): mọi đường cắt chạy suốt tờ hoặc suốt một khối.
- Mẹo khe cắt: cộng khe vào mỗi tấm và vào vùng in, khi đó các tấm "chạm nhau".
- Chỉ ghép trong cùng một đơn và cùng chất liệu; các khổ khác nhau trong đơn được ghép chung tờ.
- Thử nhiều ứng viên, chọn **ít tờ nhất, rồi ít đường cắt nhất**:
  1. Mỗi khổ dùng mẫu xếp tốt nhất tìm bằng quy hoạch động trên các "vị trí cắt chuẩn" (tổ hợp i·a + j·b) cho các tờ đầy; phần lẻ của mọi khổ ghép chung bằng thuật toán vùng trống.
  2. Xếp lưới đơn giản (mỗi khổ một hướng, tờ riêng) — mốc so sánh, nên kết quả **không bao giờ kém lưới**.
  3. Thuật toán vùng trống (đặt vào vùng vừa khít nhất, chia vùng còn lại bằng một nhát cắt thẳng), thử 3 cách sắp thứ tự × 3 cách chia.
- Thử cả hai hướng cho từng tấm.
- 999 tấm nhiều khổ < 2 giây (test).

### Số tấm mỗi tờ (thông số mặc định) — đạt bảng SPEC 8.3

| Khổ | SPEC tối thiểu | Đạt | Hình |
|---|---|---|---|
| 6×9 (60×90) | 9 | 9 | ![6x9](imposition/6x9.png) |
| 9×12 (90×120) | 4 | 4 | ![9x12](imposition/9x12.png) |
| 10×15 (100×150) | 3 | 3 | ![10x15](imposition/10x15.png) |
| 13×18 (130×180) | 2 | 2 | ![13x18](imposition/13x18.png) |
| 15×21 (150×210) | 1 | 1 | ![15x21](imposition/15x21.png) |
| Ảnh thẻ 3×4 | 42 | 42 | ![3x4](imposition/3x4.png) |
| Ảnh thẻ 4×6 | 18 | 18 | ![4x6](imposition/4x6.png) |
| Polaroid vuông 88×107 | 5 | 5 | ![88x107](imposition/88x107.png) |
| Polaroid mini 54×86 | 10 | 10 | ![54x86](imposition/54x86.png) |

Khổ trộn trong một đơn (10×15 ×2 + 9×12 ×1 + 6×9 ×4 giữ trọn): 2 tờ thay vì 3 tờ nếu xếp lưới từng khổ.

| Tờ 1 | Tờ 2 |
|---|---|
| ![trộn 1](imposition/tron-1.png) | ![trộn 2](imposition/tron-2.png) |

Cách đọc hình: nền xám = lề không in được và phần dưới dải nhãn; ô màu đậm = ảnh gồm phần tràn; ô nhạt bên trong = khung cắt;
nét đen ngắn ở mép = vạch cắt. Tấm "giữ trọn" (6×9 ở trên) không có phần tràn.

Test chứng minh (tests/Unit/ImpositionTest.php, SheetLayoutTest.php): đạt bảng trên; ít tờ bằng hoặc hơn lưới đơn giản
với 60 tổ hợp khổ ngẫu nhiên; không chồng lấn; nằm trong vùng in; khe cắt đủ.

## 3. Bố cục một tờ (`App\SheetLayout`, hàm thuần)

Toạ độ mm từ góc trên trái **tờ**.

- **Dịch khối tấm**: phần thừa của vùng in theo chiều ngang được chia đều hai bên (tối đa 5 mm mỗi bên) nếu mỗi bên đủ chỗ cho phần tràn + vạch cắt; nếu không thì dồn hết sang trái để mép trái có chỗ vẽ vạch. Chiều dọc dịch xuống tối đa 5 mm.
- **Phần tràn** (chỉ tấm in tràn): 1 mm mỗi phía, không quá nửa khe cắt (hai tấm cạnh nhau không đè nhau),
  **không lấn xuống dải nhãn**, và bỏ ở cạnh ngoài sát mép vùng in nếu bỏ đi thì có chỗ vẽ vạch cắt
  (vạch cắt đúng chỗ quan trọng hơn 1 mm dự phòng ở một cạnh).
- **Vạch cắt**: đoạn ngắn (1–4 mm) ở mép vùng in, thẳng hàng với mọi đường cắt (mép khung cắt của mọi tấm),
  cách ảnh ≥ 0,5 mm, **không bao giờ đè lên ảnh**.
  - Đường cắt dọc: luôn có vạch trong **làn vạch cắt** của dải nhãn (0,5–2 mm dưới đáy vùng đặt tấm) và ở mép trên nếu còn chỗ.
  - Đường cắt ngang: vạch ở mép trái và/hoặc phải nếu còn chỗ. Với mọi khổ trong bảng trên, mọi đường cắt đều có vạch;
    với khổ trộn ngẫu nhiên, test yêu cầu ≥ 97 % đường cắt có vạch (chỉ thiếu khi tấm sát cả hai mép trái-phải với phần thừa < 1,5 mm —
    khi đó cắt đường đó sau cùng, theo mép khung của tấm bên cạnh).
- **Dải nhãn**: chữ Helvetica 6 pt, không dấu (xem DECISIONS D-024), chân chữ cách mép dưới vùng in 0,8 mm,
  ví dụ `IA-0012  |  To 2/5  |  Giay anh bong A4  |  10x15 x3, 6x9 x2`. Tờ in lại ghi `IN LAI #n`.
- **Tấm không vừa vùng in (A4)**: một tấm mỗi tờ, không vạch cắt, không dải nhãn. Không lề: phủ cả tờ 210×297.
  Tắt không lề: thu nhỏ giữ tỉ lệ, đặt giữa, lề ≥ lề máy.

## 4. File in (`App\PrintFiles`, `App\Pdf`)

- Mỗi đơn **một PDF**, mỗi trang là một tờ A4 đúng **210 × 297 mm** (595,28 × 841,89 pt).
- Mỗi tấm là một ảnh JPEG chất lượng 95, đúng **300 DPI** theo điểm ảnh (số điểm ảnh = mm ÷ 25,4 × 300, làm tròn),
  dựng sẵn đúng hướng ô trên tờ (xoay 90° theo chiều kim đồng hồ khi cần), kèm phần tràn. Nhiều tấm giống nhau (cùng dòng, cùng ô, cùng phần tràn) chỉ nhúng **một lần** trong PDF.
- Phần tràn lấy thêm ảnh quanh khung cắt khách chọn; khung cắt sát mép ảnh thì phóng nhẹ quanh tâm (≈1–2 %) — `Images::bleedSource`.
- Vạch cắt là **nét vector** dày 0,1 mm; chữ dải nhãn là chữ vector.
- Bộ ghi PDF tự viết (`App\Pdf`, D-023), không cần thư viện ngoài; kiểm bằng `qpdf --check` và `pdfinfo` trong test.
- Ngoài PDF cả đơn: PDF từng tờ (`/admin/to/<id>.pdf`, dùng để in lại và cho agent) và ảnh xem trước 3 px/mm (`/admin/to/<id>.png`).
- Tệp nằm trong `storage/print/<mã số đơn>/` và **bị xoá cùng lúc với ảnh** (sau 7 ngày, `Orders::cleanup`).
- Zip ảnh rời của v1 giữ nguyên; `PHIEU-IN.txt` có thêm danh sách tờ ghép (số tờ theo chất liệu, khổ trên từng tờ, trạng thái, lý do in lại).

### Hàng đợi

1. Đơn sang `paid` → `PrintFiles::enqueue()` thêm việc `print_file` vào bảng `jobs` (mỗi đơn tối đa một việc đang chờ) và đặt `orders.print_state = queued`.
2. Cron mỗi lượt chạy `Jobs::run()` tối đa ~50 giây (biến môi trường `INANH_JOB_SECONDS` để đổi). Việc tạo file in làm từng bước:
   lập tờ (`print_sheets`) → dựng ảnh từng tấm → ghi PDF. Hết giờ thì lượt sau làm tiếp (không tính là lỗi). Tệp đã dựng được dùng lại.
3. Lỗi thì thử lại sau 1, 5, 15, 60 phút; quá 5 lần thì đơn hiện `print_state = error` kèm lỗi trong trang chi tiết đơn.
4. Khoá chống chạy trùng: `GET_LOCK('inanh_jobs')` cho cả hàng đợi, `GET_LOCK('inanh_print_<mã số đơn>')` cho từng đơn
   (admin bấm "Tạo file in ngay" hoặc tải PDF khi cron đang tạo cùng đơn thì được báo "đang tạo").
5. Sửa đơn → bỏ tờ và tệp cũ, tạo lại. Chủ tiệm bấm "Ghép lại" (chỉ khi chưa có tờ nào đã in) để ghép theo thông số máy in hiện tại.

### Tờ in và in lại

- Trạng thái tờ: Chờ in → Đang in → Đã in, hoặc Lỗi. Admin đổi tay (in tay); agent báo về từ giai đoạn 9.
- **In lại tờ**: bắt buộc ghi lý do; tạo tờ mới (`kind = reprint`, `reprint_of` = tờ gốc), giữ đúng bố cục.
- **In lại một số tấm của một dòng**: bắt buộc lý do; ghép các tấm đó thành tờ in lại mới.
- Mọi thay đổi ghi vào lịch sử đơn (`order_events`).

## 5. Canh chỉnh máy in (`App\Calibration`)

Trang canh chỉnh (Quản lý › Máy in › Tải trang canh chỉnh): thước ngang **A** và thước dọc **B** dài đúng 100 mm,
dấu chữ thập ở 4 góc (tâm cách mép tờ 15 mm), hướng dẫn đo bằng 5 ngôn ngữ (khối chữ dựng sẵn, D-024).
In ở chế độ thường, tỉ lệ 100% (agent in trang này **không** áp hệ số canh chỉnh).

Chủ tiệm đo: A, B (mm), C = mép trái tờ → tâm chữ thập trên-trái, D = mép trên tờ → tâm đó. Mô hình mỗi trục:

```
vị trí in thực = k · p + c        k = A / 100,  c = C − k · 15
agent vẽ điểm p tại p' = p · scale + offset,   scale = 100 / A,   offset = −c / k
```

(trục dọc tương tự với B, D). Lưu vào `printers.scale_x/scale_y/offset_x_mm/offset_y_mm`; `Calibration::apply()` là công thức chuẩn
để agent Python làm theo (test chứng minh áp hệ số thì điểm in ra đúng chỗ). Số đo ngoài 95–105 mm (A, B) hoặc 8–22 mm (C, D) bị từ chối
vì gần như chắc chắn in sai tỉ lệ hoặc đo nhầm.
