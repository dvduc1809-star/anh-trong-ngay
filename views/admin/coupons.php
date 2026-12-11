<?php
use App\Catalog;
use App\Coupons;
use App\Csrf;

$e = $edit ?? ['id' => 0, 'code' => '', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0, 'products' => '', 'size_ids' => '',
    'starts_at' => null, 'ends_at' => null, 'max_uses' => 0, 'per_phone' => 1, 'first_order_only' => 0, 'enabled' => 1, 'note' => ''];
$ep = Coupons::csv($e['products']);
$es = array_map('intval', Coupons::csv($e['size_ids']));
$dtl = fn (?string $v) => $v ? str_replace(' ', 'T', substr($v, 0, 16)) : '';
$describe = function (array $c): string {
    $v = match ($c['kind']) {
        'percent' => 'Giảm ' . (int) $c['value'] . '%' . ((int) $c['max_discount'] ? ', tối đa ' . num($c['max_discount']) . 'đ' : ''),
        'amount' => 'Giảm ' . num($c['value']) . 'đ',
        default => 'Miễn phí giao',
    };
    $cond = [];
    if ((int) $c['min_subtotal']) $cond[] = 'đơn từ ' . num($c['min_subtotal']) . 'đ';
    if ((int) $c['max_uses']) $cond[] = 'tối đa ' . (int) $c['max_uses'] . ' lượt';
    if ((int) $c['per_phone']) $cond[] = (int) $c['per_phone'] . ' lượt/số điện thoại';
    if ((int) $c['first_order_only']) $cond[] = 'chỉ đơn đầu tiên';
    if ($c['products'] !== '' || $c['size_ids'] !== '') $cond[] = 'một số sản phẩm';
    return $v . ($cond ? ' · ' . implode(', ', $cond) : '');
};
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM · MÃ GẮN VÀO ĐƠN ĐANG GIỮ CHỖ ĐƯỢC TÍNH LÀ ĐÃ DÙNG; ĐƠN HẾT HẠN / HUỶ TỰ TRẢ LƯỢT</span>
    <h1>Khuyến mãi</h1>
  </div>
  <a class="btn sm" href="/admin/khuyen-mai#form">Tạo mã mới</a>
</div>

<?php if (!$coupons): ?>
  <p class="muted">Chưa có mã giảm giá nào.</p>
<?php else: ?>
<div class="tbl">
  <table>
    <thead><tr><th>Mã</th><th>Ưu đãi</th><th>Thời gian</th><th style="text-align:right">Đã dùng</th><th style="text-align:right">Doanh thu</th><th style="text-align:right">Đã giảm</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($coupons as $c): $st = $stats[(int) $c['id']] ?? ['uses' => 0, 'revenue' => 0, 'discount' => 0];
        $over = $c['ends_at'] && $c['ends_at'] < $now->format('Y-m-d H:i:s'); ?>
      <tr>
        <td class="mono" style="font-weight:600"><?= h($c['code']) ?><?php if (!$c['enabled'] || $over): ?><div class="sub"><?= $over ? 'đã hết hạn' : 'đang tắt' ?></div><?php endif; ?></td>
        <td style="font-size:13px"><?= h($describe($c)) ?><?php if ($c['note']): ?><div class="sub"><?= h($c['note']) ?></div><?php endif; ?></td>
        <td class="sub"><?= $c['starts_at'] ? h(date('d/m/Y', strtotime($c['starts_at']))) : '—' ?> → <?= $c['ends_at'] ? h(date('d/m/Y H:i', strtotime($c['ends_at']))) : 'không hạn' ?></td>
        <td class="mono" style="text-align:right"><?= (int) $st['uses'] ?><?= (int) $c['max_uses'] ? ' / ' . (int) $c['max_uses'] : '' ?></td>
        <td class="mono" style="text-align:right"><?= num($st['revenue']) ?></td>
        <td class="mono" style="text-align:right"><?= num($st['discount']) ?></td>
        <td><a class="btn ghost sm" href="/admin/khuyen-mai?id=<?= (int) $c['id'] ?>#form">Sửa</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<form class="box" id="form" method="post" action="/admin/khuyen-mai" style="margin-top:16px">
  <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
  <header><h2><?= $e['id'] ? 'Sửa mã ' . h($e['code']) : 'Tạo mã mới' ?></h2></header>
  <div class="bd">
    <div class="grid3c" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
      <label class="field"><span class="label">MÃ (KHÁCH NHẬP)</span><input class="input sm mono" name="code" value="<?= h($e['code']) ?>" maxlength="30" required autocapitalize="characters" placeholder="CHAOXUAN"></label>
      <label class="field"><span class="label">KIỂU</span><select class="input sm" name="kind"><?php foreach (Coupons::KINDS as $k => $lbl): ?><option value="<?= $k ?>"<?= $e['kind'] === $k ? ' selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span class="label">GIÁ TRỊ (% HOẶC ĐỒNG)</span><input class="input sm mono" name="value" value="<?= h((string) $e['value']) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">GIẢM TỐI ĐA (ĐỒNG, 0 = KHÔNG)</span><input class="input sm mono" name="max_discount" value="<?= (int) $e['max_discount'] ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">ĐƠN TỐI THIỂU (ĐỒNG)</span><input class="input sm mono" name="min_subtotal" value="<?= (int) $e['min_subtotal'] ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">BẮT ĐẦU</span><input class="input sm mono" type="datetime-local" name="starts_at" value="<?= h($dtl($e['starts_at'])) ?>"></label>
      <label class="field"><span class="label">KẾT THÚC</span><input class="input sm mono" type="datetime-local" name="ends_at" value="<?= h($dtl($e['ends_at'])) ?>"></label>
      <label class="field"><span class="label">TỔNG LƯỢT (0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_uses" value="<?= (int) $e['max_uses'] ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">LƯỢT / SỐ ĐIỆN THOẠI (0 = KHÔNG)</span><input class="input sm mono" name="per_phone" value="<?= (int) $e['per_phone'] ?>" inputmode="numeric"></label>
    </div>
    <div class="chips"><span class="label">CHỈ ÁP DỤNG CHO (KHÔNG CHỌN = TẤT CẢ)</span>
      <?php foreach ($types as $t): ?><label class="check"><input type="checkbox" name="products[]" value="<?= h($t['code']) ?>"<?= in_array($t['code'], $ep, true) ? ' checked' : '' ?>> <?= h(Catalog::name($t['names'], 'vi', $t['code'])) ?></label><?php endforeach; ?>
    </div>
    <details<?= $es ? ' open' : '' ?>><summary class="sub">Chỉ một số khổ</summary><div class="chips">
      <?php foreach ($sizes as $sz): ?><label class="check"><input type="checkbox" name="sizes[]" value="<?= (int) $sz['id'] ?>"<?= in_array((int) $sz['id'], $es, true) ? ' checked' : '' ?>> <?= h($sz['name']) ?></label><?php endforeach; ?>
    </div></details>
    <div class="chips">
      <label class="check"><input type="checkbox" name="first_order_only" value="1"<?= $e['first_order_only'] ? ' checked' : '' ?>> Chỉ cho đơn đầu tiên của số điện thoại</label>
      <label class="check"><input type="checkbox" name="enabled" value="1"<?= $e['enabled'] ? ' checked' : '' ?>> Đang bật</label>
    </div>
    <label class="field"><span class="label">GHI CHÚ NỘI BỘ</span><input class="input sm" name="note" value="<?= h((string) $e['note']) ?>" maxlength="200"></label>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" type="submit" data-testid="save-coupon">Lưu mã</button><?php if ($e['id']): ?><a class="btn ghost sm" href="/admin/khuyen-mai">Huỷ sửa</a><?php endif; ?></div>
  </div>
</form>
