// Profil (yeni profil, içerideki misafirde anonimleştirme reddi), A/R hesabı ve ekstresi, kullanıcı listesi, genel ayarlar.
const path = (t, url) => url.replace(t.base, '');
export default {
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
    async 'anonimleştirme reddi (içerideki misafir)'(t) {
        const p = t.page;
        await t.goto('/profiles?type=individual&q=Yılmaz');
        const row = p.locator('tr[data-id]', { hasText: 'Yılmaz' });
        t.assert(await row.count() >= 1, 'içerideki misafirin (1102) profili listede yok');
        await t.goto(path(t, await row.first().getAttribute('data-url-edit')));
        await t.clickNav('button[form=anonymize-form]', { allowError: true });   // onay penceresi kabul edilir
        await t.see('current or future reservation', '.flash-error');
        t.assert(await p.inputValue('#last_name') !== 'Anonim', 'içerideki misafir anonimleştirildi');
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
        await t.goto('/settings/fidelio-import');
        t.assert(await p.locator('[data-sync-cursor=profiles] [data-sync-remaining]').count() === 1, 'profil kartında aktarılan / kalan yok');
        t.assert(await p.locator('[data-sync-preparing=reservations]').count() === 1, 'rezervasyon "hazırlanıyor" görünmüyor');
        t.assert(await p.locator('[data-sync-cursor=reservations] [data-sync-run]').count() === 0, 'hazırlanan rezervasyon aktarımı başlatılabiliyor');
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
};
