// Klantbeheer - kleine hulpjes
(function () {
    const csrfName = document.querySelector('meta[name="csrf-name"]')?.content;
    let csrfHash = document.querySelector('meta[name="csrf-hash"]')?.content;

    // DataTables op tabellen met class .datatable
    if (window.jQuery && jQuery.fn.dataTable) {
        jQuery('table.datatable').each(function () {
            jQuery(this).DataTable({
                pageLength: 50,
                order: [],
                language: {
                    search: 'Zoeken:', lengthMenu: '_MENU_ per pagina', info: '_START_ tot _END_ van _TOTAL_',
                    infoEmpty: 'Geen resultaten', infoFiltered: '(gefilterd uit _MAX_)', zeroRecords: 'Niets gevonden',
                    emptyTable: 'Geen gegevens', paginate: { first: 'Eerste', last: 'Laatste', next: 'Volgende', previous: 'Vorige' }
                }
            });
        });
    }

    // Wachtwoord tonen: <button data-reveal="/apparaten/5/geheim" data-field="password" data-target="#pw5">
    document.addEventListener('click', async function (e) {
        const btn = e.target.closest('[data-reveal]');
        if (!btn) return;
        e.preventDefault();
        const target = document.querySelector(btn.dataset.target);
        if (btn.dataset.shown === '1') {
            target.textContent = '••••••••';
            btn.dataset.shown = '0';
            btn.innerHTML = '<i class="bi bi-eye"></i>';
            return;
        }
        const body = new FormData();
        body.append(csrfName, csrfHash);
        body.append('field', btn.dataset.field || 'password');
        const res = await fetch(btn.dataset.reveal, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const data = await res.json().catch(() => ({}));
        if (data.csrf) csrfHash = data.csrf;
        if (!res.ok) { alert(data.error || 'Kon het wachtwoord niet ophalen.'); return; }
        target.textContent = data.value === '' ? '(leeg)' : data.value;
        btn.dataset.shown = '1';
        btn.innerHTML = '<i class="bi bi-eye-slash"></i>';
        // Na 30 seconden weer verbergen
        setTimeout(() => { if (btn.dataset.shown === '1') btn.click(); }, 30000);
    });

    // Kopiëren: haalt eerst op (en logt) en zet het op het klembord
    document.addEventListener('click', async function (e) {
        const btn = e.target.closest('[data-copy]');
        if (!btn) return;
        e.preventDefault();
        let value = btn.dataset.copyValue;
        if (value === undefined) {
            const body = new FormData();
            body.append(csrfName, csrfHash);
            body.append('field', btn.dataset.field || 'password');
            const res = await fetch(btn.dataset.copy, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await res.json().catch(() => ({}));
            if (data.csrf) csrfHash = data.csrf;
            if (!res.ok) { alert(data.error || 'Kon het wachtwoord niet ophalen.'); return; }
            value = data.value;
        }
        await navigator.clipboard.writeText(value);
        const old = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check2"></i>';
        setTimeout(() => btn.innerHTML = old, 1500);
    });

    // Wachtwoord genereren in formulieren: <button data-generate="#password">
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-generate]');
        if (!btn) return;
        e.preventDefault();
        const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%*+-=?';
        const arr = new Uint32Array(16);
        crypto.getRandomValues(arr);
        const input = document.querySelector(btn.dataset.generate);
        input.value = Array.from(arr, n => chars[n % chars.length]).join('');
        input.type = 'text';
    });

    // Locaties filteren op gekozen klant (select[data-sites-for])
    document.querySelectorAll('select[data-sites-for]').forEach(function (siteSelect) {
        const customerSelect = document.querySelector(siteSelect.dataset.sitesFor);
        if (!customerSelect) return;
        const filter = () => {
            const cid = customerSelect.value;
            siteSelect.querySelectorAll('option[data-customer]').forEach(o => {
                const show = o.dataset.customer === cid;
                o.hidden = !show;
                if (!show && o.selected) siteSelect.value = '';
            });
        };
        customerSelect.addEventListener('change', filter);
        filter();
    });

    // Selecteer alles in facturatie
    document.querySelectorAll('[data-check-all]').forEach(function (box) {
        box.addEventListener('change', function () {
            document.querySelectorAll(box.dataset.checkAll).forEach(c => c.checked = box.checked);
        });
    });
})();

// Klant-zoekveld: elke keuzelijst name="customer_id" wordt een zoekveld (naam, contactpersoon, plaats, adres).
// Het originele <select> blijft bestaan (verborgen) en krijgt de keuze + een change-event, zodat bestaande scripts blijven werken.
(function () {
    const norm = s => (s || '').toString().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();
    const escH = s => (s || '').toString().replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const base = document.querySelector('meta[name="base-url"]')?.content || '/';
    let meta = null, metaP = null;
    const loadMeta = () => metaP || (metaP = fetch(base.replace(/\/$/, '') + '/klantkeuze', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(r => r.ok ? r.json() : {}).catch(() => ({})).then(m => (meta = m)));

    let uid = 0;
    function enhance(sel) {
        if (sel.dataset.plain !== undefined || sel.dataset.picker) return;
        sel.dataset.picker = '1';
        const small = sel.classList.contains('form-select-sm');
        const wrap = document.createElement('div');
        wrap.className = 'cpick';
        if (sel.style.width) wrap.style.width = sel.style.width;
        if (sel.style.minWidth) wrap.style.minWidth = sel.style.minWidth;
        if (sel.style.maxWidth) wrap.style.maxWidth = sel.style.maxWidth;
        const input = document.createElement('input');
        input.type = 'search';
        input.className = 'form-control cpick-input' + (small ? ' form-control-sm' : '');
        input.autocomplete = 'off';
        input.spellcheck = false;
        const empty = Array.from(sel.options).find(o => o.value === '');
        input.placeholder = 'Zoek klant: naam, contactpersoon of plaats';
        if (sel.id) { input.id = sel.id + '-zoek'; const lab = sel.id && document.querySelector('label[for="' + sel.id + '"]'); if (lab) lab.htmlFor = input.id; }
        const list = document.createElement('div');
        list.className = 'cpick-list';
        list.id = 'cpick-' + (++uid);
        list.setAttribute('role', 'listbox');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('aria-expanded', 'false');
        const required = sel.required;
        sel.required = false;
        input.required = required;
        sel.parentNode.insertBefore(wrap, sel);
        wrap.appendChild(input);
        wrap.appendChild(list);
        wrap.appendChild(sel);
        sel.classList.add('d-none');
        sel.tabIndex = -1;

        const label = () => { const o = sel.selectedOptions[0]; return o && o.value !== '' ? o.text.replace(/ \(niet in Moneybird\)$/, '') : ''; };
        const sync = () => { input.value = label(); input.setCustomValidity(''); };
        sync();
        sel.addEventListener('change', () => { if (document.activeElement !== input) sync(); });

        let items = [], active = -1, lastQ = null;
        const options = () => Array.from(sel.options).filter(o => !o.disabled && !o.hidden);
        function render(q) {
            lastQ = q;
            const nq = norm(q), words = nq ? nq.split(' ') : [];
            const res = [];
            options().forEach((o, i) => {
                if (o.value === '') return;
                const m = (meta && meta[o.value]) || {};
                const special = !/^\d+$/.test(o.value); // bijv. "+ Nieuwe klant"
                const name = norm(o.text);
                const hay = name + ' ' + norm(m.c) + ' ' + norm(m.p) + ' ' + norm(m.x);
                if (!special && words.length && !words.every(w => hay.includes(w))) return;
                let score = special ? -1 : (name.startsWith(nq) ? 0 : name.includes(nq) ? 1 : 2);
                if (m.a === 0) score += 3; // inactief achteraan
                const grp = o.parentElement && o.parentElement.tagName === 'OPTGROUP' ? o.parentElement.label : '';
                res.push({ o, m, score, i, grp });
            });
            res.sort((a, b) => a.score - b.score || a.i - b.i);
            items = res.slice(0, 40);
            const sub = r => [r.m.c, r.m.p].filter(Boolean).join(' · ') + (r.m.a === 0 ? (r.m.c || r.m.p ? ' · ' : '') + 'inactief' : '') + (r.grp ? (r.m.c || r.m.p || r.m.a === 0 ? ' · ' : '') + r.grp : '');
            let html = '';
            if (empty && !words.length) html += '<div class="cpick-item cpick-none" data-v="" role="option">' + escH(empty.text) + '</div>';
            html += items.map((r, k) => '<div class="cpick-item' + (r.o.value === sel.value ? ' sel' : '') + '" data-k="' + k + '" role="option"><div>' + escH(r.o.text) + '</div>' + (sub(r) ? '<small>' + escH(sub(r)) + '</small>' : '') + '</div>').join('');
            if (!items.length && words.length) html += '<div class="cpick-empty">Geen klant gevonden voor "' + escH(q) + '"</div>';
            if (res.length > items.length) html += '<div class="cpick-empty">… typ verder om te verfijnen (' + res.length + ' gevonden)</div>';
            list.innerHTML = html;
            active = words.length && items.length ? 0 : -1;
            mark();
        }
        function mark() {
            list.querySelectorAll('[data-k]').forEach(el => el.classList.toggle('active', +el.dataset.k === active));
            const el = list.querySelector('[data-k="' + active + '"]');
            if (el) el.scrollIntoView({ block: 'nearest' });
        }
        const open = () => { wrap.classList.add('open'); input.setAttribute('aria-expanded', 'true'); };
        const close = () => { wrap.classList.remove('open'); input.setAttribute('aria-expanded', 'false'); };
        function choose(v) {
            const changed = sel.value !== v;
            sel.value = v;
            sync();
            close();
            if (changed) sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
        input.addEventListener('focus', () => { loadMeta().then(() => { if (document.activeElement === input) { render(''); open(); } }); input.select(); });
        input.addEventListener('input', () => { input.setCustomValidity(''); if (meta) { render(input.value); open(); } else loadMeta().then(() => { render(input.value); open(); }); });
        input.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!wrap.classList.contains('open')) { render(input.value === label() ? '' : input.value); open(); }
                active = Math.max(0, Math.min(items.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
                mark();
            } else if (e.key === 'Enter') {
                // Nog niet (opnieuw) gezocht voor wat er nu staat, bijv. heel snel getypt: nu zoeken
                if (input.value !== label() && lastQ !== input.value) { render(input.value); open(); }
                if (wrap.classList.contains('open') && active >= 0 && items[active]) { e.preventDefault(); choose(items[active].o.value); }
            } else if (e.key === 'Escape') { sync(); close(); }
        });
        list.addEventListener('mousedown', e => e.preventDefault()); // focus houden
        list.addEventListener('click', e => {
            const el = e.target.closest('.cpick-item');
            if (!el) return;
            choose(el.dataset.v !== undefined ? el.dataset.v : items[+el.dataset.k].o.value);
        });
        input.addEventListener('blur', () => {
            setTimeout(() => {
                close();
                const t = norm(input.value);
                if (t === '') { if (empty && sel.value !== '') choose(''); else sync(); return; }
                if (t === norm(label())) return;
                // Precies één treffer: die nemen; anders terug naar de vorige keuze
                if (items.length === 1) choose(items[0].o.value); else sync();
            }, 120);
        });
        const form = sel.form;
        if (form && required) form.addEventListener('submit', e => {
            if (!sel.value) { e.preventDefault(); input.setCustomValidity('Kies een klant uit de lijst'); input.reportValidity(); }
        });
    }
    document.querySelectorAll('select[name="customer_id"], select[data-customer-picker]').forEach(enhance);
})();

// Adres zoeken (PDOK Locatieserver): <input data-address-search="https://api.pdok.nl"> vult address/zipcode/city in hetzelfde formulier
(function () {
    const escH = s => (s || '').toString().replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    document.querySelectorAll('input[data-address-search]').forEach(input => {
        const api = (input.dataset.addressSearch || 'https://api.pdok.nl').replace(/\/$/, '') + '/bzk/locatieserver/search/v3_1/';
        const form = input.form;
        const field = n => form && form.querySelector('[name="' + n + '"]');
        const wrap = input.closest('.cpick') || input.parentElement;
        wrap.classList.add('cpick');
        const list = document.createElement('div');
        list.className = 'cpick-list';
        wrap.appendChild(list);
        const status = (input.closest('.col-12, .mb-3') || form || document).querySelector('.addr-status');
        let timer = null, seq = 0, items = [], active = -1;
        const close = () => wrap.classList.remove('open');
        const mark = () => list.querySelectorAll('[data-k]').forEach(el => el.classList.toggle('active', +el.dataset.k === active));
        async function search() {
            const q = input.value.trim();
            if (q.length < 3) { close(); return; }
            const my = ++seq;
            try {
                const r = await fetch(api + 'suggest?' + new URLSearchParams({ q, fq: 'type:adres', rows: '8' }));
                const d = await r.json();
                if (my !== seq) return;
                items = (d.response && d.response.docs) || [];
            } catch (e) { items = []; }
            active = items.length ? 0 : -1;
            list.innerHTML = items.length
                ? items.map((it, k) => '<div class="cpick-item" data-k="' + k + '" role="option"><i class="bi bi-geo-alt text-muted me-1"></i>' + escH(it.weergavenaam) + '</div>').join('')
                : '<div class="cpick-empty">Geen adres gevonden. Probeer postcode + huisnummer, bijv. 5954NK 30.</div>';
            mark();
            wrap.classList.add('open');
        }
        async function choose(it) {
            close();
            input.value = it.weergavenaam;
            try {
                const r = await fetch(api + 'lookup?' + new URLSearchParams({ id: it.id, fl: 'straatnaam,huis_nlt,huisnummer,postcode,woonplaatsnaam,weergavenaam' }));
                const d = await r.json();
                const a = d.response && d.response.docs && d.response.docs[0];
                if (!a) return;
                const pc = (a.postcode || '').replace(/^(\d{4})\s*([A-Z]{2})$/i, '$1 $2').toUpperCase();
                const set = (n, v) => { const f = field(n); if (f && v) { f.value = v; f.dispatchEvent(new Event('input', { bubbles: true })); f.classList.add('addr-filled'); setTimeout(() => f.classList.remove('addr-filled'), 1200); } };
                set('address', [a.straatnaam, a.huis_nlt || a.huisnummer].filter(Boolean).join(' '));
                set('zipcode', pc);
                set('city', a.woonplaatsnaam);
                if (status) status.textContent = 'Adres ingevuld: ' + a.weergavenaam;
                input.value = '';
            } catch (e) { if (status) status.textContent = 'Adres ophalen lukte niet; vul het zelf in.'; }
        }
        input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 200); });
        input.addEventListener('keydown', e => {
            if (!wrap.classList.contains('open')) return;
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, Math.min(items.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1))); mark(); }
            else if (e.key === 'Enter') { e.preventDefault(); if (items[active]) choose(items[active]); }
            else if (e.key === 'Escape') close();
        });
        // Enter in het zoekveld mag het formulier niet versturen
        input.addEventListener('keypress', e => { if (e.key === 'Enter') e.preventDefault(); });
        list.addEventListener('mousedown', e => e.preventDefault());
        list.addEventListener('click', e => { const el = e.target.closest('[data-k]'); if (el) choose(items[+el.dataset.k]); });
        input.addEventListener('blur', () => setTimeout(close, 150));
    });
    // "Zelfde adres als klant"
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-copy-address]');
        if (!b) return;
        e.preventDefault();
        const a = JSON.parse(b.dataset.copyAddress);
        ['address', 'zipcode', 'city'].forEach(n => { const f = b.form ? b.form.querySelector('[name="' + n + '"]') : document.querySelector('[name="' + n + '"]'); if (f) f.value = a[n] || ''; });
    });
})();

// ------------------------------------------------------------------
// Odoo-stijl: app-overzicht en besturingsbalk (kruimelpad + knoppen)
(function () {
    const home = document.getElementById('o-home');
    const btn  = document.getElementById('o-apps-toggle');
    if (home && btn) {
        const open = (on) => {
            home.hidden = !on;
            document.body.classList.toggle('o-home-open', on);
            btn.setAttribute('aria-expanded', on ? 'true' : 'false');
            if (on) (home.querySelector('.o-home-search input') || home.querySelector('.o-app.current') || home.querySelector('.o-app'))?.focus();
            else btn.focus();
        };
        btn.addEventListener('click', () => open(home.hidden));
        document.getElementById('o-home-close')?.addEventListener('click', () => open(false));
        home.addEventListener('click', (e) => { if (e.target === home || e.target.classList.contains('o-home-inner')) open(false); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !home.hidden) open(false); });
    }

    // De kop van de pagina (eventueel "← Terug" + titel + knoppen) naar de besturingsbalk
    const main = document.getElementById('o-main');
    const cp   = document.getElementById('o-cp');
    const bar  = document.getElementById('o-cp-bar');
    if (!main || !cp || !bar) return;
    const kids = [...main.children].filter((el) => !el.matches('.alert, script, style, input[type=hidden], template, .o-statusbar-wrap'));
    const H = 'h1, h2, h3, h4, .dash-greet';
    let back = null, head = null, wrap = null;
    for (let i = 0; i < Math.min(kids.length, 3); i++) {
        const el = kids[i];
        if (!back && el.matches('a') && el.querySelector('.bi-arrow-left')) { back = el; continue; }
        if (el.matches(H)) { head = el; wrap = el; break; }
        if (el.matches('div')) {
            // Omhulsel zoals <div class="dash"><div class="dash-head">…: één laag dieper kijken
            const inner = el.firstElementChild;
            if (inner && inner.matches('div[class*="-head"]')) {
                const h2 = inner.querySelector(':scope > ' + H.split(', ').join(', :scope > ') + ', :scope > div > h1, :scope > div > h2, :scope > div > h3, :scope > div > h4, :scope > div > .dash-greet');
                if (h2) { head = h2; wrap = inner; break; }
            }
            const h = el.querySelector(':scope > h1, :scope > h2, :scope > h3, :scope > h4, :scope > .dash-greet, :scope > div > h1, :scope > div > h2, :scope > div > h3, :scope > div > h4, :scope > div > .dash-greet');
            if (h && !el.closest('.card') && !el.matches('.card, .row') ) { head = h; wrap = el; }
        }
        break;
    }
    if (!head) return;
    if (!back) {
        const b = wrap.querySelector('a .bi-arrow-left')?.closest('a');
        if (b && (b.compareDocumentPosition(head) & Node.DOCUMENT_POSITION_FOLLOWING)) back = b;
    }
    const isStandalone = wrap === head;
    if (back) {
        const crumbs = document.createElement('nav');
        crumbs.className = 'o-crumbs';
        crumbs.setAttribute('aria-label', 'Kruimelpad');
        const a = document.createElement('a');
        a.href = back.href;
        a.textContent = back.textContent.trim();
        const sep = document.createElement('span');
        sep.className = 'o-crumb-sep';
        sep.textContent = '/';
        head.parentNode.insertBefore(crumbs, head);
        crumbs.append(a, sep, head);
        back.remove();
        if (isStandalone) wrap = crumbs;
    }
    if (isStandalone) {
        const row = document.createElement('div');
        row.className = 'o-cp-row';
        wrap.parentNode.insertBefore(row, wrap);
        row.appendChild(wrap);
        wrap = row;
    }
    wrap.classList.remove('mb-1', 'mb-2', 'mb-3', 'mb-4');
    cp.appendChild(wrap);
    const sb = main.querySelector(':scope > .o-statusbar-wrap');
    if (sb) cp.appendChild(sb);
    bar.hidden = false;
})();

// Slimme knoppen die een tabblad openen: <a data-open-tab="#t-devices">
document.addEventListener('click', (e) => {
    const a = e.target.closest('[data-open-tab]');
    if (!a) return;
    const btn = document.querySelector('[data-bs-target="' + a.dataset.openTab + '"]');
    if (!btn || !window.bootstrap) return;
    e.preventDefault();
    bootstrap.Tab.getOrCreateInstance(btn).show();
    btn.scrollIntoView({ behavior: 'smooth', block: 'start' });
});
