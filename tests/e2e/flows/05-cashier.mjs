// Kasa kapatma: önizleme raporu, sayılan nakit boş (sistem tutarı), vardiya kapanır ve kasiyer raporu açılır.
export default {
    async 'kasa kapatma'(t) {
        await t.goto('/cashier');
        await t.clickNav('a[href*="/cashier/shifts/"][data-hotkey]');
        await t.see('CASHIER REPORT');
        await t.goto('/cashier');
        await t.clickNav('form[action$="/cashier/close"] button');
        t.assert(/\/cashier\/shifts\/\d+$/.test(t.page.url()), 'kapanıştan sonra rapor açılmadı');
        await t.see('Closed');
    },
};
