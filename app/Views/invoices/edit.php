<?php
/**
 * Conceptfactuur bewerken.
 *
 * @var array       $invoice
 * @var array       $customer
 * @var list<array> $items
 * @var ?array      $project
 * @var ?array      $original  (bij creditnota)
 * @var list<array> $projects  van deze klant
 * @var list<array> $customers
 * @var float       $rate
 */
use App\Libraries\Invoices;

$inv      = $invoice;
$isCredit = $inv['kind'] === 'creditnota';
$manage   = user_can('billing.manage');
$jsItems  = array_map(static fn ($i) => [
    'description' => $i['description'], 'text' => $i['quantity'] === null, 'quantity' => $i['quantity'] === null ? '' : aantal($i['quantity']),
    'unit' => (string) $i['unit'], 'price' => $i['price'] === null ? '' : number_format((float) $i['price'], 2, ',', ''), 'vat_code' => $i['vat_code'],
    'cost_price' => $i['cost_price'], 'source' => $i['source'], 'source_id' => $i['source_id'], 'period_start' => $i['period_start'], 'period_end' => $i['period_end'],
], $items);
$vat = array_map(static fn ($v) => ['label' => $v[0], 'rate' => $v[1]], Invoices::VAT);
?>
<a href="<?= site_url($project ? 'projecten/' . $project['id'] : 'facturen?tab=concept') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> <?= $project ? 'Project ' . esc($project['number']) : 'Facturen' ?></a>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0"><?= $isCredit ? 'Creditnota' : 'Factuur' ?> <span class="badge text-bg-secondary fs-6 align-middle">concept</span></h3>
        <div class="text-muted"><a href="<?= site_url('klanten/' . $customer['id']) ?>"><?= esc($customer['name']) ?></a>
            <?php if ($original) : ?>· voor factuur <a href="<?= site_url('facturen/' . $original['id']) ?>"><?= esc($original['number']) ?></a><?php endif ?>
            · <?= \App\Libraries\MoneybirdShadow::enabled() ? 'krijgt het nummer van Moneybird bij definitief maken' : 'krijgt nummer ' . esc(Invoices::peekNumber($inv['invoice_date'] ?: null)) . ' bij definitief maken' ?></div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= site_url('facturen/' . $inv['id'] . '/pdf') ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" id="inv-preview"><i class="bi bi-file-earmark-pdf"></i> Voorbeeld PDF</a>
        <?php if ($manage) : ?><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/verwijderen') ?>" onsubmit="return confirm('Dit concept verwijderen? Gekoppelde uren en abonnementen komen weer vrij.')"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Verwijderen</button></form><?php endif ?>
    </div>
</div>

<?php if (trim((string) $customer['address']) === '' || trim((string) $customer['city']) === '') : ?>
<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> De klant heeft geen volledig adres; dat moet op een factuur. <a href="<?= site_url('klanten/' . $customer['id'] . '/bewerken') ?>">Adres aanvullen</a></div>
<?php endif ?>
<?php if (Invoices::setting('company.name') === '' || Invoices::setting('company.iban') === '') : ?>
<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> Je bedrijfsgegevens (naam, adres, KvK, btw-nummer, IBAN) zijn nog niet volledig. <a href="<?= site_url('facturen/instellingen') ?>">Instellingen</a></div>
<?php endif ?>

<form method="post" action="<?= site_url('facturen/' . $inv['id']) ?>" id="inv-form"><?= csrf_field() ?>
<input type="hidden" name="items" id="inv-items">
<div class="card mb-3"><div class="card-body"><div class="row g-3">
    <div class="col-md-5"><label class="form-label" for="inv-cust">Klant</label>
        <select name="customer_id" id="inv-cust" class="form-select">
            <?php foreach ($customers as $c) : ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) $inv['customer_id'] ? 'selected' : '' ?>><?= esc($c['name']) ?></option><?php endforeach ?>
        </select></div>
    <div class="col-md-4"><label class="form-label">Project</label>
        <select name="project_id" class="form-select"><option value="">— geen project —</option>
            <?php foreach ($projects as $p) : ?><option value="<?= (int) $p['id'] ?>" <?= (int) $inv['project_id'] === (int) $p['id'] ? 'selected' : '' ?>><?= esc($p['number'] . ' · ' . $p['title']) ?></option><?php endforeach ?>
        </select></div>
    <div class="col-6 col-md-2"><label class="form-label">Factuurdatum</label><input type="date" name="invoice_date" class="form-control" value="<?= esc((string) $inv['invoice_date'], 'attr') ?>" title="Leeg = de dag van definitief maken"></div>
    <div class="col-6 col-md-1"><label class="form-label">Termijn</label><input type="number" name="term_days" min="0" max="365" class="form-control" value="<?= (int) $inv['term_days'] ?>" title="Betaaltermijn in dagen"></div>
    <div class="col-md-6"><label class="form-label">Omschrijving</label><input name="title" class="form-control" value="<?= esc((string) $inv['title'], 'attr') ?>" placeholder="Komt als kop boven de regels"></div>
    <div class="col-md-6"><label class="form-label">Inleiding <span class="text-muted small">(optioneel)</span></label><textarea name="intro" class="form-control" rows="1" placeholder="Bijv. Hierbij factureren wij de werkzaamheden van …"><?= esc((string) $inv['intro']) ?></textarea></div>
</div></div></div>

<div class="card mb-3"><div class="card-body">
    <div class="input-group mb-3 position-relative" id="inv-search-wrap">
        <span class="input-group-text"><i class="bi bi-search"></i></span>
        <input type="search" class="form-control" id="inv-search" placeholder="Product zoeken en toevoegen, bijv. 'u6 pro', 'ds-2cd'…" autocomplete="off">
        <div class="cpick-list" id="inv-search-list"></div>
    </div>
    <div class="table-responsive"><table class="table align-middle inv-edit mb-2">
        <thead><tr><th>Omschrijving</th><th style="width:90px">Aantal</th><th style="width:80px">Eenheid</th><th style="width:120px">Prijs</th><th style="width:110px">Btw</th><th class="text-end" style="width:110px">Bedrag</th><th style="width:70px"></th></tr></thead>
        <tbody id="inv-rows"></tbody>
    </table></div>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="line"><i class="bi bi-plus-lg"></i> Regel</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="labor"><i class="bi bi-tools"></i> Arbeid (<?= euro($rate) ?>/uur)</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="text"><i class="bi bi-fonts"></i> Tekstregel</button>
    </div>
</div></div>

<div class="row g-3 mb-4">
    <div class="col-lg-6 order-lg-2">
        <div class="card"><div class="card-body p-0"><table class="table mb-0 inv-totals" id="inv-totals"></table></div></div>
    </div>
    <div class="col-lg-6 order-lg-1 d-flex flex-column gap-2 align-items-start">
        <?php if ($manage) : ?>
        <div class="d-flex gap-2 flex-wrap">
            <button class="btn btn-outline-primary" name="after" value=""><i class="bi bi-check-lg"></i> Opslaan</button>
            <?php if (\App\Libraries\MoneybirdShadow::enabled()) : ?>
            <button class="btn btn-primary" name="after" value="definitief" data-final><i class="bi bi-send"></i> Definitief en via Moneybird versturen</button>
        </div>
        <div class="small text-muted">Schaduw met Moneybird: de factuur wordt in Moneybird aangemaakt en door Moneybird gemaild, met het nummer van Moneybird. Daarna niet meer te wijzigen (alleen crediteren).</div>
            <?php else : ?>
            <button class="btn btn-primary" name="after" value="versturen" data-final><i class="bi bi-send"></i> Definitief en versturen</button>
            <button class="btn btn-outline-primary" name="after" value="definitief" data-final><i class="bi bi-lock"></i> Alleen definitief</button>
        </div>
        <div class="small text-muted">Definitief = vast nummer, PDF bewaard; daarna niet meer te wijzigen (alleen crediteren).</div>
            <?php endif ?>
        <?php endif ?>
    </div>
</div>
</form>

<template id="inv-row-tpl">
<tr>
    <td class="inv-desc"><textarea class="form-control form-control-sm" data-f="description" rows="1" placeholder="Omschrijving"></textarea><div class="small text-muted mt-1" data-f-period></div></td>
    <td data-label="Aantal"><input class="form-control form-control-sm text-end" data-f="quantity" inputmode="decimal"></td>
    <td data-label="Eenheid"><input class="form-control form-control-sm" data-f="unit" placeholder="st."></td>
    <td data-label="Prijs"><div class="input-group input-group-sm"><span class="input-group-text">€</span><input class="form-control text-end" data-f="price" inputmode="decimal"></div></td>
    <td data-label="Btw"><select class="form-select form-select-sm" data-f="vat_code"><?php foreach (Invoices::VAT as $k => [$l]) : ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach ?></select></td>
    <td class="text-end text-nowrap fw-semibold" data-total></td>
    <td class="text-end text-nowrap inv-act"><button type="button" class="btn btn-sm btn-link text-muted p-0" data-up title="Omhoog"><i class="bi bi-arrow-up"></i></button><button type="button" class="btn btn-sm btn-link text-danger p-0 ms-2" data-del title="Verwijderen"><i class="bi bi-x-lg"></i></button></td>
</tr>
</template>

<script>
(() => {
    const VAT = <?= json_encode($vat) ?>;
    const RATE = <?= json_encode($rate) ?>;
    let items = <?= json_encode($jsItems, JSON_UNESCAPED_UNICODE) ?>;
    const tbody = document.getElementById('inv-rows'), tpl = document.getElementById('inv-row-tpl');
    const num = v => { const n = parseFloat(String(v ?? '').replace(/\./g, '').replace(',', '.')); return isNaN(n) ? 0 : n; };
    const numIn = v => { const s = String(v ?? '').trim(); if (s === '') return 0; return s.includes(',') ? num(s) : (parseFloat(s) || 0); };
    const eur = v => (v < 0 ? '- ' : '') + '€ ' + Math.abs(v).toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmt = v => (Math.round(v * 100) / 100).toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: false });
    const dmy = d => d ? d.split('-').reverse().join('-') : '';
    const grow = t => { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; };

    function render() {
        tbody.innerHTML = '';
        items.forEach((it, i) => {
            const tr = tpl.content.firstElementChild.cloneNode(true);
            tr.dataset.i = i;
            tr.classList.toggle('inv-text', !!it.text);
            tr.querySelectorAll('[data-f]').forEach(el => { el.value = it[el.dataset.f] ?? ''; });
            if (it.text) tr.querySelectorAll('[data-f="quantity"],[data-f="unit"],[data-f="price"],[data-f="vat_code"]').forEach(el => el.closest('td').innerHTML = '');
            const per = tr.querySelector('[data-f-period]');
            per.textContent = it.period_start && it.source !== 'uren' && !String(it.description || '').includes(dmy(it.period_start)) ? 'Periode ' + dmy(it.period_start) + (it.period_end && it.period_end !== it.period_start ? ' t/m ' + dmy(it.period_end) : '') : (it.source && it.source !== 'handmatig' ? 'uit ' + it.source : '');
            tr.querySelector('[data-up]').hidden = i === 0;
            tbody.appendChild(tr);
            grow(tr.querySelector('textarea'));
        });
        totals();
    }
    function totals() {
        const rates = {}; let excl = 0;
        items.forEach((it, i) => {
            const tr = tbody.querySelector('tr[data-i="' + i + '"]');
            if (it.text) { if (tr) tr.querySelector('[data-total]').textContent = ''; return; }
            const t = Math.round(numIn(it.quantity) * numIn(it.price) * 100) / 100;
            if (tr) tr.querySelector('[data-total]').textContent = eur(t);
            const c = VAT[it.vat_code] ? it.vat_code : '21';
            rates[c] = (rates[c] || 0) + t; excl += t;
        });
        let vat = 0, html = '<tr><td>Subtotaal excl. btw</td><td class="text-end">' + eur(excl) + '</td></tr>';
        Object.keys(VAT).forEach(c => {
            if (rates[c] === undefined) return;
            const v = Math.round(rates[c] * VAT[c].rate * 100) / 100; vat += v;
            html += '<tr><td class="text-muted">Btw ' + VAT[c].label + ' over ' + eur(rates[c]) + '</td><td class="text-end">' + eur(v) + '</td></tr>';
        });
        html += '<tr class="fw-bold fs-5"><td>Totaal</td><td class="text-end">' + eur(excl + vat) + '</td></tr>';
        document.getElementById('inv-totals').innerHTML = html;
    }
    tbody.addEventListener('input', e => {
        const tr = e.target.closest('tr'), f = e.target.dataset.f;
        if (!tr || !f) return;
        items[+tr.dataset.i][f] = e.target.value;
        if (e.target.tagName === 'TEXTAREA') grow(e.target);
        totals();
    });
    tbody.addEventListener('change', e => { const tr = e.target.closest('tr'); if (tr && e.target.dataset.f) { items[+tr.dataset.i][e.target.dataset.f] = e.target.value; totals(); } });
    tbody.addEventListener('click', e => {
        const tr = e.target.closest('tr'); if (!tr) return;
        const i = +tr.dataset.i;
        if (e.target.closest('[data-del]')) { items.splice(i, 1); render(); }
        else if (e.target.closest('[data-up]') && i > 0) { [items[i - 1], items[i]] = [items[i], items[i - 1]]; render(); }
    });
    const add = it => { items.push(Object.assign({ description: '', quantity: '1', unit: '', price: '', vat_code: '21', source: 'handmatig' }, it)); render(); const ta = tbody.querySelectorAll('textarea'); ta[ta.length - 1].focus(); };
    document.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => {
        if (b.dataset.add === 'text') add({ text: true, quantity: '', price: '' });
        else if (b.dataset.add === 'labor') add({ description: 'Arbeid', unit: 'uur', price: fmt(RATE) });
        else add({});
    }));

    // Product zoeken (zelfde catalogus als de offertes)
    const q = document.getElementById('inv-search'), list = document.getElementById('inv-search-list'), wrap = document.getElementById('inv-search-wrap');
    let found = [], timer, act = 0;
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const pick = p => { add({ description: p.name + (p.sku ? ' (' + p.sku + ')' : ''), price: fmt(p.sell || 0), cost_price: p.cost, source: 'handmatig' }); q.value = ''; wrap.classList.remove('open'); };
    q.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            if (q.value.trim().length < 2) { wrap.classList.remove('open'); return; }
            found = await fetch('<?= site_url('producten/zoek') ?>?q=' + encodeURIComponent(q.value), { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(r => r.json()).catch(() => []);
            act = 0;
            list.innerHTML = found.length ? found.map((p, k) => '<div class="cpick-item' + (k === 0 ? ' active' : '') + '" data-k="' + k + '"><div>' + esc(p.name) + '</div><small>' + esc([p.sku, p.supplier].filter(Boolean).join(' · ')) + ' · ' + eur(p.sell || 0) + '</small></div>').join('') : '<div class="cpick-empty">Niets gevonden</div>';
            wrap.classList.add('cpick', 'open');
        }, 200);
    });
    q.addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); if (found[act]) pick(found[act]); }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); act = Math.max(0, Math.min(found.length - 1, act + (e.key === 'ArrowDown' ? 1 : -1))); list.querySelectorAll('[data-k]').forEach(el => el.classList.toggle('active', +el.dataset.k === act)); }
        if (e.key === 'Escape') wrap.classList.remove('open');
    });
    list.addEventListener('mousedown', e => e.preventDefault());
    list.addEventListener('click', e => { const el = e.target.closest('[data-k]'); if (el) pick(found[+el.dataset.k]); });
    q.addEventListener('blur', () => setTimeout(() => wrap.classList.remove('open'), 150));

    // Versturen
    const form = document.getElementById('inv-form');
    let dirty = false;
    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('submit', e => {
        const btn = e.submitter;
        if (btn && btn.hasAttribute('data-final') && !confirm('Definitief maken? De factuur krijgt een vast nummer en kan daarna niet meer gewijzigd worden.')) { e.preventDefault(); return; }
        document.getElementById('inv-items').value = JSON.stringify(items);
        dirty = false;
    });
    // Voorbeeld: eerst opslaan als er iets gewijzigd is
    document.getElementById('inv-preview').addEventListener('click', e => {
        if (!dirty) return;
        e.preventDefault();
        alert('Sla eerst op; het voorbeeld toont de opgeslagen versie.');
    });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    render();
})();
</script>
