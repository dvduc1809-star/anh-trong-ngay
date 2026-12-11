// Đối chiếu JavaScript với PHP bằng bộ ca dùng chung (chạy: node --test tests/js/).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { quote, unitPrice, nextTier } from '../../public/assets/js/lib/pricing.js';
import { orient, defaultCrop, adaptCrop, isLowRes } from '../../public/assets/js/lib/geometry.js';
import { dhashFromPixels, distance, fingerprint, isDuplicate, findExifDate } from '../../public/assets/js/lib/dhash.js';

const root = new URL('../fixtures/', import.meta.url);
const pricing = JSON.parse(readFileSync(new URL('pricing.json', root)));
const geometry = JSON.parse(readFileSync(new URL('geometry.json', root)));

test('tính tiền: khớp toàn bộ bộ ca tests/fixtures/pricing.json', () => {
  assert.ok(pricing.cases.length >= 15);
  for (const c of pricing.cases) {
    const q = quote(c.lines, pricing.catalog, c.coupon, c.zone, c.free);
    for (const [k, v] of Object.entries(c.expect)) {
      const got = k === 'units' ? q.lines.map((l) => l.unit) : k === 'totals' ? q.lines.map((l) => l.total) : q[k];
      assert.deepEqual(got, v, c.name + ' › ' + k);
    }
    assert.equal(q.total, q.subtotal - q.discount + q.ship_fee, c.name);
  }
});

test('tính tiền: từ chối số lượng sai, khổ / tuỳ chọn lạ', () => {
  const cat = pricing.catalog;
  assert.throws(() => quote([{ size_id: 3, qty: -1 }], cat, null, null, 0));
  assert.throws(() => quote([{ size_id: 3, qty: 100 }], cat, null, null, 0));
  assert.throws(() => quote([{ size_id: 3, qty: 1.5 }], cat, null, null, 0));
  assert.throws(() => quote([{ size_id: 77, qty: 1 }], cat, null, null, 0));
  assert.throws(() => quote([{ size_id: 3, qty: 1, addons: [9] }], cat, null, null, 0));
  const tiers = [{ min_qty: 50, unit_price: 4000 }, { min_qty: 20, unit_price: 4500 }];
  assert.equal(unitPrice(5000, tiers, 49), 4500);
  assert.equal(nextTier(5000, tiers, 50), null);
});

test('hình học: khớp bộ ca tests/fixtures/geometry.json', () => {
  for (const c of geometry.orient) assert.deepEqual(orient(c.img[0], c.img[1], c.paper[0], c.paper[1]), c.expect);
  for (const c of geometry.defaultCrop) {
    const g = defaultCrop(c.img[0], c.img[1], c.paper[0], c.paper[1]);
    for (const k of ['x', 'y', 'w', 'h']) assert.ok(Math.abs(g[k] - c.expect[k]) < 1e-4, JSON.stringify(c) + ' ' + k);
  }
  for (const c of geometry.lowRes) assert.equal(isLowRes(c.img[0], c.img[1], c.crop, c.paper[0], c.paper[1], 150), c.expect, JSON.stringify(c));
});

test('đổi khổ giữ tâm khung cắt, khung vẫn đúng tỉ lệ khổ mới và nằm trong ảnh', () => {
  const c = adaptCrop({ x: 50, y: 0, w: 50, h: 100 }, 3000, 2000, 130, 180);
  assert.ok(c.x >= 0 && c.y >= 0 && c.x + c.w <= 100.0001 && c.y + c.h <= 100.0001);
  const ratio = (c.w * 3000) / (c.h * 2000);
  assert.ok(Math.abs(ratio - 180 / 130) < 1e-9);
});

test('ảnh trùng: dấu vân tay giống nhau khi ảnh giống, khác xa khi ảnh khác', () => {
  const grad = (f) => { const d = new Uint8ClampedArray(9 * 8 * 4); for (let i = 0; i < 72; i++) { const v = f(i % 9, Math.floor(i / 9)); d.set([v, v, v, 255], i * 4); } return d; };
  const a = dhashFromPixels(grad((x) => 255 - x * 25));
  const b = dhashFromPixels(grad((x) => 250 - x * 24));
  const c = dhashFromPixels(grad((x, y) => ((x + y) % 2) * 255));
  assert.equal(a.length, 64);
  assert.equal(distance(a, b), 0);
  assert.ok(distance(a, c) > 20);
  assert.equal(distance(a, ''), 64);
  // cùng bố cục nhưng khác màu hoặc khác tỉ lệ khung → không trùng
  const tint = (f, r, g, bl) => { const d = new Uint8ClampedArray(9 * 8 * 4); for (let i = 0; i < 72; i++) { const v = f(i % 9); d.set([v * r, v * g, v * bl, 255], i * 4); } return d; };
  const base = fingerprint(tint((x) => 1 - x / 10, 200, 200, 200), 1.5);
  assert.ok(isDuplicate(base, fingerprint(tint((x) => 1 - x / 10, 205, 198, 202), 1.5)), 'ảnh chụp lại gần như y hệt');
  assert.ok(!isDuplicate(base, fingerprint(tint((x) => 1 - x / 10, 250, 120, 120), 1.5)), 'khác màu');
  assert.ok(!isDuplicate(base, fingerprint(tint((x) => 1 - x / 10, 200, 200, 200), 0.75)), 'khác tỉ lệ khung');
  assert.ok(!isDuplicate(base, null));
});

test('ngày chụp EXIF đọc từ đầu file', () => {
  const enc = (s) => new TextEncoder().encode(s);
  assert.equal(findExifDate(enc('xxExif\0\0MM2024:05:01 09:30:12\0')), '2024:05:01 09:30:12');
  assert.equal(findExifDate(enc('0000:00:00 00:00:00 2023:12:31 23:59:59')), '2023:12:31 23:59:59');
  assert.equal(findExifDate(enc('no date here')), '');
});
