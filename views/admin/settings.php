<?php
use App\Csrf;

$k = 34 / 297;
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CÀI ĐẶT · ÁP DỤNG NGAY CHO ĐƠN MỚI</span>
    <h1>Bảng giá & cài đặt</h1>
  </div>
</div>

<form class="box" id="status" method="post" action="/admin/cai-dat">
  <?= Csrf::field() ?><input type="hidden" name="section" value="status">
  <div class="line" style="justify-content:space-between;min-height:76px;flex-wrap:wrap">
    <span style="display:flex;align-items:center;gap:14px">
      <i class="dot<?= $s['accepting'] === '1' ? '' : ' off' ?>"></i>
      <span style="display:grid;gap:3px"><b><?= $s['accepting'] === '1' ? 'Đang nhận đơn' : 'Đang tạm ngưng nhận đơn' ?></b><span class="muted" style="font-size:13px">Tắt khi hết mực, hết giấy hoặc tiệm nghỉ — khách sẽ thấy thông báo tạm ngưng.</span></span>
    </span>
    <input type="hidden" name="accepting" value="<?= $s['accepting'] === '1' ? '0' : '1' ?>">
    <button class="btn sm <?= $s['accepting'] === '1' ? 'ghost' : '' ?>" type="submit" data-testid="toggle-accepting"><?= $s['accepting'] === '1' ? 'Tạm ngưng nhận đơn' : 'Mở nhận đơn lại' ?></button>
  </div>
</form>

<div class="grid2">
  <section class="box" id="prices">
    <header><h2>Giá in, khổ, ép plastic</h2><span class="label">VND / TẤM</span></header>
    <div class="bd">
      <?php foreach ($sizes as $sz): ?>
        <div style="display:flex;justify-content:space-between;gap:10px;font-size:14px<?= $sz['enabled'] ? '' : ';color:var(--muted);text-decoration:line-through' ?>"><span class="mono" style="font-weight:600"><?= h($sz['name']) ?></span><span class="mono"><?= num($sz['price']) ?>đ<?= $sz['tiers'] ? ' · ' . count($sz['tiers']) . ' bậc giá' : '' ?></span></div>
      <?php endforeach; ?>
      <p class="hint" style="margin:0">Khổ, giá theo bậc, chất liệu, tuỳ chọn thêm (ép plastic) quản lý ở trang Sản phẩm & giá.</p>
      <?php if (App\Auth::role() === 'owner'): ?><div><a class="btn sm" href="/admin/san-pham">Mở Sản phẩm & giá</a></div><?php endif; ?>
    </div>
  </section>

  <div style="display:grid;gap:20px">
    <form class="box" id="zones" method="post" action="/admin/cai-dat">
      <?= Csrf::field() ?><input type="hidden" name="section" value="zones">
      <header><h2>Phí giao theo khu vực</h2></header>
      <div class="bd">
        <?php foreach ($zones as $z): ?>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <label class="check"><input type="checkbox" name="zone[<?= (int) $z['id'] ?>][enabled]" value="1"<?= $z['enabled'] ? ' checked' : '' ?>><span class="sr">Bật khu vực</span></label>
            <input class="input sm" style="flex:1 1 180px;width:auto" name="zone[<?= (int) $z['id'] ?>][name]" value="<?= h($z['name']) ?>" maxlength="120" aria-label="Tên khu vực">
            <label class="money" style="width:124px"><input name="zone[<?= (int) $z['id'] ?>][fee]" value="<?= num($z['fee']) ?>" inputmode="numeric" aria-label="Phí giao"><span class="muted mono">đ</span></label>
          </div>
        <?php endforeach; ?>
        <span class="label">THÊM KHU VỰC</span>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <input class="input sm" style="flex:1 1 180px;width:auto" name="new_zone" placeholder="Tên khu vực" maxlength="120">
          <label class="money" style="width:124px"><input name="new_fee" placeholder="0" inputmode="numeric" aria-label="Phí khu vực mới"><span class="muted mono">đ</span></label>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:14px">Miễn phí giao cho đơn từ
          <label class="money"><input name="free_ship_from" value="<?= num($s['free_ship_from']) ?>" inputmode="numeric" aria-label="Mức miễn phí giao"><span class="muted mono">đ</span></label>
          <span class="muted" style="font-size:12.5px">(0 = không miễn phí)</span>
        </div>
        <div><button class="btn sm" type="submit">Lưu phí giao</button></div>
      </div>
    </form>

    <form class="box" id="hours" method="post" action="/admin/cai-dat">
      <?= Csrf::field() ?><input type="hidden" name="section" value="hours">
      <header><h2>Giờ & công suất</h2></header>
      <div class="bd">
        <div class="grid3c">
          <label class="field"><span class="label">MỞ CỬA</span><input class="input sm mono" name="open_time" value="<?= h($s['open_time']) ?>"></label>
          <label class="field"><span class="label">ĐÓNG CỬA</span><input class="input sm mono" name="close_time" value="<?= h($s['close_time']) ?>"></label>
          <label class="field"><span class="label">CHỐT TRONG NGÀY</span><input class="input sm mono" name="cutoff_time" value="<?= h($s['cutoff_time']) ?>"></label>
          <label class="field"><span class="label">TỜ A4 TỐI ĐA / NGÀY</span><input class="input sm mono" name="daily_cap_sheets" value="<?= h($s['daily_cap_sheets']) ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">CHUẨN BỊ CƠ BẢN (PHÚT)</span><input class="input sm mono" name="lead_minutes" value="<?= h($s['lead_minutes']) ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">THÊM MỖI TỜ (PHÚT)</span><input class="input sm mono" name="lead_per_sheet" value="<?= h($s['lead_per_sheet']) ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">GIỮ ĐƠN (PHÚT)</span><input class="input sm mono" name="hold_minutes" value="<?= h($s['hold_minutes']) ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">NHẬN TRƯỚC (NGÀY)</span><input class="input sm mono" name="days_ahead" value="<?= h($s['days_ahead']) ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">ẢNH TỐI ĐA / ĐƠN</span><input class="input sm mono" name="max_photos" value="<?= h($s['max_photos']) ?>" inputmode="numeric"></label>
        </div>
        <?php $closed = array_map('intval', App\Catalog::csv($s['closed_weekdays'])); ?>
        <fieldset class="chkrow" style="border:0;padding:0;margin:0"><legend class="label" style="margin-bottom:4px">NGHỈ HẰNG TUẦN</legend>
          <?php foreach ([1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'] as $d => $lbl): ?>
            <label><input type="checkbox" name="closed_weekdays[<?= $d ?>]" value="1"<?= in_array($d, $closed, true) ? ' checked' : '' ?>><?= $lbl ?></label>
          <?php endforeach; ?>
        </fieldset>
        <p class="muted" style="margin:0;font-size:12.5px">Công suất tính theo số tờ A4 (ước tính bằng cách ghép khổ thật). Khung giờ trả ảnh sớm nhất = bây giờ + chuẩn bị cơ bản + số phút mỗi tờ × số tờ của đơn, làm tròn lên giờ chẵn. Ngày đã đủ công suất sẽ không hiện cho khách chọn.</p>
        <div><button class="btn sm" type="submit">Lưu giờ</button></div>
      </div>
    </form>

    <section class="box" id="special">
      <header><h2>Ngày nghỉ & giờ đặc biệt</h2><span class="label">TẾT, LỄ</span></header>
      <div class="bd">
        <?php if ($specials): ?>
          <div class="tbl"><table style="min-width:0"><tbody>
          <?php foreach ($specials as $sp): ?>
            <tr><td class="mono"><?= h(date('d/m/Y', strtotime($sp['day']))) ?></td>
              <td><?= $sp['closed'] ? '<b>Nghỉ</b>' : h(trim(($sp['open_time'] ?: $s['open_time']) . '–' . ($sp['close_time'] ?: $s['close_time']) . ($sp['cutoff_time'] ? ' · chốt ' . $sp['cutoff_time'] : ''))) ?><?php if ($sp['note']): ?><div class="sub"><?= h($sp['note']) ?></div><?php endif; ?></td>
              <td><form method="post" action="/admin/cai-dat"><?= Csrf::field() ?><input type="hidden" name="section" value="special"><input type="hidden" name="delete" value="<?= h($sp['day']) ?>"><button class="btn ghost sm" type="submit" aria-label="Xoá ngày <?= h($sp['day']) ?>">Xoá</button></form></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
        <?php else: ?><p class="muted" style="margin:0;font-size:13px">Chưa có ngày nào.</p><?php endif; ?>
        <form method="post" action="/admin/cai-dat" style="display:grid;gap:10px">
          <?= Csrf::field() ?><input type="hidden" name="section" value="special">
          <div class="grid3c">
            <label class="field"><span class="label">NGÀY</span><input class="input sm mono" type="date" name="day" required></label>
            <label class="field"><span class="label">MỞ</span><input class="input sm mono" name="open_time" placeholder="08:00"></label>
            <label class="field"><span class="label">ĐÓNG</span><input class="input sm mono" name="close_time" placeholder="12:00"></label>
            <label class="field"><span class="label">CHỐT</span><input class="input sm mono" name="cutoff_time" placeholder="10:00"></label>
          </div>
          <label class="check"><input type="checkbox" name="closed" value="1"> Nghỉ cả ngày</label>
          <label class="field"><span class="label">GHI CHÚ CHO KHÁCH (VD: NGHỈ TẾT)</span><input class="input sm" name="note" maxlength="200"></label>
          <div><button class="btn sm" type="submit">Thêm / cập nhật ngày</button></div>
        </form>
      </div>
    </section>
  </div>

  <form class="box" id="bank" method="post" action="/admin/cai-dat">
    <?= Csrf::field() ?><input type="hidden" name="section" value="bank">
    <header><h2>Tài khoản nhận tiền</h2></header>
    <div class="bd">
      <label class="field"><span class="label">TÊN NGÂN HÀNG (HIỆN CHO KHÁCH)</span><input class="input sm" name="bank_name" value="<?= h($s['bank_name']) ?>" placeholder="Vietcombank"></label>
      <label class="field"><span class="label">MÃ BIN NGÂN HÀNG (6 SỐ)</span><input class="input sm mono" name="bank_bin" value="<?= h($s['bank_bin']) ?>" placeholder="970436" inputmode="numeric" maxlength="6"><span class="hint">Vietcombank 970436 · Techcombank 970407 · MB 970422 · ACB 970416 · VietinBank 970415 · BIDV 970418 · TPBank 970423</span></label>
      <label class="field"><span class="label">SỐ TÀI KHOẢN</span><input class="input sm mono" name="bank_account" value="<?= h($s['bank_account']) ?>"></label>
      <label class="field"><span class="label">CHỦ TÀI KHOẢN</span><input class="input sm" name="bank_holder" value="<?= h($s['bank_holder']) ?>"></label>
      <label class="field"><span class="label">KHOÁ WEBHOOK (TỰ KHỚP TIỀN)</span><input class="input sm mono" name="webhook_key" value="<?= h($s['webhook_key']) ?>" autocomplete="off"><span class="hint">Để trống = tắt tự khớp, anh xác nhận tiền bằng tay. URL webhook: <span class="mono"><?= h($webhookUrl) ?></span></span></label>
      <label class="check"><input type="checkbox" name="regen_key" value="1"> Tạo khoá ngẫu nhiên mới</label>
      <div><button class="btn sm" type="submit">Lưu tài khoản</button></div>
    </div>
  </form>

  <div style="display:grid;gap:20px">
    <form class="box" id="shop" method="post" action="/admin/cai-dat">
      <?= Csrf::field() ?><input type="hidden" name="section" value="shop">
      <header><h2>Thông tin tiệm</h2></header>
      <div class="bd">
        <label class="field"><span class="label">TÊN TIỆM</span><input class="input sm" name="shop_name" value="<?= h($s['shop_name']) ?>" required></label>
        <label class="field"><span class="label">ĐỊA CHỈ</span><input class="input sm" name="shop_address" value="<?= h($s['shop_address']) ?>"></label>
        <div class="grid3c" style="grid-template-columns:1fr 1fr">
          <label class="field"><span class="label">SỐ ZALO</span><input class="input sm mono" name="shop_zalo" value="<?= h($s['shop_zalo']) ?>"></label>
          <label class="field"><span class="label">SỐ GỌI</span><input class="input sm mono" name="shop_phone" value="<?= h($s['shop_phone']) ?>"></label>
        </div>
        <label class="field"><span class="label">LINK GOOGLE MAPS</span><input class="input sm" name="map_url" value="<?= h($s['map_url']) ?>" placeholder="https://maps.app.goo.gl/..."></label>
        <div><button class="btn sm" type="submit">Lưu thông tin</button></div>
      </div>
    </form>

    <form class="box" id="notify" method="post" action="/admin/cai-dat">
      <?= Csrf::field() ?><input type="hidden" name="section" value="notify">
      <header><h2>Báo đơn mới qua Telegram</h2></header>
      <div class="bd">
        <label class="field"><span class="label">BOT TOKEN</span><input class="input sm mono" name="telegram_token" value="<?= h($s['telegram_token']) ?>" autocomplete="off"></label>
        <label class="field"><span class="label">CHAT ID</span><input class="input sm mono" name="telegram_chat_id" value="<?= h($s['telegram_chat_id']) ?>"></label>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" type="submit">Lưu</button><button class="btn ghost sm" type="submit" formaction="/admin/telegram-test">Gửi tin thử</button></div>
      </div>
    </form>

    <form class="box" id="password" method="post" action="/admin/cai-dat">
      <?= Csrf::field() ?><input type="hidden" name="section" value="password">
      <header><h2>Đổi mật khẩu</h2></header>
      <div class="bd">
        <label class="field"><span class="label">MẬT KHẨU HIỆN TẠI</span><input class="input sm" type="password" name="current" autocomplete="current-password" required></label>
        <label class="field"><span class="label">MẬT KHẨU MỚI (≥ 10 KÝ TỰ)</span><input class="input sm" type="password" name="new" autocomplete="new-password" minlength="10" required></label>
        <label class="field"><span class="label">NHẬP LẠI</span><input class="input sm" type="password" name="confirm" autocomplete="new-password" required></label>
        <div><button class="btn sm" type="submit">Đổi mật khẩu</button></div>
      </div>
    </form>
  </div>
</div>

<section class="box" id="system">
  <header><h2>Kiểm tra hệ thống</h2><span class="label">MÁY CHỦ</span></header>
  <div class="tbl"><table style="min-width:520px">
    <tbody>
    <?php foreach ($checks as $c): ?>
      <tr><td style="width:36px"><?= $c['ok'] ? '<span class="pill ready" style="padding:0 8px">OK</span>' : '<span class="pill review" style="padding:0 8px">!</span>' ?></td><td><?= h($c['label']) ?></td><td class="mono" style="font-size:13px"><?= h($c['value']) ?></td><td class="sub"><?= $c['ok'] ? '' : h($c['hint']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
