// Cập nhật lên bản mới: khách thấy trang bảo trì, chủ tiệm bấm "Cập nhật CSDL" là web mở lại.
const { test, expect } = require('@playwright/test');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

test('CSDL chưa cập nhật → trang bảo trì; chủ tiệm bấm Cập nhật CSDL → web mở lại', async ({ page }) => {
  php('e2e-reset.php');
  php('e2e-behind.php');
  const errors = watchErrors(page);

  const res = await page.goto('/');
  expect(res.status()).toBe(503);
  await expect(page.getByTestId('maintenance')).toContainText('Đang cập nhật hệ thống');
  await noHorizontalScroll(page);

  await page.goto('/dat-in?lang=en');
  await expect(page.getByTestId('maintenance')).toContainText('Updating');

  await adminLogin(page);
  await expect(page).toHaveURL(/\/admin\/cap-nhat-csdl$/);
  await expect(page.locator('h1')).toHaveText('Cập nhật CSDL');
  await noHorizontalScroll(page);
  await page.getByTestId('migrate-run').click();
  await expect(page.getByTestId('migrate-result')).toContainText('Cập nhật xong');
  await expect(page.getByTestId('migrate-uptodate')).toBeVisible();
  await noHorizontalScroll(page);

  await page.goto('/admin');
  await expect(page.locator('h1')).toHaveText('Đơn hàng');
  const home = await page.goto('/');
  expect(home.status()).toBe(200);
  // Trang bảo trì trả 503 nên trình duyệt ghi một lỗi tải tài nguyên — đó là hành vi mong muốn.
  expect(errors.filter((e) => !/status of 503/.test(e))).toEqual([]);
});
