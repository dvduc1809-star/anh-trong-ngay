// Giai đoạn 4: chỉnh ảnh từng dòng (xoay, lọc, viền, ghi ngày), xem bản in, ảnh Display P3, cắt thông minh.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const { watchErrors, noHorizontalScroll } = require('./helpers');

const FX = (f) => path.join(__dirname, 'fixtures', f);
const php = (...args) => execFileSync('php', [path.join(__dirname, '..', 'tests', args[0]), ...args.slice(1)]).toString();
const query = (sql) => JSON.parse(php('e2e-query.php', sql));

async function upload(page, files) {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', files);
  await expect(page.locator('.ph')).toHaveCount(files.length);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
}
async function checkout(page) {
  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Phạm Thu');
  await page.fill('#phone', '0905 444 555');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
}

test.beforeEach(() => php('e2e-reset.php'));

test('SPEC 3.3/3.4 · xoay, đen trắng, viền 3 mm, xem bản in do server dựng; ảnh P3 được chuyển màu trước khi gửi', async ({ page }) => {
  const errors = watchErrors(page);
  await upload(page, [FX('land.jpg'), FX('p3.jpg')]);
  const card = page.locator('.ph').first();
  const before = await card.locator('.sheet').getAttribute('style');
  await card.locator('[data-line]').first().click();
  const dlg = page.getByRole('dialog');
  await expect(dlg).toBeVisible();
  await dlg.locator('[data-f=rotate]').first().click();
  await dlg.locator('[data-f=filter][data-v=bw]').first().click();
  await dlg.locator('[data-f=border][data-v="3"]').first().click();
  await expect(dlg.locator('[data-f=filter][data-v=bw]').first()).toHaveAttribute('aria-pressed', 'true');
  await noHorizontalScroll(page);
  // xem bản in: ảnh ngang xoay 90° → giấy dọc
  await dlg.getByTestId('preview').first().click();
  const img = page.getByTestId('preview-img');
  await expect(img).toBeVisible({ timeout: 15000 });
  const dims = await img.evaluate((el) => [el.naturalWidth, el.naturalHeight]);
  expect(dims[1]).toBeGreaterThan(dims[0]);
  await page.keyboard.press('Escape');
  await expect(img).toHaveCount(0);
  await page.keyboard.press('Escape');
  await expect(dlg).toHaveCount(0);
  expect(await card.locator('.sheet').getAttribute('style')).not.toBe(before);
  await expect(card.locator('.sheet.bordered')).toHaveCount(1);
  await checkout(page);
  const items = query('SELECT i.params, p.color, p.icc FROM order_items i JOIN order_photos p ON p.id = i.photo_id ORDER BY i.sort');
  expect(JSON.parse(items[0].params)).toMatchObject({ rotate: 90, filter: 'bw', border: 3 });
  // ảnh P3: trình duyệt đã đổi màu qua canvas (không còn hồ sơ P3) hoặc máy chủ đã chuyển — không bao giờ "chưa chuyển"
  expect(items[1].color).not.toBe('unconverted');
  expect(errors).toEqual([]);
});

test('SPEC 3.3 · cắt thông minh giữ trọn khuôn mặt (cần model MediaPipe: scripts/vendor-mediapipe.sh)', async ({ page }, info) => {
  const model = path.join(__dirname, '..', 'public/assets/vendor/mediapipe/blaze_face_short_range.tflite');
  test.skip(!fs.existsSync(model), 'chưa có model khuôn mặt (sandbox không tải được; CI có)');
  test.skip(info.project.name !== 'phone-375' && info.project.name !== 'desktop-1366', 'chạy ở 2 cỡ là đủ');
  await upload(page, [FX('face-left.jpg')]);
  await checkout(page);
  const [row] = query('SELECT i.crop_x, i.crop_w, p.faces FROM order_items i JOIN order_photos p ON p.id = i.photo_id');
  expect(row.faces).not.toBeNull();
  const faces = JSON.parse(row.faces);
  expect(faces.length).toBeGreaterThan(0);
  // mặt nằm khoảng 2–36 % bề ngang ảnh; khung giữa sẽ là x ≈ 21 % → cắt mất mặt. Cắt thông minh: khung chứa trọn mặt.
  const [fx, , fw] = faces[0];
  expect(Number(row.crop_x)).toBeLessThanOrEqual(fx * 100 + 0.01);
  expect(Number(row.crop_x) + Number(row.crop_w)).toBeGreaterThanOrEqual((fx + fw) * 100 - 0.01);
});
