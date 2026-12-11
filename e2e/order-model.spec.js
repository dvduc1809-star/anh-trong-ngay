// Giai đoạn 2: đơn nhiều khổ, chọn nhiều ảnh, giá bậc, giỏ hàng, mã giảm giá, in lại, "Đơn của tôi", ảnh trùng.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { watchErrors, noHorizontalScroll } = require('./helpers');

const FX = (f) => path.join(__dirname, 'fixtures', f);
const php = (...args) => execFileSync('php', [path.join(__dirname, '..', 'tests', args[0]), ...args.slice(1)]);

async function upload(page, files) {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', files);
  await expect(page.locator('.ph')).toHaveCount(files.length);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
}
async function receive(page) {
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Lê Minh Anh');
  await page.fill('#phone', '0905 222 333');
}
async function pay(request, amount, id) {
  const r = await request.post('/api/webhook/sepay', { headers: { Authorization: 'Apikey k-test-123' }, data: { id, transferType: 'in', accountNumber: '1234567890', transferAmount: amount, content: 'LE MINH ANH IA0001' } });
  return (await r.json()).result;
}

test.beforeEach(() => php('e2e-reset.php'));

test('SPEC 19.2 · đơn 3 khổ từ JPEG, PNG, HEIC + mã giảm giá → VietQR → tiền về tự chuyển "đã nhận tiền"', async ({ page, request }) => {
  php('e2e-coupon.php', 'GIAM10', 'percent', '10');
  const errors = watchErrors(page);
  await upload(page, [FX('land.jpg'), FX('square.png'), FX('iphone.heic')]);
  await noHorizontalScroll(page);
  // ảnh 2: đổi sang 13×18 trong hộp thoại các khổ
  await page.locator('.ph').nth(1).locator('[data-line]').first().click();
  const dlg = page.getByRole('dialog');
  await expect(dlg).toBeVisible();
  await dlg.locator('select[data-f=size]').first().selectOption({ label: '13×18 · 10.000\u00a0₫' });
  await dlg.locator('[data-close].btn').click();
  await expect(page.locator('.ph').nth(1).locator('[data-line]')).toHaveText(['13×18 ×1']);
  // ảnh 3: thêm một khổ khác (dòng mới mặc định là khổ đầu tiên chưa dùng: 6×9), tăng lên 2 tấm
  await page.locator('.ph').nth(2).locator('[data-addline]').click();
  await expect(dlg.locator('.lrow')).toHaveCount(2);
  await dlg.locator('.lrow').nth(1).locator('[data-f=inc]').click();
  await page.keyboard.press('Escape');
  await expect(dlg).toHaveCount(0);
  await expect(page.locator('.ph').nth(2).locator('[data-line]')).toHaveText(['10×15 ×1', '6×9 ×2']);
  await expect(page.locator('#barCount')).toHaveText('6×9: 2 · 10×15: 2 · 13×18: 1');
  // 2×3.000 + 2×5.000 + 10.000
  await expect(page.locator('#barTotal')).toHaveText('26.000 ₫');
  await noHorizontalScroll(page);

  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await expect(page.locator('.crow')).toHaveCount(4);
  await page.fill('#coupon', 'giam10');
  await page.getByTestId('coupon-apply').click();
  await expect(page.getByTestId('coupon-msg')).toContainText('GIAM10');
  await expect(page.getByTestId('coupon-msg')).toContainText('2.600 ₫');
  await receive(page);
  await expect(page.locator('#nextLabel')).toContainText('23.400 ₫');
  await noHorizontalScroll(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  await expect(page.getByTestId('amount')).toHaveText('23.400 ₫');
  await expect(page.locator('[data-testid=items] .it')).toHaveCount(4);
  expect(await pay(request, 23400, 901)).toBe('paid');
  await expect(page.getByTestId('status')).toHaveText('Đã nhận tiền, chờ in', { timeout: 15000 });
  expect(errors).toEqual([]);
});

test('mã giảm giá sai báo rõ lý do; bỏ mã thì giá trở lại', async ({ page }) => {
  await upload(page, [FX('land.jpg')]);
  await page.getByTestId('next').click();
  await page.fill('#coupon', 'KHONGCO');
  await page.keyboard.press('Enter');
  await expect(page.getByTestId('coupon-msg')).toHaveText('Mã không đúng. Kiểm tra lại chữ và số.');
  await page.locator('#couponDel').click();
  await expect(page.getByTestId('coupon-msg')).toBeHidden();
  await receive(page);
  await expect(page.locator('#nextLabel')).toContainText('5.000 ₫');
});

test('chọn nhiều ảnh: áp khổ và số tấm cho ảnh đã chọn; gợi ý bậc giá', async ({ page }) => {
  await upload(page, [FX('land.jpg'), FX('port.jpg'), FX('square.png')]);
  await page.getByTestId('select').click();
  await page.locator('.ph').nth(0).locator('[data-pick]').click();
  await page.locator('.ph').nth(2).locator('[data-pick]').click();
  await expect(page.locator('#applyTo')).toHaveText('ÁP DỤNG CHO 2 ẢNH ĐÃ CHỌN');
  await page.locator('.size', { hasText: '9×12' }).click();
  for (let i = 0; i < 7; i++) await page.locator('#selInc').click();
  await page.getByTestId('select').click();
  await expect(page.locator('.ph').nth(0).locator('[data-line]')).toHaveText(['9×12 ×8']);
  await expect(page.locator('.ph').nth(1).locator('[data-line]')).toHaveText(['10×15 ×1']);
  await expect(page.locator('.ph').nth(2).locator('[data-line]')).toHaveText(['9×12 ×8']);
  await expect(page.getByTestId('tier-hint')).toBeHidden();
  // 10×15: 1 → 17 tấm: còn 3 tấm nữa tới giá 4.500
  for (let i = 0; i < 16; i++) await page.locator('.ph').nth(1).locator('[data-inc]').click();
  await expect(page.getByTestId('tier-hint')).toHaveText('Thêm 3 tấm 10×15 nữa để được 4.500 ₫/tấm');
  for (let i = 0; i < 3; i++) await page.locator('.ph').nth(1).locator('[data-inc]').click();
  await expect(page.locator('#barTotal')).toHaveText(String(16 * 4000 + 20 * 4500).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ' ₫');
  await noHorizontalScroll(page);
});

test('giỏ hàng bước 2: đổi số tấm, bỏ dòng ngay tại bảng', async ({ page }) => {
  await upload(page, [FX('land.jpg'), FX('port.jpg')]);
  await page.getByTestId('next').click();
  await expect(page.locator('.crow')).toHaveCount(2);
  await page.locator('.crow').first().locator('[data-cinc]').click();
  await expect(page.locator('.crow').first().locator('[data-cqty]')).toHaveText('2');
  await expect(page.locator('.crow').first().getByTestId('line-total')).toHaveText('10.000 ₫');
  await page.locator('.crow').nth(1).locator('[data-cdel]').click();
  await expect(page.locator('.crow')).toHaveCount(1);
  await receive(page);
  await expect(page.locator('#nextLabel')).toContainText('10.000 ₫');
  await page.goBack();
  await expect(page.locator('.ph')).toHaveCount(1);
});

test('ảnh trùng: cảnh báo và bỏ ảnh trùng', async ({ page }) => {
  await upload(page, [FX('land.jpg'), FX('port.jpg'), FX('land.jpg')]);
  await expect(page.getByTestId('dup')).toHaveCount(1);
  await expect(page.locator('#dupText')).toHaveText('Có 1 ảnh có vẻ bị trùng với ảnh khác.');
  await page.getByTestId('dup-remove').click();
  await expect(page.locator('.ph')).toHaveCount(2);
  await expect(page.locator('#dupNote')).toBeHidden();
});

test('"In lại đơn này" và "Đơn của tôi" trên trang chủ', async ({ page, request }) => {
  await upload(page, [FX('land.jpg')]);
  await page.locator('.ph').first().locator('[data-inc]').click();
  await page.getByTestId('next').click();
  await receive(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\//);
  await page.waitForLoadState('load');
  expect(await pay(request, 10000, 902)).toBe('paid');
  await page.goto('/');
  await expect(page.locator('#don-cua-toi')).toBeVisible();
  await expect(page.locator('.myorder')).toContainText('IA-0001');
  await expect(page.locator('.myorder')).toContainText('Đã nhận tiền, chờ in');
  await page.locator('.myorder').click();
  await page.getByTestId('reorder').click();
  await expect(page).toHaveURL(/\/dat-in$/);
  await expect(page.locator('.ph')).toHaveCount(1);
  await expect(page.locator('.ph [data-line]')).toHaveText(['10×15 ×2']);
  await expect(page.locator('#barTotal')).toHaveText('10.000 ₫');
});

test('320px: giao diện chọn nhiều, hộp thoại khổ, giỏ hàng không tràn ngang', async ({ page }, info) => {
  test.skip(info.project.name !== 'phone-320', 'chỉ kiểm ở màn hình nhỏ nhất');
  await upload(page, [FX('land.jpg'), FX('port.jpg')]);
  await page.getByTestId('select').click();
  await noHorizontalScroll(page);
  await page.getByTestId('select').click();
  await page.locator('.ph').first().locator('[data-addline]').click();
  await noHorizontalScroll(page);
  await page.keyboard.press('Escape');
  await page.getByTestId('next').click();
  await page.fill('#coupon', 'X');
  await noHorizontalScroll(page);
});
