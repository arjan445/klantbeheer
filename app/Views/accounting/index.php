<?php
/**
 * @var int    $year
 * @var string $from
 * @var string $to
 * @var array  $pl       Journal::profitLoss
 * @var array  $bs       Journal::balanceSheet
 * @var array  $acc      code => rekening
 * @var list<array> $checks [level, tekst, url]
 * @var list<array> $monthly
 */
$name = static fn ($code) => esc($code . ' ' . ($acc[$code]['name'] ?? ''));
$link = static fn ($code) => site_url('boekhouding/grootboek/' . $code . '?jaar=' . $year);
$max  = max([1, ...array_map(static fn ($m) => abs($m['omzet']), $monthly), ...array_map(static fn ($m) => abs($m['resultaat']), $monthly)]);
$mn   = ['jan', 'feb', 'mrt', 'apr', 'mei', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="small text-muted">Boekjaar <?= $year ?>, t/m <?= datum($to) ?></div>
    <?= view('accounting/_year', ['year' => $year, 'base' => site_url('boekhouding')]) ?>
</div>

<?php foreach ($checks as [$lvl, $txt, $url]) : ?>
<div class="alert alert-<?= $lvl ?> py-2 small d-flex justify-content-between gap-2 align-items-center"><span><?= esc($txt) ?></span><a href="<?= $url ?>" class="text-nowrap">Bekijken</a></div>
<?php endforeach ?>

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Omzet</div><div class="tile-value"><?= euro($pl['omzet']) ?></div><div class="tile-sub">excl. btw</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Brutomarge</div><div class="tile-value"><?= euro($pl['bruto']) ?></div><div class="tile-sub"><?= $pl['omzet'] > 0 ? round($pl['bruto'] / $pl['omzet'] * 100) . '% van de omzet' : '&nbsp;' ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Kosten</div><div class="tile-value"><?= euro($pl['kosten']) ?></div><div class="tile-sub">bedrijfskosten</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile <?= $pl['resultaat'] < 0 ? 'tile-bad' : 'tile-good' ?>"><div class="tile-label">Resultaat</div><div class="tile-value"><?= euro($pl['resultaat']) ?></div><div class="tile-sub">winst vóór belasting</div></div></div>
</div>

<?php if ($monthly) : ?>
<div class="card mb-3"><div class="card-header">Per maand</div><div class="card-body">
    <div class="acc-bars">
        <?php foreach ($monthly as $m) : ?>
        <div class="acc-bar" title="<?= esc($mn[$m['m'] - 1] . ': omzet ' . euro($m['omzet']) . ', resultaat ' . euro($m['resultaat']), 'attr') ?>">
            <div class="acc-bar-stack">
                <span class="b-omzet" style="height:<?= round(max(0, $m['omzet']) / $max * 100) ?>%"></span>
                <span class="b-res <?= $m['resultaat'] < 0 ? 'neg' : '' ?>" style="height:<?= round(abs($m['resultaat']) / $max * 100) ?>%"></span>
            </div>
            <div class="small text-muted"><?= $mn[$m['m'] - 1] ?></div>
        </div>
        <?php endforeach ?>
    </div>
    <div class="small text-muted mt-2"><span class="acc-key b-omzet"></span> omzet <span class="acc-key b-res ms-3"></span> resultaat <span class="acc-key b-res neg ms-3"></span> verlies</div>
</div></div>
<?php endif ?>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card mb-3"><div class="card-header">Winst &amp; verlies <?= $year ?></div>
        <table class="table table-sm mb-0 acc-table">
            <?php foreach (['omzet' => 'Omzet', 'inkoop' => 'Inkoop (kostprijs)', 'kosten' => 'Bedrijfskosten'] as $cat => $label) : ?>
                <tr class="acc-head"><th colspan="2"><?= $label ?></th></tr>
                <?php foreach ($pl['rows'][$cat] as $code => $v) : if (abs($v) < 0.005) { continue; } ?>
                <tr><td><a href="<?= $link($code) ?>" class="text-reset"><?= $name($code) ?></a></td><td class="text-end"><?= euro($v) ?></td></tr>
                <?php endforeach ?>
                <tr class="acc-sub"><td>Totaal <?= strtolower($label) ?></td><td class="text-end"><?= euro($pl[$cat]) ?></td></tr>
                <?php if ($cat === 'inkoop') : ?><tr class="acc-sub"><td>Brutomarge</td><td class="text-end"><?= euro($pl['bruto']) ?></td></tr><?php endif ?>
            <?php endforeach ?>
            <tr class="acc-total"><th>Resultaat</th><th class="text-end <?= $pl['resultaat'] < 0 ? 'text-danger' : '' ?>"><?= euro($pl['resultaat']) ?></th></tr>
        </table></div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-3"><div class="card-header">Balans per <?= datum($to) ?></div>
        <table class="table table-sm mb-0 acc-table">
            <tr class="acc-head"><th colspan="2">Activa</th></tr>
            <?php foreach ($bs['activa'] as $code => $v) : ?><tr><td><a href="<?= $link($code) ?>" class="text-reset"><?= $name($code) ?></a></td><td class="text-end"><?= euro($v) ?></td></tr><?php endforeach ?>
            <tr class="acc-sub"><td>Totaal activa</td><td class="text-end"><?= euro($bs['totaalActiva']) ?></td></tr>
            <tr class="acc-head"><th colspan="2">Passiva</th></tr>
            <?php foreach ($bs['passiva'] as $code => $v) : ?><tr><td><a href="<?= $link($code) ?>" class="text-reset"><?= $name($code) ?></a></td><td class="text-end"><?= euro($v) ?></td></tr><?php endforeach ?>
            <tr><td><em>Resultaat (nog niet verdeeld)</em></td><td class="text-end"><?= euro($bs['resultaat']) ?></td></tr>
            <tr class="acc-sub"><td>Totaal passiva</td><td class="text-end"><?= euro($bs['totaalPassiva']) ?></td></tr>
            <?php if (abs($bs['totaalActiva'] - $bs['totaalPassiva']) >= 0.005) : ?><tr><td colspan="2" class="text-danger small">Balans sluit niet (verschil <?= euro($bs['totaalActiva'] - $bs['totaalPassiva']) ?>).</td></tr><?php endif ?>
        </table></div>
        <div class="small text-muted">Het resultaat van eerdere jaren schuif je met een memoriaalboeking door naar het eigen vermogen (jaarafsluiting met je boekhouder).</div>
    </div>
</div>
