<?php
use App\Controllers\Admin;
use App\Csrf;
use App\Images;
use App\Orders;

$code = Orders::displayCode($o['code']);
$slot = $o['slot_at'] ? new DateTimeImmutable($o['slot_at']) : null;
$canZip = in_array($o['status'], ['paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'review'], true);
$photosGone = $items && (string) $items[0]['file'] === '';
$next = Orders::nextStatus($o);
$editable = $isOwner && in_array($o['status'], Orders::EDITABLE, true);
$openAdj = array_filter($adjustments, fn ($a) => $a['status'] === 'open');
$adjLabel = ['charge' => 'Cần thu thêm', 'refund' => 'Hoàn tiền'];
$adjState = ['open' => 'chưa xong', 'done' => 'đã xong', 'void' => 'đã huỷ'];
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <a href="/admin" class="label" style="text-decoration:none">← ĐƠN HÀNG</a>
    <h1><?= h($code) ?> · <?= h($o['name']) ?></h1>
    <span><span class="pill <?= h($o['status']) ?>"><?= h(Admin::STATUS_LABEL[$o['status']] ?? $o['status']) ?></span></span>
  </div>
  <div class="acts" style="flex-wrap:wrap">
    <?php if ($canZip && !$photosGone): ?>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip?copies=0">Zip mỗi dòng 1 tệp</a>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip" data-testid="zip">Tải file in (đủ số tấm)</a>
    <?php endif; ?>
    <?php if ($next !== null): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="next"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn sm" type="submit" data-testid="next"<?= in_array($o['status'], ['pending', 'pending_cash', 'review', 'expired'], true) ? ' onclick="return confirm(\'Xác nhận đã nhận đủ ' . num($o['total']) . 'đ?\')"' : '' ?>><?= h(Admin::nextLabel($o)) ?></button>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($o['review_note']): ?><div class="flash err">Cần chú ý: <?= h($o['review_note']) ?></div><?php endif; ?>
<?php foreach ($openAdj as $a): ?><div class="flash err" data-testid="open-adj"><?= h($adjLabel[$a['kind']]) ?>: <?= num($a['amount']) ?>đ — <?= h($a['reason']) ?></div><?php endforeach; ?>
<?php if ($o['note']): ?><div class="notice info"><b>Ghi chú của khách:</b> <?= h($o['note']) ?></div><?php endif; ?>

<div class="grid2">
  <section class="box">
    <header><h2>Thông tin đơn</h2><span class="label">ĐẶT <?= h(date('H:i d/m', strtotime((string) $o['submitted_at']))) ?></span></header>
    <div class="bd kv" style="font-size:13px">
      <div><span>KHÁCH</span><span><?= h($o['name']) ?></span></div>
      <div><span>ĐIỆN THOẠI</span><span><a href="tel:<?= h($o['phone']) ?>"><?= h($o['phone']) ?></a> · <a href="https://zalo.me/<?= h(ltrim((string) $o['phone'], '+')) ?>" target="_blank" rel="noopener">Zalo</a></span></div>
      <div><span>NGÔN NGỮ</span><span><?= $o['lang'] === 'en' ? 'English' : 'Tiếng Việt' ?></span></div>
      <div><span>TÓM TẮT</span><span><?= h($o['summary'] ?? '') ?></span></div>
      <div><span>SỐ TẤM</span><span><?= (int) $o['qty_total'] ?> · ước tính <?= (int) $o['sheets_est'] ?> tờ A4</span></div>
      <div><span>NHẬN</span><span><?= $o['method'] === 'ship' ? 'Giao · ' . h($o['zone_name']) : 'Tại tiệm' ?><?= $slot ? ' · ' . h($slot->format('H:i d/m')) : '' ?></span></div>
      <?php if ($o['method'] === 'ship'): ?><div><span>ĐỊA CHỈ</span><span><?= h($o['address']) ?></span></div><?php endif; ?>
      <div><span>TIỀN ẢNH</span><span><?= num($o['subtotal']) ?></span></div>
      <?php if ((int) $o['discount'] > 0 || $o['coupon_code']): ?><div><span>MÃ GIẢM GIÁ</span><span><?= h((string) $o['coupon_code']) ?> · −<?= num($o['discount']) ?></span></div><?php endif; ?>
      <div><span>PHÍ GIAO</span><span><?= num($o['ship_fee']) ?></span></div>
      <div><span>TỔNG</span><span style="font-weight:600"><?= num($o['total']) ?></span></div>
      <div><span>ĐÃ NHẬN</span><span><?= num($o['paid_amount']) ?><?= $netPaid !== (int) $o['paid_amount'] ? ' (sau hoàn: ' . num($netPaid) . ')' : '' ?></span></div>
    </div>
  </section>

  <section class="box">
    <header><h2>Nhật ký</h2></header>
    <div class="bd">
      <div class="tbl"><table style="min-width:0">
        <tbody>
        <?php foreach ($events as $e): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($e['created_at']))) ?></td><td><?= h($e['from_status'] === $e['to_status'] ? 'Cập nhật' : (Admin::STATUS_LABEL[$e['to_status']] ?? $e['to_status'])) ?><?php if ($e['note']): ?><div class="sub"><?= h($e['note']) ?></div><?php endif; ?></td><td class="sub"><?= h($e['actor']) ?></td></tr>
        <?php endforeach; ?>
        <?php foreach ($payments as $p): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($p['received_at']))) ?></td><td>Tiền vào <?= num($p['amount']) ?><div class="sub"><?= h($p['content']) ?></div></td><td class="sub">ngân hàng</td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </section>
</div>

<section class="box" id="items">
  <header><h2><?= count($items) ?> dòng</h2><span class="label">KHUNG CẮT KHÁCH ĐÃ CHỌN</span></header>
  <div class="bd">
    <?php if ($photosGone): ?><p class="muted" style="margin:0">Ảnh của đơn này đã được tự xoá sau 7 ngày.</p><?php endif; ?>
    <?php foreach ($items as $i => $it):
        $fit = $it['fit_mode'] === 'fit';
        $adds = json_decode((string) $it['addons'], true) ?: [];
        $hasPhoto = (string) $it['file'] !== '' && $it['w_px'] !== null;
        [$pw, $ph] = $hasPhoto ? Images::orientPaper((int) $it['w_px'], (int) $it['h_px'], (int) $it['w_mm'], (int) $it['h_mm']) : [(int) $it['w_mm'], (int) $it['h_mm']];
    ?>
      <div class="itemrow" data-testid="item">
        <?php if ($hasPhoto): ?>
        <a class="proofbox" href="/admin/anh/<?= (int) $it['photo_id'] ?>?full=1" target="_blank" rel="noopener" aria-label="Xem ảnh gốc dòng <?= $i + 1 ?>">
          <span class="sheet<?= $fit ? ' fit' : '' ?>" style="aspect-ratio:<?= $pw ?>/<?= $ph ?>"><span class="in">
            <?php if ($fit): ?><img src="/admin/anh/<?= (int) $it['photo_id'] ?>" alt=""><?php else: ?>
            <img src="/admin/anh/<?= (int) $it['photo_id'] ?>" alt="" style="width:<?= 10000 / max(0.01, (float) $it['crop_w']) ?>%;height:<?= 10000 / max(0.01, (float) $it['crop_h']) ?>%;left:<?= -(float) $it['crop_x'] / max(0.01, (float) $it['crop_w']) * 100 ?>%;top:<?= -(float) $it['crop_y'] / max(0.01, (float) $it['crop_h']) * 100 ?>%">
            <?php endif; ?>
          </span></span>
        </a>
        <?php else: ?><span class="proofbox"></span><?php endif; ?>
        <div style="display:grid;gap:4px;min-width:0">
          <b class="mono"><?= str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) ?> · <?= (int) $it['qty'] ?> × <?= h($it['size_name']) ?> · <?= $fit ? 'giữ trọn' : 'in tràn' ?><?php foreach ($adds as $a): ?> · <?= h(mb_strtoupper((string) $a['name'])) ?><?php endforeach; ?></b>
          <span class="sub"><?= num((int) $it['unit_price'] + (int) $it['addon_price']) ?>đ/tấm · <?= num($it['line_total']) ?>đ · <?= h((string) $it['orig_name']) ?><?= $hasPhoto ? ' · ' . (int) $it['w_px'] . '×' . (int) $it['h_px'] : '' ?></span>
          <?php if ($it['low_res']): ?><span class="badge-warn static">ẢNH NHỎ · CÓ THỂ MỜ</span><?php endif; ?>
          <?php if ($editable): ?>
          <form class="editline" method="post" action="/admin/don/<?= (int) $o['id'] ?>/sua-dong">
            <?= Csrf::field() ?><input type="hidden" name="item" value="<?= (int) $it['id'] ?>">
            <select class="input sm" name="size_id" aria-label="Khổ dòng <?= $i + 1 ?>">
              <?php foreach ($sizes as $s): ?><option value="<?= (int) $s['id'] ?>"<?= (int) $s['id'] === (int) $it['size_id'] ? ' selected' : '' ?>><?= h($s['name']) ?><?= $s['enabled'] ? '' : ' (đang tắt)' ?></option><?php endforeach; ?>
            </select>
            <input class="input sm mono" name="qty" value="<?= (int) $it['qty'] ?>" inputmode="numeric" aria-label="Số tấm dòng <?= $i + 1 ?> (0 = bỏ dòng)">
            <input class="input sm" name="reason" maxlength="200" placeholder="Lý do sửa (bắt buộc)" aria-label="Lý do sửa dòng <?= $i + 1 ?>" required>
            <button class="btn ghost sm" type="submit">Sửa dòng</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if ($editable): ?><p class="hint" style="margin:8px 0 0">Sửa khổ / số tấm trước khi in (số tấm 0 = bỏ dòng). Giá tính lại theo bảng giá hiện tại; đơn đã trả tiền thì phần chênh lệch thành khoản cần thu thêm (khách thấy mã QR mới ở trang theo dõi) hoặc cần hoàn.</p><?php endif; ?>
  </div>
</section>

<?php if ($adjustments || ($isOwner && $netPaid > 0)): ?>
<section class="box" id="money">
  <header><h2>Thu thêm & hoàn tiền</h2></header>
  <div class="bd">
    <?php if ($adjustments): ?>
    <div class="tbl"><table style="min-width:0"><tbody>
      <?php foreach ($adjustments as $a): ?>
        <tr>
          <td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($a['created_at']))) ?></td>
          <td><?= h($adjLabel[$a['kind']]) ?> <b class="mono"><?= num($a['amount']) ?></b> · <?= h($adjState[$a['status']] ?? $a['status']) ?><div class="sub"><?= h($a['reason']) ?><?= $a['ref'] ? ' · GD ' . h($a['ref']) : '' ?></div></td>
          <td>
            <?php if ($isOwner && $a['status'] === 'open' && $a['kind'] === 'charge'): ?>
            <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/tien" style="display:flex;gap:6px;flex-wrap:wrap"><?= Csrf::field() ?><input type="hidden" name="action" value="settle"><input type="hidden" name="adj" value="<?= (int) $a['id'] ?>">
              <input class="input sm" name="ref" placeholder="Mã GD / tiền mặt" aria-label="Mã giao dịch" style="width:150px"><button class="btn ghost sm" type="submit">Đã thu</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php if ($isOwner && $netPaid > 0): ?>
    <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/tien" class="editline">
      <?= Csrf::field() ?><input type="hidden" name="action" value="refund">
      <label class="field"><span class="label">SỐ TIỀN ĐÃ HOÀN</span><input class="input sm mono" name="amount" inputmode="numeric" required style="width:130px"></label>
      <label class="field" style="flex:1 1 180px"><span class="label">LÝ DO</span><input class="input sm" name="reason" maxlength="200" required style="width:100%"></label>
      <label class="field"><span class="label">MÃ GIAO DỊCH</span><input class="input sm mono" name="ref" maxlength="64" style="width:150px"></label>
      <button class="btn ghost sm" type="submit" data-testid="refund">Ghi nhận hoàn tiền</button>
    </form>
    <p class="hint" style="margin:0">Hệ thống chỉ ghi nhận; anh tự chuyển tiền hoàn cho khách qua ngân hàng.</p>
    <?php endif; ?>
  </div>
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
