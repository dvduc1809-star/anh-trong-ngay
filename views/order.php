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

    <noscript><p class="notice"><?= h(t('noscript')) ?></p></noscript>
    <?php if (!empty($notice)): ?>
      <p class="notice<?= $notice['closed'] ? ' err' : '' ?>" role="status" style="margin-bottom:12px"><?= h($notice['closed'] ? t('home.closed_today') : t('home.hours_today', ['open' => $notice['open'], 'close' => $notice['close']])) ?><?= $notice['note'] ? ' · ' . h($notice['note']) : '' ?></p>
    <?php endif; ?>

    <section id="step1">
      <div class="panel" id="printOpts">
        <p class="label" id="applyTo" style="margin:0 0 10px"><?= h(t('js.apply_all')) ?></p>
        <div class="sizes" id="sizes" role="group" aria-label="<?= h(t('js.size_title')) ?>"></div>
        <p class="notice info" id="shrinkNote" style="margin:10px 0 0" hidden><?= h(t('js.a4_shrink')) ?></p>
        <div class="seg" role="group">
          <button type="button" id="modeFill" aria-pressed="true"><svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><rect x="2" y="1" width="12" height="14" rx="1" fill="currentColor"/></svg><?= h(t('js.fill')) ?></button>
          <button type="button" id="modeFit" aria-pressed="false"><svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="2" y="1" width="12" height="14" rx="1" stroke="currentColor" stroke-width="1.3"/><rect x="4" y="5" width="8" height="6" fill="currentColor"/></svg><?= h(t('js.fit')) ?></button>
        </div>
        <p class="hint" id="modeHint"><?= h(t('js.fill_hint')) ?></p>
        <div id="addonsBox"><div class="addons" id="addons"></div></div>
      </div>

      <div class="panel" id="printPhotos">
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
            <button type="button" class="btn ghost sm" id="selectBtn" aria-pressed="false" data-testid="select"><?= h(t('js.select_many')) ?></button>
          </div>
          <div class="selbar" id="selBar" hidden>
            <span class="label" id="selCount"></span>
            <button type="button" class="btn ghost sm" id="selAll"><?= h(t('js.select_all')) ?></button>
            <button type="button" class="btn ghost sm" id="selNone"><?= h(t('js.select_none')) ?></button>
            <span class="stepper sm" role="group" aria-label="<?= h(t('js.qty_selected')) ?>"><button type="button" id="selDec" aria-label="<?= h(t('js.less')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg></button><span><?= h(t('js.qty_short')) ?></span><button type="button" id="selInc" aria-label="<?= h(t('js.more')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg></button></span>
            <button type="button" class="btn ghost sm danger-t" id="selDel"><?= h(t('js.delete_selected')) ?></button>
          </div>
          <div class="notice" id="dupNote" role="alert" hidden>
            <span id="dupText"></span>
            <span class="dup-acts"><button type="button" class="btn sm" id="dupRemove" data-testid="dup-remove"><?= h(t('js.dup_remove')) ?></button><button type="button" class="btn ghost sm" id="dupKeep"><?= h(t('js.dup_keep')) ?></button></span>
          </div>
          <p class="hint" style="margin:0 0 10px"><?= h(t('js.photos_hint')) ?></p>
          <div class="photos" id="photos"></div>
        </div>
        <p class="notice err" id="photoErr" role="alert" hidden></p>
      </div>

      <div class="panel" id="idPanel" hidden data-testid="id-panel">
        <h2 id="anh-the"><?= h(t('js.id_title')) ?></h2>
        <p class="hint" id="idDesc" style="margin:0"></p>
        <div class="idlist" id="idList"></div>
        <button type="button" class="btn ghost" id="idOpen" data-testid="id-open"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg><?= h(t('js.id_open')) ?></button>
        <p class="notice err" id="idErr" role="alert" hidden></p>
      </div>

      <div id="designPanels"></div>

    </section>

    <section id="step2" hidden>
      <div class="panel">
        <h2><?= h(t('js.cart_title')) ?></h2>
        <div class="cart" id="cart" data-testid="cart"></div>
        <div class="coupon">
          <label class="sr" for="coupon"><?= h(t('js.coupon')) ?></label>
          <input class="input mono" id="coupon" maxlength="30" autocomplete="off" autocapitalize="characters" placeholder="<?= h(t('js.coupon_ph')) ?>">
          <button type="button" class="btn ghost" id="couponBtn" data-testid="coupon-apply"><?= h(t('js.coupon_apply')) ?></button>
          <button type="button" class="icon-btn" id="couponDel" aria-label="<?= h(t('js.coupon_remove')) ?>" hidden><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>
        <p class="hint" id="couponMsg" role="status" data-testid="coupon-msg" hidden></p>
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
        <label class="field" id="fEmail">
          <span class="label"><?= h(t('js.email')) ?></span>
          <input class="input" id="email" type="email" maxlength="160" autocomplete="email" inputmode="email" data-testid="email">
          <span class="hint"><?= h(t('js.email_hint')) ?></span>
          <span class="msg" hidden></span>
        </label>
        <div class="field" id="fApp">
          <span class="label" id="appLabel"><?= h(t('js.contact_app')) ?></span>
          <div class="contact-app">
            <select class="input" id="contactApp" aria-labelledby="appLabel" data-testid="contact-app"><option value=""><?= h(t('js.app_none')) ?></option></select>
            <input class="input" id="contactId" maxlength="80" autocomplete="off" placeholder="<?= h(t('js.app_id_ph')) ?>" aria-label="<?= h(t('js.app_id')) ?>" data-testid="contact-id" disabled>
          </div>
          <span class="msg" hidden></span>
        </div>
        <div class="field" id="fNotify" hidden>
          <span class="label" id="notifyLabel"><?= h(t('js.notify_title')) ?></span>
          <div class="notify-ch" id="notifyCh" role="group" aria-labelledby="notifyLabel"></div>
          <span class="hint"><?= h(t('js.notify_hint')) ?></span>
        </div>
        <label class="field" id="fNote">
          <span class="label"><?= h(t('js.note')) ?></span>
          <textarea class="textarea" id="note" maxlength="500" placeholder="<?= h(t('js.note_ph')) ?>"></textarea>
          <span class="msg" hidden></span>
        </label>
      </div>

      <div class="panel" id="payBox" hidden>
        <h2><?= h(t('js.pay_title')) ?></h2>
        <div class="methods" role="radiogroup" aria-label="<?= h(t('js.pay_title')) ?>">
          <button type="button" class="method" id="payBank" role="radio" aria-checked="true" data-testid="pay-bank">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM18 18h3v3"/></svg>
            <b><?= h(t('js.pay_bank')) ?></b><small><?= h(t('js.pay_bank_sub')) ?></small>
          </button>
          <button type="button" class="method" id="payCash" role="radio" aria-checked="false" data-testid="pay-cash">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="1.5"/><circle cx="12" cy="12" r="2.6"/><path d="M6 9.5v5M18 9.5v5"/></svg>
            <b><?= h(t('js.pay_cash')) ?></b><small id="payCashSub"><?= h(t('js.pay_cash_sub')) ?></small>
          </button>
        </div>
        <p class="notice info cash-note" data-testid="cash-tourist"><?= h(t('js.cash_tourist')) ?></p>
        <p class="field"><span class="msg" id="errPay" hidden></span></p>
      </div>
    </section>

    <aside class="side">
      <div class="bar-bottom">
        <div class="in" id="bar">
          <div class="lines" id="barLines" hidden></div>
          <div class="sum" id="barSum">
            <span class="label" id="barCount"></span>
            <span class="hint tier" id="barHint" data-testid="tier-hint" hidden></span>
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
<?= import_map(['geometry.js', 'pricing.js', 'exif.js', 'phash.js', 'icc.js', 'faces.js', 'idgeo.js', 'idphoto.js', 'designgeo.js', 'designdraw.js', 'designs.js', 'designer.js']) ?>
<script type="module" src="<?= asset('js/order.js') ?>"></script>
