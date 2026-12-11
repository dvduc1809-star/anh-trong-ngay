<?php
use App\Catalog;
use App\Coupons;
use App\Csrf;

$e = $edit ?? [];
$v = fn (string $k, $def = '') => $e[$k] ?? $def;
$eTypes = Catalog::csv((string) $v('product_types'));
$eSizes = array_map('intval', Catalog::csv((string) $v('size_ids')));
$describe = function (array $c): string {
    $s = match ($c['kind']) {
        'percent' => 'Giảm ' . (int) $c['value'] . '%' . ((int) $c['max_discount'] ? ' (tối đa ' . num($c['max_discount']) . ')' : ''),
        'amount' => 'Giảm ' . num($c['value']),
        default => 'Miễn phí giao',
    };
    if ((int) $c['min_subtotal']) {
        $s .= ' · đơn từ ' . num($c['min_subtotal']);
    }
    if ((int) $c['first_order_only']) {
        $s .= ' · chỉ đơn đầu';
    }
    return $s;
};
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM</span>
    <h1>Mã giảm giá</h1>
  </div>
</div>

<section class="box">
  <header><h2>Các mã</h2><span class="label">LƯỢT = ĐƠN ĐANG GIỮ CHỖ + ĐÃ TRẢ TIỀN</span></header>
  <?php if (!$rows): ?><div class="bd"><p class="muted" style="margin:0">Chưa có mã nào.</p></div><?php else: ?>
  <div class="tbl"><table style="min-width:860px">
    <thead><tr><th>Mã</th><th>Ưu đãi</th><th>Thời hạn</th><th style="text-align:right">Lượt dùng</th><th style="text-align:right">Đã giảm</th><th style="text-align:right">Doanh thu mang lại</th><th>Trạng thái</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): $st = $stats[(int) $c['id']] ?? ['uses' => 0, 'used' => 0, 'revenue' => 0, 'given' => 0];
        $live = $c['enabled'] && (!$c['ends_at'] || $c['ends_at'] >= $now) && (!$c['max_uses'] || $st['uses'] < (int) $c['max_uses']); ?>
      <tr>
        <td class="mono" style="font-weight:600"><?= h($c['code']) ?><?php if ($c['note']): ?><div class="label"><?= h($c['note']) ?></div><?php endif; ?></td>
        <td><?= h($describe($c)) ?></td>
        <td class="sub"><?= $c['starts_at'] ? h(date('d/m/Y', strtotime($c['starts_at']))) : '…' ?> → <?= $c['ends_at'] ? h(date('d/m/Y', strtotime($c['ends_at']))) : '…' ?></td>
        <td class="mono" style="text-align:right"><?= (int) $st['uses'] ?><?= (int) $c['max_uses'] ? ' / ' . (int) $c['max_uses'] : '' ?></td>
        <td class="mono" style="text-align:right"><?= num($st['given']) ?></td>
        <td class="mono" style="text-align:right"><?= num($st['revenue']) ?></td>
        <td><span class="pill <?= $live ? 'ready' : 'cancelled' ?>"><?= $c['enabled'] ? ($live ? 'Đang dùng' : 'Hết hạn / hết lượt') : 'Tắt' ?></span></td>
        <td><a class="btn ghost sm" href="/admin/khuyen-mai?sua=<?= (int) $c['id'] ?>#form">Sửa</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<form class="box" id="form" method="post" action="/admin/khuyen-mai">
  <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $v('id', 0) ?>">
  <header><h2><?= $edit ? 'Sửa mã ' . h($edit['code']) : 'Tạo mã mới' ?></h2><?php if ($edit): ?><a class="label" href="/admin/khuyen-mai">TẠO MÃ KHÁC</a><?php endif; ?></header>
  <div class="bd">
    <div class="grid3c">
      <label class="field"><span class="label">MÃ (CHỮ, SỐ, GẠCH NGANG)</span><input class="input sm mono" name="code" value="<?= h($v('code')) ?>" maxlength="30" required autocapitalize="characters"></label>
      <label class="field"><span class="label">KIỂU</span><select class="input sm" name="kind"><?php foreach (Coupons::KINDS as $k => $label): ?><option value="<?= $k ?>"<?= $v('kind', 'percent') === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span class="label">GIÁ TRỊ (% HOẶC ĐỒNG)</span><input class="input sm mono" name="value" value="<?= $edit ? h($v('kind') === 'amount' ? num($v('value')) : $v('value')) : '' ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">GIẢM TỐI ĐA (KIỂU %; 0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_discount" value="<?= num($v('max_discount', 0)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">ĐƠN TỐI THIỂU (ĐỒNG)</span><input class="input sm mono" name="min_subtotal" value="<?= num($v('min_subtotal', 0)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">TỔNG LƯỢT (0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_uses" value="<?= (int) $v('max_uses', 0) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">LƯỢT / SỐ ĐIỆN THOẠI (0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_per_phone" value="<?= (int) $v('max_per_phone', 1) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">TỪ NGÀY</span><input class="input sm mono" type="date" name="starts_at" value="<?= $v('starts_at') ? h(substr((string) $v('starts_at'), 0, 10)) : '' ?>"></label>
      <label class="field"><span class="label">ĐẾN HẾT NGÀY</span><input class="input sm mono" type="date" name="ends_at" value="<?= $v('ends_at') ? h(substr((string) $v('ends_at'), 0, 10)) : '' ?>"></label>
    </div>
    <div class="label">CHỈ ÁP DỤNG CHO LOẠI (KHÔNG CHỌN = MỌI LOẠI)</div>
    <div style="display:flex;gap:4px 14px;flex-wrap:wrap"><?php foreach ($types as $t): ?><label class="check"><input type="checkbox" name="types[]" value="<?= h($t['code']) ?>"<?= in_array($t['code'], $eTypes, true) ? ' checked' : '' ?>> <?= h($t['name']) ?></label><?php endforeach; ?></div>
    <div class="label">CHỈ ÁP DỤNG CHO KHỔ (KHÔNG CHỌN = MỌI KHỔ)</div>
    <div style="display:flex;gap:4px 14px;flex-wrap:wrap"><?php foreach ($sizes as $sz): ?><label class="check"><input type="checkbox" name="sizes[]" value="<?= (int) $sz['id'] ?>"<?= in_array((int) $sz['id'], $eSizes, true) ? ' checked' : '' ?>> <?= h($sz['name']) ?></label><?php endforeach; ?></div>
    <label class="check"><input type="checkbox" name="first_order_only" value="1"<?= $v('first_order_only') ? ' checked' : '' ?>> Chỉ cho đơn đầu tiên của số điện thoại</label>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= $v('enabled', 1) ? ' checked' : '' ?>> Đang bật</label>
    <label class="field"><span class="label">GHI CHÚ NỘI BỘ</span><input class="input sm" name="note" value="<?= h($v('note')) ?>" maxlength="200"></label>
    <div><button class="btn sm" type="submit" data-testid="save-coupon">Lưu mã</button></div>
  </div>
</form>
