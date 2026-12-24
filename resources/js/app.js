/*
 * RS PMS ekran davranışları (bağımlılık yok):
 *  - Fidelio kısayolları: data-hotkey="alt+n" olan öğe tuşa basılınca tıklanır ("escape", "delete", "enter" da olur).
 *  - Menü çubuğu: tıkla aç, dışarı tıkla / Esc kapat; açıkken fareyle diğer menüye geçilir.
 *  - Liste (data-grid): tıkla seç, ↑/↓ gez, Enter / çift tık düzenle; seçime bağlı düğmeler (data-needs-selection) seçili satırın
 *    adreslerini (data-url-*) kullanır. Hızlı arama (data-grid-filter) satırları anında süzer.
 *  - Onay: data-confirm="…" olan form gönderilmeden önce sorar.
 */
import './session.js';

// Arayüz dili <html lang> özniteliğinden; ekranlardaki metinler sunucuda lang/<dil>/pms.php'den gelir, burada yalnız betik mesajları var.
const LANG = document.documentElement.lang === 'tr' ? 'tr' : 'en';
const T = {
    en: { notLoaded: 'Information could not be loaded.', connection: 'Connection error.' },
    tr: { notLoaded: 'Bilgi alınamadı.', connection: 'Bağlantı hatası.' },
}[LANG];

const isTyping = (el) => el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));

function keyName(e) {
    const parts = [];
    if (e.ctrlKey) parts.push('ctrl');
    if (e.altKey) parts.push('alt');
    if (e.shiftKey && (e.key.length > 1 || e.ctrlKey || e.altKey)) parts.push('shift');
    let key = e.key.toLowerCase();
    if ((e.altKey || e.ctrlKey) && e.code?.startsWith('Key')) key = e.code.slice(3).toLowerCase(); // Alt/Ctrl+harf: klavye düzeninden bağımsız (Türkçe ı/i)
    if (e.code?.startsWith('Digit') && (e.altKey || e.ctrlKey)) key = e.code.slice(5);
    parts.push(key === ' ' ? 'space' : key);
    return parts.join('+');
}

document.addEventListener('keydown', (e) => {
    const name = keyName(e);
    const modal = document.querySelector('[data-modal]:not([hidden])');   // açık pencere varken yalnız onun kısayolları
    const matches = [...(modal ?? document).querySelectorAll('[data-hotkey]')].filter((el) => el.dataset.hotkey.split(' ').includes(name) && !el.disabled);
    // Önce ekrandaki görünür düğme, yoksa genel kısayol (Quick Keys)
    const target = matches.find((el) => el.offsetParent !== null && !el.hasAttribute('data-hotkey-global')) ?? matches.find((el) => el.hasAttribute('data-hotkey-global'));
    if (!target) return;
    if (name === 'ctrl+a' && isTyping(document.activeElement) && target.hasAttribute('data-hotkey-global')) return; // yazarken Ctrl+A: tümünü seç
    const plain = !e.altKey && !e.ctrlKey && !['escape', 'f1', 'f2', 'f3', 'f4', 'f5', 'f6', 'f7', 'f8', 'f9', 'f10', 'f11', 'f12'].includes(name);
    if (plain && isTyping(document.activeElement)) return; // Delete/Enter yazarken alana aittir
    if (name === 'escape' && document.querySelector('.menu-root.is-open')) return;
    e.preventDefault();
    target.focus?.();
    target.click();
});

// Pencere (data-modal): data-modal-open="id" açar, data-modal-close kapatır; açılınca [data-autofocus] odaklanır.
// select[data-submit-on-enter]: Enter ya da çift tık formu gönderir (ör. Select Profile Type).
document.addEventListener('click', (e) => {
    const open = e.target.closest('[data-modal-open]');
    if (open) {
        const modal = document.getElementById(open.dataset.modalOpen);
        modal.hidden = false;
        modal.querySelector('[data-autofocus]')?.focus();
        loadRemote(modal);
    }
    const close = e.target.closest('[data-modal-close]');
    if (close) close.closest('[data-modal]').hidden = true;
});
// Pencere içindeki [data-remote="x"]: açılınca gridde seçili satırın data-url-x adresinden HTML bölümü yüklenir (ör. iptal cezası).
async function loadRemote(modal) {
    const submit = modal.querySelector('[data-modal-submit]');   // bölümsüz ya da [data-blocks-submit] varken onaylanamaz
    if (submit) submit.disabled = true;
    for (const box of modal.querySelectorAll('[data-remote]')) {
        box.innerHTML = '';
        const key = box.dataset.remote;
        const row = document.getElementById(box.dataset.remoteGrid)?.querySelector('tr.is-selected');
        const url = box.dataset.remoteUrl ?? row?.dataset[`url${key[0].toUpperCase()}${key.slice(1)}`];
        box.dataset.loading = url ?? '';
        if (!url) continue;
        try {
            const res = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const html = res.ok ? await res.text() : '';
            if (box.dataset.loading !== url) return;   // bu arada başka rezervasyon için açılmış: geç gelen yanıt yok sayılır
            if (res.ok) {
                box.innerHTML = html;
                box.querySelectorAll('[data-fee-form]').forEach(updateFee);
                box.querySelector('[data-autofocus]')?.focus();
                if (submit) submit.disabled = !!box.querySelector('[data-blocks-submit]');
            } else if (submit) box.textContent = T.notLoaded;
        } catch { if (submit) box.textContent = T.connection; /* iptal penceresi bölümsüz de çalışır */ }
    }
}

// No-show ücreti ([data-fee-form]): seçilen yöntemin alanları açılır, folyoya yazılacak tutar anında görünür. Kuruş ve yüzdebir tamsayılarıyla
// hesaplanır (ManualNoShow::percentOf ile aynı yuvarlama); ekrandaki tutar fee_shown ile gider, sunucu yeniden hesaplayıp karşılaştırır.
function hundredths(value) {   // App\Support\AmountInput ile aynı kural: "1.250,50", "1250.5", "1.000" (bin)
    let v = value.replace(/[\s\u00A0\u202F₺$€£]/g, '');
    const comma = v.lastIndexOf(','), dot = v.lastIndexOf('.');
    if (comma >= 0 && dot >= 0) v = comma > dot ? v.replaceAll('.', '').replace(',', '.') : v.replaceAll(',', '');
    else if (comma >= 0) v = v.split(',').length > 2 ? v.replaceAll(',', '') : v.replace(',', '.');
    else if (v.split('.').length > 2 || /^[1-9]\d{0,2}\.\d{3}$/.test(v)) v = v.replaceAll('.', '');
    return /^\d*\.?\d*$/.test(v) && /\d/.test(v) ? Math.round(Number(v) * 100) : null;
}
function updateFee(form) {
    const field = (name) => form.querySelector(`[name=${name}]`);
    const shown = field('fee_shown'), result = form.querySelector('[data-fee-result]');
    if (!shown || !result) return;
    const method = form.querySelector('[name=fee_method]:checked')?.value;
    form.querySelectorAll('[data-fee-part]').forEach((part) => {
        part.hidden = part.dataset.feePart !== method;
        part.classList.toggle('hidden', part.hidden);
        part.querySelectorAll('input').forEach((i) => { i.disabled = part.hidden || (i.name === 'fee_basis' && i.dataset.basisCents === undefined); });
    });
    let cents = null;
    if (method === 'free') cents = 0;
    if (method === 'amount') cents = hundredths(field('fee_amount').value);
    if (method === 'percent') {
        const basis = form.querySelector('[name=fee_basis]:checked')?.dataset.basisCents, percent = hundredths(field('fee_percent').value);
        if (basis !== undefined && percent !== null && percent <= 10000) cents = Math.floor((Number(basis) * percent + 5000) / 10000);
    }
    shown.value = cents ?? '';
    result.textContent = cents === null ? '—' : `${(cents / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${form.dataset.currency}`;
}
document.addEventListener('input', (e) => { const form = e.target.closest?.('[data-fee-form]'); if (form) updateFee(form); });
document.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && e.target.matches?.('select[data-submit-on-enter]')) { e.preventDefault(); e.target.form.requestSubmit(); }
});
document.addEventListener('dblclick', (e) => {
    const select = e.target.closest('select[data-submit-on-enter]');
    if (select) select.form.requestSubmit();
});

// Menü çubuğu
const fold = (s) => s.toLocaleLowerCase('tr').replaceAll('ı', 'i').normalize('NFD').replace(/[\u0300-\u036f]/g, '');   // "doviz" = "döviz"
// Türkçe ek farkı: "fiyat kodu" → "Fiyat kodları", "oda tipi" → "Oda tipleri" (sözcük ya da eki atılmış kökü geçmeli; kök en az 3 harf)
const stem = (w) => { const s = w.replace(/(lari|leri|lar|ler|si|su|i|u)$/, ''); return s.length >= 3 ? s : w; };
const searchMatch = (text, query) => { const t = fold(text); return fold(query).split(/\s+/).filter(Boolean).every((w) => t.includes(w) || t.includes(stem(w))); };
window.pmsSearchMatch = searchMatch;   // rapor ağacı araması da kullanır (reports/index)
function filterMenu(input) {   // Ayarlar menüsünde arama: yazılan bütün sözcükler geçmeli
    const drop = input.closest('.menu-drop');
    let any = false;
    drop.querySelectorAll('.menu-group').forEach((g) => {
        let shown = false;
        g.querySelectorAll('a').forEach((a) => {
            // data-search-only: sekmeli ekranın sekmeleri yalnız aramada görünür
            a.hidden = (a.hasAttribute('data-search-only') && input.value.trim() === '') || !searchMatch(a.dataset.search ?? a.textContent, input.value);
            shown ||= !a.hidden;
        });
        g.hidden = !shown;
        any ||= shown;
    });
    drop.querySelector('[data-menu-empty]').hidden = any;
}
function placeMenu(root) {   // açılan menü sağdan taşıyorsa ekranın içine kaydırılır (gruplu Ayarlar menüsü)
    const drop = root.querySelector('.menu-drop');
    if (!drop) return;
    drop.style.left = '';
    const over = drop.getBoundingClientRect().right - (document.documentElement.clientWidth - 8);
    if (over > 0) drop.style.left = `${-Math.min(over, root.getBoundingClientRect().left - 8)}px`;
    drop.style.minWidth = '';
    const search = drop.querySelector('[data-menu-search]');
    if (search) {
        search.value = '';
        filterMenu(search);
        drop.style.minWidth = `${drop.offsetWidth}px`;   // süzülünce menü daralıp yer değiştirmesin
        search.focus({ preventScroll: true });
    }
}
document.addEventListener('input', (e) => { if (e.target.matches('[data-menu-search]')) filterMenu(e.target); });
document.addEventListener('keydown', (e) => {   // aramada Enter ilk sonucu açar, aşağı ok sonuçlara iner
    if (!e.target.matches?.('[data-menu-search]') || !['Enter', 'ArrowDown'].includes(e.key)) return;
    e.preventDefault();
    e.stopPropagation();
    const first = e.target.closest('.menu-drop').querySelector('.menu-group:not([hidden]) a:not([hidden])');
    if (e.key === 'ArrowDown') first?.focus();
    else if (e.target.value.trim() !== '') first?.click();
}, true);
document.addEventListener('click', (e) => {
    const root = e.target.closest('.menu-root');
    const opened = document.querySelector('.menu-root.is-open');
    if (opened && opened !== root) opened.classList.remove('is-open');
    if (root && e.target.closest('.menu-item') && root.classList.toggle('is-open')) placeMenu(root);
});
document.addEventListener('mouseover', (e) => {
    const root = e.target.closest('.menu-root');
    const opened = document.querySelector('.menu-root.is-open');
    if (root && opened && opened !== root) { opened.classList.remove('is-open'); root.classList.add('is-open'); placeMenu(root); }
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') document.querySelector('.menu-root.is-open')?.classList.remove('is-open');
});

// Liste
function initGrid(grid) {
    const rows = () => [...grid.querySelectorAll('tbody tr[data-id]')].filter((r) => !r.hidden);
    const buttons = [...document.querySelectorAll(`[data-needs-selection="${grid.id}"]`)];

    // Seçili satırın alt paneli (data-detail-target) sayfa yenilenmeden yüklenir (data-url-detail).
    const detail = grid.dataset.detailTarget ? document.querySelector(grid.dataset.detailTarget) : null;
    let detailTimer = null;
    let detailFor = null;
    function loadDetail(row) {
        if (!detail) return;
        const url = row?.dataset.urlDetail;
        if (!url) { detail.innerHTML = detail.dataset.empty ?? ''; detailFor = null; return; }
        if (detailFor === url) return;
        detailFor = url;
        clearTimeout(detailTimer);
        detailTimer = setTimeout(async () => {
            try {
                const res = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (detailFor === url) detail.innerHTML = res.ok ? await res.text() : `<p class="p-3 text-danger">${T.notLoaded}</p>`;
            } catch { if (detailFor === url) detail.innerHTML = `<p class="p-3 text-danger">${T.connection}</p>`; }
        }, 120);
    }

    // Alt paneldeki sayfa bağlantıları (data-detail-link, ör. profil geçmişi sayfaları) paneli yerinde yeniler
    detail?.addEventListener('click', async (e) => {
        const link = e.target.closest('a[data-detail-link]');
        if (!link) return;
        e.preventDefault();
        try {
            const res = await fetch(link.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            detail.innerHTML = res.ok ? await res.text() : `<p class="p-3 text-danger">${T.notLoaded}</p>`;
        } catch { detail.innerHTML = `<p class="p-3 text-danger">${T.connection}</p>`; }
    });

    function select(row, scroll = true) {
        grid.querySelectorAll('tr.is-selected').forEach((r) => r.classList.remove('is-selected'));
        if (row) {
            row.classList.add('is-selected');
            if (scroll) row.scrollIntoView({ block: 'nearest' });
        }
        loadDetail(row);
        buttons.forEach((b) => {
            const url = row?.dataset[`url${b.dataset.action[0].toUpperCase()}${b.dataset.action.slice(1)}`];
            if (b.tagName === 'A') { if (url) b.href = url; else b.removeAttribute('href'); }
            if (b.form && url) b.form.action = url;
            b.disabled = !url;
            b.classList.toggle('pointer-events-none', !url);
            b.classList.toggle('opacity-40', !url);
        });
        // Aynı işin iki düğmesi (ör. Giriş / odasız gelişte oda seçtiren Giriş): data-hide-without-url adresi yoksa, data-hide-when satırda o adres varsa gizli
        buttons.forEach((b) => {
            if (b.hasAttribute('data-hide-without-url')) b.hidden = !row?.dataset[`url${b.dataset.action[0].toUpperCase()}${b.dataset.action.slice(1)}`];
            if (b.dataset.hideWhen) b.hidden = !!row?.dataset[b.dataset.hideWhen];
        });
        // Düğme neden pasif / ne yapacak: satırın data-reason-<iş> metni [data-reason-for="<iş>"] altında
        document.querySelectorAll('[data-reason-for]').forEach((p) => {
            const text = row?.dataset[`reason${p.dataset.reasonFor[0].toUpperCase()}${p.dataset.reasonFor.slice(1)}`] ?? '';
            p.textContent = text;
            p.hidden = text === '';
        });
    }

    grid.addEventListener('click', (e) => { const r = e.target.closest('tr[data-id]'); if (r) select(r, false); });
    grid.addEventListener('dblclick', (e) => { const r = e.target.closest('tr[data-id]'); if (r?.dataset.urlEdit) location.href = r.dataset.urlEdit; });
    document.addEventListener('keydown', (e) => {
        if (e.altKey || e.ctrlKey || document.querySelector('.menu-root.is-open')) return;
        const filterFocused = document.activeElement?.dataset.gridFilter === grid.id;
        if (isTyping(document.activeElement) && !filterFocused) return;
        const list = rows();
        const current = grid.querySelector('tr.is-selected');
        const i = list.indexOf(current);
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            const next = e.key === 'ArrowDown' ? list[Math.min(i + 1, list.length - 1)] : list[Math.max(i - 1, 0)];
            select(next ?? list[0]);
        } else if (e.key === 'Enter' && current?.dataset.urlEdit && !filterFocused) {
            e.preventDefault();
            location.href = current.dataset.urlEdit;
        }
    });

    const filter = document.querySelector(`[data-grid-filter="${grid.id}"]`);
    filter?.addEventListener('input', () => {
        const q = filter.value.trim().toLocaleLowerCase('tr');
        grid.querySelectorAll('tbody tr[data-id]').forEach((r) => { r.hidden = q !== '' && !r.textContent.toLocaleLowerCase('tr').includes(q); });
        const empty = grid.querySelector('[data-grid-empty]');
        if (empty) empty.hidden = rows().length > 0;
        const cur = grid.querySelector('tr.is-selected');
        if (!cur || cur.hidden) select(rows()[0] ?? null, false);
    });
    filter?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); filter.form?.requestSubmit(); } });

    const initial = grid.querySelector(`tr[data-id="${grid.dataset.selected}"]`) ?? rows()[0] ?? null;
    select(initial);
}
document.querySelectorAll('[data-grid]').forEach(initGrid);

document.addEventListener('submit', (e) => {
    const msg = e.target.dataset.confirm ?? e.submitter?.dataset.confirm;
    if (msg && !confirm(msg)) e.preventDefault();
});

// Early Arrival / Late Departure penceresi (sunucu açık gönderir): odak ve seçilen saat / saatlik ücret / düz ücretten New Amount.
// Hesabı sunucu da aynı kuralla yapar; saat ve saatlik adet birbirini dışlar.
const feeDialog = document.getElementById('early-late-fee-dialog');
if (feeDialog) {
    feeDialog.querySelector('[data-autofocus]')?.focus();
    const here = new URL(location.href);   // ?fee= adreste kalmaz: yenileme ya da sonraki işlemin geri dönüşü pencereyi yeniden açmasın
    if (here.searchParams.has('fee')) {
        here.searchParams.delete('fee');
        history.replaceState(history.state, '', here);
    }
    const box = feeDialog.querySelector('[data-fee-override]');
    box?.addEventListener('change', (e) => {
        const [hours, hourly, flat, amount] = ['hours', 'hourly', 'flat', 'amount'].map((id) => box.querySelector(`#elf-${id}`));
        if (e.target === amount) return;
        if (e.target === hours && hourly) hourly.value = '';
        if (e.target === hourly && hours) hours.value = '';
        const picked = (el) => Number(el?.selectedOptions[0]?.dataset.amount ?? 0);
        const count = parseInt(hourly?.value, 10) || 0;
        const base = hours?.value ? picked(hours) : count ? count * Number(hourly.dataset.amount) : Number(box.dataset.base);
        amount.value = hours?.value || count || flat?.value ? (base + picked(flat)).toFixed(2).replace('.', ',') : '';
    });
}

// Saat (durum çubuğu)
const clock = document.querySelector('[data-clock]');
if (clock) {
    const tick = () => { clock.textContent = new Date().toLocaleTimeString(LANG === 'tr' ? 'tr-TR' : 'en-GB', { hour: '2-digit', minute: '2-digit' }); };
    tick();
    setInterval(tick, 15000);
}

// Outlet formu: kod listesi süzme, "yalnız seçilenler", varsayılan kod seçeneklerini seçili kodlarla eşitleme
const codeList = document.querySelector('[data-code-list]');
if (codeList) {
    const filter = document.querySelector('[data-code-filter]');
    const onlySelected = document.querySelector('[data-code-only-selected]');
    const counter = document.querySelector('[data-code-count]');
    const defaultSelect = document.querySelector('[data-default-code]');
    const apply = () => {
        const q = (filter?.value ?? '').trim().toLocaleLowerCase('tr');
        codeList.querySelectorAll('tr[data-code]').forEach((r) => {
            const box = r.querySelector('input[type=checkbox]');
            r.hidden = (q !== '' && !r.textContent.toLocaleLowerCase('tr').includes(q)) || (onlySelected?.checked && !box.checked);
            r.classList.toggle('is-selected', box.checked);
        });
        const checked = [...codeList.querySelectorAll('input[type=checkbox]:checked')];
        if (counter) counter.textContent = checked.length;
        if (defaultSelect) {
            const current = defaultSelect.value;
            defaultSelect.querySelectorAll('option[value]:not([value=""])').forEach((o) => o.remove());
            checked.forEach((box) => {
                const o = new Option(`${box.dataset.no} ${box.dataset.name}`, box.value);
                defaultSelect.add(o);
            });
            defaultSelect.value = checked.some((b) => b.value === current) ? current : '';
        }
    };
    codeList.addEventListener('change', apply);
    filter?.addEventListener('input', apply);
    filter?.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
    onlySelected?.addEventListener('change', apply);
    apply();
}

// Başka forma gönderen düğme (form="…"): içinde durduğu formdaki alanları hedef forma kopyalar. data-copy-fields="from,to"
// (ör. cari hesap ekstresini e-postayla gönder: tarih alanları GET formunda, gönderim POST formuyla). Satır içi onclick yok (CSP).
document.addEventListener('click', (e) => {
    const button = e.target.closest('[data-copy-fields]');
    const source = button?.closest('form');
    if (!button || !source || !button.form || button.form === source) return;
    for (const name of button.dataset.copyFields.split(',')) {
        if (button.form.elements[name] && source.elements[name]) button.form.elements[name].value = source.elements[name].value;
    }
});

// Satır ekle / sil (ör. departman kodunun tarihli vergi satırları): data-rows tablosu, data-row-template şablonu (__i__ yerine sıra no)
document.addEventListener('click', (e) => {
    const add = e.target.closest('[data-row-add]');
    if (add) {
        const table = document.querySelector(`[data-rows="${add.dataset.rowAdd}"]`);
        const index = Number(table.dataset.nextIndex || 0);
        table.dataset.nextIndex = index + 1;
        const html = table.querySelector('template[data-row-template]').innerHTML.replaceAll('__i__', index);
        table.tBodies[0].insertAdjacentHTML('beforeend', html);
        table.tBodies[0].lastElementChild.querySelector('select, input')?.focus();
    }
    const remove = e.target.closest('[data-row-remove]');
    if (remove) remove.closest('[data-row]').remove();
});

// Sekmeler (Rezervasyon Kartı ve profil kartı: Alt+1 … Alt+0; Chrome Ctrl+1..8'i sekme geçişine ayırır — SORU-15): [data-tabs] içinde data-tab-button / data-tab-panel. Hatalı alan varsa onun sekmesi açılır.
document.querySelectorAll('[data-tabs]').forEach((root) => {
    const buttons = [...root.querySelectorAll('[data-tab-button]')];
    const show = (id) => {
        buttons.forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tabButton === id)));
        root.querySelectorAll('[data-tab-panel]').forEach((p) => { p.hidden = p.dataset.tabPanel !== id; });
        try { sessionStorage.setItem('tab:' + location.pathname, id); } catch {}
    };
    buttons.forEach((b) => b.addEventListener('click', () => show(b.dataset.tabButton)));
    const invalid = root.querySelector('.input-error')?.closest('[data-tab-panel]')?.dataset.tabPanel;
    let saved = null;
    try { saved = sessionStorage.getItem('tab:' + location.pathname); } catch {}
    // data-tabs-initial: sunucunun açtırdığı sekme (ör. profil ekinden dönüş), yoksa son açılan
    const has = (id) => id && buttons.some((b) => b.dataset.tabButton === id);
    const initial = root.dataset.tabsInitial;
    show(invalid ?? (has(initial) ? initial : (has(saved) ? saved : buttons[0]?.dataset.tabButton)));
});

// Oda listesi seçili oda tipine göre süzülür
const roomType = document.querySelector('[data-room-type]');
const roomSelect = document.querySelector('[data-room-select]');
if (roomType && roomSelect) {
    const filterRooms = () => {
        roomSelect.querySelectorAll('option[data-type]').forEach((o) => { o.hidden = o.dataset.type !== roomType.value; });
        if (roomSelect.selectedOptions[0]?.hidden) roomSelect.value = '';
    };
    roomType.addEventListener('change', filterRooms);
    filterRooms();
    // Seçilen tarihlerde başka rezervasyona atanmış oda "atanmış" yazar ve seçilemez; geliş / çıkış değişince yenilenir
    const iso = (v) => { const m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec((v || '').trim()); return m ? `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}` : null; };
    const arrival = document.querySelector('#arrival_date');
    const departure = document.querySelector('#departure_date');
    const markBooked = () => {
        const from = iso(arrival?.value);
        const to = iso(departure?.value);
        if (!from || !to) return;
        const last = new Date(to + 'T00:00:00Z');
        last.setUTCDate(last.getUTCDate() - 1);
        const lastNight = [last.toISOString().slice(0, 10), from].sort()[1];
        roomSelect.querySelectorAll('option[data-label]').forEach((o) => {
            const hit = JSON.parse(o.dataset.booked || '[]').find((b) => b[0] <= lastNight && b[1] >= from);
            o.disabled = !!hit;   // kendi rezervasyonunun gecesi listeye girmez (sunucu)
            o.textContent = hit ? `${o.dataset.label.split(' · ')[0]} · ${roomSelect.dataset.assignedText.replace('#', hit[2])}${o.dataset.label.includes(' · ⇄') ? ' · ⇄' + o.dataset.label.split(' · ⇄')[1] : ''}` : o.dataset.label;
        });
        if (roomSelect.selectedOptions[0]?.disabled) roomSelect.value = '';
    };
    [arrival, departure].forEach((i) => i?.addEventListener('change', markBooked));
}

// Profil arama: soyad yazılır, var olan profil seçilirse yeni misafir alanları gizlenir
const profileSearch = document.querySelector('[data-profile-search]');
if (profileSearch) {
    const results = document.querySelector('[data-profile-results]');
    const idInput = document.querySelector('[data-profile-id]');
    const chosen = document.querySelector('[data-profile-chosen]');
    const newGuest = document.querySelectorAll('[data-new-guest], [data-new-guest-label]');
    let timer;
    // Kara listedeki misafir kırmızı ve nedeniyle gösterilir (Fidelio uyarısı); rezervasyon engellenmez.
    const label = (p) => `${p.display_name}${p.nationality_code ? ' · ' + p.nationality_code : ''}${p.status === 'blacklisted' ? ` — ${profileSearch.dataset.blacklisted}: ${p.blacklist_reason ?? ''}` : ''}`;
    const choose = (p) => {
        idInput.value = p ? p.id : '';
        idInput.dispatchEvent(new Event('change'));   // anlaşmalı fiyat önerisi yenilenir (HATA-61)
        chosen.textContent = p ? label(p) : '';
        chosen.classList.toggle('hidden', !p);
        chosen.classList.toggle('!text-danger', p?.status === 'blacklisted');
        newGuest.forEach((el) => el.classList.toggle('hidden', !!p));
        results.classList.add('hidden');
    };
    profileSearch.addEventListener('input', () => {
        clearTimeout(timer);
        if (idInput.value) choose(null);
        const q = profileSearch.value.trim();
        if (q.length < 2) { results.classList.add('hidden'); return; }
        timer = setTimeout(async () => {
            const res = await fetch(`${profileSearch.dataset.profileSearch}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
            const list = res.ok ? await res.json() : [];
            results.replaceChildren(...list.map((p) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'block w-full text-left px-2 py-1 hover:bg-brand-50' + (p.status === 'blacklisted' ? ' text-danger font-semibold' : '');
                b.textContent = label(p);
                b.addEventListener('click', () => { choose(p); profileSearch.value = p.display_name; });
                return b;
            }));
            results.classList.toggle('hidden', list.length === 0);
        }, 200);
    });
}

// Profil seç (profil bağlantıları): [data-profile-pick-box] içinde arama kutusu, gizli id ve sonuç listesi
document.querySelectorAll('[data-profile-pick-box]').forEach((box) => {
    const input = box.querySelector('[data-profile-pick]');
    const idInput = box.querySelector('[data-profile-pick-id]');
    const results = box.querySelector('[data-profile-pick-results]');
    // H2-7: bağlantı türü seçiliyse öneriler o türün kabul ettiği profillerle süzülür; tür değişince seçim temizlenir
    const relation = box.dataset.relationSelect ? document.querySelector(box.dataset.relationSelect) : null;
    relation?.addEventListener('change', () => { idInput.value = ''; input.value = ''; results.classList.add('hidden'); });
    let timer;
    input.addEventListener('input', () => {
        clearTimeout(timer);
        idInput.value = '';
        const q = input.value.trim();
        if (q.length < 2) { results.classList.add('hidden'); return; }
        timer = setTimeout(async () => {
            const rel = relation ? `&relation=${encodeURIComponent(relation.value)}` : '';
            const res = await fetch(`${input.dataset.profilePick}?q=${encodeURIComponent(q)}${rel}`, { headers: { Accept: 'application/json' } });
            const list = res.ok ? await res.json() : [];
            results.replaceChildren(...list.map((p) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'block w-full text-left px-2 py-1 hover:bg-brand-50';
                b.textContent = p.display_name;
                b.addEventListener('click', () => { idInput.value = p.id; input.value = p.display_name; results.classList.add('hidden'); });
                return b;
            }));
            results.classList.toggle('hidden', list.length === 0);
        }, 200);
    });
});

// Anlaşmalı fiyatlar (Suite8 Negotiated Rates): seçili misafir / firma / acentanın anlaşmalı kodları listenin başına "Anlaşmalı fiyatlar"
// grubunda gelir; firma ya da acenta değiştirilince ilk anlaşmalı kod seçilir ve bilgi gösterilir.
const rateSelect = document.querySelector('select[data-negotiated]');
if (rateSelect) {
    let map = {};
    try { map = JSON.parse(rateSelect.dataset.negotiated || '{}'); } catch {}
    const hint = document.querySelector('[data-negotiated-hint]');
    const firms = ['company_profile_id', 'agent_profile_id'].map((n) => document.querySelector(`select[name="${n}"]`)).filter(Boolean);
    const group = document.createElement('optgroup');
    group.label = rateSelect.dataset.negotiatedGroup;
    const rest = [...rateSelect.options];
    const arrange = (offer) => {
        const owners = [];
        const ids = new Set();
        const add = (pid, name) => (map[pid] || []).forEach((id) => { ids.add(String(id)); owners.push([String(id), name]); });
        add(guestId(), '');
        firms.forEach((f) => f.value && add(f.value, f.selectedOptions[0]?.textContent.trim() ?? ''));
        const current = rateSelect.value;
        group.replaceChildren(...rest.filter((o) => ids.has(o.value)));
        rest.filter((o) => !ids.has(o.value)).forEach((o) => rateSelect.appendChild(o));
        if (group.children.length) rateSelect.prepend(group); else group.remove();
        rateSelect.value = current;
        if (offer && ids.size && !ids.has(current)) {
            const [id, owner] = owners.find(([, name]) => name) ?? owners[0];
            rateSelect.value = id;
            rateSelect.dispatchEvent(new Event('change', { bubbles: true }));
            hint.textContent = rateSelect.dataset.negotiatedOffer.replace(':code', rateSelect.selectedOptions[0]?.dataset.code ?? '').replace(owner ? ':profile' : / ?\(:profile\)/, owner || '');   // misafirin kendi anlaşması: boş parantez basılmaz
            hint.classList.remove('hidden');
        } else if (!ids.has(rateSelect.value)) {
            hint.classList.add('hidden');
        }
    };
    // HATA-61: geliş tarihi, misafir (yeni kartta aramayla seçilen dahil), firma ya da acenta değişince öneri sunucudan yenilenir
    const guestInput = document.querySelector('[data-profile-id]');
    const arrival = document.querySelector('input[name="arrival_date"]');
    const guestId = () => guestInput?.value || rateSelect.dataset.guestId || '';
    let seq = 0;
    const refresh = async (offer) => {
        const ask = ++seq;
        const params = new URLSearchParams();
        [guestId(), ...firms.map((f) => f.value)].filter(Boolean).forEach((id) => params.append('profiles[]', id));
        if (arrival?.value) params.set('arrival', arrival.value);
        try {
            const res = await fetch(`${rateSelect.dataset.negotiatedUrl}?${params}`, { headers: { Accept: 'application/json' } });
            if (!res.ok || ask !== seq) return;
            map = await res.json();
        } catch { return; }
        arrange(offer);
    };
    arrange(false);
    firms.forEach((f) => f.addEventListener('change', () => refresh(true)));
    guestInput?.addEventListener('change', () => refresh(true));
    arrival?.addEventListener('change', () => refresh(false));
}

// Fixed Charges: kod seçilince varsayılan fiyatı tutara yaz (tutar boşsa)
document.querySelector('[data-fixed-code]')?.addEventListener('change', (e) => {
    const amount = document.querySelector('[data-fixed-amount]');
    const price = e.target.selectedOptions[0]?.dataset.price;
    if (amount && price && !amount.value) amount.value = String(Number(price)).replace('.', LANG === 'tr' ? ',' : '.');
});

// Oda planı (Room Rack): çubuğa tıkla → işlem menüsü (kart, folyo, giriş, çıkış); çubuğu sürükle → başka oda / tarih;
// sağ kenarı çek → çıkış tarihi; boş hücrelerde sürükle → o oda ve tarihlerle yeni rezervasyon. Değişiklikten önce onay sorulur.
const rack = document.querySelector('[data-rack]');
if (rack) {
    const menu = document.getElementById('rack-menu');
    const start = Date.parse(rack.dataset.start + 'T00:00:00Z');
    const DAY = 86400000;
    const iso = (i) => new Date(start + i * DAY).toISOString().slice(0, 10);
    const shift = (isoDate, days) => new Date(Date.parse(isoDate + 'T00:00:00Z') + days * DAY).toISOString().slice(0, 10);
    const dmy = (isoDate) => isoDate.split('-').reverse().join('.');
    const canMove = rack.hasAttribute('data-can-move');
    let menuBar = null;
    let suppressClick = false;

    const closeMenu = () => { menu.hidden = true; menuBar = null; };
    const runAction = (bar, action) => {
        const url = JSON.parse(bar.dataset.actions || '{}')[action];
        if (!url) return;
        if (action === 'checkin') {
            const f = document.getElementById('rack-checkin-form');
            f.action = url;
            f.submit();
        } else if (action === 'post') {
            const dialog = document.getElementById('rack-post-dialog');
            dialog.querySelector('[data-post-reservation]').value = url;
            dialog.querySelector('[data-post-guest]').textContent = bar.textContent.trim();
            dialog.hidden = false;
            dialog.querySelector('[data-autofocus]')?.focus();
        } else {
            location.href = url;
        }
    };
    const openMenu = (bar, x, y) => {
        const actions = JSON.parse(bar.dataset.actions || '{}');
        menu.querySelectorAll('[data-menu-action]').forEach((a) => { a.hidden = !actions[a.dataset.menuAction]; });
        menu.hidden = false;
        menu.style.left = Math.min(x, window.innerWidth - menu.offsetWidth - 8) + 'px';
        menu.style.top = Math.min(y, window.innerHeight - menu.offsetHeight - 8) + 'px';
        menuBar = bar;
        menu.querySelector('[data-menu-action]:not([hidden])')?.focus();
    };
    menu.addEventListener('click', (e) => {
        const a = e.target.closest('[data-menu-action]');
        if (!a || !menuBar) return;
        e.preventDefault();
        const bar = menuBar;
        closeMenu();
        runAction(bar, a.dataset.menuAction);
    });
    document.addEventListener('click', (e) => { if (!menu.hidden && !menu.contains(e.target) && !e.target.closest('[data-bar]')) closeMenu(); });
    // Menü açıkken Esc / harf kısayolları sayfanın kısayollarından önce gelir
    document.addEventListener('keydown', (e) => {
        const bar = menuBar ?? (document.activeElement?.matches?.('[data-bar]') ? document.activeElement : null);
        if (!bar || e.ctrlKey || e.altKey) return;
        const key = { Enter: 'card', p: 'post', b: 'folio', g: 'checkin', o: 'checkout' }[e.key.length === 1 ? e.key.toLowerCase() : e.key];
        if (e.key === 'Escape' && menuBar) { e.preventDefault(); e.stopImmediatePropagation(); closeMenu(); bar.focus(); return; }
        if (key === 'card' && !menuBar) { e.preventDefault(); e.stopImmediatePropagation(); const r = bar.getBoundingClientRect(); openMenu(bar, r.left, r.bottom); return; }
        if (key && JSON.parse(bar.dataset.actions || '{}')[key]) { e.preventDefault(); e.stopImmediatePropagation(); closeMenu(); runAction(bar, key); }
    }, true);
    rack.addEventListener('click', (e) => {
        const bar = e.target.closest('[data-bar]');
        if (!bar || suppressClick) { suppressClick = false; return; }
        if (e.target.closest('[data-resize]')) return;
        openMenu(bar, e.clientX, e.clientY);
    });

    // Sürükleme
    const cellAt = (x, y) => document.elementsFromPoint(x, y).find((el) => el.matches?.('[data-cell]'));
    let marked = [];
    const mark = (row, from, to, bad = false) => {
        marked.forEach((c) => c.classList.remove('!bg-brand-200', '!bg-danger/20'));
        marked = [];
        if (!row) return;
        row.querySelectorAll('[data-cell]').forEach((c) => {
            const i = Number(c.dataset.cell);
            if (i >= from && i <= to) { c.classList.add(bad ? '!bg-danger/20' : '!bg-brand-200'); marked.push(c); }
        });
    };
    let drag = null;
    rack.addEventListener('pointerdown', (e) => {
        if (e.button !== 0 || !canMove) return;
        const bar = e.target.closest('[data-bar]');
        const cell = cellAt(e.clientX, e.clientY);
        if (!cell) return;
        const row = cell.closest('[data-room-id]');
        if (bar) {
            drag = { kind: e.target.closest('[data-resize]') ? 'resize' : 'move', bar, row, grab: Number(cell.dataset.cell), x: e.clientX, y: e.clientY, active: false };
        } else if (!e.target.closest('[data-kind]')) {
            drag = { kind: 'new', row, grab: Number(cell.dataset.cell), x: e.clientX, y: e.clientY, active: true };
            mark(row, drag.grab, drag.grab);
        }
    });
    rack.addEventListener('pointermove', (e) => {
        if (!drag) return;
        if (!drag.active && Math.abs(e.clientX - drag.x) + Math.abs(e.clientY - drag.y) < 6) return;
        drag.active = true;
        if (drag.bar) drag.bar.style.pointerEvents = 'none';
        const cell = cellAt(e.clientX, e.clientY);
        if (!cell) return;
        const row = drag.kind === 'move' ? cell.closest('[data-room-id]') : drag.row;
        const i = Number(cell.dataset.cell);
        drag.target = { row, i };
        if (drag.kind === 'new') {
            mark(row, Math.min(drag.grab, i), Math.max(drag.grab, i));
        } else {
            const a = Math.round((Date.parse(drag.bar.dataset.arrival + 'T00:00:00Z') - start) / DAY);
            const d = Math.round((Date.parse(drag.bar.dataset.departure + 'T00:00:00Z') - start) / DAY);
            const delta = i - drag.grab;
            if (drag.kind === 'move') mark(row, a + delta, d + delta - 1, drag.bar.dataset.status === 'in_house' && delta !== 0);
            else mark(row, a, Math.max(a, i));
        }
    });
    const endDrag = (e) => {
        if (!drag) return;
        const d = drag;
        drag = null;
        if (d.bar) d.bar.style.pointerEvents = '';
        mark(null);
        if (d.kind === 'new') {
            const i = d.target ? d.target.i : d.grab;
            const from = Math.min(d.grab, i);
            const to = Math.max(d.grab, i);
            const url = new URL(rack.dataset.newUrl, location.href);
            url.searchParams.set('room', d.row.dataset.roomId);
            url.searchParams.set('arrival', dmy(iso(from)));
            url.searchParams.set('departure', dmy(iso(to + 1)));
            location.href = url;
            return;
        }
        if (!d.active || !d.target || e.type === 'pointercancel') return;
        suppressClick = true;
        const delta = d.target.i - d.grab;
        let arrival = d.bar.dataset.arrival;
        let departure = d.bar.dataset.departure;
        let room = d.row;
        if (d.kind === 'move') {
            arrival = shift(arrival, delta);
            departure = shift(departure, delta);
            room = d.target.row;
        } else {
            departure = iso(d.target.i + 1);
            if (departure <= arrival) departure = shift(arrival, 1);
        }
        if (room === d.row && arrival === d.bar.dataset.arrival && departure === d.bar.dataset.departure) return;
        const msg = (d.kind === 'move' ? rack.dataset.msgMove : rack.dataset.msgResize)
            .replace(':room', room.dataset.room).replace(':from', dmy(arrival)).replace(':to', dmy(departure));
        if (!confirm(msg)) return;
        const f = document.getElementById('rack-move-form');
        f.action = d.bar.dataset.moveUrl;
        f.room_id.value = room.dataset.roomId;
        f.arrival_date.value = arrival;
        f.departure_date.value = departure;
        f.submit();
    };
    rack.addEventListener('pointerup', endDrag);
    rack.addEventListener('pointercancel', endDrag);
}

// Satır işlem menüsü (kontrol paneli): data-row-actions satırına tıkla ya da Enter → menü; harf kısayolları (A oda, G giriş, B folyo, O çıkış, L mektup, N navigatör).
const rowMenu = document.getElementById('row-menu');
if (rowMenu) {
    const POST = ['checkin'];
    const KEYS = { Enter: 'card', a: 'room', g: 'checkin', b: 'folio', o: 'checkout', l: 'letter', n: 'navigator' };
    let current = null;
    const close = () => { rowMenu.hidden = true; current = null; };
    const run = (row, action) => {
        const url = JSON.parse(row.dataset.rowActions || '{}')[action];
        if (!url) return;
        if (POST.includes(action)) { const f = document.getElementById('row-menu-post'); f.action = url; f.submit(); } else location.href = url;
    };
    const open = (row, x, y) => {
        const actions = JSON.parse(row.dataset.rowActions || '{}');
        rowMenu.querySelectorAll('[data-menu-action]').forEach((a) => { a.hidden = !actions[a.dataset.menuAction]; });
        rowMenu.hidden = false;
        rowMenu.style.left = Math.max(8, Math.min(x, window.innerWidth - rowMenu.offsetWidth - 8)) + 'px';
        rowMenu.style.top = Math.max(8, Math.min(y, window.innerHeight - rowMenu.offsetHeight - 8)) + 'px';
        current = row;
        rowMenu.querySelector('[data-menu-action]:not([hidden])')?.focus();
    };
    document.addEventListener('click', (e) => {
        const item = e.target.closest('#row-menu [data-menu-action]');
        if (item && current) { e.preventDefault(); const row = current; close(); run(row, item.dataset.menuAction); return; }
        const row = e.target.closest('[data-row-actions]');
        if (row && !e.target.closest('a, button')) { open(row, e.clientX, e.clientY); return; }
        if (!rowMenu.contains(e.target)) close();
    });
    document.addEventListener('keydown', (e) => {
        if (e.ctrlKey || e.altKey) return;
        const row = current ?? (document.activeElement?.matches?.('[data-row-actions]') ? document.activeElement : null);
        if (!row) return;
        if (e.key === 'Escape' && current) { e.preventDefault(); e.stopImmediatePropagation(); close(); row.focus(); return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            if (current) {
                const items = [...rowMenu.querySelectorAll('[data-menu-action]:not([hidden])')];
                const i = items.indexOf(document.activeElement);
                items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
            } else {
                const rows = [...row.closest('tbody').querySelectorAll('[data-row-actions]')];
                rows[rows.indexOf(row) + (e.key === 'ArrowDown' ? 1 : -1)]?.focus();
            }
            e.preventDefault();
            return;
        }
        const action = KEYS[e.key.length === 1 ? e.key.toLowerCase() : e.key];
        if (!action) return;
        if (action === 'card' && current && document.activeElement?.matches('[data-menu-action]')) return;   // menüde Enter: seçili madde
        e.preventDefault();
        e.stopImmediatePropagation();
        if (action === 'card' && !current) { const r = row.getBoundingClientRect(); open(row, r.left + 40, r.bottom); return; }
        close();
        run(row, action);
    }, true);
}

// Sıralanabilir liste (navigatör kolonları): ↑ / ↓ düğmeleri satırı taşır
document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-sortable] [data-move]');
    if (!btn) return;
    const li = btn.closest('li');
    if (btn.dataset.move === 'up' && li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling);
    if (btn.dataset.move === 'down' && li.nextElementSibling) li.parentNode.insertBefore(li.nextElementSibling, li);
    btn.focus();
});

// Rezervasyon kartı → Features: uyan odaya tıklayınca oda seçilir ve Rezervasyon sekmesine dönülür (kaydetmek için F10)
document.addEventListener('click', (e) => {
    const pick = e.target.closest('[data-pick-room]');
    if (!pick) return;
    const select = document.querySelector('[data-room-select]');
    if (!select) return;
    select.value = pick.dataset.pickRoom;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    document.querySelector('[data-tab-button="reservation"]')?.click();
    select.focus();
});

// Rezervasyon kartı: çocuk toplamı yaş kategorilerinin toplamıdır; doğum tarihinden önerilen dağılım "uygula" ile alanlara yazılır (F10 ile kaydedilir)
const childTotal = () => {
    const out = document.querySelector('[data-child-total]');
    const note = document.querySelector('[data-child-other-note]');
    if (note) note.hidden = !(parseInt(document.querySelector('[data-child-band][name=child_other]')?.value, 10) > 0);
    if (out) out.textContent = [...document.querySelectorAll('[data-child-band]')].reduce((sum, i) => sum + (parseInt(i.value, 10) || 0), 0);
};
document.addEventListener('input', (e) => { if (e.target.matches('[data-child-band]')) childTotal(); });
document.addEventListener('click', (e) => {
    const box = e.target.closest('[data-child-apply]')?.closest('[data-child-suggest]');
    if (!box) return;
    Object.entries(JSON.parse(box.dataset.childSuggest)).forEach(([name, count]) => {
        const input = document.querySelector(`[data-child-band][name="${name}"]`);
        if (input) { input.value = count; input.dispatchEvent(new Event('change', { bubbles: true })); }
    });
    childTotal();
    box.remove();
    document.querySelector('[data-child-band]')?.focus();
});

// Tümünü seç (Kat Hizmetleri oda listesi)
document.querySelectorAll('[data-check-all]').forEach((all) => all.addEventListener('change', () => {
    all.closest('table').querySelectorAll('tbody input[type=checkbox]').forEach((box) => { box.checked = all.checked; });
}));

// Gün tipi takvimi: güne ilk tıklama başlangıç, ikinci tıklama bitiş tarihini doldurur (Shift ile yalnız bitiş)
document.addEventListener('click', (e) => {
    const cell = e.target.closest('[data-day-calendar] [data-date]');
    const form = document.querySelector('[data-day-calendar-form]');
    if (!cell || !form) return;
    const from = form.querySelector('[data-day-from]');
    const to = form.querySelector('[data-day-to]');
    if (e.shiftKey || (from.value && !to.value)) { to.value = cell.dataset.date; } else { from.value = cell.dataset.date; to.value = ''; }
    (to.value ? form.querySelector('select') : to).focus();
});

// Kurulacak bileşenler (Geçiş Merkezi): komutu panoya kopyala (satır içi onclick yok)
document.addEventListener('click', (e) => {
    const button = e.target.closest('[data-copy-command]');
    const code = button?.closest('[data-command]')?.querySelector('code');
    if (!code) return;
    navigator.clipboard?.writeText(code.textContent.trim());
    if (button.dataset.copied) button.textContent = button.dataset.copied;
});

// Fidelio bağlantısı: sürücüye göre JDBC / ODBC alanları (gizlenen alanlar gönderilmez)
document.querySelectorAll('[data-driver-select]').forEach((select) => {
    const form = select.closest('form');
    const sync = () => form.querySelectorAll('[data-driver-fields]').forEach((box) => {
        const on = box.dataset.driverFields === select.value;
        box.hidden = !on;
        box.querySelectorAll('input, select').forEach((field) => { field.disabled = !on; });
    });
    select.addEventListener('change', sync);
    sync();
});

// Suite8 Block code format: yeni blokta kod, firma / ad / başlangıç tarihinden biçimle dolar; elle yazılınca bırakılır (sunucu da aynı kuralla
// üretir ve kullanılan koda sıra numarası ekler — ReservationOptions::blockCode)
(() => {
    const code = document.querySelector('[data-block-code-format]');
    if (!code) return;
    const form = code.form;
    const auto = form.querySelector('[data-block-code-auto]');
    const ascii = (v) => (v || '').toLocaleUpperCase('tr').replaceAll('İ', 'I').replaceAll('Ş', 'S').replaceAll('Ğ', 'G').replaceAll('Ü', 'U').replaceAll('Ö', 'O').replaceAll('Ç', 'C')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^A-Z0-9]/g, '');
    const build = () => {
        const opt = form.querySelector('#profile_id')?.selectedOptions[0];
        const m = (form.querySelector('#start_date')?.value || '').match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/);
        const part = { C: ascii(opt?.dataset.name), N: ascii(form.querySelector('#name')?.value), B: '' };
        let out = '';
        for (const run of code.dataset.blockCodeFormat.toUpperCase().match(/(.)\1*/g) || []) {
            const n = run.length;
            const c = run[0];
            if (part[c] !== undefined) out += part[c].slice(0, n);
            else if (c === 'D') out += m ? m[1].padStart(2, '0').slice(-n) : '';
            else if (c === 'M') out += m ? m[2].padStart(2, '0').slice(-n) : '';
            else if (c === 'Y') out += m ? (n >= 4 ? m[3] : m[3].slice(-n)) : '';
            else out += run.replace(/[^A-Z0-9._-]/g, '');
        }
        return out.slice(0, 20);
    };
    const fill = () => { if (auto.value === '1') code.value = build(); };
    code.addEventListener('input', () => { auto.value = code.value.trim() === '' ? '1' : '0'; });
    ['#profile_id', '#start_date', '#name'].forEach((s) => form.querySelector(s)?.addEventListener('change', fill));
    form.querySelector('#name')?.addEventListener('input', fill);
    fill();
})();

// Yeni rezervasyon: günübirlik işaretlenince resmî giriş saati Day use değerine geçer (kullanıcı saati değiştirdiyse dokunulmaz)
document.querySelector('[data-day-use][data-official-times]')?.addEventListener('change', (e) => {
    const eta = e.target.form.elements.eta;
    const [[normal], [dayUse]] = JSON.parse(e.target.dataset.officialTimes);
    if (e.target.form.elements.last_name === undefined || !eta) return;   // yalnız yeni kayıt
    if (eta.value === (e.target.checked ? normal : dayUse)) eta.value = e.target.checked ? dayUse : normal;
});

// Ayar ekranı: yalnız başka alanın belli değerinde anlamlı alan (data-show-when / data-show-values) o değer seçilince görünür
(() => {
    const rows = document.querySelectorAll('[data-show-when]');
    rows.forEach((row) => {
        const source = row.form?.elements[row.dataset.showWhen] ?? row.closest('form')?.elements[row.dataset.showWhen];
        if (!source) return;
        const values = row.dataset.showValues.split(' ');
        const box = source instanceof RadioNodeList ? [...source].find((el) => el.type === 'checkbox') : null;   // gizli 0 + kutu
        const sync = () => { row.hidden = !values.includes(box ? (box.checked ? '1' : '0') : source.value); };
        (box ?? source).addEventListener('change', sync);
        sync();
    });
})();
