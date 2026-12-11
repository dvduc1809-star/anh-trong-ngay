// Giai đoạn 5 (SPEC 11, 3.7, 3.8, 17 e2e 6 và 7): đủ 5 ngôn ngữ không tràn ngang, đổi ngôn ngữ, trả tiền mặt, biên nhận.
const { test, expect } = require('@playwright/test');
const path = require('path');
const { execFileSync } = require('child_process');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

const LANGS = { vi: 'vi', en: 'en', zh: 'zh-Hans', ru: 'ru', ko: 'ko' };
const FX = (f) => path.join(__dirname, 'fixtures', f);
const i18n = (...args) => String(execFileSync('php', [path.join(__dirname, '..', 'tests', 'e2e-i18n.php'), ...args])).trim();

test.beforeEach(() => php('e2e-reset.php'));

test('SPEC 17 e2e 7 · đổi đủ 5 ngôn ngữ ở mọi trang khách, không tràn ngang, không lỗi console', async ({ page }) => {
  const errors = watchErrors(page);
  const [, track] = i18n('paid').split(' ');
  const pages = ['/', '/dat-in', '/chinh-sach-rieng-tu', '/don/' + track, '/don/' + track + '/bien-nhan'];
  for (const [l, htmlLang] of Object.entries(LANGS)) {
    for (const p of pages) {
      await page.goto(p + '?lang=' + l);
      await expect(page.locator('html')).toHaveAttribute('lang', htmlLang);
      await noHorizontalScroll(page);
      // Chữ trên nút không bị cắt (tiếng Nga dài, chữ Hàn/Trung không ngắt)
      const clipped = await page.evaluate(() => [...document.querySelectorAll('.btn, .method, .langs summary')]
        .filter((b) => b.offsetParent !== null && b.scrollWidth > b.clientWidth + 1).map((b) => b.textContent.trim().slice(0, 40)));
      expect(clipped, `${l} ${p}: chữ trên nút bị cắt`).toEqual([]);
    }
  }
  // Trang đặt in đã khởi động xong ở ngôn ngữ cuối (tiếng Hàn) — chữ trên nút theo ngôn ngữ
  await page.goto('/dat-in?lang=ko');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.locator('#stepTitle')).toHaveText('인화 사이즈 선택');
  expect(errors).toEqual([]);
});

test('nút đổi ngôn ngữ: mở bằng bàn phím, chọn tiếng Nga, lựa chọn được nhớ', async ({ page }) => {
  await page.goto('/');
  await page.locator('.langs summary').focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.langs ul')).toBeVisible();
  await page.locator('.langs a[data-lang=ru]').click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'ru');
  await expect(page.locator('h1')).toContainText('Печать фото');
  await noHorizontalScroll(page);
  await page.goto('/dat-in');
  await expect(page.locator('html')).toHaveAttribute('lang', 'ru', { timeout: 5000 });
});

test('khách Trung Quốc: khung giờ theo ngôn ngữ, ghi "越南时间", tiền kiểu Việt Nam', async ({ page }) => {
  await page.goto('/dat-in?lang=zh');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
  await expect(page.locator('#barTotal')).toHaveText('5.000 ₫');
  await page.getByTestId('next').click();
  await page.getByTestId('pickup').click();
  await expect(page.locator('#slotNote')).toContainText('越南时间');
  await expect(page.locator('#days button').first()).toContainText('今天');
  await noHorizontalScroll(page);
});

test('SPEC 17 e2e 6 · trả tiền mặt (bật trong cài đặt): đặt đơn → trang đơn → nhân viên nhận tiền → biên nhận', async ({ page, request }) => {
  i18n('set', 'cash_enabled=1', 'cash_max_total=200000');
  const errors = watchErrors(page);
  await page.goto('/dat-in?lang=en');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
  await page.getByTestId('next').click();
  await expect(page.locator('#payBox')).toBeVisible();
  await expect(page.getByTestId('cash-tourist')).toContainText('Vietnamese bank');
  // Giao tận nơi: không trả tiền mặt được
  await page.getByTestId('ship').click();
  await expect(page.getByTestId('pay-cash')).toHaveAttribute('aria-disabled', 'true');
  await expect(page.locator('#payCashSub')).toHaveText('PICKUP ORDERS ONLY');
  await page.getByTestId('pay-cash').click({ force: true }); // nút đang aria-disabled: bấm vào chỉ hiện lý do
  await expect(page.locator('#errPay')).toHaveText('PICKUP ORDERS ONLY');
  await expect(page.getByTestId('pay-bank')).toHaveAttribute('aria-checked', 'true');
  await page.getByTestId('pickup').click();
  await page.getByTestId('pay-cash').click();
  await expect(page.getByTestId('pay-cash')).toHaveAttribute('aria-checked', 'true');
  await expect(page.locator('#nextLabel')).toContainText('Place order');
  await page.locator('.slot').first().click();
  await page.fill('#name', 'John Smith');
  await page.fill('#phone', '+44 7700 900123');
  await page.fill('#email', 'john@example.com');
  await page.getByTestId('contact-app').selectOption('whatsapp');
  await expect(page.getByTestId('contact-id')).toBeEnabled();
  await noHorizontalScroll(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  const track = page.url().split('/don/')[1];
  await expect(page.getByTestId('cash-due')).toContainText('5.000 ₫');
  await expect(page.getByTestId('cash-due')).toContainText('Vietnam time');
  await expect(page.locator('canvas#qr')).toHaveCount(0);
  await noHorizontalScroll(page);

  // Nhân viên / chủ tiệm nhận tiền mặt ở quầy
  await adminLogin(page);
  await page.goto('/admin');
  await page.locator('a', { hasText: 'John Smith' }).first().click();
  await expect(page.getByTestId('pay-method')).toContainText('Tiền mặt');
  await expect(page.getByTestId('contact-app')).toContainText('WhatsApp');
  await page.getByTestId('cash-collect').click();
  await expect(page.locator('.pill.done').first()).toBeVisible();

  await page.goto('/don/' + track + '?lang=en');
  await page.getByTestId('receipt-link').click();
  await expect(page.getByTestId('receipt')).toBeVisible();
  await expect(page.getByTestId('not-vat')).toContainText('not a VAT invoice');
  await expect(page.getByTestId('receipt')).toContainText('Cash at the shop');
  await noHorizontalScroll(page);
  const pdf = await request.get(await page.getByTestId('receipt-pdf').getAttribute('href'));
  expect(pdf.status()).toBe(200);
  expect(pdf.headers()['content-type']).toBe('application/pdf');
  expect(errors).toEqual([]);
});

test('trả tiền mặt TẮT (mặc định): không hiện lựa chọn tiền mặt', async ({ page }) => {
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
  await page.getByTestId('next').click();
  await page.getByTestId('pickup').click();
  await expect(page.locator('#payBox')).toBeHidden();
  await expect(page.locator('#nextLabel')).toContainText('Thanh toán');
});
