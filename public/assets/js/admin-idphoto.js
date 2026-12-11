/* Admin: mở lại công cụ ảnh thẻ (cùng idphoto.js với trang khách) để chủ tiệm / nhân viên sửa trước khi in (SPEC 4). */
import { openIdTool } from './idphoto.js';

const el = document.getElementById('idTool');
if (el) {
  const B = JSON.parse(el.getAttribute('data-boot'));
  const I = B.i18n || {};
  const T = (k, vars) => {
    let s = I[k] != null ? I[k] : k;
    if (vars) Object.keys(vars).forEach((v) => { s = s.split('{' + v + '}').join(vars[v]); });
    return s;
  };
  fetch(B.src, { credentials: 'same-origin' }).then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.blob(); }).then((blob) => {
    openIdTool({
      T, presets: B.presets, presetId: B.presetId, ai: B.ai, inline: el, saveLabel: T('id_save'), allowChange: false,
      source: { blob, name: 'goc.jpg' }, state: B.state,
      decode: (f) => Promise.resolve({ blob: f }),
      save: (r) => {
        const fd = new FormData();
        fd.append('processed', r.processed, 'anh-the.jpg');
        fd.append('params', JSON.stringify(r.params));
        fd.append('_csrf', B.csrf);
        return fetch(B.save, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
          .then((res) => res.json().catch(() => ({})).then((j) => {
            if (!res.ok || !j.ok) throw new Error(j.error === 'not_editable' ? 'Đơn đã có tờ đang in / đã in — không chỉnh được nữa.' : T('id_save_error'));
            window.location.href = j.back || B.back;
          }));
      },
    });
  }).catch(() => { el.innerHTML = '<p class="notice err" role="alert">Không mở được ảnh gốc (có thể đã bị xoá theo hạn lưu ảnh).</p>'; });
}
