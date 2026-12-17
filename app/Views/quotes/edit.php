<?php
use App\Controllers\Quotes;
[$stLabel, $stColor] = Quotes::STATUSES[$quote['status']] ?? [$quote['status'], 'secondary'];
$manage = user_can('billing.manage');
?>
<?php $project ??= null; $isCalc = ($quote['kind'] ?? 'offerte') === 'calculatie'; ?>
<?php if (! $isCalc) : ?><?= view('templates/_statusbar', ['stages' => ['concept' => 'Concept', 'verstuurd' => $quote['status'] === 'moneybird' ? 'In Moneybird' : 'Verstuurd', 'geaccepteerd' => 'Geaccepteerd'],
    'current' => $quote['status'] === 'moneybird' ? 'verstuurd' : $quote['status'], 'bad' => ['afgewezen' => 'Afgewezen']]) ?><?php endif ?>
<?php if ($project) : ?>
<a href="<?= site_url('projecten/' . $project['id']) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Project <?= esc($project['number']) ?></a>
<?php else : ?>
<a href="<?= site_url('offertes') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Offertes</a>
<?php endif ?>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0 h4-sm"><?= $isCalc ? 'Calculatie' : 'Offerte' ?> #<?= (int) $quote['id'] ?> <?php if ($isCalc) : ?><span class="badge text-bg-warning fs-6 align-middle">intern</span><?php else : ?><span class="badge text-bg-<?= $stColor ?> fs-6 align-middle"><?= esc($stLabel) ?></span><?php endif ?></h3>
        <div class="text-muted"><a href="<?= site_url('klanten/' . $customer['id']) ?>"><?= esc($customer['name']) ?></a> · <?= datum($quote['created_at']) ?>
            <?php if ($project && ! $manage) : ?>· <a href="<?= site_url('projecten/' . $project['id']) ?>"><i class="bi bi-kanban"></i> <?= esc($project['number']) ?></a><?php endif ?>
            <?php if ($quote['moneybird_estimate_id'] && $mb->configured()) : ?>· <a href="<?= esc($mb->estimateUrl($quote['moneybird_estimate_id']), 'attr') ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Moneybird<?= $quote['moneybird_number'] ? ' ' . esc($quote['moneybird_number']) : '' ?></a><?php endif ?></div>
        <?php if ($manage) : ?>
        <form method="post" action="<?= site_url('offertes/' . $quote['id'] . '/project') ?>" class="d-flex align-items-center gap-2 mt-1 small q-project"><?= csrf_field() ?>
            <i class="bi bi-kanban text-muted"></i>
            <select name="project_id" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Project">
                <option value="0">Geen project</option>
                <?php foreach ($projects ?? [] as $pj) : ?><option value="<?= (int) $pj['id'] ?>" <?= (int) $quote['project_id'] === (int) $pj['id'] ? 'selected' : '' ?>><?= esc($pj['number'] . ' · ' . $pj['title']) ?></option><?php endforeach ?>
            </select>
            <?php if ($project) : ?><a href="<?= site_url('projecten/' . $project['id']) ?>" class="text-nowrap">Naar project</a>
            <?php elseif (($projects ?? []) === []) : ?><a href="<?= site_url('projecten/nieuw?klant=' . $customer['id']) ?>" class="text-nowrap">Nieuw project</a><?php endif ?>
        </form>
        <?php endif ?>
    </div>
    <?php if ($manage) : ?>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($isCalc) : ?>
        <form method="post" action="<?= site_url('offertes/' . $quote['id'] . '/kopie') ?>"><?= csrf_field() ?><input type="hidden" name="kind" value="offerte">
            <button class="btn btn-sm btn-primary" title="Nieuwe offerte met dezelfde regels, in hetzelfde project"><i class="bi bi-file-earmark-arrow-up"></i> Maak offerte hiervan</button></form>
        <?php else : ?>
        <form method="post" action="<?= site_url('offertes/' . $quote['id'] . '/status') ?>" class="d-flex gap-1"><?= csrf_field() ?>
            <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <?php foreach (Quotes::STATUSES as $k => [$label]) : ?><option value="<?= $k ?>" <?= $quote['status'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option><?php endforeach ?>
            </select></form>
        <?php endif ?>
        <?php if (! $isCalc && $quote['status'] === 'geaccepteerd' && \App\Libraries\Invoices::ready()) : $invd = \App\Libraries\Invoices::invoicedForQuote((int) $quote['id']); ?>
        <div class="dropdown">
            <button class="btn btn-sm btn-primary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside"><i class="bi bi-receipt"></i> Factuur maken</button>
            <div class="dropdown-menu dropdown-menu-end p-3 q-invoice">
                <?php if ($invd != 0) : ?><div class="small text-muted mb-2">Al gefactureerd: <?= euro($invd) ?> van <?= euro($totals['sell']) ?></div><?php endif ?>
                <form method="post" action="<?= site_url('facturen/offerte/' . $quote['id']) ?>"><?= csrf_field() ?>
                    <div class="form-check"><input class="form-check-input" type="radio" name="mode" value="volledig" id="qm1" <?= $invd == 0 ? 'checked' : '' ?>><label class="form-check-label" for="qm1">Volledig, met alle offerteregels</label></div>
                    <div class="form-check d-flex align-items-center gap-2"><input class="form-check-input" type="radio" name="mode" value="termijn" id="qm2" <?= $invd != 0 ? 'checked' : '' ?>><label class="form-check-label" for="qm2">Termijn van</label>
                        <div class="input-group input-group-sm" style="width:90px"><input name="percent" class="form-control" value="<?= $invd != 0 && $totals['sell'] > 0 ? max(1, round(100 - $invd / $totals['sell'] * 100)) : 50 ?>" inputmode="decimal" onfocus="document.getElementById('qm2').checked=true"><span class="input-group-text">%</span></div></div>
                    <button class="btn btn-sm btn-primary w-100 mt-2">Conceptfactuur maken</button>
                </form>
            </div>
        </div>
        <?php endif ?>
        <?php if ($quote['status'] === 'geaccepteerd' && user_can('vault.manage')) : ?>
        <a href="<?= site_url('offertes/' . $quote['id'] . '/apparaten') ?>" class="btn btn-sm btn-success"><i class="bi bi-hdd-network"></i> Apparaten aanmaken</a>
        <?php endif ?>
        <form method="post" action="<?= site_url('offertes/' . $quote['id'] . '/prijzen') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-secondary" title="Prijzen van catalogusproducten bijwerken naar de actuele catalogus"><i class="bi bi-arrow-repeat"></i> Prijzen bijwerken</button></form>
        <form method="post" action="<?= site_url('offertes/' . $quote['id'] . '/kopie') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-copy"></i> Kopie</button></form>
        <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteQuote" title="Offerte verwijderen"><i class="bi bi-trash"></i><span class="d-none d-sm-inline"> Verwijderen</span></button>
    </div>
    <?php endif ?>
</div>

<form method="post" id="quote-form"><?= csrf_field() ?>
<div class="card mb-3"><div class="card-body">
    <div class="row g-2">
        <div class="col-md-8"><label class="form-label small">Omschrijving</label><input name="title" class="form-control" value="<?= esc($quote['title']) ?>"></div>
        <div class="col-md-4 km-hide"><label class="form-label small">Interne notitie</label><input name="notes" class="form-control" value="<?= esc($quote['notes'] ?? '') ?>" placeholder="Niet zichtbaar voor de klant"></div>
    </div>
</div></div>

<div class="card mb-3"><div class="card-body">
    <?php if ($manage) : ?>
    <div class="position-relative mb-3">
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input id="search" class="form-control" placeholder="Product zoeken en toevoegen, bijv. 'u6 pro', 'ajax hub 2', 'DS-2CD2347'…" autocomplete="off">
        </div>
        <div id="results" class="list-group position-absolute w-100 shadow" style="z-index: 1000; max-height: 420px; overflow-y: auto"></div>
    </div>
    <?php endif ?>

    <div class="ql-head d-none d-md-grid small text-muted fw-semibold">
        <span></span><span>Omschrijving</span><span class="text-end">Aantal</span><span class="text-end km-hide">Kostprijs</span>
        <span class="text-end">Verkoop</span><span class="text-end">Totaal</span><span class="text-end km-hide">Marge</span><span></span>
    </div>
    <div id="lines" class="mb-3"></div>

    <?php if ($manage) : ?>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="material"><i class="bi bi-plus-lg"></i> Los product</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="labor"><i class="bi bi-tools"></i> Arbeid (<?= euro($rate) ?>/uur)</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add="text"><i class="bi bi-type"></i> Tekst / kopje</button>
    </div>
    <?php endif ?>
</div></div>

<div class="row g-3">
    <div class="col-lg-6 order-lg-2">
        <div class="card"><div class="card-body">
            <table class="table table-sm mb-0">
                <tr><td>Totaal excl. btw</td><td class="text-end fw-semibold fs-5" id="t-sell"></td></tr>
                <tr><td>Btw 21%</td><td class="text-end" id="t-vat"></td></tr>
                <tr><td>Totaal incl. btw</td><td class="text-end" id="t-incl"></td></tr>
                <tr class="text-muted km-hide"><td>Kostprijs</td><td class="text-end" id="t-cost"></td></tr>
                <tr class="km-hide"><td>Marge materiaal</td><td class="text-end fw-semibold" id="t-margin"></td></tr>
                <tr><td>Arbeid</td><td class="text-end" id="t-labor"></td></tr>
            </table>
        </div></div>
    </div>
    <div class="col-lg-6 order-lg-1">
        <?php if ($manage) : ?>
        <?php $linked = (bool) $quote['moneybird_estimate_id']; $canMb = $customer['moneybird_contact_id'] && $mb->configured(); ?>
        <div class="quote-actions d-flex gap-2 flex-wrap">
            <span class="d-md-none me-auto align-self-center fw-semibold" id="t-sell-bar"></span>
            <button class="btn btn-primary" name="after" value=""><i class="bi bi-check2"></i> Opslaan</button>
            <?php if (! $isCalc && \App\Libraries\QuoteSender::ready()) : ?>
            <button class="btn btn-outline-primary" name="after" value="versturen"><i class="bi bi-envelope-paper"></i> Opslaan &amp; versturen</button>
            <a class="btn btn-outline-secondary" href="<?= site_url('offertes/' . $quote['id'] . '/pdf') ?>" target="_blank" rel="noopener" title="Voorbeeld als PDF"><i class="bi bi-file-earmark-pdf"></i></a>
            <?php endif ?>
            <?php if (! $isCalc && $mb->configured()) : ?>
            <button class="btn btn-outline-primary" name="after" value="moneybird" <?= $canMb ? '' : 'disabled' ?>
                onclick="return confirm('<?= $linked ? 'Opslaan en de gekoppelde offerte in Moneybird bijwerken?' : 'Opslaan en als conceptofferte aanmaken in Moneybird?' ?>')">
                <i class="bi bi-send"></i> <?= $linked ? 'Opslaan &amp; bijwerken in Moneybird' : 'Opslaan &amp; naar Moneybird' ?></button>
            <?php endif ?>
        </div>
        <?php if (! $isCalc && $mb->configured() && ! $customer['moneybird_contact_id']) : ?><div class="small text-warning mt-2"><i class="bi bi-exclamation-circle"></i> Klant is niet gekoppeld aan Moneybird. <a href="<?= site_url('klanten/' . $customer['id'] . '/bewerken') ?>">Koppelen</a></div><?php endif ?>
        <?php if ($linked) : ?>
            <div class="small text-muted mt-2"><i class="bi bi-link-45deg"></i> Gekoppeld aan Moneybird-offerte<?= $quote['moneybird_number'] ? ' ' . esc($quote['moneybird_number']) : '' ?>. Bijwerken vervangt de regels in díe offerte; het nummer blijft gelijk.
                <?php if ($canMb) : ?><button class="btn btn-link btn-sm p-0 align-baseline" name="after" value="moneybird_new" onclick="return confirm('Een extra, nieuwe offerte aanmaken in Moneybird (de oude blijft bestaan)?')">Toch als nieuwe offerte</button><?php endif ?></div>
        <?php endif ?>
        <?php endif ?>
    </div>
</div>
</form>
<?php if ($manage) : ?>
<?php if (! empty($quote['sent_at']) || ! empty($quote['answered_at'])) : ?>
<div class="card mt-3 col-lg-8"><div class="card-body small">
    <div class="fw-semibold mb-1"><i class="bi bi-envelope-paper"></i> Offerte <?= esc($quote['number']) ?></div>
    <?php if ($quote['sent_at']) : ?><div>Verstuurd <?= date('d-m-Y H:i', strtotime($quote['sent_at'])) ?> naar <?= esc($quote['sent_to']) ?> · geldig t/m <?= datum($quote['valid_until']) ?><?= $quote['viewed_at'] ? ' · bekeken ' . date('d-m-Y H:i', strtotime($quote['viewed_at'])) : ' · nog niet bekeken' ?></div><?php endif ?>
    <?php if ($quote['answered_at']) : ?><div class="<?= $quote['status'] === 'geaccepteerd' ? 'text-success' : 'text-danger' ?>"><?= $quote['status'] === 'geaccepteerd' ? 'Online akkoord' : 'Online afgewezen' ?><?= $quote['answered_by'] ? ' door ' . esc($quote['answered_by']) : '' ?> op <?= date('d-m-Y H:i', strtotime($quote['answered_at'])) ?> (IP <?= esc($quote['answer_ip']) ?>)<?= $quote['answer_note'] ? ': “' . esc($quote['answer_note']) . '”' : '' ?></div><?php endif ?>
    <?php if ($quote['token']) : ?><div class="mt-1"><a href="<?= esc(\App\Libraries\QuoteSender::acceptUrl($quote), 'attr') ?>" target="_blank" rel="noopener">Klantpagina</a> · <a href="<?= site_url('offertes/' . $quote['id'] . '/versturen') ?>">Opnieuw versturen</a></div><?php endif ?>
</div></div>
<?php endif ?>

<?= view('quotes/_delete_modal', ['action' => site_url('offertes/' . $quote['id'] . '/verwijderen'), 'linked' => (bool) $quote['moneybird_estimate_id'], 'intro' => 'Offerte #' . $quote['id'] . ' "' . $quote['title'] . '" met alle regels verwijderen?']) ?>
<?php endif ?>

<datalist id="placesList"><?php foreach (array_unique(array_merge(array_column($sites, 'name'), ['Kantine', 'Kantoor', 'Hal', 'Gang', 'Vergaderruimte', 'Keuken', 'Woonkamer', 'Magazijn', 'Werkplaats', 'Kleedkamer', 'Zolder', 'Buiten', 'Veld', 'Tribune', 'Bar', 'Serverruimte', 'Meterkast'])) as $pl) : ?><option value="<?= esc($pl, 'attr') ?>"><?php endforeach ?></datalist>

<template id="row-tpl">
    <div class="ql">
        <div class="ql-handle text-muted" title="Slepen om te verplaatsen"><i class="bi bi-grip-vertical"></i></div>
        <div class="ql-desc">
            <input type="hidden" class="f-id"><input type="hidden" class="f-type"><input type="hidden" class="f-product">
            <textarea class="form-control form-control-sm f-desc" rows="1" placeholder="Omschrijving"></textarea>
            <div class="small text-muted f-meta mt-1"></div>
            <div class="f-place mt-1 d-none">
                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none f-place-btn"><i class="bi bi-geo-alt"></i> Plaatsing <span class="f-place-sum text-muted small"></span></button>
                <div class="place-grid mt-1 d-none f-place-list"></div>
            </div>
        </div>
        <label class="ql-num ql-qty"><span class="ql-label">Aantal</span><input class="form-control form-control-sm text-end f-qty" inputmode="decimal" value="1"></label>
        <label class="ql-num ql-cost km-hide"><span class="ql-label">Kostprijs</span><input class="form-control form-control-sm text-end f-cost" inputmode="decimal" placeholder="—"></label>
        <label class="ql-num ql-sell"><span class="ql-label">Verkoop</span><input class="form-control form-control-sm text-end f-sell" inputmode="decimal"></label>
        <div class="ql-total text-end"><span class="ql-label">Totaal</span><span class="f-total fw-semibold"></span></div>
        <div class="ql-margin text-end small km-hide"><span class="f-margin"></span></div>
        <div class="ql-actions text-end text-nowrap">
            <button type="button" class="btn btn-link btn-sm p-1 text-muted f-up" title="Omhoog"><i class="bi bi-arrow-up"></i></button>
            <button type="button" class="btn btn-link btn-sm p-1 text-danger f-del" title="Verwijderen"><i class="bi bi-x-lg"></i></button>
        </div>
    </div>
</template>

<script>
(function () {
    const body = document.getElementById('lines'), tpl = document.getElementById('row-tpl');
    const grow = t => { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; };
    const fmt = new Intl.NumberFormat('nl-NL', { style: 'currency', currency: 'EUR' });
    const num = v => { v = String(v ?? '').replace(/\./g, m => m).replace(',', '.').trim(); const n = parseFloat(v); return isNaN(n) ? null : n; };
    const show = v => v === null || v === undefined || v === '' ? '' : String(Number(v).toFixed(2)).replace('.', ',');
    const MARKUP = <?= json_encode($markup) ?>, RATE = <?= json_encode($rate) ?>;
    const editable = <?= $manage ? 'true' : 'false' ?>;
    let n = 0;

    function addLine(l, focus) {
        const row = tpl.content.firstElementChild.cloneNode(true), i = n++;
        const f = cls => row.querySelector(cls);
        const name = k => 'lines[' + i + '][' + k + ']';
        f('.f-type').name = name('type'); f('.f-product').name = name('product_id'); f('.f-desc').name = name('description');
        f('.f-qty').name = name('quantity'); f('.f-cost').name = name('cost_price'); f('.f-sell').name = name('sell_price');
        f('.f-id').name = name('id'); f('.f-id').value = l.id || '';
        f('.f-type').value = l.type; f('.f-product').value = l.product_id || '';
        f('.f-desc').value = l.description || ''; f('.f-qty').value = show(l.quantity ?? 1).replace(',00', '');
        f('.f-cost').value = show(l.cost_price); f('.f-sell').value = show(l.sell_price);
        if (l.type === 'text') {
            row.classList.add('ql-text');
            ['.ql-qty', '.ql-cost', '.ql-sell', '.ql-total', '.ql-margin'].forEach(c => f(c).classList.add('d-none'));
            f('.f-desc').classList.add('fw-semibold');
            f('.f-desc').placeholder = 'Kopje of toelichting';
        }
        if (l.type === 'labor') { f('.f-meta').textContent = 'Arbeid · aantal = uren'; f('.f-cost').placeholder = ''; }
        if (l.type === 'material' && !l.product_id) {
            // Los product: verkoop volgt kostprijs × opslag tot je zelf een verkoopprijs typt; optie om te bewaren
            f('.f-meta').innerHTML = '<label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="' + name('save') + '" value="1"> bewaar in catalogus</label>';
            f('.f-cost').addEventListener('input', () => { if (!row.dataset.manualSell) { const c = num(f('.f-cost').value); f('.f-sell').value = c === null ? '' : show(Math.round(c * MARKUP * 100) / 100); } calc(); });
            f('.f-sell').addEventListener('input', () => { row.dataset.manualSell = '1'; });
        }
        if (l.meta) f('.f-meta').textContent = l.meta;
        if (l.supplier || l.url) {
            // Leverancier + link naar de productpagina (verborgen in klantmodus)
            const s = document.createElement('span'); s.className = 'km-hide';
            s.textContent = (l.meta ? ' · ' : '') + (l.supplier || '');
            if (l.url) {
                const a = document.createElement('a'); a.href = l.url; a.target = '_blank'; a.rel = 'noopener';
                a.className = 'ms-1 text-decoration-none'; a.title = 'Bekijk bij ' + (l.supplier || 'leverancier');
                a.innerHTML = '<i class="bi bi-box-arrow-up-right"></i> bekijk';
                s.appendChild(a);
            }
            f('.f-meta').appendChild(s);
        }
        if (l.type === 'material') {
            // Plaatsing per stuk (bv. 5 access points: Kantine, Kantoor, …)
            f('.f-place').classList.remove('d-none');
            const list = f('.f-place-list');
            const render = vals => {
                const cur = vals ?? [...list.querySelectorAll('input')].map(x => x.value);
                const cnt = Math.max(0, Math.min(50, Math.round(num(f('.f-qty').value) ?? 0)));
                list.innerHTML = '';
                for (let k = 0; k < cnt; k++) {
                    const inp = document.createElement('input');
                    inp.className = 'form-control form-control-sm'; inp.name = name('placements') + '[]';
                    inp.setAttribute('list', 'placesList'); inp.placeholder = (k + 1) + 'e stuk'; inp.value = cur[k] || '';
                    if (!editable) inp.disabled = true;
                    list.appendChild(inp);
                }
                summary();
            };
            const summary = () => {
                const v = [...list.querySelectorAll('input')].map(x => x.value.trim()), filled = v.filter(Boolean);
                f('.f-place-sum').textContent = filled.length ? '· ' + (filled.length > 3 ? filled.slice(0, 3).join(', ') + ' +' + (filled.length - 3) : filled.join(', ')) + (filled.length < v.length ? ' (' + filled.length + '/' + v.length + ')' : '') : '';
            };
            list.addEventListener('input', summary);
            f('.f-qty').addEventListener('input', () => render());
            f('.f-place-btn').addEventListener('click', () => {
                list.classList.toggle('d-none');
                if (!list.classList.contains('d-none')) { const first = [...list.querySelectorAll('input')].find(x => !x.value) || list.querySelector('input'); first && first.focus(); }
            });
            render(l.placements || []);
        }
        if (!editable) row.querySelectorAll('input, button').forEach(e => e.disabled = true);
        body.appendChild(row);
        grow(f('.f-desc'));
        calc();
        if (focus) f('.f-desc').focus();
        return row;
    }

    function calc() {
        let sell = 0, cost = 0, costKnown = 0, labor = 0;
        body.querySelectorAll('.ql').forEach(r => {
            const type = r.querySelector('.f-type').value;
            if (type === 'text') { r.querySelector('.f-total').textContent = ''; r.querySelector('.f-margin').textContent = ''; return; }
            const q = num(r.querySelector('.f-qty').value) ?? 0, s = num(r.querySelector('.f-sell').value) ?? 0, c = num(r.querySelector('.f-cost').value);
            sell += q * s;
            if (type === 'labor') labor += q * s;
            r.querySelector('.f-total').textContent = fmt.format(q * s);
            if (c !== null) {
                cost += q * c; costKnown += q * s;
                const m = s > 0 ? Math.round((s - c) / s * 100) : 0;
                r.querySelector('.f-margin').innerHTML = '<span class="' + (s < c ? 'text-danger fw-semibold' : 'text-muted') + '">' + m + '%</span>';
            } else r.querySelector('.f-margin').textContent = '';
        });
        document.getElementById('t-sell').textContent = fmt.format(sell);
        const bar = document.getElementById('t-sell-bar'); if (bar) bar.textContent = fmt.format(sell) + ' excl.';
        document.getElementById('t-vat').textContent = fmt.format(sell * 0.21);
        document.getElementById('t-incl').textContent = fmt.format(sell * 1.21);
        document.getElementById('t-cost').textContent = fmt.format(cost);
        document.getElementById('t-labor').textContent = fmt.format(labor);
        const margin = costKnown - cost;
        document.getElementById('t-margin').textContent = fmt.format(margin) + (costKnown > 0 ? ' (' + Math.round(margin / costKnown * 100) + '%)' : '');
    }

    body.addEventListener('input', e => { if (e.target.classList.contains('f-desc')) grow(e.target); calc(); });
    body.addEventListener('click', e => {
        const row = e.target.closest('.ql');
        if (e.target.closest('.f-del')) { row.remove(); calc(); }
        if (e.target.closest('.f-up') && row.previousElementSibling) { body.insertBefore(row, row.previousElementSibling); }
    });

    // Slepen om te sorteren
    let dragged = null;
    body.addEventListener('mousedown', e => { const r = e.target.closest('.ql'); if (r) r.draggable = !!e.target.closest('.ql-handle'); });
    body.addEventListener('dragstart', e => { dragged = e.target.closest('.ql'); });
    body.addEventListener('dragover', e => {
        e.preventDefault();
        const over = e.target.closest('.ql');
        if (!dragged || !over || over === dragged) return;
        const after = e.clientY > over.getBoundingClientRect().top + over.offsetHeight / 2;
        body.insertBefore(dragged, after ? over.nextSibling : over);
    });

    document.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => {
        const t = b.dataset.add;
        addLine(t === 'labor' ? { type: 'labor', description: 'Montage en configuratie', quantity: 1, sell_price: RATE }
            : t === 'text' ? { type: 'text', description: '' } : { type: 'material', description: '', quantity: 1 }, true);
    }));

    // Product zoeken
    const search = document.getElementById('search'), results = document.getElementById('results');
    let timer, items = [], active = -1;
    function render() {
        results.innerHTML = items.map((p, i) => '<button type="button" class="list-group-item list-group-item-action py-1' + (i === active ? ' active' : '') + '" data-i="' + i + '">' +
            '<div class="d-flex justify-content-between"><span>' + esc(p.name) + '</span><span class="fw-semibold text-nowrap ms-3">' + (p.sell !== null ? fmt.format(p.sell) : '—') + '</span></div>' +
            '<div class="small ' + (i === active ? '' : 'text-muted') + '">' + (document.body.classList.contains('klantmodus') ? esc(p.sku || '') : esc([p.sku, p.supplier, p.group].filter(Boolean).join(' · ')) + (p.cost !== null ? ' · inkoop ' + fmt.format(p.cost) : '')) + (p.advice ? ' · advies ' + fmt.format(p.advice) : '') + (p.info ? ' · ' + esc(p.info) : '') + '</div></button>').join('');
    }
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    function pick(p) {
        addLine({ type: 'material', product_id: p.id, description: p.name, quantity: 1, cost_price: p.cost, sell_price: p.sell, meta: p.sku || '', supplier: p.supplier, url: p.url });
        search.value = ''; items = []; results.innerHTML = ''; search.focus();
    }
    if (search) {
        search.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const q = search.value.trim();
                if (q.length < 2) { items = []; results.innerHTML = ''; return; }
                items = await fetch('<?= site_url('producten/zoek') ?>?q=' + encodeURIComponent(q), { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(r => r.json()).catch(() => []);
                active = items.length ? 0 : -1;
                render();
            }, 200);
        });
        search.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { active = Math.min(items.length - 1, active + 1); render(); e.preventDefault(); }
            if (e.key === 'ArrowUp') { active = Math.max(0, active - 1); render(); e.preventDefault(); }
            if (e.key === 'Enter') { e.preventDefault(); if (items[active]) pick(items[active]); }
            if (e.key === 'Escape') { items = []; results.innerHTML = ''; }
        });
        results.addEventListener('click', e => { const b = e.target.closest('[data-i]'); if (b) pick(items[+b.dataset.i]); });
        document.addEventListener('click', e => { if (!e.target.closest('#results') && e.target !== search) { results.innerHTML = ''; } });
    }

    // Enter in een regel niet het formulier laten versturen
    document.getElementById('quote-form').addEventListener('keydown', e => {
        if (e.key === 'Enter' && (e.target.tagName === 'INPUT' || e.target.classList.contains('f-desc')) && e.target !== search) e.preventDefault();
    });

    <?php foreach ($lines as $l) : ?>
    addLine(<?= json_encode([
        'id' => (int) $l['id'], 'placements' => Quotes::placements($l),
        'meta' => $l['product_id'] ? (string) ($l['p_sku'] ?: ($l['p_source'] === 'manual' ? '' : '#' . $l['p_supplier_sku'])) : null,
        'supplier' => $l['product_id'] && $l['p_source'] !== 'manual' ? $l['p_supplier'] : null,
        'url' => $l['product_id'] && $l['p_source'] !== 'manual' ? supplier_url($l['p_url'], $l['p_supplier_sku']) : null,
        'type' => $l['type'], 'product_id' => $l['product_id'], 'description' => $l['description'],
        'quantity' => (float) $l['quantity'], 'cost_price' => $l['cost_price'] === null ? null : (float) $l['cost_price'], 'sell_price' => (float) $l['sell_price'],
    ]) ?>);
    <?php endforeach ?>
    calc();
})();
</script>
