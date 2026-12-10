<?php
use App\Controllers\Admin;
use App\Csrf;
use App\Images;
use App\Orders;

$code = Orders::displayCode($o['code']);
$slot = $o['slot_at'] ? new DateTimeImmutable($o['slot_at']) : null;
$canZip = in_array($o['status'], ['paid', 'printing', 'ready', 'done', 'review'], true);
$photosGone = $photos && $photos[0]['file'] === '';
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
    <?php if (isset(Orders::NEXT[$o['status']])): ?>
      <form method="post" action="/admin/don/<?= (int) $o['id'] ?>/trang-thai">
        <?= Csrf::field() ?><input type="hidden" name="action" value="next"><input type="hidden" name="from" value="<?= h($o['status']) ?>">
        <button class="btn sm" type="submit" data-testid="next"<?= in_array($o['status'], ['pending', 'review', 'expired'], true) ? ' onclick="return confirm(\'Xác nhận đã nhận đủ ' . num($o['total']) . 'đ?\')"' : '' ?>><?= h(Admin::NEXT_LABEL[$o['status']]) ?></button>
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
      <div><span>KHỔ</span><span><?= h($o['size_name']) ?> · <?= $o['fit_mode'] === 'fit' ? 'giữ trọn (viền trắng)' : 'in tràn' ?><?= $o['laminate'] ? ' · ÉP PLASTIC' : '' ?></span></div>
      <div><span>SỐ TẤM</span><span><?= (int) $o['qty_total'] ?></span></div>
      <div><span>NHẬN</span><span><?= $o['method'] === 'ship' ? 'Giao · ' . h($o['zone_name']) : 'Tại tiệm' ?><?= $slot ? ' · ' . h($slot->format('H:i d/m')) : '' ?></span></div>
      <?php if ($o['method'] === 'ship'): ?><div><span>ĐỊA CHỈ</span><span><?= h($o['address']) ?></span></div><?php endif; ?>
      <div><span>TIỀN ẢNH</span><span><?= num($o['subtotal']) ?> (<?= num($o['unit_price']) ?>/tấm)</span></div>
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
  <header><h2><?= count($photos) ?> ảnh</h2><span class="label">KHUNG CẮT KHÁCH ĐÃ CHỌN</span></header>
  <div class="bd">
    <?php if ($photosGone): ?><p class="muted" style="margin:0">Ảnh của đơn này đã được tự xoá sau 7 ngày.</p><?php else: ?>
    <div class="ph-grid">
      <?php foreach ($photos as $i => $p):
          [$pw, $ph] = Images::orientPaper((int) $p['w_px'], (int) $p['h_px'], (int) $o['size_w_mm'], (int) $o['size_h_mm']);
          $fit = $o['fit_mode'] === 'fit';
      ?>
        <div class="cell">
          <a class="proofbox" href="/admin/anh/<?= (int) $p['id'] ?>?full=1" target="_blank" rel="noopener" style="height:170px">
            <span class="sheet<?= $fit ? ' fit' : '' ?>" style="aspect-ratio:<?= $pw ?>/<?= $ph ?>;height:130px"><span class="in">
              <?php if ($fit): ?><img src="/admin/anh/<?= (int) $p['id'] ?>" alt=""><?php else: ?>
              <img src="/admin/anh/<?= (int) $p['id'] ?>" alt="" style="width:<?= 10000 / (float) $p['crop_w'] ?>%;height:<?= 10000 / (float) $p['crop_h'] ?>%;left:<?= -(float) $p['crop_x'] / (float) $p['crop_w'] * 100 ?>%;top:<?= -(float) $p['crop_y'] / (float) $p['crop_h'] * 100 ?>%">
              <?php endif; ?>
            </span><i class="cm tl"></i><i class="cm tr"></i><i class="cm bl"></i><i class="cm br"></i></span>
            <?php if ($p['low_res']): ?><span class="badge-warn">ẢNH NHỎ · CÓ THỂ MỜ</span><?php endif; ?>
          </a>
          <span><b><?= str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) ?> · <?= (int) $p['qty'] ?> tấm</b></span>
          <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($p['orig_name']) ?> · <?= (int) $p['w_px'] ?>×<?= (int) $p['h_px'] ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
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
