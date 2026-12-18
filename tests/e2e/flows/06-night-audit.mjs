// Gece kapanışı uçtan uca: ön kontroller (kalan çıkış, gelmeyenler, hesaplar) amir gerekçesiyle geçilir, kapanış biter, iş günü ilerler,
// kapanan günün rapor paketi (arşiv) açılır. Sonra Logo partisi üretilip XML indirilir.
const fmt = (iso) => iso.split('-').reverse().join('.');

export default {
    async 'gece kapanışı'(t) {
        const p = t.page;
        await t.goto('/night-audit');
        const bd = await p.inputValue('form[action$="/night-audit"] [name=business_date]');
        t.state.closed = bd;
        for (const input of await p.locator('input[name^="override["]').all()) {
            await input.fill('E2E duman testi');
        }
        await t.clickNav('form[action$="/night-audit"] button[data-hotkey]');
        await t.ok(`${fmt(bd)} closed`);
        await t.goto(`/night-audit?date=${fmt(bd)}`);
        t.assert(await p.locator('text=/Failed|Hata/').count() === 0, 'kapanış adımlarında hata var');
    },
    async 'rapor paketi (arşiv)'(t) {
        const p = t.page;
        await t.goto(`/reports?archive=${fmt(t.state.closed)}`);
        const links = await p.locator('a[href*="archive="][href*="r="]').evaluateAll((as) => [...new Set(as.map((a) => a.getAttribute('href')))]);
        t.assert(links.length >= 5, 'arşivde rapor yok: ' + links.length);
        for (const href of links) {
            await t.goto(href.replace(t.base, ''));
        }
    },
    async 'Logo partisi indirme'(t) {
        const p = t.page;
        await t.goto(`/logo?date=${fmt(t.state.closed)}`);
        if (!(await p.locator('a[data-logo-download]').count())) {
            await t.clickNav('button[data-logo-generate]');
        }
        const link = p.locator('a[data-logo-download]').first();
        t.assert(await link.count(), 'indirilebilir Logo partisi yok: ' + (await p.locator('[data-logo-error]').allInnerTexts()).join(' | '));
        const [download] = await Promise.all([p.waitForEvent('download'), link.click()]);
        const file = await download.path();
        const { readFileSync } = await import('node:fs');
        const xml = readFileSync(file, 'utf8');
        t.assert(download.suggestedFilename().endsWith('.xml') && xml.includes('<?xml'), 'indirilen dosya XML değil: ' + download.suggestedFilename());
    },
};
