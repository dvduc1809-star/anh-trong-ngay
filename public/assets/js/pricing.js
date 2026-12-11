/*
 * Tính tiền phía trình duyệt để hiện ngay khi khách bấm — PHẢI khớp App\Pricing (server tính lại khi chốt đơn).
 * Mã giảm giá do server tính (/api/drafts/…/quote). Ca mẫu chung: tests/fixtures/pricing.json.
 */

/** Đơn giá theo bậc: bậc có số tấm tối thiểu lớn nhất mà ≤ qty. tiers = [[min, giá], …] */
export function tierPrice(base, tiers, qty) {
  let price = base, best = 0;
  for (const [min, p] of tiers || []) {
    if (qty >= min && min >= best) { best = min; price = p; }
  }
  return price;
}

/**
 * lines = [{size_id, qty, addon_ids}], catalog = {sizes: {id: {price, tiers}}, addons: {id: {price}}}
 * Trả về giá từng dòng, tạm tính, phí giao, tổng (chưa có mã giảm giá).
 */
export function quote(lines, catalog, zoneFee, freeShipFrom) {
  const qtyBySize = {};
  let qty = 0;
  for (const l of lines) { qtyBySize[l.size_id] = (qtyBySize[l.size_id] || 0) + l.qty; qty += l.qty; }
  let subtotal = 0;
  const out = lines.map((l) => {
    const s = catalog.sizes[l.size_id];
    const unit = tierPrice(s.price, s.tiers, qtyBySize[l.size_id]);
    let addonUnit = 0;
    for (const a of l.addon_ids || []) addonUnit += catalog.addons[a] ? catalog.addons[a].price : 0;
    const lineTotal = (unit + addonUnit) * l.qty;
    subtotal += lineTotal;
    return { unit, addon_unit: addonUnit, line_total: lineTotal };
  });
  let ship = 0;
  if (zoneFee !== null && zoneFee !== undefined) ship = (freeShipFrom > 0 && subtotal >= freeShipFrom) ? 0 : zoneFee;
  return { lines: out, qty, qty_by_size: qtyBySize, subtotal, ship_fee: ship, total: subtotal + ship };
}

/** Gợi ý bậc giá gần nhất: {size_id, need, price} hoặc null. */
export function nextTier(qtyBySize, sizes) {
  let best = null;
  for (const sid of Object.keys(qtyBySize)) {
    const s = sizes[sid];
    if (!s) continue;
    const q = qtyBySize[sid], now = tierPrice(s.price, s.tiers, q);
    for (const [min, p] of s.tiers || []) {
      if (min > q && p < now) {
        const need = min - q;
        if (!best || need < best.need || (need === best.need && +sid < best.size_id)) best = { size_id: +sid, need, price: p };
        break;
      }
    }
  }
  return best;
}
