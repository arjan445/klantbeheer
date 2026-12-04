<?php
/**
 * Grootboekkaart.
 *
 * @var string      $code
 * @var array       $acc
 * @var string      $from
 * @var string      $to
 * @var float       $opening
 * @var list<array> $rows
 */
use App\Controllers\AccountingController;
use App\Libraries\Journal;

$isBal = in_array($acc['category'], ['activa', 'passiva'], true);
$run   = $isBal ? $opening : 0.0;
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<a href="<?= site_url('boekhouding/grootboek?van=' . $from . '&tot=' . $to) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Grootboek</a>
<div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-2">
    <h4 class="mb-0"><span class="mono"><?= esc($code) ?></span> <?= esc($acc['name']) ?></h4>
    <form method="get" class="d-flex gap-2 align-items-center small">
        <input type="date" name="van" value="<?= esc($from, 'attr') ?>" class="form-control form-control-sm" style="width:auto" aria-label="Van">
        <input type="date" name="tot" value="<?= esc($to, 'attr') ?>" class="form-control form-control-sm" style="width:auto" aria-label="Tot en met">
        <button class="btn btn-sm btn-outline-primary">Tonen</button>
    </form>
</div>
<div class="card"><div class="table-responsive"><table class="table table-sm mb-0 acc-table">
    <thead><tr><th>Datum</th><th>Dagboek</th><th>Omschrijving</th><th class="text-end">Debet</th><th class="text-end">Credit</th><th class="text-end">Saldo</th></tr></thead>
    <tbody>
    <?php if ($isBal) : ?><tr class="text-muted"><td><?= datum($from) ?></td><td></td><td>Beginsaldo</td><td></td><td></td><td class="text-end"><?= euro($opening) ?></td></tr><?php endif ?>
    <?php foreach ($rows as $r) : $a = (float) $r['amount']; $run += $a; $url = AccountingController::sourceUrl(['source' => $r['source'], 'source_id' => $r['source_id'], 'id' => $r['eid']]); ?>
    <tr><td class="text-nowrap small"><?= datum($r['date']) ?></td><td class="small text-muted"><?= esc(Journal::JOURNALS[$r['journal']] ?? $r['journal']) ?></td>
        <td class="small"><?= $url ? '<a href="' . $url . '" class="text-reset">' . esc($r['entry_desc']) . '</a>' : esc($r['entry_desc']) ?><?= $r['description'] && $r['description'] !== $r['entry_desc'] ? ' <span class="text-muted">· ' . esc($r['description']) . '</span>' : '' ?></td>
        <td class="text-end"><?= $a > 0 ? euro($a) : '' ?></td><td class="text-end"><?= $a < 0 ? euro(-$a) : '' ?></td><td class="text-end"><?= euro($run) ?></td></tr>
    <?php endforeach ?>
    <?php if ($rows === []) : ?><tr><td colspan="6" class="text-muted">Geen boekingen in deze periode.</td></tr><?php endif ?>
    </tbody>
</table></div></div>
