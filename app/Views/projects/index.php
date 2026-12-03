<?php
/**
 * @var list<array> $projects
 * @var array       $calc       project-ID => Projects::calc()
 * @var string      $status
 * @var int         $unassigned materiaalregels zonder project
 */
use App\Libraries\Projects;

$manage = user_can('billing.manage');
$filters = ['open' => 'Open', 'alle' => 'Alle'] + array_map(static fn ($s) => $s[0], Projects::STATUSES);
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Projecten</h3>
        <div class="text-muted small">Offertes en calculaties per project, met uren, inkoop en de nacalculatie: wat leverde het op?</div>
    </div>
    <?php if ($manage) : ?><a href="<?= site_url('projecten/nieuw') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Nieuw project</a><?php endif ?>
</div>

<?php if ($unassigned > 0) : ?>
<div class="alert alert-warning d-flex justify-content-between align-items-center gap-2 flex-wrap">
    <span><i class="bi bi-box-seam"></i> <?= $unassigned ?> materiaalregel<?= $unassigned === 1 ? '' : 's' ?> uit de inkoop <?= $unassigned === 1 ? 'staat' : 'staan' ?> nog niet op een project.</span>
    <a href="<?= site_url('inkoop') ?>" class="btn btn-sm btn-warning text-nowrap">Koppelen</a>
</div>
<?php endif ?>

<div class="d-flex gap-1 flex-wrap mb-3">
    <?php foreach ($filters as $k => $l) : ?>
        <a href="<?= site_url('projecten?status=' . $k) ?>" class="btn btn-sm <?= $status === $k ? 'btn-primary' : 'btn-outline-secondary' ?>"><?= esc($l) ?></a>
    <?php endforeach ?>
</div>

<div class="card"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-hover align-middle mb-0 pj-table">
    <thead><tr>
        <th>Project</th><th>Klant</th><th>Status</th>
        <th class="text-end">Opdracht</th><th class="text-end km-hide">Marge begroot</th><th class="text-end km-hide">Marge nu</th><th style="min-width:150px">Uren</th>
    </tr></thead>
    <tbody>
    <?php foreach ($projects as $p) : $c = $calc[(int) $p['id']]; [$sl, $sc] = Projects::STATUSES[$p['status']] ?? [$p['status'], 'secondary'];
        $hp = $c['plan']['hours']; $hr = $c['real']['hours']; $pct = $hp > 0 ? min(100, round($hr / $hp * 100)) : ($hr > 0 ? 100 : 0); ?>
    <tr onclick="location.href='<?= site_url('projecten/' . $p['id']) ?>'" style="cursor:pointer">
        <td><a href="<?= site_url('projecten/' . $p['id']) ?>" class="fw-semibold text-decoration-none"><?= esc($p['number']) ?></a>
            <div class="small"><?= esc($p['title']) ?></div></td>
        <td class="small"><?= esc($p['customer_name']) ?></td>
        <td><span class="badge text-bg-<?= $sc ?>"><?= esc($sl) ?></span></td>
        <td class="text-end text-nowrap"><?= $c['basis'] === 'geen' ? '<span class="text-muted">—</span>' : euro($c['plan']['revenue']) . ($c['basis'] === 'voorlopig' ? '<div class="small text-muted">voorlopig</div>' : '') ?></td>
        <td class="text-end text-nowrap km-hide"><?= $c['basis'] === 'geen' ? '—' : euro($c['plan']['margin']) ?></td>
        <td class="text-end text-nowrap km-hide <?= $c['real']['margin'] < 0 ? 'text-danger' : '' ?>"><?= $c['basis'] === 'geen' && $c['real']['cost'] == 0 ? '—' : euro($c['real']['margin']) ?></td>
        <td>
            <div class="d-flex justify-content-between small"><span><?= number_format($hr, 1, ',', '.') ?> u</span><span class="text-muted"><?= $hp > 0 ? 'van ' . number_format($hp, 1, ',', '.') : '' ?></span></div>
            <div class="progress" style="height:6px"><div class="progress-bar <?= $hp > 0 && $hr > $hp ? 'bg-danger' : '' ?>" style="width: <?= $pct ?>%"></div></div>
        </td>
    </tr>
    <?php endforeach ?>
    <?php if ($projects === []) : ?>
        <tr><td colspan="7" class="text-muted p-3">Geen projecten<?= $status === 'open' ? ' open' : '' ?>. <?= $manage ? '<a href="' . site_url('projecten/nieuw') . '">Maak er een aan</a>.' : '' ?></td></tr>
    <?php endif ?>
    </tbody>
</table>
</div></div></div>

<?php if ($manage) : ?>
<form method="post" action="<?= site_url('projecten/instellingen') ?>" class="d-flex gap-2 align-items-center mt-3 small km-hide"><?= csrf_field() ?>
    <label for="hc" class="text-muted">Standaard kostprijs per uur (wat een uur jou kost, voor de nacalculatie)</label>
    <div class="input-group input-group-sm" style="width:130px"><span class="input-group-text">€</span><input id="hc" name="hour_cost" class="form-control" value="<?= esc(number_format(Projects::hourCost(), 2, ',', ''), 'attr') ?>"></div>
    <button class="btn btn-sm btn-outline-secondary">Opslaan</button>
</form>
<?php endif ?>
