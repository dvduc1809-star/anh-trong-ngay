/*
 * Công cụ ảnh thẻ (SPEC 4) — dùng chung cho trang đặt in (khách) và admin (chủ tiệm mở lại để sửa trước khi in).
 *  1. Khách chọn mẫu, chụp hoặc chọn ảnh.
 *  2. MediaPipe Face Landmarker tìm khuôn mặt + điểm mốc → tự xoay cho mắt nằm ngang, co và đặt đầu theo thông số mẫu
 *     (hình học ở idgeo.js, khớp App\IdPhoto). Hiện vạch hướng dẫn đỉnh đầu, cằm, trục giữa.
 *  3. MediaPipe Image Segmenter (model selfie) tách người → thay nền bằng màu đã chọn, làm mềm mép tóc.
 *     Khách kéo / phóng / xoay / chỉnh độ mềm mép bằng tay được.
 *  4. Kiểm tra tự động (chỉ cảnh báo): không thấy mặt, nhiều mặt, mặt nghiêng, ảnh tối, thiếu độ phân giải, đầu to/nhỏ, sai vị trí.
 *  5. Trả về ảnh gốc (đã mã hoá lại) + ảnh đã xử lý đúng điểm ảnh 300 DPI + tham số để tải lên.
 * Model chỉ tải khi mở công cụ (có tiến trình); máy không chạy được hoặc thiếu model thì chuyển sang chỉnh tay.
 */
import { autoLayout, defaultTransform, fromOutput, geometryChecks, outPx, guides } from './idgeo.js';
import { quiet } from './faces.js';

const BASE = '/assets/vendor/mediapipe';
const ANALYSE_EDGE = 1024;
const AI_TIMEOUT = 90000;
const CLIENT_CHECKS = ['no_face', 'multi_face', 'tilted', 'dark', 'no_bg'];
const ORDER = ['no_face', 'multi_face', 'tilted', 'dark', 'low_res', 'head_size', 'head_position', 'no_bg'];

/* ---------------- tải model (một lần mỗi trang) ---------------- */
let visionP = null;
const models = {};
function vision() {
  if (!visionP) {
    visionP = import(BASE + '/vision_bundle.mjs').then((mp) => quiet(() => mp.FilesetResolver.forVisionTasks(BASE + '/wasm')).then((fs) => ({ mp, fs })));
    visionP.catch(() => { visionP = null; });
  }
  return visionP;
}
function fetchBytes(url, onProgress) {
  return fetch(url, { credentials: 'same-origin' }).then((r) => {
    if (!r.ok) throw new Error('model ' + r.status);
    const total = +r.headers.get('Content-Length') || 0;
    if (!r.body || !r.body.getReader) return r.arrayBuffer().then((b) => { onProgress(1, 1); return new Uint8Array(b); });
    const reader = r.body.getReader(), parts = [];
    let got = 0;
    const pump = () => reader.read().then(({ done, value }) => {
      if (done) {
        const out = new Uint8Array(got);
        let o = 0;
        parts.forEach((p) => { out.set(p, o); o += p.length; });
        onProgress(got, got);
        return out;
      }
      parts.push(value); got += value.length;
      onProgress(got, Math.max(total, got));
      return pump();
    });
    return pump();
  });
}
function task(name, file, create, onProgress) {
  if (!models[name]) {
    models[name] = Promise.all([vision(), fetchBytes(BASE + '/' + file, onProgress)])
      .then(([v, bytes]) => quiet(() => create(v.mp, v.fs, bytes)));
    models[name].catch(() => { delete models[name]; });
  } else onProgress(1, 1);
  return models[name];
}
const landmarker = (onProgress) => task('lm', 'face_landmarker.task', (mp, fs, bytes) => mp.FaceLandmarker.createFromOptions(fs, {
  baseOptions: { modelAssetBuffer: bytes, delegate: 'CPU' }, runningMode: 'IMAGE', numFaces: 3,
}), onProgress);
const segmenter = (onProgress) => task('seg', 'selfie_segmenter.tflite', (mp, fs, bytes) => mp.ImageSegmenter.createFromOptions(fs, {
  baseOptions: { modelAssetBuffer: bytes, delegate: 'CPU' }, runningMode: 'IMAGE', outputConfidenceMasks: true, outputCategoryMask: false,
}), onProgress);
const timeout = (p, ms) => Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error('timeout')), ms))]);

/* ---------------- phân tích ảnh ---------------- */
const avg = (lm, ids) => {
  let x = 0, y = 0;
  ids.forEach((i) => { x += lm[i].x; y += lm[i].y; });
  return [x / ids.length, y / ids.length];
};
/** Mặt lớn nhất + điểm mốc (tỉ lệ ảnh): hai mắt (trái/phải theo ảnh), cằm (152), trán (10), mũi (1). */
function facePoints(list) {
  let best = null, area = -1;
  list.forEach((lm) => {
    let x0 = 1, y0 = 1, x1 = 0, y1 = 0;
    lm.forEach((p) => { x0 = Math.min(x0, p.x); y0 = Math.min(y0, p.y); x1 = Math.max(x1, p.x); y1 = Math.max(y1, p.y); });
    const a = (x1 - x0) * (y1 - y0);
    if (a > area) { area = a; best = { lm, box: [x0, y0, x1 - x0, y1 - y0] }; }
  });
  if (!best || best.lm.length < 400) return null;
  const lm = best.lm, a = avg(lm, [33, 133]), b = avg(lm, [362, 263]);
  return { eyeL: a[0] <= b[0] ? a : b, eyeR: a[0] <= b[0] ? b : a, chin: [lm[152].x, lm[152].y], forehead: [lm[10].x, lm[10].y], nose: [lm[1].x, lm[1].y], box: best.box };
}
/** Đỉnh đầu: đi từ trán theo hướng cằm → trán cho tới khi ra khỏi vùng người (có mặt nạ), không thì ước lượng theo tỉ lệ mặt. */
function crownOf(f, mask, mw, mh, iw, ih) {
  const fx = f.forehead[0] * iw, fy = f.forehead[1] * ih, cx = f.chin[0] * iw, cy = f.chin[1] * ih;
  const len = Math.hypot(fx - cx, fy - cy) || 1, dx = (fx - cx) / len, dy = (fy - cy) / len;
  let dist = 0.28 * len;
  if (mask) {
    const sx = mw / iw, sy = mh / ih;
    let out = 0;
    dist = -1;
    for (let d = 0; d <= 0.75 * len; d += 1) {
      const x = Math.round((fx + dx * d) * sx), y = Math.round((fy + dy * d) * sy);
      const v = x < 0 || y < 0 || x >= mw || y >= mh ? 0 : mask[y * mw + x];
      out = v < 0.5 ? out + 1 : 0;
      if (out >= 3) { dist = d - 2; break; }
    }
    if (dist < 0) dist = 0.75 * len;
    dist = Math.max(0.12 * len, dist);
  }
  return [(fx + dx * dist) / iw, (fy + dy * dist) / ih];
}
function meanLuma(canvas, box) {
  const w = canvas.width, h = canvas.height;
  const x = Math.max(0, Math.floor(box[0] * w)), y = Math.max(0, Math.floor(box[1] * h));
  const bw = Math.max(1, Math.min(w - x, Math.floor(box[2] * w))), bh = Math.max(1, Math.min(h - y, Math.floor(box[3] * h)));
  const d = canvas.getContext('2d').getImageData(x, y, bw, bh).data;
  let s = 0;
  for (let i = 0; i < d.length; i += 16) s += 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
  return s / Math.max(1, d.length / 16);
}
/** Làm mờ hộp hai lần (gần Gauss) trên mặt nạ nhỏ — mép tóc mềm hơn. */
function boxBlur(src, w, h, r) {
  if (r < 1) return src;
  const tmp = new Float32Array(src.length), out = new Float32Array(src.length);
  const pass = (a, b, horiz) => {
    const n = horiz ? w : h, m = horiz ? h : w, k = 1 / (2 * r + 1);
    for (let j = 0; j < m; j++) {
      const at = (i) => (horiz ? j * w + Math.min(n - 1, Math.max(0, i)) : Math.min(n - 1, Math.max(0, i)) * w + j);
      let acc = 0;
      for (let i = -r; i <= r; i++) acc += a[at(i)];
      for (let i = 0; i < n; i++) {
        b[horiz ? j * w + i : i * w + j] = acc * k;
        acc += a[at(i + r + 1)] - a[at(i - r)];
      }
    }
  };
  pass(src, tmp, true); pass(tmp, out, false);
  pass(out, tmp, true); pass(tmp, out, false);
  return out;
}
function maskCanvas(mask, w, h, feather) {
  const m = boxBlur(mask, w, h, Math.round(feather));
  const c = document.createElement('canvas');
  c.width = w; c.height = h;
  const ctx = c.getContext('2d'), img = ctx.createImageData(w, h), d = img.data;
  for (let i = 0; i < m.length; i++) {
    const a = Math.min(1, Math.max(0, (m[i] - 0.3) / 0.4));
    d[i * 4] = d[i * 4 + 1] = d[i * 4 + 2] = 255;
    d[i * 4 + 3] = Math.round(a * 255);
  }
  ctx.putImageData(img, 0, 0);
  return c;
}

/* ---------------- giao diện ---------------- */
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const num = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
const vnd = (n) => num(n) + ' ₫';
const X = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
const ic = (d) => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="' + d + '"/></svg>';
const ICON = {
  minus: ic('M5 12h14'), plus: ic('M5 12h14M12 5v14'), rotL: ic('M4 4v6h6M5.6 15a8 8 0 1 0 1.9-8.3L4 10'), rotR: ic('M20 4v6h-6M18.4 15a8 8 0 1 1-1.9-8.3L20 10'),
  cam: ic('M4 8h3l2-3h6l2 3h3v11H4zM12 17a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z'), img: ic('M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M15 9.5a1 1 0 1 0 0-.01'),
};

/**
 * Mở công cụ.
 * @param {object} o
 *  T(key, vars) — chuỗi giao diện (khoá js.* bỏ tiền tố); presets — mẫu (IdPhoto::forClient); presetId; ai {landmarks, segment};
 *  decode(file) → Promise<{blob, w, h}> ảnh gốc đã mã hoá lại (JPEG ≤ cạnh tối đa); source: {blob, name} ảnh gốc khi chỉnh lại;
 *  state: {preset, bg, mode, t, pts, feather} tham số đã lưu; save(result) → Promise; inline: phần tử để gắn (admin), mặc định hộp thoại;
 *  saveLabel: chữ nút lưu; allowChange: false để ẩn nút "Đổi ảnh" (admin chỉ chỉnh ảnh khách đã gửi); onClose().
 */
export function openIdTool(o) {
  const T = o.T;
  const presets = o.presets || [];
  const ai = o.ai || {};
  let P = presets.find((p) => p.id === (o.presetId || (o.state && o.state.preset))) || presets[0];
  const S = {
    screen: 'pick', src: null, srcBlob: null, name: 'anh-the.jpg', iw: 0, ih: 0, analysis: null,
    face: null, faces: 0, pts: null, mask: null, mw: 0, mh: 0, mcan: null, segOk: false, clientChecks: [],
    t: null, bg: P ? P.bgs[0] : '#ffffff', feather: 3, mode: 'manual', busy: false, status: '', statusKind: 'info', error: '',
  };

  /* --- khung (hộp thoại hoặc gắn sẵn) --- */
  const root = document.createElement('div');
  let trigger = document.activeElement;
  if (o.inline) {
    root.className = 'idtool inline';
    o.inline.innerHTML = '';
    o.inline.appendChild(root);
  } else {
    root.className = 'modal';
    root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-label', T('id_title'));
    document.body.appendChild(root);
    document.body.style.overflow = 'hidden';
  }
  const box = document.createElement('div');
  box.className = o.inline ? 'idtool-box' : 'box idtool';
  root.appendChild(box);
  const onKey = (e) => {
    if (o.inline) return;
    if (e.key === 'Escape' && !S.busy) close();
    if (e.key === 'Tab') {
      const f = box.querySelectorAll('button:not([disabled]), select, input:not([type=file]), [tabindex="0"]');
      if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    }
  };
  document.addEventListener('keydown', onKey);
  function close() {
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('resize', fitStage);
    if (o.inline) root.remove();
    else { document.body.style.overflow = ''; root.remove(); }
    if (S.src && S.src.close) S.src.close();
    if (o.onClose) o.onClose();
    if (trigger && trigger.isConnected && trigger.focus) trigger.focus();
  }
  if (!o.inline) root.addEventListener('click', (e) => { if (e.target === root && !S.busy) close(); });

  const head = () => '<div class="modal-head"><h2>' + esc(T('id_title')) + '</h2>' +
    (o.inline ? '' : '<button type="button" class="icon-btn" data-x aria-label="' + esc(T('cancel')) + '">' + X + '</button>') + '</div>';
  const presetSelect = () => '<label class="field"><span class="label">' + esc(T('id_preset_label')) + '</span>' +
    '<select class="input" data-preset data-testid="id-preset">' + presets.map((p) => '<option value="' + p.id + '"' + (p.id === P.id ? ' selected' : '') + '>' +
    esc(p.name) + ' · ' + esc(T('id_per_set', { n: p.per_set })) + ' · ' + vnd(p.price) + '</option>').join('') + '</select></label>';
  const note = () => (P.note ? '<p class="hint" style="margin:0" data-testid="id-note">' + esc(P.note) + '</p>' : '');
  const disclaimer = '<p class="notice info id-disclaimer" data-testid="id-disclaimer">' + esc(T('id_disclaimer')) + '</p>';

  /* --- màn chọn ảnh --- */
  function renderPick() {
    S.screen = 'pick';
    box.innerHTML = head() + presetSelect() + note() +
      '<p class="hint" style="margin:0">' + esc(T('id_tips')) + '</p>' +
      '<div class="id-pick">' +
      '<label class="btn" data-testid="id-take">' + ICON.cam + esc(T('id_take')) + '<input type="file" accept="image/*" capture="user" class="sr" data-file></label>' +
      '<label class="btn ghost" data-testid="id-pick">' + ICON.img + esc(T('id_pick')) + '<input type="file" accept="image/*,.heic,.heif" class="sr" data-file></label></div>' +
      (S.error ? '<p class="notice err" role="alert">' + esc(S.error) + '</p>' : '') + disclaimer;
    const sel = box.querySelector('[data-preset]');
    if (sel) sel.focus();
  }

  /* --- màn chỉnh --- */
  let stage = null, cv = null, fitStage = () => {};
  function renderEdit() {
    S.screen = 'edit';
    const bgDisabled = !S.segOk;
    box.innerHTML = head() + presetSelect() +
      '<div class="id-stage" data-stage tabindex="0" role="img" aria-label="' + esc(T('id_stage')) + '" data-testid="id-stage"><canvas></canvas></div>' +
      '<p class="id-status ' + (S.statusKind === 'err' ? 'err' : '') + '" role="status" aria-live="polite" data-status data-testid="id-status">' + esc(S.status) + '</p>' +
      '<div class="id-ctl">' +
        '<button type="button" class="btn ghost sm" data-act="smaller" aria-label="' + esc(T('id_smaller')) + '">' + ICON.minus + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="bigger" aria-label="' + esc(T('id_bigger')) + '">' + ICON.plus + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="rotl" aria-label="' + esc(T('id_rot_left')) + '">' + ICON.rotL + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="rotr" aria-label="' + esc(T('id_rot_right')) + '">' + ICON.rotR + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="reset" data-testid="id-reset">' + esc(T('id_reset')) + '</button>' +
      '</div>' +
      '<div class="field"><span class="label" id="idBgL">' + esc(T('id_bg')) + '</span><div class="id-bgs" role="radiogroup" aria-labelledby="idBgL">' +
        P.bgs.map((c) => '<button type="button" role="radio" class="id-bg" data-bg="' + c + '" aria-checked="' + (c === S.bg) + '" aria-label="' + esc(T('id_bg') + ' ' + c) + '"' +
        (bgDisabled ? ' disabled' : '') + ' style="background:' + c + '"></button>').join('') + '</div>' +
        '</div>' +
      (S.segOk ? '<label class="zoom"><span class="label">' + esc(T('id_feather')) + '</span><input type="range" min="0" max="10" step="1" value="' + S.feather + '" data-feather data-testid="id-feather"></label>' : '') +
      '<div data-checks data-testid="id-checks"></div>' + note() + disclaimer +
      (S.error ? '<p class="notice err" role="alert" data-testid="id-error">' + esc(S.error) + '</p>' : '') +
      '<div class="actions">' + (o.allowChange === false ? '<span></span>' : '<button type="button" class="btn ghost" data-act="change">' + esc(T('id_change_photo')) + '</button>') +
      '<button type="button" class="btn" data-act="save" data-testid="id-save"' + (S.busy || !S.t ? ' disabled' : '') + '>' + esc(S.busy ? T('id_saving') : (o.saveLabel || T('id_add'))) + '</button></div>';
    stage = box.querySelector('[data-stage]');
    cv = stage.querySelector('canvas');
    fitStage = () => {
      if (!stage || !stage.isConnected) return;
      const maxW = Math.min(box.clientWidth - 40, 300), maxH = Math.min(window.innerHeight * 0.42, 360);
      let w = maxW, h = w * P.h / P.w;
      if (h > maxH) { h = maxH; w = h * P.w / P.h; }
      stage.style.width = Math.round(w) + 'px'; stage.style.height = Math.round(h) + 'px';
      const dpr = Math.min(2, window.devicePixelRatio || 1);
      cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr);
      cv.style.width = '100%'; cv.style.height = '100%';
      paint();
    };
    window.removeEventListener('resize', fitStage);
    window.addEventListener('resize', fitStage);
    bindStage();
    fitStage();
    renderChecks();
  }

  /* --- vẽ ảnh ra (cùng một hàm cho xem trước và ảnh tải lên) --- */
  function place(ctx, W) {
    const t = S.t, Ws = t.s * S.ih * P.w / P.h, k = W / Ws;
    ctx.translate(W / 2, W * P.h / P.w / 2);
    ctx.scale(k, k);
    ctx.rotate(-t.a * Math.PI / 180);
    ctx.translate(-t.cx * S.iw, -t.cy * S.ih);
  }
  function draw(ctx, W, H) {
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.fillStyle = S.segOk ? S.bg : '#ffffff';
    ctx.fillRect(0, 0, W, H);
    if (!S.src || !S.t) { ctx.restore(); return; }
    ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high';
    if (S.segOk && S.mcan) {
      const layer = document.createElement('canvas');
      layer.width = W; layer.height = H;
      const l = layer.getContext('2d');
      l.imageSmoothingQuality = 'high';
      place(l, W); l.drawImage(S.src, 0, 0, S.iw, S.ih);
      l.setTransform(1, 0, 0, 1, 0, 0);
      l.globalCompositeOperation = 'destination-in';
      place(l, W); l.drawImage(S.mcan, 0, 0, S.iw, S.ih);
      ctx.drawImage(layer, 0, 0);
      layer.width = layer.height = 0;
    } else {
      place(ctx, W); ctx.drawImage(S.src, 0, 0, S.iw, S.ih);
    }
    ctx.restore();
  }
  let raf = 0;
  function paint() {
    if (raf || !cv) return;
    raf = requestAnimationFrame(() => {
      raf = 0;
      if (!cv || !cv.isConnected) return;
      const ctx = cv.getContext('2d'), W = cv.width, H = cv.height;
      draw(ctx, W, H);
      // vạch hướng dẫn: đỉnh đầu, dải cằm cho phép, trục giữa (chỉ trên màn hình, không có trong ảnh in)
      const g = guides(P), k = W / P.w;
      ctx.save();
      ctx.fillStyle = 'rgba(37, 99, 235, 0.14)';
      ctx.fillRect(0, g.chin_min * k, W, Math.max(1, (g.chin_max - g.chin_min) * k));
      ctx.strokeStyle = 'rgba(37, 99, 235, 0.9)'; ctx.lineWidth = Math.max(1, W / 220); ctx.setLineDash([W / 40, W / 60]);
      [[0, g.top * k, W, g.top * k], [0, g.chin * k, W, g.chin * k], [g.center * k, 0, g.center * k, H]].forEach(([a, b, c, d]) => {
        ctx.beginPath(); ctx.moveTo(a, b); ctx.lineTo(c, d); ctx.stroke();
      });
      ctx.restore();
    });
  }

  /* --- kiểm tra --- */
  function checks() {
    const geo = S.t ? geometryChecks(S.t, S.iw, S.ih, S.pts, P) : [];
    const all = S.clientChecks.concat(geo);
    return ORDER.filter((c) => all.indexOf(c) !== -1);
  }
  function renderChecks() {
    const el = box.querySelector('[data-checks]');
    if (!el) return;
    const list = checks();
    el.innerHTML = list.length ? '<div class="notice" role="status"><b>' + esc(T('id_checks_title')) + '</b><ul class="id-chk">' +
      list.map((c) => '<li data-chk="' + c + '">' + esc(T('id_chk_' + c)) + '</li>').join('') + '</ul></div>'
      : (S.t ? '<p class="notice ok" role="status">' + esc(T('id_checks_ok')) + '</p>' : '');
  }
  function changed() { paint(); renderChecks(); }

  /* --- thao tác: kéo, phóng, xoay (giữ điểm ảnh dưới ngón tay / giữa khung) --- */
  const mmPerPx = () => P.w / stage.clientWidth;
  function moveMm(dx, dy) {
    const c = fromOutput(S.t, S.iw, S.ih, P, [P.w / 2 - dx, P.h / 2 - dy]);
    S.t = Object.assign({}, S.t, { cx: c[0], cy: c[1] });
    changed();
  }
  function zoom(f, at) {
    at = at || [P.w / 2, P.h / 2];
    const q = fromOutput(S.t, S.iw, S.ih, P, at);
    const t = Object.assign({}, S.t, { s: Math.max(0.02, Math.min(5, S.t.s / f)) });
    const q2 = fromOutput(t, S.iw, S.ih, P, at);
    t.cx += q[0] - q2[0]; t.cy += q[1] - q2[1];
    S.t = t;
    changed();
  }
  function rotate(deg) {
    S.t = Object.assign({}, S.t, { a: Math.max(-45, Math.min(45, S.t.a + deg)) });
    changed();
  }
  function bindStage() {
    const pts = {};
    let start = null;
    const snap = () => {
      const ids = Object.keys(pts), a = pts[ids[0]], b = pts[ids[1]];
      return ids.length >= 2 ? { n: 2, d: Math.hypot(a.x - b.x, a.y - b.y) || 1, s: S.t.s } : { n: 1, x: a.x, y: a.y };
    };
    stage.addEventListener('pointerdown', (e) => {
      if (!S.t) return;
      stage.setPointerCapture(e.pointerId);
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      start = snap();
    });
    stage.addEventListener('pointermove', (e) => {
      if (!pts[e.pointerId] || !start) return;
      const prev = pts[e.pointerId];
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      const ids = Object.keys(pts);
      if (ids.length === 1 && start.n === 1) {
        const k = mmPerPx();
        moveMm((e.clientX - prev.x) * k, (e.clientY - prev.y) * k);
      } else if (ids.length >= 2 && start.n === 2) {
        const a = pts[ids[0]], b = pts[ids[1]], d = Math.hypot(a.x - b.x, a.y - b.y);
        const f = S.t.s / (start.s * start.d / d); // khoảng cách hai ngón tăng bao nhiêu thì ảnh to lên bấy nhiêu
        const r = stage.getBoundingClientRect(), k = mmPerPx();
        zoom(f, [((a.x + b.x) / 2 - r.left) * k, ((a.y + b.y) / 2 - r.top) * k]);
      }
    });
    const up = (e) => { delete pts[e.pointerId]; start = Object.keys(pts).length ? snap() : null; };
    stage.addEventListener('pointerup', up); stage.addEventListener('pointercancel', up);
    stage.addEventListener('wheel', (e) => {
      if (!S.t) return;
      e.preventDefault();
      const r = stage.getBoundingClientRect(), k = mmPerPx();
      zoom(e.deltaY < 0 ? 1.04 : 1 / 1.04, [(e.clientX - r.left) * k, (e.clientY - r.top) * k]);
    }, { passive: false });
    stage.addEventListener('keydown', (e) => {
      if (!S.t) return;
      const step = e.shiftKey ? 2 : 0.5;
      const k = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[e.key];
      if (k) { e.preventDefault(); moveMm(k[0], k[1]); return; }
      if (e.key === '+' || e.key === '=') { e.preventDefault(); zoom(1.02); }
      else if (e.key === '-' || e.key === '_') { e.preventDefault(); zoom(1 / 1.02); }
      else if (e.key === '[') { e.preventDefault(); rotate(-0.5); }
      else if (e.key === ']') { e.preventDefault(); rotate(0.5); }
    });
  }

  /* --- đặt mặc định theo mẫu --- */
  function layout() {
    S.t = S.pts ? autoLayout(S.iw, S.ih, S.pts, P) : defaultTransform(S.iw, S.ih, P);
    S.mode = S.pts ? 'auto' : 'manual';
  }
  function setStatus(text, kind) {
    S.status = text; S.statusKind = kind || 'info';
    const el = box.querySelector('[data-status]');
    if (el) { el.textContent = text; el.className = 'id-status' + (kind === 'err' ? ' err' : ''); }
  }

  /* --- nạp ảnh và phân tích --- */
  function loadBitmap(blob) {
    if (window.createImageBitmap) return createImageBitmap(blob).catch(() => imgEl(blob));
    return imgEl(blob);
  }
  function imgEl(blob) {
    return new Promise((res, rej) => {
      const u = URL.createObjectURL(blob), i = new Image();
      i.onload = () => { URL.revokeObjectURL(u); res(i); };
      i.onerror = () => { URL.revokeObjectURL(u); rej(new Error('decode')); };
      i.src = u;
    });
  }
  function useSource(blob, name, keep) {
    S.error = '';
    S.busy = true;
    S.srcBlob = blob; S.name = name || S.name;
    return loadBitmap(blob).then((bm) => {
      S.src = bm; S.iw = bm.naturalWidth || bm.width; S.ih = bm.naturalHeight || bm.height;
      const k = Math.min(1, ANALYSE_EDGE / Math.max(S.iw, S.ih));
      const a = document.createElement('canvas');
      a.width = Math.max(1, Math.round(S.iw * k)); a.height = Math.max(1, Math.round(S.ih * k));
      a.getContext('2d').drawImage(bm, 0, 0, a.width, a.height);
      S.analysis = a;
      S.pts = keep && keep.pts ? keep.pts : null;
      S.segOk = false; S.mask = null; S.mcan = null; S.clientChecks = [];
      if (keep && keep.t) { S.t = keep.t; S.mode = keep.mode || 'manual'; } else layout();
      S.busy = false;
      const want = ai.landmarks || ai.segment;
      setStatus(want ? T('id_loading_ai', { p: 0 }) : T('id_manual'));
      renderEdit();
      if (!want) { S.clientChecks = ['no_bg']; renderChecks(); return; }
      return analyse(keep);
    });
  }
  function analyse(keep) {
    const prog = {};
    const onProg = (name) => (got, total) => {
      prog[name] = [got, total];
      let g = 0, t = 0;
      Object.keys(prog).forEach((k) => { g += prog[k][0]; t += prog[k][1]; });
      if (t) setStatus(T('id_loading_ai', { p: Math.min(99, Math.round(g / t * 100)) }));
    };
    const lmP = ai.landmarks ? timeout(landmarker(onProg('lm')), AI_TIMEOUT).catch(() => null) : Promise.resolve(null);
    const segP = ai.segment ? timeout(segmenter(onProg('seg')), AI_TIMEOUT).catch(() => null) : Promise.resolve(null);
    return Promise.all([lmP, segP]).then(([lm, seg]) => {
      if (S.analysis === null) return;
      setStatus(T('id_processing'));
      const a = S.analysis, cc = [];
      // tách nền
      if (seg) {
        try {
          const r = quiet(() => seg.segment(a));
          const masks = r.confidenceMasks || [];
          const mk = masks[masks.length - 1];
          if (mk) {
            S.mask = mk.getAsFloat32Array().slice(); S.mw = mk.width; S.mh = mk.height;
          }
          masks.forEach((m) => m.close && m.close());
        } catch (e) { S.mask = null; }
      }
      // khuôn mặt
      let face = null;
      if (lm) {
        try {
          const r = quiet(() => lm.detect(a));
          const list = r.faceLandmarks || [];
          S.faces = list.length;
          if (list.length > 1) cc.push('multi_face');
          face = facePoints(list);
        } catch (e) { face = null; S.faces = 0; }
        if (!face) cc.push('no_face');
      }
      if (S.mask && face) {
        // mặt nạ phải "là người" ở vùng mặt; ngược thì đảo (phòng model trả kênh nền)
        const x = Math.round((face.box[0] + face.box[2] / 2) * S.mw), y = Math.round((face.box[1] + face.box[3] / 2) * S.mh);
        if (S.mask[Math.min(S.mh - 1, y) * S.mw + Math.min(S.mw - 1, x)] < 0.5) S.mask = S.mask.map((v) => 1 - v);
      }
      S.segOk = !!S.mask;
      if (!S.segOk) cc.push('no_bg');
      if (face) {
        const crown = crownOf(face, S.mask, S.mw, S.mh, S.iw, S.ih);
        const pts = { eyeL: face.eyeL, eyeR: face.eyeR, chin: face.chin, crown };
        const roll = Math.atan2((face.eyeR[1] - face.eyeL[1]) * S.ih, (face.eyeR[0] - face.eyeL[0]) * S.iw) * 180 / Math.PI;
        const eyeD = Math.hypot((face.eyeR[0] - face.eyeL[0]) * S.iw, (face.eyeR[1] - face.eyeL[1]) * S.ih) || 1;
        const yaw = Math.abs((face.nose[0] - (face.eyeL[0] + face.eyeR[0]) / 2) * S.iw) / eyeD;
        if (Math.abs(roll) > 12 || yaw > 0.18) cc.push('tilted');
        if (meanLuma(a, face.box) < 75) cc.push('dark');
        if (!keep || !keep.pts) S.pts = pts;
        if (!keep || !keep.t) layout();
      }
      S.clientChecks = cc;
      if (S.segOk) S.mcan = maskCanvas(S.mask, S.mw, S.mh, S.feather);
      if (!lm && !seg) setStatus(T('id_ai_failed'), 'err');
      else setStatus(face ? T('id_auto_ok') : T('id_manual'));
      if (S.segOk && keep && keep.bg && P.bgs.indexOf(keep.bg) !== -1) S.bg = keep.bg;
      renderEdit();
      if (stage) stage.focus();
    }).catch(() => {
      S.clientChecks = ['no_bg'];
      setStatus(T('id_ai_failed'), 'err');
      renderEdit();
    });
  }

  /* --- lưu --- */
  function exportBlob() {
    const [W, H] = outPx(P);
    const c = document.createElement('canvas');
    c.width = W; c.height = H;
    draw(c.getContext('2d'), W, H);
    return new Promise((res, rej) => c.toBlob((b) => { c.width = c.height = 0; if (b) res(b); else rej(new Error('toBlob')); }, 'image/jpeg', 0.95));
  }
  function save() {
    if (S.busy || !S.t) return;
    S.busy = true; S.error = '';
    renderEdit();
    exportBlob().then((processed) => o.save({
      presetId: P.id, name: S.name, original: S.srcBlob, processed,
      params: { mode: S.mode, t: S.t, pts: S.pts, bg: S.segOk ? S.bg : P.bgs[0], feather: S.feather, checks: checks().filter((c) => CLIENT_CHECKS.indexOf(c) !== -1) },
      checks: checks(),
    })).then(() => { S.busy = false; close(); }, (e) => {
      S.busy = false;
      S.error = (e && e.message) || T('id_save_error');
      renderEdit();
    });
  }

  /* --- sự kiện --- */
  box.addEventListener('click', (e) => {
    if (e.target.closest('[data-x]')) { if (!S.busy) close(); return; }
    const bg = e.target.closest('[data-bg]');
    if (bg && !bg.disabled) {
      S.bg = bg.getAttribute('data-bg');
      box.querySelectorAll('[data-bg]').forEach((b) => b.setAttribute('aria-checked', String(b === bg)));
      paint(); return;
    }
    const b = e.target.closest('[data-act]');
    if (!b || !S.t) return;
    const act = b.getAttribute('data-act');
    if (act === 'bigger') zoom(1.03);
    else if (act === 'smaller') zoom(1 / 1.03);
    else if (act === 'rotl') rotate(-1);
    else if (act === 'rotr') rotate(1);
    else if (act === 'reset') { layout(); changed(); }
    else if (act === 'change') { if (S.src && S.src.close) S.src.close(); S.src = null; S.t = null; S.analysis = null; renderPick(); }
    else if (act === 'save') save();
  });
  box.addEventListener('change', (e) => {
    const el = e.target;
    if (el.hasAttribute('data-preset')) {
      P = presets.find((p) => p.id === +el.value) || P;
      if (P.bgs.indexOf(S.bg) === -1) S.bg = P.bgs[0];
      if (S.screen === 'edit') { layout(); renderEdit(); } else renderPick();
      const sel = box.querySelector('[data-preset]');
      if (sel) sel.focus();
      return;
    }
    if (el.hasAttribute('data-file') && el.files && el.files[0]) {
      const f = el.files[0];
      el.value = '';
      S.busy = true;
      setStatus(T('id_processing'));
      box.querySelectorAll('[data-file]').forEach((i) => { i.disabled = true; });
      o.decode(f).then((r) => useSource(r.blob, f.name, null)).catch(() => {
        S.busy = false; S.error = T('id_photo_err'); renderPick();
      });
    }
  });
  box.addEventListener('input', (e) => {
    if (e.target.hasAttribute('data-feather')) {
      S.feather = +e.target.value;
      if (S.mask) S.mcan = maskCanvas(S.mask, S.mw, S.mh, S.feather);
      paint();
    }
  });

  /* --- khởi động --- */
  if (!P) { box.innerHTML = head() + '<p class="notice err">' + esc(T('err_generic')) + '</p>'; return { close }; }
  if (o.source && o.source.blob) {
    const st = o.state || {};
    if (st.bg) S.bg = st.bg;
    if (typeof st.feather === 'number') S.feather = st.feather;
    box.innerHTML = head() + '<p class="id-status" role="status">' + esc(T('id_processing')) + '</p>';
    useSource(o.source.blob, o.source.name, st).catch(() => { S.busy = false; S.error = T('id_photo_err'); renderPick(); });
  } else renderPick();
  return { close };
}
