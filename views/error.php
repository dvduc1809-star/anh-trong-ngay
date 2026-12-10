<div class="narrow err-page">
  <span class="label"><?= (int) ($status ?? 404) ?></span>
  <h1 style="font-size:32px"><?= h(($status ?? 404) === 404 ? t('err.not_found_title') : t('err.generic_title')) ?></h1>
  <p class="muted" style="margin:0"><?= h(t('err.not_found_body')) ?></p>
  <a class="btn" href="/" style="justify-self:start"><?= h(t('home.back')) ?></a>
</div>
