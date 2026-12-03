<?php
/**
 * @var list<array> $rows
 * @var string      $tab
 * @var string      $year
 * @var array       $kpi
 * @var list<string> $years
 * @var string      $qStart
 */
use App\Controllers\InvoicesController;
use App\Libraries\Invoices;

$manage = user_can('billing.manage');
$q      = (int) ceil((int) date('n') / 3);
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Facturen</h3>
        <div class="text-muted small">Eigen verkoopfacturen: doorlopend genummerd, als PDF bewaard en verstuurd vanuit klantbeheer.</div>
    </div>
    <?php if ($manage) : ?>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= site_url('facturen/uren') ?>" class="btn btn-outline-primary"><i class="bi bi-clock"></i> Uren factureren</a>
        <a href="<?= site_url('facturatie') ?>" class="btn btn-outline-primary"><i class="bi bi-arrow-repeat"></i> Abonnementen</a>
        <a href="<?= site_url('facturen/nieuw') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Nieuwe factuur</a>
    </div>
    <?php endif ?>
</div>

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><a class="tile" href="<?= site_url('facturen?tab=open') ?>"><div class="tile-label">Openstaand</div><div class="tile-value"><?= euro($kpi['open']) ?></div><div class="tile-sub">nog te ontvangen, incl. btw<?= $kpi['credit'] < -0.004 ? '<br>creditnota\'s open: ' . euro($kpi['credit']) : '' ?></div></a></div>
    <div class="col-6 col-lg-3"><a class="tile <?= $kpi['overdueN'] ? 'tile-bad' : 'tile-good' ?>" href="<?= site_url('facturen?tab=te-laat') ?>"><div class="tile-label">Te laat</div><div class="tile-value"><?= euro($kpi['overdue']) ?></div><div class="tile-sub"><?= $kpi['overdueN'] ? $kpi['overdueN'] . ' factuur' . ($kpi['overdueN'] === 1 ? '' : 'en') . ' over de vervaldatum' : 'niets te laat' ?></div></a></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Gefactureerd <?= date('Y') ?></div><div class="tile-value"><?= euro($kpi['year']) ?></div><div class="tile-sub">excl. btw, in klantbeheer</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Btw Q<?= $q ?> (verkoop)</div><div class="tile-value"><?= euro($kpi['quarterVat']) ?></div><div class="tile-sub">vanaf <?= datum($qStart) ?> · <a href="<?= site_url('facturen/export?van=' . $qStart . '&tot=' . date('Y-m-d')) ?>">export</a></div></div></div>
</div>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <ul class="nav nav-pills small">
        <?php foreach (InvoicesController::TABS as $k => $l) : ?>
        <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= site_url('facturen?tab=' . $k . ($year ? '&jaar=' . $year : '')) ?>"><?= $l ?><?= $k === 'concept' && $kpi['concepts'] ? ' <span class="badge text-bg-light">' . $kpi['concepts'] . '</span>' : '' ?></a></li>
        <?php endforeach ?>
    </ul>
    <div class="d-flex gap-2 align-items-center small">
        <?php if ($years) : ?>
        <select class="form-select form-select-sm" style="width:auto" onchange="location.href='<?= site_url('facturen?tab=' . $tab) ?>&jaar=' + this.value" aria-label="Jaar">
            <option value="">Alle jaren</option>
            <?php foreach ($years as $y) : ?><option <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach ?>
        </select>
        <?php endif ?>
        <?php if ($manage) : ?><a href="<?= site_url('facturen/instellingen') ?>" class="text-nowrap"><i class="bi bi-gear"></i> Instellingen</a><?php endif ?>
    </div>
</div>

<div class="card"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-hover align-middle mb-0 inv-table">
    <thead><tr><th>Nummer</th><th>Datum</th><th>Klant</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th class="text-end">Open</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r) : [$sl, $sc] = Invoices::STATUSES[$r['status']] ?? [$r['status'], 'secondary']; $late = Invoices::isOverdue($r); $open = Invoices::openAmount($r); ?>
    <tr onclick="location.href='<?= site_url('facturen/' . $r['id']) ?>'" style="cursor:pointer">
        <td class="text-nowrap"><a href="<?= site_url('facturen/' . $r['id']) ?>" class="fw-semibold text-decoration-none"><?= $r['number'] ? esc($r['number']) : '<span class="text-muted">concept</span>' ?></a><?= $r['kind'] === 'creditnota' ? ' <span class="badge text-bg-warning">credit</span>' : '' ?></td>
        <td class="text-nowrap small"><?= $r['invoice_date'] ? datum($r['invoice_date']) : '' ?></td>
        <td class="small"><?= esc($r['cust_name'] ?: $r['customer_name']) ?></td>
        <td class="small"><?= esc($r['title']) ?></td>
        <td class="text-end text-nowrap"><?= euro($r['total_incl']) ?></td>
        <td class="text-end text-nowrap <?= $late ? 'text-danger fw-semibold' : '' ?>"><?= $r['status'] === 'open' ? euro($open) : '' ?></td>
        <td class="text-nowrap"><span class="badge text-bg-<?= $late ? 'danger' : $sc ?>"><?= $late ? 'Te laat' : esc($sl) ?></span>
            <?php if ($r['status'] === 'open' && $r['kind'] === 'creditnota') : ?><div class="small text-muted">nog terug te betalen of te verrekenen</div><?php elseif ($r['status'] === 'open') : ?><div class="small text-muted"><?= $late ? (int) ((time() - strtotime($r['due_date'])) / 86400) . ' dagen over' : ($r['due_date'] ? 'vervalt ' . datum($r['due_date']) : '') ?><?= ! $r['sent_at'] ? ' · <span class="text-warning">niet verstuurd</span>' : ($r['reminders'] ? ' · ' . (int) $r['reminders'] . '× herinnerd' : '') ?></div><?php endif ?></td>
    </tr>
    <?php endforeach ?>
    <?php if ($rows === []) : ?><tr><td colspan="7" class="text-muted p-3">Geen facturen in deze lijst.</td></tr><?php endif ?>
    </tbody>
</table>
</div></div></div>
