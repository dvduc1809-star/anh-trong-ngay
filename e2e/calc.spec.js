// Đối chiếu phép tính phía trình duyệt (public/assets/js/calc.js) với PHP bằng cùng bộ ca mẫu.
const { test, expect } = require('@playwright/test');
const geometry = require('../tests/fixtures/geometry.json');
const pricing = require('../tests/fixtures/pricing.json');

test('calc.js khớp PHP: hình học và tính tiền', async ({ page }) => {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  const bad = await page.evaluate(({ geometry, pricing }) => {
    const G = window.ATN, out = [];
    const near = (a, b, tol) => Math.abs(a - b) <= tol;
    geometry.forEach((c) => {
      const [iw, ih] = c.img, [pw, ph] = c.paper, tag = `${iw}x${ih}/${pw}x${ph}`;
      const o = G.orient(iw, ih, pw, ph);
      if (o[0] !== c.orient[0] || o[1] !== c.orient[1]) out.push('orient ' + tag);
      const cr = G.defaultCrop(iw, ih, pw, ph);
      ['x', 'y', 'w', 'h'].forEach((k) => { if (!near(cr[k], c.crop[k], 1e-5)) out.push(`crop.${k} ${tag}: ${cr[k]} ≠ ${c.crop[k]}`); });
      if (!near(G.dpi(iw, ih, cr, pw, ph), c.dpi, 1e-3)) out.push('dpi ' + tag);
      if ((G.dpi(iw, ih, cr, pw, ph) < 150) !== c.low) out.push('low ' + tag);
    });
    pricing.cases.forEach((c, i) => {
      const r = G.compute(c.lines, pricing.catalog, c.coupon, c.zone_fee, c.free_ship_from);
      Object.keys(c.expect).forEach((k) => {
        if (JSON.stringify(r[k]) !== JSON.stringify(c.expect[k])) out.push(`pricing ca ${i} ${k}: ${JSON.stringify(r[k])} ≠ ${JSON.stringify(c.expect[k])}`);
      });
    });
    return out;
  }, { geometry, pricing });
  expect(bad).toEqual([]);
});
