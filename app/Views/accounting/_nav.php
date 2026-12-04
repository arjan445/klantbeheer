<?php
/**
 * @var string  $tab
 * @var string  $start
 * @var ?string $locked
 */
$tabs = [
    'overzicht'    => ['boekhouding', 'Overzicht'],
    'btw'          => ['boekhouding/btw', 'Btw'],
    'grootboek'    => ['boekhouding/grootboek', 'Grootboek'],
    'journaal'     => ['boekhouding/journaal', 'Journaal'],
    'openstaand'   => ['boekhouding/openstaand', 'Openstaand'],
    'bezittingen'  => ['boekhouding/bezittingen', 'Bezittingen'],
    'export'       => ['boekhouding/export', 'Export'],
    'import'       => ['boekhouding/import', 'Import'],
    'overstap'     => ['boekhouding/overstap', 'Overstap'],
    'instellingen' => ['boekhouding/instellingen', 'Instellingen'],
];
?>
<div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-2">
    <div>
        <h3 class="mb-0">Boekhouding</h3>
        <div class="small text-muted">Dubbel boekhouden vanaf <?= datum($start) ?><?= $locked ? ' · afgesloten t/m ' . datum($locked) : '' ?>. Boekingen uit facturen, inkoop en bank worden automatisch bijgewerkt.</div>
    </div>
    <?php if (user_can('billing.manage')) : ?><a href="<?= site_url('boekhouding/memoriaal/nieuw') ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-journal-plus"></i> Memoriaal</a><?php endif ?>
</div>
<ul class="nav nav-tabs mb-3 acc-tabs">
    <?php foreach ($tabs as $k => [$url, $l]) : ?><li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= site_url($url) ?>"><?= $l ?></a></li><?php endforeach ?>
</ul>
