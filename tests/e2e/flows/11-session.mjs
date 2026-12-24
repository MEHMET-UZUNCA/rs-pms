// Oturum süresi (QA bh): dolunca ekran örtülür, form kapanmadan yerinde yeniden giriş yapılır ve kaydedilir; başka kullanıcıya görünmez.
const NOTE = 'Oturum testi notu';
// Son istek zamanını geri alır (at: kaç dakika önce); bekçi localStorage'daki zamanı okur
const age = (p, minutes) => p.evaluate((m) => {
    const s = JSON.parse(localStorage.getItem('rspms.session'));
    localStorage.setItem('rspms.session', JSON.stringify({ ...s, at: Date.now() - m * 60000 }));
    window.dispatchEvent(new Event('focus'));
}, minutes);

export default {
    async 'süre dolmadan uyarı ve uzatma'(t) {
        const p = t.page;
        // Düzenlenebilir bir kayıt: önceki akışlar kendi rezervasyonunu çıkış yaptırmış olabilir
        await t.goto('/reservations?f=in_house');
        const id = await p.locator('tr[data-id]').first().getAttribute('data-id');
        await t.goto(`/reservations/${id}`);
        const life = Number(await p.locator('[data-session-guard]').getAttribute('data-minutes'));
        await age(p, life - 1);
        await p.locator('[data-session-extend]').waitFor();
        await p.click('[data-session-extend]');
        await p.locator('[data-session-guard]').waitFor({ state: 'hidden' });
        t.assert(await p.locator('form[data-tabs]').isVisible(), 'uzatınca kart görünmüyor');
    },
    async 'süre dolunca yerinde giriş, form korunur'(t) {
        const p = t.page;
        await p.locator('[data-tab-button=notes]').click();
        await p.fill('[name=guest_comments]', NOTE);
        await p.context().clearCookies();   // sunucudaki oturum bitti
        const life = Number(await p.locator('[data-session-guard]').getAttribute('data-minutes'));
        await age(p, life + 1);
        await p.locator('[data-session-pane=login]').waitFor();
        t.assert(!(await p.locator('form[data-tabs]').isVisible()), 'süre dolunca kart görünüyor');
        const stored = await p.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
        t.assert(!stored.includes(NOTE), 'form tarayıcıda saklanıyor');
        await p.fill('[data-session-guard] [name=password]', t.password);
        await p.press('[data-session-guard] [name=password]', 'Enter');
        await p.locator('[data-session-guard]').waitFor({ state: 'hidden' });
        t.assert(await p.inputValue('[name=guest_comments]') === NOTE, 'not kayboldu');
        await t.submit('form[data-tabs]');
        t.assert(await p.inputValue('[name=guest_comments]') === NOTE, 'not kaydedilmedi');
    },
    async 'geri tuşunda oturum sorulur'(t) {
        const p = t.page;
        const card = p.url();
        await t.goto('/reservations');
        await p.goBack();
        await p.waitForFunction(() => !document.body.classList.contains('session-locked'));
        t.assert(p.url() === card && await p.locator('form[data-tabs]').isVisible(), 'geri tuşuyla kart açılmadı');
    },
    async 'başka kullanıcı giriş yaptıysa sayfa açılmaz'(t) {
        const p = t.page;
        await p.evaluate(() => {
            localStorage.setItem('rspms.session', JSON.stringify({ user: 999999, at: Date.now() }));
            window.dispatchEvent(new Event('focus'));
        });
        await p.locator('[data-session-pane=other]').waitFor();
        t.assert(!(await p.locator('form[data-tabs]').isVisible()), 'başka kullanıcıya kart görünüyor');
        await t.clickNav('[data-session-reload]');
        t.assert(!(await p.locator('[data-session-guard]').isVisible()), 'ana sayfada pencere açık kaldı');
    },
};
