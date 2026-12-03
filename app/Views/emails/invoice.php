<?php
/**
 * Factuurmail en herinnering (de PDF zit als bijlage bij de mail).
 *
 * @var string $body      tekst uit de instellingen, al ingevuld
 * @var array  $invoice
 * @var array  $company
 * @var bool   $reminder
 */
use App\Libraries\Invoices;

$navy = '#0b1150';
$font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$isCredit = $invoice['kind'] === 'creditnota';
$open = Invoices::openAmount($invoice);
$rows = [
    [$isCredit ? 'Creditnota' : 'Factuur', esc($invoice['number'])],
    ['Datum', datum($invoice['invoice_date'])],
    [$reminder ? 'Nog te betalen' : 'Bedrag', euro($reminder ? $open : $invoice['total_incl'])],
];
if (! $isCredit && $invoice['due_date']) {
    $rows[] = ['Vervaldatum', datum($invoice['due_date'])];
}
?><!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light only">
<title><?= esc(($isCredit ? 'Creditnota ' : 'Factuur ') . $invoice['number']) ?></title>
</head>
<body style="margin:0;padding:0;background:#eef0f4;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef0f4;">
<tr><td align="center" style="padding:20px 12px;">
<table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:10px;overflow:hidden;">
<tr><td style="padding:18px 24px 14px;border-bottom:3px solid <?= $navy ?>;">
    <img src="<?= esc(base_url('img/logo.png'), 'attr') ?>" alt="<?= esc($company['name'] ?: 'logo', 'attr') ?>" width="150" style="display:block;width:150px;max-width:150px;height:auto;border:0;">
</td></tr>
<tr><td style="padding:20px 24px 6px;<?= $font ?>font-size:15px;line-height:1.55;color:#1d2433;">
    <?= nl2br(esc($body)) ?>
</td></tr>
<tr><td style="padding:10px 24px 22px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f6fb;border-radius:8px;">
        <?php foreach ($rows as [$k, $v]) : ?>
        <tr><td style="padding:7px 14px;<?= $font ?>font-size:14px;color:#6c757d;"><?= $k ?></td><td align="right" style="padding:7px 14px;<?= $font ?>font-size:14px;color:#1d2433;font-weight:600;"><?= $v ?></td></tr>
        <?php endforeach ?>
    </table>
    <div style="<?= $font ?>font-size:12px;color:#8a90a0;margin-top:10px;">De <?= $isCredit ? 'creditnota' : 'factuur' ?> zit als PDF in de bijlage.</div>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
