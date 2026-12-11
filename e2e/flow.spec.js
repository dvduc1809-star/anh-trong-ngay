// Test trình duyệt: luồng khách đặt in, thanh toán, theo dõi; trang admin.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');

const FX = (f) => path.join(__dirname, 'fixtures', f);
const reset = () => execFileSync('php', [path.join(__dirname, '..', 'tests', 'e2e-reset.php')]);

/** Bắt lỗi JavaScript và lỗi console (bỏ qua font Google bị chặn trong môi trường test). */
function watchErrors(page) {
  const errors = [];
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  page.on('console', (m) => {
    if (m.type() !== 'error') return;
    const t = m.text();
    if (/fonts\.(googleapis|gstatic)\.com|ERR_TUNNEL|net::ERR/.test(t) || /fonts/.test(m.location().url || '')) return;
    errors.push('console: ' + t);
  });
  return errors;
}

async function noHorizontalScroll(page) {
  const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(over, 'không có thanh cuộn ngang').toBeLessThanOrEqual(0);
}

/** Không có chữ trên nút bị xuống dòng hoặc tràn ra ngoài nút. */
async function noWrappedButtons(page) {
  const bad = await page.evaluate(() => {
    const out = [];
    document.querySelectorAll('.btn, .size, .slot, .method, .seg button, .copy, .tabs a').forEach((el) => {
      if (!el.offsetParent) return;
      const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
      let n;
      while ((n = walker.nextNode())) {
        if (!n.textContent.trim()) continue;
        const r = document.createRange(); r.selectNodeContents(n);
        const tops = new Set(Array.from(r.getClientRects()).map((x) => Math.round(x.top)));
        if (tops.size > 1) out.push('xuống dòng: ' + n.textContent.trim().slice(0, 40));
      }
      if (el.scrollWidth > el.clientWidth + 1) out.push('tràn: ' + el.textContent.trim().slice(0, 40));
      const rc = el.getBoundingClientRect();
      if (rc.right > window.innerWidth + 1 || rc.left < -1) out.push('ra ngoài màn hình: ' + el.textContent.trim().slice(0, 40));
    });
    return out;
  });
  expect(bad, 'nút bị tràn / xuống dòng').toEqual([]);
}

async function openOrder(page, url = '/dat-in') {
  await page.goto(url);
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
}

async function fillStep1(page, files) {
  await openOrder(page);
  await page.setInputFiles('#file', files);
  await expect(page.locator('.ph')).toHaveCount(files.length);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
}

async function fillStep2(page) {
  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Nguyễn Thu Hà');
  await page.fill('#phone', '0905 123 456');
}

test.beforeEach(() => reset());

test('trang chủ: đủ nội dung, không lỗi, không tràn ngang', async ({ page }) => {
  const errors = watchErrors(page);
  await page.goto('/');
  await expect(page.locator('h1')).toContainText('In ảnh từ điện thoại');
  await expect(page.locator('.prices .row')).toHaveCount(6);
  await noHorizontalScroll(page);
  await noWrappedButtons(page);
  await page.getByTestId('cta').click();
  await expect(page).toHaveURL(/\/dat-in$/);
  expect(errors).toEqual([]);
});

test('đặt in trọn luồng: tải ảnh (JPEG, PNG, HEIC), chỉnh, thanh toán, tự cập nhật khi nhận tiền', async ({ page, request }) => {
  const errors = watchErrors(page);
  await fillStep1(page, [FX('land.jpg'), FX('port.jpg'), FX('square.png'), FX('iphone.heic')]);
  await noHorizontalScroll(page);
  // cỡ 13×18
  await page.locator('.size', { hasText: '13×18' }).click();
  await expect(page.locator('.size', { hasText: '13×18' })).toHaveAttribute('aria-pressed', 'true');
  // tăng số tấm ảnh 1 lên 3
  const first = page.locator('.ph').first();
  await first.locator('[data-inc]').click();
  await first.locator('[data-inc]').click();
  await expect(first.locator('[data-qty]')).toHaveText('3');
  // ép plastic (áp dụng cho mọi ảnh vì chưa chọn ảnh nào)
  const lam = page.locator('[data-addon="1"]');
  await lam.click();
  await expect(lam).toHaveAttribute('aria-checked', 'true');
  // 6 tấm × (10.000 + 2.000)
  await expect(page.locator('#barTotal')).toHaveText('72.000đ');
  // căn khung ảnh 2: kéo ảnh rồi bấm Xong
  await page.locator('.ph').nth(1).locator('[data-crop]').click();
  const stage = page.locator('[data-stage]');
  await expect(stage).toBeVisible();
  await page.locator('[data-zoom]').fill('2');
  const box = await stage.boundingBox();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 + 40, box.y + box.height / 2 + 30, { steps: 5 });
  await page.mouse.up();
  await page.locator('[data-done]').click();
  await expect(stage).toHaveCount(0);
  await noWrappedButtons(page);

  await fillStep2(page);
  await noHorizontalScroll(page);
  await noWrappedButtons(page);
  await expect(page.locator('#nextLabel')).toContainText('72.000đ');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  await expect(page.getByTestId('amount')).toHaveText('72.000đ');
  await expect(page.getByTestId('content')).toHaveText('IA0001');
  // mã QR đã được vẽ (có điểm đen)
  const dark = await page.locator('#qr').evaluate((c) => {
    const d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data; let n = 0;
    for (let i = 0; i < d.length; i += 4) if (d[i] < 50) n++; return n;
  });
  expect(dark).toBeGreaterThan(1000);
  await noHorizontalScroll(page);

  // ngân hàng báo tiền về → trang tự chuyển sang "đã nhận tiền"
  const r = await request.post('/api/webhook/sepay', { headers: { Authorization: 'Apikey k-test-123' }, data: { id: 501, transferType: 'in', accountNumber: '1234567890', transferAmount: 72000, content: 'NGUYEN THU HA IA0001' } });
  expect((await r.json()).result).toBe('paid');
  await expect(page.getByTestId('status')).toHaveText('Đã nhận tiền, chờ in', { timeout: 15000 });
  expect(errors).toEqual([]);
});

test('T03 · ảnh nhỏ in khổ lớn hiện cảnh báo mờ', async ({ page }) => {
  await fillStep1(page, [FX('small.jpg')]);
  await page.locator('.size', { hasText: '6×9' }).click();
  await expect(page.getByTestId('lowres')).toHaveCount(0);
  await page.locator('.size', { hasText: 'A4' }).click();
  await expect(page.getByTestId('lowres')).toHaveCount(1);
});

test('T02 · mạng chập chờn: ảnh tải lỗi tự gửi lại', async ({ page }) => {
  let fails = 2;
  await page.route('**/photos', (route) => {
    if (fails > 0) { fails--; return route.abort('connectionreset'); }
    return route.continue();
  });
  await fillStep1(page, [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0);
  expect(fails).toBe(0);
  await expect(page.getByTestId('next')).toBeEnabled();
});

test('file không phải ảnh bị báo lỗi, không chặn ảnh khác', async ({ page }) => {
  await openOrder(page);
  await page.setInputFiles('#file', [FX('land.jpg'), FX('not-image.jpg')]);
  await expect(page.locator('.overlay.fail')).toHaveCount(1, { timeout: 20000 });
  await expect(page.locator('.ph').first().locator('.overlay')).toHaveCount(0, { timeout: 20000 });
  await page.locator('.ph').nth(1).locator('[data-remove]').click();
  await expect(page.locator('.ph')).toHaveCount(1);
  await expect(page.getByTestId('next')).toBeEnabled();
});

test('bước 2: báo lỗi từng ô khi thiếu thông tin', async ({ page }) => {
  await fillStep1(page, [FX('land.jpg')]);
  await page.getByTestId('next').click();
  await page.getByTestId('next').click();
  await expect(page.locator('#errMethod')).toBeVisible();
  await expect(page.locator('#errSlot')).toBeVisible();
  await expect(page.locator('#fName .msg')).toBeVisible();
  await expect(page.locator('#fPhone .msg')).toBeVisible();
  await page.getByTestId('ship').click();
  await page.getByTestId('next').click();
  await expect(page.locator('#errZone')).toBeVisible();
  await expect(page.locator('#fAddress .msg')).toBeVisible();
  await page.locator('[data-zone]').first().click();
  await expect(page.locator('#nextLabel')).toContainText('20.000đ'); // 5.000 + phí 15.000
  // nút quay lại đưa về bước 1, ảnh vẫn còn
  await page.goBack();
  await expect(page.locator('#step1')).toBeVisible();
  await expect(page.locator('.ph')).toHaveCount(1);
});

test('tải lại trang giữa chừng: ảnh và lựa chọn được khôi phục', async ({ page }) => {
  await fillStep1(page, [FX('land.jpg'), FX('port.jpg')]);
  await page.locator('.size', { hasText: '15×21' }).click();
  await page.locator('.ph').first().locator('[data-inc]').click();
  await page.waitForTimeout(400);
  await page.reload();
  await expect(page.locator('.ph')).toHaveCount(2);
  await expect(page.locator('.size', { hasText: '15×21' })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.locator('.ph').first().locator('[data-qty]')).toHaveText('2');
  await expect(page.locator('#barTotal')).toHaveText('45.000đ');
});

test('T17 · tiếng Anh', async ({ page }) => {
  await page.goto('/?lang=en');
  await expect(page.locator('h1')).toHaveText('Print photos from your phone. Ready the same day.');
  await page.getByTestId('cta').click();
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.locator('#stepTitle')).toHaveText('Choose a print size');
  await page.setInputFiles('#file', [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
  await expect(page.locator('#barTotal')).toHaveText('5,000₫');
  await noWrappedButtons(page);
});

test('tra cứu đơn và giao diện hết hạn giữ chỗ', async ({ page }) => {
  await fillStep1(page, [FX('land.jpg')]);
  await fillStep2(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\//);
  const url = page.url();
  await page.goto('/');
  await page.fill('input[name=phone]', '+84905123456');
  await page.fill('input[name=code]', 'ia-0001');
  await page.locator('[data-testid=lookup] button').click();
  expect(page.url()).toBe(url);
  await page.goto('/');
  await page.fill('input[name=phone]', '0905999999');
  await page.fill('input[name=code]', 'IA-0001');
  await page.locator('[data-testid=lookup] button').click();
  await expect(page.locator('[role=alert]')).toContainText('Không tìm thấy');
});

test('admin: đăng nhập, xác nhận tiền, in, tải zip, giao, cài đặt', async ({ page, request }) => {
  const errors = watchErrors(page);
  await fillStep1(page, [FX('land.jpg'), FX('small.jpg')]);
  await fillStep2(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\//);

  await page.goto('/admin');
  await expect(page).toHaveURL(/\/admin\/login$/);
  await page.fill('input[name=username]', 'admin');
  await page.fill('input[name=password]', 'mat-khau-dung-123');
  await page.locator('button[type=submit]').click();
  await expect(page.locator('h1')).toHaveText('Đơn hàng');
  await noHorizontalScroll(page);
  page.on('dialog', (d) => d.accept());
  await page.getByRole('link', { name: 'Nguyễn Thu Hà' }).click();
  await expect(page.locator('.badge-warn')).toHaveCount(1);
  await page.getByTestId('next').click();
  await expect(page.getByTestId('flash')).toContainText('Cần in');
  await page.getByTestId('next').click();
  await expect(page.getByTestId('flash')).toContainText('Đang in');
  const dl = page.waitForEvent('download');
  await page.getByTestId('zip').click();
  const file = await dl;
  expect(file.suggestedFilename()).toBe('IA0001_10x15.zip');
  await page.getByTestId('next').click();
  await expect(page.getByTestId('flash')).toContainText('Cắt & đóng gói');
  await page.getByTestId('next').click();
  await expect(page.getByTestId('flash')).toContainText('Sẵn sàng');
  await page.getByTestId('next').click();
  await expect(page.getByTestId('flash')).toContainText('Hoàn tất');

  await page.goto('/admin/cai-dat');
  await noHorizontalScroll(page);
  await page.getByTestId('toggle-accepting').click();
  await expect(page.getByTestId('flash')).toHaveText('Đã lưu.');
  await page.goto('/');
  await expect(page.locator('.notice')).toContainText('tạm ngưng nhận đơn');
  expect(errors).toEqual([]);
});

test('đặt nhiều khổ: 3 khổ từ JPEG, PNG, HEIC + mã giảm giá + VietQR + tiền về (SPEC 19.2)', async ({ page, request }) => {
  const errors = watchErrors(page);
  await fillStep1(page, [FX('land.jpg'), FX('square.png'), FX('iphone.heic')]);
  // ảnh 1: thêm dòng 13×18 bên cạnh dòng 10×15 mặc định
  const ph = page.locator('.ph');
  await ph.nth(0).locator('[data-addline]').click();
  await page.locator('.menu [data-pick]', { hasText: '13×18' }).click();
  await expect(ph.nth(0).locator('.ln')).toHaveCount(2);
  // ảnh 3: đổi khổ sang 15×21
  await ph.nth(2).locator('[data-lsize]').click();
  await page.locator('.menu [data-pick]', { hasText: '15×21' }).click();
  await expect(ph.nth(2).locator('[data-lsize]')).toContainText('15×21');
  // chọn ảnh 2 rồi đặt 3 tấm mỗi ảnh đã chọn
  await ph.nth(1).locator('[data-sel]').click();
  await expect(page.locator('#targetLabel')).toContainText('1');
  await page.locator('[data-binc]').click();
  await page.locator('[data-binc]').click();
  await expect(ph.nth(1).locator('[data-qty]')).toHaveText('3');
  await page.locator('#selClear').click();
  // 1×10×15 + 3×10×15 + 1×13×18 + 1×15×21 = 20.000 + 10.000 + 15.000
  await expect(page.locator('#barTotal')).toHaveText('45.000đ');
  await expect(page.locator('#barCount')).toContainText('6 TẤM');
  await noHorizontalScroll(page);
  await noWrappedButtons(page);

  await page.getByTestId('next').click();
  await expect(page.locator('#step2')).toBeVisible();
  await expect(page.locator('#cartBody tr')).toHaveCount(4);
  await page.fill('#coupon', 'giam10');
  await page.getByTestId('coupon-apply').click();
  await expect(page.locator('#couponMsg')).toContainText('GIAM10');
  await expect(page.locator('#barLines')).toContainText('4.500đ');
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Lê Minh Anh');
  await page.fill('#phone', '0912 345 678');
  await expect(page.locator('#nextLabel')).toContainText('40.500đ');
  await noHorizontalScroll(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  await expect(page.getByTestId('amount')).toHaveText('40.500đ');
  const r = await request.post('/api/webhook/sepay', { headers: { Authorization: 'Apikey k-test-123' }, data: { id: 901, transferType: 'in', accountNumber: '1234567890', transferAmount: 40500, content: 'IA0001' } });
  expect((await r.json()).result).toBe('paid');
  await expect(page.getByTestId('status')).toHaveText('Đã nhận tiền, chờ in', { timeout: 15000 });
  await expect(page.getByTestId('items').locator('tr')).toHaveCount(4);
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});

test('mã giảm giá sai báo rõ lý do; gợi ý bậc giá; đơn của tôi trên trang chủ; in lại đơn', async ({ page, request }) => {
  await fillStep1(page, [FX('land.jpg')]);
  const first = page.locator('.ph').first();
  for (let i = 0; i < 16; i++) await first.locator('[data-inc]').click();
  await expect(page.getByTestId('tier-hint')).toContainText('Thêm 3 tấm 10×15');
  await page.getByTestId('next').click();
  await page.fill('#coupon', 'KHONGCO');
  await page.getByTestId('coupon-apply').click();
  await expect(page.locator('#couponMsg')).toContainText('Không có mã này');
  await page.locator('#couponRemove').click();
  await expect(page.locator('#couponMsg')).toBeHidden();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await page.fill('#name', 'Nguyễn Thu Hà');
  await page.fill('#phone', '0905 123 456');
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\//);
  const url = page.url();
  await page.waitForFunction(() => (localStorage.getItem('atn_orders_v1') || '').indexOf('IA-0001') !== -1);
  await request.post('/api/webhook/sepay', { headers: { Authorization: 'Apikey k-test-123' }, data: { id: 902, transferType: 'in', accountNumber: '1234567890', transferAmount: 85000, content: 'IA0001' } });
  await page.goto('/');
  await expect(page.getByTestId('my-orders')).toContainText('IA-0001');
  await page.getByTestId('my-orders').locator('a').first().click();
  expect(page.url()).toBe(url);
  await page.getByTestId('reorder').click();
  await expect(page).toHaveURL(/\/dat-in$/);
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await expect(page.locator('.ph')).toHaveCount(1);
  await expect(page.locator('.ph [data-qty]').first()).toHaveText('17');
});

test('ảnh trùng: cảnh báo và bỏ ảnh trùng bằng một nút', async ({ page }) => {
  await fillStep1(page, [FX('land.jpg'), FX('port.jpg'), FX('land.jpg')]);
  await expect(page.getByTestId('dup')).toBeVisible();
  await expect(page.locator('#dupText')).toContainText('1');
  await page.locator('#dupRemove').click();
  await expect(page.locator('.ph')).toHaveCount(2);
  await expect(page.getByTestId('dup')).toBeHidden();
});
