// Giriş: kullanıcı adı + şifre, ana sayfa açılır; yanlış şifre girişi açmaz.
export default {
    async 'yanlış şifre reddedilir'(t) {
        await t.goto('/login');
        for (const pic of ['[data-login-background]', '[data-brand-mark]']) {
            t.assert(await t.page.locator(pic).evaluate((i) => i.complete && i.naturalWidth > 0), pic + ' yüklenmedi');
        }
        await t.page.fill('[name=login]', t.user);
        await t.page.fill('[name=password]', 'yanlis-sifre');
        await t.clickNav('form.login-card button.btn-primary', { allowError: true });
        t.assert(t.page.url().includes('/login'), 'yanlış şifreyle giriş açıldı');
    },
    async 'giriş'(t) {
        await t.goto('/login');
        await t.page.fill('[name=login]', t.user);
        await t.page.fill('[name=password]', t.password);
        await t.clickNav('form.login-card button.btn-primary');
        t.assert(!t.page.url().includes('/login'), 'giriş açılmadı');
        await t.page.locator('nav').first().waitFor();
    },
};
