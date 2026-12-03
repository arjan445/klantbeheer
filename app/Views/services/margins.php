<?php
/**
 * @var list<array> $services
 * @var array       $yearly  dienst-ID => jaar => [revenue, purchase, lines, estimated, missing]
 * @var list<int>   $years
 * @var array       $now     dienst-ID => [revenue, purchase, subs] (per jaar, prijzen van nu)
 */
$pct   = static fn (float $rev, float $m) => $rev > 0 ? round($m / $rev * 100) : null;
$tot   = array_fill_keys($years, ['revenue' => 0.0, 'purchase' => 0.0, 'estimated' => 0]);
$totNow = ['revenue' => 0.0, 'purchase' => 0.0];
$cell  = static function (?array $c) use ($pct) {
    if ($c === null || $c['lines'] === 0) {
        return '<span class="text-muted">—</span>';
    }
    $m = $c['revenue'] - $c['purchase'];
    $p = $pct($c['revenue'], $m);

    return '<div class="mg-m ' . ($m < 0 ? 'text-danger' : '') . '">' . euro($m) . ($c['estimated'] ? '<sup title="Inkoop (deels) geschat: van vóór de prijsgeschiedenis">*</sup>' : '') . '</div>'
        . '<div class="mg-sub">' . ($p !== null ? $p . '% van ' : '') . euro($c['revenue']) . '</div>';
};
$trend = static function (?array $a, ?array $b) use ($pct) {
    if (! $a || ! $b || ! $a['revenue'] || ! $b['revenue']) {
        return '';
    }
    $d = $pct($b['revenue'], $b['revenue'] - $b['purchase']) - $pct($a['revenue'], $a['revenue'] - $a['purchase']);
    if (abs($d) < 1) {
        return '';
    }

    return ' <span class="mg-trend ' . ($d > 0 ? 'up' : 'down') . '" title="Marge ' . ($d > 0 ? '+' : '') . $d . ' procentpunt t.o.v. het jaar ervoor"><i class="bi bi-arrow-' . ($d > 0 ? 'up' : 'down') . '-right"></i>' . abs($d) . ' pt</span>';
};
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <a href="<?= site_url('diensten') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Diensten</a>
        <h3 class="mb-0">Marge per jaar</h3>
        <div class="text-muted small">Per dienst wat er gefactureerd is (factuurdatum), met de inkoop van dat moment. Klik een dienst voor het prijsverloop.</div>
    </div>
</div>

<div class="card km-hide"><div class="card-body p-0"><div class="table-responsive">
<table class="table align-middle mb-0 mg-table">
    <thead><tr>
        <th>Dienst</th>
        <?php foreach ($years as $y) : ?><th class="text-end"><?= $y ?><?= $y === (int) date('Y') ? ' <span class="fw-normal text-muted small">t/m nu</span>' : '' ?></th><?php endforeach ?>
        <th class="text-end mg-now">Nu <span class="fw-normal text-muted small">per jaar</span></th>
    </tr></thead>
    <tbody>
    <?php foreach ($services as $s) : $sid = (int) $s['id']; $prev = null; ?>
    <tr class="<?= $s['active'] ? '' : 'opacity-75' ?>">
        <td><a href="<?= site_url('diensten/' . $sid . '/marge') ?>" class="fw-semibold"><?= esc($s['name']) ?></a>
            <div class="small text-muted"><?= esc(service_type_label($s['type'])) ?><?= $s['active'] ? '' : ' · niet meer actief' ?></div></td>
        <?php foreach ($years as $y) : $c = $yearly[$sid][$y] ?? null;
            if ($c) { $tot[$y]['revenue'] += $c['revenue']; $tot[$y]['purchase'] += $c['purchase']; $tot[$y]['estimated'] += $c['estimated']; } ?>
            <td class="text-end"><?= $cell($c) ?><?= $trend($prev, $c) ?></td>
        <?php $prev = $c; endforeach ?>
        <?php $n = $now[$sid] ?? null; if ($n) { $totNow['revenue'] += $n['revenue']; $totNow['purchase'] += $n['purchase']; } ?>
        <td class="text-end mg-now"><?= $n ? $cell(['revenue' => $n['revenue'], 'purchase' => $n['purchase'], 'lines' => 1, 'estimated' => 0]) : '<span class="text-muted">—</span>' ?></td>
    </tr>
    <?php endforeach ?>
    </tbody>
    <tfoot><tr>
        <th>Totaal</th>
        <?php foreach ($years as $y) : $t = $tot[$y]; ?>
            <th class="text-end"><?= $cell($t['revenue'] > 0 ? $t + ['lines' => 1] : null) ?></th>
        <?php endforeach ?>
        <th class="text-end mg-now"><?= $cell($totNow['revenue'] > 0 ? $totNow + ['lines' => 1, 'estimated' => 0] : null) ?></th>
    </tr></tfoot>
</table>
</div></div></div>
<div class="form-text mt-2">* Inkoop (deels) geschat: deze regels zijn gefactureerd vóór de prijsgeschiedenis bestond en hebben de inkoopprijs van nu gekregen. Op de pagina van een dienst kun je per jaar de juiste inkoop invullen. “Nu” is wat de actieve abonnementen per jaar opleveren met de prijzen van vandaag.</div>
