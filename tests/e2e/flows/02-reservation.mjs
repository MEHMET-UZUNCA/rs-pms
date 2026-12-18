// Yeni rezervasyon: Rate Query (Quick Reservation) → oda tipi satırından kart → misafir, oda, kaydet; sonra girişi navigatörden yap.
export default {
    async 'fiyat sorgusu → kart → kaydet'(t) {
        const p = t.page;
        await t.goto('/quick-reservation?nights=2');
        const bar = await p.locator('select[name=rate] option').evaluateAll((os) => os.find((o) => o.text.startsWith('BAR '))?.value);
        t.assert(bar, 'BAR fiyat kodu listede yok');
        await p.selectOption('select[name=rate]', bar);
        await t.clickNav('form[data-quick-res] button.btn-primary');
        const row = p.locator('tr', { has: p.locator('[data-quick-book=YMT]') });
        t.assert(/\d/.test(await row.locator('td').nth(3).innerText()), 'YMT satırında konaklama toplamı yok');
        await t.clickNav('[data-quick-book=YMT]');
        t.assert(p.url().includes('/reservations/new'), 'kart açılmadı');
        t.assert(await p.inputValue('select[name=rate_code_id]') === bar, 'kart fiyat kodunu almadı');
        await p.fill('[name=last_name]', 'Duman');
        await p.fill('[name=first_name]', 'Test');
        await p.selectOption('[name=nationality_code]', 'TR');
        // Boş ve temiz ilk oda (Vacant / Clean)
        const type = await p.inputValue('select[name=room_type_id]');
        const room = await p.locator('select[name=room_id] option').evaluateAll((os, type) => os.find((o) => o.dataset.type === type && /Vacant \/ Clean/.test(o.text))?.value, type);
        t.assert(room, 'boş temiz oda yok');
        await p.selectOption('select[name=room_id]', room);
        await t.submit('form[data-tabs]');
        const m = p.url().match(/\/reservations\/(\d+)$/);
        t.assert(m, 'kayıttan sonra kart açılmadı: ' + p.url());
        t.state.reservation = m[1];
        t.state.room = (await p.locator('select[name=room_id] option:checked').innerText()).split(' ')[0];
    },
    async 'giriş (check-in)'(t) {
        const p = t.page;
        await t.goto('/reservations?f=upcoming');
        await p.locator(`tr[data-id="${t.state.reservation}"]`).click();
        await t.clickNav('button[data-action=checkin]');
        await t.goto(`/reservations/${t.state.reservation}`);
        await t.see('In House');
    },
    async 'kartta refakatçi'(t) {
        const p = t.page;
        await t.goto(`/reservations/${t.state.reservation}`);
        await p.click('[data-tab-button=profiles]');
        await p.fill('[name=last_name][form=guest-form]', 'Refakat');
        await p.fill('[name=first_name][form=guest-form]', 'Cocuk');
        await p.selectOption('[name=nationality_code][form=guest-form]', 'TR');
        await p.selectOption('[name=role][form=guest-form]', 'child');
        await p.fill('[name=age][form=guest-form]', '8');
        await t.clickNav('[data-companion-submit]');
        await t.ok('Accompanying guest added');
        await p.click('[data-tab-button=profiles]');
        await t.see('Refakat', '[data-tab-panel=profiles]');
    },
};
