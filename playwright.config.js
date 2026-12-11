// Test trình duyệt thật (Chromium) trên nhiều cỡ màn hình.
const { defineConfig } = require('@playwright/test');

const phone = (w, h) => ({ browserName: 'chromium', viewport: { width: w, height: h }, deviceScaleFactor: 2, isMobile: true, hasTouch: true,
  userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36' });

module.exports = defineConfig({
  testDir: './e2e',
  workers: 1,
  fullyParallel: false,
  timeout: 60000,
  expect: { timeout: 10000 },
  reporter: process.env.CI ? [['list'], ['github']] : [['list']],
  outputDir: '/tmp/pw-results',
  use: { baseURL: 'http://127.0.0.1:8091', locale: 'vi-VN', timezoneId: 'Asia/Ho_Chi_Minh', trace: 'off', screenshot: 'only-on-failure' },
  projects: [
    { name: 'phone-320', use: phone(320, 640) },
    { name: 'phone-375', use: phone(375, 667) },
    { name: 'phone-414', use: phone(414, 896) },
    { name: 'tablet-768', use: { browserName: 'chromium', viewport: { width: 768, height: 1024 }, hasTouch: true } },
    { name: 'desktop-1366', use: { browserName: 'chromium', viewport: { width: 1366, height: 800 } } },
  ],
  webServer: {
    command: 'php -S 127.0.0.1:8091 -t public public/index.php',
    url: 'http://127.0.0.1:8091/',
    reuseExistingServer: false,
    env: { INANH_CONFIG: __dirname + '/config.test.php', INANH_FAKE_NOW: '2026-12-10 10:00:00' },
  },
});
