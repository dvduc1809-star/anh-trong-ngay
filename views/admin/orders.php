<?php
use App\Csrf;
?>
<div class="adm-head">
  <div style="display:grid;gap:6px">
    <span class="label"><?= h($now->format('d/m/Y H:i')) ?> · CHỐT ĐƠN <?= h(\App\Settings::get('cutoff_time')) ?><?= \App\Settings::get('accepting') === '1' ? '' : ' · ĐANG TẠM NGƯNG NHẬN ĐƠN' ?></span>
    <h1>Đơn hàng</h1>
  </div>
  <form method="get" action="/admin" style="display:flex;gap:8px;min-width:280px;flex:0 1 380px">
    <input class="input sm" type="search" name="q" value="<?= h($q) ?>" placeholder="Mã đơn, tên, số điện thoại" aria-label="Tìm đơn">
    <button class="btn sm" type="submit">Tìm</button>
  </form>
</div>

<div class="live-bar" id="liveBar" data-state="ok" data-seq="<?= (int) $paidSeq ?>" data-tab="<?= h($tab) ?>" data-q="<?= h($q) ?>"
  data-sound="<?= $prefs['sound'] ? '1' : '0' ?>" data-browser="<?= $prefs['browser'] ? '1' : '0' ?>" data-csrf="<?= h(Csrf::token()) ?>">
  <span><i class="dot" aria-hidden="true"></i> <span id="liveText" role="status" aria-live="polite">Tự cập nhật mỗi 15 giây · <?= h($now->format('H:i:s')) ?></span></span>
  <label><input type="checkbox" id="alertSound"<?= $prefs['sound'] ? ' checked' : '' ?> data-testid="alert-sound"> Tiếng "ting" khi có đơn đã thanh toán</label>
  <label><input type="checkbox" id="alertBrowser"<?= $prefs['browser'] ? ' checked' : '' ?> data-testid="alert-browser"> Thông báo trình duyệt</label>
</div>

<div id="live" data-testid="live">
<?= App\View::partial('admin/orders_list', compact('rows', 'tab', 'q', 'tabCounts', 'stats', 'unmatched', 'now')) ?>
</div>
<script src="<?= asset('js/admin-live.js') ?>" defer></script>
