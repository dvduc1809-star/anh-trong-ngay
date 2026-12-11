<?php $hideStrip = false; ?>
<div class="wrap">
  <div class="app" id="app" data-boot="<?= json_attr($boot) ?>">
    <div class="app-head">
      <a class="icon-btn" href="/" id="back" aria-label="<?= h(t('back')) ?>"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
      <h1 id="stepTitle"><?= h(t('js.size_title')) ?></h1>
      <span class="label" id="stepNo">01 / 03</span>
    </div>
    <div class="steps" aria-hidden="true">
      <span class="on" data-s="1"></span><span data-s="2"></span><span></span>
      <em class="on" data-s="1"><?= h(t('js.step_photos')) ?></em><em data-s="2"><?= h(t('js.step_receive')) ?></em><em><?= h(t('js.step_pay')) ?></em>
    </div>

    <noscript><p class="notice">Vui lòng bật JavaScript để đặt in. · Please enable JavaScript to place an order.</p></noscript>

    <?php if ($today): ?><p class="notice <?= $today['kind'] === 'closed' ? 'err' : 'info' ?>" role="status"><?= h($today['kind'] === 'closed' ? t('home.closed_today') : t('home.hours_today', ['open' => $today['open'], 'close' => $today['close']])) ?><?= $today['note'] !== '' ? ' ' . h($today['note']) : '' ?></p><?php endif; ?>

    <section id="step1">
      <div class="panel">
        <div class="panel-head" style="margin-bottom:10px">
          <span class="label" id="targetLabel" aria-live="polite"></span>
          <span class="sel-tools"><button type="button" class="linkish" id="selAll" hidden></button><button type="button" class="linkish" id="selClear" hidden><?= h(t('js.select_clear')) ?></button></span>
        </div>
        <div class="sizes" id="sizes" role="group" aria-label="<?= h(t('js.size_title')) ?>"></div>
        <div class="seg" role="group">
          <button type="button" id="modeFill" aria-pressed="true"><svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><rect x="2" y="1" width="12" height="14" rx="1" fill="currentColor"/></svg><?= h(t('js.fill')) ?></button>
          <button type="button" id="modeFit" aria-pressed="false"><svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="2" y="1" width="12" height="14" rx="1" stroke="currentColor" stroke-width="1.3"/><rect x="4" y="5" width="8" height="6" fill="currentColor"/></svg><?= h(t('js.fit')) ?></button>
        </div>
        <p class="hint" id="modeHint"><?= h(t('js.fill_hint')) ?></p>
        <div id="addons" class="addon-list"></div>
        <div class="bulk-qty" id="bulkQtyRow" hidden>
          <span><b><?= h(t('js.bulk_qty')) ?></b></span>
          <div class="stepper"><button type="button" data-bdec aria-label="<?= h(t('js.less')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg></button><span id="bulkQty">1</span><button type="button" data-binc aria-label="<?= h(t('js.more')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg></button></div>
        </div>
      </div>

      <div class="panel">
        <div class="picker" id="picker">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 15v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/></svg>
          <h2><?= h(t('js.pick_title')) ?></h2>
          <button type="button" class="btn" id="pickBtn" data-testid="pick"><?= h(t('js.pick_btn')) ?></button>
          <span class="hint"><?= h(t('js.drop')) ?></span>
          <span class="label"><?= h(t('js.formats')) ?></span>
        </div>
        <div id="photosWrap" hidden>
          <div class="panel-head" style="margin-bottom:12px">
            <h2 id="photoCount"></h2>
            <span class="label"><?= h(t('js.tap_to_crop')) ?></span>
          </div>
          <div class="notice" id="dupBox" role="status" hidden data-testid="dup">
            <span id="dupText"></span>
            <span class="two-btn"><button type="button" class="btn sm" id="dupRemove"><?= h(t('js.dup_remove')) ?></button><button type="button" class="btn ghost sm" id="dupKeep"><?= h(t('js.dup_keep')) ?></button></span>
          </div>
          <div class="photos" id="photos"></div>
        </div>
        <p class="notice err" id="photoErr" role="alert" hidden></p>
      </div>
    </section>

    <section id="step2" hidden>
      <div class="panel">
        <h2><?= h(t('js.cart')) ?></h2>
        <div class="cart-wrap"><table class="cart" data-testid="cart"><tbody id="cartBody"></tbody></table></div>
        <p class="hint" id="cartEmpty" hidden><?= h(t('js.err_photos')) ?></p>
        <div class="coupon">
          <label class="field" style="flex:1 1 160px"><span class="label"><?= h(t('js.coupon')) ?></span>
            <input class="input mono" id="coupon" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false"></label>
          <button type="button" class="btn ghost" id="couponApply" data-testid="coupon-apply"><?= h(t('js.coupon_apply')) ?></button>
          <button type="button" class="linkish" id="couponRemove" hidden><?= h(t('js.coupon_remove')) ?></button>
        </div>
        <p class="notice" id="couponMsg" role="status" aria-live="polite" hidden></p>
      </div>

      <div class="panel">
        <div class="methods" role="group">
          <button type="button" class="method" id="mPickup" aria-pressed="false" data-testid="pickup">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M3 10l1.5-6h15L21 10"/><path d="M4.5 10v10h15V10"/><path d="M3 10h18"/><path d="M10 20v-5h4v5"/></svg>
            <b><?= h(t('js.pickup')) ?></b><small class="free"><?= h(t('js.free')) ?></small>
          </button>
          <button type="button" class="method" id="mShip" aria-pressed="false" data-testid="ship">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M2 6h12v10H2z"/><path d="M14 9h4.5l3.5 3.5V16h-8"/><circle cx="6" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/></svg>
            <b><?= h(t('js.ship')) ?></b><small id="shipFrom"></small>
          </button>
        </div>
        <p class="field"><span class="msg" id="errMethod" hidden></span></p>
        <div class="card" id="pickupBox" hidden>
          <div class="shopcard">
            <div style="display:grid;gap:3px">
              <b style="font-size:15px" id="shopAddr"></b>
              <span class="label" id="shopHours"></span>
            </div>
            <a class="btn ghost sm" id="mapLink" target="_blank" rel="noopener" hidden><?= h(t('js.directions')) ?></a>
          </div>
        </div>
        <div id="shipBox" hidden style="display:grid;gap:12px">
          <div class="card radios" id="zones" role="radiogroup"></div>
          <p class="field"><span class="msg" id="errZone" hidden></span></p>
          <label class="field" id="fAddress">
            <span class="label"><?= h(t('js.address')) ?></span>
            <input class="input" id="address" maxlength="300" autocomplete="street-address" placeholder="<?= h(t('js.address_ph')) ?>">
            <span class="msg" hidden></span>
          </label>
        </div>
      </div>

      <div class="panel">
        <h2 id="slotTitle"><?= h(t('js.slot_pickup')) ?></h2>
        <div class="days" id="days" role="group"></div>
        <div class="slots" id="slots" role="group"></div>
        <p class="hint" id="slotNote"></p>
        <p class="field"><span class="msg" id="errSlot" hidden></span></p>
      </div>

      <div class="panel">
        <h2><?= h(t('js.contact')) ?></h2>
        <label class="field" id="fName">
          <span class="label"><?= h(t('js.name')) ?></span>
          <input class="input" id="name" maxlength="120" autocomplete="name" required>
          <span class="msg" hidden></span>
        </label>
        <label class="field" id="fPhone">
          <span class="label"><?= h(t('js.phone')) ?></span>
          <input class="input mono" id="phone" inputmode="tel" autocomplete="tel" maxlength="24" required>
          <span class="hint"><?= h(t('js.phone_hint')) ?></span>
          <span class="msg" hidden></span>
        </label>
        <label class="field" id="fNote">
          <span class="label"><?= h(t('js.note')) ?></span>
          <textarea class="textarea" id="note" maxlength="500" placeholder="<?= h(t('js.note_ph')) ?>"></textarea>
          <span class="msg" hidden></span>
        </label>
      </div>
    </section>

    <aside class="side">
      <div class="bar-bottom">
        <p class="tier-hint" id="barHint" hidden data-testid="tier-hint"></p>
        <div class="in" id="bar">
          <div class="lines" id="barLines" hidden></div>
          <div class="sum" id="barSum">
            <span class="label" id="barCount"></span>
            <b id="barTotal"><?= vnd(0) ?></b>
          </div>
          <button type="button" class="btn" id="next" data-testid="next" disabled><span id="nextLabel"><?= h(t('js.continue')) ?></span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
        </div>
        <p class="notice err form-err" id="formErr" role="alert" hidden></p>
      </div>
    </aside>
  </div>
</div>
<input type="file" id="file" accept="image/*,.heic,.heif" multiple hidden>
<script type="module" src="<?= asset('js/order.js') ?>"></script>
