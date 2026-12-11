/* Ảnh Trong Ngày — phép tính dùng chung phía trình duyệt. Nguồn chuẩn ở PHP (App\Images, App\Pricing);
 * hai bên được đối chiếu bằng cùng bộ ca mẫu tests/fixtures/geometry.json và tests/fixtures/pricing.json. */
(function (root) {
  'use strict';

  /* Giấy xoay theo chiều ảnh: ảnh ngang in trên giấy nằm ngang. Khớp Images::orientPaper. */
  function orient(iw, ih, pw, ph) {
    var a = Math.min(pw, ph), b = Math.max(pw, ph);
    return iw > ih ? [b, a] : [a, b];
  }

  /* Khung cắt mặc định (%) để ảnh phủ kín giấy, đặt giữa. Khớp Images::defaultCrop. */
  function defaultCrop(iw, ih, pw, ph) {
    var p = orient(iw, ih, pw, ph), pr = p[0] / p[1], ir = iw / ih;
    if (ir > pr) { var w = pr / ir * 100; return { x: (100 - w) / 2, y: 0, w: w, h: 100 }; }
    var h = ir / pr * 100; return { x: 0, y: (100 - h) / 2, w: 100, h: h };
  }

  /* Đổi khổ giấy: giữ tâm và độ rộng khung cũ, chỉnh theo tỉ lệ mới, không vượt ra ngoài ảnh. */
  function adaptCrop(c, iw, ih, pw, ph) {
    if (!c) return null;
    var p = orient(iw, ih, pw, ph), ratio = p[0] / p[1];
    var cx = (c.x + c.w / 2) / 100 * iw, cy = (c.y + c.h / 2) / 100 * ih;
    var wpx = c.w / 100 * iw, hpx = wpx / ratio;
    if (hpx > ih) { hpx = ih; wpx = hpx * ratio; }
    if (wpx > iw) { wpx = iw; hpx = wpx / ratio; }
    var x = Math.min(Math.max(cx - wpx / 2, 0), iw - wpx), y = Math.min(Math.max(cy - hpx / 2, 0), ih - hpx);
    return { x: x / iw * 100, y: y / ih * 100, w: wpx / iw * 100, h: hpx / ih * 100 };
  }

  /* DPI thực của khung cắt khi in ở khổ giấy. Khớp Images::isLowRes (ngưỡng so ở nơi gọi). */
  function dpi(iw, ih, c, pw, ph) {
    var o = orient(iw, ih, pw, ph);
    return Math.min((iw * c.w / 100) / (o[0] / 25.4), (ih * c.h / 100) / (o[1] / 25.4));
  }

  /* Đơn giá theo bậc. Khớp Pricing::unitFor. */
  function unitFor(base, tiers, qty) {
    var unit = base, best = 0;
    (tiers || []).forEach(function (t) { if (t.min <= qty && t.min > best) { best = t.min; unit = t.price; } });
    return unit;
  }

  function nextTier(base, tiers, qty) {
    var now = unitFor(base, tiers, qty), best = null;
    (tiers || []).forEach(function (t) { if (t.min > qty && t.price < now && (!best || t.min < best.min)) best = t; });
    return best ? { more: best.min - qty, price: best.price } : null;
  }

  function covers(c, sizeId, type) {
    return (!c.types || !c.types.length || c.types.indexOf(type) !== -1) && (!c.sizes || !c.sizes.length || c.sizes.indexOf(sizeId) !== -1);
  }

  /* Tính tiền đơn nhiều dòng. Khớp Pricing::compute (cùng thứ tự: tạm tính → giảm → ngưỡng miễn phí giao → phí giao).
   * lines: [{size_id, qty, addons:[id], type}], catalog: {sizes:{id:{price,tiers,type}}, addons:{id:{price}}} */
  function compute(lines, catalog, coupon, zoneFee, freeShipFrom) {
    var bySize = {}, order = [];
    lines.forEach(function (l) {
      if (!(l.size_id in bySize)) { bySize[l.size_id] = 0; order.push(l.size_id); }
      bySize[l.size_id] += l.qty;
    });
    var out = [], sub = 0, eligible = 0;
    lines.forEach(function (l) {
      var s = catalog.sizes[l.size_id], unit = unitFor(s.price, s.tiers, bySize[l.size_id]), add = 0, seen = {};
      (l.addons || []).forEach(function (id) { if (!seen[id] && catalog.addons[id]) { seen[id] = 1; add += catalog.addons[id].price; } });
      var total = (unit + add) * l.qty;
      out.push({ unit: unit, addon_unit: add, qty: l.qty, total: total });
      sub += total;
      if (coupon && covers(coupon, l.size_id, l.type || s.type || 'print')) eligible += total;
    });
    var disc = 0, cap = 0, freeShip = false;
    if (coupon) {
      var v = Math.max(0, coupon.value || 0);
      cap = coupon.max_discount || 0;
      if (coupon.kind === 'percent') disc = Math.floor(eligible * Math.min(100, v) / 100);
      else if (coupon.kind === 'amount') disc = Math.min(v, eligible);
      else if (coupon.kind === 'free_ship') freeShip = eligible > 0;
      if (cap > 0) disc = Math.min(disc, cap);
      disc = Math.min(disc, sub);
    }
    var after = sub - disc, ship = 0, shipDisc = 0;
    if (zoneFee != null) {
      ship = (freeShipFrom > 0 && after >= freeShipFrom) ? 0 : zoneFee;
      if (freeShip && ship > 0) { shipDisc = cap > 0 ? Math.min(ship, cap) : ship; ship -= shipDisc; }
    }
    var qty = 0; order.forEach(function (id) { qty += bySize[id]; });
    return { lines: out, qty: qty, qty_by_size: bySize, order: order, subtotal: sub, eligible: eligible, discount: disc,
      ship_fee: ship, ship_discount: shipDisc, total: after + ship };
  }

  root.ATN = { orient: orient, defaultCrop: defaultCrop, adaptCrop: adaptCrop, dpi: dpi, unitFor: unitFor, nextTier: nextTier, compute: compute };
})(window);
