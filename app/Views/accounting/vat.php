<?php
/**
 * @var int         $year
 * @var list<array> $quarters  [q, from, to, return, filed]
 * @var int         $sel
 * @var ?array      $last      laatst vastgelegde aangifte
 * @var float       $balance1590
 * @var ?string     $locked
 */
use App\Libraries\Journal;

$manage = user_can('billing.manage');
$labels = [
    '1a' => 'Leveringen/diensten belast met hoog tarief',
    '1b' => 'Leveringen/diensten belast met laag tarief',
    '1c' => 'Leveringen/diensten belast met overige tarieven, behalve 0%',
    '1d' => 'Privégebruik',
    '1e' => 'Leveringen/diensten belast met 0% of niet bij u belast',
    '2a' => 'Leveringen/diensten waarbij de omzetbelasting naar u is verlegd',
    '3a' => 'Leveringen naar landen buiten de EU',
    '3b' => 'Leveringen naar of diensten in landen binnen de EU',
    '4a' => 'Leveringen/diensten uit landen buiten de EU',
    '4b' => 'Leveringen/diensten uit landen binnen de EU',
];
$e0 = static fn (float $v) => '€ ' . number_format($v, 0, ',', '.');
$q  = $quarters[$sel - 1];
$r  = $q['return'];
$nextOpen = null;
foreach ($quarters as $x) {
    if (! $x['filed'] && ($locked === null || $x['from'] > $locked)) {
        $nextOpen = $x;
        break;
    }
}
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="small text-muted">Rubrieken uit het journaal. Saldo 1590 Btw-afdracht nu: <strong><?= euro(-$balance1590) ?></strong> <?= $balance1590 < 0 ? 'te betalen' : ($balance1590 > 0 ? 'terug te krijgen' : '') ?>.</div>
    <?= view('accounting/_year', ['year' => $year, 'base' => site_url('boekhouding/btw')]) ?>
</div>

<div class="row g-3 mb-3">
<?php foreach ($quarters as $x) : $tot = $x['return']['5c']; $past = $x['to'] < date('Y-m-d'); ?>
    <div class="col-6 col-lg-3"><a href="<?= site_url('boekhouding/btw?jaar=' . $year . '&q=' . $x['q']) ?>" class="tile <?= $x['q'] === $sel ? 'tile-good' : '' ?>">
        <div class="tile-label">Q<?= $x['q'] ?> <?= $year ?></div>
        <div class="tile-value"><?= euro(abs($tot)) ?></div>
        <div class="tile-sub"><?= $tot < 0 ? 'terug' : 'te betalen' ?> · <?= $x['filed'] ? '<span class="text-success"><i class="bi bi-lock"></i> vastgelegd</span>' : ($past ? '<span class="text-warning">nog vastleggen</span>' : 'loopt nog') ?></div>
    </a></div>
<?php endforeach ?>
</div>

<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span>Aangifte <?= Journal::periodLabel($q['from'], $q['to']) ?><?= $q['filed'] ? ' <span class="badge text-bg-success">vastgelegd ' . date('d-m-Y', strtotime($q['filed']['created_at'])) . '</span>' : '' ?></span>
    <a href="<?= site_url('boekhouding/journaal?van=' . $q['from'] . '&tot=' . $q['to']) ?>" class="small">Boekingen in deze periode</a>
</div>
<div class="table-responsive"><table class="table table-sm mb-0 acc-table vat-table">
    <thead><tr><th style="width:40px"></th><th>Rubriek</th><th class="text-end">Omzet / bedrag</th><th class="text-end">Omzetbelasting</th></tr></thead>
    <tbody>
    <tr class="acc-head"><th colspan="4">1. Prestaties binnenland</th></tr>
    <?php foreach (['1a', '1b', '1c', '1d', '1e'] as $k) : ?>
        <tr><td class="fw-semibold"><?= $k ?></td><td><?= $labels[$k] ?></td><td class="text-end"><?= $e0(floor($r['boxes'][$k]['base'])) ?></td><td class="text-end"><?= $k === '1e' ? '' : $e0(floor($r['boxes'][$k]['vat'])) ?></td></tr>
    <?php endforeach ?>
    <tr class="acc-head"><th colspan="4">2. Verleggingsregelingen binnenland</th></tr>
    <tr><td class="fw-semibold">2a</td><td><?= $labels['2a'] ?></td><td class="text-end"><?= $e0(floor($r['boxes']['2a']['base'])) ?></td><td class="text-end"><?= $e0(floor($r['boxes']['2a']['vat'])) ?></td></tr>
    <tr class="acc-head"><th colspan="4">3. Prestaties naar of in het buitenland</th></tr>
    <?php foreach (['3a', '3b'] as $k) : ?><tr><td class="fw-semibold"><?= $k ?></td><td><?= $labels[$k] ?></td><td class="text-end"><?= $e0(floor($r['boxes'][$k]['base'])) ?></td><td></td></tr><?php endforeach ?>
    <tr class="acc-head"><th colspan="4">4. Prestaties vanuit het buitenland aan u verricht</th></tr>
    <?php foreach (['4a', '4b'] as $k) : ?><tr><td class="fw-semibold"><?= $k ?></td><td><?= $labels[$k] ?></td><td class="text-end"><?= $e0(floor($r['boxes'][$k]['base'])) ?></td><td class="text-end"><?= $e0(floor($r['boxes'][$k]['vat'])) ?></td></tr><?php endforeach ?>
    <tr class="acc-head"><th colspan="4">5. Voorbelasting en totaal</th></tr>
    <tr><td class="fw-semibold">5a</td><td>Verschuldigde omzetbelasting (rubrieken 1 t/m 4)</td><td></td><td class="text-end"><?= $e0($r['rounded']['5a']) ?></td></tr>
    <tr><td class="fw-semibold">5b</td><td>Voorbelasting</td><td></td><td class="text-end"><?= $e0($r['rounded']['5b']) ?></td></tr>
    <tr class="acc-total"><td class="fw-semibold">5g</td><td><strong><?= $r['rounded']['5c'] < 0 ? 'Terug te vragen' : 'Te betalen' ?></strong></td><td></td><td class="text-end"><strong><?= $e0(abs($r['rounded']['5c'])) ?></strong></td></tr>
    </tbody>
</table></div>
<?php $filedMap = json_decode((string) \App\Libraries\Setting::get('vat.filed', '{}'), true) ?: []; $fq = $filedMap[$q['from']] ?? null; ?>
<div class="card-footer bg-white small d-flex align-items-center gap-2 flex-wrap">
    <span>Ingediend bij de Belastingdienst (5g):</span>
    <form method="post" action="<?= site_url('boekhouding/btw/ingediend') ?>" class="d-flex gap-1 align-items-center"><?= csrf_field() ?><input type="hidden" name="from" value="<?= $q['from'] ?>">
        <div class="input-group input-group-sm" style="width:150px"><span class="input-group-text">€</span><input name="amount" class="form-control" inputmode="decimal" value="<?= $fq !== null ? esc(number_format($fq, 2, ',', ''), 'attr') : '' ?>" placeholder="te betalen" aria-label="Ingediend bedrag"></div>
        <button class="btn btn-sm btn-outline-secondary">Opslaan</button></form>
    <?php if ($fq !== null) : $d = round($r['rounded']['5c'] - $fq, 2); ?><span class="<?= abs($d) <= 1 ? 'text-success' : 'text-danger' ?>"><?= abs($d) <= 1 ? '<i class="bi bi-check2"></i> klopt' : 'verschil ' . euro($d) ?></span><?php endif ?>
    <span class="text-muted">(negatief = terug)</span>
</div>
<div class="card-footer bg-white small text-muted">Bedragen in hele euro's, afgerond in uw voordeel zoals bij de Belastingdienst (exact: te betalen <?= euro($r['5c']) ?>). Rubrieken 1c, 1d, 3 en 4a worden (nog) niet automatisch gevuld; corrigeer die zo nodig in de aangifte zelf.</div>
</div>

<?php if ($manage) : ?>
<div class="d-flex gap-2 flex-wrap align-items-center mb-4">
    <?php if (! $q['filed'] && $nextOpen && $nextOpen['from'] === $q['from'] && $q['to'] < date('Y-m-d')) : ?>
    <form method="post" action="<?= site_url('boekhouding/btw/vastleggen') ?>" onsubmit="return confirm('Aangifte <?= Journal::periodLabel($q['from'], $q['to']) ?> vastleggen? De btw gaat naar 1590 Btw-afdracht en alles t/m <?= datum($q['to']) ?> wordt afgesloten: facturen, inkoop en bank in die periode kunnen dan niet meer veranderen.')"><?= csrf_field() ?>
        <input type="hidden" name="from" value="<?= $q['from'] ?>"><input type="hidden" name="to" value="<?= $q['to'] ?>">
        <button class="btn btn-primary"><i class="bi bi-lock"></i> Aangifte vastleggen en periode afsluiten</button>
    </form>
    <span class="small text-muted">Doe dit nadat je de aangifte bij de Belastingdienst hebt ingediend. De betaling aan de Belastingdienst boek je bij Bank op rekening 1590.</span>
    <?php elseif (! $q['filed'] && $q['to'] >= date('Y-m-d')) : ?>
    <span class="small text-muted">Dit kwartaal loopt nog; vastleggen kan na <?= datum($q['to']) ?>.</span>
    <?php elseif (! $q['filed'] && $nextOpen) : ?>
    <span class="small text-muted">Leg eerst de aangifte over <?= Journal::periodLabel($nextOpen['from'], $nextOpen['to']) ?> vast.</span>
    <?php endif ?>
    <?php if ($q['filed'] && $last && $last['period_start'] === $q['from']) : ?>
    <form method="post" action="<?= site_url('boekhouding/btw/heropenen') ?>" onsubmit="return confirm('Deze aangifte ongedaan maken en de periode heropenen? Doe dit alleen als je een fout moet herstellen (en eventueel een suppletie indient).')"><?= csrf_field() ?>
        <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-unlock"></i> Heropenen</button>
    </form>
    <?php endif ?>
</div>
<?php endif ?>
