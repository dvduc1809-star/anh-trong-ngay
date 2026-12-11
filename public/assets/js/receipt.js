/* Biên nhận: nút In (không dùng script nội tuyến để giữ CSP chặt). */
(function () {
  var b = document.getElementById('printBtn');
  if (b) b.addEventListener('click', function () { window.print(); });
})();
