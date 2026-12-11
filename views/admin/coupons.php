<?php
use App\Catalog;
use App\Csrf;

$kindName = ['percent' => 'Giảm %', 'amount' => 'Giảm số tiền', 'free_ship' => 'Miễn phí giao'];
$typeName = ['print' => 'In ảnh', 'id_photo' => 'Ảnh thẻ', 'polaroid' => 'Polaroid', 'collage' => 'Ghép ảnh', 'sticker' => 'Sticker'];
$e = $edit ?? [];
$val = fn (string $k, mixed $def = '') => $e[$k] ?? $def;
$dtl = fn (?string $v) => $v ? str_replace(' ', 'T', substr($v, 0, 16)) : '';
$eTypes = Catalog::csv((string) $val('types'));
$eSizes = array_map('intval', Catalog::csv((string) $val('size_ids')));
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM</span>
    <h1>Khuyến mãi</h1>
  </div>
</div>

<section class="box">
  <header><h2>Mã giảm giá</h2><span class="label"><?= count($rows) ?> MÃ</span></header>
  <?php if (!$rows): ?><div class="bd"><p class="muted" style="margin:0">Chưa có mã nào. Tạo mã ở form bên dưới.</p></div><?php else: ?>
  <div class="tbl"><table>
    <thead><tr><th>Mã</th><th>Kiểu</th><th>Điều kiện</th><th>Lượt dùng</th><th>Doanh thu</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): $cid = (int) $c['id']; $st = $stats[$cid] ?? ['paid' => 0, 'revenue' => 0, 'discount' => 0];
        $expired = $c['ends_at'] !== null && $c['ends_at'] < $now->format('Y-m-d H:i:s'); ?>
      <tr>
        <td class="mono" style="font-weight:600"><?= h($c['code']) ?><?php if (!$c['enabled'] || $expired): ?><div class="sub"><?= $c['enabled'] ? 'hết hạn' : 'đang tắt' ?></div><?php endif; ?></td>
        <td><?= h($kindName[$c['kind']] ?? $c['kind']) ?><div class="sub mono"><?= $c['kind'] === 'percent' ? (int) $c['value'] . '%' : ($c['kind'] === 'amount' ? num($c['value']) . 'đ' : '') ?><?= (int) $c['max_discount'] ? ' · tối đa ' . num($c['max_discount']) . 'đ' : '' ?></div></td>
        <td class="sub" style="max-width:260px">
          <?= (int) $c['min_subtotal'] ? 'Đơn từ ' . num($c['min_subtotal']) . 'đ · ' : '' ?>
          <?= $c['starts_at'] ? 'từ ' . h(date('d/m H:i', strtotime($c['starts_at']))) . ' ' : '' ?><?= $c['ends_at'] ? 'đến ' . h(date('d/m/Y H:i', strtotime($c['ends_at']))) . ' · ' : '' ?>
          <?= (int) $c['max_per_phone'] ? num($c['max_per_phone']) . ' lượt / SĐT · ' : '' ?><?= $c['first_order_only'] ? 'chỉ đơn đầu · ' : '' ?>
          <?= $c['types'] !== '' ? h(implode(', ', array_map(fn ($t) => $typeName[$t] ?? $t, Catalog::csv((string) $c['types'])))) : '' ?>
          <?= $c['note'] ? '<br>' . h($c['note']) : '' ?>
        </td>
        <td class="mono"><?= (int) $used[$cid] ?><?= (int) $c['max_uses'] ? ' / ' . (int) $c['max_uses'] : '' ?><div class="sub"><?= $st['paid'] ?> đơn đã trả</div></td>
        <td class="mono"><?= num($st['revenue']) ?><div class="sub">đã giảm <?= num($st['discount']) ?></div></td>
        <td style="white-space:nowrap">
          <a class="btn ghost sm" href="/admin/khuyen-mai?sua=<?= $cid ?>#form">Sửa</a>
          <form method="post" action="/admin/khuyen-mai" style="display:inline"><?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $cid ?>"><button class="btn ghost sm" type="submit"><?= $c['enabled'] ? 'Tắt' : 'Bật' ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<form class="box" id="form" method="post" action="/admin/khuyen-mai">
  <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $val('id', 0) ?>">
  <header><h2><?= $edit ? 'Sửa mã ' . h($edit['code']) : 'Tạo mã mới' ?></h2><?php if ($edit): ?><a class="label" href="/admin/khuyen-mai">TẠO MÃ KHÁC</a><?php endif; ?></header>
  <div class="bd">
    <div class="grid3c">
      <label class="field"><span class="label">MÃ (KHÁCH GÕ)</span><input class="input sm mono" name="code" value="<?= h($val('code')) ?>" maxlength="32" required placeholder="TET2027"></label>
      <label class="field"><span class="label">KIỂU</span><select class="input sm" name="kind"><?php foreach ($kindName as $k => $n): ?><option value="<?= $k ?>"<?= $val('kind') === $k ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span class="label">GIÁ TRỊ (% HOẶC ĐỒNG)</span><input class="input sm mono" name="value" value="<?= $edit ? h((string) $val('value')) : '' ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">GIẢM TỐI ĐA (0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_discount" value="<?= h((string) $val('max_discount', 0)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">ĐƠN TỐI THIỂU</span><input class="input sm mono" name="min_subtotal" value="<?= h((string) $val('min_subtotal', 0)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">TỔNG LƯỢT (0 = KHÔNG GIỚI HẠN)</span><input class="input sm mono" name="max_uses" value="<?= h((string) $val('max_uses', 0)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">LƯỢT / SỐ ĐIỆN THOẠI</span><input class="input sm mono" name="max_per_phone" value="<?= h((string) $val('max_per_phone', 1)) ?>" inputmode="numeric"></label>
      <label class="field"><span class="label">BẮT ĐẦU</span><input class="input sm mono" type="datetime-local" name="starts_at" value="<?= h($dtl($val('starts_at') ?: null)) ?>"></label>
      <label class="field"><span class="label">KẾT THÚC</span><input class="input sm mono" type="datetime-local" name="ends_at" value="<?= h($dtl($val('ends_at') ?: null)) ?>"></label>
    </div>
    <div class="chkrow"><span class="label">CHỈ LOẠI (BỎ TRỐNG = TẤT CẢ):</span><?php foreach (Catalog::TYPES as $t): ?><label><input type="checkbox" name="types[<?= $t ?>]" value="1"<?= in_array($t, $eTypes, true) ? ' checked' : '' ?>><?= h($typeName[$t]) ?></label><?php endforeach; ?></div>
    <div class="chkrow"><span class="label">CHỈ KHỔ (BỎ TRỐNG = TẤT CẢ):</span><?php foreach ($sizes as $s): ?><label><input type="checkbox" name="sizes[<?= (int) $s['id'] ?>]" value="1"<?= in_array((int) $s['id'], $eSizes, true) ? ' checked' : '' ?>><?= h($s['name']) ?></label><?php endforeach; ?></div>
    <div class="chkrow">
      <label><input type="checkbox" name="first_order_only" value="1"<?= $val('first_order_only') ? ' checked' : '' ?>> Chỉ cho đơn đầu tiên của số điện thoại</label>
      <label><input type="checkbox" name="enabled" value="1"<?= $edit ? ($val('enabled') ? ' checked' : '') : ' checked' ?>> Đang bật</label>
    </div>
    <label class="field"><span class="label">GHI CHÚ NỘI BỘ</span><input class="input sm" name="note" value="<?= h((string) $val('note')) ?>" maxlength="200"></label>
    <p class="hint" style="margin:0">Đơn đang giữ chỗ được tính là đã dùng mã; đơn hết hạn hoặc bị huỷ tự trả lượt. Doanh thu tính trên đơn đã trả tiền.</p>
    <div><button class="btn sm" type="submit" data-testid="save-coupon">Lưu mã</button></div>
  </div>
</form>
