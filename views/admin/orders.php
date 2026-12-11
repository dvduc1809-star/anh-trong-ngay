<?php
use App\Controllers\Admin;
use App\Csrf;
use App\Orders;

$back = '/admin' . ($tab !== 'active' ? '?tab=' . $tab : '');
$todayStr = $now->format('Y-m-d');
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label"><?= h($now->format('d/m/Y H:i')) ?> · CHỐT ĐƠN <?= h(\App\Settings::get('cutoff_time')) ?><?= \App\Settings::get('accepting') === '1' ? '' : ' · ĐANG TẠM NGƯNG NHẬN ĐƠN' ?></span>
    <h1>Đơn hàng</h1>
  </div>
  <form method="get" action="/admin" style="display:flex;gap:8px;min-width:280px;flex:0 1 380px">
    <input class="input sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Mã đơn, tên, số điện thoại" aria-label="Tìm đơn">
    <button class="btn sm" type="submit">Tìm</button>
  </form>
</div>

<div class="stats">
  <div><span class="label">CHỜ THANH TOÁN</span><b><?= (int) $stats['pending'] ?></b></div>
  <div><span class="label">CẦN KIỂM</span><b><?= (int) $stats['review'] ?></b></div>
  <div><span class="label">CẦN IN / ĐANG IN</span><b><?= (int) $stats['toPrint'] ?></b></div>
  <div><span class="label">HÀNG CHỜ IN</span><b><?= num($stats['queue']) ?> tờ</b></div>
  <div><span class="label">DOANH THU HÔM NAY</span><b><?= num($stats['revenue']) ?></b></div>
</div>

<?php if ($q === ''): ?>
<nav class="tabs" aria-label="Lọc theo trạng thái">
  <?php foreach (Admin::TABS as $k => $tdef): ?>
    <a href="/admin<?= $k === 'active' ? '' : '?tab=' . $k ?>" class="<?= $k === $tab ? 'on' : '' ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= h($tdef['label']) ?><span><?= (int) $tabCounts[$k] ?></span></a>
  <?php endforeach; ?>
</nav>
<?php else: ?>
  <p class="muted" style="margin:0">Kết quả tìm “<?= h($q) ?>” · <a href="/admin">Bỏ tìm</a></p>
<?php endif; ?>

<?php if (!$rows): ?>
  <p class="muted">Không có đơn nào.</p>
<?php else: ?>
<div class="tbl">
  <table>
    <thead><tr><th>Giờ nhận</th><th>Đơn</th><th>Ảnh</th><th>Cách nhận</th><th style="text-align:right">Tiền</th><th>Trạng thái</th><th style="text-align:right">Việc tiếp theo</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $slot = $r['slot_at'] ? new DateTimeImmutable($r['slot_at']) : null;
        $urgent = $slot && in_array($r['status'], ['paid', 'printing', 'review'], true) && $slot->getTimestamp() - $now->getTimestamp() < 7200;
    ?>
      <tr class="<?= $urgent ? 'urgent' : '' ?>">
        <td>
          <div class="t"><?= $slot ? h($slot->format('H:i')) : '—' ?></div>
          <div class="sub"><?= $slot ? h($slot->format('Y-m-d') === $todayStr ? 'hôm nay' : $slot->format('d/m')) : '' ?></div>
          <?php if ($urgent): ?><span class="tag-urgent">GẤP</span><?php endif; ?>
        </td>
        <td><a class="row-link" href="/admin/don/<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a><div class="sub"><?= h(Orders::displayCode($r['code'])) ?> · <?= h($r['phone']) ?></div></td>
        <td class="mono" style="font-size:13px"><?= h($r['summary'] ?? '') ?><div class="sub"><?= (int) $r['qty_total'] ?> tấm · ~<?= (int) $r['sheets_est'] ?> tờ A4<?= $r['coupon_code'] ? ' · mã ' . h($r['coupon_code']) : '' ?></div></td>
        <td style="color:var(--ink-2)"><?= $r['method'] === 'ship' ? 'Giao · ' . h($r['zone_name']) : 'Tại tiệm' ?></td>
        <td class="mono" style="text-align:right;font-size:13px"><?= num($r['total']) ?><?php if ((int) $r['paid_amount'] && (int) $r['paid_amount'] !== (int) $r['total']): ?><div class="sub" style="color:var(--warn)">đã nhận <?= num($r['paid_amount']) ?></div><?php endif; ?></td>
        <td><span class="pill <?= h($r['status']) ?>"><?= h(Admin::STATUS_LABEL[$r['status']] ?? $r['status']) ?></span></td>
        <td>
          <div class="acts">
            <?php if (in_array($r['status'], ['paid', 'printing', 'ready', 'done', 'review'], true)): ?>
              <a class="icon-btn" style="border:1px solid var(--rule-2)" href="/admin/don/<?= (int) $r['id'] ?>/zip" aria-label="Tải file in (zip) đơn <?= h(Orders::displayCode($r['code'])) ?>" title="Tải file in"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5"/><path d="M4 19h16"/></svg></a>
            <?php endif; ?>
            <?php if (Orders::nextStatus($r) !== null && $r['status'] !== 'expired'): ?>
              <form method="post" action="/admin/don/<?= (int) $r['id'] ?>/trang-thai">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="next"><input type="hidden" name="from" value="<?= h($r['status']) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
                <button class="btn sm" style="min-width:140px" type="submit"<?= in_array($r['status'], ['pending', 'review'], true) ? ' onclick="return confirm(\'Xác nhận đã nhận đủ ' . num($r['total']) . 'đ cho đơn ' . h(Orders::displayCode($r['code'])) . '?\')"' : '' ?>><?= h(Admin::nextLabel($r)) ?></button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($unmatched): ?>
<section class="box" style="margin-top:12px">
  <header><h2>Tiền vào chưa khớp đơn</h2><span class="label">10 GIAO DỊCH GẦN NHẤT</span></header>
  <div class="tbl"><table style="min-width:600px">
    <thead><tr><th>Lúc</th><th>Số tiền</th><th>Nội dung chuyển khoản</th></tr></thead>
    <tbody><?php foreach ($unmatched as $p): ?><tr><td class="mono" style="font-size:13px"><?= h(date('H:i d/m', strtotime($p['received_at']))) ?></td><td class="mono"><?= num($p['amount']) ?></td><td><?= h($p['content']) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
<script>setTimeout(function(){ if(!document.querySelector('input:focus')) location.reload(); }, 60000);</script>
