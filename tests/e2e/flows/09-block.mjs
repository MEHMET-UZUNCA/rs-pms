// Blok kapasitesi: opsiyon blok uyarır, kesine çevirme amir onayı (gerekçe) ister. Bütün odaları tuttuğu için en son koşar.
const pick = (p, name) => p.locator(`select[name=${name}] option`).evaluateAll((os) => os.find((o) => o.value)?.value).then((v) => p.selectOption(`select[name=${name}]`, v));
const status = (p, value) => p.locator('select[name=block_status] option').evaluateAll((os, re) => os.find((o) => new RegExp(re, 'i').test(o.value + ' ' + o.text))?.value, value)
    .then((v) => p.selectOption('select[name=block_status]', v));

export default {
    async 'opsiyon blok kapasiteyi aşınca uyarır'(t) {
        const p = t.page;
        const day = (n) => { const d = new Date(Date.now() + n * 864e5); return `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`; };
        await t.goto('/blocks/new?type=group');
        await p.fill('[name=code]', 'E2EBLK');
        await p.fill('[name=name]', 'E2E Block');
        await status(p, '^TEN');
        for (const n of ['profile_id', 'rate_code_id', 'market_segment_id', 'source_code_id']) await pick(p, n);
        await p.fill('[name=start_date]', day(20));
        await p.fill('[name=end_date]', day(22));
        await p.locator('input[name^="rooms["]').first().fill('400');
        await t.clickNav('button[data-hotkey="f10 ctrl+enter"]');
        await t.ok('requested 400, available');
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
