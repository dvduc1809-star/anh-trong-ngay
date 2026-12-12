# Tiến độ

Mỗi phiên chat làm một giai đoạn (xem mục 5 của chỉ dẫn project). Phiên mới: đọc file này, `CLAUDE.md`, `docs/DECISIONS.md` rồi làm **giai đoạn chưa xong sớm nhất**.

| GĐ | Nội dung | Trạng thái |
| --- | --- | --- |
| 1 | Nền tảng: import v1, môi trường, test v1 xanh, CI, migration, CLAUDE.md, V1-AUDIT | **Xong** (11/12/2026) |
| 2 | Mô hình đơn mới: danh mục, khổ, chất liệu, tuỳ chọn, đơn nhiều dòng, giá bậc, mã giảm giá, công suất theo tờ | **Xong** (11/12/2026) |
| 3 | Ghép khổ A4, PDF in, vạch cắt, trang canh chỉnh | **Xong** (11/12/2026) — PR #3 vào nhánh giai đoạn 2 (xem lưu ý) |
| 4 | Chất lượng ảnh: màu, cắt thông minh, chỉnh ảnh, xem trước bản in | **Xong** (11/12/2026) — PR #4 vào nhánh giai đoạn 3 (xem lưu ý) |
| 5 | 5 ngôn ngữ, font, khách nước ngoài, trả tiền mặt | **Xong** (11/12/2026) — PR #7 vào nhánh giai đoạn 4 (xem lưu ý) |
| 6 | Ảnh thẻ | **Xong** (11/12/2026) — PR #8 vào nhánh giai đoạn 5 (xem lưu ý) |
| 7 | Polaroid, collage, sticker | **Xong** (12/12/2026) — PR #9 vào nhánh giai đoạn 6 (xem lưu ý) |
| 8 | Thông báo khách + Telegram + admin tự làm mới | **Xong** (12/12/2026) — PR vào nhánh giai đoạn 7 (xem lưu ý) |
| 9 | Agent in tự động + API agent | **Xong** (12/12/2026) — PR #11 vào nhánh giai đoạn 8 (xem lưu ý) |
| 10 | Admin: nhân viên, 2FA, nhật ký, đơn, hàng chờ in, khách, sản phẩm, khuyến mãi, kho, báo cáo, cài đặt | Chưa làm — **làm tiếp theo** |
| 11 | Bảo mật & hiệu năng | Chưa làm |
| 12 | Vận hành: gói phát hành, cài/cập nhật AZDIGI, cron, sao lưu mã hoá, RUNBOOK | Chưa làm |
| 13 | QA độc lập (không sửa code) | Chưa làm |
| 14 | Sửa lỗi theo QA, hoàn thiện HANDOFF/ADMIN-GUIDE, báo cáo cuối | Chưa làm |

---

## Giai đoạn 9 · Agent in tự động + API agent (xong)

### Đã làm (SPEC 12, 10.2, 14, 17)
- Migration 0014: bảng `agents` (thiết bị in: mã ghép nối băm + hạn, token băm SHA-256 + 4 ký tự cuối, thu hồi, trạng thái agent báo về, cảnh báo đã gửi), `agent_events` (nhật ký, không xoá), cột `print_sheets.agent_id / lease_until / needs_check`. Chạy lại được, đúng trên dữ liệu mẫu v1.
- `App\Agents`: tạo thiết bị, mã 8 ký tự dùng một lần 10 phút, ghép nối → token, xác thực (Bearer / X-Agent-Token), thu hồi (tờ đang giữ về hàng đợi có nhãn), `poll` (trạng thái + tờ đúng chất liệu + chất liệu khác đang chờ + Telegram "đổi giấy" một lần mỗi đợt), `claim` (thuê có hạn, đúng chất liệu, Tự động cần canh chỉnh + giờ mở cửa, tờ cần kiểm tra chỉ khi người vận hành xác nhận; đơn → "Đang in"), `report` (đã in / lỗi, nhận cả báo trễ; mọi tờ gốc đã in → đơn "Đã in"), `giveBack`, `expireLeases` + `checkOffline` (cron), `clearCheck`, công bố bản agent (SHA-256), bản sao lưu mới nhất. `Schedule::isOpen/openNow/todayHours`. `ShopAlerts`: mất kết nối / kết nối lại, đổi giấy, hết hạn thuê.
- API `/api/agent/*` (`Controllers\AgentApi`): pair, config, poll, claim, sheets/{id}.pdf, result, release, calibration.pdf, backup, backup/{tên}, release, release/file — chỉ HTTPS (ngoài dev), giới hạn số lần gọi, nhật ký.
- Admin › **Thiết bị in** (chủ tiệm): tạo, mã + QR (`admin-agents.js`, qrcode.js tự host), trạng thái, nhật ký, sửa, thu hồi, tải lên / công bố bản agent. Trang đơn: "Agent … đang in", nhãn "Có thể đã in một phần" + nút "Đã kiểm tra, cho agent in lại" (mọi vai trò). Menu, liên kết từ trang Máy in, Kiểm tra hệ thống dòng "Agent in tự động".
- **Agent** (`agent/`, Python 3.12, phiên bản 1.0.0): bộ máy `engine.py` (3 chế độ, chất liệu + "Tiếp tục", thuê có hạn, trả tờ khi chưa gửi được, báo lỗi khi đã gửi, giữ kết quả khi mất mạng, sao lưu hằng ngày giữ 30 bản, kiểm bản mới), in GDI + PDFium áp hệ số canh chỉnh và kiểm preset A4 (`printing.py`, `placement.py`), chạy thử ghi PDF gốc + PDF đã áp canh chỉnh + JSON, token DPAPI, chỉ HTTPS không theo chuyển hướng, tự cập nhật kiểm SHA-256 (tệp .cmd thay thế), tự chạy cùng Windows, giao diện tkinter tiếng Việt + khay hệ thống (Shell_NotifyIcon), `--self-test` (gồm in thật qua spooler ra "Microsoft Print to PDF" rồi đo lại ô mẫu), PyInstaller `agent.spec` một tệp có biểu tượng.
- CI: job Windows chạy pytest, pip-audit, build .exe, chạy chính .exe `--version` / `--self-test` (đọc tệp `--report`, có giới hạn thời gian), lưu artifact `agent-exe`. Gói phát hành kèm docs/AGENT.md, AGENT-TEST.md.
- Tài liệu: DECISIONS D-068…D-071, **docs/AGENT.md** (cài từng bước, 2 máy in Windows cho preset thường / không lề, canh chỉnh, dùng hằng ngày, cập nhật, thu hồi, gỡ lỗi), **docs/AGENT-TEST.md** (checklist máy in thật), HANDOFF, CHANGELOG, CLAUDE.md.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick; Python 3.12)
- `php tests/run.php`: **329 test đạt, 0 lỗi** (59.728 phép kiểm) — mới: AgentsTest (13: mã / hàm thuần cảnh báo / giờ mở cửa; ghép nối một lần, hết hạn, chỉ lưu băm, ghép lại thay token; xác thực + thu hồi; luồng hỏi việc → nhận → báo đã in, đơn Đang in → Đã in, không lộ số điện thoại; chỉ đúng chất liệu + Telegram đổi giấy một lần; hết hạn thuê → nhãn kiểm tra, Tự động không in lại, xác nhận / admin xác nhận, báo trễ; Tự động cần canh chỉnh + giờ mở cửa, Tạm dừng, trả lại tờ, báo lỗi → Telegram; thu hồi khi đang giữ tờ, IDOR giữa hai agent; mất kết nối > 10 phút báo một lần + kết nối lại + ngoài giờ không báo; kiểm dữ liệu trạng thái; cấu hình theo máy in gắn với thiết bị; công bố bản agent; sao lưu), AgentHttpTest (7: mọi route × không token / sai token / thu hồi; ghép nối sai / đã dùng / quá số lần; luồng đầy đủ qua HTTP + IDOR agent khác + sai chất liệu + chưa canh chỉnh; canh chỉnh, sao lưu bật / tắt + SHA-256, bản cập nhật; admin khách / nhân viên 403 / CSRF / XSS tên / mã hiện một lần / thu hồi có hiệu lực ngay; tải lên .exe kiểm phiên bản + tệp; trang đơn tờ agent + xác nhận). MigratorTest kiểm bảng / cột mới.
- `php scripts/check-i18n.php`: OK, 5 ngôn ngữ × 483 khoá (giai đoạn này không thêm chuỗi trang khách; admin và agent tiếng Việt).
- `npx playwright test`: **199 đạt**, 66 bỏ qua ở 5 cỡ màn hình — mới `e2e/agent.spec.js` (SPEC 17 E2E-10: tạo thiết bị bằng bàn phím, mã + QR vẽ được, agent giả ghép nối / hỏi việc / nhận tờ / tải PDF / báo đã in qua API, trang đơn hiện agent đang in, thu hồi có hộp xác nhận và agent bị từ chối ngay, không tràn ngang, không lỗi console; tên trống báo lỗi).
- Agent `python -m pytest` (Linux + Xvfb): **47 đạt**, 1 bỏ qua (DPAPI chỉ Windows) — hình học in (A4 đúng ≤ 1 điểm ảnh ở 300–5760 DPI, khớp mô hình canh chỉnh của web, từ chối hệ số / preset không an toàn), PDF đã áp canh chỉnh (đo lại ô mẫu sau khi dựng bằng PDFium), GDI với pywin32 giả (khung vẽ, đúng máy in thường / không lề, offline / không phải A4 → không gửi, lỗi giữa chừng → báo lỗi, theo dõi hàng đợi), API thật qua HTTP (Bearer, không theo chuyển hướng, SHA-256), bộ máy với server giả (mọi quy tắc SPEC 12.3), DPAPI / không lưu chữ thường, sao lưu giữ 30 bản, cập nhật, giao diện tkinter, dòng lệnh, tự kiểm tra. Trên CI Windows: chạy thêm DPAPI, giao diện và in thật ra "Microsoft Print to PDF".
- PHPStan (CI, bản mới nhất): không lỗi.

### Kết quả CI
- PR #11, commit e389d74: **xanh toàn bộ** — PHP 8.1 (không Imagick) / 8.4 (Imagick) / 8.5 + MariaDB 10.11, PHP 8.4 + MySQL 8, PHPStan · khoá dịch · composer/npm audit, Playwright 5 cỡ màn hình, gói phát hành, **Agent Windows**: pytest 47 đạt (gồm DPAPI, giao diện), pip-audit không lỗ hổng, build `AnhTrongNgayAgent.exe` (artifact `agent-exe`), chạy chính tệp .exe: `--version` = 1.0.0, `--self-test` ĐẠT — in thật qua spooler Windows ra "Microsoft Print to PDF" ở 600 DPI, ô mẫu 10 mm đo lại được 9,91 × 10,16 mm tại (50,04; 59,94) mm (sai số do ảnh mẫu 100 DPI, < 0,2 mm).
- Lần chạy đầu đỏ ở tự kiểm tra: máy CI mặc định khổ **Letter** — agent đã dừng đúng ("không phải A4"); tự kiểm tra nay ép A4 riêng cho "Microsoft Print to PDF" (in thật vẫn giữ preset của chủ tiệm và kiểm A4). Lần hai treo ở bước chạy .exe (`Start-Process -Wait` chờ cả tiến trình con) → chờ đúng tiến trình, giới hạn 3 phút.

### Lưu ý cho phiên sau
- **PR #2, #3, #4, #7, #8, #9, #10 và #11 (giai đoạn 9) chưa merge** (bước merge tự động bị kiểm tra an toàn chặn). PR #11 mở vào `feat/stage-8-notifications`. Nếu `main` chưa có giai đoạn 9 thì tạo nhánh giai đoạn 10 từ `feat/stage-9-agent` và mở PR vào nhánh đó.
- Migration tiếp theo: **0015**.
- Giai đoạn 10 (admin): **Hàng chờ in** (SPEC 13.2) dùng `Agents::available()` / `waitingByMedia()` (nhóm theo chất liệu, tờ chờ / đang in / lỗi / cần kiểm tra, gấp) + "gửi tờ cho agent" (= để `queued`) / "tải về in tay" (= `AdminPrint::sheetPdf` rồi đánh dấu); quyền nhân viên với Thiết bị in (hiện chỉ chủ tiệm); nhật ký thao tác nên gộp `agent_events` (thiết bị in) và ghi thay đổi ở trang Thiết bị in; giao diện sửa `agent_lease_min`; trừ kho theo tờ khi agent báo đã in (`Agents::report`).
- Giai đoạn 11 (bảo mật): `views/admin/agents.php` không còn script nội dòng; khi siết CSP kiểm lại `admin-agents.js`. Thêm vào SECURITY.md: token agent băm SHA-256, mã ghép nối 40 bit + giới hạn 10 lần / IP / giờ, DPAPI.
- Giai đoạn 12 (vận hành): mã hoá bản sao lưu (agent chỉ tải tệp — nếu đổi đuôi tên tệp thì sửa `Agents::backupPath`, route `/api/agent/backup/…` và `agent/atn_agent/backup.py::NAME_RE`). RUNBOOK mục "agent không in" dẫn tới docs/AGENT.md mục 9.
- Agent: đổi API thì sửa cả `agent/tests/conftest.py::FakeServer`. Tăng `agent/atn_agent/__init__.py::__version__` mỗi lần phát hành agent.

---

## Giai đoạn 8 · Thông báo khách, Telegram, admin tự làm mới (xong)

### Đã làm (SPEC 3.7, 3.9, 10, 13.8)
- Migration 0013: bảng `notifications` (hàng đợi + nhật ký, khoá `dedupe` UNIQUE), `push_subscriptions`, `notify_templates`; cột `orders.notify`, `admins.alert_sound / alert_browser`. Chạy lại được, đúng trên dữ liệu mẫu v1.
- `App\Notify`: chọn kênh theo số / email (`offered`, `chosen`), giờ im lặng + tin khẩn + khung giờ ZNS (`sendAt`, hàm thuần), mẫu tin (từ điển `ntf.*` hoặc bản chủ tiệm sửa), xếp tin trong cùng giao dịch `Orders::transition` (đã nhận tiền, hết hạn, sẵn sàng, đang giao, hoàn tất), đơn tiền mặt, sửa đơn (cần thu thêm / sẽ hoàn), cron báo "sắp hết hạn" ≤ 5 phút; gửi có thuê / thử lại 1-5-15-60 phút / tối đa 5 lần; che số điện thoại, email sau khi gửi; dọn nhật ký 90 ngày; gửi ngay sau khi trả trang trên PHP-FPM / LiteSpeed.
- Kênh (`src/Channels/`): **WebPush** (RFC 8291 + VAPID ES256 bằng OpenSSL thuần, chỉ máy chủ push của trình duyệt lớn — chống SSRF, 404/410 xoá đăng ký), **Zns** (mẫu + tham số khai báo, tự làm mới token, số 84…), **Sms** (eSMS.vn + HTTP chung, tin không dấu), **Mailer** (SMTP tự viết: SSL / STARTTLS, AUTH LOGIN, UTF-8). `HttpClient` (một chỗ gọi mạng, giả được trong test). `Crypto` + `Settings::secret/setSecret`: bí mật lưu mã hoá AES-256-GCM.
- Telegram: nhiều chat ID, gửi qua hàng đợi; `ShopAlerts`: tờ in lỗi, tạo file in lỗi, cron không chạy (kiểm khi admin mở / tự làm mới), sao lưu lỗi (cron bắt lỗi, báo một lần mỗi ngày).
- Khách: ô chọn Zalo / SMS / Email ở trang đặt (theo số điện thoại và email, mặc định Zalo hoặc SMS + email); trang theo dõi có khối "Bật thông báo" (Web Push qua `sw.js`, bấm thông báo mở đúng đơn; iPhone: hướng dẫn "Thêm vào MH chính"; manifest riêng mỗi đơn). API `POST/DELETE /api/orders/{track}/push`. 33 khoá dịch mới × 5 ngôn ngữ + đoạn thông báo trong trang quyền riêng tư.
- Admin: trang **Thông báo** (`/admin/thong-bao`, chỉ chủ tiệm) — Telegram, giờ im lặng, Web Push (tạo khoá, gửi thử tới trình duyệt này), email, ZNS, SMS, nút "Gửi thử" từng kênh, mẫu tin 9 sự kiện × 5 ngôn ngữ, nhật ký có lọc. Đơn hàng **tự làm mới mỗi 15 giây** (`/admin/api/don`, phần danh sách `orders_list.php`), "ting" Web Audio + thông báo trình duyệt khi có đơn mới đã thanh toán, bật/tắt theo tài khoản (`/admin/canh-bao`). Chi tiết đơn: kênh khách chọn + thông báo đã gửi. Kiểm tra hệ thống: dòng "Kênh thông báo". Khối Telegram cũ ở Cài đặt thay bằng liên kết.
- Tài liệu: DECISIONS D-057…D-067, CHANGELOG, HANDOFF (mục "Anh cần điền" cho từng kênh, việc cần thử với tài khoản thật), I18N, CLAUDE.md.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **309 test đạt, 0 lỗi** (59.343 phép kiểm) — mới: NotifyTest (24: mã hoá bí mật, chọn kênh, giờ im lặng / ZNS, bỏ dấu SMS, chống trùng, sự kiện theo trạng thái, eSMS tới HTTP giả + che số, thử lại 1-5-15-60 rồi lỗi hẳn, giờ im lặng end-to-end, sắp hết hạn + bỏ qua khi đã trả, tiền mặt / thu thêm / hoàn, mẫu sửa + mẫu trống, ZNS làm mới token, ZNS ban đêm, SMTP với máy chủ giả + sai mật khẩu + mất kết nối, chống chèn header, Web Push: SSRF, giải mã RFC 8291, chữ ký VAPID, 410 xoá đăng ký, Telegram nhiều chat / 403 / 429, cảnh báo tiệm, dọn dẹp), NotifyHttpTest (10: phân quyền chủ tiệm / nhân viên / khách, CSRF, bí mật không lộ, kiểm dữ liệu từng kênh, mẫu tin, gửi thử, API Web Push: tắt / sai token / SSRF / tối đa 5 / đơn huỷ / tắt, manifest riêng, kênh lưu khi đặt, tự làm mới + mốc + XSS, tuỳ chọn cảnh báo, chi tiết đơn).
- `php scripts/check-i18n.php`: OK, 5 ngôn ngữ × 483 khoá.
- `npx playwright test`: **189 đạt**, 66 bỏ qua ở 5 cỡ màn hình — mới `e2e/notify.spec.js` (chọn kênh theo số / email và lưu vào đơn; bật / tắt Web Push với dịch vụ push giả, bằng bàn phím; iPhone hướng dẫn + manifest; khối push 5 ngôn ngữ không tràn; admin tự làm mới + "ting" + thông báo trình duyệt + nhớ tuỳ chọn + hộp xác nhận; trang Thông báo mọi cỡ màn hình, tạo khoá VAPID, sửa mẫu).
- PHPStan 2.4.0 tại chỗ: không lỗi.
- CI GitHub Actions: xem mục "Kết quả CI" ngay dưới.

### Kết quả CI
- PR #10, commit a37a0e2: **xanh toàn bộ** — PHP 8.1 (không Imagick) / 8.4 (Imagick) / 8.5 + MariaDB 10.11, PHP 8.4 + MySQL 8, PHPStan · khoá dịch · composer/npm audit, Playwright 5 cỡ màn hình, gói phát hành.
- Lần chạy đầu đỏ ở PHPStan (bản trên CI mới hơn bản tại chỗ): 3 chỗ trong `Notify` / `Zns` — đã sửa. Từ nay chạy PHPStan tại chỗ bằng bản mới nhất (lệnh trong CLAUDE.md).

### Lưu ý cho phiên sau
- **Các PR #2, #3, #4, #7, #8, #9 và #10 (giai đoạn 8) vẫn chưa merge** (bước merge tự động bị kiểm tra an toàn chặn). PR #10 mở vào `feat/stage-7-polaroid-collage-sticker`. Nếu `main` chưa có giai đoạn 8 thì tạo nhánh giai đoạn 9 từ `feat/stage-8-notifications` và mở PR vào nhánh đó.
- Migration tiếp theo: **0014**.
- Giai đoạn 9 (agent): cảnh báo Telegram "agent mất kết nối > 10 phút trong giờ mở cửa" — dùng `Telegram::send()` / thêm hàm vào `ShopAlerts` (D-065); Kiểm tra hệ thống thêm "agent online". Gọi mạng (nếu có) qua `HttpClient`.
- Giai đoạn 10 (admin): cảnh báo "chất liệu sắp hết" qua `ShopAlerts`; nhật ký thao tác nên ghi cả thay đổi ở trang Thông báo (hiện chỉ `Log::info`); quyền nhân viên với trang Thông báo (hiện chỉ chủ tiệm).
- Giai đoạn 11 (bảo mật): `admin-live.js` đã bỏ `onclick` nội dòng ở danh sách đơn; còn `onclick` ở trang khác của admin. `Crypto` dùng `app_key` — ghi cách xoay khoá vào SECURITY.md.

---

## Giai đoạn 7 · Polaroid, collage, sticker (xong)

### Đã làm (SPEC 5, 6, 7)
- Migration 0012: bảng `layouts` (bố cục collage), dữ liệu mặc định một lần (`Seed::designs`: 2 kiểu polaroid, 4 khổ collage, 4 cỡ sticker trên decal, 9 bố cục, `sticker_shapes`), bật 3 loại một lần. Đúng trên dữ liệu mẫu v1, chạy lại được. `Catalog::IMPLEMENTED` đủ 5 loại; `Seed::PRODUCT_TYPES` bật sẵn cả 5.
- `App\Design` (hàm thuần + kiểm dòng): thông số polaroid (`polaroidSpec`, vùng ảnh, dải chú thích), bố cục (`layoutCells`, `cellRects` khoảng cách đều, `collageBand`), sticker (hình dạng, bo góc), khổ theo hướng (`paper`), khung cắt (`frame` = `Images::lineGeometry`, cắt thông minh), `line()` dựng lại mọi tham số khách gửi, chụp lại thông số thẻ / ô bố cục vào dòng. ↔ `designgeo.js` (ca mẫu chung `geometry.json` khoá `design`).
- `App\DesignRender` (GD): polaroid (viền, ảnh trong vùng ảnh, chú thích 2 dòng tự co chữ), collage (ô, bo góc khử răng cưa, nền, chú thích, chữ sáng trên nền tối), sticker (ảnh tràn qua đường cắt, ngoài hình trắng, đường cắt xám nhạt bám hình). Đi qua `Images::lineImage` (tờ ghép, file rời, "Xem bản in", xem trước dòng của admin), `Images::itemPaper`.
- Phông chú thích tự host: Pangolin (viết tay), Noto Sans, Noto Serif (Latin/Việt/Nga) + Noto Sans CJK cho Trung/Hàn; `App\FontCmap` + `TextRender::missing()` báo ký tự không in được; `POST /api/drafts/{t}/caption-check`. Tiếng Hàn ngắt dòng ở khoảng trắng.
- API: ảnh `kind=part`, `getDraft` trả `parts`, báo giá / đặt đơn / xem bản in nhận dòng thiết kế (`errors.design`), giữ mọi ảnh dòng dùng khi chốt đơn, "In lại đơn này" nối lại ô collage, dòng gợi ý (`draftLines`) kèm tham số.
- Trang đặt in: khối từng loại (`designs.js`: thẻ sản phẩm có ảnh nhỏ vẽ bằng canvas, số lượng, tuỳ chọn thêm, sửa, xoá), công cụ `designer.js` (chọn kiểu / khổ, chọn ảnh — collage nhiều ảnh một lần, kéo / phóng / chụm ngón / phím mũi tên, chọn ô, đổi chỗ ô bằng nút hoặc kéo thả, dọc / ngang, khoảng cách, bo góc, màu nền, chú thích + kiểu chữ + đếm ký tự + "Ghi ngày chụp", cảnh báo ảnh nhỏ từng ô, "Xem bản in" do server dựng), giỏ bước 2, lưu tạm / khôi phục sau tải lại trang, mở thẳng `/dat-in#polaroid|collage|sticker`. Trang chủ: bảng giá + nút "Tạo ngay". Trang theo dõi đơn: loại + chú thích. 64 khoá dịch mới × 5 ngôn ngữ.
- Admin: Sản phẩm & giá › **Kiểu polaroid**, **Bố cục collage** (ô JSON + hình xem trước), **Hình dạng sticker** (chỉ chủ tiệm); khổ collage / cỡ sticker ở "Khổ & giá". Chi tiết đơn mô tả dòng + xem trước; "Sửa đơn" giữ kiểu / ảnh / khung / chú thích (chỉ đổi số lượng, tuỳ chọn). PHIEU-IN.txt ghi polaroid / collage / sticker. Kiểm tra hệ thống báo phông chú thích.
- Tài liệu: DECISIONS D-052…D-056, CHANGELOG, HANDOFF, I18N, CLAUDE.md.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **275 test đạt, 0 lỗi** (58.848 phép kiểm) — mới: DesignTest (ca mẫu chung với JS, khoảng cách ô, kiểm bố cục, thông số polaroid, cmap phông + ký tự thiếu + ngắt dòng tiếng Hàn, giỏ polaroid / collage / sticker và mọi lỗi, dựng polaroid 300 DPI có chú thích Việt / Trung / Hàn / Nga (SPEC 19.7), dựng collage (màu từng ô, khoảng cách, góc bo, chữ sáng trên nền tối), dựng sticker tròn / vuông / bo góc (ngoài hình trắng, ảnh tràn qua đường cắt, đường cắt xám), đặt đơn trộn 4 loại → file in (tờ decal riêng) + PHIEU-IN + "In lại đơn này", sửa đơn giữ chú thích), DesignHttpTest (ảnh part không lẫn ảnh in, IDOR, caption-check sai khoá, báo giá / xem bản in / đặt đơn, chú thích thoát HTML trên trang theo dõi, admin nhân viên / chủ tiệm / CSRF / kiểm dữ liệu, tắt loại ẩn khỏi trang đặt + trang chủ). MigratorTest kiểm dữ liệu mặc định giai đoạn 7.
- `php scripts/check-i18n.php`: OK, 5 ngôn ngữ × 449 khoá.
- `npx playwright test`: **159 đạt**, 66 bỏ qua ở 5 cỡ màn hình — mới `e2e/design.spec.js` (polaroid chú thích Việt + Trung, emoji bị báo trước, xem bản in đúng 80 DPI, đặt đơn; collage 4 ô: chọn ô bằng nút / chạm khung, phím, đổi chỗ, khoảng cách, bo góc, nền, chú thích, khôi phục sau tải lại + sửa, đặt đơn; sticker tròn ×3, giỏ, đặt đơn trên decal; công cụ tiếng Trung / Nga / Hàn ở 320 px không tràn; mở thẳng từ trang chủ), `unit.spec.js` thêm designgeo.js ↔ Design.
- PHPStan 2.1.17 tại chỗ: không lỗi mới (2 cảnh báo "ignore không dùng" có sẵn).
- CI GitHub Actions (PR #9): xem mục "Kết quả CI" ngay dưới.

### Kết quả CI
- PR #9, commit b805457: **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL 8 (có và không Imagick), PHPStan, khoá dịch, composer/npm audit, gói phát hành, Playwright 5 cỡ màn hình.

### Lưu ý cho phiên sau
- **PR #2, #3, #4, #7, #8 và #9 (giai đoạn 7) chưa merge** (bước merge tự động bị kiểm tra an toàn chặn). PR #9 mở vào `feat/stage-6-id-photo`. Chủ dự án merge lần lượt #2 → #3 → #4 → #7 → #8 → #9 (Squash and merge, đổi đích sang `main` nếu GitHub không tự đổi), đóng #5, #6. Phiên sau: nếu `main` chưa có giai đoạn 7 thì tạo nhánh giai đoạn 8 từ `feat/stage-7-polaroid-collage-sticker` và mở PR vào nhánh đó.
- Migration tiếp theo: **0013**.
- Giai đoạn 8 (thông báo): tin nhắn có thể nhắc loại sản phẩm (`order_items.product_type`); `Design::describe()` cho mô tả tiếng Việt.
- Giai đoạn 9 (agent): sticker in trên chất liệu 2 (decal) — agent chỉ in tờ đúng chất liệu đang nạp; AGENT-TEST cần thêm in thử polaroid / collage / sticker (HANDOFF).
- Giai đoạn 10 (admin): có thể thêm "mở lại công cụ" polaroid / collage cho chủ tiệm (hiện chỉ sửa số lượng / tuỳ chọn); trừ kho decal theo tờ.

---

## Giai đoạn 6 · Ảnh thẻ (xong)

### Đã làm (SPEC 4)
- Migration 0011: `sizes.spec` (thông số mẫu), `order_photos.kind / src_id / meta`, `order_items.pieces`, 9 mẫu mặc định (`Seed::ID_PRESETS`, nhãn "cần kiểm tra"), cài đặt `id_keep_days` = 3, bật loại "Ảnh thẻ" một lần. Đúng trên dữ liệu mẫu v1, chạy lại được.
- `App\IdPhoto`: thông số mẫu, hình học đặt đầu (`autoLayout`, `toOutput/fromOutput`, `measure`, `geometryChecks`, `dpi`) ↔ `idgeo.js` (ca mẫu chung `geometry.json` khoá `id_photo`); kiểm tham số khách gửi; chỉnh lại trong admin.
- Công cụ `idphoto.js` (dùng chung khách + admin): chọn mẫu, chụp (`capture="user"`) hoặc chọn ảnh (HEIC), MediaPipe Face Landmarker + Selfie Segmenter tự host (tải khi mở, có %), tự xoay / co / đặt đầu, vạch hướng dẫn, thay nền + độ mềm mép, kéo / phóng / xoay bằng chuột, ngón tay, bàn phím, 8 cảnh báo tự động, chế độ chỉnh tay khi thiếu model / máy không chạy được. Ảnh ra đúng điểm ảnh 300 DPI.
- API: `POST /api/drafts/{t}/id-photos` (ảnh gốc + ảnh đã xử lý + tham số, `replace` khi chỉnh lại), `GET /api/drafts/{t}/photos/{id}/file` (ảnh gốc, cần khoá bản nháp). Giỏ / giá theo bộ, ép plastic, mã giảm giá, số tờ theo số tấm (`Cart::pieces`, `Orders::pieceCount`), `orders.qty_total` = tổng số tấm.
- Trang đặt in: khối "Ảnh thẻ" (thẻ ảnh, số bộ, ép plastic, chỉnh lại, xoá), giỏ bước 2, khôi phục sau tải lại trang, `/dat-in#anh-the` mở thẳng công cụ; trang chủ có bảng giá ảnh thẻ; trang theo dõi ghi "ẢNH THẺ · N TẤM/BỘ"; đơn chỉ có ảnh thẻ đặt được.
- In: tấm ảnh thẻ đặt khít không phóng, phần tràn kéo dài mép (`Images::idImage`); ghép A4 có vạch cắt, in lại theo tấm, zip / PHIEU-IN ghi "N bộ × M tấm".
- Admin: Sản phẩm & giá › **Mẫu ảnh thẻ** (thêm / sửa / kiểm tra thông số, lưu ý 5 ngôn ngữ); chi tiết đơn có ô ảnh thẻ (gốc + đã xử lý, cảnh báo); `/admin/dong/{id}/anh-the` xem cạnh nhau + mở lại công cụ (chủ tiệm, nhân viên; trước khi in, chưa có tờ in) → thay ảnh, ghi lịch sử, tạo lại file in; "Sửa đơn" không đổi mẫu của dòng ảnh thẻ; Cài đặt › số ngày giữ ảnh thẻ; Kiểm tra hệ thống báo model ảnh thẻ.
- Dọn ảnh: ảnh thẻ xoá `id_keep_days` ngày sau khi đơn xong / huỷ (kèm file in); trang quyền riêng tư ghi rõ (5 ngôn ngữ).
- Model: `scripts/vendor-mediapipe.sh` tải thêm `face_landmarker.task`, `selfie_segmenter.tflite`; CI Playwright và gói phát hành bắt buộc có.
- Tài liệu: DECISIONS D-043…D-051, CHANGELOG, HANDOFF, I18N, CLAUDE.md.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **257 test đạt, 0 lỗi** (56.027 phép kiểm) — mới: IdPhotoTest (ca mẫu chung với JS, tự căn đúng giữa khoảng mẫu, mẫu mặc định, kiểm tham số, giỏ / giá theo bộ, chốt đơn giữ ảnh gốc, SPEC 19.6 bộ 3×4 nền trắng ghép A4 có vạch cắt + tấm không phóng + phần tràn màu nền, in lại theo tấm, xoá ảnh thẻ sớm, "In lại đơn này", admin chỉnh lại), IdPhotoHttpTest (sai khoá / sai mẫu / sai kích thước / tệp giả / tham số sai, IDOR ảnh gốc, chỉnh lại + xoá cặp + đặt đơn, tắt loại ảnh thẻ, tiếng Trung, admin chưa đăng nhập / nhân viên / chủ tiệm / CSRF / đã in, Mẫu ảnh thẻ nhân viên 403 + lỗi nhập, số ngày giữ ảnh, trang quyền riêng tư). MigratorTest kiểm thêm mẫu ảnh thẻ, loại bật, cột mới.
- `php scripts/check-i18n.php`: OK, 5 ngôn ngữ × 381 khoá (MiscTest quét cả `idphoto.js`).
- `npx playwright test`: **141 đạt**, 58 bỏ qua ở 5 cỡ màn hình — mới `e2e/idphoto.spec.js` (tạo bộ 3×4 + ép plastic + giỏ ở 5 cỡ; chỉnh lại sau tải lại trang + đặt đơn chỉ ảnh thẻ; tiếng Trung / Nga / Hàn ở 320 px; admin xem cạnh nhau + chỉnh lại + lưu; tự căn + tách nền trắng **bỏ qua trong sandbox vì không tải được model**, chạy ở CI), `unit.spec.js` thêm idgeo.js ↔ IdPhoto.
- PHPStan 2.1.17 tại chỗ: không lỗi mới (2 cảnh báo "ignore không dùng" có sẵn, do khác bản với CI).
- CI GitHub Actions (PR #8): xem mục "Kết quả CI" ngay dưới.

### Kết quả CI
- Commit 9898319 (cuối giai đoạn): **xanh toàn bộ** (PHP 8.1/8.4/8.5 + MariaDB/MySQL 8, PHPStan, khoá dịch, audit, gói phát hành, Playwright).
- Commit e310ed4 (giữa giai đoạn): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL 8, PHPStan, khoá dịch, audit, gói phát hành (có đủ 3 model), Playwright **146 đạt** / 54 bỏ qua, gồm **tự căn theo khuôn mặt + tách nền trắng với model thật** (ảnh mẫu Astronaut: không cảnh báo cỡ đầu / vị trí / nền, góc ảnh ra màu trắng).

### Lưu ý cho phiên sau
- **PR #2, #3, #4, #7 và #8 (giai đoạn 6) chưa merge** (bước merge tự động bị kiểm tra an toàn chặn). PR #8 mở vào `feat/stage-5-i18n`. Chủ dự án merge lần lượt #2 → #3 → #4 → #7 → #8 (Squash and merge, đổi đích sang `main` nếu GitHub không tự đổi), đóng #5, #6. Phiên sau: nếu `main` chưa có giai đoạn 6 thì tạo nhánh giai đoạn 7 từ `feat/stage-6-id-photo` và mở PR vào nhánh đó.
- Migration tiếp theo: **0012**.
- Giai đoạn 7 (polaroid, collage, sticker): làm theo mẫu ảnh thẻ — mỗi kiểu là dòng `sizes` của loại tương ứng + `sizes.spec` (JSON) nếu cần thông số riêng; số tấm mỗi đơn vị qua `order_items.pieces`; dựng ảnh trong `Images::lineImage` theo `product_type` (như `idImage`); chữ chú thích polaroid dùng `TextRender` (phông tự host, tự đổi phông CJK). Sticker in trên decal (`media_id` = 2). Thêm loại vào `Catalog::IMPLEMENTED`. Khối giao diện riêng trên trang đặt như `#idPanel`.
- Mẫu ảnh thẻ có `checked: false` → HANDOFF "Anh cần điền".

---

## Giai đoạn 5 · 5 ngôn ngữ, khách nước ngoài, trả tiền mặt (xong)

### Đã làm (SPEC 3.7, 3.8, 11)
- Migration 0010: `orders.email/contact_app/contact_id/pay_method/print_after`, `zones.names`, `product_types.descs`, bảng `cash_blocks`; bản dịch tên khu vực + mô tả sản phẩm mặc định (`Seed::translations`).
- `I18n`: 5 ngôn ngữ, Accept-Language theo q, cookie, `Vary`; `vnd()` = `1.500.000 ₫` mọi nơi (cả admin); `I18n::date/time/dateTime` theo mẫu `js.fmt_*` (khớp `fmtDate` trong order.js), "giờ Việt Nam" cho khách nước ngoài. Từ điển zh/ru/ko mới (332 khoá), `check-i18n.php` kiểm thêm khoá dùng trong code và mẫu ngày. `Catalog::name` thiếu bản dịch → en → vi; `Catalog::desc`.
- Phông tự host (`scripts/dev/build-fonts.py`, D-038), bỏ Google Fonts ở trang khách + admin, CSP `font-src 'self'`. Nút đổi ngôn ngữ `<details>`; CSS cho zh/ko/ru.
- `Seo`: canonical, hreflang + x-default, OG, JSON-LD LocalBusiness (trang chủ), `/sitemap.xml`, `/robots.txt`, noindex cho đơn/biên nhận/lỗi. Trang `/chinh-sach-rieng-tu` (bản nháp 5 ngôn ngữ).
- `Contact`: email, ứng dụng liên lạc + ID, link sâu (admin). Trang đặt: ô email, chọn ứng dụng (xếp theo ngôn ngữ).
- `Cash` (D-039): khối "Cách thanh toán" khi bật, lý do không được trả tiền mặt, nhắc khách du lịch; `pending_cash` + `print_after` + cron `releaseDue`; admin "Đã nhận tiền mặt & giao ảnh", "In ngay", "Không tới nhận" (chặn số), Cài đặt › Trả tiền mặt (chủ tiệm) + bỏ chặn; Telegram đơn tiền mặt; trang đơn hiện số tiền mang theo.
- `Receipt` + `TextRender` (D-040): `/don/{t}/bien-nhan` (in được) và `.pdf` (A5, GD + phông tự host, nhiều trang), che số điện thoại, ghi "không phải hoá đơn GTGT" kèm câu tiếng Việt.
- Tài liệu: `docs/I18N.md` (danh sách cần người bản xứ rà), DECISIONS D-036…D-042, CHANGELOG, HANDOFF, CLAUDE.md.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **237 test đạt, 0 lỗi** (54.577 phép kiểm) — mới: I18nTest (Accept-Language, tiền, ngày 5 ngôn ngữ, từ điển, tên/mô tả, SEO, liên hệ, vẽ chữ CJK/Cyrillic), CashTest (tiền mặt: tắt/bật, in ngay/in trước giờ, giới hạn, chặn số, không cần ngân hàng, nhận tiền, không tới; liên hệ; biên nhận + PDF A5 + nhiều trang), I18nHttpTest (ngôn ngữ, không Google, SEO, chính sách, cấu hình trang đặt, tiền mặt qua HTTP, admin tiền mặt theo vai trò, cài đặt chỉ chủ tiệm, biên nhận sai token/chưa trả/đã trả). Test cũ đổi định dạng tiền sang `₫`; T17 kiểm cả en/zh/ru/ko.
- `php scripts/check-i18n.php`: OK, 5 ngôn ngữ × 332 khoá.
- `npx playwright test`: **131 đạt**, 39 bỏ qua ở 5 cỡ màn hình — mới `e2e/i18n.spec.js`: 5 trang khách × 5 ngôn ngữ × 5 cỡ không tràn ngang, chữ trên nút không bị cắt, không lỗi console; đổi ngôn ngữ bằng bàn phím; khách Trung (khung giờ, "越南时间"); trả tiền mặt trọn luồng tới biên nhận; tiền mặt tắt thì ẩn. `shots.spec.js` thêm `shots-lang` (chụp 5 ngôn ngữ).
- PHPStan 2.1.17 tại chỗ: không lỗi mới (2 cảnh báo "ignore không dùng" có sẵn, do khác bản với CI 2.4).
- CI GitHub Actions (PR #7, commit 836f26f): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL 8, PHPStan, khoá dịch, audit, gói phát hành, Playwright **133 đạt** / 37 bỏ qua.

### Lưu ý cho phiên sau
- **PR #2, #3, #4 và #7 (giai đoạn 5) chưa merge**. PR #7 mở vào `feat/stage-4-image-quality`. Chủ dự án merge lần lượt #2 → #3 → #4 → #7 (Squash and merge, đổi đích sang `main` nếu GitHub không tự đổi), đóng #5, #6 (trùng giai đoạn 2). Phiên sau: nếu `main` chưa có giai đoạn 5 thì tạo nhánh giai đoạn 6 từ `feat/stage-5-i18n` và mở PR vào nhánh đó.
- Migration tiếp theo: **0011**.
- Giai đoạn 6 (ảnh thẻ): mẫu ảnh thẻ cần tên/mô tả 5 ngôn ngữ (dùng cột `names` JSON như khổ); vẽ chữ lên ảnh dùng `TextRender`; ngày giờ hiển thị qua `I18n::date/time`.
- Giai đoạn 8: thông báo theo `orders.lang`, email ở `orders.email`, ô chọn kênh nhận thông báo (D-041); tin "đơn tiền mặt đã được nhận" (SPEC 10.1).
- Giai đoạn 10: trang Cài đặt còn mở cho nhân viên (trừ khối tiền mặt); sửa mô tả loại sản phẩm trong admin.

---

## Giai đoạn 4 · Chất lượng ảnh (xong)

### Đã làm (SPEC 3.3, 3.4, 9)
- Migration 0009: `order_photos.icc`, `color` (`srgb` | `converted` | `unconverted`), `faces`. Tham số chỉnh ảnh nằm trong `order_items.params` (D-032).
- `Color`: đọc hồ sơ ICC (JPEG/PNG/WebP), chuyển sang sRGB bằng Imagick khi tải lên, nhúng sRGB vào mọi JPEG in; `Pdf` dùng ICCBased (D-031). Trình duyệt: `icc.js` ép mã hoá lại qua canvas khi ảnh có hồ sơ khác sRGB.
- `Images::lineGeometry / smartCrop / rotateFaces / params` (khớp `geometry.js`, ca mẫu `geometry.json` khoá `lines`); `Images::lineImage` dựng mọi tấm in / file rời / ảnh xem trước: xoay, hướng giấy, in tràn hoặc giữ trọn, viền trắng, lọc màu, ghi ngày (phông tự host), làm nét (Imagick hoặc GD), thu nhỏ nhiều bước; cạnh dài tối đa theo khổ lớn nhất (D-034).
- Cắt thông minh: `faces.js` (MediaPipe Tasks Vision tự host, tải khi cần) → hộp mặt gửi kèm ảnh → server kiểm, lưu; khung mặc định giữ trọn mặt ở cả trình duyệt và server (D-033). `scripts/vendor-mediapipe.sh`; CI và gói phát hành tự chạy.
- Trang đặt in: hộp thoại khổ của ảnh có thêm xoay 90°, giấy dọc/ngang, màu (gốc / đen trắng / nâu), viền 0/3/5 mm, ghi ngày chụp, **Xem bản in** (`POST /api/drafts/{t}/preview`, D-035); thẻ ảnh xem trước đúng xoay / lọc / viền / ngày.
- Admin: Cài đặt › Chất lượng ảnh (bật/tắt cắt thông minh, làm nét); Kiểm tra hệ thống thêm hồ sơ sRGB, phông ghi ngày, model khuôn mặt; chi tiết đơn hiện ảnh xem trước từng dòng do server dựng (`/admin/dong/{id}/xem-truoc`), các chỉnh sửa của khách, cảnh báo ảnh chưa chuyển màu. Sửa đơn giữ chỉnh ảnh của khách.
- Tài nguyên: `resources/icc/sRGB.icc`, `resources/fonts/date-stamp.ttf` (+ giấy phép), ảnh mẫu `tests/fixtures/color/` (P3 + màu đúng tính bằng Little CMS), `tests/fixtures/faces/` (ảnh Astronaut — NASA, public domain). Dựng lại: `scripts/dev/make-color-fixtures.py`.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **208 test đạt, 0 lỗi** (52.416 phép kiểm) — mới: QualityTest (P3 → sRGB khớp màu mẫu ±4 có Imagick; không Imagick thì đánh dấu; JPEG/PDF đánh dấu sRGB; xoay/lọc/viền/ngày; làm nét; xem trước + cache), QualityHttpTest (khuôn mặt khi tải ảnh, xem bản in: sai khoá/dòng sai/đúng; admin xem trước dòng cần đăng nhập; cài đặt), GeometryTest (ca mẫu dòng + cắt thông minh).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 265 khoá.
- `npx playwright test`: **106 đạt**, 34 bỏ qua ở 5 cỡ màn hình — mới `e2e/quality.spec.js` (chỉnh ảnh + xem bản in + ảnh P3 ở 5 cỡ; cắt thông minh với ảnh có người **bỏ qua trong sandbox vì không tải được model**, chạy ở CI), `e2e/unit.spec.js` (geometry.js dòng + cắt thông minh, icc.js).
- PHPStan (phar tại chỗ): không lỗi.
- CI GitHub Actions (PR #4, commit 40dab75): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL, PHPStan, khoá dịch, audit, gói phát hành (có model khuôn mặt), Playwright **108 đạt** / 32 bỏ qua (gồm cắt thông minh với ảnh có người ở 375 và 1366 px). Lần chạy đầu đỏ vì MediaPipe ghi "INFO … XNNPACK" ra console.error và ảnh mẫu có mặt quá nhỏ so với ô 128 px của model → đã lọc dòng thông tin đó và cho phát hiện trên các ô vuông của ảnh dài.

### Lưu ý cho phiên sau
- **PR #2, #3 và PR #4 (giai đoạn 4) chưa merge** (bước tự merge bị kiểm tra an toàn chặn). PR giai đoạn 4 mở vào nhánh `feat/stage-3-imposition`. Chủ dự án merge lần lượt #2 → #3 → #4 (Squash and merge; đổi đích PR sang `main` nếu GitHub không tự đổi). Phiên sau: nếu `main` chưa có giai đoạn 4 thì tạo nhánh giai đoạn 5 từ `feat/stage-4-image-quality` và mở PR vào nhánh đó.
- Migration tiếp theo: **0010**.
- Sandbox không tải được model khuôn mặt (storage.googleapis.com 403) → test cắt thông minh thật chỉ chạy ở CI. Kết quả test trình duyệt ở CI hiện trong chú thích (annotation) của lần chạy (Playwright reporter `github`), đọc được qua `gh api …/check-runs/<id>/annotations`.
- Giai đoạn 5: định dạng tiền trong `order.js` vẫn là kiểu v1 (`đ` / `₫`) — chuẩn hoá theo SPEC 11 khi làm 5 ngôn ngữ. Ảnh thẻ (giai đoạn 6) dùng lại `faces.js` (thêm Face Landmarker, Image Segmenter qua cùng script vendor) và `Images::lineImage`.

---

## Giai đoạn 3 · Ghép khổ A4, file in, vạch cắt, canh chỉnh (xong)

### Đã làm (SPEC 8, phần tờ in của 13.2)
- Migration 0007 (bảng `printers`, `print_sheets`, `jobs`), 0008 (cột `orders.print_state/print_error/print_built_at`, máy in mặc định từ `imp_*_mm`). Đúng trên dữ liệu mẫu v1, chạy lại được.
- `SheetLayout` (hàm thuần): toạ độ tờ, phần tràn từng cạnh, vạch cắt không đè ảnh và thẳng hàng mọi đường cắt, làn vạch cắt trong dải nhãn, chữ dải nhãn, A4 không lề / thu nhỏ.
- `Pdf`: bộ ghi PDF tự viết (JPEG nhúng nguyên byte, nét vector, Helvetica). `Images::renderPiece` + `bleedSource`: ảnh từng tấm 300 DPI đúng hướng ô, có phần tràn.
- `PrintFiles`: lập tờ, dựng ảnh, PDF cả đơn / từng tờ, ảnh xem trước, sửa đơn thì ghép lại, in lại tờ / in lại một số tấm của dòng (bắt buộc lý do, ghi lịch sử), trạng thái tờ. `Jobs`: hàng đợi chung cho cron (khoá, thuê có hạn, làm dở lượt sau, thử lại giãn cách). Cron chạy hàng đợi ~50 giây/lượt.
- `Printers`, `Calibration`: trang Máy in (chủ tiệm) — thông số, số tấm/tờ từng khổ, trang canh chỉnh PDF (thước 100 mm, chữ thập 4 góc, hướng dẫn 5 ngôn ngữ dựng sẵn ở `resources/calibration/`), nhập số đo → hệ số co giãn và lệch X/Y.
- Chi tiết đơn: khu "Tờ in A4". Trang đặt in báo khách khi khổ A4 sẽ in thu nhỏ (tắt không lề). PHIEU-IN.txt có danh sách tờ.
- Tài liệu: `docs/IMPOSITION.md` (hình sinh từ test), DECISIONS D-022…D-030, CHANGELOG, HANDOFF, CLAUDE.md. CI cài `poppler-utils qpdf` để kiểm PDF; gói phát hành có `resources/`.

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **192 test đạt, 0 lỗi** (50.955 phép kiểm) — mới: SheetLayoutTest, PrintMathTest, PrintFilesTest, GoldenTest (ảnh mẫu vàng + PDF dựng lại bằng pdftoppm), PrintHttpTest (khách / nhân viên / chủ tiệm, CSRF, 404, ảnh đã xoá, tắt không lề).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 250 khoá.
- `npx playwright test`: **99 đạt**, 21 bỏ qua (chụp màn hình; test chạy một lần) ở 5 cỡ màn hình — mới: `e2e/print.spec.js` (tờ in, tải PDF, đánh dấu đã in, in lại bằng bàn phím; máy in, canh chỉnh, kiểm lỗi).
- PHPStan 2.1.17 tại chỗ: mã mới không lỗi.
- CI GitHub Actions (PR #3, commit 9addc3b): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL 8 (có cài pdfinfo, pdftoppm, qpdf), PHPStan 2.4, khoá dịch, audit, Playwright 5 cỡ màn hình, gói phát hành.

### Lưu ý cho phiên sau
- **PR #2 (giai đoạn 2) và PR #3 (giai đoạn 3) chưa merge** — lệnh merge tự động bị bước kiểm tra an toàn của phiên làm việc chặn. PR #3 mở vào nhánh `feat/stage-2-order-model`. Chủ dự án: trên GitHub bấm "Squash and merge" PR #2 trước, rồi PR #3 (nếu GitHub không tự đổi đích của PR #3 sang `main` thì bấm Edit cạnh tiêu đề PR để đổi). Phiên sau: nếu `main` chưa có giai đoạn 3 thì tạo nhánh giai đoạn 4 từ `feat/stage-3-imposition` và mở PR vào nhánh đó.
- Migration tiếp theo: **0009**.
- Giai đoạn 4: PDF đang khai báo ảnh là DeviceRGB (D-030) — gắn hồ sơ sRGB (ICCBased) khi làm quản lý màu; làm nét / thu nhỏ nhiều bước nên đặt trong `Images::renderPiece()` (nguồn ảnh của mọi tờ in). Xem trước bản in (SPEC 3.4) có thể dùng `SheetLayout` + `PrintFiles::rasterSheet()`.
- Giai đoạn 9 (agent): API lấy tờ dùng `PrintFiles::sheetPdf()`, trạng thái tờ `PrintFiles::setStatus()`, hệ số canh chỉnh `printers.scale_*/offset_*` theo công thức `Calibration::apply()`; trang canh chỉnh phải in KHÔNG áp hệ số. Quyết định tự chuyển đơn sang "đã in" khi đủ tờ (D-028).
- Phông mono vẫn từ Google Fonts nên dấu tiếng Việt trong admin hiển thị lỗi khi bị chặn (giai đoạn 5).

---

## Giai đoạn 2 · Mô hình đơn mới (xong)

### Đã làm (SPEC 1, 2, 3 — trừ phần thuộc giai đoạn khác)
- Migration 0004 (bảng mới), 0005 (cột mới + `Seed::defaults`), 0006 (chuyển đơn v1 sang `order_items`, bỏ cột cũ). Đúng trên dữ liệu mẫu v1, chạy lại được.
- `Catalog`, `Pricing` (giá bậc, tuỳ chọn thêm, mã giảm giá, miễn phí giao sau giảm), `Coupons` (kiểm hạn, lượt, giữ/trả lượt, chống dò mã), `Cart`, `Imposition` (ghép khổ guillotine, đạt bảng 8.3, ≤ lưới đơn giản), `Schedule` theo tờ A4 + ngày nghỉ/giờ đặc biệt.
- Đơn nhiều dòng; trạng thái `printed`, `shipping`, `pending_cash`; sửa đơn (chủ tiệm) + thu thêm qua VietQR + ghi hoàn tiền; "In lại đơn này"; "Đơn của tôi"; PWA + Web Share Target; ngày chụp EXIF (trình duyệt + server).
- Trang đặt in viết lại thành ES module: nhiều khổ mỗi ảnh, chọn nhiều ảnh, gợi ý bậc giá, cảnh báo ảnh trùng, giỏ hàng sửa tại bảng, ô mã giảm giá.
- Admin: trang Sản phẩm & giá, Mã giảm giá (chỉ chủ tiệm), sửa đơn, hoàn tiền, tab/trạng thái mới, ngày nghỉ, công suất theo tờ, link đánh giá.
- Tài liệu: DECISIONS D-010…D-021, CHANGELOG, HANDOFF, CLAUDE.md.

### Kết quả test (sandbox)
- `php tests/run.php`: **161 test đạt, 0 lỗi** (10.519 phép kiểm).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 249 khoá.
- `npx playwright test`: **89 đạt**, 21 bỏ qua (chụp màn hình; test chạy một lần) ở 5 cỡ màn hình — gồm `e2e/order-model.spec.js` (SPEC 19.2: đơn 3 khổ JPEG/PNG/HEIC + mã giảm giá + VietQR + webhook ở 375 px) và `e2e/unit.spec.js` (JS khớp PHP qua ca mẫu chung).
- PHPStan 2.1.17 tại chỗ (tải phar): mã mới không lỗi.
- CI GitHub Actions (PR #2, commit db23928): **xanh toàn bộ** — PHP 8.1/8.4/8.5 + MariaDB/MySQL, PHPStan, khoá dịch, audit, Playwright 5 cỡ màn hình, gói phát hành.
- **PR #2 chưa merge**: lệnh merge tự động bị chặn bởi bước kiểm tra an toàn của phiên làm việc. Chủ dự án merge tay (Squash and merge) trên GitHub. Phiên sau: nếu `main` chưa có giai đoạn 2 thì tạo nhánh giai đoạn 3 từ `feat/stage-2-order-model` và mở PR vào nhánh đó.
- Đã commit `composer.lock` (PHPStan 2.4.0) — việc dở của giai đoạn 1 xong.

### Lưu ý cho phiên sau
- Migration tiếp theo: **0007**.
- Giai đoạn 3 dùng `Imposition::pack()` (toạ độ mm tính từ góc trên trái VÙNG IN; tấm `full` = in không lề cả tờ) để dựng PDF, vạch cắt, phần tràn, dải nhãn; viết `docs/IMPOSITION.md` có hình PNG sinh từ test. Bảng tờ in (trạng thái từng tờ, in lại có lý do) cũng làm ở giai đoạn 3.
- Phông chữ mono lấy từ Google Fonts (như v1) nên dấu tiếng Việt hiển thị sai khi bị chặn — giai đoạn 5 tự host phông.
- Ô chọn khổ trong hộp thoại dùng nhãn `"<tên> · <giá>"` (test e2e chọn theo nhãn này).

---

## Giai đoạn 1 · Nền tảng (xong)

### Đã làm
- Import nguyên v1 lên `main` bằng commit `chore: import v1` (1759d60). Không sửa gì.
- Chạy test v1 trên sandbox (chưa sửa code): **98/98 test PHP đạt**; **Playwright 50 đạt, 5 bỏ qua** (chụp màn hình). Không có test đỏ.
- **Migration** (`App\Migrator`, `App\Schema`, `database/migrations/0001–0003`, `cron/migrate.php`, `install.php` chạy migrator). Bỏ `database/schema.sql` (đã thành `0001_baseline.sql`). Xem DECISIONS D-001…D-003.
- **Nút "Cập nhật CSDL"** `/admin/cap-nhat-csdl` (chỉ chủ tiệm). Khi CSDL chậm hơn code: khách thấy 503 bảo trì (vi/en), admin bị dẫn tới trang cập nhật, webhook SePay vào hàng đợi file và cron xử lý sau.
- **Vai trò tài khoản** `admins.role` (owner/staff), `Auth::role()`, `Auth::requireOwner()`, trang 403 cho admin (D-004).
- Sao lưu tự lấy mọi bảng (D-009). Kiểm tra hệ thống thêm Imagick + trạng thái CSDL.
- Sửa nhỏ v1: câu lỗi chung vào từ điển; trang lỗi có lại lề ngang trên điện thoại.
- **CI** `.github/workflows/ci.yml`; `phpstan.neon` (level 6); `scripts/check-i18n.php`; `scripts/cloud-setup.sh`; `scripts/build-release.sh` (bản đầu); `VERSION` = 2.0.0-dev.
- Tài liệu: `CLAUDE.md`, `docs/SPEC.md` (chép nguyên văn), `docs/V1-AUDIT.md`, `docs/DECISIONS.md`, `docs/HANDOFF.md` (khung), `CHANGELOG.md`, README (cài đặt + mục "Cập nhật lên bản mới").

### Kết quả test (sandbox, PHP 8.3 + MariaDB 10.11 + Imagick)
- `php tests/run.php`: **116 test đạt, 0 lỗi**, 884 phép kiểm (98 test v1 + 18 test mới: migration, hàng đợi webhook, trang Cập nhật CSDL theo vai trò).
- `php scripts/check-i18n.php`: OK, 2 ngôn ngữ × 183 khoá.
- `npx playwright test`: **55 đạt**, 5 bỏ qua (chụp màn hình) — gồm test mới `e2e/migrate.spec.js` ở 5 cỡ màn hình.
- CI trên GitHub: xem mục "Kết quả CI" bên dưới.

### Kết quả CI (GitHub Actions, PR #1, commit 74ccb47) — **xanh toàn bộ**
| Job | Kết quả |
| --- | --- |
| PHP 8.1 · MariaDB 10.11 · không Imagick | đạt (116 test) |
| PHP 8.4 · MariaDB 10.11 · có Imagick | đạt |
| PHP 8.4 · MySQL 8.0 | đạt |
| PHP 8.5 · MariaDB 10.11 (chạy thử, không chặn merge) | đạt |
| PHPStan level 6 · khoá dịch · composer audit · cú pháp PHP 8.1 | đạt |
| Playwright 5 cỡ màn hình · npm audit | đạt |
| Gói phát hành (kiểm không có file dev/bí mật) | đạt |
| Agent Windows | bỏ qua (chưa có `agent/`, giai đoạn 9) |

Lần chạy CI đầu đỏ ở hai chỗ, đã sửa: (1) test EXIF của v1 cần Python Pillow để tạo ảnh lúc chạy → thay bằng 8 ảnh mẫu `tests/fixtures/exif/` và kiểm đủ 8 hướng; (2) PHPStan báo 4 lỗi nhỏ trong code v1 (`Db::tx`, `Auth`, `index.php`) → đã sửa/ghi chú.

### Lưu ý cho phiên sau
- Sandbox: `bash scripts/cloud-setup.sh` dựng lại môi trường. Sandbox khởi động lại thì chạy `service mariadb start`.
- **Composer/Packagist bị chặn** trong sandbox → PHPStan và `composer audit` chỉ chạy ở CI (D-007). Viết code PHP 8.1; CI kiểm cú pháp 8.1 và PHPStan `phpVersion 80100`.
- Migration mới: số tiếp theo là **0004**. Cột/index thêm bằng `.php` + `App\Schema`. Test `MigratorTest` chạy toàn bộ migration hai lần và trên dữ liệu mẫu v1 (`tests/fixtures/v1/`) — giai đoạn 2 nên thêm kiểm tra chuyển đơn v1 (một khổ) sang mô hình nhiều dòng vào đúng test này.
- Test HTTP dùng `tests/http_lib.php` (`admin_jar($user, $role)`). Test Playwright mới dùng `e2e/helpers.js`.
- Từ điển: thêm khoá phải thêm cho mọi file `src/lang/*.php`.
- **Chưa commit được `composer.lock`**: CI tạo và lưu thành artifact `composer-lock`, nhưng sandbox không tải được artifact (tên miền `*.blob.core.windows.net` chưa được phép). Không chặn việc gì vì PHPStan chỉ là công cụ dev. Khi có thể: tải artifact `composer-lock` của lần chạy CI mới nhất trên `main` và commit vào gốc repo.
