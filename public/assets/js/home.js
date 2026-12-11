/* Trang chủ: "Đơn của tôi" — các đơn đã mở trên thiết bị này (lưu trong localStorage bởi trang theo dõi đơn) */
(function () {
  'use strict';
  var box = document.getElementById('don-cua-toi'), list = document.getElementById('myOrders');
  if (!box || !list) return;
  var labels = {};
  try { labels = JSON.parse(box.getAttribute('data-labels') || '{}'); } catch (e) {}
  var items = [];
  try { items = JSON.parse(localStorage.getItem('atn_orders') || '[]'); } catch (e) { return; }
  if (!Array.isArray(items) || !items.length) return;
  items = items.filter(function (x) { return x && /^[0-9a-f]{32}$/.test(x.t); }).slice(0, 5);
  var keep = [];
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function render() {
    if (!keep.length) { box.hidden = true; return; }
    box.hidden = false;
    list.innerHTML = keep.map(function (x) {
      return '<a class="myorder" href="/don/' + x.t + '"><b class="mono">' + esc(x.c || '') + '</b><span>' + esc(labels[x.s] || '') + '</span></a>';
    }).join('');
  }
  var pending = items.length;
  items.forEach(function (x) {
    fetch('/api/orders/' + x.t, { headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.status === 404 ? { gone: true } : r.json(); })
      .then(function (j) {
        if (j.gone) {
          try {
            var all = JSON.parse(localStorage.getItem('atn_orders') || '[]').filter(function (y) { return y.t !== x.t; });
            localStorage.setItem('atn_orders', JSON.stringify(all));
          } catch (e) {}
          return;
        }
        if (j.ok) keep.push({ t: x.t, c: j.code || x.c, s: j.status, at: x.at });
      })
      .catch(function () { keep.push({ t: x.t, c: x.c, s: '', at: x.at }); })
      .then(function () {
        pending--;
        if (!pending) { keep.sort(function (a, b) { return (b.at || 0) - (a.at || 0); }); render(); }
      });
  });
})();
