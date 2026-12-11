<?php
use App\IdPhoto;
use App\Orders;

$code = Orders::displayCode((string) $o['code']);
$checks = (array) ($meta['checks'] ?? []);
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label"><a href="/admin/don/<?= (int) $o['id'] ?>">← ĐƠN <?= h($code) ?></a> · ẢNH THẺ</span>
    <h1><?= h($it['size_name']) ?> · <?= (int) $it['qty'] ?> bộ × <?= (int) $it['pieces'] ?> tấm</h1>
  </div>
</div>

<section class="box">
  <header><h2>Ảnh gốc và ảnh đã xử lý</h2><span class="label"><?= ($meta['mode'] ?? '') === 'auto' ? 'TỰ CĂN THEO KHUÔN MẶT' : 'CHỈNH TAY' ?> · <?= h((string) round((float) ($meta['dpi'] ?? 0))) ?> DPI</span></header>
  <div class="bd">
    <div class="id-pair" data-testid="id-pair">
      <figure><img src="/admin/anh/<?= (int) $src['id'] ?>" alt="Ảnh gốc khách gửi"><figcaption class="sub">Ảnh gốc · <?= (int) $src['w_px'] ?>×<?= (int) $src['h_px'] ?></figcaption></figure>
      <figure><img src="/admin/anh/<?= (int) $out['id'] ?>?full=1" alt="Ảnh thẻ đã xử lý" style="box-shadow:0 0 0 1px var(--rule-2)"><figcaption class="sub">Đã xử lý · <?= (int) $out['w_px'] ?>×<?= (int) $out['h_px'] ?> px (<?= (int) $preset['w'] ?>×<?= (int) $preset['h'] ?> mm, 300 DPI) · nền <span class="mono"><?= h((string) ($meta['bg'] ?? '')) ?></span></figcaption></figure>
    </div>
    <?php if ($checks): ?><p class="notice" role="status" data-testid="id-admin-checks">Cảnh báo tự động: <?= h(implode(', ', array_map(fn ($c) => IdPhoto::CHECK_LABELS[$c] ?? $c, $checks))) ?></p><?php endif; ?>
    <?php if (!$preset['checked']): ?><p class="notice info">Mẫu "<?= h($preset['name']) ?>" chưa được đánh dấu đã kiểm tra thông số (Sản phẩm &amp; giá › Mẫu ảnh thẻ).</p><?php endif; ?>
  </div>
</section>

<?php if ($editable): ?>
<section class="box">
  <header><h2>Chỉnh lại trước khi in</h2><span class="label">CÙNG CÔNG CỤ KHÁCH DÙNG · LƯU XONG FILE IN TẠO LẠI</span></header>
  <div class="bd">
    <div id="idTool" data-boot="<?= json_attr($boot) ?>" data-testid="admin-id-tool"><p class="muted" style="margin:0">Đang mở công cụ…</p></div>
    <noscript><p class="notice">Cần bật JavaScript để chỉnh ảnh thẻ.</p></noscript>
  </div>
</section>
<?= import_map(['idgeo.js', 'idphoto.js', 'faces.js']) ?>
<script type="module" src="<?= asset('js/admin-idphoto.js') ?>"></script>
<?php else: ?>
<p class="notice info" style="margin-top:16px">Đơn đã in (hoặc không còn ở bước trước khi in) nên không chỉnh ảnh thẻ ở đây được. Cần in lại thì dùng "In lại" ở trang đơn.</p>
<?php endif; ?>
