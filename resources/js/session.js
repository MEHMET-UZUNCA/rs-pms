/*
 * Oturum bekçisi (QA bh): süre dolmadan uyarır ve uzatır; dolunca ekranı örter, form kapanmadan yerinde yeniden giriş ister.
 *  - Kaydedilmemiş form yalnız açık sayfada durur; hiçbir yere yazılmaz. localStorage'da yalnız kullanıcı no ve son istek zamanı vardır
 *    (sekmeler birbirini bilsin diye).
 *  - Ekran örtülüyken içerik görünmez ve kısayollar çalışmaz. Yerinde giriş yalnız aynı kullanıcı içindir; başka kullanıcı giriş yaptıysa
 *    sayfa açılmaz, yalnız yenilenir.
 */
const KEY = 'rspms.session';
const box = document.querySelector('[data-session-guard]');
let memory = null;

function read() {
    try { return JSON.parse(localStorage.getItem(KEY)) ?? memory; } catch { return memory; }
}
function write(user) {
    memory = { user, at: Date.now() };
    try { localStorage.setItem(KEY, JSON.stringify(memory)); } catch { /* gizli pencere: yalnız bu sekme */ }
}

if (document.querySelector('[data-login-screen]')) write(null);   // giriş ekranı: bu tarayıcıda açık oturum yok
if (box) guard();

function guard() {
    const user = Number(box.dataset.user);
    const life = Number(box.dataset.minutes) * 60000;
    const lead = Math.min(120000, life / 4);
    const form = box.querySelector('form');
    const password = box.querySelector('[type=password]');
    const message = box.querySelector('[data-session-message]');
    const title = document.title;
    let pane = null;   // null, warn, login, other
    let last = Date.now();

    const show = (name) => {
        const locked = name === 'login' || name === 'other';
        document.body.classList.toggle('session-locked', locked);
        if (pane === name) return;
        pane = name;
        document.title = locked ? box.dataset.title : title;
        box.querySelectorAll('[data-session-pane]').forEach((p) => { p.hidden = p.dataset.sessionPane !== name; });
        message.textContent = '';
        if (!name) { box.close(); return; }
        if (!box.open) box.showModal();
        (name === 'login' ? password : box.querySelector(`[data-session-pane="${name}"] button`))?.focus();
    };

    /** Geri tuşuyla önbellekten açılan sayfa oturumun açık olduğunu göstermez: sunucu onaylayana kadar içerik görünmez. */
    async function verify() {
        document.body.classList.add('session-locked');
        if (!await check()) { show('login'); message.textContent = box.dataset.connection; }
    }

    /** Sunucudaki oturum: aynı kullanıcıysa süre uzar, formların belirteci yenilenir ve ekran açılır. */
    async function check() {
        let state;
        try {
            const res = await fetch(box.dataset.url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!res.ok && res.status !== 401) throw new Error(`HTTP ${res.status}`);   // sunucu hatası "oturum yok" sayılmaz
            state = res.ok ? await res.json() : { user: null };
        } catch {
            message.textContent = box.dataset.connection;
            return null;
        }
        if (state.user === user) {
            write(user);
            document.querySelectorAll('input[name=_token]').forEach((i) => { i.value = state.token; });
            show(null);
        } else show(state.user ? 'other' : 'login');
        return state;
    }

    function tick() {
        const seen = read();
        if (seen && seen.user === user) last = seen.at;
        if (seen && seen.user && seen.user !== user) return show('other');
        if (pane === 'login' || pane === 'other') {
            if (seen?.user === user && Date.now() - last < life - lead) check();   // başka sekmede yeniden giriş yapıldı
            return;
        }
        const left = life - (Date.now() - last);
        if ((seen && seen.user === null) || left <= -5000) {
            show('login');
            check();   // "Beni hatırla" ya da başka sekmedeki istek oturumu açık tuttuysa ekran geri açılır
        } else if (left <= lead) {
            show('warn');
            box.querySelector('[data-session-left]').textContent = Math.max(0, Math.ceil(left / 1000));
        } else if (pane === 'warn') show(null);
    }

    box.querySelector('[data-session-extend]').addEventListener('click', check);
    box.querySelector('[data-session-reload]').addEventListener('click', () => { location.href = box.dataset.home; });
    box.addEventListener('cancel', (e) => { e.preventDefault(); if (pane === 'warn') check(); });
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const secret = password.value;
        password.value = '';
        message.textContent = '';
        const state = await check();
        if (!state || state.user) return;
        try {
            const res = await fetch(form.action, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': state.token ?? '' },
                body: JSON.stringify({ login: box.dataset.login, password: secret }) });
            if (res.ok) { await check(); return; }
            const body = await res.json().catch(() => ({}));
            message.textContent = res.status === 422 ? Object.values(body.errors ?? {})[0]?.[0] ?? body.message : box.dataset.retry;
        } catch { message.textContent = box.dataset.connection; }
        password.focus();
    });
    // Örtülüyken ekranın kısayolları çalışmaz (yazma ve Enter pencerede işler)
    window.addEventListener('keydown', (e) => { if (pane) e.stopPropagation(); }, true);
    // Süresi dolmuş oturumla gönderilen form boşa gitmesin: önce yerinde giriş, sonra kullanıcı yeniden kaydeder
    window.addEventListener('submit', (e) => {
        if (e.target === form || (e.target.method ?? '').toLowerCase() === 'get') return;
        tick();
        if (pane === 'login' || pane === 'other') { e.preventDefault(); e.stopPropagation(); }
    }, true);
    window.addEventListener('storage', (e) => { if (e.key === KEY) tick(); });
    window.addEventListener('focus', tick);
    window.addEventListener('pageshow', (e) => { if (e.persisted) verify(); });
    document.addEventListener('visibilitychange', tick);
    setInterval(tick, 5000);

    if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') verify();
    else write(user);
}
