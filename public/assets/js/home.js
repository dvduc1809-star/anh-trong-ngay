/* Trang chủ: "Đơn của tôi" — các đơn đã đặt trên máy này (lưu trong localStorage, không gửi đi đâu). */
(function () {
  'use strict';
  var box = document.getElementById('myOrders');
  if (!box) return;
  var list = [];
  try { list = JSON.parse(localStorage.getItem('atn_orders_v1') || '[]'); } catch (e) { list = []; }
  if (!Array.isArray(list)) return;
  list = list.filter(function (o) { return o && /^[0-9a-f]{32}$/.test(o.t) && typeof o.c === 'string'; }).slice(0, 5);
  if (!list.length) return;
  var ul = box.querySelector('ul');
  list.forEach(function (o) {
    var li = document.createElement('li'), a = document.createElement('a');
    a.href = '/don/' + o.t;
    a.textContent = o.c + (o.d ? ' · ' + o.d.split('-').reverse().join('/') : '') + (o.s ? ' · ' + o.s : '');
    li.appendChild(a);
    ul.appendChild(li);
  });
  box.hidden = false;
})();
