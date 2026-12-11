// Giai đoạn 7 (SPEC 5, 6, 7; SPEC 17 mục E2E 3, 4, 5): polaroid có chú thích tiếng Việt và tiếng Trung, collage 4 ô, sticker tròn.
// Khách tạo sản phẩm trong công cụ, thêm vào đơn, đặt đơn; server dựng bản in (kiểm qua "Xem bản in" và CSDL).
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { watchErrors, noHorizontalScroll } = require('./helpers');

const FX = path.join(__dirname, '..', 'tests', 'fixtures');
const FACE = path.join(FX, 'faces', 'astronaut.jpg');
const PHOTOS = [path.join(FX, 'exif', 'orientation-1.jpg'), path.join(FX, 'faces', 'astronaut.jpg'), path.join(FX, 'exif', 'orientation-6.jpg'), path.join(FX, 'color', 'p3.jpg')];
const php = (...args) => execFileSync('php', [path.join(__dirname, '..', 'tests', args[0]), ...args.slice(1)]).toString();
const query = (sql) => JSON.parse(php('e2e-query.php', sql));

test.beforeEach(() => php('e2e-reset.php'));

async function openTool(page, type) {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.getByTestId('design-panel-' + type)).toBeVisible();
  await page.getByTestId('design-new-' + type).click();
  const dlg = page.getByTestId('design-tool');
  await expect(dlg).toBeVisible();
  return dlg;
}
async function waitUploaded(dlg) {
  await expect(dlg.getByTestId('design-status')).not.toContainText('%', { timeout: 30000 });
  await expect(dlg.getByTestId('design-save')).toBeEnabled();
}

test('explore', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-375');
  const errors = watchErrors(page);
  const dlg = await openTool(page, 'polaroid');
  await page.screenshot({ path: '/tmp/shots/p0.png', fullPage: true });
  await dlg.getByTestId('design-pick').locator('input').setInputFiles(FACE);
  await waitUploaded(dlg);
  await dlg.getByTestId('design-caption').fill('Nha Trang mùa hè 芽庄');
  await page.waitForTimeout(800);
  await page.screenshot({ path: '/tmp/shots/p1.png', fullPage: true });
  await dlg.getByTestId('design-preview').click();
  await expect(dlg.getByTestId('design-preview-img')).toBeVisible({ timeout: 20000 });
  await dlg.screenshot({ path: '/tmp/shots/p2.png' });
  await dlg.getByTestId('design-save').click();
  await expect(dlg).toHaveCount(0);
  await page.screenshot({ path: '/tmp/shots/p3.png', fullPage: true });
  const c = await openTool(page, 'collage');
  await c.getByTestId('design-layout').nth(2).click();
  await c.getByTestId('design-pick').locator('input').setInputFiles(PHOTOS);
  await waitUploaded(c);
  await c.getByTestId('design-caption').fill('Hè 2026');
  await c.screenshot({ path: '/tmp/shots/c1.png' });
  await c.evaluate((el) => { el.scrollTop = 900; });
  await c.screenshot({ path: '/tmp/shots/c2.png' });
  await c.getByTestId('design-save').click();
  const s = await openTool(page, 'sticker');
  await s.getByTestId('design-shape-circle').click();
  await s.getByTestId('design-pick').locator('input').setInputFiles(FACE);
  await waitUploaded(s);
  await s.screenshot({ path: '/tmp/shots/s1.png' });
  await s.getByTestId('design-save').click();
  await page.getByTestId('next').click();
  await page.waitForTimeout(1500);
  await page.locator('#cart').screenshot({ path: '/tmp/shots/cart.png' });
  console.log(errors.join('\n'));
});
