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
        t.assert(rooms.includes('1107') && !rooms.includes('1102'), 'HK süzgeci çalışmıyor: ' + rooms.join(','));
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
