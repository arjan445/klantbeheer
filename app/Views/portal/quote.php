<?php
/**
 * Publieke offertepagina (zonder inloggen).
 *
 * @var array       $quote
 * @var list<array> $lines
 * @var array       $totals
 * @var array       $company
 * @var array       $cust
 * @var string      $token
 */
use App\Controllers\Quotes;

$q        = $quote;
$answered = in_array($q['status'], ['geaccepteerd', 'afgewezen'], true);
$expired  = ! $answered && $q['valid_until'] && $q['valid_until'] < date('Y-m-d');
$msg      = session()->getFlashdata('message');
$err      = session()->getFlashdata('error');
?><!doctype html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <title>Offerte <?= esc($q['number'] ?: '') ?> · <?= esc($company['name'] ?: 'Offerte') ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="<?= base_url('favicon.ico') ?>" sizes="any">
    <link href="<?= base_url('assets/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= base_url('assets/bootstrap-icons/bootstrap-icons.min.css') ?>" rel="stylesheet">
    <style>
        body { background: #eef0f4; color: #1d2433; }
        .pq-wrap { max-width: 860px; margin: 0 auto; padding: 1.25rem 1rem 3rem; }
        .pq-head { border-bottom: 3px solid #0b1150; }
        .pq-card { background: #fff; border-radius: .8rem; box-shadow: 0 1px 3px rgba(16, 24, 40, .06); }
        .pq-lines td { font-variant-numeric: tabular-nums; vertical-align: top; }
        .pq-total td { font-weight: 700; font-size: 1.1rem; border-top: 2px solid #0b1150; }
        .btn-navy { background: #0b1150; color: #fff; }
        .btn-navy:hover { background: #1b247a; color: #fff; }
    </style>
</head>
<body>
<div class="pq-wrap">
    <div class="pq-card mb-3">
        <div class="pq-head d-flex justify-content-between align-items-center flex-wrap gap-2 p-3">
            <img src="<?= base_url('img/logo.png') ?>" alt="<?= esc($company['name'], 'attr') ?>" style="height:44px">
            <div class="text-end small text-muted"><?= esc($company['name']) ?><br><?= esc(trim($company['phone'] . '  ' . $company['email'])) ?></div>
        </div>
        <div class="p-3 p-md-4">
            <div class="d-flex justify-content-between flex-wrap gap-2">
                <div>
                    <div class="text-muted small">Offerte <?= esc($q['number']) ?> voor <?= esc($cust['name']) ?></div>
                    <h1 class="h3 mb-1"><?= esc($q['title']) ?></h1>
                    <div class="small text-muted"><?= $q['quote_date'] ? 'Datum ' . datum($q['quote_date']) : '' ?><?= $q['valid_until'] ? ' · geldig t/m ' . datum($q['valid_until']) : '' ?></div>
                </div>
                <div><a href="<?= site_url('offerte-bekijken/' . $token . '/pdf') ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm"><i class="bi bi-file-earmark-pdf"></i> PDF</a></div>
            </div>
            <?php if ($msg) : ?><div class="alert alert-success mt-3 mb-0"><?= esc($msg) ?></div><?php endif ?>
            <?php if ($err) : ?><div class="alert alert-danger mt-3 mb-0"><?= esc($err) ?></div><?php endif ?>
            <?php if (! empty($q['intro'])) : ?><p class="mt-3 mb-0"><?= nl2br(esc($q['intro'])) ?></p><?php endif ?>
        </div>
    </div>

    <div class="pq-card mb-3 p-3 p-md-4">
        <div class="table-responsive"><table class="table pq-lines mb-0">
            <thead><tr><th>Omschrijving</th><th class="text-end d-none d-sm-table-cell">Aantal</th><th class="text-end d-none d-sm-table-cell">Prijs</th><th class="text-end">Bedrag</th></tr></thead>
            <tbody>
            <?php foreach ($lines as $l) : ?>
                <?php if ($l['type'] === 'text') : ?>
                <tr><td colspan="4" class="fw-semibold pt-3"><?= nl2br(esc($l['description'])) ?></td></tr>
                <?php else : ?>
                <tr><td><?= nl2br(esc(Quotes::describeWithPlacements($l))) ?><div class="small text-muted d-sm-none"><?= aantal($l['quantity']) ?><?= $l['type'] === 'labor' ? ' uur' : '' ?> × <?= euro($l['sell_price']) ?></div></td><td class="text-end text-nowrap d-none d-sm-table-cell"><?= aantal($l['quantity']) ?><?= $l['type'] === 'labor' ? ' uur' : '' ?></td>
                    <td class="text-end text-nowrap d-none d-sm-table-cell"><?= euro($l['sell_price']) ?></td><td class="text-end text-nowrap"><?= euro((float) $l['sell_price'] * (float) $l['quantity']) ?></td></tr>
                <?php endif ?>
            <?php endforeach ?>
            </tbody>
            <tfoot>
                <tr><td colspan="3" class="text-end text-muted d-none d-sm-table-cell">Totaal excl. btw</td><td class="text-end text-muted d-sm-none">Totaal excl. btw</td><td class="text-end text-nowrap"><?= euro($totals['sell']) ?></td></tr>
                <tr><td colspan="3" class="text-end text-muted d-none d-sm-table-cell">Btw 21%</td><td class="text-end text-muted d-sm-none">Btw 21%</td><td class="text-end text-nowrap"><?= euro($totals['vat']) ?></td></tr>
                <tr class="pq-total"><td colspan="3" class="text-end d-none d-sm-table-cell">Totaal</td><td class="text-end d-sm-none">Totaal</td><td class="text-end text-nowrap"><?= euro($totals['sell'] + $totals['vat']) ?></td></tr>
            </tfoot>
        </table></div>
    </div>

    <div class="pq-card p-3 p-md-4">
    <?php if ($q['status'] === 'geaccepteerd') : ?>
        <div class="text-success fs-5"><i class="bi bi-check-circle-fill"></i> Akkoord gegeven<?= $q['answered_by'] ? ' door ' . esc($q['answered_by']) : '' ?><?= $q['answered_at'] ? ' op ' . date('d-m-Y H:i', strtotime($q['answered_at'])) : '' ?>.</div>
        <div class="text-muted small mt-1">Dank je wel! We nemen contact met je op voor de planning.</div>
    <?php elseif ($q['status'] === 'afgewezen') : ?>
        <div class="text-muted fs-5"><i class="bi bi-x-circle"></i> Je hebt deze offerte afgewezen<?= $q['answered_at'] ? ' op ' . date('d-m-Y', strtotime($q['answered_at'])) : '' ?>.</div>
    <?php elseif ($expired) : ?>
        <div class="text-warning fs-5"><i class="bi bi-hourglass-bottom"></i> Deze offerte is verlopen.</div>
        <div class="text-muted small mt-1">Neem contact met ons op<?= $company['email'] ? ' via ' . esc($company['email']) : '' ?>, dan sturen we je een nieuwe.</div>
    <?php else : ?>
        <h2 class="h5">Akkoord?</h2>
        <form method="post" action="<?= site_url('offerte-bekijken/' . $token) ?>" class="row g-2"><?= csrf_field() ?>
            <div class="col-md-6"><label class="form-label small" for="pq-name">Je naam</label><input id="pq-name" name="name" class="form-control" value="<?= esc(old('name') ?? '', 'attr') ?>" autocomplete="name"></div>
            <div class="col-12"><label class="form-label small" for="pq-note">Opmerking <span class="text-muted">(optioneel)</span></label><textarea id="pq-note" name="note" class="form-control" rows="2"><?= esc(old('note') ?? '') ?></textarea></div>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="agree" value="1" id="pq-agree"><label class="form-check-label" for="pq-agree">Ik ga akkoord met deze offerte<?= $company['name'] ? ' van ' . esc($company['name']) : '' ?> en de algemene voorwaarden.</label></div></div>
            <div class="col-12 d-flex gap-2 flex-wrap mt-2">
                <button class="btn btn-navy btn-lg" name="answer" value="akkoord"><i class="bi bi-check2-circle"></i> Akkoord geven</button>
                <button class="btn btn-outline-secondary" name="answer" value="afwijzen" onclick="return confirm('Weet je zeker dat je deze offerte wilt afwijzen?')">Afwijzen</button>
            </div>
        </form>
    <?php endif ?>
    </div>
    <div class="text-center small text-muted mt-3"><?= esc(implode(' · ', array_filter([$company['name'], $company['kvk'] ? 'KvK ' . $company['kvk'] : '', $company['website']]))) ?></div>
</div>
</body>
</html>
