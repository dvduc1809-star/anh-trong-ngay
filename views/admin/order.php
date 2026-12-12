<?php
use App\Cash;
use App\Clock;
use App\Contact;
use App\Controllers\Admin;
use App\Csrf;
use App\I18n;
use App\Settings;
use App\Images;
use App\Orders;
use App\PrintFiles;

$code = Orders::displayCode($o['code']);
$slot = $o['slot_at'] ? new DateTimeImmutable($o['slot_at']) : null;
$canZip = in_array($o['status'], Admin::PRINTABLE, true);
$photosGone = $photos && !array_filter($photos, fn ($p) => $p['file'] !== '');
$due = Orders::amountDue($o);
$next = Orders::nextStatus($o);
$editable = $isOwner && in_array($o['status'], Orders::EDITABLE, true);
$langs = I18n::NAMES;
$isCash = ($o['pay_method'] ?? 'bank') === 'cash';
$appLink = $o['contact_app'] ? Contact::link((string) $o['contact_app'], $o['contact_id'], (string) $o['phone']) : null;
$noShow = Cash::noShowDue($o, Clock::now(), Settings::int('cash_noshow_hours'));
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <a href="/admin" class="label" style="text-decoration:none">← ĐƠN HÀNG</a>
    <h1><?= h($code) ?> · <?= h($o['name']) ?></h1>
    <span><span class="pill <?= h($o['status']) ?>"><?= h(Admin::STATUS_LABEL[$o['status']] ?? $o['status']) ?></span></span>
  </div>
  <div class="acts" style="flex-wrap:wrap">
    <?php if ($canZip && !$photosGone): ?>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip?copies=0">Zip mỗi ảnh 1 tệp</a>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip" data-testid="zip">Tải file in (đủ số tấm)</a>
    <?php endif; ?>
    <?php if ($o['status'] === 'pending_cash'): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="cash_collect"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn sm" type="submit" data-testid="cash-collect">Đã nhận <?= num($o['total']) ?> ₫ tiền mặt &amp; giao ảnh</button>
      </form>
      <?php if ((string) $o['print_state'] === ''): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="cash_release"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn ghost sm" type="submit" data-testid="cash-release">In ngay</button>
      </form>
      <?php endif; ?>
      <?php if ($noShow): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="no_show"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn ghost sm danger-t" type="submit" data-testid="no-show">Không tới nhận</button>
      </form>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($next !== null): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="next"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn sm" type="submit" data-testid="next"<?= $next === 'paid' ? ' onclick="return confirm(\'Xác nhận đã nhận đủ ' . num($o['total']) . ' ₫?\')"' : '' ?>><?= h(Admin::nextLabel($o)) ?></button>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($o['review_note']): ?><div class="flash err">Cần chú ý: <?= h($o['review_note']) ?></div><?php endif; ?>
<?php if ($o['note']): ?><div class="notice info"><b>Ghi chú của khách:</b> <?= h($o['note']) ?></div><?php endif; ?>

<div class="grid2">
  <section class="box">
    <header><h2>Thông tin đơn</h2><span class="label">ĐẶT <?= h(date('H:i d/m', strtotime((string) $o['submitted_at']))) ?></span></header>
    <div class="bd kv" style="font-size:13px">
      <div><span>KHÁCH</span><span><?= h($o['name']) ?></span></div>
      <div><span>ĐIỆN THOẠI</span><span><a href="tel:<?= h($o['phone']) ?>"><?= h($o['phone']) ?></a> · <a href="https://zalo.me/<?= h(ltrim((string) $o['phone'], '+')) ?>" target="_blank" rel="noopener">Zalo</a></span></div>
      <?php if ($o['email']): ?><div><span>EMAIL</span><span><a href="mailto:<?= h($o['email']) ?>"><?= h($o['email']) ?></a></span></div><?php endif; ?>
      <?php if ($o['contact_app']): ?><div><span>LIÊN LẠC QUA</span><span data-testid="contact-app"><?= h(Contact::APPS[$o['contact_app']] ?? $o['contact_app']) ?> · <?php if ($appLink): ?><a href="<?= h($appLink) ?>" target="_blank" rel="noopener"><?= h($o['contact_id'] ?: $o['phone']) ?></a><?php else: ?><span class="mono"><?= h($o['contact_id'] ?: $o['phone']) ?></span> <span class="muted">(mở ứng dụng, tìm theo ID)</span><?php endif; ?></span></div><?php endif; ?>
      <div><span>NGÔN NGỮ</span><span><?= h($langs[$o['lang']] ?? $o['lang']) ?></span></div>
      <div><span>NHẬN THÔNG BÁO</span><span data-testid="notify-channels"><?= h(implode(', ', array_map(fn ($c) => App\Notify::CHANNEL_LABEL[$c], App\Notify::orderChannels($o))) ?: 'không chọn') ?><?= $pushSubs ? ' · Web Push (' . (int) $pushSubs . ' thiết bị)' : '' ?></span></div>
      <div><span>THANH TOÁN</span><span data-testid="pay-method"><?= $isCash ? '<b>Tiền mặt khi nhận</b>' . ($o['print_after'] ? ' · in từ ' . h(date('H:i d/m', strtotime((string) $o['print_after']))) : '') : 'Chuyển khoản (VietQR)' ?></span></div>
      <div><span>CÁC KHỔ</span><span data-testid="summary"><?= h($o['summary']) ?></span></div>
      <div><span>SỐ TẤM · TỜ A4</span><span><?= (int) $o['qty_total'] ?> tấm · ~<?= (int) $o['sheets'] ?> tờ</span></div>
      <div><span>NHẬN</span><span><?= $o['method'] === 'ship' ? 'Giao · ' . h($o['zone_name']) : 'Tại tiệm' ?><?= $slot ? ' · ' . h($slot->format('H:i d/m')) : '' ?></span></div>
      <?php if ($o['method'] === 'ship'): ?><div><span>ĐỊA CHỈ</span><span><?= h($o['address']) ?></span></div><?php endif; ?>
      <div><span>TẠM TÍNH</span><span><?= num($o['subtotal']) ?></span></div>
      <?php if ($o['coupon_code']): ?><div><span>MÃ GIẢM GIÁ</span><span><?= h($o['coupon_code']) ?> · −<?= num((int) $o['discount'] + (int) $o['ship_discount']) ?></span></div><?php endif; ?>
      <div><span>PHÍ GIAO</span><span><?= num($o['ship_fee']) ?></span></div>
      <div><span>TỔNG</span><span style="font-weight:600" data-testid="total"><?= num($o['total']) ?></span></div>
      <div><span>ĐÃ NHẬN</span><span><?= num($o['paid_amount']) ?><?= (int) $o['refunded_amount'] ? ' · đã hoàn ' . num($o['refunded_amount']) : '' ?></span></div>
      <?php if ((int) $o['paid_amount'] > 0 && $due !== 0): ?>
        <div><span><?= $due > 0 ? 'CẦN THU THÊM' : 'CẦN HOÀN' ?></span><span style="font-weight:600;color:var(--warn)" data-testid="due"><?= num(abs($due)) ?></span></div>
      <?php endif; ?>
    </div>
  </section>

  <section class="box">
    <header><h2>Nhật ký</h2></header>
    <div class="bd">
      <div class="tbl"><table style="min-width:0">
        <tbody>
        <?php foreach ($events as $e): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($e['created_at']))) ?></td><td><?= h($e['from_status'] === $e['to_status'] ? 'Ghi chú' : (Admin::STATUS_LABEL[$e['to_status']] ?? $e['to_status'])) ?><?php if ($e['note']): ?><div class="sub"><?= h($e['note']) ?></div><?php endif; ?></td><td class="sub"><?= h($e['actor']) ?></td></tr>
        <?php endforeach; ?>
        <?php foreach ($payments as $p): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($p['received_at']))) ?></td><td>Tiền vào <?= num($p['amount']) ?><div class="sub"><?= h($p['content']) ?></div></td><td class="sub">ngân hàng</td></tr>
        <?php endforeach; ?>
        <?php foreach ($refunds as $r): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('d/m', strtotime($r['refunded_at']))) ?></td><td>Hoàn <?= num($r['amount']) ?><div class="sub"><?= h($r['reason']) ?><?= $r['txn_ref'] ? ' · ' . h($r['txn_ref']) : '' ?></div></td><td class="sub"><?= h($r['actor']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </section>
</div>

<?php if ($notifications): ?>
<section class="box" id="thong-bao" data-testid="order-notifications">
  <header><h2>Thông báo đã gửi cho khách</h2><span class="label"><?= count($notifications) ?> TIN</span></header>
  <div class="tbl"><table class="ntf-log" style="min-width:560px">
    <tbody>
    <?php foreach ($notifications as $n): ?>
      <tr>
        <td class="mono" style="white-space:nowrap"><?= h(date('H:i d/m', (int) strtotime($n['sent_at'] ?? $n['run_after']))) ?></td>
        <td><?= h(App\Notify::EVENT_LABEL[$n['event']] ?? $n['event']) ?><div class="sub"><?= h(App\Notify::CHANNEL_LABEL[$n['channel']] ?? $n['channel']) ?> · <?= h(App\Notify::maskRecipient((string) $n['channel'], (string) $n['recipient'])) ?></div></td>
        <td><span class="pill <?= h($n['status']) ?>"><?= h(App\Notify::STATUS_LABEL[$n['status']] ?? $n['status']) ?></span><?php if ($n['status'] === 'queued' && $n['run_after'] > App\Clock::sql()): ?><div class="sub">hẹn <?= h(date('H:i d/m', (int) strtotime($n['run_after']))) ?></div><?php endif; ?><?php if ($n['last_error']): ?><div class="sub err"><?= h(mb_strimwidth((string) $n['last_error'], 0, 140, '…')) ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>

<section class="box">
  <header><h2><?= count($items) ?> dòng · <?= count(array_filter($photos, fn ($p) => ($p['kind'] ?? 'photo') !== 'id_src')) ?> ảnh</h2><span class="label">KHUNG CẮT KHÁCH ĐÃ CHỌN</span></header>
  <div class="bd">
    <?php if ($photosGone): ?><p class="muted" style="margin:0">Ảnh của đơn này đã được tự xoá sau 7 ngày.</p><?php endif; ?>
    <div class="ph-grid">
      <?php
      $no = [];
      foreach ($items as $it):
          $p = $photos[(int) $it['photo_id']] ?? null;
          if ($p === null) continue;
          $no[(int) $p['id']] ??= count($no) + 1;
          [$pw, $ph] = Images::orientPaper((int) $p['w_px'], (int) $p['h_px'], (int) $it['w_mm'], (int) $it['h_mm']);
          $fit = $it['fit_mode'] === 'fit';
          $addons = array_map(fn ($a) => mb_strtoupper((string) $a['name']), Orders::itemAddons($it));
          if ($it['product_type'] === \App\IdPhoto::TYPE):
              $src = $p['src_id'] !== null ? ($photos[(int) $p['src_id']] ?? null) : null;
              $m = \App\IdPhoto::meta($p) ?? [];
              $chk = array_map(fn ($c) => \App\IdPhoto::CHECK_LABELS[$c] ?? $c, (array) ($m['checks'] ?? []));
      ?>
        <div class="cell" data-testid="item-id">
          <?php if ($p['file'] !== ''): ?>
          <a class="proofbox id-proof" href="/admin/dong/<?= (int) $it['id'] ?>/anh-the" style="height:170px" aria-label="Xem ảnh gốc và ảnh thẻ đã xử lý">
            <?php if ($src && $src['file'] !== ''): ?><img src="/admin/anh/<?= (int) $src['id'] ?>" alt="Ảnh gốc" loading="lazy"><?php endif; ?>
            <img src="/admin/anh/<?= (int) $p['id'] ?>" alt="Ảnh thẻ đã xử lý" loading="lazy">
            <?php if ($chk): ?><span class="badge-warn"><?= h(mb_strtoupper(implode(' · ', $chk))) ?></span><?php endif; ?>
          </a>
          <?php endif; ?>
          <span><b>Ảnh <?= str_pad((string) $no[(int) $p['id']], 2, '0', STR_PAD_LEFT) ?> · <?= h($it['size_name']) ?> · <?= (int) $it['qty'] ?> bộ × <?= (int) $it['pieces'] ?> tấm</b></span>
          <span class="sub">ảnh thẻ · <?= ($m['mode'] ?? '') === 'auto' ? 'tự căn' : 'chỉnh tay' ?> · nền <span class="mono"><?= h((string) ($m['bg'] ?? '')) ?></span><?= $addons ? ' · ' . h(implode(', ', $addons)) : '' ?> · <?= num((int) $it['unit_price'] + (int) $it['addons_price']) ?>/bộ = <?= num($it['line_total']) ?></span>
          <?php if ($p['file'] !== ''): ?><a class="sub" href="/admin/dong/<?= (int) $it['id'] ?>/anh-the" data-testid="id-admin-open"><?= \App\IdPhoto::canReedit($o, $it) ? 'Xem / chỉnh lại ảnh thẻ' : 'Xem ảnh gốc và ảnh đã xử lý' ?></a><?php endif; ?>
        </div>
      <?php continue; endif; ?>
        <div class="cell" data-testid="item">
          <?php if ($p['file'] !== ''): ?>
          <a class="proofbox" href="/admin/anh/<?= (int) $p['id'] ?>?full=1" target="_blank" rel="noopener" style="height:170px">
            <img class="line-proof" src="/admin/dong/<?= (int) $it['id'] ?>/xem-truoc" alt="Bản xem trước dòng <?= (int) $it['id'] ?>" loading="lazy">
            <?php if ($it['low_res']): ?><span class="badge-warn">ẢNH NHỎ · CÓ THỂ MỜ</span><?php endif; ?>
          </a>
          <?php endif; ?>
          <span><b>Ảnh <?= str_pad((string) $no[(int) $p['id']], 2, '0', STR_PAD_LEFT) ?> · <?= h($it['size_name']) ?> · <?= (int) $it['qty'] ?> tấm</b></span>
          <?php if (\App\Design::is((string) $it['product_type'])): $kind = ['polaroid' => 'polaroid', 'collage' => 'collage (ghép ảnh)', 'sticker' => 'sticker trên decal'][$it['product_type']]; ?>
          <span class="sub" data-testid="item-design"><?= h($kind) ?> · <?= h(\App\Design::describe($it)) ?><?= $addons ? ' · ' . h(implode(', ', $addons)) : '' ?> · <?= num((int) $it['unit_price'] + (int) $it['addons_price']) ?>/tấm = <?= num($it['line_total']) ?></span>
          <?php else: ?>
          <?php $pp = Images::params($it['params'] ?? null); $edits = array_filter([
              $pp['rotate'] ? 'xoay ' . $pp['rotate'] . '°' : '', $pp['landscape'] !== null ? ($pp['landscape'] ? 'giấy ngang' : 'giấy dọc') : '',
              ['bw' => 'đen trắng', 'sepia' => 'nâu cổ điển', 'none' => ''][$pp['filter']], $pp['border'] ? 'viền ' . $pp['border'] . ' mm' : '', $pp['date'] ? 'ghi ngày chụp' : '']); ?>
          <?php if (($p['color'] ?? 'srgb') === 'unconverted'): ?><span class="badge-warn" style="position:static">Hồ sơ màu <?= h((string) $p['icc']) ?> chưa chuyển sang sRGB — màu in có thể lệch</span><?php endif; ?>
          <span class="sub"><?= $fit ? 'giữ trọn' : 'in tràn' ?><?= $edits ? ' · ' . h(implode(', ', $edits)) : '' ?><?= $addons ? ' · ' . h(implode(', ', $addons)) : '' ?> · <?= num((int) $it['unit_price'] + (int) $it['addons_price']) ?>/tấm = <?= num($it['line_total']) ?></span>
          <?php endif; ?>
          <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" class="sub"><?= h($p['orig_name']) ?> · <?= (int) $p['w_px'] ?>×<?= (int) $p['h_px'] ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php if (in_array($o['status'], PrintFiles::BUILDABLE, true)):
    $state = (string) $o['print_state'];
    $ready = PrintFiles::ready($o);
    $origCount = count(array_filter($sheets, fn ($s) => $s['kind'] === 'order'));
    $counts = PrintFiles::counts((int) $o['id']);
    $stateLabel = match (true) {
        $ready => 'SẴN SÀNG',
        $state === 'error' => 'LỖI',
        $state === 'deleted' => 'ẢNH ĐÃ XOÁ',
        $printJob !== null => 'ĐANG CHỜ TẠO',
        default => 'CHƯA TẠO',
    };
?>
<section class="box" id="to-in" data-testid="sheets">
  <header><h2>Tờ in A4<?= $origCount ? ' · ' . $origCount . ' tờ' : '' ?><?= count($sheets) > $origCount ? ' + ' . (count($sheets) - $origCount) . ' in lại' : '' ?></h2><span class="label" data-testid="print-state"><?= h($stateLabel) ?></span></header>
  <div class="bd">
    <?php if ($state === 'error' && $o['print_error']): ?><div class="notice err" role="alert">Lỗi tạo file in: <?= h((string) $o['print_error']) ?></div><?php endif; ?>
    <?php if ($printJob !== null && !$ready): ?><p class="muted" style="margin:0;font-size:13px">Cron đang tạo file in (mỗi lượt vài chục giây). Bấm "Tạo file in ngay" nếu cần gấp.</p><?php endif; ?>
    <div class="row" style="display:flex;flex-wrap:wrap;gap:8px">
      <?php if ($state !== 'deleted' && !$photosGone): ?>
        <a class="btn sm" href="/admin/don/<?= (int) $o['id'] ?>/file-in.pdf" data-testid="pdf">Tải PDF in cả đơn</a>
        <?php if (!$ready): ?>
        <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/file-in"><?= Csrf::field() ?><input type="hidden" name="action" value="build"><button class="btn ghost sm" type="submit" data-testid="build">Tạo file in ngay</button></form>
        <?php endif; ?>
        <?php if ($isOwner && $sheets && $counts['printed'] + $counts['printing'] === 0): ?>
        <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/file-in" onsubmit="return confirm('Ghép lại toàn bộ tờ theo thông số máy in hiện tại?')"><?= Csrf::field() ?><input type="hidden" name="action" value="rebuild"><button class="btn ghost sm" type="submit" data-testid="rebuild">Ghép lại</button></form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if (!$sheets): ?>
      <p class="muted" style="margin:0">Chưa ghép tờ. File in được tự tạo sau khi đơn đã trả tiền.</p>
    <?php else: ?>
    <div class="sheet-grid">
      <?php foreach ($sheets as $s): $name = $s['kind'] === 'reprint' ? 'In lại #' . (int) $s['seq'] : 'Tờ ' . (int) $s['seq'] . '/' . $origCount; ?>
      <div class="sheet-card" data-testid="sheet" data-status="<?= h($s['status']) ?>">
        <?php if (!$photosGone): ?><a href="/admin/to/<?= (int) $s['id'] ?>.png" target="_blank" rel="noopener"><img src="/admin/to/<?= (int) $s['id'] ?>.png" alt="Xem trước <?= h($name) ?>" loading="lazy" width="210" height="297"></a><?php endif; ?>
        <div class="row"><b><?= h($name) ?></b><span class="pill s-<?= h($s['status']) ?>"><?= h(PrintFiles::STATUS_LABEL[$s['status']] ?? $s['status']) ?></span></div>
        <span><?= h($mediaNames[(int) $s['media_id']] ?? '') ?> · <?= (int) $s['pieces'] ?> tấm<?= $s['full'] ? ' · ' . ($s['spec']['borderless'] ? 'không lề' : 'thu nhỏ, có lề') : '' ?></span>
        <?php if ($s['reason']): ?><span class="why">Lý do in lại: <?= h((string) $s['reason']) ?></span><?php endif; ?>
        <?php if ($s['status'] === 'failed' && $s['error']): ?><span class="why">Lỗi: <?= h((string) $s['error']) ?></span><?php endif; ?>
        <?php if ($s['status'] === 'printing' && !empty($s['agent_id'])): ?><span data-testid="sheet-agent">Agent <?= h((string) ($agentNames[(int) $s['agent_id']] ?? '#' . (int) $s['agent_id'])) ?> đang in<?= $s['lease_until'] ? ' · hết hạn ' . h(date('H:i', (int) strtotime((string) $s['lease_until']))) : '' ?></span><?php endif; ?>
        <?php if (!empty($s['needs_check'])): ?><span class="check-tag" data-testid="needs-check">Có thể đã in một phần — kiểm tra trước khi in lại</span>
          <form method="post" action="/admin/to/<?= (int) $s['id'] ?>"><?= Csrf::field() ?><input type="hidden" name="action" value="clear_check"><button class="btn ghost sm" type="submit" data-testid="clear-check">Đã kiểm tra, cho agent in lại</button></form>
        <?php endif; ?>
        <?php if (!$photosGone): ?><a class="btn ghost sm" href="/admin/to/<?= (int) $s['id'] ?>.pdf">Tải PDF tờ này</a><?php endif; ?>
        <form method="post" action="/admin/to/<?= (int) $s['id'] ?>"><?= Csrf::field() ?>
          <select class="input" name="action" aria-label="Trạng thái <?= h($name) ?>">
            <?php foreach (PrintFiles::STATUS_LABEL as $k => $lbl): ?><option value="<?= h($k) ?>"<?= $k === $s['status'] ? ' selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?>
          </select>
          <button class="btn ghost sm" type="submit">Lưu</button>
        </form>
        <?php if (!$photosGone): ?>
        <details><summary>In lại tờ này…</summary>
          <form method="post" action="/admin/to/<?= (int) $s['id'] ?>"><?= Csrf::field() ?><input type="hidden" name="action" value="reprint">
            <input class="input" name="reason" maxlength="200" required placeholder="Lý do (vd: mực lem)" aria-label="Lý do in lại <?= h($name) ?>">
            <button class="btn sm" type="submit">In lại</button>
          </form>
        </details>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php if (!$photosGone): ?>
    <details>
      <summary class="label" style="cursor:pointer;min-height:44px;display:flex;align-items:center">In lại một số tấm của một dòng…</summary>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/in-lai" class="pr-form" data-testid="reprint-item"><?= Csrf::field() ?>
        <label class="field"><span class="label">DÒNG</span><select class="input" name="item_id">
          <?php foreach ($items as $it): if ((int) $it['qty'] < 1) continue; ?><option value="<?= (int) $it['id'] ?>">Ảnh <?= str_pad((string) ($no[(int) $it['photo_id']] ?? 0), 2, '0', STR_PAD_LEFT) ?> · <?= h($it['size_name']) ?> · <?= Orders::pieceCount($it) ?> tấm</option><?php endforeach; ?>
        </select></label>
        <label class="field"><span class="label">SỐ TẤM</span><input class="input mono" name="qty" value="1" inputmode="numeric" required></label>
        <label class="field" style="grid-column:1/-1"><span class="label">LÝ DO (BẮT BUỘC)</span><input class="input" name="reason" maxlength="200" required></label>
        <div><button class="btn sm" type="submit">Thêm tờ in lại</button></div>
      </form>
    </details>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($editable): ?>
<section class="box" id="sua">
  <header><h2>Sửa đơn</h2><span class="label">CHỈ CHỦ TIỆM · TRƯỚC KHI IN</span></header>
  <form class="bd" method="post" action="/admin/don/<?= (int) $o['id'] ?>/sua" data-testid="edit-form">
    <?= Csrf::field() ?>
    <div class="tbl"><table style="min-width:620px">
      <thead><tr><th>Ảnh</th><th>Khổ</th><th>Số tấm (0 = bỏ)</th><th>Chế độ</th><th>Tuỳ chọn</th></tr></thead>
      <tbody>
      <?php $i = 0; foreach ($items as $it): $p = $photos[(int) $it['photo_id']] ?? null; if ($p === null) continue; $chosen = array_map(fn ($a) => (int) $a['id'], Orders::itemAddons($it)); ?>
        <tr>
          <td class="sub">Ảnh <?= str_pad((string) ($no[(int) $p['id']] ?? 0), 2, '0', STR_PAD_LEFT) ?><input type="hidden" name="line[<?= $i ?>][item_id]" value="<?= (int) $it['id'] ?>"></td>
          <td><select class="input sm" name="line[<?= $i ?>][size_id]" aria-label="Khổ">
            <?php foreach ($sizes as $s): if ($s['product_type'] !== $it['product_type'] || (!$s['enabled'] && (int) $s['id'] !== (int) $it['size_id'])) continue;
                // ảnh thẻ đã xử lý theo đúng mẫu: không đổi sang mẫu khác ở đây (chỉnh lại ảnh thẻ nếu cần)
                // polaroid / collage / sticker: khung cắt và bố cục theo đúng kiểu / khổ đã chọn — giữ nguyên
                if (($it['product_type'] === \App\IdPhoto::TYPE || \App\Design::is((string) $it['product_type'])) && (int) $s['id'] !== (int) $it['size_id']) continue; ?>
              <option value="<?= (int) $s['id'] ?>"<?= (int) $s['id'] === (int) $it['size_id'] ? ' selected' : '' ?>><?= h($s['name']) ?><?= $s['enabled'] ? '' : ' (đã tắt)' ?></option>
            <?php endforeach; ?></select></td>
          <td><input class="input sm mono" style="width:80px" name="line[<?= $i ?>][qty]" value="<?= (int) $it['qty'] ?>" inputmode="numeric" aria-label="<?= $it['product_type'] === \App\IdPhoto::TYPE ? 'Số bộ' : 'Số tấm' ?>"><?= $it['product_type'] === \App\IdPhoto::TYPE ? '<span class="sub"> bộ</span>' : '' ?></td>
          <td><?php if ($it['product_type'] === \App\IdPhoto::TYPE): ?><span class="sub">ảnh thẻ</span><?php elseif (\App\Design::is((string) $it['product_type'])): ?><span class="sub"><?= h($it['product_type']) ?></span><?php else: ?><select class="input sm" name="line[<?= $i ?>][fit]" aria-label="Chế độ"><option value="fill"<?= $it['fit_mode'] === 'fill' ? ' selected' : '' ?>>In tràn</option><option value="fit"<?= $it['fit_mode'] === 'fit' ? ' selected' : '' ?>>Giữ trọn</option></select><?php endif; ?></td>
          <td><?php foreach ($addons as $a): if (!\App\Catalog::addonApplies($a, ['product_type' => $it['product_type'], 'id' => $it['size_id']])) continue; ?><label class="check" style="white-space:nowrap"><input type="checkbox" name="line[<?= $i ?>][addons][]" value="<?= (int) $a['id'] ?>"<?= in_array((int) $a['id'], $chosen, true) ? ' checked' : '' ?>> <?= h($a['name']) ?></label> <?php endforeach; ?></td>
        </tr>
      <?php $i++; endforeach; ?>
        <tr>
          <td><select class="input sm" name="line[<?= $i ?>][photo_id]" aria-label="Ảnh cho dòng mới"><option value="0">+ Dòng mới…</option>
            <?php foreach ($photos as $pid => $p): if ($p['file'] === '' || ($p['kind'] ?? 'photo') !== 'photo') continue; ?><option value="<?= (int) $pid ?>">Ảnh <?= str_pad((string) ($no[$pid] ?? 0), 2, '0', STR_PAD_LEFT) ?> · <?= h(mb_substr((string) $p['orig_name'], 0, 24)) ?></option><?php endforeach; ?></select></td>
          <td><select class="input sm" name="line[<?= $i ?>][size_id]" aria-label="Khổ dòng mới"><?php foreach ($sizes as $s): if (!$s['enabled'] || $s['product_type'] !== 'print') continue; ?><option value="<?= (int) $s['id'] ?>"><?= h($s['name']) ?></option><?php endforeach; ?></select></td>
          <td><input class="input sm mono" style="width:80px" name="line[<?= $i ?>][qty]" value="0" inputmode="numeric" aria-label="Số tấm dòng mới"></td>
          <td><select class="input sm" name="line[<?= $i ?>][fit]" aria-label="Chế độ dòng mới"><option value="fill">In tràn</option><option value="fit">Giữ trọn</option></select></td>
          <td></td>
        </tr>
      </tbody>
    </table></div>
    <label class="field"><span class="label">LÝ DO (BẮT BUỘC) — VD: KHÁCH NHỜ ĐỔI KHỔ</span><input class="input sm" name="reason" maxlength="200" required></label>
    <p class="muted" style="margin:0;font-size:12.5px">Giá tính lại theo bảng giá hiện tại. Đơn đã trả tiền: nếu tổng tăng, trang theo dõi đơn của khách hiện mã QR phần còn thiếu; nếu giảm, ghi khoản hoàn bên dưới sau khi chuyển trả.</p>
    <div><button class="btn sm" type="submit">Lưu thay đổi</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($isOwner && (int) $o['paid_amount'] > (int) $o['refunded_amount']): ?>
<section class="box" id="hoan-tien">
  <header><h2>Ghi nhận hoàn tiền</h2><span class="label">ANH CHUYỂN TAY CHO KHÁCH, Ở ĐÂY CHỈ GHI LẠI</span></header>
  <form class="bd" method="post" action="/admin/don/<?= (int) $o['id'] ?>/hoan-tien" onsubmit="return confirm('Ghi nhận khoản hoàn tiền này?')">
    <?= Csrf::field() ?>
    <div class="grid3c">
      <label class="field"><span class="label">SỐ TIỀN</span><input class="input sm mono" name="amount" inputmode="numeric" value="<?= $due < 0 ? num(-$due) : '' ?>" required></label>
      <label class="field"><span class="label">MÃ GIAO DỊCH (NẾU CÓ)</span><input class="input sm mono" name="txn_ref" maxlength="64"></label>
      <label class="field"><span class="label">LÝ DO</span><input class="input sm" name="reason" maxlength="300" required></label>
    </div>
    <div><button class="btn ghost sm" type="submit">Ghi nhận hoàn tiền</button></div>
  </form>
</section>
<?php endif; ?>

<?php if (!in_array($o['status'], ['done', 'cancelled'], true) && in_array('cancelled', Orders::TRANSITIONS[$o['status']] ?? [], true)): ?>
<section class="box">
  <header><h2>Huỷ đơn</h2></header>
  <form class="bd" method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai" onsubmit="return confirm('Huỷ đơn <?= h($code) ?>? Không hoàn tác được.')">
    <?= Csrf::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
    <label class="field"><span class="label">LÝ DO (BẮT BUỘC) — VD: KHÁCH HUỶ, ĐÃ HOÀN TIỀN</span><input class="input sm" name="reason" maxlength="300" required></label>
    <div><button class="btn danger sm" type="submit">Huỷ đơn</button></div>
  </form>
</section>
<?php endif; ?>
