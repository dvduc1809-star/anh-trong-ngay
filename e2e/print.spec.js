// Giai đoạn 3: tờ in A4 trong chi tiết đơn (xem trước, PDF, trạng thái, in lại có lý do) và trang Máy in (canh chỉnh).
const { test, expect } = require('@playwright/test');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

test.beforeEach(() => php('e2e-reset.php'));

test('tờ in: xem trước, tải PDF cả đơn, đánh dấu đã in, in lại có lý do', async ({ page }) => {
  const id = String(php('e2e-paid-order.php')).trim();
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin/don/' + id);
  const box = page.getByTestId('sheets');
  await expect(box).toBeVisible();
  await expect(page.getByTestId('print-state')).toHaveText('ĐANG CHỜ TẠO');
  // tải PDF: tạo file in ngay
  const [dl] = await Promise.all([page.waitForEvent('download'), page.getByTestId('pdf').click()]);
  expect(dl.suggestedFilename()).toMatch(/^IA-\d+\.pdf$/);
  await page.reload();
  await expect(page.getByTestId('print-state')).toHaveText('SẴN SÀNG');
  const cards = page.getByTestId('sheet');
  await expect(cards).toHaveCount(2);
  // ảnh xem trước tải được
  const img = cards.first().locator('img');
  await img.scrollIntoViewIfNeeded();
  await expect.poll(() => img.evaluate((el) => el.complete && el.naturalWidth)).toBe(630);
  await noHorizontalScroll(page);
  // đánh dấu tờ 1 đã in
  await cards.first().locator('select[name=action]').selectOption('printed');
  await cards.first().getByRole('button', { name: 'Lưu' }).click();
  await expect(page.getByTestId('flash')).toContainText('Đã in');
  await expect(page.getByTestId('sheet').first()).toHaveAttribute('data-status', 'printed');
  // in lại tờ 1 (bàn phím: mở <details> bằng Enter)
  const first = page.getByTestId('sheet').first();
  await first.locator('summary').focus();
  await page.keyboard.press('Enter');
  await first.locator('input[name=reason]').fill('mực bị lem');
  await first.getByRole('button', { name: 'In lại' }).click();
  await expect(page.getByTestId('flash')).toContainText('Đã thêm tờ in lại');
  await expect(page.getByTestId('sheet')).toHaveCount(3);
  await expect(page.getByTestId('sheet').last()).toContainText('In lại #1');
  await expect(page.getByTestId('sheet').last()).toContainText('Lý do in lại: mực bị lem');
  await expect(page.getByTestId('sheet').last()).toHaveAttribute('data-status', 'queued');
  // không thể ghép lại khi đã có tờ in
  await expect(page.getByTestId('rebuild')).toHaveCount(0);
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});

test('máy in: số tấm mỗi tờ, tải trang canh chỉnh, nhập số đo (kiểm lỗi), xem hệ số', async ({ page }) => {
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin/may-in');
  const card = page.getByTestId('printer').first();
  await expect(card).toContainText('Epson L8050');
  await expect(card.getByTestId('capacity')).toContainText('3 tấm/tờ');
  await expect(card.getByTestId('cal-status')).toHaveText('Chưa canh chỉnh.');
  await noHorizontalScroll(page);
  const [dl] = await Promise.all([page.waitForEvent('download'), card.getByTestId('cal-pdf').click()]);
  expect(dl.suggestedFilename()).toBe('canh-chinh-may-in-1.pdf');
  const form = card.getByTestId('cal-form');
  await form.locator('input[name=a]').fill('130');
  await form.locator('input[name=b]').fill('100');
  await form.locator('input[name=c]').fill('15');
  await form.locator('input[name=d]').fill('15');
  await form.getByRole('button', { name: 'Lưu số đo' }).click();
  await expect(page.locator('.field.err .msg').first()).toContainText('in sai tỉ lệ');
  await noHorizontalScroll(page);
  const form2 = page.getByTestId('printer').first().getByTestId('cal-form');
  await form2.locator('input[name=a]').fill('100,5');
  await form2.getByRole('button', { name: 'Lưu số đo' }).click();
  await expect(page.getByTestId('flash')).toContainText('In to hơn 0,5% theo chiều ngang');
  await expect(page.getByTestId('printer').first().getByTestId('cal-status')).toContainText('In to hơn 0,5%');
  // sửa thông số: phần tràn quá nửa khe cắt bị chặn
  await page.getByRole('link', { name: 'Sửa thông số' }).first().click();
  await page.getByTestId('printer-form').locator('input[name=bleed_mm]').fill('2');
  await page.getByTestId('printer-form').getByRole('button', { name: 'Lưu máy in' }).click();
  await expect(page.locator('.field.err .msg')).toContainText('nửa khe cắt');
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});
