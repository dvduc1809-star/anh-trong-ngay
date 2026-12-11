<?php
use App\Controllers\Admin;
use App\Csrf;
use App\Images;
use App\Orders;

$code = Orders::displayCode($o['code']);
$slot = $o['slot_at'] ? new DateTimeImmutable($o['slot_at']) : null;
$canZip = in_array($o['status'], Admin::HAS_PRINT, true);
$next = Orders::next($o);
$photoNo = [];
foreach ($items as $it) {
    $photoNo[(int) $it['photo_id']] ??= count($photoNo) + 1;
}
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <a href="/admin" class="label" style="text-decoration:none">← ĐƠN HÀNG</a>
    <h1><?= h($code) ?> · <?= h($o['name']) ?></h1>
    <span><span class="pill <?= h($o['status']) ?>"><?= h(Admin::STATUS_LABEL[$o['status']]) ?></span></span>
  </div>
  <div class="acts" style="flex-wrap:wrap">
    <?php if ($canZip && !$photosGone): ?>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip?copies=0">Zip mỗi ảnh 1 tệp</a>
      <a class="btn ghost sm" href="/admin/don/<?= (int) $o['id'] ?>/zip" data-testid="zip">Tải file in (đủ số tấm)</a>
    <?php endif; ?>
    <?php if ($next !== null): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="next"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn sm" type="submit" data-testid="next"<?= in_array($o['status'], ['pending', 'review', 'expired'], true) ? ' onclick="return confirm(\'Xác nhận đã nhận đủ ' . num($o['total']) . 'đ?\')"' : '' ?>><?= h(Admin::nextLabel($o)) ?></button>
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
      <div><span>ĐIỆN THOẠI</span><span><a href="tel:<?= h($o['phone']) ?>"><?= h($o['phone']) ?></a> · <a href="https://zalo.me/<?= h(ltrim($o['phone'], '+')) ?>" target="_blank" rel="noopener">Zalo</a></span></div>
      <div><span>NGÔN NGỮ</span><span><?= $o['lang'] === 'en' ? 'English' : 'Tiếng Việt' ?></span></div>
      <div><span>SỐ TẤM</span><span><?= h(Orders::summary($items)) ?> · <?= (int) $o['qty_total'] ?> tấm</span></div>
      <div><span>GIẤY</span><span>khoảng <?= (int) $o['sheets_est'] ?> tờ A4</span></div>
      <div><span>NHẬN</span><span><?= $o['method'] === 'ship' ? 'Giao · ' . h($o['zone_name']) : 'Tại tiệm' ?><?= $slot ? ' · ' . h($slot->format('H:i d/m')) : '' ?></span></div>
      <?php if ($o['method'] === 'ship'): ?><div><span>ĐỊA CHỈ</span><span><?= h($o['address']) ?></span></div><?php endif; ?>
      <div><span>TẠM TÍNH</span><span><?= num($o['subtotal']) ?></span></div>
      <?php if ($o['coupon_code']): ?><div><span>MÃ GIẢM GIÁ</span><span><?= h($o['coupon_code']) ?> · −<?= num($o['discount']) ?></span></div><?php endif; ?>
      <div><span>PHÍ GIAO</span><span><?= num($o['ship_fee']) ?></span></div>
      <div><span>TỔNG</span><span style="font-weight:600"><?= num($o['total']) ?></span></div>
      <div><span>ĐÃ NHẬN QUA NGÂN HÀNG</span><span><?= num($o['paid_amount']) ?></span></div>
    </div>
  </section>

  <section class="box">
    <header><h2>Nhật ký</h2></header>
    <div class="bd">
      <div class="tbl"><table style="min-width:0">
        <tbody>
        <?php foreach ($events as $e): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($e['created_at']))) ?></td><td><?= h(Admin::STATUS_LABEL[$e['to_status']] ?? $e['to_status']) ?><?php if ($e['note']): ?><div class="sub"><?= h($e['note']) ?></div><?php endif; ?></td><td class="sub"><?= h($e['actor']) ?></td></tr>
        <?php endforeach; ?>
        <?php foreach ($payments as $p): ?>
          <tr><td class="mono" style="font-size:12px;white-space:nowrap"><?= h(date('H:i d/m', strtotime($p['received_at']))) ?></td><td>Tiền vào <?= num($p['amount']) ?><div class="sub"><?= h($p['content']) ?></div></td><td class="sub">ngân hàng</td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </section>
</div>

<section class="box">
  <header><h2><?= count($items) ?> dòng · <?= count($photoNo) ?> ảnh</h2><span class="label">KHUNG CẮT KHÁCH ĐÃ CHỌN</span></header>
  <div class="bd">
    <?php if ($photosGone): ?><p class="muted" style="margin:0">Ảnh của đơn này đã được tự xoá sau <?= Orders::KEEP_DAYS ?> ngày.</p><?php endif; ?>
    <div class="ph-grid" data-testid="items">
      <?php foreach ($items as $it):
          $fit = $it['fit_mode'] === 'fit';
          $has = !$photosGone && (string) $it['file'] !== '';
          [$pw, $ph] = $it['w_px'] ? Images::orientPaper((int) $it['w_px'], (int) $it['h_px'], (int) $it['w_mm'], (int) $it['h_mm']) : [(int) $it['w_mm'], (int) $it['h_mm']];
      ?>
        <div class="cell">
          <<?= $has ? 'a href="/admin/anh/' . (int) $it['photo_id'] . '?full=1" target="_blank" rel="noopener"' : 'span' ?> class="proofbox" style="height:170px">
            <span class="sheet<?= $fit ? ' fit' : '' ?>" style="aspect-ratio:<?= $pw ?>/<?= $ph ?>;height:130px"><span class="in">
              <?php if ($has && $fit): ?><img src="/admin/anh/<?= (int) $it['photo_id'] ?>" alt=""><?php elseif ($has): ?>
              <img src="/admin/anh/<?= (int) $it['photo_id'] ?>" alt="" style="width:<?= 10000 / max(0.01, (float) $it['crop_w']) ?>%;height:<?= 10000 / max(0.01, (float) $it['crop_h']) ?>%;left:<?= -(float) $it['crop_x'] / max(0.01, (float) $it['crop_w']) * 100 ?>%;top:<?= -(float) $it['crop_y'] / max(0.01, (float) $it['crop_h']) * 100 ?>%">
              <?php endif; ?>
            </span><i class="cm tl"></i><i class="cm tr"></i><i class="cm bl"></i><i class="cm br"></i></span>
            <?php if ($it['low_res']): ?><span class="badge-warn">ẢNH NHỎ · CÓ THỂ MỜ</span><?php endif; ?>
          </<?= $has ? 'a' : 'span' ?>>
          <span><b>Ảnh <?= str_pad((string) $photoNo[(int) $it['photo_id']], 2, '0', STR_PAD_LEFT) ?> · <?= h($it['size_name']) ?> × <?= (int) $it['qty'] ?></b></span>
          <span class="sub"><?= $fit ? 'giữ trọn' : 'in tràn' ?><?php foreach ($it['addon_list'] as $a): ?> · <?= h(mb_strtoupper((string) $a['name'])) ?><?php endforeach; ?> · <?= num($it['line_total']) ?>đ</span>
          <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" class="sub"><?= h((string) $it['orig_name']) ?><?= $it['w_px'] ? ' · ' . (int) $it['w_px'] . '×' . (int) $it['h_px'] : '' ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php if (!in_array($o['status'], ['done', 'cancelled'], true) && isset(Orders::TRANSITIONS[$o['status']]) && in_array('cancelled', Orders::TRANSITIONS[$o['status']], true)): ?>
<section class="box">
  <header><h2>Huỷ đơn</h2></header>
  <form class="bd" method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai" onsubmit="return confirm('Huỷ đơn <?= h($code) ?>? Không hoàn tác được.')">
    <?= Csrf::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
    <label class="field"><span class="label">LÝ DO (BẮT BUỘC) — VD: KHÁCH HUỶ, ĐÃ HOÀN TIỀN</span><input class="input sm" name="reason" maxlength="300" required></label>
    <div><button class="btn danger sm" type="submit">Huỷ đơn</button></div>
  </form>
</section>
<?php endif; ?>
