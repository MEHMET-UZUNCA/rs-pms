// Bütün ekranlar (docs/13): girişten sonra menüden başlayıp sayfalardaki bağlantıları izler; her ekranı gerçek tarayıcıda açar.
// Denetlenen: 200 dışı cevap, JavaScript / konsol hatası, başarısız istek, sayfa yatay taşması, sığmayan düğme, ekranda kalmış çeviri anahtarı.
// Aynı ekranın tarih / süzgeç çeşitlerinden en çok 3'ü açılır. Yazdırma sayfaları ve dosya indirmeleri atlanır.
//   PMS_URL=http://127.0.0.1:8000 PMS_USER=KULLANICI PMS_PASS=SIFRE PMS_LOCALE=tr node tests/browser/allpages.cjs
const { chromium } = require('playwright');

const BASE = (process.env.PMS_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const LOCALE = process.env.PMS_LOCALE || 'tr';
const MAX = Number(process.env.PMS_MAX || 2000);
const SKIP = /^\/(api|storage|build|cikis)\b|\/yazdir|\/ekstre|\/hatirlatma|\/onay-mektubu|\/fatura\/|\/calisma\/|\.(css|js|png|jpe?g|svg|ico|woff2?|csv|xlsx|pdf)$/;
const LEAK = /\b(pms|validation|letter|auth)\.[a-z_]+(\.[a-z0-9_]+)+\b/g;

(async () => {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1366, height: 768 } })).newPage();
  let cur = '';
  const problems = [];
  const note = (kind, msg) => problems.push({ url: cur, kind, msg });
  page.on('pageerror', e => note('pageerror', e.message));
  page.on('console', m => { if (m.type() === 'error') note('console', m.text().slice(0, 200)); });
  page.on('requestfailed', r => { if (!/favicon|arka-plan/.test(r.url())) note('requestfailed', r.url()); });

  await page.goto(BASE + '/login');
  await page.fill('#login', process.env.PMS_USER || '');
  await page.fill('#password', process.env.PMS_PASS || '');
  await Promise.all([page.waitForNavigation(), page.press('#password', 'Enter')]);
  if (new URL(page.url()).pathname === '/login') { console.log('giriş yapılamadı'); process.exit(1); }
  await page.evaluate(async l => {
    const t = document.querySelector('input[name=_token]').value;
    await fetch('/locale/' + l, { method: 'POST', headers: { 'X-CSRF-TOKEN': t } });
  }, LOCALE);

  const queue = ['/'], seen = new Set(['/']), perPattern = {};
  const add = href => {
    let u;
    try { u = new URL(href, BASE); } catch { return; }
    if (u.origin !== new URL(BASE).origin || SKIP.test(u.pathname)) return;
    const key = u.pathname + u.search;
    if (seen.has(key)) return;
    if (u.search) {
      const pat = u.pathname + '?' + [...u.searchParams.keys()].sort().join(',');
      perPattern[pat] = (perPattern[pat] || 0) + 1;
      if (perPattern[pat] > 3) return;
    }
    seen.add(key); queue.push(key);
  };

  let n = 0;
  while (queue.length && n < MAX) {
    cur = queue.shift(); n++;
    let res;
    try { res = await page.goto(BASE + cur, { waitUntil: 'networkidle', timeout: 30000 }); }
    catch (e) { note('goto', e.message.slice(0, 150)); continue; }
    if (new URL(page.url()).pathname === '/login') { note('logged-out', ''); break; }
    if (!res || res.status() !== 200) { note('http' + (res ? res.status() : '?'), ''); continue; }
    const r = await page.evaluate(() => {
      const de = document.documentElement;
      const clipped = [];
      document.querySelectorAll('button, .btn').forEach(b => {
        if (b.offsetParent && b.scrollWidth > b.clientWidth + 1 && getComputedStyle(b).overflow !== 'visible') clipped.push((b.innerText || '').trim().replace(/\s+/g, ' ').slice(0, 40));
      });
      const links = [...document.querySelectorAll('a[href]')].filter(a => a.target !== '_blank' && !a.hasAttribute('download')).map(a => a.getAttribute('href'));
      return { overflow: de.scrollWidth - de.clientWidth, clipped, links, text: document.body.innerText };
    });
    if (r.overflow > 2) note('h-overflow', r.overflow + 'px');
    if (r.clipped.length) note('clipped', r.clipped.slice(0, 5).join(' | '));
    const leaks = [...new Set(r.text.match(LEAK) || [])];
    if (leaks.length) note('i18n', leaks.slice(0, 8).join(', '));
    r.links.filter(h => !/^(javascript:|mailto:|tel:|#)/.test(h)).forEach(add);
  }
  await browser.close();

  const kinds = {};
  problems.forEach(p => { kinds[p.kind] = (kinds[p.kind] || 0) + 1; });
  console.log(`${n} ekran açıldı (${LOCALE}), ${problems.length} sorun`, problems.length ? kinds : '');
  problems.forEach(p => console.log(p.kind.padEnd(13), p.url, p.msg));
  process.exit(problems.length ? 1 : 0);
})();
