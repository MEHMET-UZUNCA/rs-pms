// Suite8 Early Arrival / Late Departure: kodsuz Ask engellenir, politika ve kuralları, çıkışta soru penceresi (saat seçilince New Amount dolar),
// C/O Options'ta ücret geçmişi, Türkçe ekranlar. Süre gerçek saate bağlı olduğundan günübirlik çıkış saati 00:01 yapılır, sonda geri alınır.
const shot = (t, name) => (process.env.E2E_SHOTS ? t.page.screenshot({ path: `${process.env.E2E_SHOTS}/${name}.png` }) : null);
const options = (t, tab) => t.goto(`/settings/reservation-options?tab=${tab}`);
const saveOptions = (t, o) => t.clickNav('button[data-hotkey="f10 ctrl+enter"]', o);
const dialog = '#early-late-fee-dialog';

export default {
    async 'kodsuz Ask engellenir, kodla açılır'(t) {
        const p = t.page;
        await options(t, 'general');
        t.state.dayUseOut = await p.inputValue('[name=day_use_check_out_time]');
        await p.fill('[name=day_use_check_out_time]', '00:01');
        await saveOptions(t);
        await options(t, 'policies');
        t.assert(await p.inputValue('[name=late_departure_action]') === 'none', 'varsayılan Do nothing değil');
        await p.selectOption('[name=late_departure_action]', 'ask');
        await saveOptions(t, { allowError: true });
        await t.see('choose a department code');
        await p.selectOption('[name=late_departure_code]', '100');
        await p.locator('[name=late_departure_action]').scrollIntoViewIfNeeded();
        await shot(t, 'elf-1-ayar');
        await saveOptions(t);
    },
    async 'politika ve kurallar'(t) {
        const p = t.page;
        await t.goto('/settings/policies?type=early_late&id=new');
        await p.fill('[name=code]', 'STD');
        await p.fill('[name=name]', 'Standard');
        await p.check('[name=is_default]');
        await t.clickNav('button[data-hotkey=f10]');
        for (const [basis, hours, value] of [['hours', '1', '10'], ['default_hourly', '', '10'], ['flat', '', '25']]) {
            await p.selectOption('[name=rule_type]', 'late_departure');
            await p.selectOption('[name=fee_basis]', basis);
            await p.fill('[name=hours]', hours);
            await p.selectOption('[name=amount_type]', 'amount');
            await p.fill('[name=amount_value]', value);
            await t.clickNav('#rule-new button');
            await t.ok('Rule added');
        }
        t.assert(await p.locator('[data-policy-rules] tbody tr').count() === 4, 'üç kural listelenmedi');
        await shot(t, 'elf-2-politika');
    },
    async 'çıkışta soru: saat ve düz ücret New Amount\'u doldurur, ücret yazılır'(t) {
        const p = t.page;
        await t.goto('/reservations/new');
        const day = await p.locator('[data-business-date]').innerText();
        await p.fill('[name=last_name]', 'Gecayrilan');
        await p.fill('[name=first_name]', 'Test');
        await p.selectOption('[name=nationality_code]', 'TR');
        await p.check('input[type=checkbox][name=is_day_use]');
        await p.fill('[name=arrival_date]', day);
        await p.fill('[name=departure_date]', day);
        const bar = await p.locator('select[name=rate_code_id] option').evaluateAll((os) => os.find((o) => o.text.startsWith('BAR'))?.value);
        await p.selectOption('select[name=rate_code_id]', bar);
        const type = await p.locator('select[name=room_type_id] option').evaluateAll((os) => os.find((o) => o.text.startsWith('YMT'))?.value);
        await p.selectOption('select[name=room_type_id]', type);
        const room = await p.locator('select[name=room_id] option').evaluateAll((os, type) => os.find((o) => o.dataset.type === type && !o.disabled && o.value)?.value, type);
        await p.selectOption('select[name=room_id]', room);
        await t.submit('form[data-tabs]');
        const id = t.state.lateGuest = p.url().match(/\/reservations\/(\d+)$/)?.[1];
        t.assert(id, 'kayıt açılmadı');
        await t.goto('/reservations?name=Gecayrilan');
        // Satır özeti (fetch) girişle aynı anda gelirse oturumdaki iletiyi o tüketir: önce özetin yüklenmesi beklenir
        const summary = () => t.see('Previous stays');
        await summary();
        await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), p.keyboard.press('Alt+g')]);
        await summary();
        if (await p.locator('[data-res-alerts] form button').count()) {   // önceki akışların çıkışı odayı kirli bırakmış olabilir
            await t.clickNav('[data-res-alerts] form button');
        }
        await t.ok();
        await t.goto(`/folios/reservations/${id}`);
        await t.clickNav('form[data-checkout] button', { allowError: true });
        await p.locator(dialog).waitFor();
        const amount = () => p.inputValue('#elf-amount');
        await p.selectOption('#elf-hours', '2');
        t.assert(await amount() === '20,00', '2 saat 20,00 olmadı: ' + await amount());
        await p.selectOption('#elf-flat', { index: 1 });
        t.assert(await amount() === '45,00', 'düz ücret eklenmedi: ' + await amount());
        await p.fill('#elf-hourly', '3');
        await p.locator('#elf-hourly').blur();
        t.assert(await amount() === '55,00' && await p.inputValue('#elf-hours') === '', '3 × 10 + 25 olmadı: ' + await amount());
        await p.fill('[name=fee_reason]', 'Agreed');
        await shot(t, 'elf-3-cikis');
        await t.clickNav(`${dialog} button[value=post]`, { allowError: true });
        await t.see('Late departure fee posted: 55,00', '.flash-error');
    },
    async 'C/O Options: geçmiş, Escape kapatır'(t) {
        const p = t.page;
        await t.clickNav('[data-co-options] a[href$="fee=late_departure"]');
        await t.see('55,00', '[data-fee-history]');
        t.assert(!p.url().includes('fee='), '?fee= adreste kaldı');
        await shot(t, 'elf-4-gecmis');
        await p.keyboard.press('Escape');
        t.assert(await p.locator(dialog).isHidden(), 'Escape kapatmadı');
        await t.clickNav('form[action$="/folios/payments"] button');
        await t.clickNav('form[data-checkout] button');
        await t.see('Checked Out');
    },
    async 'Türkçe ekranlar ve ayarların geri alınması'(t) {
        const p = t.page;
        await t.clickNav('button[formaction$="/tr"]');
        await t.goto(`/folios/reservations/${t.state.lateGuest}?fee=late_departure`);
        await t.see('Bu rezervasyonun ücret geçmişi', dialog);
        await shot(t, 'elf-5-tr-gecmis');
        await t.goto('/settings/policies?type=early_late');
        await t.see('Geç Ayrılış', '[data-policy-rules]');
        await shot(t, 'elf-6-tr-politika');
        await options(t, 'policies');
        await p.locator('[name=late_departure_action]').scrollIntoViewIfNeeded();
        await shot(t, 'elf-7-tr-ayar');
        await p.selectOption('[name=late_departure_action]', 'none');
        await saveOptions(t);
        await options(t, 'general');
        await p.fill('[name=day_use_check_out_time]', t.state.dayUseOut);
        await saveOptions(t);
        await t.clickNav('button[formaction$="/en"]');
    },
};
