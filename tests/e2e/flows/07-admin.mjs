// Profil (yeni profil), A/R hesabı ve ekstresi, kullanıcı listesi, genel ayarlar.
const path = (t, url) => url.replace(t.base, '');
export default {
    async 'Ayarlar menüsü: gruplar ve arama'(t) {
        const p = t.page;
        await t.goto('/settings/taxes');
        const menu = p.locator('[data-setup-menu]');
        await p.locator('.menu-root', { has: menu }).locator('.menu-item').click();
        await menu.waitFor({ state: 'visible' });
        const box = await menu.boundingBox();
        const view = p.viewportSize();
        t.assert(box.x >= 0 && box.x + box.width <= view.width && box.y + box.height <= view.height, 'ayarlar menüsü ekrandan taşıyor: ' + JSON.stringify(box));
        t.assert(await menu.locator('.menu-group:visible').count() === 5, 'ayar grupları görünmüyor');
        const search = menu.locator('[data-menu-search]');
        t.assert(await search.evaluate((e) => e === document.activeElement), 'arama kutusu seçili açılmadı');
        await search.fill('doviz kur');
        const hits = menu.locator('.menu-group a:visible');
        t.assert(await hits.count() === 1 && (await hits.first().getAttribute('href')).includes('exchange'), '"doviz kur" yalnız döviz kurlarını bulmalı');
        await search.fill('zzzz');
        t.assert(await menu.locator('[data-menu-empty]').isVisible(), 'sonuç yok yazısı çıkmadı');
        await search.fill('doviz kur');
        await Promise.all([p.waitForURL('**/settings/exchange**'), search.press('Enter')]);
        await p.locator('.menu-root', { has: menu }).locator('.menu-item').click();
        await p.keyboard.press('Escape');
        t.assert(!await menu.isVisible(), 'Esc menüyü kapatmadı');
    },
    async 'yeni profil'(t) {
        const p = t.page;
        await t.goto('/profiles/new/individual');
        await p.fill('#last_name', 'Profilci');
        await p.fill('#first_name', 'E2E');
        await t.clickNav('button.btn-primary[data-hotkey^=f10]');
        await t.goto('/profiles?type=individual&q=Profilci');
        const row = p.locator('tr[data-id]', { hasText: 'Profilci' });
        t.assert(await row.count() === 1, 'yeni profil listede yok');
        await t.goto(path(t, await row.first().getAttribute('data-url-edit')));
        t.assert(await p.inputValue('#last_name') === 'Profilci', 'profil kartı açılmadı');
    },
    async 'A/R hesabı ve ekstre'(t) {
        const p = t.page;
        await t.goto('/accounts-receivable?q=E2E01');
        const row = p.locator('tr.cursor-pointer', { hasText: 'E2E01' });
        t.assert(await row.count() === 1, 'A/R hesabı listede yok');
        await t.clickNav(row.first());   // satırın onclick'i (CSP 'unsafe-inline')
        await t.see('E2E Seyahat Ltd');
        const form = p.locator('form[data-statement-form]');
        const url = new URL(await form.getAttribute('action'), t.base);
        url.searchParams.set('from', await form.locator('[name=from]').inputValue());
        url.searchParams.set('to', await form.locator('[name=to]').inputValue());
        await t.goto(url.pathname + url.search);
        await t.see('E2E Seyahat Ltd');
    },
    async 'Fidelio aktarımı paneli'(t) {
        const p = t.page;
        // Zamanlayıcı e2e'de çalışmaz: "nabız yok" uyarısı gerçek uyarıdır, burada beklenir; başka hata uyarısı yine hata sayılır
        await t.goto('/settings/fidelio-import', { expectFlash: ['[data-no-heartbeat]'] });
        t.assert(await p.locator('[data-sync-cursor=profiles] [data-sync-remaining]').count() === 1, 'profil kartında aktarılan / kalan yok');
        t.assert(await p.locator('[data-sync-blocked=reservations]').count() === 1, 'rezervasyon "profil bitince başlar" uyarısı görünmüyor');
        t.assert(await p.locator('[data-sync-cursor=reservations] [data-sync-run]').count() === 0, 'profil bitmeden rezervasyon aktarımı başlatılabiliyor');
    },
    async 'Fidelio kaydı: promosyon, sanal numara, kimliksiz satır'(t) {
        const p = t.page;
        await t.goto('/reservations?f=future&name=Fideliokaydi');
        const row = p.locator('tr[data-id]', { hasText: 'Fideliokaydi' });
        t.assert(await row.count() === 1, 'Fidelio rezervasyonu listede yok');
        await t.goto(`/reservations/${await row.first().getAttribute('data-id')}/fidelio`);
        const sections = await p.locator('[data-legacy-record]').evaluateAll((els) => els.map((e) => e.dataset.legacyRecord));
        t.assert(JSON.stringify(sections) === JSON.stringify(['PRO_ISV_RESERVATIONINFO', 'PRO_ISV_PROMOTIONS', 'PRO_ISV_VIRTUALNUMBERS']), 'bölümler: ' + sections.join(', '));
        await t.see('Night promotions');
        await t.see('7001');
        await t.goto('/settings/fidelio-import/gaps');
        const open = p.locator('[data-gap-orphan="promotions:bos:00e2e00e2e00e2e0"] [data-gap-orphan-open]');
        t.assert(await open.count() === 1, 'kimliksiz satır Veri farkı\'nda yok');
        await t.clickNav(open);
        t.assert(await p.locator('[data-legacy-record="PRO_ISV_PROMOTIONS"]').count() === 1, 'kimliksiz satır açılmadı');
        await t.see('bos:00e2e00e2e00e2e0');
    },
    async 'kullanıcılar'(t) {
        await t.goto('/settings/users');
        await t.see(t.user);
    },
    async 'genel ayarlar'(t) {
        const p = t.page;
        await t.goto('/settings/general');
        const tabs = await p.locator('[role=tab][href*="/settings/general"]').evaluateAll((as) => as.map((a) => new URL(a.href).pathname + new URL(a.href).search));
        t.assert(tabs.length > 1, 'genel ayar sekmeleri yok');
        for (const tab of tabs) {
            await t.goto(tab);
        }
        // Gece kapanışı sekmesi değiştirilmeden kaydedilir (SORU-31 ayarı formda)
        await t.goto('/settings/general?tab=night_audit');
        t.assert(await p.locator('[name="auto_extend_due_outs"]').count() >= 1, 'auto_extend_due_outs ayarı formda yok');
        await t.submit('form[data-global-settings=night_audit]');
        await t.ok();
    },
    async 'Fidelio bağlantı formu ve kurulacak bileşenler'(t) {
        const p = t.page;
        // Zamanlayıcı e2e'de çalışmaz: sayfalar "zamanlayıcı çalışmıyor" uyarısı gösterir (t.goto hata uyarısında durur)
        const open = async (path) => t.assert((await p.goto(t.base + path))?.status() === 200, path + ' açılmadı');
        const nav = (action) => Promise.all([p.waitForNavigation({ waitUntil: 'load' }), action]);
        await open('/settings/fidelio-import/connection');
        t.assert(await p.locator('[data-no-heartbeat]').count() === 1, 'zamanlayıcı uyarısı yok');
        const form = p.locator('form[data-fidelio-connection]');
        t.assert(await form.count() === 1, 'bağlantı formu yok');
        t.assert(await form.locator('#host').isVisible() && await form.locator('#service').isVisible(), 'JDBC alanları görünmüyor');
        t.assert(!(await form.locator('#dsn').isVisible()), 'ODBC alanı JDBC seçiliyken görünüyor');
        await form.locator('#driver').selectOption('odbc');   // app.js: alanlar sürücüye göre (CSP altında)
        t.assert(await form.locator('#dsn').isVisible() && !(await form.locator('#host').isVisible()), 'ODBC seçilince alanlar değişmedi');
        await form.locator('#driver').selectOption('jdbc');
        await p.fill('#host', '192.168.200.5');
        await p.fill('#service', 'FIDELIO');
        await p.fill('#username', 'proisv');
        await p.fill('#password', 'e2e-sifre');
        await nav(form.evaluate((f) => f.requestSubmit()));
        await p.locator('.flash-ok').first().waitFor();
        t.assert(await p.inputValue('#host') === '192.168.200.5', 'sunucu kaydedilmedi');
        t.assert(await p.inputValue('#password') === '', 'şifre ekrana geri yazıldı');
        t.assert(!(await p.content()).includes('e2e-sifre'), 'şifre sayfada');
        await nav(p.locator('button[data-connection-test]').click());
        t.assert(await p.locator('[data-connection-result="pending"]').count() === 1, 'bağlantı denemesi sıraya girmedi');
        await open('/settings/migration-center');
        t.assert(await p.locator('[data-components-scheduler-down]').isVisible(), 'zamanlayıcı yokken ilk satırda söylenmiyor');
        t.assert(await p.locator('[data-components] [data-component="java"]').count() === 1, 'kurulacak bileşenler listesi yok');
        t.assert(await p.locator('[data-components] [data-component="connection"]').count() === 1, 'Fidelio bağlantısı satırı yok');
        t.assert(await p.locator('#missing-codes[data-missing-codes]').isVisible(), 'eksik kodlar bölümü yok');
        t.assert(await p.locator('[data-missing-codes] [data-missing-none]').count() === 1, 'aktarım yokken eksik kod listesi boş değil');
    },
};
