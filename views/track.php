<?php
use App\Orders;
use App\Settings;

$code = Orders::displayCode($o['code']);
$st = $o['status'];
$slot = $o['slot_at'] ? new DateTimeImmutable($o['slot_at']) : null;
$today = $now->format('Y-m-d');
$dayWord = function (?DateTimeImmutable $d) use ($now, $today): string {
    if (!$d) return '';
    if ($d->format('Y-m-d') === $today) return t('track.today');
    if ($d->format('Y-m-d') === $now->modify('+1 day')->format('Y-m-d')) return t('track.tomorrow');
    return $d->format('d/m');
};
$zalo = Settings::get('shop_zalo');
$phone = Settings::get('shop_phone');
$sizeLine = Orders::summary($items);
$kept = in_array($st, ['paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'expired', 'cancelled'], true) && Orders::photosKept($o);
$review = Settings::get('review_url');
$mapUrl = Settings::get('map_url');
$hold = $o['expires_at'] ? max(0, strtotime($o['expires_at']) - $now->getTimestamp()) : 0;
?>
<div class="narrow" id="track" data-track="<?= h($o['track_token']) ?>" data-status="<?= h($st) ?>" data-hold="<?= (int) $hold ?>" data-code="<?= h($code) ?>" data-total="<?= (int) $o['total'] ?>" data-created="<?= h(substr((string) $o['submitted_at'], 0, 10)) ?>" data-err="<?= h(t('js.err_generic')) ?>" data-err-gone="<?= h(t('track.reorder_gone')) ?>">
  <div class="app-head">
    <a class="icon-btn" href="/" aria-label="<?= h(t('home.back')) ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
    <span class="mono" style="flex-grow:1;font-weight:600;font-size:15px" data-testid="code"><?= h($code) ?></span>
    <?php if ($st === 'pending'): ?>
      <span class="chip" aria-live="off"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M9 2h6"/></svg><span id="countdown"><?= sprintf('%02d:%02d', intdiv($hold, 60), $hold % 60) ?></span></span>
    <?php elseif (in_array($st, ['paid', 'printing', 'printed', 'ready', 'shipping', 'done'], true)): ?>
      <span class="chip ok"><?= h(t('track.paid_badge')) ?></span>
    <?php endif; ?>
  </div>

<?php if ($st === 'pending'): ?>
  <div class="steps" aria-hidden="true"><span class="on"></span><span class="on"></span><span class="on"></span><em><?= h(t('js.step_photos')) ?></em><em><?= h(t('js.step_receive')) ?></em><em class="on"><?= h(t('js.step_pay')) ?></em></div>
  <section class="pay-amount">
    <span class="label"><?= h(t('pay.amount')) ?></span>
    <b data-testid="amount"><?= vnd($o['total']) ?></b>
    <span class="label" style="letter-spacing:.02em"><?= h($code) ?> · <?= h($sizeLine) ?> · <?= h($o['method'] === 'ship' ? t('js.slot_ship') : t('js.slot_pickup')) ?> <?= $slot ? h($slot->format('H:i')) : '' ?></span>
  </section>
  <?php if ($qr): ?>
  <section class="qrcard">
    <div class="qrframe"><canvas id="qr" width="196" height="196" data-payload="<?= h($qr) ?>" role="img" aria-label="VietQR"></canvas><i class="c c1"></i><i class="c c2"></i><i class="c c3"></i><i class="c c4"></i></div>
    <span class="label"><?= h(t('pay.qr_note')) ?></span>
    <button type="button" class="btn light block" id="saveQr" data-name="<?= h($o['code']) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5"/><path d="M4 19h16"/></svg><?= h(t('pay.save_qr')) ?></button>
    <p><?= h(t('pay.phone_hint')) ?></p>
  </section>
  <section class="panel">
    <h2><?= h(t('pay.manual')) ?></h2>
    <div class="rows">
      <div class="r"><div><span class="label"><?= h(t('pay.bank')) ?></span><span class="v"><?= h(Settings::get('bank_name')) ?></span></div></div>
      <div class="r"><div><span class="label"><?= h(t('pay.account')) ?></span><span class="v mono"><?= h(Settings::get('bank_account')) ?></span></div><button type="button" class="copy" data-copy="<?= h(Settings::get('bank_account')) ?>"><?= h(t('pay.copy')) ?></button></div>
      <div class="r"><div><span class="label"><?= h(t('pay.holder')) ?></span><span class="v"><?= h(Settings::get('bank_holder')) ?></span></div></div>
      <div class="r"><div><span class="label"><?= h(t('pay.amount')) ?></span><span class="v mono"><?= num($o['total']) ?></span></div><button type="button" class="copy" data-copy="<?= (int) $o['total'] ?>"><?= h(t('pay.copy')) ?></button></div>
      <div class="r"><div><span class="label"><?= h(t('pay.content')) ?></span><span class="v mono" data-testid="content"><?= h($o['code']) ?></span></div><button type="button" class="copy" data-copy="<?= h($o['code']) ?>"><?= h(t('pay.copy')) ?></button></div>
    </div>
    <p class="notice info"><?= h(t('pay.keep_content', ['c' => $o['code']])) ?></p>
  </section>
  <?php endif; ?>
  <p class="hint" style="text-align:center;margin-top:20px" role="status"><span class="dot" style="background:var(--accent);box-shadow:0 0 0 3px var(--accent-soft)"></span><?= h(t('pay.waiting')) ?></p>

<?php elseif ($st === 'expired'): ?>
  <section class="status-h">
    <span class="label"><?= h(t('track.status')) ?></span>
    <h1><?= h(t('pay.expired_title')) ?></h1>
    <p class="muted" style="margin:0"><?= h(t('pay.expired_body')) ?></p>
    <a class="btn block" href="/dat-in"><?= h(t('pay.new_order')) ?></a>
  </section>

<?php else: ?>
  <?php
    $flow = ['pending', 'paid', 'printing', 'ready', 'done'];
    $at = ['review' => 'pending', 'printed' => 'printing', 'shipping' => 'ready'][$st] ?? $st;
    $pos = array_search($at, $flow, true);
    $headline = $st === 'ready' && $o['method'] === 'ship' ? t('st.ready_ship') : t('st.' . $st);
  ?>
  <section class="status-h">
    <span class="label"><?= h(t('track.status')) ?></span>
    <h1 data-testid="status"><?= h($headline) ?></h1>
    <?php if ($st !== 'cancelled'): ?>
    <div class="segs" aria-hidden="true">
      <?php foreach ($flow as $i => $f): ?><i class="<?= $pos !== false && $i < $pos ? 'on' : ($i === $pos && $st !== 'done' ? 'now' : ($st === 'done' ? 'on' : '')) ?>"></i><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($st === 'review'): ?><p class="notice"><?= h(t('track.review_body')) ?></p><?php endif; ?>
    <?php if ($st === 'cancelled'): ?><p class="notice err"><?= h(t('track.cancelled_body')) ?></p><?php endif; ?>
  </section>

  <?php if ($slot && in_array($st, ['paid', 'printing', 'printed', 'ready', 'shipping', 'review'], true)): ?>
  <section class="eta">
    <div style="display:grid;gap:4px">
      <span class="label"><?= h(t($o['method'] === 'ship' ? 'track.deliver_at' : 'track.ready_at')) ?></span>
      <b><?= h($slot->format('H:i')) ?></b>
    </div>
    <div style="display:grid;gap:4px;text-align:right;font-size:13px" class="muted">
      <span style="color:var(--ink);font-weight:600"><?= h($dayWord($slot)) ?> · <?= h($o['method'] === 'ship' ? ($o['zone_name'] ?? '') : t('track.pickup')) ?></span>
      <span><?= h($o['method'] === 'ship' ? $o['address'] : Settings::get('shop_address')) ?></span>
      <?php if ($o['method'] !== 'ship' && $mapUrl !== ''): ?><a href="<?= h($mapUrl) ?>" target="_blank" rel="noopener" data-testid="directions" style="font-weight:600"><?= h(t('js.directions')) ?></a><?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="panel">
    <h2><?= h(t('track.log')) ?></h2>
    <div class="log">
      <?php
        $logRows = [];
        foreach ($events as $e) {
            if ($e['from_status'] === $e['to_status']) continue;
            $logRows[] = ['time' => date('H:i', strtotime($e['created_at'])), 'title' => t('ev.' . $e['to_status']), 'sub' => $e['to_status'] === 'pending' ? $sizeLine : ($e['to_status'] === 'paid' ? vnd($o['total']) : ''), 'cls' => ''];
        }
        if ($logRows && !in_array($st, ['done', 'cancelled'], true)) {
            $logRows[count($logRows) - 1]['cls'] = 'now';
            if (in_array($st, ['paid', 'printing', 'printed', 'review'], true)) {
                $logRows[] = ['time' => $slot ? '~' . $slot->format('H:i') : '', 'title' => t('ev.next_ready'), 'sub' => '', 'cls' => 'next'];
            }
            $logRows[] = ['time' => '—', 'title' => t('ev.next_done'), 'sub' => '', 'cls' => 'next'];
        }
        foreach ($logRows as $i => $lr): ?>
        <div class="e <?= $lr['cls'] ?>">
          <time><?= h($lr['time']) ?></time>
          <span class="rail"><i></i><?php if ($i < count($logRows) - 1): ?><u></u><?php endif; ?></span>
          <span class="t"><b><?= h($lr['title']) ?></b><?php if ($lr['sub'] !== ''): ?><span><?= h($lr['sub']) ?></span><?php endif; ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="panel" style="border-top:1px solid var(--rule);margin-top:8px">
    <table class="items" data-testid="items">
      <caption class="label"><?= h(t('track.items')) ?></caption>
      <tbody>
      <?php foreach ($items as $it): ?>
        <tr>
          <td class="th"><?php if ($it['file'] !== '' && $it['file'] !== null): ?><img src="/api/thumb/<?= h($o['track_token']) ?>/<?= (int) $it['photo_id'] ?>" alt="" loading="lazy" width="40" height="40"><?php endif; ?></td>
          <td><b><?= h($it['size_name']) ?></b> × <?= (int) $it['qty'] ?><br><small class="muted"><?= h(t($it['fit_mode'] === 'fit' ? 'track.fit' : 'track.fill')) ?><?php foreach ($it['addon_list'] as $a): ?> · <?= h(mb_strtoupper(Orders::addonName($a, App\I18n::lang()))) ?><?php endforeach; ?></small></td>
          <td class="num"><?= vnd($it['line_total']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="kv">
      <div><span><?= h(t('track.photos')) ?></span><span><?= h($sizeLine) ?></span></div>
      <div><span><?= h(t('track.receive')) ?></span><span><?= h($o['method'] === 'ship' ? t('track.ship', ['zone' => $o['zone_name']]) : t('track.pickup')) ?><?= $slot ? ' · ' . h($slot->format('H:i d/m')) : '' ?></span></div>
      <?php if ((int) $o['discount'] > 0 || $o['coupon_code']): ?><div><span><?= h(t('track.discount')) ?></span><span><?= h((string) $o['coupon_code']) ?><?= (int) $o['discount'] > 0 ? ' · −' . vnd($o['discount']) : '' ?></span></div><?php endif; ?>
      <?php if ((int) $o['ship_fee'] > 0): ?><div><span><?= h(t('track.ship_fee')) ?></span><span><?= vnd($o['ship_fee']) ?></span></div><?php endif; ?>
      <div><span><?= h(t('track.total')) ?></span><span style="font-weight:600"><?= vnd($o['total']) ?></span></div>
    </div>
  </section>
<?php endif; ?>

  <section class="panel">
    <div class="two">
      <?php if ($zalo): ?><a class="btn" href="https://zalo.me/<?= h(preg_replace('/\D/', '', $zalo)) ?>" target="_blank" rel="noopener"><?= h(t('track.msg_zalo')) ?></a><?php endif; ?>
      <?php if ($phone): ?><a class="btn ghost" href="tel:<?= h(preg_replace('/[^\d+]/', '', $phone)) ?>"><?= h(t('track.call')) ?></a><?php endif; ?>
    </div>
    <p class="hint" style="text-align:center;margin:8px 0 0"><?= h(t('track.link_note')) ?></p>
    <?php if ($st === 'done' && $review !== ''): ?><p class="notice info" data-testid="review"><?= h(t('track.review_invite')) ?> <a href="<?= h($review) ?>" target="_blank" rel="noopener" style="font-weight:600"><?= h(t('track.review_btn')) ?></a></p><?php endif; ?>
    <?php if ($kept): ?><button type="button" class="btn ghost block" id="reorder" data-testid="reorder"><?= h(t('track.reorder')) ?></button><p class="notice err" id="reorderErr" role="alert" hidden></p><?php endif; ?>
    <?php if (in_array($st, ['paid', 'printing', 'printed', 'ready', 'shipping', 'done'], true)): ?><a href="/dat-in" style="text-align:center;font-weight:600;font-size:14px;min-height:44px;display:flex;align-items:center;justify-content:center"><?= h(t('track.more')) ?></a><?php endif; ?>
  </section>
</div>
<script src="<?= asset('vendor/qrcode.js') ?>" defer></script>
<script src="<?= asset('js/track.js') ?>" defer></script>
