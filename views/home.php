<?php
use App\Catalog;
use App\Settings;

$accepting = Settings::get('accepting') === '1' && ($sizes !== [] || $idPresets !== [] || $designs !== []);
$min = $sizes ? Catalog::name($sizes[0]) : '';
$max = $sizes ? Catalog::name($sizes[count($sizes) - 1]) : '';
$k = 34 / 297;
?>
<div class="wrap">
  <div class="home-grid">
    <section class="hero">
      <h1><?= h(t('home.title')) ?></h1>
      <p><?= h(t('home.lede')) ?></p>
      <?php if ($notice): ?>
        <p class="notice<?= $notice['closed'] ? ' err' : '' ?>" role="status" data-testid="day-notice"><?= h($notice['closed'] ? t('home.closed_today') : t('home.hours_today', ['open' => $notice['open'], 'close' => $notice['close']])) ?><?= $notice['note'] ? ' · ' . h($notice['note']) : '' ?></p>
      <?php endif; ?>
      <div class="cta">
        <?php if ($accepting): ?>
          <a class="btn block split" href="/dat-in" data-testid="cta"><?= h(t('home.cta')) ?>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          <span class="sub"><?= h(t('home.cta_sub')) ?></span>
        <?php else: ?>
          <p class="notice" role="status"><?= h(t('home.paused')) ?></p>
        <?php endif; ?>
      </div>
    </section>
    <figure class="proof" aria-hidden="true">
      <svg viewBox="0 0 350 268">
        <text x="55" y="31" font-family="JetBrains Mono, monospace" font-size="10.5" fill="oklch(48% 0.018 258)">IMG_2048.HEIC · 4032×3024</text>
        <rect x="270" y="16" width="66" height="22" rx="6" fill="oklch(96% 0.03 158)"/>
        <text x="303" y="31" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10.5" font-weight="600" fill="oklch(52% 0.13 158)">300 DPI ✓</text>
        <g transform="translate(55 50)">
          <rect width="240" height="160" fill="#DDE8F1"/>
          <circle cx="182" cy="46" r="14" fill="#F4E4C6"/>
          <path d="M0 98 Q30 74 62 86 Q94 62 134 91 V101 H0Z" fill="#9FB4C7"/>
          <path d="M147 96 Q181 77 213 88 Q229 83 240 90 V101 H147Z" fill="#B7C7D5"/>
          <rect y="94" width="240" height="66" fill="#2E5B83"/>
          <path d="M16 112h48M112 109h72M48 125h56M152 122h64" stroke="#6F93B3" stroke-width="1.2"/>
          <path d="M94 113h22l-4 6h-14z M105 113V101l8 10z" fill="#F2EEE6"/>
          <path d="M0 138 Q96 125 240 141 V160 H0Z" fill="#E9D8BA"/>
        </g>
        <g stroke="oklch(20% 0.02 262)" fill="none">
          <path d="M45 48V40h8M297 40h8v8M45 212v8h8M297 220h8v-8"/>
        </g>
        <g stroke="oklch(83% 0.012 258)"><path d="M55 234h92M203 234h92M312 50v62M312 148v62"/></g>
        <text x="175" y="238" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10.5" fill="oklch(48% 0.018 258)">15 cm</text>
        <text x="316" y="134" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="10.5" fill="oklch(48% 0.018 258)" transform="rotate(90 316 130)">10 cm</text>
      </svg>
    </figure>
  </div>

  <div class="specs">
    <div><span class="label"><?= h(t('spec.ink')) ?></span><b><?= h(t('spec.ink_v')) ?></b></div>
    <div><span class="label"><?= h(t('spec.paper')) ?></span><b><?= h(t('spec.paper_v', ['min' => $min, 'max' => $max])) ?></b></div>
    <div><span class="label"><?= h(t('spec.ready')) ?></span><b><?= h(t('spec.ready_v')) ?></b></div>
  </div>

  <div class="cols">
    <section class="section prices" id="bang-gia">
      <div class="section-head"><h2><?= h(t('home.prices')) ?></h2><span class="label"><?= h(t('home.per_print')) ?></span></div>
      <?php if ($printDesc !== ''): ?><p class="home-desc"><?= h($printDesc) ?></p><?php endif; ?>
      <?php foreach ($sizes as $s): $nm = Catalog::name($s); ?>
        <div class="row">
          <span class="glyph-box"><i class="glyph" style="width:<?= max(5, round($s['w_mm'] * $k)) ?>px;height:<?= max(7, round($s['h_mm'] * $k)) ?>px"></i></span>
          <span class="sz"><?= h($nm) ?></span>
          <?php $cm = rtrim(rtrim(number_format($s['w_mm'] / 10, 1, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format($s['h_mm'] / 10, 1, '.', ''), '0'), '.'); ?>
          <span class="note"><?= $cm === $nm ? '' : h($cm . ' cm') ?><?php foreach ($s['tiers'] as [$tq, $tp]): ?><br><?= h(t('home.tier', ['n' => $tq, 'p' => num($tp)])) ?><?php endforeach; ?></span>
          <span class="pr"><?= num($s['price']) ?></span>
        </div>
      <?php endforeach; ?>
      <?php if ($laminate): ?><div class="lam"><span><?= h(Catalog::name($laminate)) ?></span><b>+<?= num($laminate['price']) ?></b></div><?php endif; ?>
      <?php if ($idPresets): ?>
        <div class="section-head" id="anh-the" style="margin-top:28px"><h2><?= h(t('home.id_prices')) ?></h2><span class="label"><?= h(t('home.per_set')) ?></span></div>
        <div class="id-preset-rows" data-testid="home-id">
          <?php foreach ($idPresets as $p): ?>
            <div class="row">
              <span class="glyph-box"><i class="glyph" style="width:<?= max(5, round($p['w'] * $k * 2)) ?>px;height:<?= max(7, round($p['h'] * $k * 2)) ?>px"></i></span>
              <span class="sz"><?= h($p['name']) ?></span>
              <span class="note"><?= h(t('home.id_set_info', ['w' => $p['w'], 'h' => $p['h'], 'n' => $p['per_set']])) ?></span>
              <span class="pr"><?= num($p['price']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if ($accepting): ?><p style="margin:14px 0 0"><a class="btn ghost" href="/dat-in#anh-the" data-testid="home-id-cta"><?= h(t('home.id_cta')) ?></a></p><?php endif; ?>
      <?php endif; ?>
      <?php if ($designs): ?>
        <div class="section-head" id="san-pham-khac" style="margin-top:28px"><h2><?= h(t('home.d_title')) ?></h2><span class="label"><?= h(t('home.per_print')) ?></span></div>
        <div class="id-preset-rows drows" data-testid="home-designs">
          <?php foreach ($designs as $d): $min = min(array_column($d['sizes'], 'price')); ?>
            <div class="row">
              <span class="sz"><?= h($d['name']) ?></span>
              <span class="note"><?= h(implode(' · ', array_column($d['sizes'], 'name'))) ?></span>
              <span class="pr"><?= h(t('home.d_from', ['p' => num($min)])) ?></span>
              <?php if ($accepting): ?><a class="btn ghost sm" href="/dat-in#<?= h($d['code']) ?>" data-testid="home-design-<?= h($d['code']) ?>"><?= h(t('home.d_make')) ?></a><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <div>
      <section class="section">
        <h2 style="font-size:24px"><?= h(t('home.flow')) ?></h2>
        <div class="flow">
          <div><i></i><b>16:05</b><span><?= h(t('home.flow1')) ?></span></div>
          <div><i></i><b>16:08</b><span><?= h(t('home.flow2')) ?></span></div>
          <div><i></i><b>18:00</b><span><?= h(t('home.flow3')) ?></span></div>
        </div>
      </section>

      <section class="section" id="don-cua-toi" hidden data-labels="<?= json_attr($statusLabels) ?>">
        <span class="label"><?= h(t('home.my_orders')) ?></span>
        <div class="myorders" id="myOrders"></div>
      </section>

      <section class="section" id="tra-cuu">
        <form class="lookup" method="post" action="/tra-cuu" data-testid="lookup">
          <span class="label"><?= h(t('home.lookup')) ?></span>
          <?php if ($lookupError === 'fail'): ?><p class="notice err" role="alert"><?= h(t('home.lookup_fail')) ?></p><?php endif; ?>
          <?php if ($lookupError === 'limit'): ?><p class="notice err" role="alert"><?= h(t('home.lookup_limit')) ?></p><?php endif; ?>
          <div class="row2">
            <label class="field"><span class="sr"><?= h(t('home.lookup_phone')) ?></span><input class="input mono" name="phone" inputmode="tel" autocomplete="tel" placeholder="<?= h(t('home.lookup_phone')) ?>" required></label>
            <label class="field"><span class="sr"><?= h(t('home.lookup_code')) ?></span><input class="input mono" name="code" autocapitalize="characters" placeholder="<?= h(t('home.lookup_code')) ?>" required></label>
            <button class="btn ghost" type="submit"><?= h(t('home.lookup_btn')) ?></button>
          </div>
        </form>
      </section>
    </div>
  </div>
</div>
<script src="<?= asset('js/home.js') ?>" defer></script>
