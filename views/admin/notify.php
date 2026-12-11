<?php
use App\Channels\Mailer;
use App\Channels\Sms;
use App\Channels\Zns;
use App\Controllers\AdminNotify;
use App\Csrf;
use App\Notify;

/** Ô bí mật: không bao giờ in lại giá trị; hiện "đã lưu" + ô xoá. */
$secretField = function (string $k, string $label) use ($has): string {
    $id = 'f-' . $k;
    $out = '<label class="field" for="' . $id . '"><span class="label">' . h($label) . ($has[$k] ? ' · ĐÃ LƯU (ĐỂ TRỐNG = GIỮ)' : '') . '</span>'
        . '<input class="input sm mono" id="' . $id . '" type="password" name="' . h($k) . '" autocomplete="new-password" spellcheck="false"></label>';
    if ($has[$k]) {
        $out .= '<label class="check" style="font-size:13px"><input type="checkbox" name="clear_' . h($k) . '" value="1"> Xoá ' . h(mb_strtolower($label)) . ' đã lưu</label>';
    }
    return $out;
};
$onBadge = function (string $ch) use ($s, $configured): string {
    $on = ($s['notify_' . $ch] ?? '0') === '1';
    if ($on && $configured[$ch]) {
        return '<span class="pill sent">ĐANG BẬT</span>';
    }
    return $on ? '<span class="pill failed">BẬT NHƯNG THIẾU CẤU HÌNH</span>' : '<span class="pill skipped">ĐANG TẮT</span>';
};
$toggle = fn (string $ch, string $text) => '<label class="check"><input type="checkbox" name="notify_' . $ch . '" value="1"' . (($s['notify_' . $ch] ?? '0') === '1' ? ' checked' : '') . '> ' . h($text) . '</label>';
$testForm = function (string $ch, string $placeholder, string $type = 'text', string $extra = ''): string {
    return '<form method="post" action="/admin/thong-bao/gui-thu" class="test-row" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">'
        . Csrf::field() . '<input type="hidden" name="channel" value="' . h($ch) . '">'
        . '<input class="input sm" style="flex:1 1 180px" type="' . $type . '" name="to" placeholder="' . h($placeholder) . '" aria-label="Người nhận tin thử" required>'
        . $extra . '<button class="btn ghost sm" type="submit">Gửi thử</button></form>';
};
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">KHÁCH: WEB PUSH · ZALO ZNS · SMS · EMAIL — TIỆM: TELEGRAM</span>
    <h1>Thông báo</h1>
  </div>
  <div class="stats" style="margin:0">
    <div><span class="label">7 NGÀY · ĐÃ GỬI</span><b><?= (int) ($counts['sent'] ?? 0) ?></b></div>
    <div><span class="label">CHỜ GỬI</span><b><?= (int) ($counts['queued'] ?? 0) + (int) ($counts['sending'] ?? 0) ?></b></div>
    <div><span class="label">LỖI</span><b><?= (int) ($counts['failed'] ?? 0) ?></b></div>
  </div>
</div>

<p class="muted" style="margin:0;font-size:14px">Tin được xếp hàng và gửi trong vòng 1 phút (cron). Lỗi tạm thời được gửi lại sau 1, 5, 15, 60 phút. Mỗi sự kiện chỉ gửi một lần cho mỗi kênh. Khách chọn kênh lúc đặt (Zalo / SMS chỉ cho số Việt Nam, email khi có nhập) và bật Web Push ở trang theo dõi đơn.</p>

<div class="grid2">
  <div style="display:grid;gap:20px;align-content:start">

    <form class="box" id="telegram" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="telegram">
      <header><h2>Telegram cho tiệm</h2><?= $configured['telegram'] ? '<span class="pill sent">ĐANG BẬT</span>' : '<span class="pill skipped">CHƯA CẤU HÌNH</span>' ?></header>
      <div class="bd">
        <p class="hint" style="margin:0">Báo đơn mới đã trả tiền, đơn tiền mặt, tiền vào chưa khớp, tờ in lỗi, tạo file in lỗi, cron không chạy, sao lưu lỗi.</p>
        <?= $secretField('telegram_token', 'Bot token') ?>
        <label class="field"><span class="label">CHAT ID (MỖI DÒNG MỘT NGƯỜI / NHÓM, TỐI ĐA 10)</span>
          <textarea class="textarea mono" name="telegram_chat_id" rows="3" style="min-height:80px" data-testid="tg-chats"><?= h(implode("\n", $chatIds)) ?></textarea></label>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" type="submit">Lưu</button></div>
      </div>
      <div class="bd" style="border-top:1px solid var(--rule)">
        <button class="btn ghost sm" type="submit" form="tgTest">Gửi tin thử tới mọi chat</button>
      </div>
    </form>
    <form id="tgTest" method="post" action="/admin/thong-bao/gui-thu" hidden><?= Csrf::field() ?><input type="hidden" name="channel" value="telegram"></form>

    <form class="box" id="quiet" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="quiet">
      <header><h2>Giờ im lặng</h2><span class="label">KHÁCH</span></header>
      <div class="bd">
        <p class="hint" style="margin:0">Trong giờ này chỉ gửi tin khẩn (đã nhận tiền, đã nhận đơn tiền mặt, sắp hết / đã hết giữ chỗ); tin khác đợi tới hết giờ im lặng. Zalo chỉ cho gửi ZNS từ 06:00 tới 22:00. Đặt hai giờ bằng nhau để tắt.</p>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:14px">Từ
          <input class="input sm mono" style="width:90px" name="quiet_start" value="<?= h($s['quiet_start']) ?>" aria-label="Bắt đầu giờ im lặng" pattern="\d{1,2}:\d{2}"> tới
          <input class="input sm mono" style="width:90px" name="quiet_end" value="<?= h($s['quiet_end']) ?>" aria-label="Hết giờ im lặng" pattern="\d{1,2}:\d{2}">
          <button class="btn sm" type="submit">Lưu</button>
        </div>
      </div>
    </form>

    <form class="box" id="webpush" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="webpush">
      <header><h2>Web Push</h2><?= $onBadge('webpush') ?></header>
      <div class="bd">
        <p class="hint" style="margin:0">Miễn phí. Khách bấm "Bật thông báo" ở trang theo dõi đơn. Trên iPhone (iOS 16.4 trở lên) khách phải "Thêm vào MH chính" trước — trang tự hướng dẫn.</p>
        <?= $toggle('webpush', 'Cho khách bật thông báo trên trình duyệt') ?>
        <div class="field"><span class="label">KHOÁ CÔNG KHAI VAPID</span>
          <span class="mono" style="font-size:12px;overflow-wrap:anywhere" data-testid="vapid-public"><?= $s['vapid_public'] !== '' ? h($s['vapid_public']) : 'chưa có — bấm "Tạo khoá"' ?></span></div>
        <label class="field"><span class="label">EMAIL LIÊN HỆ (GỬI KÈM CHO MÁY CHỦ PUSH)</span><input class="input sm" name="vapid_subject" value="<?= h($s['vapid_subject']) ?>" placeholder="tiem@example.vn"></label>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <button class="btn sm" type="submit">Lưu</button>
          <button class="btn ghost sm" type="submit" name="generate" value="1" data-testid="vapid-generate"
            <?= $s['vapid_public'] !== '' ? 'data-confirm="Tạo khoá mới? Khách đã bật thông báo sẽ phải bật lại."' : '' ?>><?= $s['vapid_public'] !== '' ? 'Tạo khoá mới' : 'Tạo khoá' ?></button>
        </div>
      </div>
      <?php if ($configured['webpush']): ?>
      <div class="bd" style="border-top:1px solid var(--rule)">
        <button class="btn ghost sm" type="button" id="pushSelfTest" data-key="<?= h($s['vapid_public']) ?>" data-csrf="<?= h(Csrf::token()) ?>">Gửi thử tới trình duyệt này</button>
        <span class="hint" id="pushSelfMsg" role="status" aria-live="polite"></span>
      </div>
      <?php endif; ?>
    </form>

    <form class="box" id="email" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="email">
      <header><h2>Email (SMTP)</h2><?= $onBadge('email') ?></header>
      <div class="bd">
        <p class="hint" style="margin:0">Cho khách có nhập email (khách nước ngoài hay dùng). Dùng hộp thư của tên miền (cPanel › Email Accounts) hoặc dịch vụ gửi thư.</p>
        <?= $toggle('email', 'Gửi email cho khách') ?>
        <div style="display:grid;grid-template-columns:1fr 110px;gap:10px">
          <label class="field"><span class="label">MÁY CHỦ SMTP</span><input class="input sm mono" name="smtp_host" value="<?= h($s['smtp_host']) ?>" placeholder="mail.tenmien.vn"></label>
          <label class="field"><span class="label">CỔNG</span><input class="input sm mono" name="smtp_port" value="<?= h($s['smtp_port']) ?>" inputmode="numeric"></label>
        </div>
        <label class="field"><span class="label">BẢO MẬT</span><select class="input sm" name="smtp_security">
          <?php foreach (Mailer::SECURITY as $k => $v): ?><option value="<?= h($k) ?>"<?= $s['smtp_security'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
        </select></label>
        <label class="field"><span class="label">TÊN ĐĂNG NHẬP</span><input class="input sm mono" name="smtp_user" value="<?= h($s['smtp_user']) ?>" autocomplete="off"></label>
        <?= $secretField('smtp_pass', 'Mật khẩu SMTP') ?>
        <label class="field"><span class="label">EMAIL NGƯỜI GỬI</span><input class="input sm" type="email" name="smtp_from" value="<?= h($s['smtp_from']) ?>"></label>
        <label class="field"><span class="label">TÊN NGƯỜI GỬI</span><input class="input sm" name="smtp_from_name" value="<?= h($s['smtp_from_name']) ?>" placeholder="<?= h($s['shop_name']) ?>"></label>
        <div><button class="btn sm" type="submit">Lưu</button></div>
      </div>
    </form>
    <?php if ($configured['email']): ?><div class="box"><div class="bd"><span class="label">GỬI THỬ EMAIL</span><?= $testForm('email', 'email nhận thử', 'email') ?></div></div><?php endif; ?>
  </div>

  <div style="display:grid;gap:20px;align-content:start">
    <form class="box" id="zns" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="zns">
      <header><h2>Zalo ZNS</h2><?= $onBadge('zns') ?></header>
      <div class="bd">
        <p class="hint" style="margin:0">Cần Zalo OA đã xác thực và mẫu tin đã được Zalo duyệt. Chỉ gửi cho số Việt Nam, có tính phí theo mẫu. Sự kiện nào chưa có template ID thì không gửi Zalo.</p>
        <?= $toggle('zns', 'Gửi Zalo ZNS cho khách chọn Zalo') ?>
        <label class="field"><span class="label">APP ID (ỨNG DỤNG ZALO LIÊN KẾT OA)</span><input class="input sm mono" name="zns_app_id" value="<?= h($s['zns_app_id']) ?>" inputmode="numeric"></label>
        <?= $secretField('zns_secret', 'Secret key của ứng dụng') ?>
        <?= $secretField('zns_access_token', 'Access token OA') ?>
        <?= $secretField('zns_refresh_token', 'Refresh token OA') ?>
        <p class="hint" style="margin:0">Hệ thống tự làm mới access token bằng refresh token khi hết hạn<?= $s['zns_token_expires'] !== '' ? ' (hạn hiện tại: ' . h(date('H:i d/m/Y', (int) strtotime($s['zns_token_expires']))) . ')' : '' ?>.</p>
        <label class="field"><span class="label">ĐỊA CHỈ API GỬI TIN</span><input class="input sm mono" name="zns_endpoint" value="<?= h($s['zns_endpoint']) ?>"></label>
        <span class="label">MẪU THEO SỰ KIỆN · THAM SỐ MỖI DÒNG "ten_tham_so={bien}"</span>
        <?php foreach (Notify::EVENTS as $ev): $z = $zns[$ev] ?? null; ?>
          <details<?= $z ? ' open' : '' ?>>
            <summary style="cursor:pointer;min-height:36px;display:flex;align-items:center;font-size:14px"><?= h(Notify::EVENT_LABEL[$ev]) ?><?= $z ? ' · <span class="mono" style="margin-left:6px">#' . h($z['id']) . '</span>' : '' ?></summary>
            <div style="display:grid;grid-template-columns:140px 1fr;gap:8px;margin:6px 0 10px">
              <input class="input sm mono" name="tpl[<?= h($ev) ?>][id]" value="<?= h($z['id'] ?? '') ?>" placeholder="Template ID" aria-label="Template ID — <?= h(Notify::EVENT_LABEL[$ev]) ?>" inputmode="numeric">
              <textarea class="textarea mono" name="tpl[<?= h($ev) ?>][params]" rows="2" style="min-height:60px;font-size:13px" aria-label="Tham số — <?= h(Notify::EVENT_LABEL[$ev]) ?>"><?= h($z['params'] ?? Zns::DEFAULT_PARAMS) ?></textarea>
            </div>
          </details>
        <?php endforeach; ?>
        <div><button class="btn sm" type="submit">Lưu</button></div>
      </div>
    </form>
    <?php if ($configured['zns']): ?><div class="box"><div class="bd"><span class="label">GỬI THỬ ZALO (DÙNG MẪU "ĐÃ NHẬN TIỀN", DỮ LIỆU GIẢ)</span><?= $testForm('zns', 'số điện thoại nhận thử', 'tel', '<input type="hidden" name="event" value="paid">') ?></div></div><?php endif; ?>

    <form class="box" id="sms" method="post" action="/admin/thong-bao">
      <?= Csrf::field() ?><input type="hidden" name="section" value="sms">
      <header><h2>SMS</h2><?= $onBadge('sms') ?></header>
      <div class="bd">
        <p class="hint" style="margin:0">Chỉ cho số Việt Nam, có tính phí. Tin gửi không dấu. Với brandname chăm sóc khách hàng, nội dung phải khớp mẫu đã đăng ký với nhà mạng (sửa ở "Mẫu tin" bên dưới cho khớp).</p>
        <?= $toggle('sms', 'Gửi SMS cho khách chọn SMS') ?>
        <label class="field"><span class="label">NHÀ CUNG CẤP</span><select class="input sm" name="sms_provider">
          <?php foreach (Sms::PROVIDERS as $k => $v): ?><option value="<?= h($k) ?>"<?= $s['sms_provider'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
        </select></label>
        <?= $secretField('sms_api_key', 'API key (eSMS)') ?>
        <?= $secretField('sms_secret_key', 'Secret key (eSMS)') ?>
        <label class="field"><span class="label">BRANDNAME (eSMS)</span><input class="input sm mono" name="sms_brandname" value="<?= h($s['sms_brandname']) ?>" maxlength="11"></label>
        <label class="check" style="font-size:14px"><input type="checkbox" name="sms_sandbox" value="1"<?= $s['sms_sandbox'] === '1' ? ' checked' : '' ?>> Chế độ thử của eSMS (không gửi thật, không mất tiền)</label>
        <label class="field"><span class="label">ĐỊA CHỈ API (NHÀ CUNG CẤP KHÁC)</span><input class="input sm mono" name="sms_url" value="<?= h($s['sms_url']) ?>" placeholder="https://…"></label>
        <?= $secretField('sms_auth', 'Header Authorization (nhà cung cấp khác)') ?>
        <div><button class="btn sm" type="submit">Lưu</button></div>
      </div>
    </form>
    <?php if ($configured['sms']): ?><div class="box"><div class="bd"><span class="label">GỬI THỬ SMS</span><?= $testForm('sms', 'số điện thoại nhận thử', 'tel') ?></div></div><?php endif; ?>
  </div>
</div>

<section class="box" id="templates">
  <header><h2>Mẫu tin cho khách</h2><span class="label">THEO NGÔN NGỮ KHÁCH CHỌN KHI ĐẶT</span></header>
  <div class="bd">
    <p class="hint" style="margin:0">Mẫu dùng chung cho Web Push, SMS (tự bỏ dấu), email (có thêm tiêu đề). Zalo dùng mẫu đã duyệt trên Zalo. Để trống nội dung = không gửi sự kiện đó. Biến dùng được:
      <?php foreach (Notify::VARS as $k => $v): ?><span class="mono" title="<?= h($v) ?>" style="white-space:nowrap">{<?= h($k) ?>}</span> <?php endforeach; ?></p>
    <?php foreach (Notify::EVENTS as $ev): ?>
      <details id="tpl-<?= h($ev) ?>">
        <summary style="cursor:pointer;min-height:40px;display:flex;align-items:center;font-weight:600"><?= h(Notify::EVENT_LABEL[$ev]) ?>
          <?php if (!empty($templates[$ev])): ?><span class="label" style="margin-left:8px">ĐÃ SỬA: <?= h(implode(', ', array_map('strtoupper', array_keys($templates[$ev])))) ?></span><?php endif; ?></summary>
        <div style="display:grid;gap:12px;margin:8px 0 16px">
        <?php foreach (AdminNotify::LANG_NAMES as $lang => $lname):
            $cur = $templates[$ev][$lang] ?? null;
            $def = Notify::defaultTemplate($ev, $lang);
            $val = $cur ?? $def; ?>
          <form method="post" action="/admin/thong-bao" style="display:grid;gap:6px;padding:10px;border:1px solid var(--rule);border-radius:10px" lang="<?= h($lang) ?>">
            <?= Csrf::field() ?><input type="hidden" name="section" value="template"><input type="hidden" name="event" value="<?= h($ev) ?>"><input type="hidden" name="lang" value="<?= h($lang) ?>">
            <span class="label"><?= h($lname) ?><?= $cur ? ' · ĐÃ SỬA' : ' · MẶC ĐỊNH' ?></span>
            <input class="input sm" name="subject" value="<?= h((string) $val['subject']) ?>" aria-label="Tiêu đề email — <?= h(Notify::EVENT_LABEL[$ev]) ?> — <?= h($lname) ?>" placeholder="Tiêu đề email / thông báo">
            <textarea class="textarea" name="body" rows="3" style="min-height:76px;font-size:14px" aria-label="Nội dung — <?= h(Notify::EVENT_LABEL[$ev]) ?> — <?= h($lname) ?>"><?= h((string) $val['body']) ?></textarea>
            <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" type="submit">Lưu</button><?php if ($cur): ?><button class="btn ghost sm" type="submit" name="reset" value="1">Dùng mẫu mặc định</button><?php endif; ?></div>
          </form>
        <?php endforeach; ?>
        </div>
      </details>
    <?php endforeach; ?>
  </div>
</section>

<section class="box" id="log">
  <header><h2>Nhật ký gửi</h2><span class="label">200 TIN GẦN NHẤT · GIỮ 90 NGÀY</span></header>
  <div class="bd">
    <form method="get" action="/admin/thong-bao#log" style="display:flex;gap:8px;flex-wrap:wrap">
      <select class="input sm" name="ch" aria-label="Lọc theo kênh" style="width:auto"><option value="">Mọi kênh</option>
        <?php foreach (Notify::CHANNEL_LABEL as $k => $v): ?><option value="<?= h($k) ?>"<?= $ch === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
      <select class="input sm" name="st" aria-label="Lọc theo trạng thái" style="width:auto"><option value="">Mọi trạng thái</option>
        <?php foreach (Notify::STATUS_LABEL as $k => $v): ?><option value="<?= h($k) ?>"<?= $st === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
      <button class="btn ghost sm" type="submit">Lọc</button>
    </form>
  </div>
  <?php if (!$logs): ?>
    <p class="muted" style="padding:0 20px 16px;margin:0">Chưa có tin nào.</p>
  <?php else: ?>
  <div class="tbl"><table class="ntf-log" style="min-width:760px" data-testid="notify-log">
    <thead><tr><th>Lúc</th><th>Đơn</th><th>Sự kiện</th><th>Kênh · người nhận</th><th>Nội dung</th><th>Trạng thái</th></tr></thead>
    <tbody>
    <?php foreach ($logs as $n): ?>
      <tr>
        <td class="mono"><?= h(date('H:i d/m', (int) strtotime($n['created_at']))) ?><?php if ($n['status'] === 'queued' && $n['run_after'] > $n['created_at']): ?><div class="sub">hẹn <?= h(date('H:i d/m', (int) strtotime($n['run_after']))) ?></div><?php endif; ?></td>
        <td><?= $n['order_id'] ? '<a href="/admin/don/' . (int) $n['order_id'] . '">' . h(App\Orders::displayCode($n['code'])) . '</a>' : '—' ?></td>
        <td><?= h(Notify::EVENT_LABEL[$n['event']] ?? $n['event']) ?> <span class="label"><?= h(strtoupper($n['lang'])) ?></span></td>
        <td><?= h(Notify::CHANNEL_LABEL[$n['channel']] ?? $n['channel']) ?><div class="sub mono"><?= h(Notify::maskRecipient((string) $n['channel'], (string) $n['recipient'])) ?></div></td>
        <td style="max-width:340px"><?= $n['subject'] ? '<b>' . h($n['subject']) . '</b><br>' : '' ?><?= h(mb_strimwidth((string) $n['body'], 0, 220, '…')) ?></td>
        <td><span class="pill <?= h($n['status']) ?>"><?= h(Notify::STATUS_LABEL[$n['status']] ?? $n['status']) ?></span>
          <?php if ((int) $n['attempts'] > 1): ?><div class="sub"><?= (int) $n['attempts'] ?> lần</div><?php endif; ?>
          <?php if ($n['last_error']): ?><div class="sub err"><?= h(mb_strimwidth((string) $n['last_error'], 0, 160, '…')) ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<script src="<?= asset('js/admin-notify.js') ?>" defer></script>
