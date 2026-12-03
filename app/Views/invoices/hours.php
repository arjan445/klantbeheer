<?php
/**
 * @var array  $byCustomer klant-ID => [name, entries]
 * @var string $from
 * @var float  $rate
 */
use App\Models\TimeEntryModel;

$manage = user_can('billing.manage');
$h      = static fn (float $v) => number_format($v, 2, ',', '.');
?>
<a href="<?= site_url('facturen') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Facturen</a>
<div class="d-flex justify-content-between align-items-end mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Uren factureren</h3>
        <div class="text-muted small">Factureerbare uren die nog op geen factuur staan, per klant. Uurtarief <?= euro($rate) ?>.</div>
    </div>
    <form method="get" class="d-flex gap-2 align-items-center small">
        <label for="vanaf" class="text-nowrap text-muted">Uren vanaf</label>
        <input type="date" id="vanaf" name="vanaf" value="<?= esc($from, 'attr') ?>" class="form-control form-control-sm" onchange="this.form.submit()">
    </form>
</div>
<div class="small text-muted mb-3">Uren van vóór deze datum zijn (nog) via Moneybird gefactureerd en worden niet getoond.</div>

<?php if ($byCustomer === []) : ?>
    <div class="card"><div class="card-body text-muted"><i class="bi bi-check-circle text-success"></i> Geen open factureerbare uren vanaf <?= datum($from) ?>.</div></div>
<?php endif ?>

<?php foreach ($byCustomer as $cid => $g) : $tot = 0; foreach ($g['entries'] as $e) { $tot += TimeEntryModel::minutes($e) / 60; } $projects = array_unique(array_filter(array_column($g['entries'], 'project_id'))); ?>
<form method="post" action="<?= site_url('facturen/uren') ?>" class="card mb-3"><?= csrf_field() ?>
    <input type="hidden" name="customer_id" value="<?= (int) $cid ?>">
    <?php if (count($projects) === 1) : ?><input type="hidden" name="project_id" value="<?= (int) reset($projects) ?>"><?php endif ?>
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <a href="<?= site_url('klanten/' . $cid) ?>" class="fw-semibold"><?= esc($g['name']) ?></a>
        <span><?= $h($tot) ?> uur · <?= euro($tot * $rate) ?> <span class="small text-muted">excl. btw</span></span>
    </div>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <tbody>
        <?php foreach ($g['entries'] as $e) : ?>
        <tr><td style="width:1%"><input type="checkbox" class="form-check-input" name="entry[]" value="<?= (int) $e['id'] ?>" checked aria-label="Meenemen"></td>
            <td class="text-nowrap small"><a href="<?= site_url('uren/' . $e['id']) ?>"><?= datum($e['date']) ?></a></td>
            <td class="small"><?= esc($e['description']) ?><?= $e['site_name'] ? ' <span class="text-muted">· ' . esc($e['site_name']) . '</span>' : '' ?><?= $e['project_number'] ? ' <span class="badge text-bg-light">' . esc($e['project_number']) . '</span>' : '' ?></td>
            <td class="text-end text-nowrap small"><?= $h(TimeEntryModel::minutes($e) / 60) ?> u</td></tr>
        <?php endforeach ?>
        </tbody>
    </table></div></div>
    <?php if ($manage) : ?>
    <div class="card-footer bg-white d-flex justify-content-end align-items-center gap-3 flex-wrap">
        <div class="form-check small mb-0"><input class="form-check-input" type="checkbox" name="grouped" value="1" id="g<?= (int) $cid ?>"><label class="form-check-label" for="g<?= (int) $cid ?>">Eén regel per dag</label></div>
        <button class="btn btn-sm btn-primary"><i class="bi bi-file-earmark-text"></i> Conceptfactuur maken</button>
    </div>
    <?php endif ?>
</form>
<?php endforeach ?>
