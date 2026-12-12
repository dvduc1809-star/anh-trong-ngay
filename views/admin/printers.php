<?php
use App\Calibration;
use App\Catalog;
use App\Csrf;
use App\Imposition;
use App\Printers;

$f = $old ?? ($edit ?? ['name' => '', 'margin_mm' => 3, 'label_mm' => 5, 'gap_mm' => 2, 'bleed_mm' => 1, 'borderless' => 1]);
$val = fn (string $k) => is_numeric($f[$k] ?? null) ? Printers::mm((float) $f[$k]) : (string) ($f[$k] ?? '');
$sizes = array_values(array_filter(Catalog::sizes(null, false), fn ($s) => $s['enabled']));
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CÀI ĐẶT IN</span>
    <h1>Máy in</h1>
  </div>
</div>

<p class="muted" style="margin:0;max-width:760px">Đơn mới được ghép khổ theo thông số của <b>máy in mặc định</b>. Canh chỉnh giúp in đúng kích thước (sai lệch ≤ 0,5 mm): tải trang canh chỉnh, in ở chế độ thường, tỉ lệ 100%, đo bằng thước rồi nhập số đo. Hệ số canh chỉnh được agent in tự động áp dụng (<a href="/admin/thiet-bi-in">Thiết bị in</a>).</p>

<div class="pr-grid">
<?php foreach ($printers as $p):
    $spec = Printers::spec($p);
    [$W, $H] = Imposition::area($spec);
    $calErr = $calErrors[(int) $p['id']] ?? [];
    $calIn = $calOld[(int) $p['id']] ?? ['a' => $p['cal_a_mm'], 'b' => $p['cal_b_mm'], 'c' => $p['cal_c_mm'], 'd' => $p['cal_d_mm']];
?>
  <section class="box" data-testid="printer">
    <header><h2><?= h($p['name']) ?></h2><?php if ($p['is_default']): ?><span class="pill s-printed">Mặc định</span><?php endif; ?></header>
    <div class="bd">
      <div class="kv">
        <div><span>LỀ KHÔNG IN ĐƯỢC</span><span><?= Printers::mm((float) $p['margin_mm']) ?> mm</span></div>
        <div><span>DẢI NHÃN (MÉP DƯỚI)</span><span><?= Printers::mm((float) $p['label_mm']) ?> mm</span></div>
        <div><span>KHE CẮT · PHẦN TRÀN</span><span><?= Printers::mm((float) $p['gap_mm']) ?> mm · <?= Printers::mm((float) $p['bleed_mm']) ?> mm</span></div>
        <div><span>VÙNG IN</span><span><?= Printers::mm($W) ?> × <?= Printers::mm($H) ?> mm</span></div>
        <div><span>KHỔ A4 NGUYÊN TỜ</span><span><?= $p['borderless'] ? 'in không lề' : 'thu nhỏ, lề trắng ' . Printers::mm((float) $p['margin_mm']) . ' mm' ?></span></div>
      </div>
      <?php if ($sizes): ?>
      <div class="kv" data-testid="capacity">
        <?php foreach ($sizes as $s): ?>
          <div><span><?= h($s['name']) ?> (<?= (int) $s['w_mm'] ?>×<?= (int) $s['h_mm'] ?>)</span><span><?= Imposition::fitsArea((float) $s['w_mm'], (float) $s['h_mm'], $spec) ? Imposition::capacity((float) $s['w_mm'], (float) $s['h_mm'], $spec) . ' tấm/tờ' : '1 tấm/tờ (' . ($p['borderless'] ? 'không lề' : 'thu nhỏ') . ')' ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="row" style="display:flex;flex-wrap:wrap;gap:8px">
        <a class="btn ghost sm" href="/admin/may-in?id=<?= (int) $p['id'] ?>#sua-may">Sửa thông số</a>
        <?php if (!$p['is_default']): ?>
          <form method="post" action="/admin/may-in"><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="action" value="default"><button class="btn ghost sm" type="submit">Đặt làm mặc định</button></form>
        <?php endif; ?>
      </div>

      <h3 style="margin:8px 0 0;font-size:15px">Canh chỉnh</h3>
      <p style="margin:0;font-size:13.5px" data-testid="cal-status"><?= h(Calibration::describe($p)) ?><?php if ($p['calibrated_at']): ?> <span class="muted">(<?= h(date('d/m/Y', strtotime((string) $p['calibrated_at']))) ?><?= $p['calibrated_by'] ? ' · ' . h((string) $p['calibrated_by']) : '' ?>)</span><?php endif; ?></p>
      <a class="btn ghost sm" href="/admin/may-in/<?= (int) $p['id'] ?>/canh-chinh.pdf" data-testid="cal-pdf">Tải trang canh chỉnh (PDF)</a>
      <form method="post" action="/admin/may-in/<?= (int) $p['id'] ?>/canh-chinh" class="pr-form" data-testid="cal-form"><?= Csrf::field() ?>
        <?php foreach (['a' => 'A · THƯỚC NGANG', 'b' => 'B · THƯỚC DỌC', 'c' => 'C · MÉP TRÁI → TÂM', 'd' => 'D · MÉP TRÊN → TÂM'] as $k => $lbl): ?>
          <label class="field<?= isset($calErr[$k]) ? ' err' : '' ?>"><span class="label"><?= h($lbl) ?> (MM)</span>
            <input class="input mono" name="<?= $k ?>" value="<?= h(is_numeric($calIn[$k] ?? null) ? Printers::mm((float) $calIn[$k]) : (string) ($calIn[$k] ?? '')) ?>" inputmode="decimal" placeholder="<?= $k === 'a' || $k === 'b' ? '100' : '15' ?>" required<?= isset($calErr[$k]) ? ' aria-invalid="true"' : '' ?>>
            <?php if (isset($calErr[$k])): ?><span class="msg"><?= h($calErr[$k]) ?></span><?php endif; ?>
          </label>
        <?php endforeach; ?>
        <div style="grid-column:1/-1;display:flex;flex-wrap:wrap;gap:8px"><button class="btn sm" type="submit">Lưu số đo</button></div>
      </form>
      <?php if ($p['calibrated_at']): ?>
        <form method="post" action="/admin/may-in/<?= (int) $p['id'] ?>/canh-chinh" onsubmit="return confirm('Xoá số đo canh chỉnh của máy này?')"><?= Csrf::field() ?><input type="hidden" name="action" value="reset"><button class="btn ghost sm" type="submit">Xoá số đo</button></form>
        <p class="muted" style="margin:0;font-size:12px">Hệ số agent dùng: co giãn ngang × <?= number_format((float) $p['scale_x'], 4, ',', '') ?>, dọc × <?= number_format((float) $p['scale_y'], 4, ',', '') ?>; dời <?= number_format((float) $p['offset_x_mm'], 2, ',', '') ?> / <?= number_format((float) $p['offset_y_mm'], 2, ',', '') ?> mm.</p>
      <?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>
</div>

<section class="box" id="sua-may">
  <header><h2><?= $edit ? 'Sửa ' . h($edit['name']) : 'Thêm máy in' ?></h2><span class="label">THÔNG SỐ GHÉP KHỔ (SPEC 8.1)</span></header>
  <form class="bd" method="post" action="/admin/may-in" data-testid="printer-form">
    <?= Csrf::field() ?>
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <div class="pr-form">
      <label class="field<?= isset($errors['name']) ? ' err' : '' ?>" style="grid-column:1/-1"><span class="label">TÊN MÁY IN</span><input class="input" name="name" value="<?= h($val('name')) ?>" maxlength="60" required>
        <?php if (isset($errors['name'])): ?><span class="msg"><?= h($errors['name']) ?></span><?php endif; ?></label>
      <?php foreach (['margin_mm' => 'LỀ KHÔNG IN ĐƯỢC', 'label_mm' => 'DẢI NHÃN', 'gap_mm' => 'KHE CẮT', 'bleed_mm' => 'PHẦN TRÀN'] as $k => $lbl): ?>
        <label class="field<?= isset($errors[$k]) ? ' err' : '' ?>"><span class="label"><?= h($lbl) ?> (MM)</span><input class="input mono" name="<?= $k ?>" value="<?= h($val($k)) ?>" inputmode="decimal" required<?= isset($errors[$k]) ? ' aria-invalid="true"' : '' ?>>
          <?php if (isset($errors[$k])): ?><span class="msg"><?= h($errors[$k]) ?></span><?php endif; ?></label>
      <?php endforeach; ?>
    </div>
    <label class="check"><input type="checkbox" name="borderless" value="1"<?= !empty($f['borderless']) ? ' checked' : '' ?>> In không lề cho khổ A4 nguyên tờ (cần preset "không lề" trong driver). Tắt thì tấm A4 được in thu nhỏ có lề trắng, và khách được báo trước khi đặt.</label>
    <p class="muted" style="margin:0;font-size:12.5px">Mặc định cho Epson L8050: lề 3, dải nhãn 5, khe cắt 2, phần tràn 1 mm. Phần tràn tối đa bằng nửa khe cắt.</p>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" type="submit">Lưu máy in</button><?php if ($edit): ?><a class="btn ghost sm" href="/admin/may-in">Huỷ</a><?php endif; ?></div>
  </form>
</section>
