// Suite8 "Share with new reservation": navigatörden aç → yeni misafir, 0 yetişkin, master evet → kopya kartı; karttan aç → var olan profil, bağımsız olmayan
// gruba slave katılır; tür ve fiyat düğmeleri. E2E_SHOTS=<klasör>: ekran görüntüleri oraya yazılır (docs/15 §15.13).
const shot = (t, name) => (process.env.E2E_SHOTS ? t.page.screenshot({ path: `${process.env.E2E_SHOTS}/${name}.png` }) : null);
const future = (days) => new Date(Date.now() + days * 864e5).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });

export default {
    async 'asıl rezervasyon'(t) {
        const p = t.page;
        await t.goto(`/quick-reservation?arrival=${future(20)}&nights=2`);
        const bar = await p.locator('select[name=rate] option').evaluateAll((os) => os.find((o) => o.text.startsWith('BAR '))?.value);
        await p.selectOption('select[name=rate]', bar);
        await t.clickNav('form[data-quick-res] button.btn-primary');
        await t.clickNav('[data-quick-book=YMT]');
        await p.fill('[name=last_name]', 'Paylasan');
        await p.fill('[name=first_name]', 'Asil');
        await p.selectOption('[name=nationality_code]', 'TR');
        await p.fill('[name=adults]', '2');
        const type = await p.inputValue('select[name=room_type_id]');
        const room = await p.locator('select[name=room_id] option').evaluateAll((os, type) => os.find((o) => o.dataset.type === type && !o.disabled && o.value)?.value, type);
        await p.selectOption('select[name=room_id]', room);
        await t.submit('form[data-tabs]');
        t.state.shareOriginal = p.url().match(/\/reservations\/(\d+)$/)?.[1];
        t.assert(t.state.shareOriginal, 'asıl kayıt açılmadı');
        await p.locator('[data-share-new]').scrollIntoViewIfNeeded();
        await shot(t, '1-kart');
    },
    async 'navigatörden yeni rezervasyonla paylaş (0 yetişkin, master)'(t) {
        const p = t.page;
        const id = t.state.shareOriginal;
        await t.goto('/reservations?name=Paylasan');
        await p.locator(`tr[data-id="${id}"]`).click();
        await shot(t, '2-navigator');
        await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), p.keyboard.press('Alt+s')]);
        t.assert(p.url().endsWith(`/reservations/${id}/share-new`), 'Alt+S ekranı açmadı: ' + p.url());
        t.assert(await p.inputValue('[name=adults]') === '0', 'yetişkin 0 gelmedi');
        await p.fill('[name=last_name]', 'Paylasan');
        await p.fill('[name=first_name]', 'Yeni');
        await p.check('[name=share_master][value="1"]');
        await shot(t, '3-yeni-paylasim');
        await t.clickNav('[data-share-new-form] button.btn-primary');
        await t.ok('shares the room');
        t.assert(await p.locator('[data-share-role=slave]').count() === 1, 'yeni kayıt slave değil');
        t.assert(await p.inputValue('[name=adults]') === '0', 'kopyada yetişkin 0 değil');
        await p.locator('[data-share]').scrollIntoViewIfNeeded();
        await shot(t, '4-kopya-kart');
    },
    async 'karttan: var olan profil gruba katılır, fiyat bölüşülür, tür değişir'(t) {
        const p = t.page;
        const id = t.state.shareOriginal;
        await t.goto(`/reservations/${id}`);
        await t.clickNav('[data-share-new]');
        t.assert(await p.locator('[data-share-new-roles]').count() === 1, 'master / slave grubu bilgisi yok');
        await p.fill('[data-profile-search]', 'Paylasan');
        await p.locator('[data-profile-results] button', { hasText: 'Yeni' }).first().click();
        t.assert(await p.inputValue('[data-profile-id]') !== '', 'profil seçilmedi');
        await shot(t, '5-var-olan-profil');
        await p.fill('[name=adults]', '1');
        await t.clickNav('[data-share-new-form] button.btn-primary');
        await t.ok('shares the room');
        await t.goto(`/reservations/${id}`);
        await p.selectOption('[data-share-price]', 'split');
        await t.clickNav('[data-share-price-apply]');
        await t.ok();
        await p.locator('[data-share]').scrollIntoViewIfNeeded();
        await shot(t, '6-bolusuldu');
        await t.clickNav('button[form=share-role-form][value=independent]');
        t.assert(await p.locator('[data-share-role=independent]').count() === 1, 'bağımsıza dönmedi');
        await p.locator('[data-share]').scrollIntoViewIfNeeded();
        await shot(t, '7-bagimsiz');
    },
};
