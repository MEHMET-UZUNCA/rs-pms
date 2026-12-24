// Folyo: kayıt (posting) ve ödeme, folyo yazdırma, çıkış; günübirlik çıkışı (oda ücreti çıkışta yazılır) ve harcama hakkı alacaklı çıkış.
const money = (s) => Number(String(s).replace(/[^\d,-]/g, '').replace(',', '.'));

async function balance(t) {
    return money((await t.page.locator('text=/Total balance/').first().innerText()).split(':')[1]);
}

async function inHouseId(t, name) {
    await t.goto('/reservations?f=in-house');
    const id = await t.page.locator('tr[data-id]', { hasText: name }).first().getAttribute('data-id');
    t.assert(id, `içeride "${name}" yok`);
    return id;
}

async function pay(t, amount = null) {
    if (amount !== null) {
        await t.page.fill('form[action$="/folios/payments"] [name=amount]', String(amount));
    }
    await t.clickNav('form[action$="/folios/payments"] button');
    await t.ok('Payment posted');
    t.assert(await balance(t) === 0, 'ödemeden sonra bakiye sıfır değil');
}

// late: çıkış günü iş günü olan misafir. Tohumda iş günü dün, resmî çıkış saati geçmiş olur: önce uyarı, sonra "yine de çık"
async function checkOut(t, { expectRefusal = null, late = false } = {}) {
    await t.clickNav('form[data-checkout] button', { allowError: late || !!expectRefusal });
    if (late) {
        await t.see('has been exceeded');
        await t.clickNav('form:has(input[name=alerts_seen]) button', { allowError: !!expectRefusal });
    }
    if (expectRefusal) {
        await t.see(expectRefusal, '.flash-error');
        return;
    }
    await t.see('Checked Out');
}

export default {
    async 'kayıt ve ödeme'(t) {
        const p = t.page;
        await t.goto(`/folios/reservations/${t.state.reservation}`);
        await p.fill('form[action$="/folios/postings"] [name=code]', '320');
        await p.fill('form[action$="/folios/postings"] [name=amount]', '450');
        await t.clickNav('form[action$="/folios/postings"] button');
        await t.see('450,00', 'table');
        t.assert(await balance(t) >= 450, 'kayıttan sonra bakiye artmadı');
        await pay(t);
    },
    async 'folyo yazdırma'(t) {
        await t.clickNav('a[href$="/print"]');
        t.assert(/\/folios\/\d+\/print/.test(t.page.url()), 'yazdırma sayfası açılmadı');
        await t.see('Duman');
        await t.see('450,00');
    },
    async 'çıkış'(t) {
        await t.goto(`/folios/reservations/${t.state.reservation}`);
        await checkOut(t);
    },
    async 'günübirlik çıkış (oda ücreti çıkışta)'(t) {
        await t.goto(`/folios/reservations/${await inHouseId(t, 'Gunubirlik')}`);
        t.assert(await balance(t) === 0, 'günübirlik folyo başta boş olmalı');
        await checkOut(t, { expectRefusal: 'Day-use room charge', late: true });
        t.assert(await balance(t) > 0, 'günübirlik oda ücreti yazılmadı');
        await pay(t);
        await checkOut(t, { late: true });
    },
    async 'harcama hakkı alacaklı çıkış'(t) {
        // Bakiye ödenir; çıkışta kullanılmayan 300 hak misafire alacak yazılır, çıkış alacakla durur, alacak iade edilip çıkış yapılır
        await t.goto(`/folios/reservations/${await inHouseId(t, 'Smith')}`);
        await pay(t);
        await checkOut(t, { expectRefusal: 'allowance', late: true });
        await t.see('-300,00', 'table');
        t.assert(await balance(t) === -300, 'alacak yazılmadı: bakiye ' + (await balance(t)));
        await pay(t, -300);   // alacak nakit iade edilir (ödeme alanı eksi bakiyeyi doldurmaz)
        await checkOut(t, { late: true });
    },
};
