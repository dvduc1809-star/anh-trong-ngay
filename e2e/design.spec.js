// Giai đoạn 7 (SPEC 5, 6, 7; SPEC 17 mục E2E 3, 4, 5): polaroid có chú thích tiếng Việt và tiếng Trung, collage 4 ô, sticker tròn.
// Khách tạo sản phẩm trong công cụ (chuột, ngón tay, bàn phím), thêm vào đơn, đặt đơn; server dựng bản in ("Xem bản in").
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { watchErrors, noHorizontalScroll } = require('./helpers');

const FX = path.join(__dirname, '..', 'tests', 'fixtures');
const FACE = path.join(FX, 'faces', 'astronaut.jpg');
const PHOTOS = [path.join(FX, 'exif', 'orientation-1.jpg'), FACE, path.join(FX, 'exif', 'orientation-6.jpg'), path.join(FX, 'color', 'p3.jpg')];
const php = (...args) => execFileSync('php', [path.join(__dirname, '..', 'tests', args[0]), ...args.slice(1)]).toString();
const query = (sql) => JSON.parse(php('e2e-query.php', sql));

test.beforeEach(() => php('e2e-reset.php'));

async function openTool(page, type, url = '/dat-in') {
  await page.goto(url);
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.getByTestId('design-panel-' + type)).toBeVisible();
  await page.getByTestId('design-new-' + type).click();
  const dlg = page.getByTestId('design-tool');
  await expect(dlg).toBeVisible();
  return dlg;
}
async function uploaded(dlg) {
  await expect(dlg.getByTestId('design-status')).not.toContainText('%', { timeout: 30000 });
  await expect(dlg.getByTestId('design-save')).toBeEnabled();
}
async function noOverflow(page, dlg) {
  await noHorizontalScroll(page);
  const over = await dlg.evaluate((b) => b.scrollWidth - b.clientWidth);
  expect(over, 'hộp công cụ không tràn ngang').toBeLessThanOrEqual(0);
}
async function placeOrder(page, name) {
  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', name);
  await page.fill('#phone', '0905 777 888');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
}

test('SPEC 5 · polaroid chú thích tiếng Việt + tiếng Trung, đổi kiểu chữ, ký tự không in được bị báo trước, xem bản in, đặt đơn', async ({ page }, info) => {
  const errors = watchErrors(page);
  const dlg = await openTool(page, 'polaroid');
  await noOverflow(page, dlg);
  await dlg.getByTestId('design-pick').locator('input').setInputFiles(FACE);
  await uploaded(dlg);
  // bàn phím: dời ảnh trong khung, phóng to / thu nhỏ
  await dlg.getByTestId('design-stage').focus();
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('+');
  await page.keyboard.press('-');
  await dlg.getByTestId('design-caption').fill('Kỷ niệm Nha Trang 2026');
  await dlg.getByTestId('design-font-serif').click();
  await expect(dlg.getByTestId('design-font-serif')).toHaveAttribute('aria-checked', 'true');
  // emoji: phông không có → báo trước, không cho thêm vào đơn
  await dlg.getByTestId('design-caption').fill('Biển xanh 🌊');
  await expect(dlg.getByTestId('design-missing')).toBeVisible();
  await expect(dlg.getByTestId('design-missing')).toContainText('🌊');
  await dlg.getByTestId('design-save').click();
  await expect(dlg.getByTestId('design-error')).toBeVisible();
  await dlg.getByTestId('design-caption').fill('Kỷ niệm Nha Trang 2026');
  await expect(dlg.getByTestId('design-missing')).toBeHidden();
  // bản in thật do server dựng
  await dlg.getByTestId('design-preview').click();
  await expect(dlg.getByTestId('design-preview-img')).toBeVisible({ timeout: 20000 });
  const w = await dlg.getByTestId('design-preview-img').evaluate((i) => i.naturalWidth);
  expect(w).toBe(Math.round(88 / 25.4 * 80));
  await noOverflow(page, dlg);
  await dlg.getByTestId('design-save').click();
  await expect(dlg).toHaveCount(0);
  await expect(page.getByTestId('design-card')).toHaveCount(1);
  await expect(page.getByTestId('design-card')).toContainText('Kỷ niệm Nha Trang 2026');
  // polaroid mini, chú thích tiếng Trung
  const d2 = await (async () => { await page.getByTestId('design-new-polaroid').click(); const d = page.getByTestId('design-tool'); await expect(d).toBeVisible(); return d; })();
  await d2.getByTestId('design-size').selectOption({ index: 1 });
  await d2.getByTestId('design-pick').locator('input').setInputFiles(PHOTOS[0]);
  await uploaded(d2);
  await d2.getByTestId('design-caption').fill('芽庄之旅');
  await d2.getByTestId('design-save').click();
  await expect(page.getByTestId('design-card')).toHaveCount(2);
  await expect(page.locator('#barCount')).toContainText('Polaroid mini');
  if (info.project.name === 'phone-375' || info.project.name === 'desktop-1366') {
    await placeOrder(page, 'Khách Polaroid');
    await expect(page.getByTestId('items')).toContainText('POLAROID · “芽庄之旅”');
    const rows = query("SELECT product_type, params FROM order_items ORDER BY id");
    expect(rows.map((r) => r.product_type)).toEqual(['polaroid', 'polaroid']);
    expect(rows.map((r) => JSON.parse(r.params).caption)).toEqual(['Kỷ niệm Nha Trang 2026', '芽庄之旅']);
    expect(JSON.parse(rows[0].params).font).toBe('serif');
    // ảnh tải lên cho polaroid không lẫn vào ảnh in thường
    expect(query("SELECT DISTINCT kind FROM order_photos").map((r) => r.kind)).toEqual(['part']);
  }
  expect(errors).toEqual([]);
});

test('SPEC 6 · collage 4 ô: chọn bố cục, tải 4 ảnh, chọn ô, phóng, đổi chỗ, khoảng cách, bo góc, nền, chú thích; khôi phục sau tải lại trang; đặt đơn', async ({ page }, info) => {
  const errors = watchErrors(page);
  const dlg = await openTool(page, 'collage');
  await dlg.locator('[data-layout]').nth(2).click(); // lưới 4 ô
  await expect(dlg.getByTestId('design-cell')).toHaveCount(4);
  await dlg.getByTestId('design-pick').locator('input').setInputFiles(PHOTOS);
  await uploaded(dlg);
  await expect(dlg.getByTestId('design-cell').locator('img')).toHaveCount(4);
  // chọn ô 2 bằng nút, phóng bằng bàn phím trên khung, đổi chỗ với ô 3
  await dlg.getByTestId('design-cell').nth(1).click();
  await expect(dlg.getByTestId('design-cell').nth(1)).toHaveAttribute('aria-pressed', 'true');
  await dlg.getByTestId('design-stage').focus();
  await page.keyboard.press('+');
  await page.keyboard.press('ArrowRight');
  await dlg.getByTestId('design-swap').click();
  await expect(dlg.getByTestId('design-cell').nth(2)).toHaveAttribute('aria-pressed', 'true');
  // chạm vào khung chọn ô 1
  await dlg.getByTestId('design-stage').scrollIntoViewIfNeeded();
  const box = await dlg.getByTestId('design-stage').boundingBox();
  await page.mouse.click(box.x + box.width * 0.25, box.y + box.height * 0.2);
  await expect(dlg.getByTestId('design-cell').nth(0)).toHaveAttribute('aria-pressed', 'true');
  await dlg.getByTestId('design-gap').fill('3');
  await dlg.getByTestId('design-radius').fill('1.5');
  await dlg.locator('[data-bg="#f4efe6"]').click();
  await dlg.getByTestId('design-caption').fill('Hè 2026 · Нячанг');
  await noOverflow(page, dlg);
  await dlg.getByTestId('design-preview').click();
  await expect(dlg.getByTestId('design-preview-img')).toBeVisible({ timeout: 20000 });
  await dlg.getByTestId('design-save').click();
  await expect(dlg).toHaveCount(0);
  await expect(page.getByTestId('design-card')).toContainText('4');
  // tải lại trang: sản phẩm còn nguyên, sửa lại được
  await page.reload();
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.getByTestId('design-card')).toHaveCount(1);
  await page.getByTestId('design-edit').click();
  const d2 = page.getByTestId('design-tool');
  await expect(d2.getByTestId('design-cell').locator('img')).toHaveCount(4);
  await expect(d2.getByTestId('design-caption')).toHaveValue('Hè 2026 · Нячанг');
  await d2.getByTestId('design-save').click();
  await expect(d2).toHaveCount(0);
  if (info.project.name === 'phone-375' || info.project.name === 'desktop-1366') {
    await placeOrder(page, 'Khách Collage');
    await expect(page.getByTestId('items')).toContainText('ẢNH GHÉP');
    const p = JSON.parse(query("SELECT params FROM order_items")[0].params);
    expect(p.cells.length).toBe(4);
    expect([p.gap, p.radius, p.bg, p.caption]).toEqual([3, 1.5, '#f4efe6', 'Hè 2026 · Нячанг']);
    expect(query("SELECT COUNT(*) n FROM order_photos")[0].n).toBe(4);
  }
  expect(errors).toEqual([]);
});

test('SPEC 7 · sticker tròn: chọn hình dạng, số lượng, giỏ tính đúng tiền, đặt đơn', async ({ page }, info) => {
  const errors = watchErrors(page);
  const dlg = await openTool(page, 'sticker');
  await dlg.getByTestId('design-shape-circle').click();
  await expect(dlg.getByTestId('design-shape-circle')).toHaveAttribute('aria-checked', 'true');
  await dlg.getByTestId('design-pick').locator('input').setInputFiles(FACE);
  await uploaded(dlg);
  await noOverflow(page, dlg);
  await dlg.getByTestId('design-save').click();
  await expect(dlg).toHaveCount(0);
  const card = page.getByTestId('design-card');
  await card.locator('[data-dinc]').click();
  await card.locator('[data-dinc]').click();
  await expect(card.getByTestId('design-qty')).toHaveText('3');
  await page.getByTestId('next').click();
  await expect(page.getByTestId('design-cart-row')).toHaveCount(1);
  await expect(page.getByTestId('design-cart-row').getByTestId('line-total')).toHaveText('12.000 ₫'); // 3 × Sticker 3×3 (4.000)
  await noHorizontalScroll(page);
  if (info.project.name === 'phone-375' || info.project.name === 'desktop-1366') {
    await page.getByTestId('pickup').click();
    await page.locator('.slot').first().click();
    await page.fill('#name', 'Khách Sticker');
    await page.fill('#phone', '0905 777 888');
    await page.getByTestId('next').click();
    await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
    await expect(page.getByTestId('items')).toContainText('STICKER DECAL');
    const it = query("SELECT product_type, qty, media_id, params FROM order_items")[0];
    expect([it.product_type, +it.qty, +it.media_id]).toEqual(['sticker', 3, 2]);
    expect(JSON.parse(it.params).shape).toBe('circle');
  }
  expect(errors).toEqual([]);
});

test('SPEC 11 · công cụ polaroid / collage / sticker bằng tiếng Trung, Nga, Hàn không tràn ngang ở 320 px; mở thẳng từ trang chủ', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-320', 'chỉ cần màn hình hẹp nhất');
  const errors = watchErrors(page);
  for (const lang of ['zh', 'ru', 'ko']) {
    for (const type of ['polaroid', 'collage', 'sticker']) {
      const dlg = await openTool(page, type, '/dat-in?lang=' + lang);
      await noOverflow(page, dlg);
      await page.keyboard.press('Escape');
      await expect(dlg).toHaveCount(0);
    }
  }
  await page.goto('/?lang=vi');
  await page.getByTestId('home-design-collage').click();
  await expect(page.getByTestId('design-tool')).toBeVisible();
  await expect(page.getByTestId('design-cell')).toHaveCount(2);
  expect(errors).toEqual([]);
});
