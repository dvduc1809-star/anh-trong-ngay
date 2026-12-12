/* Admin › Thiết bị in: vẽ mã QR ghép nối, chọn sẵn chuỗi ghép nối, hỏi lại trước khi thu hồi. */
(function () {
  'use strict';
  function drawQr() {
    var cv = document.getElementById('pairQr');
    if (!cv || typeof qrcode !== 'function') return;
    var q = qrcode(0, 'M');
    q.addData(cv.getAttribute('data-qr'));
    q.make();
    var n = q.getModuleCount(), quiet = 4, size = cv.width, cell = size / (n + quiet * 2);
    var ctx = cv.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, size, size);
    ctx.fillStyle = '#000';
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (q.isDark(r, c)) ctx.fillRect(Math.floor((c + quiet) * cell), Math.floor((r + quiet) * cell), Math.ceil(cell), Math.ceil(cell));
      }
    }
  }
  if (typeof qrcode === 'function') drawQr(); else window.addEventListener('load', drawQr);
  var s = document.querySelector('[data-testid="pair-string"]');
  if (s) s.addEventListener('focus', function () { s.select(); });
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-confirm]');
    if (f && !window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
  });
})();
