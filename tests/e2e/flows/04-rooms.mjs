// Odalar: Room Rack süzgeçleri, kat hizmeti durum değişikliği, Turndown listesi (ayar açık: E2eSeeder).
async function rackRooms(t) {
    return t.page.locator('[data-room]').evaluateAll((rows) => rows.map((r) => r.dataset.room));
}

async function selectByText(t, select, text) {
    const value = await t.page.locator(`${select} option`).evaluateAll((os, x) => os.find((o) => o.text.trim().startsWith(x))?.value, text);
    t.assert(value, `${select} içinde "${text}" yok`);
    await Promise.all([t.page.waitForNavigation({ waitUntil: 'load' }), t.page.selectOption(select, value)]);
    await t.noErrorFlash();
}

export default {
    async 'Room Rack süzgeçleri'(t) {
        await t.goto('/room-rack');
        const all = await rackRooms(t);
        t.assert(all.includes('1101') && all.includes('1102'), 'rack odaları göstermiyor');

        await selectByText(t, 'select[name=room_type]', 'YMF');
        let rooms = await rackRooms(t);
        t.assert(rooms.length && rooms.length < all.length && rooms.includes('1102') && !rooms.includes('1101'), 'oda tipi süzgeci çalışmıyor: ' + rooms.join(','));

        await selectByText(t, 'select[name=hk]', 'Dirty');
        rooms = await rackRooms(t);
        // Otelin Fidelio ayarı (Room Status after Check In = Dirty): tohumdaki dolu 1102 girişten sonra kirli, süzgece girer; temiz 1108 girmez
        t.assert(rooms.includes('1107') && rooms.includes('1102') && !rooms.includes('1108'), 'HK süzgeci çalışmıyor: ' + rooms.join(','));
        t.assert(t.page.url().includes('room_type='), 'oda tipi süzgeci HK süzgeciyle kayboldu');

        await t.page.goto(t.base + '/room-rack');
        await Promise.all([t.page.waitForNavigation({ waitUntil: 'load' }), t.page.check('input[name=vacant]')]);
        rooms = await rackRooms(t);
        t.assert(rooms.length && !rooms.includes('1102') && !rooms.includes('1108'), '"Yalnız boş" süzgeci dolu / atanmış odayı gösteriyor');

        // Dönem değişince süzgeç kalır (sonraki hafta bağlantısı)
        const next = t.page.locator('a[href*="room-rack"][href*="vacant=1"]').last();
        await t.clickNav(next);
        t.assert(t.page.url().includes('vacant=1'), 'dönem değişince süzgeç kayboldu');
    },
    async 'kat hizmeti durumu (Dirty → Clean)'(t) {
        const p = t.page;
        await t.goto('/housekeeping');
        const row = p.locator('tr[data-room="1107"]');
        t.assert(await row.locator('[data-hk]').getAttribute('data-hk') === 'dirty', '1107 kirli değil');
        await row.locator('input[type=checkbox]').check();
        await t.clickNav('button[name=code][value=CL]');
        t.assert(await p.locator('tr[data-room="1107"] [data-hk]').getAttribute('data-hk') === 'clean', '1107 temiz olmadı');
    },
    async 'yan panel düğmeleri büzülmez (H2-1, H2-2)'(t) {
        // 1366x768 (varsayılan pencere) ve kısa pencere: dikey yan paneldeki düğmeler en az 28 px; panel sığmazsa kaydırılır
        const p = t.page;
        for (const size of [{ width: 1366, height: 768 }, { width: 1366, height: 600 }]) {
            await p.setViewportSize(size);
            // H2-2: folyo (rezervasyon ve rezervasyonsuz hesap) ve fiyat kodu düzenleme yan panelleri
            if (!t.state.accountUrl) {
                await t.goto('/financial-accounts/new');
                await p.fill('form [name=name]', 'E2E yan panel');
                await t.clickNav(p.locator('form button.btn-primary').first());
                t.assert(/\/folios\/account\/\d+/.test(p.url()), 'rezervasyonsuz hesap açılmadı: ' + p.url());
                t.state.accountUrl = new URL(p.url()).pathname;
            }
            if (!t.state.rateUrl) {
                await t.goto('/settings/rate-codes');
                const edit = await p.locator('[data-url-edit]').first().getAttribute('data-url-edit');
                t.assert(edit, 'fiyat kodu düzenleme adresi yok');
                t.state.rateUrl = new URL(edit, t.base).pathname;
            }
            const reservation = t.state.reservation ? `/folios/reservations/${t.state.reservation}` : null;
            const pages = [['/housekeeping', 'aside button[name=code], aside a.btn-side'], ['/queue-rooms', 'aside .btn-side'], ['/out-of-order-rooms', 'aside .btn-side'],
                [t.state.accountUrl, 'aside .btn'], [t.state.rateUrl, 'aside .btn']];
            if (reservation) pages.push([reservation, 'aside .btn']);
            for (const [url, selector] of pages) {
                await t.goto(url);
                const heights = await p.locator(selector).evaluateAll((els) => els.filter((e) => e.offsetParent !== null)
                    .map((e) => [e.textContent.trim().slice(0, 20), Math.round(e.getBoundingClientRect().height)]));
                t.assert(heights.length > 0, `${url}: yan panelde düğme yok`);
                const low = heights.filter(([, h]) => h < 28);
                t.assert(low.length === 0, `${url} ${size.width}x${size.height}: düğme 28 px'ten kısa: ` + low.map(([x, h]) => `${x}=${h}`).join(', '));
            }
        }
        await p.setViewportSize({ width: 1366, height: 768 });
    },
    async 'Turndown listesi'(t) {
        const p = t.page;
        await t.goto('/housekeeping/turndown');
        const row = p.locator('tr[data-turndown-room="1102"]');
        t.assert(await row.getAttribute('data-turndown-status') === 'open', '1102 turndown listesinde açık değil');
        await t.clickNav(row.locator('button[name=status][value=done]'));
        t.assert(await p.locator('tr[data-turndown-room="1102"]').getAttribute('data-turndown-status') === 'done', 'turndown yapıldı işaretlenmedi');
        await t.clickNav(p.locator('tr[data-turndown-room="1102"] button[name=status][value=clear]'));
        t.assert(await p.locator('tr[data-turndown-room="1102"]').getAttribute('data-turndown-status') === 'open', 'geri al çalışmadı');
    },
};
