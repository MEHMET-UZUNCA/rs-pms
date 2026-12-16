const { chromium } = require('playwright');
const urls = ['/', '/reservations', '/reservations?f=gelecek', '/reservations/new', '/reservations/1', '/folios/reservations/1', '/room-rack', '/availability', '/blocks',
  '/profiles', '/profiles/new/individual', '/housekeeping', '/house-status', '/out-of-order-rooms', '/room-history', '/queue-rooms', '/lost-found',
  '/requests', '/room-moves', '/cashier', '/meal-counts', '/night-audit', '/shortcuts', '/settings/rate-codes', '/settings/exchange-rates',
  '/settings/transaction-codes', '/settings/outlets', '/settings/users', '/settings/roles', '/settings/reservation-options',
  '/reservations?f=ileri&grup=room_type', '/housekeeping/mobile', '/reports', '/reports?r=forecast&goster=1', '/reports?r=in_house&goster=1', '/reports?r=journal&goster=1'];
(async () => {
  const b = await chromium.launch();
  for (const [w, h] of [[1280, 720], [1366, 768], [1920, 1080]]) {
    const p = await b.newPage({ viewport: { width: w, height: h } });
    const errors = [];
    p.on('pageerror', (e) => errors.push(e.message));
    await p.goto((process.env.PMS_URL || 'http://127.0.0.1:8000') + '/login'); await p.fill('[name=login]',process.env.PMS_USER); await p.fill('[name=password]',process.env.PMS_PASS); await p.press('[name=password]','Enter'); await p.waitForLoadState('networkidle');
    for (const u of urls) {
      const r = await p.goto((process.env.PMS_URL || 'http://127.0.0.1:8000') + '' + u);
      const m = await p.evaluate(() => {
        const over = document.documentElement.scrollWidth - window.innerWidth;
        const clipped = [...document.querySelectorAll('.btn-side, .btn')].filter(e => e.offsetParent && e.scrollWidth > e.clientWidth + 2).map(e => e.innerText.split('\n')[0]).slice(0, 4);
        return { over, clipped };
      });
      if (r.status() !== 200 || m.over > 0 || m.clipped.length || errors.length) console.log(w, u, r.status(), 'overflow', m.over, 'clipped', m.clipped.join('|'), errors.splice(0).join(';'));
    }
    await p.close();
  }
  console.log('sweep done'); await b.close();
})();
