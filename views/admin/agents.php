<?php
use App\Agents;
use App\Csrf;

$fmt = fn (?string $d) => $d ? date('H:i d/m/Y', (int) strtotime($d)) : '—';
$active = array_values(array_filter($agents, fn ($a) => $a['revoked_at'] === null));
$revoked = array_values(array_filter($agents, fn ($a) => $a['revoked_at'] !== null));
$f = is_array($old) && empty($errors['_id']) ? $old : ['name' => '', 'printer_id' => 0];
$editId = (int) ($errors['_id'] ?? 0);
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">AGENT IN TỰ ĐỘNG</span>
    <h1>Thiết bị in</h1>
  </div>
</div>

<p class="muted" style="margin:0;max-width:780px">Agent là phần mềm nhỏ chạy trên máy tính Windows nối với máy in: tự nhận tờ in của đơn đã thanh toán và in đúng kích thước (áp hệ số canh chỉnh của <a href="/admin/may-in">máy in</a>). Tạo thiết bị, nhập địa chỉ web và mã ghép nối vào agent. Cách cài đặt: <b>docs/AGENT.md</b>.</p>

<?php if ($pair): ?>
<section class="box pair-box" data-testid="pair-code" aria-live="polite">
  <header><h2>Mã ghép nối</h2><span class="label">DÙNG MỘT LẦN · HẾT HẠN LÚC <?= h(date('H:i', (int) strtotime((string) $pair['exp']))) ?></span></header>
  <div class="bd pair-grid">
    <div style="display:grid;gap:10px;align-content:start">
      <p style="margin:0">Trên agent, bấm <b>Ghép nối</b>, nhập:</p>
      <div class="kv"><div><span>ĐỊA CHỈ WEB</span><span class="mono" data-testid="pair-url"><?= h($baseUrl) ?></span></div></div>
      <p class="pair-code mono" data-testid="pair-value"><?= h($pair['code']) ?></p>
      <p class="muted" style="margin:0;font-size:12.5px">Hoặc dán cả chuỗi bên dưới vào ô mã của agent (mã QR chứa đúng chuỗi này):</p>
      <input class="input mono" readonly value="<?= h('ATN-PAIR|' . $baseUrl . '|' . $pair['code']) ?>" aria-label="Chuỗi ghép nối" data-testid="pair-string">
    </div>
    <canvas id="pairQr" width="200" height="200" data-qr="<?= h('ATN-PAIR|' . $baseUrl . '|' . $pair['code']) ?>" role="img" aria-label="Mã QR ghép nối"></canvas>
  </div>
</section>
<?php endif; ?>

<?php if ($waiting): ?>
<p class="muted" style="margin:0" data-testid="waiting">Tờ đang chờ in: <?= h(implode(' · ', array_map(fn ($w) => $w['n'] . ' tờ ' . $w['name'], $waiting))) ?></p>
<?php endif; ?>

<?php if (!$active): ?>
  <div class="box"><div class="bd"><p class="muted" style="margin:0" data-testid="no-agents">Chưa có thiết bị in nào. Tạo thiết bị bên dưới để ghép nối agent.</p></div></div>
<?php endif; ?>

<div class="pr-grid">
<?php foreach ($active as $a):
    $on = Agents::online($a);
    $printer = Agents::printerFor($a);
    $ev = $events[(int) $a['id']] ?? [];
    $err = $editId === (int) $a['id'] ? $errors : [];
    $v = $editId === (int) $a['id'] && is_array($old) ? $old : $a;
?>
  <section class="box" data-testid="agent" data-id="<?= (int) $a['id'] ?>">
    <header><h2><?= h($a['name']) ?></h2>
      <?php if ($a['paired_at'] === null): ?><span class="pill pending" data-testid="agent-state">Chưa ghép nối</span>
      <?php elseif ($on): ?><span class="pill ready" data-testid="agent-state">Đang kết nối</span>
      <?php else: ?><span class="pill cancelled" data-testid="agent-state">Mất kết nối</span><?php endif; ?>
    </header>
    <div class="bd">
      <div class="kv">
        <div><span>MÁY IN</span><span><?= h($printer['name'] ?? '—') ?><?= $a['printer_id'] === null ? ' (mặc định)' : '' ?></span></div>
        <div><span>LẦN CUỐI HỎI VIỆC</span><span><?= h($fmt($a['last_seen_at'])) ?></span></div>
        <div><span>CHẾ ĐỘ</span><span><?= h(Agents::MODE_LABEL[$a['mode']] ?? $a['mode']) ?></span></div>
        <div><span>CHẤT LIỆU ĐANG NẠP</span><span><?= h($a['media_id'] !== null ? (string) (App\Db::value('SELECT name FROM media WHERE id = ?', [$a['media_id']]) ?: '—') : '—') ?></span></div>
        <div><span>TÌNH TRẠNG MÁY IN</span><span><?= h(Agents::PRINTER_LABEL[$a['printer_state']] ?? $a['printer_state']) ?><?= $a['printer_msg'] ? ' · ' . h((string) $a['printer_msg']) : '' ?></span></div>
        <div><span>PHIÊN BẢN · MÁY</span><span><?= h((string) ($a['version'] ?? '—')) ?><?= $a['hostname'] ? ' · ' . h((string) $a['hostname']) : '' ?></span></div>
        <?php if ($a['token_hint']): ?><div><span>TOKEN</span><span class="mono">…<?= h((string) $a['token_hint']) ?></span></div><?php endif; ?>
      </div>
      <?php if ($printer !== null && $printer['calibrated_at'] === null): ?><p class="notice" style="margin:0;font-size:13px">Máy in chưa canh chỉnh: agent chỉ chạy chế độ <b>Hỏi trước</b> cho tới khi canh chỉnh xong.</p><?php endif; ?>
      <div class="row" style="display:flex;flex-wrap:wrap;gap:8px">
        <form method="post" action="/admin/thiet-bi-in"><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="action" value="code"><button class="btn ghost sm" type="submit" data-testid="new-code"><?= $a['paired_at'] ? 'Ghép nối lại (mã mới)' : 'Tạo mã ghép nối mới' ?></button></form>
        <form method="post" action="/admin/thiet-bi-in" data-confirm="Thu hồi &quot;<?= h($a['name']) ?>&quot;? Agent trên máy này sẽ không gọi được server nữa (cần tạo thiết bị mới để dùng lại)."><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="action" value="revoke"><button class="btn ghost sm danger-t" type="submit" data-testid="revoke">Thu hồi</button></form>
      </div>
      <details<?= $err ? ' open' : '' ?>><summary class="label" style="cursor:pointer;min-height:44px;display:flex;align-items:center">Sửa thiết bị…</summary>
        <form method="post" action="/admin/thiet-bi-in" class="pr-form"><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="action" value="update">
          <label class="field<?= isset($err['name']) ? ' err' : '' ?>" style="grid-column:1/-1"><span class="label">TÊN</span><input class="input" name="name" value="<?= h((string) $v['name']) ?>" maxlength="60" required>
            <?php if (isset($err['name'])): ?><span class="msg"><?= h($err['name']) ?></span><?php endif; ?></label>
          <label class="field" style="grid-column:1/-1"><span class="label">MÁY IN</span><select class="input" name="printer_id">
            <option value="0">Máy in mặc định</option>
            <?php foreach ($printers as $p): ?><option value="<?= (int) $p['id'] ?>"<?= (int) ($v['printer_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?>
          </select></label>
          <label class="check" style="grid-column:1/-1"><input type="checkbox" name="allow_backup" value="1"<?= !empty($v['allow_backup']) ? ' checked' : '' ?>> Cho agent tải bản sao lưu CSDL hằng ngày về máy này (bản sao lưu nằm ngoài server)</label>
          <div><button class="btn sm" type="submit">Lưu</button></div>
        </form>
      </details>
      <?php if ($ev): ?>
      <details><summary class="label" style="cursor:pointer;min-height:44px;display:flex;align-items:center">Nhật ký gần đây</summary>
        <ul class="agent-log" data-testid="agent-log">
          <?php foreach ($ev as $e): ?><li><span class="mono"><?= h(date('H:i d/m', (int) strtotime((string) $e['created_at']))) ?></span> <?= h((string) ($e['detail'] ?? $e['event'])) ?></li><?php endforeach; ?>
        </ul>
      </details>
      <?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>
</div>

<section class="box" id="them-thiet-bi">
  <header><h2>Thêm thiết bị in</h2><span class="label">TẠO MÃ GHÉP NỐI</span></header>
  <form class="bd" method="post" action="/admin/thiet-bi-in" data-testid="agent-form"><?= Csrf::field() ?><input type="hidden" name="action" value="create">
    <div class="pr-form">
      <label class="field<?= isset($errors['name']) && !$editId ? ' err' : '' ?>"><span class="label">TÊN THIẾT BỊ</span><input class="input" name="name" value="<?= h((string) ($f['name'] ?? '')) ?>" maxlength="60" placeholder="Máy tính quầy" required>
        <?php if (isset($errors['name']) && !$editId): ?><span class="msg"><?= h($errors['name']) ?></span><?php endif; ?></label>
      <label class="field"><span class="label">MÁY IN</span><select class="input" name="printer_id">
        <option value="0">Máy in mặc định</option>
        <?php foreach ($printers as $p): ?><option value="<?= (int) $p['id'] ?>"<?= (int) ($f['printer_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?>
      </select></label>
    </div>
    <div><button class="btn sm" type="submit">Tạo thiết bị và mã ghép nối</button></div>
  </form>
</section>

<section class="box" id="ban-agent">
  <header><h2>Bản agent mới (tự cập nhật)</h2><span class="label">KIỂM TRA SHA-256</span></header>
  <div class="bd">
    <?php if ($release): ?>
      <p style="margin:0" data-testid="release">Đang công bố: <b><?= h($release['version']) ?></b> · <?= h($release['file']) ?> · <?= number_format($release['size'] / 1048576, 1, ',', '.') ?> MB<br><span class="mono" style="font-size:12px;word-break:break-all">SHA-256 <?= h($release['sha256']) ?></span></p>
      <form method="post" action="/admin/thiet-bi-in"><?= Csrf::field() ?><input type="hidden" name="action" value="unpublish"><button class="btn ghost sm" type="submit">Ngừng công bố</button></form>
    <?php else: ?>
      <p class="muted" style="margin:0" data-testid="release">Chưa công bố bản nào. Agent chỉ cập nhật khi có bản ở đây.</p>
    <?php endif; ?>
    <p class="muted" style="margin:0;font-size:12.5px">Tải tệp <b>AnhTrongNgayAgent.exe</b> từ mục Artifacts của GitHub Actions (bản đã qua test). Agent tải bản mới, kiểm SHA-256 rồi hỏi người dùng trước khi thay.</p>
    <form method="post" action="/admin/thiet-bi-in" enctype="multipart/form-data" class="pr-form" data-testid="release-upload"><?= Csrf::field() ?><input type="hidden" name="action" value="upload">
      <label class="field"><span class="label">PHIÊN BẢN</span><input class="input mono" name="version" placeholder="1.0.0" pattern="\d{1,3}\.\d{1,3}\.\d{1,3}" required></label>
      <label class="field"><span class="label">TỆP .EXE</span><input class="input" type="file" name="exe" accept=".exe" required></label>
      <div style="grid-column:1/-1"><button class="btn sm" type="submit">Tải lên và công bố</button></div>
    </form>
    <?php if ($files): ?>
    <form method="post" action="/admin/thiet-bi-in" class="pr-form"><?= Csrf::field() ?><input type="hidden" name="action" value="publish">
      <label class="field"><span class="label">TỆP ĐÃ CÓ (STORAGE/AGENT)</span><select class="input" name="file"><?php foreach ($files as $fn): ?><option><?= h($fn) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span class="label">PHIÊN BẢN</span><input class="input mono" name="version" placeholder="1.0.0" pattern="\d{1,3}\.\d{1,3}\.\d{1,3}" required></label>
      <div style="grid-column:1/-1"><button class="btn ghost sm" type="submit">Công bố tệp này</button></div>
    </form>
    <?php endif; ?>
  </div>
</section>

<?php if ($revoked): ?>
<section class="box">
  <header><h2>Đã thu hồi</h2></header>
  <div class="bd"><ul class="agent-log" data-testid="revoked">
    <?php foreach ($revoked as $a): ?><li><?= h($a['name']) ?> — thu hồi <?= h($fmt($a['revoked_at'])) ?><?= $a['revoked_by'] ? ' bởi ' . h((string) $a['revoked_by']) : '' ?></li><?php endforeach; ?>
  </ul></div>
</section>
<?php endif; ?>
<script src="<?= asset('vendor/qrcode.js') ?>" defer></script>
<script src="<?= asset('js/admin-agents.js') ?>" defer></script>
