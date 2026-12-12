// Giai đoạn 9 (SPEC 12, 17-E2E-10): chủ tiệm tạo thiết bị in, lấy mã ghép nối (có QR), agent giả ghép nối và nhận việc qua API;
// trang đơn hiện tờ agent đang in; thu hồi thì agent bị từ chối ngay.
const { test, expect } = require('@playwright/test');
const { php, watchErrors, noHorizontalScroll, adminLogin } = require('./helpers');

test.beforeEach(() => php('e2e-reset.php'));

test('thiết bị in: tạo, ghép nối bằng mã, agent nhận và in tờ, thu hồi', async ({ page, request }) => {
  const orderId = String(php('e2e-agent-order.php')).trim();
  const errors = watchErrors(page);
  await adminLogin(page);
  await page.goto('/admin/thiet-bi-in');
  await expect(page.getByTestId('no-agents')).toBeVisible();
  await noHorizontalScroll(page);
  // tạo thiết bị bằng bàn phím
  const form = page.getByTestId('agent-form');
  await form.locator('input[name=name]').fill('Máy tính quầy');
  await form.locator('input[name=name]').press('Enter');
  await expect(page.getByTestId('flash')).toContainText('Đã tạo thiết bị');
  const code = (await page.getByTestId('pair-value').textContent()).trim();
  expect(code).toMatch(/^[A-Z2-9]{4}-[A-Z2-9]{4}$/);
  // mã QR đã vẽ (canvas có điểm đen)
  await expect.poll(() => page.locator('#pairQr').evaluate((c) => {
    const d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
    let dark = 0;
    for (let i = 0; i < d.length; i += 4) if (d[i] < 50) dark++;
    return dark;
  })).toBeGreaterThan(1000);
  await expect(page.getByTestId('pair-string')).toHaveValue(new RegExp('^ATN-PAIR\\|.*\\|' + code + '$'));
  await expect(page.getByTestId('agent-state')).toHaveText('Chưa ghép nối');
  await noHorizontalScroll(page);

  // agent giả: ghép nối, hỏi việc, nhận tờ, tải PDF, báo đã in
  const pair = await request.post('/api/agent/pair', { data: { code, version: '1.0.0', hostname: 'QUAY-PC' } });
  expect(pair.status()).toBe(200);
  const token = (await pair.json()).token;
  const auth = { Authorization: 'Bearer ' + token };
  const poll = await (await request.post('/api/agent/poll', { headers: auth, data: { mode: 'ask', media_id: 1, printer: { state: 'ok' } } })).json();
  expect(poll.sheets).toHaveLength(2);
  const sid = poll.sheets[0].id;
  const claim = await (await request.post('/api/agent/claim', { headers: auth, data: { sheet_ids: [sid], media_id: 1, mode: 'ask' } })).json();
  expect(claim.sheets[0].id).toBe(sid);
  const pdf = await request.get(claim.sheets[0].pdf, { headers: auth });
  expect(pdf.status()).toBe(200);
  expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');

  // trang đơn: tờ đang được agent in
  await page.goto('/admin/don/' + orderId);
  await expect(page.getByTestId('sheet-agent')).toContainText('Agent Máy tính quầy đang in');
  await noHorizontalScroll(page);
  expect((await request.post(`/api/agent/sheets/${sid}/result`, { headers: auth, data: { status: 'printed' } })).status()).toBe(200);
  await page.reload();
  await expect(page.getByTestId('sheet').first()).toHaveAttribute('data-status', 'printed');

  // trang thiết bị: đang kết nối, nhật ký; thu hồi (hộp xác nhận)
  await page.goto('/admin/thiet-bi-in');
  await expect(page.getByTestId('agent-state')).toHaveText('Đang kết nối');
  await expect(page.getByTestId('agent')).toContainText('Hỏi trước');
  page.once('dialog', (d) => d.accept());
  await page.getByTestId('revoke').click();
  await expect(page.getByTestId('flash')).toContainText('Đã thu hồi');
  await expect(page.getByTestId('revoked')).toContainText('Máy tính quầy');
  expect((await request.get('/api/agent/config', { headers: auth })).status()).toBe(401);
  await noHorizontalScroll(page);
  expect(errors).toEqual([]);
});

test('thiết bị in: tên trống báo lỗi rõ', async ({ page }) => {
  await adminLogin(page);
  await page.goto('/admin/thiet-bi-in');
  await page.getByTestId('agent-form').locator('input[name=name]').fill('   ');
  await page.getByTestId('agent-form').getByRole('button').click();
  await expect(page.getByTestId('agent-form')).toContainText('Nhập tên thiết bị');
  await noHorizontalScroll(page);
});
