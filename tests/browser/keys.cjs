const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1366, height: 768 } });
  const errs = []; p.on('pageerror', (e) => errs.push(e.message));
  // Gezinme bitmeden URL'ye bakmamak için kontrol 20×150 ms tekrar denenir; sonra sayfa yüklenmesi beklenir (sonraki tuş yarım sayfaya gitmesin).
  const step = async (name, fn, check) => {
    await fn();
    let ok = false;
    for (let i = 0; i < 20 && !ok; i++) { await p.waitForTimeout(150); ok = await check().catch(() => false); }
    await p.waitForLoadState('load'); await p.waitForLoadState('networkidle');
    console.log(ok ? 'OK  ' : 'FAIL', name, '→', p.url().replace(process.env.PMS_URL || 'http://127.0.0.1:8000', ''));
  };
  const BASE = (process.env.PMS_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
  const ensureArrival = async () => {
    await p.goto(BASE + '/reservations?f=upcoming');
    if (await p.locator('tbody tr[data-id]').count() > 0) { return; }
    await p.goto(BASE + '/reservations/new');
    await p.fill('[name=last_name]', 'KLAVYE TEST');
    await p.fill('[name=arrival_date]', 't');
    await p.fill('[name=departure_date]', '+1');
    if (await p.locator('[name=manual_amount]').count()) { await p.fill('[name=manual_amount]', '1000'); }
    await p.evaluate(() => {
      for (const n of ['room_type_id', 'rate_code_id', 'reservation_type_id', 'market_segment_id', 'source_code_id', 'guarantee_type', 'manual_reason_code_id']) {
        const s = document.querySelector(`select[name=${n}]`);
        if (s && !s.value) { const o = [...s.options].find((x) => x.value); if (o) { s.value = o.value; s.dispatchEvent(new Event('change', { bubbles: true })); } }
      }
    });
    await Promise.all([p.waitForNavigation(), p.evaluate(() => document.querySelector('form[data-tabs]').requestSubmit())]);
    await p.goto(BASE + '/reservations?f=upcoming');
    const n = await p.locator('tbody tr[data-id]').count();
    console.log(n > 0 ? 'OK  ' : 'FAIL', 'test arrival created', '→', n);
    await p.goto(BASE + '/');
  };
  await p.goto(BASE + '/login');
  await step('login (Tab/Enter)', async () => { await p.keyboard.type(process.env.PMS_USER); await p.keyboard.press('Tab'); await p.keyboard.type(process.env.PMS_PASS); await p.keyboard.press('Enter'); }, async () => p.url().endsWith('/'));
  // "↓ + Enter" için bugün gelen en az bir rezervasyon gerekir: yoksa test kendisi açar (ad KLAVYE TEST, bugün → yarın, elle fiyat + neden)
  await ensureArrival();
  await step('Ctrl+U navigator', () => p.keyboard.press('Control+u'), async () => p.url().includes('/reservations'));
  await step('Alt+2 arrivals', () => p.keyboard.press('Alt+2'), async () => p.url().includes('f=upcoming'));
  await step('↓ + Enter opens card', async () => { await p.keyboard.press('ArrowDown'); await p.keyboard.press('Enter'); }, async () => /reservations\/\d+$/.test(p.url()));
  await step('Alt+5 rates tab', () => p.keyboard.press('Alt+5'), async () => p.locator('[data-tab-panel=rates]').isVisible());
  await step('Esc back', () => p.keyboard.press('Escape'), async () => !/reservations\/\d+$/.test(p.url()));
  await step('Ctrl+L room rack', () => p.keyboard.press('Control+l'), async () => p.url().includes('/room-rack'));
  await step('Alt+T group by type', () => p.keyboard.press('Alt+t'), async () => p.url().includes('group=1'));
  await step('Ctrl+P profiles', () => p.keyboard.press('Control+p'), async () => p.url().includes('/profiles'));
  await step('Alt+N type dialog + Enter', async () => { await p.keyboard.press('Alt+n'); await p.waitForTimeout(100); await p.keyboard.press('Enter'); }, async () => p.url().includes('/profiles/new/individual'));
  await step('Esc closes form', () => p.keyboard.press('Escape'), async () => p.url().includes('/profiles') && !p.url().includes('yeni'));
  await step('Ctrl+H house status', () => p.keyboard.press('Control+h'), async () => p.url().includes('house-status'));
  await step('F1 shortcuts', () => p.keyboard.press('F1'), async () => p.url().includes('/shortcuts'));
  await step('Ctrl+B billing (in house)', () => p.keyboard.press('Control+b'), async () => p.url().includes('f=in-house'));
  await step('Alt+B opens folio', async () => { await p.keyboard.press('ArrowDown'); await p.keyboard.press('Alt+b'); }, async () => p.url().includes('/folios/reservations/'));
  await step('Alt+I invoice dialog', () => p.keyboard.press('Alt+i'), async () => p.locator('#invoice-dialog').isVisible());
  await step('Esc closes dialog only', () => p.keyboard.press('Escape'), async () => !(await p.locator('#invoice-dialog').isVisible()) && p.url().includes('/folios/'));
  console.log('page errors:', errs.length ? errs : 'none');
  await b.close();
})();
