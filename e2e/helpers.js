// Hàm dùng chung cho test trình duyệt.
const { expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');

const php = (script) => execFileSync('php', [path.join(__dirname, '..', 'tests', script)]);

/** Gom lỗi JavaScript và lỗi console của trang. */
function watchErrors(page) {
  const errors = [];
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
  return errors;
}

async function noHorizontalScroll(page) {
  const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(over, 'không có thanh cuộn ngang').toBeLessThanOrEqual(0);
}

async function adminLogin(page) {
  await page.goto('/admin/login');
  await page.fill('input[name=username]', 'admin');
  await page.fill('input[name=password]', 'mat-khau-dung-123');
  await page.locator('button[type=submit]').click();
}

module.exports = { php, watchErrors, noHorizontalScroll, adminLogin };
