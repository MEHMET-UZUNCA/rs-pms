// Duman testi yardımcıları: tek tarayıcı sekmesi, adımlar sırayla (önceki adımın verisi sonrakine `state` ile geçer).
// Her adımda denetlenir: uygulamadan gelen hiçbir cevap 5xx değil, ziyaret edilen her sayfa (belge) 200 ya da yönlendirme,
// tarayıcı konsolunda hata yok, hiçbir konsol iletisinde "Content Security Policy" yok ve /csp-report'a istek gitmiyor (CSP ihlali; uyarı
// düzeyindeki Report-Only iletileri de), sayfada beklenmeyen kırmızı hata kutusu (flash-error) yok.
import { mkdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const shots = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..', 'storage', 'logs', 'e2e');

export function createSmoke({ browser, base, user, password, slowMs }) {
    const self = { passed: 0, pages: new Set(), state: {} };
    let page;
    let problems = [];

    self.open = async () => {
        const context = await browser.newContext({ viewport: { width: 1366, height: 768 }, acceptDownloads: true });
        page = await context.newPage();
        page.setDefaultTimeout(10000);
        page.on('dialog', (d) => d.accept());
        page.on('pageerror', (e) => problems.push('JS hatası: ' + e.message));
        page.on('console', (m) => {
            if (/Content Security Policy/i.test(m.text())) {
                problems.push('CSP ihlali: ' + m.text().slice(0, 300));
            } else if (m.type() === 'error') {
                problems.push('Konsol hatası: ' + m.text());
            }
        });
        page.on('request', (r) => {
            if (r.url().startsWith(base) && r.url().slice(base.length).split('?')[0] === '/csp-report') {
                problems.push('CSP bildirimi gönderildi: ' + (r.postData() || '').slice(0, 300));
            }
        });
        page.on('response', (r) => {
            if (!r.url().startsWith(base)) {
                return;
            }
            const path = r.url().slice(base.length).split('#')[0];
            if (r.status() >= 500) {
                problems.push(`HTTP ${r.status()}: ${r.request().method()} ${path}`);
            } else if (r.request().resourceType() === 'document' && r.request().frame() === page.mainFrame()) {
                if (r.status() !== 200 && !(r.status() >= 300 && r.status() < 400)) {
                    problems.push(`Sayfa ${r.status()}: ${r.request().method()} ${path}`);
                }
                if (r.status() === 200) {
                    self.pages.add(path.split('?')[0].replace(/\/\d+(?=\/|$)/g, '/{id}'));
                }
            }
        });
    };

    const t = {
        get page() { return page; },
        base,
        user,
        password,
        state: self.state,
        /**
         * Sayfaya git; 200 bekler. `expectFlash`: sayfada olması GEREKEN hata uyarılarının seçicileri (ör. e2e'de zamanlayıcı çalışmadığı
         * için "nabız yok" uyarısı). Her biri görünmezse hata; bunların dışındaki her hata uyarısı yine hata.
         */
        async goto(path, { expectFlash = [] } = {}) {
            const r = await page.goto(base + path);
            if (!r || r.status() !== 200) {
                throw new Error(`${path} → HTTP ${r ? r.status() : '?'}`);
            }
            await t.noErrorFlash({ expectFlash });
            return r;
        },
        /** Tıkla ve yeni sayfanın yüklenmesini bekle (form gönderimi / bağlantı). */
        async clickNav(target, { allowError = false } = {}) {
            const locator = typeof target === 'string' ? page.locator(target) : target;
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), locator.first().click()]);
            if (!allowError) {
                await t.noErrorFlash();
            }
        },
        /** Formu (requestSubmit ile, tarayıcı doğrulaması ve JS dinleyicileri çalışır) gönder ve yüklenmeyi bekle. */
        async submit(formSelector) {
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator(formSelector).first().evaluate((f) => f.requestSubmit())]);
            await t.noErrorFlash();
        },
        /** Görünen metinde (innerText) geçer; 5 sn bekler. */
        async see(text, scope = 'body') {
            try {
                await page.waitForFunction(([s, x]) => (document.querySelector(s)?.innerText || '').includes(x), [scope, text], { timeout: 5000 });
            } catch {
                throw new Error(`"${text}" görünmüyor (${scope})`);
            }
        },
        async ok(text) {
            const flash = page.locator('.flash-ok');
            await flash.first().waitFor();
            if (text && !(await flash.first().innerText()).includes(text)) {
                throw new Error(`Beklenen bilgi "${text}", görünen: ${await flash.first().innerText()}`);
            }
        },
        async noErrorFlash({ expectFlash = [] } = {}) {
            for (const sel of expectFlash) {
                if (!(await page.locator('.flash-error' + sel + ':visible').count())) {
                    throw new Error(`Beklenen uyarı görünmüyor: ${sel}`);
                }
            }
            const errors = page.locator('.flash-error:visible' + expectFlash.map((sel) => ':not(' + sel + ')').join(''));
            if (await errors.count()) {
                throw new Error('Ekranda hata: ' + (await errors.allInnerTexts()).join(' | ').replace(/\s+/g, ' ').slice(0, 400));
            }
        },
        assert(condition, message) {
            if (!condition) {
                throw new Error(message);
            }
        },
    };

    self.step = async (name, fn) => {
        problems = [];
        const started = Date.now();
        let error = null;
        try {
            await fn(t);
            if (slowMs) {
                await page.waitForTimeout(slowMs);
            }
        } catch (e) {
            error = e;
        }
        const secs = ((Date.now() - started) / 1000).toFixed(1);
        if (!error && !problems.length) {
            self.passed++;
            console.log(`OK    ${name} (${secs} sn)`);
            return true;
        }
        console.log(`HATA  ${name} (${secs} sn) — ${page.url().replace(base, '')}`);
        for (const p of [...(error ? [...error.message.split('\n').slice(0, process.env.E2E_VERBOSE ? 20 : 1)] : []), ...problems]) {
            console.log('      ' + p);
        }
        try {
            mkdirSync(shots, { recursive: true });
            const file = join(shots, name.replace(/[^\w-]+/g, '_') + '.png');
            await page.screenshot({ path: file, fullPage: true });
            console.log('      ekran görüntüsü: ' + file);
        } catch { /* sayfa kapanmış olabilir */ }
        return false;
    };

    return self;
}
