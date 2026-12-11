<?php
use App\Catalog;
use App\Coupons;
use App\Csrf;

$langs = ['vi' => 'Tiếng Việt', 'en' => 'English', 'zh' => '中文', 'ru' => 'Русский', 'ko' => '한국어'];
$tierText = fn (int $sid) => implode(', ', array_map(fn ($t) => $t['min_qty'] . ':' . $t['unit_price'], $tiers[$sid] ?? []));
$typeName = fn (string $code) => Catalog::name((string) (array_values(array_filter($types, fn ($t) => $t['code'] === $code))[0]['names'] ?? ''), 'vi', $code);
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM · ÁP DỤNG NGAY CHO ĐƠN MỚI (ĐƠN ĐÃ CHỐT GIỮ GIÁ CŨ)</span>
    <h1>Sản phẩm & giá</h1>
  </div>
</div>

<form class="box" id="types" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="types">
  <header><h2>Loại sản phẩm</h2><span class="label">TẮT THÌ BIẾN MẤT KHỎI TRANG ĐẶT</span></header>
  <div class="bd chips">
    <?php foreach ($types as $t): $ready = in_array($t['code'], Catalog::IMPLEMENTED, true); ?>
      <label class="check"><input type="checkbox" name="enabled[]" value="<?= h($t['code']) ?>"<?= $t['enabled'] && $ready ? ' checked' : '' ?><?= $ready ? '' : ' disabled' ?>> <?= h(Catalog::name($t['names'], 'vi', $t['code'])) ?><?= $ready ? '' : ' <span class="sub">(sắp có)</span>' ?></label>
    <?php endforeach; ?>
    <div><button class="btn sm" type="submit">Lưu</button></div>
  </div>
</form>

<form class="box" id="sizes" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="sizes">
  <header><h2>Khổ & giá</h2><span class="label">VND / TẤM · BẬC GIÁ: "20:4500, 50:4000"</span></header>
  <div class="tbl"><table class="edit-table">
    <thead><tr><th>Bán</th><th>Khổ</th><th>Loại · mm</th><th>Chất liệu</th><th>Giá cơ bản</th><th>Giá theo bậc (từ N tấm : đơn giá)</th><th>Thứ tự</th></tr></thead>
    <tbody>
    <?php foreach ($sizes as $sz): $sid = (int) $sz['id']; $nm = Catalog::names($sz['names'], $sz['name']); ?>
      <tr>
        <td><label class="check"><input type="checkbox" name="size[<?= $sid ?>][enabled]" value="1"<?= $sz['enabled'] ? ' checked' : '' ?>><span class="sr">Bán khổ <?= h($sz['name']) ?></span></label></td>
        <td>
          <input class="input sm" name="size[<?= $sid ?>][name]" value="<?= h($sz['name']) ?>" maxlength="40" aria-label="Tên khổ" style="min-width:90px">
          <details><summary class="sub">Tên 5 ngôn ngữ</summary>
            <?php foreach ($langs as $l => $ln): ?><label class="field"><span class="label"><?= h($ln) ?></span><input class="input sm" name="size[<?= $sid ?>][names][<?= $l ?>]" value="<?= h($nm[$l]) ?>" maxlength="80"></label><?php endforeach; ?>
          </details>
        </td>
        <td class="sub"><?= h($typeName($sz['product'])) ?><br><span class="mono"><?= (int) $sz['w_mm'] ?>×<?= (int) $sz['h_mm'] ?></span></td>
        <td><select class="input sm" name="size[<?= $sid ?>][media_id]" aria-label="Chất liệu"><?php foreach ($media as $m): ?><option value="<?= (int) $m['id'] ?>"<?= (int) $m['id'] === (int) $sz['media_id'] ? ' selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?></select></td>
        <td><label class="money"><input name="size[<?= $sid ?>][price]" value="<?= num($sz['price']) ?>" inputmode="numeric" aria-label="Giá <?= h($sz['name']) ?>"><span class="muted mono">đ</span></label></td>
        <td><input class="input sm mono" name="size[<?= $sid ?>][tiers]" value="<?= h($tierText($sid)) ?>" placeholder="20:4500, 50:4000" aria-label="Bậc giá <?= h($sz['name']) ?>" data-testid="tiers-<?= h($sz['name']) ?>"></td>
        <td><input class="input sm mono" name="size[<?= $sid ?>][sort]" value="<?= (int) $sz['sort'] ?>" inputmode="numeric" style="width:64px" aria-label="Thứ tự"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="bd">
    <label class="field"><span class="label">KHỔ MẶC ĐỊNH CHO ẢNH MỚI</span>
      <select class="input sm" name="default_size_id" style="max-width:240px"><?php foreach ($sizes as $sz): if ($sz['product'] !== 'print') continue; ?><option value="<?= (int) $sz['id'] ?>"<?= (int) $sz['id'] === $defaultSize ? ' selected' : '' ?>><?= h($sz['name']) ?></option><?php endforeach; ?></select></label>
    <span class="label">THÊM KHỔ MỚI (KHÔNG LỚN HƠN A4)</span>
    <div class="grid3c" style="grid-template-columns:repeat(auto-fit,minmax(110px,1fr))">
      <select class="input sm" name="new[product]" aria-label="Loại sản phẩm"><?php foreach ($types as $t): ?><option value="<?= h($t['code']) ?>"><?= h(Catalog::name($t['names'], 'vi', $t['code'])) ?></option><?php endforeach; ?></select>
      <input class="input sm" name="new[name]" placeholder="Tên, vd 5×7" maxlength="40" aria-label="Tên khổ mới">
      <input class="input sm" name="new[w]" placeholder="Rộng mm" inputmode="numeric" aria-label="Rộng mm">
      <input class="input sm" name="new[h]" placeholder="Cao mm" inputmode="numeric" aria-label="Cao mm">
      <input class="input sm" name="new[price]" placeholder="Giá" inputmode="numeric" aria-label="Giá">
      <select class="input sm" name="new[media_id]" aria-label="Chất liệu"><?php foreach ($media as $m): ?><option value="<?= (int) $m['id'] ?>"><?= h($m['name']) ?></option><?php endforeach; ?></select>
    </div>
    <div><button class="btn sm" type="submit">Lưu khổ & giá</button></div>
  </div>
</form>

<div class="grid2">
  <form class="box" id="addons" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="addons">
    <header><h2>Tuỳ chọn thêm</h2><span class="label">GIÁ MỖI TẤM</span></header>
    <div class="bd">
      <?php foreach (array_merge($addons, [['id' => 'new', 'names' => '', 'price' => 0, 'products' => 'print', 'size_ids' => '', 'consumable' => null, 'enabled' => 1, 'code' => '']]) as $a):
          $aid = (string) $a['id']; $nm = Catalog::names($a['names'], ''); $ap = Coupons::csv($a['products']); $as = array_map('intval', Coupons::csv($a['size_ids'])); ?>
        <fieldset class="addon">
          <legend class="label"><?= $aid === 'new' ? 'THÊM TUỲ CHỌN MỚI' : h(mb_strtoupper($nm['vi'])) ?></legend>
          <div class="grid3c" style="grid-template-columns:repeat(auto-fit,minmax(120px,1fr))">
            <?php foreach ($langs as $l => $ln): ?><label class="field"><span class="label"><?= h($ln) ?></span><input class="input sm" name="addon[<?= h($aid) ?>][names][<?= $l ?>]" value="<?= h($nm[$l]) ?>" maxlength="80"></label><?php endforeach; ?>
            <label class="field"><span class="label">GIÁ / TẤM</span><input class="input sm mono" name="addon[<?= h($aid) ?>][price]" value="<?= num($a['price']) ?>" inputmode="numeric"></label>
          </div>
          <div class="chips"><span class="label">ÁP DỤNG CHO</span>
            <?php foreach ($types as $t): ?><label class="check"><input type="checkbox" name="addon[<?= h($aid) ?>][products][]" value="<?= h($t['code']) ?>"<?= in_array($t['code'], $ap, true) ? ' checked' : '' ?>> <?= h(Catalog::name($t['names'], 'vi', $t['code'])) ?></label><?php endforeach; ?>
          </div>
          <details><summary class="sub">Chỉ một số khổ (không chọn = mọi khổ)</summary><div class="chips">
            <?php foreach ($sizes as $sz): ?><label class="check"><input type="checkbox" name="addon[<?= h($aid) ?>][sizes][]" value="<?= (int) $sz['id'] ?>"<?= in_array((int) $sz['id'], $as, true) ? ' checked' : '' ?>> <?= h($sz['name']) ?></label><?php endforeach; ?>
          </div></details>
          <div class="chips">
            <label class="check"><input type="checkbox" name="addon[<?= h($aid) ?>][consumable]" value="pouch"<?= $a['consumable'] === 'pouch' ? ' checked' : '' ?>> Trừ 1 túi ép mỗi tấm</label>
            <label class="check"><input type="checkbox" name="addon[<?= h($aid) ?>][enabled]" value="1"<?= $a['enabled'] ? ' checked' : '' ?>> Đang bán</label>
          </div>
        </fieldset>
      <?php endforeach; ?>
      <div><button class="btn sm" type="submit">Lưu tuỳ chọn</button></div>
    </div>
  </form>

  <form class="box" id="media" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="media">
    <header><h2>Chất liệu (tờ)</h2><span class="label">GIÁ VỐN · TỒN KHO</span></header>
    <div class="bd">
      <?php foreach (array_merge($media, [['id' => 'new', 'name' => '', 'sheet_w_mm' => 210, 'sheet_h_mm' => 297, 'cost_per_sheet' => 0, 'stock' => 0, 'warn_at' => 0, 'enabled' => 1]]) as $m): $mid = (string) $m['id']; ?>
        <fieldset class="addon">
          <legend class="label"><?= $mid === 'new' ? 'THÊM CHẤT LIỆU' : h(mb_strtoupper((string) $m['name'])) ?></legend>
          <div class="grid3c" style="grid-template-columns:repeat(auto-fit,minmax(100px,1fr))">
            <label class="field" style="grid-column:1/-1"><span class="label">TÊN</span><input class="input sm" name="media[<?= h($mid) ?>][name]" value="<?= h($m['name']) ?>" maxlength="80" placeholder="Giấy ảnh lụa A4"></label>
            <label class="field"><span class="label">RỘNG MM</span><input class="input sm mono" name="media[<?= h($mid) ?>][w]" value="<?= (int) $m['sheet_w_mm'] ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">CAO MM</span><input class="input sm mono" name="media[<?= h($mid) ?>][h]" value="<?= (int) $m['sheet_h_mm'] ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">GIÁ VỐN / TỜ</span><input class="input sm mono" name="media[<?= h($mid) ?>][cost]" value="<?= num($m['cost_per_sheet']) ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">TỒN (TỜ)</span><input class="input sm mono" name="media[<?= h($mid) ?>][stock]" value="<?= (int) $m['stock'] ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">BÁO KHI DƯỚI</span><input class="input sm mono" name="media[<?= h($mid) ?>][warn_at]" value="<?= (int) $m['warn_at'] ?>" inputmode="numeric"></label>
          </div>
          <label class="check"><input type="checkbox" name="media[<?= h($mid) ?>][enabled]" value="1"<?= $m['enabled'] ? ' checked' : '' ?>> Đang dùng</label>
        </fieldset>
      <?php endforeach; ?>
      <div><button class="btn sm" type="submit">Lưu chất liệu</button></div>
    </div>
  </form>
</div>
