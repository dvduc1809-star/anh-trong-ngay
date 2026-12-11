// Giai đoạn 2: đơn nhiều khổ, chọn nhiều ảnh, giỏ, giá theo bậc, mã giảm giá, admin sản phẩm & khuyến mãi.
const { test, expect } = require('@playwright/test');
const path = require('path');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

const FX = (f) => path.join(__dirname, 'fixtures', f);

async function upload(page, files) {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', files);
  await expect(page.locator('.ph')).toHaveCount(files.length);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
}

test.beforeEach(() => php('e2e-reset.php'));

test('SPEC 19.2 · đơn 3 khổ từ JPEG, PNG, HEIC + mã giảm giá + VietQR + tiền về → đã nhận tiền', async ({ page, request }) => {
  php('e2e-coupon.php');
  const errors = watchErrors(page);
  await upload(page, [FX('land.jpg'), FX('square.png'), FX('iphone.heic')]);
  await noHorizontalScroll(page);

  // ảnh 2 → 13×18 (cửa sổ khổ & số tấm của ảnh)
  await page.locator('.ph').nth(1).locator('[data-lines]').click();
  const dlg = page.getByRole('dialog');
  await dlg.locator('[data-l-size]').first().selectOption({ label: '13×18 · 10.000đ' });
  // thêm khổ 15×21 cho cùng ảnh, 2 tấm, ép plastic
  await dlg.locator('[data-l-add]').click();
  await expect(dlg.locator('.lline')).toHaveCount(2);
  const l2 = dlg.locator('.lline').nth(1);
  await l2.locator('[data-l-size]').selectOption({ label: '15×21 · 15.000đ' });
  await l2.locator('[data-l-inc]').click();
  await l2.locator('[data-l-addon]').click();
  await expect(l2.locator('[data-l-addon]')).toHaveAttribute('aria-checked', 'true');
  await noHorizontalScroll(page);
  await dlg.locator('.box > [data-close]').click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.locator('.ph').nth(1).locator('.linebtn small')).toHaveText('+1');

  // 10.000 (2 tấm 10×15) + 10.000 (13×18) + 2 × 17.000 (15×21 ép)
  await expect(page.locator('#barTotal')).toHaveText('54.000đ');
  await expect(page.locator('#barCount')).toContainText('13×18');

  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await expect(page.locator('.crow')).toHaveCount(4);
  await noHorizontalScroll(page);
  // mã sai rồi mã đúng
  await page.fill('#coupon', 'SAIMA');
  await page.getByTestId('coupon-apply').click();
  await expect(page.locator('#couponMsg')).toContainText('không đúng');
  await page.fill('#coupon', 'giam10');
  await page.getByTestId('coupon-apply').click();
  await expect(page.locator('#couponMsg')).toContainText('GIAM10');
  await expect(page.locator('#barLines')).toContainText('−5.400đ');
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Lê Văn Khách');
  await page.fill('#phone', '0905 765 432');
  await expect(page.locator('#nextLabel')).toContainText('48.600đ');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  await expect(page.getByTestId('amount')).toHaveText('48.600đ');
  await expect(page.getByTestId('items')).toContainText('2 × 15×21');
  await noHorizontalScroll(page);

  const r = await request.post('/api/webhook/sepay', { headers: { Authorization: 'Apikey k-test-123' }, data: { id: 801, transferType: 'in', accountNumber: '1234567890', transferAmount: 48600, content: 'IA0001' } });
  expect((await r.json()).result).toBe('paid');
  await expect(page.getByTestId('status')).toHaveText('Đã nhận tiền, chờ in', { timeout: 15000 });
  expect(errors).toEqual([]);
});

test('chọn nhiều ảnh → áp dụng một lần; gợi ý bậc giá; sửa và xoá trong giỏ', async ({ page }) => {
  await upload(page, [FX('land.jpg'), FX('port.jpg'), FX('square.png')]);
  await page.getByTestId('select').click();
  await page.locator('.ph').nth(0).locator('[data-crop]').click();
  await page.locator('.ph').nth(2).locator('[data-crop]').click();
  const ap = page.locator('#applyBox');
  await expect(ap).toContainText('Đã chọn 2 ảnh');
  await ap.locator('[data-ap-size]').selectOption({ label: '10×15 · 5.000đ' });
  for (let i = 0; i < 7; i++) await ap.locator('[data-ap-inc]').click();
  await expect(ap.locator('[data-ap-qty]')).toHaveText('8');
  await noHorizontalScroll(page);
  await ap.locator('[data-ap-go]').click();
  await expect(ap).toBeHidden();
  await expect(page.locator('.ph').nth(0).locator('[data-qty]')).toHaveText('8');
  await expect(page.locator('.ph').nth(1).locator('[data-qty]')).toHaveText('1');
  // 17 tấm 10×15 → gợi ý thêm 3 tấm để được 4.500đ
  await expect(page.getByTestId('tier-hint')).toContainText('Thêm 3 tấm 10×15');
  await page.locator('.ph').nth(1).locator('[data-inc]').click();
  await page.locator('.ph').nth(1).locator('[data-inc]').click();
  await page.locator('.ph').nth(1).locator('[data-inc]').click();
  // 20 tấm × 4.500
  await expect(page.locator('#barTotal')).toHaveText('90.000đ');
  await expect(page.getByTestId('tier-hint')).toBeHidden(); // bậc kế tiếp còn xa (30 tấm) thì không gợi ý
  await page.getByTestId('next').click();
  const row = page.locator('.crow').first();
  await row.locator('[data-c-dec]').click();
  await expect(page.locator('#barLines')).toContainText('95.000đ'); // 19 tấm, về giá 5.000
  await page.locator('.crow').nth(1).locator('[data-c-del]').click();
  await expect(page.locator('.crow')).toHaveCount(2);
  await noHorizontalScroll(page);
});

test('khôi phục sau khi tải lại: các dòng nhiều khổ và mã giảm giá', async ({ page }) => {
  php('e2e-coupon.php');
  await upload(page, [FX('land.jpg')]);
  await page.locator('.ph').first().locator('[data-lines]').click();
  await page.getByRole('dialog').locator('[data-l-add]').click();
  await page.getByRole('dialog').locator('.box > [data-close]').click();
  await page.getByTestId('next').click();
  await page.fill('#coupon', 'GIAM10');
  await page.getByTestId('coupon-apply').click();
  await expect(page.locator('#couponMsg')).toContainText('GIAM10');
  await page.waitForTimeout(400);
  await page.reload();
  await expect(page.locator('.ph')).toHaveCount(1);
  await expect(page.locator('.ph .linebtn small')).toHaveText('+1');
  await page.getByTestId('next').click();
  await expect(page.locator('#barLines')).toContainText('GIAM10');
});

test('admin: Sản phẩm & giá, Khuyến mãi dùng được trên màn hình này, không lỗi', async ({ page }) => {
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin/san-pham');
  await expect(page.locator('h1')).toHaveText('Sản phẩm & giá');
  await noHorizontalScroll(page);
  await page.locator('input[name="size[3][tiers]"]').fill('10=4.800; 30=4.200');
  await page.locator('#sizes button[type=submit]').click();
  await expect(page.getByTestId('flash')).toHaveText('Đã lưu.');
  await page.goto('/admin/khuyen-mai');
  await noHorizontalScroll(page);
  await page.fill('#form input[name=code]', 'he2027');
  await page.fill('#form input[name=value]', '20');
  await page.getByTestId('save-coupon').click();
  await expect(page.getByTestId('flash')).toContainText('HE2027');
  await page.goto('/');
  await expect(page.locator('.prices')).toContainText('TỪ 10 TẤM · 4.800');
  expect(errors.filter((e) => !/fonts\.(googleapis|gstatic)|ERR_/.test(e))).toEqual([]);
});
