<?php
/**
 * Proef- en saldibalans.
 *
 * @var string $from
 * @var string $to
 * @var int    $year
 * @var array  $opening  code => [total, debit, credit] tot de begindatum
 * @var array  $period   code => [total, debit, credit] in de periode
 * @var array  $acc
 */
use App\Libraries\Ledgers;

$codes = array_unique(array_merge(array_keys($opening), array_keys($period)));
sort($codes, SORT_STRING);
$cats  = [];
foreach ($codes as $c) {
    $cat = $acc[$c]['category'] ?? 'kosten';
    $cats[in_array($cat, ['activa', 'passiva'], true) ? 'balans' : 'resultaat'][] = $c;
}
$tot = ['ob' => 0.0, 'd' => 0.0, 'c' => 0.0, 'eb' => 0.0];
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<form method="get" class="d-flex gap-2 align-items-center flex-wrap mb-3 small">
    <label>Van</label><input type="date" name="van" value="<?= esc($from, 'attr') ?>" class="form-control form-control-sm" style="width:auto">
    <label>t/m</label><input type="date" name="tot" value="<?= esc($to, 'attr') ?>" class="form-control form-control-sm" style="width:auto">
    <button class="btn btn-sm btn-outline-primary">Tonen</button>
    <span class="ms-auto text-muted">Proef- en saldibalans · klik op een rekening voor de grootboekkaart</span>
</form>

<div class="card"><div class="table-responsive"><table class="table table-sm mb-0 acc-table">
    <thead><tr><th>Rekening</th><th class="text-end">Begin</th><th class="text-end">Debet</th><th class="text-end">Credit</th><th class="text-end">Eind</th></tr></thead>
    <tbody>
    <?php foreach (['balans' => 'Balans', 'resultaat' => 'Winst & verlies'] as $k => $l) : if (empty($cats[$k])) { continue; } ?>
        <tr class="acc-head"><th colspan="5"><?= $l ?></th></tr>
        <?php foreach ($cats[$k] as $c) :
            $ob = $k === 'balans' ? ($opening[$c]['total'] ?? 0.0) : 0.0; // resultaatrekeningen beginnen elk jaar op nul (binnen de periode)
            $d = $period[$c]['debit'] ?? 0.0; $cr = $period[$c]['credit'] ?? 0.0; $eb = $ob + $d - $cr;
            if (abs($ob) < 0.005 && abs($d) < 0.005 && abs($cr) < 0.005) { continue; }
            $tot['ob'] += $ob; $tot['d'] += $d; $tot['c'] += $cr; $tot['eb'] += $eb; ?>
        <tr><td><a href="<?= site_url('boekhouding/grootboek/' . $c . '?van=' . $from . '&tot=' . $to) ?>" class="text-reset"><span class="mono"><?= esc($c) ?></span> <?= esc($acc[$c]['name'] ?? '?') ?></a></td>
            <td class="text-end"><?= abs($ob) >= 0.005 ? euro($ob) : '' ?></td><td class="text-end"><?= $d ? euro($d) : '' ?></td><td class="text-end"><?= $cr ? euro($cr) : '' ?></td>
            <td class="text-end fw-semibold"><?= euro($eb) ?> <span class="small text-muted"><?= $eb >= 0.005 ? 'D' : ($eb <= -0.005 ? 'C' : '') ?></span></td></tr>
        <?php endforeach ?>
    <?php endforeach ?>
    </tbody>
    <tfoot><tr class="acc-total"><th>Totaal</th><th class="text-end"><?= euro($tot['ob']) ?></th><th class="text-end"><?= euro($tot['d']) ?></th><th class="text-end"><?= euro($tot['c']) ?></th><th class="text-end"><?= euro($tot['eb']) ?></th></tr></tfoot>
</table></div></div>
<div class="small text-muted mt-2">Debet en credit zijn altijd gelijk; het eindtotaal hoort op nul uit te komen (op het resultaat van eerdere jaren na, zolang dat niet naar het eigen vermogen is geboekt).</div>
