// Giai đoạn 8 (SPEC 3.7, 10): chọn kênh thông báo khi đặt, bật Web Push ở trang theo dõi (iPhone: hướng dẫn thêm vào MH chính),
// admin tự làm mới mỗi 15 giây + "ting" + thông báo trình duyệt, trang admin Thông báo ở mọi cỡ màn hình.
const { test, expect } = require('@playwright/test');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

const FX = (f) => path.join(__dirname, 'fixtures', f);
const ntf = (...args) => String(execFileSync('php', [path.join(__dirname, '..', 'tests', 'e2e-notify.php'), ...args])).trim();
const query = (sql) => JSON.parse(String(execFileSync('php', [path.join(__dirname, '..', 'tests', 'e2e-query.php'), sql])));
const b64url = (buf) => buf.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

test.beforeEach(() => php('e2e-reset.php'));

test('trang đặt: kênh thông báo theo số điện thoại / email; lựa chọn được lưu vào đơn', async ({ page }) => {
  ntf('enable', 'sms', 'email');
  const errors = watchErrors(page);
  await page.goto('/dat-in');
  await expect(page.locator('#app[data-ready]')).toHaveCount(1);
  await page.setInputFiles('#file', [FX('land.jpg')]);
  await expect(page.locator('.ph .overlay')).toHaveCount(0, { timeout: 30000 });
  await page.getByTestId('next').click();
  await page.getByTestId('pickup').click();
  await page.locator('.slot').first().click();
  await expect(page.locator('#fNotify')).toBeHidden();
  await page.fill('#name', 'Lan Anh');
  await page.fill('#phone', '0905 123 456');
  await expect(page.locator('#fNotify')).toBeVisible();
  await expect(page.getByTestId('notify-sms')).toBeChecked();
  await expect(page.getByTestId('notify-email')).toHaveCount(0);
  await page.fill('#email', 'lan@example.com');
  await expect(page.getByTestId('notify-email')).toBeChecked();
  await page.fill('#phone', '+44 7700 900123');
  await expect(page.getByTestId('notify-sms')).toHaveCount(0);
  await expect(page.getByTestId('notify-email')).toBeVisible();
  await page.fill('#phone', '0905123456');
  await page.getByTestId('notify-sms').uncheck();
  await noHorizontalScroll(page);
  await page.getByTestId('next').click();
  await expect(page).toHaveURL(/\/don\/[0-9a-f]{32}$/);
  const track = page.url().split('/don/')[1];
  expect(query(`SELECT notify FROM orders WHERE track_token = '${track}'`)[0].notify).toBe('email');
  expect(errors).toEqual([]);
});

test('trang theo dõi: bật / tắt Web Push (dịch vụ push giả), đăng ký lưu cho đơn', async ({ page, context }) => {
  ntf('enable', 'webpush');
  const [, track] = ntf('paid').split(' ');
  const ecdh = crypto.createECDH('prime256v1');
  ecdh.generateKeys();
  const keys = { p256dh: b64url(ecdh.getPublicKey()), auth: b64url(crypto.randomBytes(16)) };
  await context.grantPermissions(['notifications'], { origin: 'http://127.0.0.1:8091' });
  await page.addInitScript((k) => {
    // Chromium chạy ẩn (headless) có thể vẫn báo quyền "denied": giả lập người dùng đã cho phép
    if (Notification.permission !== 'granted') {
      Object.defineProperty(Notification, 'permission', { get: () => 'granted' });
      Notification.requestPermission = () => Promise.resolve('granted');
    }
    const fake = { endpoint: 'https://fcm.googleapis.com/fcm/send/e2e-device', toJSON() { return { endpoint: this.endpoint, keys: k }; }, unsubscribe() { return Promise.resolve(true); } };
    PushManager.prototype.subscribe = function () { window.__sub = fake; return Promise.resolve(fake); };
    PushManager.prototype.getSubscription = function () { return Promise.resolve(window.__sub || null); };
  }, keys);
  const errors = watchErrors(page);
  await page.goto('/don/' + track);
  const box = page.getByTestId('push-box');
  await expect(box).toBeVisible();
  await expect(box).toHaveAttribute('data-state', 'off');
  await noHorizontalScroll(page);
  await page.getByTestId('push-btn').click();
  await expect(box).toHaveAttribute('data-state', 'on');
  await expect(page.locator('#pushMsg')).toHaveText('Đã bật thông báo trên thiết bị này.');
  let subs = query('SELECT endpoint, lang FROM push_subscriptions');
  expect(subs).toEqual([{ endpoint: 'https://fcm.googleapis.com/fcm/send/e2e-device', lang: 'vi' }]);
  // bàn phím: nút tắt nhận Enter
  await page.getByTestId('push-btn').focus();
  await page.keyboard.press('Enter');
  await expect(box).toHaveAttribute('data-state', 'off');
  subs = query('SELECT COUNT(*) n FROM push_subscriptions');
  expect(Number(subs[0].n)).toBe(0);
  expect(errors).toEqual([]);
});

test('iPhone chưa thêm vào màn hình chính: hướng dẫn thay cho nút; manifest riêng của đơn', async ({ browser }) => {
  ntf('enable', 'webpush');
  const [, track] = ntf('paid').split(' ');
  const context = await browser.newContext({
    viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true, baseURL: 'http://127.0.0.1:8091',
    userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
  });
  const page = await context.newPage();
  await page.addInitScript(() => { delete window.PushManager; });
  await page.goto('/don/' + track + '?lang=ko');
  await expect(page.getByTestId('push-box')).toHaveAttribute('data-state', 'ios');
  await expect(page.locator('#pushMsg')).toContainText('홈 화면에 추가');
  await expect(page.getByTestId('push-btn')).toBeHidden();
  await noHorizontalScroll(page);
  const href = await page.locator('link[rel=manifest]').getAttribute('href');
  const m = await (await page.request.get(href)).json();
  expect(m.start_url).toBe('/don/' + track);
  await context.close();
});

test('khối Web Push ở 5 ngôn ngữ: không tràn ngang, chữ trên nút không bị cắt', async ({ page }) => {
  ntf('enable', 'webpush');
  const [, track] = ntf('order').split(' ');
  for (const l of ['vi', 'en', 'zh', 'ru', 'ko']) {
    await page.goto('/don/' + track + '?lang=' + l);
    await expect(page.getByTestId('push-box')).toBeVisible();
    await noHorizontalScroll(page);
    const clipped = await page.evaluate(() => { const b = document.getElementById('pushBtn'); return b.offsetParent !== null && b.scrollWidth > b.clientWidth + 1; });
    expect(clipped, l + ': chữ nút bị cắt').toBe(false);
  }
});

test('admin: tự làm mới danh sách, "ting" + thông báo trình duyệt khi có đơn mới đã thanh toán; tuỳ chọn nhớ theo tài khoản', async ({ page }) => {
  await page.addInitScript(() => {
    window.__notes = [];
    class FakeNotification { constructor(title, opts) { window.__notes.push({ title, body: opts && opts.body }); } close() {} }
    FakeNotification.permission = 'granted';
    FakeNotification.requestPermission = () => Promise.resolve('granted');
    window.Notification = FakeNotification;
  });
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin');
  await expect(page.getByTestId('live')).toContainText('Không có đơn nào.');
  await noHorizontalScroll(page);
  await page.getByTestId('alert-browser').check();
  await expect.poll(() => query("SELECT alert_browser FROM admins WHERE username = 'admin'")[0].alert_browser).toBe(1);
  await page.locator('h1').click(); // trình duyệt chỉ cho phát âm thanh sau khi người dùng bấm vào trang
  ntf('paid');
  await page.evaluate(() => window.__atnPoll());
  await expect(page.getByTestId('live')).toContainText('Khách Thông Báo');
  await expect.poll(() => page.evaluate(() => window.__atnTing || 0)).toBe(1);
  const notes = await page.evaluate(() => window.__notes);
  expect(notes.length).toBe(1);
  expect(notes[0].title).toBe('Đơn mới đã thanh toán IA-0001');
  // lượt sau không báo lại
  await page.evaluate(() => window.__atnPoll());
  await expect(page.locator('#liveText')).toContainText('Tự cập nhật');
  expect(await page.evaluate(() => window.__atnTing)).toBe(1);
  // tắt tiếng: nhớ sau khi tải lại
  await page.getByTestId('alert-sound').uncheck();
  await expect.poll(() => query("SELECT alert_sound FROM admins WHERE username = 'admin'")[0].alert_sound).toBe(0);
  await page.reload();
  await expect(page.getByTestId('alert-sound')).not.toBeChecked();
  await expect(page.getByTestId('alert-browser')).toBeChecked();
  // xác nhận "đã nhận tiền" bằng hộp thoại (thay onclick nội dòng)
  ntf('order');
  await page.evaluate(() => window.__atnPoll());
  await page.locator('nav.tabs a', { hasText: 'Chờ tiền' }).click();
  page.once('dialog', (d) => d.dismiss());
  await page.locator('button', { hasText: 'Đã nhận tiền' }).first().click();
  await expect(page.locator('button', { hasText: 'Đã nhận tiền' }).first()).toBeVisible();
  expect(errors).toEqual([]);
});

test('admin Thông báo: hiển thị gọn ở mọi cỡ màn hình, tạo khoá VAPID, sửa mẫu tin', async ({ page }) => {
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin/thong-bao');
  await expect(page.locator('h1')).toHaveText('Thông báo');
  await noHorizontalScroll(page);
  await page.getByTestId('vapid-generate').click();
  await expect(page.getByTestId('flash')).toContainText('Đã tạo khoá VAPID mới');
  await expect(page.getByTestId('vapid-public')).not.toContainText('chưa có');
  await page.locator('#tpl-ready summary').click();
  const form = page.locator('#tpl-ready form[lang=en]');
  await form.locator('textarea').fill('Ready: {code} at {address}');
  await form.locator('button', { hasText: 'Lưu' }).click();
  await expect(page.getByTestId('flash')).toHaveText('Đã lưu mẫu.');
  expect(query("SELECT body FROM notify_templates WHERE event = 'ready' AND lang = 'en'")[0].body).toBe('Ready: {code} at {address}');
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});
