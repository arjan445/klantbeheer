<?php
/**
 * @var array       $project
 * @var array       $customer
 * @var ?array      $site
 * @var array       $calc     Projects::calc()
 * @var list<array> $entries  uren
 * @var list<array> $lines    inkoopregels op dit project
 * @var list<array> $costs    overige kosten
 * @var list<array> $freeQuotes offertes van de klant zonder project
 * @var list<array> $freeHours  uren van de klant zonder project
 * @var array       $invoices   [rows, total] facturen van dit project
 */
use App\Controllers\Quotes;
use App\Libraries\Projects;
use App\Libraries\Purchases;
use App\Models\TimeEntryModel;

$p      = $project;
$manage = user_can('billing.manage');
[$sl, $sc] = Projects::STATUSES[$p['status']] ?? [$p['status'], 'secondary'];
$plan = $calc['plan'];
$real = $calc['real'];
$num  = static fn (float $h) => number_format($h, 1, ',', '.');
$pct  = static fn (float $rev, float $m) => $rev > 0 ? round($m / $rev * 100) . '%' : '—';
$diff = static function (float $plan, float $real, bool $costLike) {
    $d = $real - $plan;
    if (abs($d) < 0.005) {
        return '<span class="text-muted">—</span>';
    }
    $bad = $costLike ? $d > 0 : $d < 0;

    return '<span class="' . ($bad ? 'text-danger' : 'text-success') . '">' . ($d > 0 ? '+' : '−') . euro(abs($d)) . '</span>';
};
$quoteTotals = [];
foreach ($calc['quotes'] as $q) {
    $quoteTotals[(int) $q['id']] = Quotes::totals(model(\App\Models\QuoteLineModel::class)->where('quote_id', $q['id'])->findAll());
}
$hoursPct = $plan['hours'] > 0 ? min(100, round($real['hours'] / $plan['hours'] * 100)) : 0;
?>
<?= view('templates/_statusbar', ['stages' => ['offerte' => 'Offerte', 'lopend' => 'Lopend', 'opgeleverd' => 'Opgeleverd', 'afgesloten' => 'Afgesloten'],
    'current' => $p['status'], 'bad' => ['vervallen' => 'Vervallen']]) ?>
<a href="<?= site_url('projecten') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Projecten</a>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0"><?= esc($p['number']) ?> · <?= esc($p['title']) ?> <span class="badge text-bg-<?= $sc ?> fs-6 align-middle"><?= esc($sl) ?></span></h3>
        <div class="text-muted"><a href="<?= site_url('klanten/' . $customer['id']) ?>"><?= esc($customer['name']) ?></a><?= $site ? ' · ' . esc($site['name']) : '' ?>
            <?php if ($p['start_date'] || $p['end_date']) : ?> · <?= $p['start_date'] ? datum($p['start_date']) : '…' ?> – <?= $p['end_date'] ? datum($p['end_date']) : '…' ?><?php endif ?></div>
    </div>
    <?php if ($manage) : ?>
    <div class="d-flex gap-2 flex-wrap">
        <form method="post" action="<?= site_url('projecten/' . $p['id'] . '/status') ?>"><?= csrf_field() ?>
            <select name="status" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Status">
                <?php foreach (Projects::STATUSES as $k => [$l]) : ?><option value="<?= $k ?>" <?= $p['status'] === $k ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?>
            </select></form>
        <a href="<?= site_url('projecten/' . $p['id'] . '/bewerken') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i> Bewerken</a>
    </div>
    <?php endif ?>
</div>

<?php // ---- Nacalculatie ---- ?>
<div class="row g-3 mb-3 km-hide">
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Opdracht</div><div class="tile-value"><?= euro($plan['revenue']) ?></div>
        <div class="tile-sub"><?= match ($calc['basis']) { 'geaccepteerd' => count($calc['used']) . ' geaccepteerde offerte' . (count($calc['used']) === 1 ? '' : 's'), 'voorlopig' => 'voorlopig: ' . count($calc['used']) . ' offerte' . (count($calc['used']) === 1 ? '' : 's') . ', nog niets geaccepteerd', default => 'nog geen offerte' } ?><?= abs($calc['invoiced'] ?? 0) > 0.004 ? '<br>gefactureerd ' . euro($calc['invoiced']) : '' ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Marge begroot</div><div class="tile-value"><?= euro($plan['margin']) ?></div><div class="tile-sub"><?= $pct($plan['revenue'], $plan['margin']) ?> van de opdracht</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile <?= $real['margin'] < $plan['margin'] - 0.005 ? ($real['margin'] < 0 ? 'tile-bad' : 'tile-warnc') : 'tile-good' ?>"><div class="tile-label">Marge werkelijk</div><div class="tile-value"><?= euro($real['margin']) ?></div><div class="tile-sub"><?= $pct($real['revenue'], $real['margin']) ?> · <?= $diff($plan['margin'], $real['margin'], false) ?> t.o.v. begroot</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Uren</div><div class="tile-value"><?= $num($real['hours']) ?><span class="fs-6 text-muted"> / <?= $num($plan['hours']) ?></span></div>
        <div class="progress mt-1" style="height:6px"><div class="progress-bar <?= $plan['hours'] > 0 && $real['hours'] > $plan['hours'] ? 'bg-danger' : '' ?>" style="width: <?= $plan['hours'] > 0 ? $hoursPct : ($real['hours'] > 0 ? 100 : 0) ?>%"></div></div>
        <div class="tile-sub"><?= $real['perHour'] !== null ? 'leverde ' . euro($real['perHour']) . ' per uur op' : 'nog geen uren' ?></div></div></div>
</div>

<div class="card mb-3 dash-card km-hide">
    <div class="card-header d-flex justify-content-between"><span>Nacalculatie</span><span class="small text-muted fw-normal">kostprijs per uur <?= euro($calc['hourCost']) ?></span></div>
    <div class="card-body p-0"><div class="table-responsive">
    <table class="table align-middle mb-0 nc-table">
        <thead><tr><th></th><th class="text-end">Begroot</th><th class="text-end">Werkelijk</th><th class="text-end">Verschil</th></tr></thead>
        <tbody>
            <tr><th>Opbrengst <span class="small text-muted fw-normal"><?= ($calc['revenueFrom'] ?? '') === 'factuur' ? '(werkelijk = gefactureerd)' : '' ?></span></th><td class="text-end"><?= euro($plan['revenue']) ?></td><td class="text-end"><?= euro($real['revenue']) ?></td><td class="text-end"><?= $diff($plan['revenue'], $real['revenue'], false) ?></td></tr>
            <tr><td>Materiaal</td><td class="text-end"><?= euro($plan['material']) ?></td><td class="text-end"><?= euro($real['material']) ?></td><td class="text-end"><?= $diff($plan['material'], $real['material'], true) ?></td></tr>
            <tr><td>Arbeid <span class="small text-muted">(<?= $num($plan['hours']) ?> → <?= $num($real['hours']) ?> uur)</span></td><td class="text-end"><?= euro($plan['laborCost']) ?></td><td class="text-end"><?= euro($real['laborCost']) ?></td><td class="text-end"><?= $diff($plan['laborCost'], $real['laborCost'], true) ?></td></tr>
            <tr><td>Overige kosten</td><td class="text-end"><?= euro($plan['other']) ?></td><td class="text-end"><?= euro($real['other']) ?></td><td class="text-end"><?= $diff($plan['other'], $real['other'], true) ?></td></tr>
            <tr class="nc-total"><th>Marge</th><th class="text-end"><?= euro($plan['margin']) ?> <span class="small text-muted fw-normal"><?= $pct($plan['revenue'], $plan['margin']) ?></span></th><th class="text-end <?= $real['margin'] < 0 ? 'text-danger' : '' ?>"><?= euro($real['margin']) ?> <span class="small text-muted fw-normal"><?= $pct($real['revenue'], $real['margin']) ?></span></th><th class="text-end"><?= $diff($plan['margin'], $real['margin'], false) ?></th></tr>
            <tr><td>Opbrengst per uur <span class="small text-muted">(na materiaal en overige kosten)</span></td><td class="text-end"><?= $plan['perHour'] !== null ? euro($plan['perHour']) : '—' ?></td><td class="text-end"><?= $real['perHour'] !== null ? euro($real['perHour']) : '—' ?></td><td class="text-end"><?= $plan['perHour'] !== null && $real['perHour'] !== null ? $diff($plan['perHour'], $real['perHour'], false) : '' ?></td></tr>
        </tbody>
    </table>
    </div></div>
    <?php if ($calc['basis'] !== 'geaccepteerd') : ?><div class="card-footer small text-muted"><?= $calc['basis'] === 'voorlopig' ? 'Begroot is voorlopig alle offertes samen (behalve afgewezen); zet offertes op "Geaccepteerd" voor de echte opdracht.' : 'Nog geen offerte in dit project: maak er een aan om te kunnen vergelijken.' ?> Opbrengst = wat er in de offertes staat.</div><?php endif ?>
</div>

<?php // ---- Tabbladen ---- ?>
<ul class="nav nav-tabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#offertes">Offertes &amp; calculaties <span class="badge text-bg-light"><?= count($calc['quotes']) ?></span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#uren">Uren <span class="badge text-bg-light"><?= $num($real['hours']) ?></span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#inkoop">Inkoop <span class="badge text-bg-light"><?= count($lines) ?></span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#kosten">Overige kosten <span class="badge text-bg-light"><?= count($costs) ?></span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#facturen">Facturen <span class="badge text-bg-light"><?= count($invoices['rows']) ?></span></button></li>
</ul>
<div class="tab-content card border-top-0 rounded-top-0 mb-4"><div class="card-body">

<div class="tab-pane fade show active" id="offertes">
    <?php if ($manage) : ?>
    <div class="d-flex gap-2 mb-3 flex-wrap">
        <a href="<?= site_url('offertes/nieuw?project=' . $p['id']) ?>" class="btn btn-sm btn-primary"><i class="bi bi-file-earmark-plus"></i> Nieuwe offerte</a>
        <a href="<?= site_url('offertes/nieuw?project=' . $p['id'] . '&soort=calculatie') ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-calculator"></i> Nieuwe calculatie</a>
        <?php if ($freeQuotes) : ?><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#link-quotes"><i class="bi bi-link-45deg"></i> Bestaande koppelen <span class="badge text-bg-light"><?= count($freeQuotes) ?></span></button><?php endif ?>
    </div>
    <?php if ($freeQuotes) : ?>
    <form method="post" action="<?= site_url('projecten/' . $p['id'] . '/offertes') ?>" class="collapse link-box mb-3" id="link-quotes"><?= csrf_field() ?>
        <div class="small text-muted mb-2">Offertes en calculaties van <?= esc($customer['name']) ?> die nog in geen project zitten:</div>
        <?php foreach ($freeQuotes as $q) : $isCalc = ($q['kind'] ?? 'offerte') === 'calculatie'; [$ql, $qc] = Quotes::STATUSES[$q['status']] ?? [$q['status'], 'secondary']; ?>
        <label class="link-row"><input type="checkbox" class="form-check-input" name="quote[]" value="<?= (int) $q['id'] ?>">
            <span class="text-muted">#<?= (int) $q['id'] ?></span> <span class="flex-grow-1"><?= esc($q['title']) ?></span>
            <span class="small text-muted text-nowrap"><?= datum($q['created_at']) ?></span>
            <?= $isCalc ? '<span class="badge text-bg-warning">calculatie</span>' : '<span class="badge text-bg-' . $qc . '">' . esc($ql) . '</span>' ?></label>
        <?php endforeach ?>
        <button class="btn btn-sm btn-primary mt-2">Koppelen aan <?= esc($p['number']) ?></button>
    </form>
    <?php endif ?>
    <?php endif ?>
    <?php if ($calc['quotes'] === []) : ?>
        <div class="text-muted small">Nog geen offertes of calculaties. Een calculatie is intern rekenwerk; een offerte gaat naar de klant. Meerwerk = een extra offerte.</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>#</th><th>Omschrijving</th><th>Soort</th><th class="text-end">Totaal</th><th class="text-end km-hide">Marge</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($calc['quotes'] as $q) : $t = $quoteTotals[(int) $q['id']]; $isCalc = ($q['kind'] ?? 'offerte') === 'calculatie'; [$ql, $qc] = Quotes::STATUSES[$q['status']] ?? [$q['status'], 'secondary']; ?>
        <tr class="<?= in_array((int) $q['id'], $calc['used'], true) ? 'table-success' : '' ?>">
            <td><a href="<?= site_url('offertes/' . $q['id']) ?>"><?= (int) $q['id'] ?></a></td>
            <td><a href="<?= site_url('offertes/' . $q['id']) ?>" class="text-reset"><?= esc($q['title']) ?></a></td>
            <td><?= $isCalc ? '<span class="badge text-bg-warning">calculatie</span>' : '<span class="badge text-bg-' . $qc . '">' . esc($ql) . '</span>' ?></td>
            <td class="text-end text-nowrap"><?= euro($t['sell']) ?></td>
            <td class="text-end text-nowrap km-hide"><?= euro($t['margin']) ?><?= $t['pct'] !== null ? ' <span class="small text-muted">' . $t['pct'] . '%</span>' : '' ?></td>
            <td class="small text-muted text-nowrap text-end"><?= in_array((int) $q['id'], $calc['used'], true) ? 'telt mee' : '' ?>
                <?php if ($manage) : ?><form method="post" action="<?= site_url('projecten/' . $p['id'] . '/offertes/' . $q['id'] . '/los') ?>" class="d-inline" onsubmit="return confirm('Deze offerte loskoppelen van het project? Hij blijft bestaan onder de klant.')"><?= csrf_field() ?><button class="btn btn-sm btn-link text-muted p-0 ms-2" title="Loskoppelen van dit project"><i class="bi bi-x-lg"></i></button></form><?php endif ?></td>
        </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</div>

<div class="tab-pane fade" id="uren">
    <div class="d-flex gap-2 mb-3 flex-wrap">
        <?php if (user_can('hours.manage')) : ?><a href="<?= site_url('uren/nieuw?klant=' . $customer['id'] . ($p['site_id'] ? '&locatie=' . $p['site_id'] : '') . '&project=' . $p['id']) ?>" class="btn btn-sm btn-primary"><i class="bi bi-clock"></i> Uren boeken</a><?php endif ?>
        <?php if ($manage && $freeHours) : ?><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#link-hours"><i class="bi bi-link-45deg"></i> Bestaande uren koppelen <span class="badge text-bg-light"><?= count($freeHours) ?></span></button><?php endif ?>
    </div>
    <?php if ($manage && $freeHours) : $from = $p['start_date'] ?: null; ?>
    <form method="post" action="<?= site_url('projecten/' . $p['id'] . '/uren') ?>" class="collapse link-box mb-3" id="link-hours"><?= csrf_field() ?>
        <div class="d-flex justify-content-between flex-wrap gap-2 mb-2 small">
            <span class="text-muted">Uren van <?= esc($customer['name']) ?> zonder project:</span>
            <span><?php if ($from) : ?><a href="#" data-sel-from="<?= esc($from, 'attr') ?>">Alles vanaf <?= datum($from) ?></a> · <?php endif ?><a href="#" data-sel-all>Alles</a> · <a href="#" data-sel-none>Niets</a></span>
        </div>
        <?php foreach ($freeHours as $e) : ?>
        <label class="link-row"><input type="checkbox" class="form-check-input" name="entry[]" value="<?= (int) $e['id'] ?>" data-date="<?= esc($e['date'], 'attr') ?>">
            <span class="text-nowrap"><?= datum($e['date']) ?></span>
            <span class="flex-grow-1 small"><?= esc($e['description']) ?><?= $e['site_name'] ? ' <span class="text-muted">· ' . esc($e['site_name']) . '</span>' : '' ?></span>
            <span class="text-nowrap"><?= $num(TimeEntryModel::minutes($e) / 60) ?> u</span></label>
        <?php endforeach ?>
        <button class="btn btn-sm btn-primary mt-2">Koppelen aan <?= esc($p['number']) ?></button>
    </form>
    <?php endif ?>
    <?php if ($entries === []) : ?>
        <div class="text-muted small">Nog geen uren op dit project. Kies het project bij het boeken van uren.</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Datum</th><th>Tijd</th><th>Omschrijving</th><th class="text-end">Uren</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($entries as $e) : $m = TimeEntryModel::minutes($e); ?>
        <tr><td class="text-nowrap"><a href="<?= site_url('uren/' . $e['id']) ?>"><?= datum($e['date']) ?></a></td><td class="small text-nowrap"><?= substr($e['start_time'], 0, 5) ?>–<?= substr($e['end_time'], 0, 5) ?></td><td class="small"><?= esc($e['description']) ?></td><td class="text-end"><?= $num($m / 60) ?></td>
            <td class="text-end" style="width:1%"><?php if ($manage) : ?><form method="post" action="<?= site_url('projecten/' . $p['id'] . '/uren/' . $e['id'] . '/los') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-link text-muted p-0" title="Loskoppelen van dit project"><i class="bi bi-x-lg"></i></button></form><?php endif ?></td></tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</div>

<div class="tab-pane fade" id="inkoop">
    <a href="<?= site_url('inkoop') ?>" class="btn btn-sm btn-outline-primary mb-3"><i class="bi bi-box-seam"></i> Materiaal uit de inkoop koppelen</a>
    <?php if ($lines === []) : ?>
        <div class="text-muted small">Nog geen inkoop op dit project. Materiaalregels uit inkoopfacturen boek je bij <a href="<?= site_url('inkoop') ?>">Inkoop</a> op een project.</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Datum</th><th>Leverancier</th><th>Omschrijving</th><th>Soort</th><th class="text-end">Bedrag</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($lines as $l) : ?>
        <tr><td class="text-nowrap small"><?= $l['date'] ? datum($l['date']) : '' ?></td>
            <td class="small"><?= esc($l['supplier_name']) ?><?php if ($l['source'] === 'moneybird' && $mb->configured()) : ?> <a href="<?= esc($mb->purchaseUrl($l['doc_kind'], $l['doc_ext']), 'attr') ?>" target="_blank" rel="noopener" title="Openen in Moneybird"><i class="bi bi-box-arrow-up-right"></i></a><?php endif ?></td>
            <td class="small"><?= esc($l['description']) ?><?php if (isset($l['split_amount'])) : ?> <span class="badge text-bg-light" title="Deel van een regel van <?= esc(euro($l['line_total']), 'attr') ?>"><i class="bi bi-diagram-2"></i> <?= $l['split_qty'] !== null ? esc(rtrim(rtrim((string) $l['split_qty'], '0'), '.')) . ' van ' . esc(rtrim(rtrim((string) $l['quantity'], '0'), '.')) : 'deel' ?></span><?php if ($manage) : ?> <a href="<?= site_url('inkoop/regel/' . $l['id'] . '/verdelen?terug=' . urlencode(site_url('projecten/' . $p['id'] . '#inkoop'))) ?>" class="small">wijzigen</a><?php endif ?><?php endif ?></td>
            <td class="small text-muted"><?= esc(Purchases::KINDS[Purchases::kindOf($l['ledger_id'], $l['ledger_name'])] ?? '') ?></td>
            <td class="text-end text-nowrap"><?= euro($l['total_excl']) ?></td>
            <td class="text-end"><?php if ($manage) : ?><form method="post" action="<?= site_url('projecten/' . $p['id'] . '/inkoop/' . $l['id'] . '/los') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-link text-muted p-0" title="Loskoppelen van dit project"><i class="bi bi-x-lg"></i></button></form><?php endif ?></td></tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</div>

<div class="tab-pane fade" id="facturen">
    <?php if ($manage && \App\Libraries\Invoices::ready()) : ?>
    <div class="d-flex gap-2 mb-3 flex-wrap">
        <a href="<?= site_url('facturen/nieuw?klant=' . $customer['id'] . '&project=' . $p['id']) ?>" class="btn btn-sm btn-primary"><i class="bi bi-receipt"></i> Nieuwe factuur</a>
        <a href="<?= site_url('facturen/uren') ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-clock"></i> Uren factureren</a>
        <span class="small text-muted align-self-center">Factuur van een offerte (volledig of termijn): via de knop op de offerte.</span>
    </div>
    <?php endif ?>
    <?php if ($invoices['rows'] === []) : ?>
        <div class="text-muted small">Nog geen facturen op dit project.</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Nummer</th><th>Datum</th><th>Omschrijving</th><th class="text-end">Excl. btw</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($invoices['rows'] as $i) : [$il, $ic] = \App\Libraries\Invoices::STATUSES[$i['status']] ?? [$i['status'], 'secondary']; ?>
        <tr><td><a href="<?= site_url('facturen/' . $i['id']) ?>"><?= $i['number'] ? esc($i['number']) : 'concept' ?></a></td><td class="small"><?= $i['invoice_date'] ? datum($i['invoice_date']) : '' ?></td>
            <td class="small"><?= esc($i['title']) ?></td><td class="text-end"><?= euro($i['total_excl']) ?></td><td><span class="badge text-bg-<?= $ic ?>"><?= esc($il) ?></span></td></tr>
        <?php endforeach ?>
        </tbody>
        <tfoot><tr><th colspan="3">Gefactureerd (definitief)</th><th class="text-end"><?= euro($invoices['total']) ?></th><th class="small text-muted fw-normal">van <?= euro($plan['revenue']) ?></th></tr></tfoot>
    </table></div>
    <?php endif ?>
</div>

<div class="tab-pane fade" id="kosten">
    <?php if ($manage) : ?>
    <form method="post" action="<?= site_url('projecten/' . $p['id'] . '/kosten') ?>" class="row g-2 mb-3"><?= csrf_field() ?>
        <div class="col-6 col-md-2"><input type="date" name="date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required aria-label="Datum"></div>
        <div class="col-6 col-md-2"><select name="category" class="form-select form-select-sm" aria-label="Soort"><?php foreach (Projects::COST_CATEGORIES as $k => $l) : ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach ?></select></div>
        <div class="col-12 col-md-5"><input name="description" class="form-control form-control-sm" placeholder="Omschrijving, bijv. hoogwerker huur" required aria-label="Omschrijving"></div>
        <div class="col-8 col-md-2"><div class="input-group input-group-sm"><span class="input-group-text">€</span><input name="amount" class="form-control" inputmode="decimal" placeholder="excl. btw" required aria-label="Bedrag"></div></div>
        <div class="col-4 col-md-1"><button class="btn btn-sm btn-primary w-100">Toevoegen</button></div>
    </form>
    <?php endif ?>
    <?php if ($costs === []) : ?>
        <div class="text-muted small">Kosten die niet uit een inkoopfactuur komen: onderaanneming, huur van materieel, parkeren …</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Datum</th><th>Soort</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($costs as $c) : ?>
        <tr><td class="small text-nowrap"><?= datum($c['date']) ?></td><td class="small"><?= esc(Projects::COST_CATEGORIES[$c['category']] ?? $c['category']) ?></td><td class="small"><?= esc($c['description']) ?></td><td class="text-end"><?= euro($c['amount']) ?></td>
            <td class="text-end"><?php if ($manage) : ?><form method="post" action="<?= site_url('projecten/' . $p['id'] . '/kosten/' . $c['id'] . '/verwijderen') ?>" onsubmit="return confirm('Deze kosten verwijderen?')"><?= csrf_field() ?><button class="btn btn-sm btn-link text-muted p-0" title="Verwijderen"><i class="bi bi-trash"></i></button></form><?php endif ?></td></tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</div>

</div></div>

<?php if ($p['notes']) : ?><div class="card mb-4"><div class="card-body small"><div class="fw-semibold mb-1">Notities</div><?= nl2br(esc($p['notes'])) ?></div></div><?php endif ?>

<script>
(() => {
    const want = location.hash;
    const btn = want && document.querySelector('[data-bs-target="' + CSS.escape(want) + '"]');
    if (btn && window.bootstrap) bootstrap.Tab.getOrCreateInstance(btn).show();
    document.addEventListener('click', e => {
        const a = e.target.closest('[data-sel-from],[data-sel-all],[data-sel-none]');
        if (!a) return;
        e.preventDefault();
        a.closest('form').querySelectorAll('input[name="entry[]"]').forEach(cb => {
            cb.checked = a.dataset.selFrom !== undefined ? cb.dataset.date >= a.dataset.selFrom : a.dataset.selAll !== undefined;
        });
    });
    document.querySelectorAll('[data-bs-toggle="tab"]').forEach(b => b.addEventListener('shown.bs.tab', () => history.replaceState(null, '', b.dataset.bsTarget)));
})();
</script>
