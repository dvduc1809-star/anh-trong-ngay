// So khớp công thức JavaScript với PHP qua bộ ca mẫu chung (không cần trình duyệt).
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
async function load(mod) {
  const src = fs.readFileSync(path.join(ROOT, 'public/assets/js', mod), 'utf8');
  return import('data:text/javascript;base64,' + Buffer.from(src).toString('base64'));
}
const fixture = (f) => JSON.parse(fs.readFileSync(path.join(ROOT, 'tests/fixtures', f), 'utf8'));

test.beforeEach(({}, info) => { test.skip(info.project.name !== 'desktop-1366', 'chỉ chạy một lần'); });

test('geometry.js khớp App\\Images (tests/fixtures/geometry.json)', async () => {
  const g = await load('geometry.js');
  const fx = fixture('geometry.json');
  expect(fx.cases.length).toBeGreaterThan(40);
  for (const c of fx.cases) {
    const [iw, ih] = c.img, [pw, ph] = c.paper;
    expect(g.orient(iw, ih, pw, ph), `${iw}×${ih} → ${pw}×${ph}`).toEqual(c.orient);
    const crop = g.defaultCrop(iw, ih, pw, ph);
    for (const k of ['x', 'y', 'w', 'h']) expect(Math.abs(crop[k] - c.crop[k])).toBeLessThan(1e-5);
    expect(g.isLowRes(iw, ih, crop, pw, ph, 150)).toBe(c.low);
  }
});

test('pricing.js khớp App\\Pricing (tests/fixtures/pricing.json)', async () => {
  const p = await load('pricing.js');
  const fx = fixture('pricing.json');
  for (const c of fx.cases) {
    const q = p.quote(c.lines, fx.catalog, c.zoneFee, c.freeShipFrom);
    expect([q.subtotal, q.ship_fee, q.total], c.name).toEqual([c.expect.subtotal, c.expect.ship_fee, c.expect.total]);
    expect(q.lines.map((l) => l.unit), c.name).toEqual(c.expect.units);
    expect(p.nextTier(q.qty_by_size, fx.catalog.sizes), c.name + ' (gợi ý)').toEqual(c.expect.hint);
  }
});

test('adaptCrop giữ tâm khung và đúng tỉ lệ khổ mới', async () => {
  const g = await load('geometry.js');
  const c = g.adaptCrop({ x: 10, y: 0, w: 60, h: 100 }, 3000, 2000, 100, 150);
  const ratio = (c.w * 3000) / (c.h * 2000);
  expect(Math.abs(ratio - 1.5)).toBeLessThan(1e-9);
  expect(Math.abs(c.x + c.w / 2 - 40)).toBeLessThan(1e-9);
});

test('geometry.js: dòng có chỉnh ảnh + cắt thông minh khớp App\\Images::lineGeometry', async () => {
  const g = await load('geometry.js');
  const fx = fixture('geometry.json');
  expect(fx.lines.length).toBeGreaterThan(150);
  for (const c of fx.lines) {
    const r = g.lineGeometry(c.img[0], c.img[1], c.faces, c.paper[0], c.paper[1], c.params, c.fit, c.crop_in, true, 150);
    const msg = JSON.stringify([c.img, c.paper, c.params, c.fit]);
    expect([r.rw, r.rh, r.pw, r.ph], msg).toEqual([c.out.rw, c.out.rh, c.out.pw, c.out.ph]);
    for (const k of ['x', 'y', 'w', 'h']) expect(Math.abs(r.crop[k] - c.out.crop[k]), msg + ' ' + k).toBeLessThan(1e-5);
    expect(r.low, msg).toBe(c.out.low);
  }
});

test('icc.js nhận ra hồ sơ Display P3 trong ảnh mẫu, ảnh thường coi là sRGB', async () => {
  const icc = await load('icc.js');
  const p3 = fs.readFileSync(path.join(ROOT, 'tests/fixtures/color/p3.jpg'));
  const info = icc.readProfile(new Uint8Array(p3));
  expect(info.name).toBe('Display P3');
  expect(icc.isSrgb(info)).toBe(false);
  const plain = fs.readFileSync(path.join(ROOT, 'tests/fixtures/faces/astronaut.jpg'));
  expect(icc.isSrgb(icc.readProfile(new Uint8Array(plain)))).toBe(true);
});

test('idgeo.js (ảnh thẻ) khớp App\\IdPhoto (tests/fixtures/geometry.json, khoá id_photo)', async () => {
  const g = await load('idgeo.js');
  const fx = fixture('geometry.json');
  expect(fx.id_photo.length).toBeGreaterThan(30);
  const close = (a, b, msg) => {
    Object.keys(b).forEach((k) => {
      if (Array.isArray(b[k])) b[k].forEach((v, i) => expect(Math.abs(a[k][i] - v), msg + ' ' + k + i).toBeLessThan(1e-6));
      else expect(Math.abs(a[k] - b[k]), msg + ' ' + k).toBeLessThan(1e-6);
    });
  };
  for (const c of fx.id_photo) {
    const [iw, ih] = c.img, p = c.preset, msg = JSON.stringify([c.img, p.w, p.h]);
    const t = g.autoLayout(iw, ih, c.pts, p);
    close(t, c.out.auto, msg + ' auto');
    close(g.defaultTransform(iw, ih, p), c.out.default, msg + ' default');
    close(g.guides(p), c.out.guides, msg + ' guides');
    expect(g.outPx(p)).toEqual(c.out.px);
    close(g.measure(t, iw, ih, c.pts, p), c.out.measure, msg + ' measure');
    expect(g.geometryChecks(t, iw, ih, c.pts, p), msg).toEqual(c.out.checks);
    close(g.measure(c.out.moved, iw, ih, c.pts, p), c.out.moved_measure, msg + ' moved');
    expect(g.geometryChecks(c.out.moved, iw, ih, c.pts, p), msg).toEqual(c.out.moved_checks);
    const corner = g.fromOutput(c.out.moved, iw, ih, p, [0, 0]);
    expect(Math.abs(corner[0] - c.out.corner[0]) + Math.abs(corner[1] - c.out.corner[1]), msg + ' corner').toBeLessThan(2e-6);
    expect(Math.abs(g.dpi(t, ih, p) - c.out.dpi), msg + ' dpi').toBeLessThan(1e-3);
  }
});
