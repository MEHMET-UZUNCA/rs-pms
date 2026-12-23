// Bekleme listesi (kart alanları, liste) ve web API anahtarları (bir kez gösterme).
export default {
    async 'bekleme listesi: kart ve liste'(t) {
        const p = t.page;
        await t.goto('/reservations/new?waitlist=1');
        t.assert(await p.isChecked('[data-waitlist]'), 'bekleme listesi işaretli gelmedi');
        t.assert(await p.locator('[data-waitlist-fields] select').count() === 2, 'öncelik / neden alanı yok');
        await t.goto('/waitlist');
        t.assert(await p.locator('[data-waitlist-table]').count() === 1, 'bekleme listesi ekranı yok');
    },
    async 'web API anahtarı: oluştur, bir kez göster'(t) {
        const p = t.page;
        await t.goto('/settings/api-clients');
        const form = 'form[data-api-client-form]';
        await p.fill(`${form} [name="name"]`, 'E2E web');
        await t.submit(form);
        await t.ok();
        t.assert(/^rspms_\w{40}$/.test(await p.inputValue('#api_token')), 'anahtar gösterilmedi');
        await t.goto('/settings/api-clients');
        t.assert(await p.locator('#api_token').count() === 0, 'anahtar ikinci kez göründü');
        t.assert(await p.locator('[data-api-client][data-state="active"]').count() === 1, 'anahtar listede yok');
    },
};
