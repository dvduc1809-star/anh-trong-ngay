<?php
use App\Catalog;
use App\Controllers\AdminCatalog;
use App\Csrf;
use App\IdPhoto;

$tierText = fn (array $tiers) => implode(', ', array_map(fn ($t) => $t[0] . ':' . $t[1], $tiers));
$names = function ($row): array {
    $n = json_decode((string) ($row['names'] ?? ''), true);
    return is_array($n) ? $n : [];
};
$typeName = [];
foreach ($types as $t) {
    $typeName[$t['code']] = $t['name'];
}
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CHỈ CHỦ TIỆM · ÁP DỤNG NGAY CHO ĐƠN MỚI</span>
    <h1>Sản phẩm &amp; giá</h1>
  </div>
</div>

<form class="box" id="types" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="types">
  <header><h2>Loại sản phẩm</h2><span class="label">TẮT = BIẾN MẤT KHỎI TRANG ĐẶT</span></header>
  <?php foreach ($types as $t): $ready = in_array($t['code'], Catalog::IMPLEMENTED, true); ?>
    <div class="line">
      <label class="check"><input type="checkbox" name="type[<?= h($t['code']) ?>]" value="1"<?= $t['enabled'] ? ' checked' : '' ?><?= $ready ? '' : ' disabled' ?>> <b><?= h($t['name']) ?></b></label>
      <span class="sub mono" style="flex-grow:1"><?= h($t['code']) ?></span>
      <?php if (!$ready): ?><span class="sub">Có ở bản cập nhật sau</span><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <div class="bd"><div><button class="btn sm" type="submit">Lưu loại sản phẩm</button></div></div>
</form>

<form class="box" id="sizes" method="post" action="/admin/san-pham">
  <?= Csrf::field() ?><input type="hidden" name="section" value="sizes">
  <header><h2>Khổ &amp; giá</h2><span class="label">VND / TẤM</span></header>
  <div class="bd">
    <p class="muted" style="margin:0;font-size:12.5px">Bậc giá: số tấm tối thiểu và đơn giá, cách nhau dấu phẩy. Ví dụ <span class="mono">20:4500, 50:4000</span> = từ 20 tấm cùng khổ trong đơn giá 4.500, từ 50 tấm giá 4.000. Để trống nếu không giảm theo số lượng. Kích thước tính bằng mm, không lớn hơn A4.</p>
    <div class="tbl"><table style="min-width:1100px">
      <thead><tr><th>Bật</th><th>Mặc định</th><th>Loại</th><th>Tên</th><th>Rộng × cao (mm)</th><th>Chất liệu</th><th>Giá</th><th>Bậc giá</th><th>Thứ tự</th></tr></thead>
      <tbody>
      <?php foreach ($sizes as $sz): if (in_array($sz['product_type'], [IdPhoto::TYPE, 'polaroid'], true)) continue; $id = (int) $sz['id']; $nm = $names($sz); ?>
        <tr>
          <td><label class="check"><input type="checkbox" name="size[<?= $id ?>][enabled]" value="1"<?= $sz['enabled'] ? ' checked' : '' ?>><span class="sr">Bật <?= h($sz['name']) ?></span></label></td>
          <td><label class="check"><input type="radio" name="default_size" value="<?= $id ?>"<?= $defaultSize === $id ? ' checked' : '' ?>><span class="sr">Khổ mặc định</span></label></td>
          <td><select class="input sm" name="size[<?= $id ?>][type]" aria-label="Loại"><?php foreach ($types as $t): if (in_array($t['code'], [IdPhoto::TYPE, 'polaroid'], true)) continue; ?><option value="<?= h($t['code']) ?>"<?= $t['code'] === $sz['product_type'] ? ' selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?></select></td>
          <td>
            <input class="input sm" style="width:130px" name="size[<?= $id ?>][name]" value="<?= h($sz['name']) ?>" maxlength="40" aria-label="Tên khổ">
            <details><summary class="sub">Tên ngôn ngữ khác</summary>
              <?php foreach (AdminCatalog::LANGS as $l => $label): ?><input class="input sm" style="width:130px;margin-top:4px" name="size[<?= $id ?>][names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" placeholder="<?= h($label) ?>" maxlength="60" aria-label="Tên <?= h($label) ?>"><?php endforeach; ?>
            </details>
          </td>
          <td style="white-space:nowrap"><input class="input sm mono" style="width:64px" name="size[<?= $id ?>][w]" value="<?= (int) $sz['w_mm'] ?>" inputmode="numeric" aria-label="Rộng"> × <input class="input sm mono" style="width:64px" name="size[<?= $id ?>][h]" value="<?= (int) $sz['h_mm'] ?>" inputmode="numeric" aria-label="Cao"></td>
          <td><select class="input sm" name="size[<?= $id ?>][media]" aria-label="Chất liệu"><?php foreach ($media as $m): ?><option value="<?= (int) $m['id'] ?>"<?= (int) $m['id'] === (int) $sz['media_id'] ? ' selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?></select></td>
          <td><label class="money" style="width:110px"><input name="size[<?= $id ?>][price]" value="<?= num($sz['price']) ?>" inputmode="numeric" aria-label="Giá <?= h($sz['name']) ?>"><span class="muted mono">đ</span></label></td>
          <td><input class="input sm mono" style="width:170px" name="size[<?= $id ?>][tiers]" value="<?= h($tierText($sz['tiers'])) ?>" aria-label="Bậc giá <?= h($sz['name']) ?>"></td>
          <td><input class="input sm mono" style="width:56px" name="size[<?= $id ?>][sort]" value="<?= (int) $sz['sort'] ?>" inputmode="numeric" aria-label="Thứ tự"></td>
        </tr>
      <?php endforeach; ?>
        <tr style="background:var(--paper-2)">
          <td colspan="2" class="sub">THÊM KHỔ</td>
          <td><select class="input sm" name="new[type]" aria-label="Loại khổ mới"><?php foreach ($types as $t): if (in_array($t['code'], [IdPhoto::TYPE, 'polaroid'], true)) continue; ?><option value="<?= h($t['code']) ?>"><?= h($t['name']) ?></option><?php endforeach; ?></select></td>
          <td><input class="input sm" style="width:130px" name="new[name]" placeholder="vd 3×4" maxlength="40" aria-label="Tên khổ mới"></td>
          <td style="white-space:nowrap"><input class="input sm mono" style="width:64px" name="new[w]" placeholder="mm" inputmode="numeric" aria-label="Rộng khổ mới"> × <input class="input sm mono" style="width:64px" name="new[h]" placeholder="mm" inputmode="numeric" aria-label="Cao khổ mới"></td>
          <td><select class="input sm" name="new[media]" aria-label="Chất liệu khổ mới"><?php foreach ($media as $m): ?><option value="<?= (int) $m['id'] ?>"><?= h($m['name']) ?></option><?php endforeach; ?></select></td>
          <td><label class="money" style="width:110px"><input name="new[price]" inputmode="numeric" aria-label="Giá khổ mới"><span class="muted mono">đ</span></label></td>
          <td><input class="input sm mono" style="width:170px" name="new[tiers]" placeholder="vd 20:4500" aria-label="Bậc giá khổ mới"></td>
          <td></td>
        </tr>
      </tbody>
    </table></div>
    <div><button class="btn sm" type="submit">Lưu khổ &amp; giá</button></div>
  </div>
</form>

<form class="box" id="id_presets" method="post" action="/admin/san-pham" data-testid="id-presets">
  <?= Csrf::field() ?><input type="hidden" name="section" value="id_presets">
  <header><h2>Mẫu ảnh thẻ</h2><span class="label">VND / BỘ · THÔNG SỐ THEO QUY ĐỊNH CỦA CƠ QUAN NHẬN ẢNH</span></header>
  <div class="bd">
    <p class="muted" style="margin:0;font-size:12.5px">Tỉ lệ đầu = chiều cao từ cằm tới đỉnh đầu chia chiều cao ảnh (%). Khoảng đỉnh đầu = từ mép trên ảnh tới đỉnh đầu (mm). Công cụ tự căn đặt đầu ở <b>giữa</b> mỗi khoảng. Màu nền: mã màu cách nhau dấu phẩy, vd <span class="mono">#ffffff, #d6e6f5</span>. Mẫu mặc định lấy theo quy định thông dụng — <b>anh kiểm tra lại với quy định hiện hành rồi đánh dấu "Đã kiểm tra"</b>.</p>
    <?php foreach (array_merge(array_filter($sizes, fn ($sz) => $sz['product_type'] === IdPhoto::TYPE), [null]) as $sz):
        $id = $sz === null ? 'new' : (int) $sz['id'];
        $sp = IdPhoto::spec($sz ?? []);
        $nm = $sz ? $names($sz) : [];
        $pre = 'idp[' . $id . ']';
    ?>
      <fieldset class="idp" style="border:1px solid var(--rule);border-radius:12px;padding:12px;display:grid;gap:10px"<?= $sz === null ? ' data-testid="id-preset-new"' : '' ?>>
        <legend class="label" style="padding:0 6px"><?= $sz === null ? 'THÊM MẪU' : h($sz['name']) ?><?= $sz !== null && !$sp['checked'] ? ' · <span style="color:var(--warn)">CẦN CHỦ TIỆM KIỂM TRA THÔNG SỐ</span>' : '' ?></legend>
        <div style="display:flex;gap:8px 14px;flex-wrap:wrap;align-items:center">
          <?php if ($sz !== null): ?><label class="check"><input type="checkbox" name="<?= $pre ?>[enabled]" value="1"<?= $sz['enabled'] ? ' checked' : '' ?>> Bật</label><?php endif; ?>
          <input class="input sm" style="flex:1 1 180px;width:auto" name="<?= $pre ?>[name]" value="<?= h($sz['name'] ?? '') ?>" maxlength="40" placeholder="Tên, vd Visa Úc 35×45" aria-label="Tên mẫu">
          <span style="white-space:nowrap"><input class="input sm mono" style="width:64px" name="<?= $pre ?>[w]" value="<?= $sz ? (int) $sz['w_mm'] : '' ?>" inputmode="numeric" aria-label="Rộng (mm)"> × <input class="input sm mono" style="width:64px" name="<?= $pre ?>[h]" value="<?= $sz ? (int) $sz['h_mm'] : '' ?>" inputmode="numeric" aria-label="Cao (mm)"> mm</span>
          <label class="money" style="width:150px"><input name="<?= $pre ?>[price]" value="<?= $sz ? num($sz['price']) : '' ?>" inputmode="numeric" aria-label="Giá mỗi bộ"><span class="muted mono">đ/bộ</span></label>
          <?php if ($sz !== null): ?><label class="check"><input type="checkbox" name="<?= $pre ?>[checked]" value="1"<?= $sp['checked'] ? ' checked' : '' ?>> Đã kiểm tra thông số</label><?php endif; ?>
        </div>
        <div class="grid3c">
          <label class="field"><span class="label">TẤM / BỘ</span><input class="input sm mono" name="<?= $pre ?>[per_set]" value="<?= $sz ? $sp['per_set'] : 4 ?>" inputmode="numeric"></label>
          <label class="field"><span class="label">TỈ LỆ ĐẦU (%) TỪ – ĐẾN</span><span style="display:flex;gap:6px"><input class="input sm mono" name="<?= $pre ?>[head0]" value="<?= $sz ? round($sp['head'][0] * 100, 1) : '' ?>" inputmode="decimal" aria-label="Tỉ lệ đầu nhỏ nhất"><input class="input sm mono" name="<?= $pre ?>[head1]" value="<?= $sz ? round($sp['head'][1] * 100, 1) : '' ?>" inputmode="decimal" aria-label="Tỉ lệ đầu lớn nhất"></span></label>
          <label class="field"><span class="label">ĐỈNH ĐẦU CÁCH MÉP TRÊN (MM)</span><span style="display:flex;gap:6px"><input class="input sm mono" name="<?= $pre ?>[top0]" value="<?= $sz ? $sp['top'][0] : '' ?>" inputmode="decimal" aria-label="Khoảng đỉnh đầu nhỏ nhất"><input class="input sm mono" name="<?= $pre ?>[top1]" value="<?= $sz ? $sp['top'][1] : '' ?>" inputmode="decimal" aria-label="Khoảng đỉnh đầu lớn nhất"></span></label>
        </div>
        <div style="display:flex;gap:8px 14px;flex-wrap:wrap;align-items:center">
          <label class="field" style="flex:1 1 240px"><span class="label">MÀU NỀN CHO PHÉP</span><input class="input sm mono" name="<?= $pre ?>[bgs]" value="<?= $sz ? h(implode(', ', $sp['bgs'])) : '#ffffff' ?>" maxlength="200"></label>
          <?php if ($sz !== null): ?><span style="display:flex;gap:6px" aria-hidden="true"><?php foreach ($sp['bgs'] as $c): ?><i style="width:24px;height:24px;border-radius:50%;border:1px solid var(--rule-2);background:<?= h($c) ?>"></i><?php endforeach; ?></span>
          <label class="field" style="width:90px"><span class="label">THỨ TỰ</span><input class="input sm mono" name="<?= $pre ?>[sort]" value="<?= (int) $sz['sort'] ?>" inputmode="numeric"></label><?php endif; ?>
        </div>
        <details><summary class="sub">Tên ngôn ngữ khác và lưu ý cho khách (5 ngôn ngữ)</summary><div style="display:grid;gap:6px;margin-top:6px">
          <?php foreach (AdminCatalog::LANGS as $l => $label): ?><input class="input sm" name="<?= $pre ?>[names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" placeholder="Tên · <?= h($label) ?>" maxlength="60" aria-label="Tên <?= h($label) ?>"><?php endforeach; ?>
          <?php foreach (['vi' => 'Tiếng Việt'] + AdminCatalog::LANGS as $l => $label): ?><textarea class="textarea" style="min-height:60px" name="<?= $pre ?>[notes][<?= $l ?>]" maxlength="300" placeholder="Lưu ý · <?= h($label) ?>" aria-label="Lưu ý <?= h($label) ?>"><?= h($sp['notes'][$l] ?? '') ?></textarea><?php endforeach; ?>
        </div></details>
      </fieldset>
    <?php endforeach; ?>
    <div><button class="btn sm" type="submit">Lưu mẫu ảnh thẻ</button></div>
  </div>
</form>

<form class="box" id="polaroids" method="post" action="/admin/san-pham" data-testid="polaroids">
  <?= Csrf::field() ?><input type="hidden" name="section" value="polaroids">
  <header><h2>Kiểu polaroid</h2><span class="label">VND / TẤM · KÍCH THƯỚC MM</span></header>
  <div class="bd">
    <p class="muted" style="margin:0;font-size:12.5px">Vùng ảnh = thẻ trừ viền 4 cạnh. Chú thích in ở viền dưới, chữ canh giữa, tối đa 2 dòng (dài quá thì chữ tự nhỏ lại). Cỡ chữ tính bằng mm (chiều cao chữ). Số ký tự = 0 thì không cho chú thích. Chữ Trung/Hàn luôn in bằng phông Noto Sans CJK.</p>
    <?php foreach (array_merge(array_filter($sizes, fn ($sz) => $sz['product_type'] === 'polaroid'), [null]) as $sz):
        $id = $sz === null ? 'new' : (int) $sz['id'];
        $sp = \App\Design::polaroidSpec($sz ?? ['w_mm' => 88, 'h_mm' => 107]);
        $nm = $sz ? $names($sz) : [];
        $pre = 'pol[' . $id . ']';
    ?>
      <fieldset style="border:1px solid var(--rule);border-radius:12px;padding:12px;display:grid;gap:10px"<?= $sz === null ? ' data-testid="polaroid-new"' : '' ?>>
        <legend class="label" style="padding:0 6px"><?= $sz === null ? 'THÊM KIỂU' : h($sz['name']) ?><?= $sz ? ' · VÙNG ẢNH ' . h(rtrim(rtrim(number_format($sp['window'][2], 1, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format($sp['window'][3], 1, '.', ''), '0'), '.')) . ' MM' : '' ?></legend>
        <div style="display:flex;gap:8px 14px;flex-wrap:wrap;align-items:center">
          <?php if ($sz !== null): ?><label class="check"><input type="checkbox" name="<?= $pre ?>[enabled]" value="1"<?= $sz['enabled'] ? ' checked' : '' ?>> Bật</label><?php endif; ?>
          <input class="input sm" style="flex:1 1 180px;width:auto" name="<?= $pre ?>[name]" value="<?= h($sz['name'] ?? '') ?>" maxlength="40" placeholder="Tên, vd Polaroid rộng" aria-label="Tên kiểu">
          <span style="white-space:nowrap">Thẻ <input class="input sm mono" style="width:64px" name="<?= $pre ?>[w]" value="<?= $sz ? (int) $sz['w_mm'] : '' ?>" inputmode="decimal" aria-label="Rộng thẻ (mm)"> × <input class="input sm mono" style="width:64px" name="<?= $pre ?>[h]" value="<?= $sz ? (int) $sz['h_mm'] : '' ?>" inputmode="decimal" aria-label="Cao thẻ (mm)"> mm</span>
          <label class="money" style="width:130px"><input name="<?= $pre ?>[price]" value="<?= $sz ? num($sz['price']) : '' ?>" inputmode="numeric" aria-label="Giá mỗi tấm"><span class="muted mono">đ</span></label>
        </div>
        <div class="grid3c">
          <label class="field"><span class="label">VIỀN TRÁI · TRÊN · PHẢI · DƯỚI (MM)</span><span style="display:flex;gap:6px">
            <?php foreach (['l', 't', 'r', 'b'] as $i => $k): ?><input class="input sm mono" name="<?= $pre ?>[b<?= $k ?>]" value="<?= $sz ? $sp['border'][$i] : '' ?>" inputmode="decimal" aria-label="Viền <?= ['trái', 'trên', 'phải', 'dưới'][$i] ?>"><?php endforeach; ?></span></label>
          <label class="field"><span class="label">MÀU VIỀN · MÀU CHỮ</span><span style="display:flex;gap:6px"><input class="input sm mono" name="<?= $pre ?>[color]" value="<?= h($sp['color']) ?>" maxlength="7" aria-label="Màu viền"><input class="input sm mono" name="<?= $pre ?>[text]" value="<?= h($sp['text']) ?>" maxlength="7" aria-label="Màu chữ"></span></label>
          <label class="field"><span class="label">CỠ CHỮ (MM) · SỐ KÝ TỰ TỐI ĐA</span><span style="display:flex;gap:6px"><input class="input sm mono" name="<?= $pre ?>[font_mm]" value="<?= $sz ? $sp['font_mm'] : '5' ?>" inputmode="decimal" aria-label="Cỡ chữ"><input class="input sm mono" name="<?= $pre ?>[max_chars]" value="<?= $sz ? $sp['max_chars'] : '40' ?>" inputmode="numeric" aria-label="Số ký tự tối đa"></span></label>
        </div>
        <div style="display:flex;gap:4px 14px;flex-wrap:wrap;align-items:center">
          <span class="label">KIỂU CHỮ CHO CHỌN</span>
          <?php foreach (\App\Controllers\AdminDesign::FONT_LABELS as $f => $fl): ?><label class="check"><input type="checkbox" name="<?= $pre ?>[fonts][]" value="<?= $f ?>"<?= in_array($f, $sp['fonts'], true) ? ' checked' : '' ?>> <?= h($fl) ?></label><?php endforeach; ?>
          <label class="field" style="min-width:180px"><span class="label">MẶC ĐỊNH</span><select class="input sm" name="<?= $pre ?>[font]"><?php foreach (\App\Controllers\AdminDesign::FONT_LABELS as $f => $fl): ?><option value="<?= $f ?>"<?= $sp['font'] === $f ? ' selected' : '' ?>><?= h($fl) ?></option><?php endforeach; ?></select></label>
          <?php if ($sz !== null): ?><label class="field" style="width:90px"><span class="label">THỨ TỰ</span><input class="input sm mono" name="<?= $pre ?>[sort]" value="<?= (int) $sz['sort'] ?>" inputmode="numeric"></label><?php endif; ?>
        </div>
        <details><summary class="sub">Tên ngôn ngữ khác</summary><div style="display:grid;gap:6px;margin-top:6px">
          <?php foreach (AdminCatalog::LANGS as $l => $label): ?><input class="input sm" name="<?= $pre ?>[names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" placeholder="Tên · <?= h($label) ?>" maxlength="60" aria-label="Tên <?= h($label) ?>"><?php endforeach; ?>
        </div></details>
      </fieldset>
    <?php endforeach; ?>
    <div><button class="btn sm" type="submit">Lưu kiểu polaroid</button></div>
  </div>
</form>

<form class="box" id="layouts" method="post" action="/admin/san-pham" data-testid="layouts">
  <?= Csrf::field() ?><input type="hidden" name="section" value="layouts">
  <header><h2>Bố cục collage</h2><span class="label">Ô THEO % KHỔ · KHỔ COLLAGE SỬA Ở "KHỔ &amp; GIÁ"</span></header>
  <div class="bd">
    <p class="muted" style="margin:0;font-size:12.5px">Mỗi ô là <span class="mono">[x, y, rộng, cao]</span> theo % khổ ảnh (gốc ở góc trên trái), vd lưới 4 ô: <span class="mono">[[0,0,50,50],[50,0,50,50],[0,50,50,50],[50,50,50,50]]</span>. Tối đa <?= \App\Design::CELLS_MAX ?> ô, mỗi cạnh từ 5 %, các ô không chồng nhau. Khoảng cách giữa các ô do khách chọn (0–<?= (int) \App\Design::GAP_MAX ?> mm). Sửa bố cục không làm đổi đơn đã đặt.</p>
    <div class="tbl"><table style="min-width:760px">
      <thead><tr><th>Bật</th><th>Xem</th><th>Tên</th><th>Ô (JSON)</th><th>Thứ tự</th></tr></thead>
      <tbody>
      <?php foreach (array_merge($layouts, [null]) as $l): $lid = $l === null ? 'new' : (int) $l['id']; $cells = $l ? (\App\Design::layoutCells($l['cells']) ?? []) : []; $nm = $l ? $names($l) : []; ?>
        <tr<?= $l === null ? ' style="background:var(--paper-2)" data-testid="layout-new"' : '' ?>>
          <td><?php if ($l !== null): ?><label class="check"><input type="checkbox" name="lay[<?= $lid ?>][enabled]" value="1"<?= $l['enabled'] ? ' checked' : '' ?>><span class="sr">Bật <?= h($l['name']) ?></span></label><?php else: ?><span class="sub">THÊM</span><?php endif; ?></td>
          <td><svg viewBox="0 0 40 52" width="34" height="44" aria-hidden="true"><?php foreach ($cells as [$x, $y, $w, $h]): ?><rect x="<?= $x * 0.4 + 0.8 ?>" y="<?= $y * 0.52 + 0.8 ?>" width="<?= max(1, $w * 0.4 - 1.6) ?>" height="<?= max(1, $h * 0.52 - 1.6) ?>" fill="#e2e6ee" stroke="#555" stroke-width=".8"/><?php endforeach; ?></svg></td>
          <td><input class="input sm" style="width:150px" name="lay[<?= $lid ?>][name]" value="<?= h($l['name'] ?? '') ?>" maxlength="60" placeholder="vd 2 dọc + 1" aria-label="Tên bố cục">
            <details><summary class="sub">Tên ngôn ngữ khác</summary><?php foreach (AdminCatalog::LANGS as $lg => $label): ?><input class="input sm" style="width:150px;margin-top:4px" name="lay[<?= $lid ?>][names][<?= $lg ?>]" value="<?= h($nm[$lg] ?? '') ?>" placeholder="<?= h($label) ?>" maxlength="60" aria-label="Tên <?= h($label) ?>"><?php endforeach; ?></details></td>
          <td><textarea class="textarea mono" style="min-height:56px;width:100%;font-size:12px" name="lay[<?= $lid ?>][cells]" aria-label="Ô của bố cục"><?= h($l ? (string) json_encode($cells) : '') ?></textarea></td>
          <td><?php if ($l !== null): ?><input class="input sm mono" style="width:56px" name="lay[<?= $lid ?>][sort]" value="<?= (int) $l['sort'] ?>" inputmode="numeric" aria-label="Thứ tự"><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div><button class="btn sm" type="submit">Lưu bố cục collage</button></div>
  </div>
</form>

<form class="box" id="stickers" method="post" action="/admin/san-pham" data-testid="stickers">
  <?= Csrf::field() ?><input type="hidden" name="section" value="stickers">
  <header><h2>Hình dạng sticker</h2><span class="label">CỠ STICKER SỬA Ở "KHỔ &amp; GIÁ" · IN TRÊN DECAL A4</span></header>
  <div class="bd">
    <div style="display:flex;gap:4px 18px;flex-wrap:wrap">
      <?php foreach (\App\Controllers\AdminDesign::SHAPE_LABELS as $sh => $sl): ?><label class="check"><input type="checkbox" name="shapes[]" value="<?= $sh ?>"<?= in_array($sh, $stickerShapes, true) ? ' checked' : '' ?>> <?= h($sl) ?></label><?php endforeach; ?>
    </div>
    <p class="muted" style="margin:0;font-size:12.5px">Tờ decal có đường cắt mảnh màu xám nhạt bám theo hình để cắt bằng kéo hoặc dao. Bo góc: bán kính <?= (int) round(\App\Design::ROUND_K * 100) ?>% cạnh ngắn.</p>
    <div><button class="btn sm" type="submit">Lưu hình dạng sticker</button></div>
  </div>
</form>

<div class="grid2">
  <form class="box" id="addons" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="addons">
    <header><h2>Tuỳ chọn thêm</h2><span class="label">VND / TẤM</span></header>
    <div class="bd">
      <?php foreach ($addons as $a): $aid = (int) $a['id']; $nm = $names($a); $ts = Catalog::csv((string) $a['product_types']); $ss = array_map('intval', Catalog::csv((string) $a['size_ids'])); ?>
        <fieldset style="border:1px solid var(--rule);border-radius:12px;padding:12px;display:grid;gap:8px">
          <legend class="label" style="padding:0 6px"><?= h($a['code']) ?></legend>
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <label class="check"><input type="checkbox" name="addon[<?= $aid ?>][enabled]" value="1"<?= $a['enabled'] ? ' checked' : '' ?>> Bật</label>
            <input class="input sm" style="flex:1 1 160px;width:auto" name="addon[<?= $aid ?>][name]" value="<?= h($a['name']) ?>" maxlength="80" aria-label="Tên tuỳ chọn">
            <label class="money" style="width:120px"><input name="addon[<?= $aid ?>][price]" value="<?= num($a['price']) ?>" inputmode="numeric" aria-label="Giá tuỳ chọn"><span class="muted mono">đ</span></label>
          </div>
          <details><summary class="sub">Tên ngôn ngữ khác</summary><div style="display:grid;gap:4px;margin-top:4px">
            <?php foreach (AdminCatalog::LANGS as $l => $label): ?><input class="input sm" name="addon[<?= $aid ?>][names][<?= $l ?>]" value="<?= h($nm[$l] ?? '') ?>" placeholder="<?= h($label) ?>" maxlength="60" aria-label="Tên <?= h($label) ?>"><?php endforeach; ?>
          </div></details>
          <div class="label">ÁP DỤNG CHO LOẠI (KHÔNG CHỌN = MỌI LOẠI)</div>
          <div style="display:flex;gap:4px 14px;flex-wrap:wrap"><?php foreach ($types as $t): ?><label class="check"><input type="checkbox" name="addon[<?= $aid ?>][types][]" value="<?= h($t['code']) ?>"<?= in_array($t['code'], $ts, true) ? ' checked' : '' ?>> <?= h($t['name']) ?></label><?php endforeach; ?></div>
          <div class="label">CHỈ CHO KHỔ (KHÔNG CHỌN = MỌI KHỔ)</div>
          <div style="display:flex;gap:4px 14px;flex-wrap:wrap"><?php foreach ($sizes as $sz): ?><label class="check"><input type="checkbox" name="addon[<?= $aid ?>][sizes][]" value="<?= (int) $sz['id'] ?>"<?= in_array((int) $sz['id'], $ss, true) ? ' checked' : '' ?>> <?= h($sz['name']) ?></label><?php endforeach; ?></div>
          <label class="field"><span class="label">VẬT TƯ TIÊU HAO (VD LAMINATE_POUCH)</span><input class="input sm mono" name="addon[<?= $aid ?>][consumable]" value="<?= h($a['consumable']) ?>" maxlength="40"></label>
        </fieldset>
      <?php endforeach; ?>
      <span class="label">THÊM TUỲ CHỌN</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <input class="input sm" style="flex:1 1 160px;width:auto" name="new[name]" placeholder="Tên, vd Viền gỗ" maxlength="80" aria-label="Tên tuỳ chọn mới">
        <label class="money" style="width:120px"><input name="new[price]" placeholder="0" inputmode="numeric" aria-label="Giá tuỳ chọn mới"><span class="muted mono">đ</span></label>
      </div>
      <div><button class="btn sm" type="submit">Lưu tuỳ chọn</button></div>
    </div>
  </form>

  <form class="box" id="media" method="post" action="/admin/san-pham">
    <?= Csrf::field() ?><input type="hidden" name="section" value="media">
    <header><h2>Chất liệu (tờ A4)</h2></header>
    <div class="bd">
      <?php foreach ($media as $m): $mid = (int) $m['id']; ?>
        <fieldset style="border:1px solid var(--rule);border-radius:12px;padding:12px;display:grid;gap:8px">
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <label class="check"><input type="checkbox" name="media[<?= $mid ?>][enabled]" value="1"<?= $m['enabled'] ? ' checked' : '' ?>> Bật</label>
            <input class="input sm" style="flex:1 1 160px;width:auto" name="media[<?= $mid ?>][name]" value="<?= h($m['name']) ?>" maxlength="80" aria-label="Tên chất liệu">
          </div>
          <div class="grid3c">
            <label class="field"><span class="label">GIÁ VỐN / TỜ</span><input class="input sm mono" name="media[<?= $mid ?>][cost]" value="<?= num($m['cost_per_sheet']) ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">TỒN KHO (TỜ)</span><input class="input sm mono" name="media[<?= $mid ?>][stock]" value="<?= (int) $m['stock'] ?>" inputmode="numeric"></label>
            <label class="field"><span class="label">CẢNH BÁO DƯỚI</span><input class="input sm mono" name="media[<?= $mid ?>][warn]" value="<?= (int) $m['warn_at'] ?>" inputmode="numeric"></label>
          </div>
        </fieldset>
      <?php endforeach; ?>
      <span class="label">THÊM CHẤT LIỆU</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <input class="input sm" style="flex:1 1 160px;width:auto" name="new[name]" placeholder="vd Giấy ảnh lụa A4" maxlength="80" aria-label="Tên chất liệu mới">
        <input class="input sm mono" style="width:120px" name="new[cost]" placeholder="Giá vốn" inputmode="numeric" aria-label="Giá vốn chất liệu mới">
      </div>
      <div><button class="btn sm" type="submit">Lưu chất liệu</button></div>
    </div>
  </form>
</div>
