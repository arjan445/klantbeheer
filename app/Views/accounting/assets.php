<?php
/**
 * @var list<array> $rows      bezittingen + book, yearDep, mbLeads
 * @var int         $year
 * @var list<array> $unlinked  inkoopregels op een bezittingsrekening zonder bezitting
 * @var array       $kia       jaar => totaal investeringen (vanaf € 450)
 * @var array       $accounts
 * @var bool        $perYear
 */
use App\Libraries\Assets;
use App\Libraries\Ledgers;

$manage  = user_can('billing.manage');
$active  = array_filter($rows, static fn ($r) => ! $r['disposal_date']);
$gone    = array_filter($rows, static fn ($r) => (bool) $r['disposal_date']);
$sumBook = array_sum(array_column($active, 'book'));
$sumDep  = array_sum(array_column($rows, 'yearDep'));
$life    = static function (?int $m): string {
    if (! $m) {
        return '—';
    }

    return $m % 12 === 0 ? ($m / 12) . ' jaar' : aantal(round($m / 12, 1)) . ' jaar';
};
$table = static function (array $list, bool $disposed) use ($year, $life) {
    ob_start(); ?>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0 acc-table">
        <thead><tr><th>Bezitting</th><th>Aanschaf</th><th class="text-end">Waarde</th><th class="d-none d-md-table-cell">Looptijd</th><th class="text-end">Afschrijving <?= $year ?></th><th class="text-end"><?= $disposed ? 'Afgevoerd' : 'Boekwaarde nu' ?></th></tr></thead>
        <tbody>
        <?php foreach ($list as $r) : ?>
            <tr>
                <td><a href="<?= site_url('boekhouding/bezittingen/' . $r['id']) ?>" class="text-reset fw-semibold"><?= esc($r['name']) ?></a>
                    <div class="small text-muted"><?= esc(Ledgers::label($r['ledger_code'])) ?><?= $r['external_id'] ? ' · uit Moneybird' . ($r['mbLeads'] ? ' (Moneybird schrijft af)' : '') : '' ?><?= ! $r['depreciate'] ? ' · wordt niet afgeschreven' : '' ?></div></td>
                <td class="text-nowrap"><?= datum($r['purchase_date']) ?></td>
                <td class="text-end text-nowrap"><?= euro($r['purchase_value']) ?></td>
                <td class="d-none d-md-table-cell text-nowrap"><?= $life($r['lifespan_months'] ? (int) $r['lifespan_months'] : null) ?><?= (float) $r['residual_value'] > 0 ? ' · rest ' . euro($r['residual_value']) : '' ?></td>
                <td class="text-end text-nowrap"><?= $r['yearDep'] ? euro($r['yearDep']) : '—' ?></td>
                <td class="text-end text-nowrap"><?= $disposed ? datum($r['disposal_date']) . '<div class="small text-muted">' . esc(Assets::REASONS[$r['disposal_reason']] ?? '') . '</div>' : '<strong>' . euro($r['book']) . '</strong>' ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php return ob_get_clean();
};
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="small text-muted">Bezittingen die je over meerdere jaren afschrijft (vanaf € 450 excl. btw). De afschrijving wordt elke <?= $perYear ? 'jaar op 31 december' : 'maand' ?> automatisch als memoriaal geboekt.</div>
    <div class="d-flex gap-2 align-items-center">
        <?= view('accounting/_year', ['year' => $year, 'base' => site_url('boekhouding/bezittingen')]) ?>
        <?php if ($manage) : ?><a href="<?= site_url('boekhouding/bezittingen/nieuw') ?>" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Bezitting</a><?php endif ?>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Boekwaarde nu</div><div class="tile-value"><?= euro($sumBook) ?></div><div class="tile-sub"><?= count($active) ?> in gebruik</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Afschrijving <?= $year ?></div><div class="tile-value"><?= euro($sumDep) ?></div><div class="tile-sub">t/m vandaag geboekt</div></div></div>
    <div class="col-12 col-lg-6"><div class="tile"><div class="tile-label">Investeringen per jaar</div>
        <div class="small mt-1"><?php if ($kia) : foreach (array_slice($kia, 0, 4, true) as $y => $t) : ?><span class="me-3"><?= $y ?>: <strong><?= euro($t) ?></strong></span><?php endforeach; else : ?><span class="text-muted">Nog geen.</span><?php endif ?></div>
        <div class="tile-sub">Voor de kleinschaligheidsinvesteringsaftrek (KIA) in je aangifte; alleen bedrijfsmiddelen vanaf € 450 tellen mee.</div></div></div>
</div>

<?php if ($unlinked) : ?>
<div class="card mb-3 border-warning"><div class="card-header bg-warning-subtle"><i class="bi bi-exclamation-triangle"></i> Investeringen zonder bezitting <span class="small text-muted fw-normal">· geboekt op een bezittingsrekening, maar nog niet in deze lijst (dus geen afschrijving)</span></div>
<ul class="list-group list-group-flush">
    <?php foreach ($unlinked as $l) : ?>
    <li class="list-group-item d-flex gap-2 align-items-center flex-wrap">
        <div class="flex-grow-1"><div class="fw-semibold"><?= esc($l['description'] ?: '(geen omschrijving)') ?></div>
            <div class="small text-muted"><?= datum($l['doc']['date']) ?> · <?= esc($l['doc']['supplier_name'] ?: '?') ?><?= $l['doc']['reference'] ? ' ' . esc($l['doc']['reference']) : '' ?> · <?= esc(Ledgers::label($l['code'])) ?></div></div>
        <div class="text-nowrap fw-semibold"><?= euro($l['total_excl']) ?></div>
        <?php if ($manage) : ?>
        <a href="<?= site_url('boekhouding/bezittingen/nieuw?regel=' . $l['id']) ?>" class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-plus-lg"></i> Bezitting maken</a>
        <form method="post" action="<?= site_url('boekhouding/bezittingen/regel/' . $l['id'] . '/negeren') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-secondary text-nowrap" title="Hoort bij een andere bezitting of is geen bezitting">Negeren</button></form>
        <?php endif ?>
    </li>
    <?php endforeach ?>
</ul></div>
<?php endif ?>

<div class="card mb-3"><div class="card-header">In gebruik</div>
    <?= $active ? $table($active, false) : '<div class="card-body text-muted small">Nog geen bezittingen. Voeg ze toe met de knop hierboven, of importeer ze uit Moneybird (Boekhouding › Import).</div>' ?>
</div>
<?php if ($gone) : ?>
<div class="card mb-3"><div class="card-header">Afgevoerd</div><?= $table($gone, true) ?></div>
<?php endif ?>

<?php if ($manage) : ?>
<form method="post" action="<?= site_url('boekhouding/bezittingen/instellingen') ?>" class="d-flex gap-2 align-items-center small mb-4"><?= csrf_field() ?>
    <span class="text-muted">Afschrijven:</span>
    <select name="period" class="form-select form-select-sm" style="width:auto"><option value="maand" <?= $perYear ? '' : 'selected' ?>>per maand (zoals Moneybird)</option><option value="jaar" <?= $perYear ? 'selected' : '' ?>>per jaar, op 31 december</option></select>
    <button class="btn btn-sm btn-outline-secondary">Opslaan</button>
</form>
<?php endif ?>
