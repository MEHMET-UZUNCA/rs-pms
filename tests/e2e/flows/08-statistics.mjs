// Parti 7: bütçe (yıl ve ay görünümü, aylık dağıtım), manuel istatistikler, Bütçe / Gerçekleşen raporu, favori rapor.
export default {
    async 'bütçe: yıl, ay, günlere dağıt'(t) {
        const p = t.page;
        await t.goto('/statistics/budget');
        t.assert(await p.locator('[data-budget-table] tr[data-month]').count() === 12, 'bütçe yıl tablosunda 12 ay yok');
        await t.clickNav('[data-budget-table] tr[data-month] a.btn');
        const form = 'form[data-budget-month-form]';
        await p.fill(`${form} [name="total[rooms_sold]"]`, '31');
        await p.fill(`${form} [name="total[room_revenue]"]`, '3100');
        await t.submit(form);
        await t.ok();
        t.assert(await p.inputValue('[data-budget-days] tbody tr:first-child input[name$="[rooms_sold]"]') === '1', 'ay toplamı günlere dağıtılmadı');
        await p.fill('[data-budget-days] tbody tr:first-child input[name$="[fnb_revenue]"]', '250,50');
        await t.submit('form[data-budget-days-form]');
        await t.ok();
    },
    async 'manuel istatistikler'(t) {
        const p = t.page;
        await t.goto('/statistics/manual');
        t.assert(await p.locator('[data-mstat-table] input[name="v[BFC]"]').count() === 1, 'BFC sayacı yok');
        await p.fill('[name="v[BFC]"]', '42');
        await t.submit('form[data-mstat-form]');
        await t.ok();
        t.assert(await p.inputValue('[name="v[BFC]"]') === '42', 'manuel istatistik kaydedilmedi');
    },
    async 'Bütçe / Gerçekleşen ve Manager raporu'(t) {
        const p = t.page;
        await t.goto('/reports?r=budget_actual&show=1');
        t.assert(await p.locator('[data-report-table] tbody tr').count() >= 9, 'Bütçe / Gerçekleşen satırları yok');
        await t.goto('/reports?r=manager&show=1');
        t.assert(await p.locator('[data-report-table] tbody tr', { hasText: 'BFC' }).count() === 1, 'Manager raporunda manuel istatistik yok');
    },
    async 'favori rapor kaydet ve aç'(t) {
        const p = t.page;
        await t.goto('/reports?r=free_rooms&show=1');
        await p.locator('[data-saved-details] summary').click();
        await p.fill('[data-saved-form] [name=title]', 'E2E boş odalar');
        await t.submit('form[data-saved-form]');
        await t.ok('E2E boş odalar');
        await t.see('E2E boş odalar', '[data-saved-banner]');
        const link = p.locator('[data-saved-report]', { hasText: 'E2E boş odalar' });
        t.assert(await link.count() === 1, 'favori rapor ağacında yok');
        await t.clickNav(link);
        t.assert(await p.locator('[data-report-table]').count() === 1, 'favori rapor açılmadı');
    },
    async 'Mutabakat → Günlük doluluk'(t) {
        const p = t.page;
        await t.goto('/reconciliation/daily');   // mutabakat ana ekranı ODBC sürücüsü olmadan hata yazar
        t.assert(await p.locator('[data-daily-table] tbody tr[data-day]').count() === 14, 'iki haftalık gün satırı yok');
        await t.clickNav(p.locator('[data-daily-table] tbody tr[data-day] a').first());
        t.assert(await p.locator('[data-navigator-query] [name=stay]').count() === 1, 'günden rezervasyon listesine geçilmedi');
    },
};
