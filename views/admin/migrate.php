<?php
use App\Csrf;

/** @var list<array{version:string,name:string,file:string}> $pending */
/** @var array<string,array{version:string,name:string,applied_at:string,ms:int}> $applied */
/** @var list<string> $changed */
/** @var bool $isOwner */
/** @var null|array{ok:bool,ran:list<string>,error:?string,locked:bool} $result */
/** @var list<string> $logLines */
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label">CSDL · PHIÊN BẢN CẤU TRÚC</span>
    <h1>Cập nhật CSDL</h1>
  </div>
</div>

<?php if ($result !== null): ?>
  <section class="box" data-testid="migrate-result">
    <header><h2><?= $result['ok'] ? 'Cập nhật xong' : 'Cập nhật chưa xong' ?></h2></header>
    <div class="bd">
      <?php if ($result['ok']): ?>
        <p style="margin:0"><?= $result['ran'] ? 'Đã chạy ' . count($result['ran']) . ' bước cập nhật.' : 'Không có bước nào cần chạy.' ?></p>
      <?php elseif ($result['locked']): ?>
        <p style="margin:0">Đang có một lần cập nhật khác chạy (có thể từ cron hoặc máy khác). Chờ vài phút rồi tải lại trang này.</p>
      <?php else: ?>
        <p style="margin:0">Bước cập nhật bị lỗi nên hệ thống dừng lại, các bước sau chưa chạy. Web khách vẫn đang báo bảo trì. Xem <b>docs/RUNBOOK.md</b> hoặc gửi đoạn nhật ký dưới đây cho người hỗ trợ.</p>
      <?php endif; ?>
      <?php if ($logLines): ?><pre class="mono" style="white-space:pre-wrap;font-size:12px;margin:8px 0 0"><?= h(implode("\n", $logLines)) ?></pre><?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<section class="box" id="pending">
  <header><h2>Bước cập nhật đang chờ</h2><span class="label"><?= count($pending) ?> BƯỚC</span></header>
  <div class="bd">
    <?php if (!$pending): ?>
      <p style="margin:0" data-testid="migrate-uptodate">CSDL đã ở bản mới nhất. Không cần làm gì.</p>
    <?php else: ?>
      <p style="margin:0">Code mới cần cập nhật cấu trúc CSDL. Trong lúc chờ, trang khách đang báo <b>bảo trì</b> và tin báo tiền về từ ngân hàng được giữ lại để xử lý sau.</p>
      <ul class="mono" style="font-size:13px;margin:8px 0">
        <?php foreach ($pending as $m): ?><li><?= h($m['file']) ?></li><?php endforeach; ?>
      </ul>
      <?php if ($isOwner): ?>
        <p class="muted" style="margin:0 0 8px;font-size:13px">Nên có bản sao lưu gần nhất trước khi cập nhật (cron tự sao lưu mỗi đêm). Dữ liệu đơn, giá và cài đặt được giữ nguyên.</p>
        <form method="post" action="/admin/cap-nhat-csdl">
          <?= Csrf::field() ?>
          <button class="btn" type="submit" data-testid="migrate-run">Cập nhật CSDL</button>
        </form>
      <?php else: ?>
        <p style="margin:0" data-testid="migrate-owner-only"><b>Chỉ tài khoản chủ tiệm bấm được nút cập nhật.</b> Nhờ chủ tiệm đăng nhập để cập nhật.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<?php if ($changed): ?>
  <section class="box">
    <header><h2>Cảnh báo</h2></header>
    <div class="bd"><p style="margin:0">Các file sau đã chạy trước đây nhưng nội dung đã bị sửa: <span class="mono"><?= h(implode(', ', $changed)) ?></span>. Không ảnh hưởng dữ liệu hiện tại, nhưng nên báo người phát triển.</p></div>
  </section>
<?php endif; ?>

<section class="box">
  <header><h2>Đã chạy</h2><span class="label"><?= count($applied) ?> BƯỚC</span></header>
  <div class="tbl"><table style="min-width:420px">
    <tbody>
    <?php foreach (array_reverse($applied) as $a): ?>
      <tr><td class="mono" style="font-size:13px"><?= h($a['version'] . '_' . $a['name']) ?></td><td class="sub"><?= h($a['applied_at']) ?></td><td class="sub"><?= (int) $a['ms'] ?> ms</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
