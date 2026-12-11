// Giai đoạn 6 (SPEC 4, 17 mục E2E 2): ảnh thẻ — chọn mẫu, tải ảnh có khuôn mặt, tự căn (nếu có model) hoặc chỉnh tay,
// đổi nền, kiểm tra tự động, thêm vào đơn, chỉnh lại sau khi tải lại trang, đặt đơn.
// Sandbox không tải được model MediaPipe (storage.googleapis.com bị chặn) nên chạy chế độ chỉnh tay; CI có model → tự căn.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const { watchErrors, noHorizontalScroll } = require('./helpers');

const FACE = path.join(__dirname, '..', 'tests', 'fixtures', 'faces', 'astronaut.jpg');
const php = (...args) => execFileSync('php', [path.join(__dirname, '..', 'tests', args[0]), ...args.slice(1)]).toString();
const query = (sql) => JSON.parse(php('e2e-query.php', sql));
const MP = path.join(__dirname, '..', 'public/assets/vendor/mediapipe');
const HAS_AI = fs.existsSync(path.join(MP, 'face_landmarker.task')) && fs.existsSync(path.join(MP, 'selfie_segmenter.tflite'));

test.beforeEach(() => php('e2e-reset.php'));

async function openTool(page, url = '/dat-in') {
  await page.goto(url);
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.getByTestId('id-panel')).toBeVisible();
  await page.getByTestId('id-open').click();
  const dlg = page.getByRole('dialog');
  await expect(dlg).toBeVisible();
  return dlg;
}
/** Chọn ảnh rồi chờ công cụ phân tích xong (tự căn hoặc chỉnh tay). */
async function pickFace(dlg, presetLabel = /3×4/) {
  await dlg.getByTestId('id-preset').selectOption({ label: await dlg.getByTestId('id-preset').locator('option').filter({ hasText: presetLabel }).first().innerText() });
  await dlg.getByTestId('id-pick').locator('input').setInputFiles(FACE);
  await expect(dlg.getByTestId('id-stage')).toBeVisible({ timeout: 30000 });
  await expect(dlg.getByTestId('id-status')).not.toHaveText(/%|…|\.\.\./, { timeout: 90000 });
  await expect(dlg.getByTestId('id-save')).toBeEnabled();
}

test('SPEC 4 · tạo bộ ảnh thẻ 3×4, thêm vào đơn, giỏ tính theo bộ; không tràn ngang, không lỗi', async ({ page }) => {
  const errors = watchErrors(page);
  const dlg = await openTool(page);
  await expect(dlg.getByTestId('id-disclaimer')).toBeVisible();
  await pickFace(dlg);
  await noHorizontalScroll(page);
  // bàn phím: di chuyển, phóng to — ảnh xem trước vẽ lại, không lỗi
  await dlg.getByTestId('id-stage').focus();
  await page.keyboard.press('ArrowUp');
  await page.keyboard.press('+');
  await page.keyboard.press('-');
  await page.keyboard.press('ArrowDown');
  if (HAS_AI) await expect(dlg.getByTestId('id-checks')).not.toContainText(/khuôn mặt/);
  await dlg.getByTestId('id-save').click();
  await expect(dlg).toHaveCount(0, { timeout: 30000 });
  await expect(page.getByTestId('id-card')).toHaveCount(1);
  // server: ảnh gốc + ảnh đã xử lý đúng 300 DPI của mẫu 30×40 mm (354×472 px)
  const rows = query("SELECT kind, w_px, h_px, src_id FROM order_photos ORDER BY id");
  expect(rows.map((r) => r.kind)).toEqual(['id_src', 'id_out']);
  expect([+rows[1].w_px, +rows[1].h_px]).toEqual([354, 472]);
  // 2 bộ + ép plastic
  await page.getByTestId('id-card').locator('[data-iinc]').click();
  await expect(page.getByTestId('id-qty')).toContainText('2');
  await page.getByTestId('id-card').locator('[data-iaddon]').check();
  await expect(page.locator('#barCount')).toContainText('2 bộ');
  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await expect(page.getByTestId('id-cart-row')).toHaveCount(1);
  await expect(page.getByTestId('id-cart-row').getByTestId('line-total')).toHaveText('64.000 ₫'); // (30.000 + 2.000) × 2
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});

test('SPEC 4 · khách chỉnh lại ảnh thẻ sau khi tải lại trang (ảnh gốc lấy lại từ server), đặt đơn chỉ có ảnh thẻ', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-375' && info.project.name !== 'desktop-1366', 'chạy ở 2 cỡ là đủ');
  const errors = watchErrors(page);
  const dlg = await openTool(page);
  await pickFace(dlg);
  await dlg.getByTestId('id-save').click();
  await expect(page.getByTestId('id-card')).toHaveCount(1);
  const first = query("SELECT id FROM order_photos WHERE kind = 'id_out'")[0].id;
  await page.reload();
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.getByTestId('id-card')).toHaveCount(1);
  await page.getByTestId('id-edit').click();
  const d2 = page.getByRole('dialog');
  await expect(d2.getByTestId('id-stage')).toBeVisible({ timeout: 30000 });
  await expect(d2.getByTestId('id-save')).toBeEnabled({ timeout: 90000 });
  await d2.locator('[data-act=bigger]').click();
  await d2.getByTestId('id-save').click();
  await expect(d2).toHaveCount(0, { timeout: 30000 });
  const outs = query("SELECT id FROM order_photos WHERE kind = 'id_out'");
  expect(outs.length).toBe(1);
  expect(+outs[0].id).not.toBe(+first);
  expect(query("SELECT COUNT(*) n FROM order_photos")[0].n).toBe(2);
  // đặt đơn
  await page.getByTestId('next').click();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Lê Minh Anh');
  await page.fill('#phone', '0905 777 888');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  await expect(page.getByTestId('items')).toContainText('ẢNH THẺ · 8 TẤM/BỘ');
  const o = query("SELECT summary, sheets, total FROM orders WHERE status = 'pending'")[0];
  expect(o.summary).toBe('1×Ảnh thẻ 3×4');
  expect(+o.sheets).toBe(1);
  expect(+o.total).toBe(30000);
  expect(errors).toEqual([]);
});

test('SPEC 4 · tự căn theo khuôn mặt + tách nền trắng (cần model MediaPipe: scripts/vendor-mediapipe.sh)', async ({ page }, info) => {
  test.skip(!HAS_AI, 'chưa có model ảnh thẻ (sandbox không tải được; CI có)');
  test.skip(info.project.name !== 'phone-375' && info.project.name !== 'desktop-1366', 'chạy ở 2 cỡ là đủ');
  const errors = watchErrors(page);
  const dlg = await openTool(page);
  await pickFace(dlg);
  await expect(dlg.getByTestId('id-status')).toHaveText(/Đã tự căn/);
  await expect(dlg.locator('[data-bg="#ffffff"]')).toBeEnabled();
  await dlg.locator('[data-bg="#ffffff"]').click();
  await dlg.getByTestId('id-save').click();
  await expect(page.getByTestId('id-card')).toHaveCount(1, { timeout: 30000 });
  const meta = JSON.parse(query("SELECT meta FROM order_photos WHERE kind = 'id_out'")[0].meta);
  expect(meta.mode).toBe('auto');
  expect(meta.pts).not.toBeNull();
  expect(meta.bg).toBe('#ffffff');
  // tự căn đúng thông số mẫu: không có cảnh báo cỡ đầu / vị trí / không thấy mặt / không tách nền
  for (const c of ['no_face', 'head_size', 'head_position', 'no_bg']) expect(meta.checks).not.toContain(c);
  // góc trên của ảnh đã xử lý là màu nền trắng (đã thay nền)
  const px = JSON.parse(php('e2e-pixel.php', String(query("SELECT id FROM order_photos WHERE kind = 'id_out'")[0].id), '3', '3'));
  for (const v of px) expect(v).toBeGreaterThan(235);
  expect(errors).toEqual([]);
});

test('SPEC 4 / 11 · công cụ ảnh thẻ bằng tiếng Trung và tiếng Nga không tràn ngang ở 320 px', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-320', 'chỉ cần màn hình hẹp nhất');
  const errors = watchErrors(page);
  for (const lang of ['zh', 'ru', 'ko']) {
    const dlg = await openTool(page, '/dat-in?lang=' + lang);
    await expect(dlg.getByTestId('id-disclaimer')).toBeVisible();
    await noHorizontalScroll(page);
    const over = await dlg.locator('.box').evaluate((b) => b.scrollWidth - b.clientWidth);
    expect(over).toBeLessThanOrEqual(0);
    await page.keyboard.press('Escape');
    await expect(dlg).toHaveCount(0);
  }
  expect(errors).toEqual([]);
});

test('SPEC 4 · admin xem ảnh gốc và ảnh đã xử lý cạnh nhau, mở lại công cụ (cùng code) và lưu trước khi in', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-375' && info.project.name !== 'desktop-1366', 'chạy ở 2 cỡ là đủ');
  const errors = watchErrors(page);
  const [orderId, itemId] = php('e2e-id-order.php').trim().split(' ');
  const { adminLogin } = require('./helpers');
  await adminLogin(page);
  await page.goto('/admin/don/' + orderId);
  await expect(page.getByTestId('item-id')).toBeVisible();
  await page.getByTestId('id-admin-open').click();
  await expect(page).toHaveURL(new RegExp('/admin/dong/' + itemId + '/anh-the$'));
  await expect(page.getByTestId('id-pair').locator('img')).toHaveCount(2);
  const tool = page.getByTestId('admin-id-tool');
  await expect(tool.getByTestId('id-stage')).toBeVisible({ timeout: 30000 });
  await expect(tool.getByTestId('id-save')).toBeEnabled({ timeout: 90000 });
  await expect(tool.locator('[data-act=change]')).toHaveCount(0);
  await tool.locator('[data-act=smaller]').click();
  await noHorizontalScroll(page);
  const before = query("SELECT file FROM order_photos WHERE kind = 'id_out'")[0].file;
  await tool.getByTestId('id-save').click();
  await expect(page).toHaveURL(new RegExp('/admin/don/' + orderId + '$'), { timeout: 30000 });
  await expect(page.locator('.flash, [role=status]').first()).toBeVisible();
  const after = query("SELECT file, w_px, h_px FROM order_photos WHERE kind = 'id_out'")[0];
  expect(after.file).not.toBe(before);
  expect([+after.w_px, +after.h_px]).toEqual([354, 472]);
  expect(query("SELECT COUNT(*) n FROM order_events WHERE note LIKE 'Chỉnh lại ảnh thẻ%'")[0].n).toBe(1);
  expect(errors).toEqual([]);
});
