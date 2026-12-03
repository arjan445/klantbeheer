<?php
/**
 * @var array       $project
 * @var list<array> $customers
 * @var array       $sites  klant-ID => [[id, name]]
 * @var bool        $isNew
 */
use App\Libraries\Projects;

$v = static fn (string $k) => old($k, $project[$k] ?? '');
?>
<a href="<?= site_url($isNew ? 'projecten' : 'projecten/' . $project['id']) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> <?= $isNew ? 'Projecten' : 'Project ' . esc($project['number']) ?></a>
<h3 class="mb-3"><?= $isNew ? 'Nieuw project' : 'Project bewerken' ?></h3>

<form method="post" class="card col-lg-8"><div class="card-body"><?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-12"><label class="form-label">Naam *</label>
            <input name="title" class="form-control" required value="<?= esc($v('title'), 'attr') ?>" placeholder="Bijv. Netwerk en camera's nieuwbouw loods"></div>
        <div class="col-md-6"><label class="form-label">Klant *</label>
            <select name="customer_id" id="pj-customer" class="form-select" required>
                <option value="">Kies een klant…</option>
                <?php $int = null; foreach ($customers as $c) : ?>
                    <?php if ($c['internal'] && $int === null) : $int = true; ?><optgroup label="Eigen gebruik"><?php endif ?>
                    <option value="<?= (int) $c['id'] ?>" <?= (int) $v('customer_id') === (int) $c['id'] ? 'selected' : '' ?>><?= esc($c['name']) ?></option>
                <?php endforeach ?><?= $int ? '</optgroup>' : '' ?>
            </select></div>
        <div class="col-md-6"><label class="form-label">Locatie</label>
            <select name="site_id" id="pj-site" class="form-select"></select></div>
        <div class="col-md-4"><label class="form-label">Status</label>
            <select name="status" class="form-select">
                <?php foreach (Projects::STATUSES as $k => [$l]) : ?><option value="<?= $k ?>" <?= $v('status') === $k ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?>
            </select></div>
        <div class="col-6 col-md-4"><label class="form-label">Start</label><input type="date" name="start_date" class="form-control" value="<?= esc((string) $v('start_date'), 'attr') ?>"></div>
        <div class="col-6 col-md-4"><label class="form-label">Oplevering</label><input type="date" name="end_date" class="form-control" value="<?= esc((string) $v('end_date'), 'attr') ?>"></div>
        <div class="col-md-4 km-hide"><label class="form-label">Kostprijs per uur</label>
            <div class="input-group"><span class="input-group-text">€</span><input name="hour_cost" class="form-control" inputmode="decimal" value="<?= esc((string) $v('hour_cost'), 'attr') ?>" placeholder="<?= esc(number_format(Projects::hourCost(), 2, ',', ''), 'attr') ?>"></div>
            <div class="form-text">Leeg = standaard.</div></div>
        <div class="col-12"><label class="form-label">Notities</label><textarea name="notes" class="form-control" rows="3"><?= esc((string) $v('notes')) ?></textarea></div>
    </div>
    <button class="btn btn-primary mt-3"><?= $isNew ? 'Project aanmaken' : 'Opslaan' ?></button>
</div></form>

<script>
(() => {
    const sites = <?= json_encode($sites, JSON_UNESCAPED_UNICODE) ?>;
    const cust = document.getElementById('pj-customer'), site = document.getElementById('pj-site');
    let cur = <?= json_encode((string) $v('site_id')) ?>;
    const fill = () => {
        const list = sites[cust.value] || [];
        site.innerHTML = '';
        site.add(new Option(list.length ? '— geen specifieke locatie —' : '— klant heeft geen locaties —', ''));
        list.forEach(s => site.add(new Option(s.name, s.id)));
        if (list.some(s => String(s.id) === cur)) site.value = cur; else if (list.length === 1) site.value = list[0].id;
    };
    cust.addEventListener('change', () => { cur = ''; fill(); });
    fill();
})();
</script>
