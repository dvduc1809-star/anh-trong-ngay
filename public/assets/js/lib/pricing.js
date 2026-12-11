/* Tính tiền — bản JavaScript của App\Pricing (src/Pricing.php). Hai bên phải cho cùng kết quả:
   tests/fixtures/pricing.json được chạy ở cả tests/Unit/PricingTest.php và tests/js/pricing.test.mjs.
   Trình duyệt chỉ dùng để hiện giá ngay; máy chủ luôn tính lại khi báo giá và khi chốt đơn. */

export const MAX_QTY_LINE = 99;

export function unitPrice(base, tiers, qtyOfSize) {
  let unit = base, bestMin = 0;
  for (const t of tiers || []) {
    const min = t.min_qty | 0;
    if (min >= 1 && qtyOfSize >= min && min > bestMin) { bestMin = min; unit = t.unit_price | 0; }
  }
  return unit;
}

export function nextTier(base, tiers, qtyOfSize) {
  const current = unitPrice(base, tiers, qtyOfSize);
  let next = null;
  for (const t of tiers || []) {
    const min = t.min_qty | 0, u = t.unit_price | 0;
    if (min > qtyOfSize && u < current && (next === null || min < next.min_qty)) next = { need: min - qtyOfSize, unit: u, min_qty: min };
  }
  return next;
}

export function couponCovers(c, product, sizeId) {
  const p = c.products || [], s = c.size_ids || [];
  return (p.length === 0 || p.indexOf(product) !== -1) && (s.length === 0 || s.indexOf(sizeId) !== -1);
}

/**
 * @param lines [{size_id, qty, addons?}]
 * @param catalog {sizes: {id: {price, product, tiers}}, addons: {id: {price}}}
 * @param coupon null | {kind, value, max_discount, products, size_ids}
 * @param zoneFee null (nhận tại tiệm) | số
 */
export function quote(lines, catalog, coupon, zoneFee, freeShipFrom) {
  const bySize = {};
  for (const l of lines) {
    const sid = l.size_id | 0, q = l.qty;
    if (!Number.isInteger(q) || q < 0 || q > MAX_QTY_LINE || !catalog.sizes[sid]) throw new Error('line');
    bySize[sid] = (bySize[sid] || 0) + q;
  }
  const units = {};
  for (const sid of Object.keys(bySize)) {
    const s = catalog.sizes[sid];
    units[sid] = unitPrice(s.price | 0, s.tiers, bySize[sid]);
  }
  const out = [];
  let subtotal = 0, eligible = 0, qty = 0;
  for (const l of lines) {
    const sid = l.size_id | 0;
    let addonUnit = 0;
    for (const aid of [...new Set((l.addons || []).map((x) => x | 0))]) {
      if (!catalog.addons[aid]) throw new Error('addon');
      addonUnit += catalog.addons[aid].price | 0;
    }
    const total = (units[sid] + addonUnit) * l.qty;
    out.push({ unit: units[sid], addon_unit: addonUnit, total });
    subtotal += total; qty += l.qty;
    if (coupon && couponCovers(coupon, catalog.sizes[sid].product, sid)) eligible += total;
  }
  let discount = 0, waived = false;
  if (coupon) {
    if (coupon.kind === 'percent') discount = Math.floor(eligible * Math.max(0, Math.min(100, coupon.value | 0)) / 100);
    else if (coupon.kind === 'amount') discount = Math.min(coupon.value | 0, eligible);
    else if (coupon.kind === 'freeship') waived = eligible > 0;
    if ((coupon.max_discount | 0) > 0) discount = Math.min(discount, coupon.max_discount | 0);
    discount = Math.max(0, Math.min(discount, subtotal));
  }
  const after = subtotal - discount;
  let ship = 0;
  if (zoneFee !== null && zoneFee !== undefined) ship = (waived || (freeShipFrom > 0 && after >= freeShipFrom)) ? 0 : zoneFee;
  const hints = {};
  for (const sid of Object.keys(bySize)) {
    const s = catalog.sizes[sid], n = nextTier(s.price | 0, s.tiers, bySize[sid]);
    if (n) hints[sid] = n;
  }
  return {
    lines: out, qty, by_size: bySize, subtotal, eligible, discount, ship_fee: ship,
    ship_waived: waived && zoneFee !== null && zoneFee !== undefined && zoneFee > 0, total: after + ship, hints
  };
}
