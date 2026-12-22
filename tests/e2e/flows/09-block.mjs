// Blok kapasitesi: opsiyon blok uyarır, kesine çevirme amir onayı (gerekçe) ister. Bütün odaları tuttuğu için en son koşar.
const pick = (p, name) => p.locator(`select[name=${name}] option`).evaluateAll((os) => os.find((o) => o.value)?.value).then((v) => p.selectOption(`select[name=${name}]`, v));
const status = (p, value) => p.locator('select[name=block_status] option').evaluateAll((os, re) => os.find((o) => new RegExp(re, 'i').test(o.value + ' ' + o.text))?.value, value)
    .then((v) => p.selectOption('select[name=block_status]', v));

const day = (n) => { const d = new Date(Date.now() + n * 864e5); return `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`; };

export default {
    async 'var olan rezervasyon bloğa bağlanır ve çıkarılır'(t) {
        const p = t.page;
        const option = (name, text) => p.locator(`select[name=${name}] option`).evaluateAll((os, x) => os.find((o) => o.text.startsWith(x))?.value, text);
        // Bireysel rezervasyon
        await t.goto(`/reservations/new?arrival=${encodeURIComponent(day(30))}`);
        await p.fill('[name=last_name]', 'Bagla');
        await p.fill('[name=first_name]', 'Test');
        await p.selectOption('[name=nationality_code]', 'TR');
        await p.fill('[name=arrival_date]', day(30));
        await p.fill('[name=departure_date]', day(32));
        const type = await option('room_type_id', 'YMT');
        await p.selectOption('select[name=room_type_id]', type);
        await p.selectOption('select[name=rate_code_id]', await option('rate_code_id', 'BAR'));
        await t.submit('form[data-tabs]');
        const url = p.url().match(/\/reservations\/\d+$/)?.[0];
        t.assert(url, 'kart kaydedilmedi: ' + p.url());
        const rate = await p.inputValue('select[name=rate_code_id]');
        // Aynı oda tipinde 1 odalık blok
        await t.goto('/blocks/new?type=group');
        await p.fill('[name=code]', 'E2EBAG');
        await p.fill('[name=name]', 'E2E Attach');
        await status(p, '^TEN');
        for (const n of ['profile_id', 'rate_code_id', 'market_segment_id', 'source_code_id']) await pick(p, n);
        await p.fill('[name=start_date]', day(29));
        await p.fill('[name=end_date]', day(33));
        await p.fill(`input[name="rooms[${type}]"]`, '1');
        await t.clickNav('button[data-hotkey="f10 ctrl+enter"]');
        await t.ok('E2EBAG');
        // Bağla: fiyat kodu aynı kalır
        await t.goto(url);
        await p.selectOption('select[name=block_id]', await option('block_id', 'E2EBAG'));
        await t.clickNav('[data-block-attach]');
        await t.ok('added to block E2EBAG');
        t.assert(await p.inputValue('select[name=rate_code_id]') === rate, 'fiyat kodu kendiliğinden değişti');
        await t.see('E2EBAG', '[data-block]');
        // Blok bitişini aşan uzatma: uyarır, kaydeder
        const extend = async (n) => { await t.goto(url); await p.fill('[name=departure_date]', day(n)); await t.submit('form[data-tabs]'); };
        await extend(34);
        await t.see('goes beyond the dates of block E2EBAG', '.flash-warn');
        await extend(32);
        // Çıkar: blok yine seçilebilir, kota geri döndü
        await t.clickNav('[data-block-detach]');
        await t.ok('removed from block E2EBAG');
        await t.see('1 left', '[data-block]');
    },
    async 'opsiyon blok kapasiteyi aşınca uyarır'(t) {
        const p = t.page;
        await t.goto('/blocks/new?type=group');
        await p.fill('[name=code]', 'E2EBLK');
        await p.fill('[name=name]', 'E2E Block');
        await status(p, '^TEN');
        for (const n of ['profile_id', 'rate_code_id', 'market_segment_id', 'source_code_id']) await pick(p, n);
        await p.fill('[name=start_date]', day(20));
        await p.fill('[name=end_date]', day(22));
        await p.locator('input[name^="rooms["]').first().fill('400');
        await t.clickNav('button[data-hotkey="f10 ctrl+enter"]');
        await t.ok('E2EBLK');
        await t.see('requested 400, available', '.flash-warn');
        t.state.block = p.url().match(/\/blocks\/(\d+)/)?.[1];
        t.assert(t.state.block, 'blok açılmadı: ' + p.url());
    },
    async 'kesine çevirme gerekçeyle onaylanır'(t) {
        const p = t.page;
        await t.goto(`/blocks/${t.state.block}/edit`);
        await status(p, '^DEF');
        await t.clickNav('button[data-hotkey="f10 ctrl+enter"]', { allowError: true });
        await t.see('requested 400, available', '.flash-error');
        await p.fill('[name=overbook_reason]', 'E2E approval');
        await t.clickNav('button[data-hotkey="f10 ctrl+enter"]');
        await t.ok('E2EBLK');
    },
};
