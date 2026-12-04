<?php
/**
 * @var bool        $mbOk
 * @var bool        $ready
 * @var list<array> $begin   beginbalans-boekingen
 * @var array       $counts
 */
use App\Libraries\MoneybirdImport;

$y = (int) date('Y') - 1;
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<div class="row g-3">
<div class="col-xl-7">
<div class="card mb-3"><div class="card-header"><i class="bi bi-cloud-download"></i> Periode overnemen uit Moneybird</div><div class="card-body">
    <?php if (! $mbOk) : ?><div class="alert alert-warning small">Moneybird is niet ingesteld.</div><?php endif ?>
    <?php if (! $ready) : ?><div class="alert alert-warning small">Draai eerst migratie 000029 (Beheer › Onderhoud).</div><?php endif ?>
    <p class="small text-muted">Haalt verkoopfacturen (met betalingen), inkoopfacturen en bonnetjes, memoriaalboekingen, bezittingen met hun afschrijvingen en bankmutaties (met hun koppelingen) op. Opnieuw importeren werkt alles bij; niets wordt dubbel. In Moneybird verandert niets.</p>
    <?php if ($locked) : ?><div class="alert alert-warning small">Er is al een btw-aangifte vastgelegd (t/m <?= datum($locked) ?>), dus de boekhouding kan niet eerder beginnen dan <?= datum($start) ?>. Je kunt wel importeren, maar alles vóór <?= datum($start) ?> komt dan niet in het journaal. Heropen eerst de aangiftes als je een eerder jaar wilt meenemen.</div><?php endif ?>
    <form id="imp-form" class="row g-2 align-items-end">
        <div class="col-6 col-md-4"><label class="form-label small">Van</label><input type="date" name="from" class="form-control" value="<?= $y ?>-01-01" required></div>
        <div class="col-6 col-md-4"><label class="form-label small">t/m</label><input type="date" name="to" class="form-control" value="<?= $y ?>-12-31" required></div>
        <div class="col-md-4"><button class="btn btn-primary w-100" <?= $mbOk && $ready ? '' : 'disabled' ?>><i class="bi bi-play-fill"></i> Importeren</button></div>
        <div class="col-12"><div class="form-check small"><input class="form-check-input" type="checkbox" name="start" value="1" id="imp-start" checked <?= $locked ? 'disabled' : '' ?>>
            <label class="form-check-label" for="imp-start">Boekhouding in klantbeheer laten beginnen op de begindatum (nu <?= datum($start) ?>)</label></div></div>
    </form>
    <ol class="imp-steps mt-3 mb-0" id="imp-steps">
        <?php foreach (MoneybirdImport::STEPS + ['journaal' => 'Journaal bijwerken'] as $k => $l) : ?>
        <li data-step="<?= $k ?>"><span class="imp-icon"><i class="bi bi-circle"></i></span> <?= $l ?> <span class="imp-res small text-muted"></span></li>
        <?php endforeach ?>
    </ol>
</div></div>

<div class="card mb-3"><div class="card-header"><i class="bi bi-file-earmark-pdf"></i> Factuur-PDF's</div><div class="card-body small">
    <p class="text-muted mb-2">De originele PDF's uit Moneybird bewaren bij de facturen (bewaarplicht). Per keer 25, i.v.m. de limiet van Moneybird. Nog te doen: <strong id="pdf-todo"><?= (int) ($counts['pdf'] ?? 0) ?></strong>.</p>
    <button class="btn btn-sm btn-outline-primary" id="pdf-btn" <?= $mbOk && ($counts['pdf'] ?? 0) > 0 ? '' : 'disabled' ?>><i class="bi bi-download"></i> PDF's ophalen</button> <span id="pdf-res" class="text-muted"></span>
</div></div>
</div>

<div class="col-xl-5">
<?php if ($counts) : ?>
<div class="card mb-3"><div class="card-header">In klantbeheer uit Moneybird</div><ul class="list-group list-group-flush small">
    <li class="list-group-item d-flex justify-content-between"><span>Verkoopfacturen</span><span><?= (int) $counts['verkoop'] ?></span></li>
    <li class="list-group-item d-flex justify-content-between"><span>Inkoopdocumenten</span><span><?= (int) $counts['inkoop'] ?></span></li>
    <li class="list-group-item d-flex justify-content-between"><span>Memoriaalboekingen</span><span><?= (int) $counts['memoriaal'] ?></span></li>
    <li class="list-group-item d-flex justify-content-between"><span>Bankmutaties (delen)</span><span><?= (int) $counts['bank'] ?></span></li>
    <li class="list-group-item d-flex justify-content-between"><span>Bezittingen</span><span><a href="<?= site_url('boekhouding/bezittingen') ?>"><?= (int) ($counts['activa'] ?? 0) ?></a></span></li>
</ul></div>
<?php endif ?>
<div class="card mb-3"><div class="card-header">Daarna</div><div class="card-body small">
    <ol class="ps-3 mb-0">
        <li class="mb-1">Controleer bij <a href="<?= site_url('boekhouding/instellingen') ?>">Instellingen</a> hoe de grootboeken van Moneybird vertaald worden (vooral btw, privé en bank) en welke eigen rekening bij elke bankrekening hoort.</li>
        <li class="mb-1">Voer de <a href="<?= site_url('boekhouding/memoriaal/nieuw?dagboek=begin') ?>">beginbalans</a> per de begindatum in (eindbalans van het jaar ervoor, van je boekhouder).
            <?php foreach ($begin as $b) : ?><br><span class="text-warning"><i class="bi bi-exclamation-triangle"></i> Er staat al een beginbalans op <?= datum($b['date']) ?>; staat die ná de importperiode, verwijder hem dan (die stand volgt nu uit de import).</span><?php endforeach ?></li>
        <li class="mb-1">Vergelijk de <a href="<?= site_url('boekhouding/btw?jaar=' . $y) ?>">btw per kwartaal</a> met wat er bij de Belastingdienst is ingediend, en leg de kwartalen vast.</li>
        <li>Wat nog op 2999 Vraagposten staat, staat ook in Moneybird als onverwerkt: boek het bij <a href="<?= site_url('bank') ?>">Bank</a>.</li>
    </ol>
</div></div>
</div>
</div>

<script>
(() => {
    const form = document.getElementById('imp-form'), steps = document.getElementById('imp-steps');
    const csrf = { name: document.querySelector('meta[name="csrf-name"]')?.content, hash: () => document.querySelector('meta[name="csrf-hash"]')?.content };
    const post = async (url, data) => {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        if (csrf.name) fd.append(csrf.name, csrf.hash());
        const r = await fetch(url, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const nh = r.headers.get('X-CSRF-HASH'); if (nh) document.querySelector('meta[name="csrf-hash"]').content = nh;
        let j = {}; try { j = await r.json(); } catch (e) { j = { error: 'Geen geldig antwoord (' + r.status + ')' }; }
        if (!r.ok || j.error) throw new Error(j.error || ('HTTP ' + r.status));
        return j.result;
    };
    const fmt = r => Object.entries(r || {}).filter(([k]) => k !== 'meldingen').map(([k, v]) => v + ' ' + k).join(', ') + (r && r.meldingen ? ' · let op: ' + r.meldingen.join('; ') : '');
    form.addEventListener('submit', async e => {
        e.preventDefault();
        const btn = form.querySelector('button'); btn.disabled = true;
        const data = { from: form.from.value, to: form.to.value, start: form.start && form.start.checked && !form.start.disabled ? '1' : '' };
        for (const li of steps.querySelectorAll('li')) {
            li.querySelector('.imp-icon').innerHTML = '<span class="spinner-border spinner-border-sm text-primary"></span>';
            li.querySelector('.imp-res').textContent = '';
            try {
                const res = await post('<?= site_url('boekhouding/import') ?>/' + li.dataset.step, data);
                li.querySelector('.imp-icon').innerHTML = '<i class="bi bi-check-circle-fill text-success"></i>';
                li.querySelector('.imp-res').textContent = fmt(res);
            } catch (err) {
                li.querySelector('.imp-icon').innerHTML = '<i class="bi bi-x-circle-fill text-danger"></i>';
                li.querySelector('.imp-res').innerHTML = '<span class="text-danger">' + err.message.replace(/</g, '&lt;') + '</span>';
                btn.disabled = false;
                return;
            }
        }
        btn.disabled = false;
        steps.insertAdjacentHTML('afterend', '<div class="alert alert-success small mt-3">Klaar. <a href="<?= site_url('boekhouding') ?>?jaar=' + data.from.slice(0, 4) + '">Bekijk de boekhouding</a>.</div>');
        document.getElementById('pdf-btn').disabled = false;
    });
    document.getElementById('pdf-btn').addEventListener('click', async e => {
        const b = e.currentTarget; b.disabled = true;
        const out = document.getElementById('pdf-res'); out.textContent = 'Bezig…';
        try {
            const r = await post('<?= site_url('boekhouding/import') ?>/pdf', { from: form.from.value, to: form.to.value });
            out.textContent = fmt(r); document.getElementById('pdf-todo').textContent = r['nog te doen'];
            b.disabled = r['nog te doen'] === 0;
        } catch (err) { out.textContent = err.message; b.disabled = false; }
    });
})();
</script>
