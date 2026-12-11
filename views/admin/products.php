<?php
use App\Catalog;
use App\Controllers\AdminCatalog;
use App\Csrf;
use App\I18n;

$typeName = ['print' => 'In ảnh', 'id_photo' => 'Ảnh thẻ', 'polaroid' => 'Polaroid', 'collage' => 'Ghép nhiều ảnh', 'sticker' => 'Sticker / decal'];
$typeNote = ['id_photo' => 'giai đoạn 6', 'polaroid' => 'giai đoạn 7', 'collage' => 'giai đoạn 7', 'sticker' => 'giai đoạn 7'];
$langName = ['vi' => 'Tiếng Việt', 'en' => 'English', 'zh' => '中文', 'ru' => 'Русский', 'ko' => '한국어'];
$names = fn (?string $json): array => is_array($d = json_decode((string) $json, true)) ? $d : [];
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM · ÁP DỤNG NGAY CHO ĐƠN MỚI</span>
    <h1>Sản phẩm & giá</h1>
  </div>
</div>

<form class="box" id="types" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="types">
  <header><h2>Loại sản phẩm</h2><span class="label">TẮT = ẨN KHỎI TRANG ĐẶT</span></header>
  <div class="bd">
    <div class="chkrow">
      <?php foreach ($types as $t): $impl = in_array($t['code'], Catalog::IMPLEMENTED, true); ?>
        <label><input type="checkbox" name="type[<?= h($t['code']) ?>]" value="1"<?= $t['enabled'] ? ' checked' : '' ?><?= $impl ? '' : ' disabled' ?>><?= h($typeName[$t['code']] ?? $t['code']) ?><?= $impl ? '' : ' <span class="sub">(có từ ' . h($typeNote[$t['code']] ?? '') . ')</span>' ?></label>
      <?php endforeach; ?>
    </div>
    <div><button class="btn sm" type="submit">Lưu loại sản phẩm</button></div>
  </div>
</form>

<form class="box" id="sizes" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="sizes">
  <header><h2>Khổ in & giá theo bậc</h2><span class="label">VND / TẤM</span></header>
  <div class="bd" style="gap:0">
    <?php foreach ($sizes as $sz): $sid = (int) $sz['id']; $nm = $names($sz['names'] ?? null); ?>
      <fieldset class="itemrow" style="border:0;margin:0;grid-template-columns:minmax(0,1fr)">
        <legend class="sr">Khổ <?= h($sz['name']) ?></legend>
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
          <label class="check"><input type="checkbox" name="size[<?= $sid ?>][enabled]" value="1"<?= $sz['enabled'] ? ' checked' : '' ?>> <b class="mono"><?= h($sz['name']) ?></b></label>
          <span class="sub"><?= (int) $sz['w_mm'] ?>×<?= (int) $sz['h_mm'] ?> mm · <?= h($typeName[$sz['product_type']] ?? $sz['product_type']) ?> · <?= AdminCatalog::perSheet($sz) ?> tấm / tờ A4</span>
          <label class="check" style="margin-left:auto"><input type="radio" name="default_size_id" value="<?= $sid ?>"<?= $sid === $defaultSize ? ' checked' : '' ?>> Khổ mặc định cho ảnh mới</label>
        </div>
        <div class="editline">
          <label class="field"><span class="label">GIÁ CƠ BẢN</span><span class="money"><input name="size[<?= $sid ?>][price]" value="<?= num($sz['price']) ?>" inputmode="numeric" aria-label="Giá <?= h($sz['name']) ?>"><span class="muted mono">đ</span></span></label>
          <label class="field" style="flex:1 1 220px"><span class="label">GIÁ THEO BẬC (SỐ TẤM CÙNG KHỔ = ĐƠN GIÁ)</span><input class="input sm mono" style="width:100%" name="size[<?= $sid ?>][tiers]" value="<?= h(AdminCatalog::tiersText($sz['tiers'])) ?>" placeholder="20=4.500; 50=4.000" aria-label="Bậc giá <?= h($sz['name']) ?>"></label>
          <label class="field"><span class="label">CHẤT LIỆU</span><select class="input sm" name="size[<?= $sid ?>][media_id]"><?php foreach ($media as $m): ?><option value="<?= (int) $m['id'] ?>"<?= (int) $m['id'] === (int) $sz['media_id'] ? ' selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?></select></label>
          <label class="field"><span class="label">THỨ TỰ</span><input class="input sm mono" style="width:70px" name="size[<?= $sid ?>][sort]" value="<?= (int) $sz['sort'] ?>" inputmode="numeric"></label>
        </div>
        <details><summary class="sub" style="cursor:pointer;min-height:32px;display:flex;align-items:center">Tên hiển thị theo ngôn ngữ</summary>
          <div class="names5"><?php foreach (I18n::ALL_LANGS as $l): ?><label class="field"><span class="label"><?= h($langName[$l]) ?></span><input class="input sm" name="size[<?= $sid ?>][names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" maxlength="80"></label><?php endforeach; ?></div>
        </details>
      </fieldset>
    <?php endforeach; ?>
    <div style="display:grid;gap:8px;padding-top:12px">
      <span class="label">THÊM KHỔ MỚI (KHÔNG LỚN HƠN A4)</span>
      <div class="grid3c" style="grid-template-columns:2fr 1fr 1fr 1.4fr">
        <input class="input sm" name="new_name" placeholder="Tên, vd 3×4" maxlength="40" aria-label="Tên khổ mới">
        <input class="input sm" name="new_w" placeholder="Rộng mm" inputmode="numeric" aria-label="Rộng (mm)">
        <input class="input sm" name="new_h" placeholder="Cao mm" inputmode="numeric" aria-label="Cao (mm)">
        <input class="input sm" name="new_price" placeholder="Giá" inputmode="numeric" aria-label="Giá khổ mới">
      </div>
      <p class="hint" style="margin:0">Bậc giá tính theo tổng số tấm cùng khổ trong một đơn. Vd "20=4.500; 50=4.000": từ 20 tấm giá 4.500đ/tấm, từ 50 tấm 4.000đ/tấm.</p>
      <div><button class="btn sm" type="submit">Lưu khổ & giá</button></div>
    </div>
  </div>
</form>

<div class="grid2">
  <form class="box" id="addons" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="addons">
    <header><h2>Tuỳ chọn thêm</h2><span class="label">VND / TẤM</span></header>
    <div class="bd">
      <?php foreach ($addons as $a): $aid = (int) $a['id']; $nm = $names((string) $a['names']); $ts = Catalog::csv((string) $a['types']); $ss = array_map('intval', Catalog::csv((string) $a['size_ids'])); ?>
        <fieldset style="border:1px solid var(--rule);border-radius:12px;padding:12px;display:grid;gap:8px;margin:0">
          <legend class="sr">Tuỳ chọn <?= h($nm['vi'] ?? $a['code']) ?></legend>
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <label class="check"><input type="checkbox" name="addon[<?= $aid ?>][enabled]" value="1"<?= $a['enabled'] ? ' checked' : '' ?>> <b><?= h($nm['vi'] ?? $a['code']) ?></b></label>
            <span class="money" style="margin-left:auto"><input name="addon[<?= $aid ?>][price]" value="<?= num($a['price']) ?>" inputmode="numeric" aria-label="Giá <?= h($nm['vi'] ?? $a['code']) ?>"><span class="muted mono">đ</span></span>
          </div>
          <div class="names5"><?php foreach (I18n::ALL_LANGS as $l): ?><label class="field"><span class="label"><?= h($langName[$l]) ?></span><input class="input sm" name="addon[<?= $aid ?>][names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" maxlength="80"></label><?php endforeach; ?></div>
          <div class="chkrow"><span class="label">ÁP DỤNG CHO LOẠI:</span><?php foreach (Catalog::TYPES as $t): ?><label><input type="checkbox" name="addon[<?= $aid ?>][types][<?= $t ?>]" value="1"<?= in_array($t, $ts, true) ? ' checked' : '' ?>><?= h($typeName[$t]) ?></label><?php endforeach; ?></div>
          <div class="chkrow"><span class="label">CHỈ CÁC KHỔ (BỎ TRỐNG = MỌI KHỔ):</span><?php foreach ($sizes as $sz): ?><label><input type="checkbox" name="addon[<?= $aid ?>][sizes][<?= (int) $sz['id'] ?>]" value="1"<?= in_array((int) $sz['id'], $ss, true) ? ' checked' : '' ?>><?= h($sz['name']) ?></label><?php endforeach; ?></div>
        </fieldset>
      <?php endforeach; ?>
      <span class="label">THÊM TUỲ CHỌN</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <input class="input sm" style="flex:1 1 160px;width:auto" name="new_addon" placeholder="Tên, vd Viền trắng" maxlength="80" aria-label="Tên tuỳ chọn mới">
        <span class="money" style="width:124px"><input name="new_addon_price" placeholder="0" inputmode="numeric" aria-label="Giá tuỳ chọn mới"><span class="muted mono">đ</span></span>
      </div>
      <div><button class="btn sm" type="submit">Lưu tuỳ chọn</button></div>
    </div>
  </form>

  <form class="box" id="media" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="media">
    <header><h2>Chất liệu (tờ A4)</h2></header>
    <div class="bd">
      <?php foreach ($media as $m): $mid = (int) $m['id']; ?>
        <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
          <label class="check"><input type="checkbox" name="media[<?= $mid ?>][enabled]" value="1"<?= $m['enabled'] ? ' checked' : '' ?>><span class="sr">Bật <?= h($m['name']) ?></span></label>
          <label class="field" style="flex:1 1 160px"><span class="label">TÊN</span><input class="input sm" name="media[<?= $mid ?>][name]" value="<?= h($m['name']) ?>" maxlength="80"></label>
          <label class="field"><span class="label">GIÁ VỐN / TỜ</span><span class="money" style="width:120px"><input name="media[<?= $mid ?>][cost]" value="<?= num($m['cost_per_sheet']) ?>" inputmode="numeric"><span class="muted mono">đ</span></span></label>
          <label class="field"><span class="label">BÁO KHI CÒN</span><input class="input sm mono" style="width:80px" name="media[<?= $mid ?>][warn_at]" value="<?= (int) $m['warn_at'] ?>" inputmode="numeric"></label>
          <span class="sub">Tồn: <?= (int) $m['stock'] ?> tờ</span>
        </div>
      <?php endforeach; ?>
      <span class="label">THÊM CHẤT LIỆU</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <input class="input sm" style="flex:1 1 160px;width:auto" name="new_media" placeholder="vd Giấy ảnh lụa A4" maxlength="80" aria-label="Tên chất liệu mới">
        <span class="money" style="width:124px"><input name="new_media_cost" placeholder="0" inputmode="numeric" aria-label="Giá vốn mỗi tờ"><span class="muted mono">đ</span></span>
      </div>
      <p class="hint" style="margin:0">Tồn kho được tự trừ khi in (giai đoạn kho vật tư). Ảnh chỉ được ghép chung tờ khi cùng chất liệu.</p>
      <div><button class="btn sm" type="submit">Lưu chất liệu</button></div>
    </div>
  </form>
</div>
