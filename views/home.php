<?php
use App\Settings;

$accepting = Settings::get('accepting') === '1';
$min = $sizes ? $sizes[0]['name'] : '';
$max = $sizes ? $sizes[count($sizes) - 1]['name'] : '';
$lam = null;
foreach ($addons as $a) {
    if ($a['code'] === 'laminate') {
        $lam = $a;
    }
}
$k = 34 / 297;
?>
<div class="wrap">
  <div class="home-grid">
    <section class="hero">
      <h1><?= h(t('home.title')) ?></h1>
      <p><?= h(t('home.lede')) ?></p>
      <?php if ($today): ?>
        <p class="notice <?= $today['kind'] === 'closed' ? 'err' : 'info' ?>" role="status" data-testid="today-notice"><?= h($today['kind'] === 'closed' ? t('home.closed_today') : t('home.hours_today', ['open' => $today['open'], 'close' => $today['close']])) ?><?= $today['note'] !== '' ? ' ' . h($today['note']) : '' ?></p>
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
      <?php foreach ($sizes as $s): ?>
        <div class="row">
          <span class="glyph-box"><i class="glyph" style="width:<?= max(5, round($s['w'] * $k)) ?>px;height:<?= max(7, round($s['h'] * $k)) ?>px"></i></span>
          <span class="sz"><?= h($s['name']) ?></span>
          <?php
            $cm = rtrim(rtrim(number_format($s['w'] / 10, 1, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format($s['h'] / 10, 1, '.', ''), '0'), '.');
            $note = $cm === $s['name'] ? '' : $cm . ' cm';
            $tierText = implode(' · ', array_map(fn ($tr) => t('home.tier', ['n' => $tr['min_qty'], 'p' => num($tr['unit_price'])]), $s['tiers']));
          ?>
          <span class="note"><?= h($note) ?><?php if ($tierText !== ''): ?><small class="tier" data-testid="tier"><?= h($tierText) ?></small><?php endif; ?></span>
          <span class="pr"><?= num($s['price']) ?></span>
        </div>
      <?php endforeach; ?>
      <?php if ($lam): ?><div class="lam"><span><?= h(t('home.laminate')) ?></span><b>+<?= num($lam['price']) ?></b></div><?php endif; ?>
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

      <section class="section my-orders" id="myOrders" hidden data-testid="my-orders">
        <h2 style="font-size:20px"><?= h(t('home.my_orders')) ?></h2>
        <ul></ul>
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
