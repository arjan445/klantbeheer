<?php
/** @var int $year */
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<div class="d-flex justify-content-end mb-3"><?= view('accounting/_year', ['year' => $year, 'base' => site_url('boekhouding/export')]) ?></div>
<div class="row g-3">
    <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body">
        <h5><i class="bi bi-file-earmark-code"></i> Auditfile (XAF 3.2)</h5>
        <p class="small text-muted">Het standaardbestand voor je accountant en de Belastingdienst: bedrijf, relaties, rekeningschema, btw-codes en alle boekingen van <?= $year ?>. Accountants lezen dit in hun eigen pakket in.</p>
        <a href="<?= site_url('boekhouding/export?bestand=xaf&jaar=' . $year) ?>" class="btn btn-primary"><i class="bi bi-download"></i> auditfile <?= $year ?>.xaf</a>
    </div></div></div>
    <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body">
        <h5><i class="bi bi-filetype-csv"></i> Journaal (CSV)</h5>
        <p class="small text-muted">Alle boekingsregels van <?= $year ?> met rekening, debet, credit en btw-rubriek, om te openen in Excel.</p>
        <a href="<?= site_url('boekhouding/export?bestand=csv&jaar=' . $year) ?>" class="btn btn-outline-primary"><i class="bi bi-download"></i> journaal <?= $year ?>.csv</a>
    </div></div></div>
    <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body">
        <h5><i class="bi bi-receipt"></i> Verkoopfacturen (CSV)</h5>
        <p class="small text-muted">Facturen met omzet en btw per tarief.</p>
        <a href="<?= site_url('facturen/export?van=' . $year . '-01-01&tot=' . $year . '-12-31') ?>" class="btn btn-outline-primary"><i class="bi bi-download"></i> facturen <?= $year ?>.csv</a>
    </div></div></div>
</div>
<div class="small text-muted mt-3"><i class="bi bi-archive"></i> Bewaarplicht: facturen (PDF), inkoopbestanden en het journaal blijven 7 jaar in klantbeheer staan; maak daarnaast een back-up van de database en de map <code>writable</code> (facturen en inkoop).</div>
