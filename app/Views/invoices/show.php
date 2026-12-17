<?php
/**
 * Definitieve factuur of creditnota.
 *
 * @var array       $invoice
 * @var array       $customer
 * @var list<array> $items
 * @var ?array      $project
 * @var list<array> $payments
 * @var list<array> $credits   creditnota's op deze factuur
 * @var ?array      $original  bij een creditnota
 * @var list<array> $log
 */
use App\Libraries\Invoices;

$inv      = $invoice;
$isCredit = $inv['kind'] === 'creditnota';
$manage   = user_can('billing.manage');
$open     = Invoices::openAmount($inv);
$late     = Invoices::isOverdue($inv);
[$sl, $sc] = Invoices::STATUSES[$inv['status']] ?? [$inv['status'], 'secondary'];
$t = Invoices::totals($items);
$cost = 0.0; $costKnown = 0.0;
foreach ($items as $i) {
    if ($i['quantity'] !== null && $i['cost_price'] !== null) {
        $cost += (float) $i['cost_price'] * (float) $i['quantity'];
        $costKnown += (float) $i['total_excl'];
    }
}
?>
<?= view('templates/_statusbar', ['stages' => ['concept' => 'Concept', 'open' => $isCredit ? 'Definitief' : ($late ? 'Te laat' : 'Open'), 'betaald' => $isCredit ? 'Verrekend' : 'Betaald'],
    'current' => $inv['status'], 'bad' => ['oninbaar' => 'Oninbaar'], 'danger' => $late]) ?>
<a href="<?= site_url($project ? 'projecten/' . $project['id'] : 'facturen') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> <?= $project ? 'Project ' . esc($project['number']) : 'Facturen' ?></a>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0"><?= $isCredit ? 'Creditnota' : 'Factuur' ?> <?= esc($inv['number']) ?>
            <span class="badge text-bg-<?= $late ? 'danger' : $sc ?> fs-6 align-middle"><?= $late ? 'Te laat' : esc($sl) ?></span></h3>
        <div class="text-muted"><a href="<?= site_url('klanten/' . $inv['customer_id']) ?>"><?= esc($inv['cust_name']) ?></a> · <?= datum($inv['invoice_date']) ?>
            <?php if ($project) : ?>· <a href="<?= site_url('projecten/' . $project['id']) ?>"><i class="bi bi-kanban"></i> <?= esc($project['number']) ?></a><?php endif ?>
            <?php if ($inv['quote_id']) : ?>· <a href="<?= site_url('offertes/' . $inv['quote_id']) ?>">offerte #<?= (int) $inv['quote_id'] ?></a><?php endif ?>
            <?php if ($original) : ?>· crediteert <a href="<?= site_url('facturen/' . $original['id']) ?>"><?= esc($original['number']) ?></a><?php endif ?></div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= site_url('facturen/' . $inv['id'] . '/pdf?download=1') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download"></i> PDF</a>
        <?php if ($manage) : ?>
            <?php $mbExt = $inv['external_id'] && str_starts_with((string) $inv['external_id'], 'mb:') ? substr((string) $inv['external_id'], 3) : null; ?>
            <?php if ($mbExt) : ?>
            <a href="<?= esc((new \App\Libraries\Moneybird())->invoiceUrl($mbExt), 'attr') ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right"></i> In Moneybird</a>
            <?php else : ?>
            <a href="<?= site_url('facturen/' . $inv['id'] . '/versturen') ?>" class="btn btn-sm <?= $inv['sent_at'] ? 'btn-outline-primary' : 'btn-primary' ?>"><i class="bi bi-send"></i> <?= $inv['sent_at'] ? 'Opnieuw versturen' : 'Versturen' ?></a>
            <?php if (! $isCredit && $inv['status'] === 'open' && $inv['sent_at']) : ?><a href="<?= site_url('facturen/' . $inv['id'] . '/versturen?herinnering=1') ?>" class="btn btn-sm <?= $late ? 'btn-warning' : 'btn-outline-warning' ?>"><i class="bi bi-bell"></i> Herinnering</a><?php endif ?>
            <?php endif ?>
            <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-label="Meer"><i class="bi bi-three-dots"></i></button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <?php if (! $mbExt && \App\Libraries\MoneybirdShadow::enabled()) : ?>
                    <li><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/naar-moneybird') ?>" onsubmit="return confirm('Naar Moneybird en door Moneybird laten mailen? De factuur krijgt het nummer van Moneybird.')"><?= csrf_field() ?><input type="hidden" name="delivery" value="Email"><button class="dropdown-item"><i class="bi bi-send"></i> Naar Moneybird en laten mailen</button></form></li>
                    <li><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/naar-moneybird') ?>" onsubmit="return confirm('Naar Moneybird zonder te mailen (als verstuurd)? De factuur krijgt het nummer van Moneybird.')"><?= csrf_field() ?><input type="hidden" name="delivery" value="Manual"><button class="dropdown-item"><i class="bi bi-cloud-upload"></i> Naar Moneybird, niet mailen</button></form></li>
                    <li><hr class="dropdown-divider"></li>
                    <?php endif ?>
                    <?php if (! $isCredit) : ?><li><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/crediteren') ?>" onsubmit="return confirm('Creditnota maken voor deze factuur?')"><?= csrf_field() ?><button class="dropdown-item"><i class="bi bi-arrow-counterclockwise"></i> Crediteren</button></form></li><?php endif ?>
                    <?php if (in_array($inv['status'], ['open', 'oninbaar'], true)) : ?><li><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/oninbaar') ?>" onsubmit="return confirm('<?= $inv['status'] === 'open' ? 'Afboeken als oninbaar?' : 'Weer op open zetten?' ?>')"><?= csrf_field() ?><button class="dropdown-item"><i class="bi bi-x-octagon"></i> <?= $inv['status'] === 'open' ? 'Afboeken als oninbaar' : 'Weer op open zetten' ?></button></form></li><?php endif ?>
                </ul>
            </div>
        <?php endif ?>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8 order-2 order-lg-1">
        <div class="card mb-3 inv-pdf-card"><iframe src="<?= site_url('facturen/' . $inv['id'] . '/pdf') ?>#toolbar=0&view=FitH" title="<?= $isCredit ? 'Creditnota' : 'Factuur' ?> als PDF" class="inv-pdf d-none d-lg-block"></iframe>
            <div class="card-footer small"><a href="<?= site_url('facturen/' . $inv['id'] . '/pdf') ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm d-block d-lg-none"><i class="bi bi-file-earmark-pdf"></i> <?= $isCredit ? 'Creditnota' : 'Factuur' ?> bekijken (PDF)</a><a href="<?= site_url('facturen/' . $inv['id'] . '/pdf') ?>" target="_blank" rel="noopener" class="d-none d-lg-inline"><i class="bi bi-box-arrow-up-right"></i> PDF in een nieuw venster openen</a></div></div>
    </div>
    <div class="col-lg-4 order-1 order-lg-2">
        <div class="card mb-3"><div class="card-body">
            <div class="d-flex justify-content-between"><span class="text-muted">Totaal</span><strong><?= euro($inv['total_incl']) ?></strong></div>
            <div class="d-flex justify-content-between small text-muted"><span>excl. btw</span><span><?= euro($inv['total_excl']) ?></span></div>
            <div class="d-flex justify-content-between small text-muted"><span>btw</span><span><?= euro($inv['total_vat']) ?></span></div>
            <?php if ($costKnown > 0) : ?><div class="d-flex justify-content-between small text-muted km-hide"><span>marge (waar kostprijs bekend)</span><span><?= euro($costKnown - $cost) ?></span></div><?php endif ?>
            <hr class="my-2">
            <div class="d-flex justify-content-between"><span class="text-muted">Betaald</span><span><?= euro($inv['paid_total']) ?></span></div>
            <div class="d-flex justify-content-between fs-5 <?= $late ? 'text-danger' : '' ?>"><span>Open</span><strong><?= euro($inv['status'] === 'oninbaar' ? 0 : $open) ?></strong></div>
            <?php if ($inv['status'] === 'open' && ! $isCredit) : ?><div class="small <?= $late ? 'text-danger' : 'text-muted' ?>">Vervaldatum <?= datum($inv['due_date']) ?><?= $late ? ' · ' . (int) ((time() - strtotime($inv['due_date'])) / 86400) . ' dagen te laat' : '' ?></div><?php endif ?>
            <div class="small text-muted mt-1"><?= $inv['sent_at'] ? 'Verstuurd ' . date('d-m-Y H:i', strtotime($inv['sent_at'])) . ' naar ' . esc($inv['sent_to']) : '<span class="text-warning"><i class="bi bi-exclamation-circle"></i> Nog niet verstuurd</span>' ?>
                <?= $inv['reminders'] ? '<br>' . (int) $inv['reminders'] . '× herinnerd, laatst ' . date('d-m-Y', strtotime($inv['reminded_at'])) : '' ?></div>
        </div></div>

        <?php if ($manage && $inv['status'] === 'open') : ?>
        <div class="card mb-3"><div class="card-header"><?= $open < 0 ? 'Terugbetaling registreren' : 'Betaling registreren' ?></div><div class="card-body">
            <form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/betaling') ?>" class="row g-2"><?= csrf_field() ?>
                <div class="col-6"><input type="date" name="date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required aria-label="Datum"></div>
                <div class="col-6"><div class="input-group input-group-sm"><span class="input-group-text">€</span><input name="amount" class="form-control" inputmode="decimal" value="<?= esc(number_format($open, 2, ',', ''), 'attr') ?>" required aria-label="Bedrag"></div></div>
                <div class="col-6"><select name="method" class="form-select form-select-sm" aria-label="Hoe"><?php foreach (['bank', 'bunq', 'contant', 'pin'] as $m) : ?><option value="<?= $m ?>"><?= Invoices::METHODS[$m] ?></option><?php endforeach ?></select></div>
                <div class="col-6"><input name="reference" class="form-control form-control-sm" placeholder="Kenmerk (optioneel)" aria-label="Kenmerk"></div>
                <div class="col-12"><button class="btn btn-sm btn-success w-100"><i class="bi bi-check2-circle"></i> <?= $open < 0 ? 'Terugbetaald' : 'Betaald' ?></button></div>
            </form>
        </div></div>
        <?php endif ?>

        <?php if ($payments) : ?>
        <div class="card mb-3"><div class="card-header">Betalingen</div><ul class="list-group list-group-flush">
            <?php foreach ($payments as $p) : ?>
            <li class="list-group-item d-flex justify-content-between align-items-center gap-2 small">
                <span><?= datum($p['date']) ?> · <?= esc(Invoices::METHODS[$p['method']] ?? $p['method']) ?><?= $p['reference'] ? ' · ' . esc($p['reference']) : '' ?></span>
                <span class="text-nowrap"><?= euro($p['amount']) ?>
                    <?php if ($manage && ! in_array($p['method'], ['creditnota', 'verrekend'], true)) : ?><form method="post" action="<?= site_url('facturen/' . $inv['id'] . '/betaling/' . $p['id'] . '/verwijderen') ?>" class="d-inline" onsubmit="return confirm('Deze betaling verwijderen?')"><?= csrf_field() ?><button class="btn btn-sm btn-link text-muted p-0 ms-1" title="Verwijderen"><i class="bi bi-x-lg"></i></button></form><?php endif ?></span>
            </li>
            <?php endforeach ?>
        </ul></div>
        <?php endif ?>

        <?php if ($credits) : ?>
        <div class="card mb-3"><div class="card-header">Creditnota's</div><ul class="list-group list-group-flush">
            <?php foreach ($credits as $c) : ?><li class="list-group-item small d-flex justify-content-between"><a href="<?= site_url('facturen/' . $c['id']) ?>"><?= $c['number'] ? esc($c['number']) : 'concept' ?></a><span><?= euro($c['total_incl']) ?></span></li><?php endforeach ?>
        </ul></div>
        <?php endif ?>

        <?php if ($log) : ?>
        <div class="card mb-3"><div class="card-header">Geschiedenis</div><ul class="list-group list-group-flush inv-log">
            <?php foreach ($log as $l) : ?><li class="list-group-item small"><span class="text-muted"><?= date('d-m-Y H:i', strtotime($l['at'])) ?></span> · <?= esc($l['what']) ?><?= ! empty($l['by']) ? ' <span class="text-muted">(' . esc($l['by']) . ')</span>' : '' ?></li><?php endforeach ?>
        </ul></div>
        <?php endif ?>
    </div>
</div>
