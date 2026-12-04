<?php
/**
 * @var string $body
 * @var array  $quote
 * @var array  $company
 * @var string $url
 * @var float  $total
 */
$navy = '#0b1150';
$font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
?><!doctype html>
<html lang="nl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light only"><title>Offerte <?= esc($quote['number']) ?></title></head>
<body style="margin:0;padding:0;background:#eef0f4;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef0f4;"><tr><td align="center" style="padding:20px 12px;">
<table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:10px;overflow:hidden;">
<tr><td style="padding:18px 24px 14px;border-bottom:3px solid <?= $navy ?>;"><img src="<?= esc(base_url('img/logo.png'), 'attr') ?>" alt="<?= esc($company['name'] ?: 'logo', 'attr') ?>" width="150" style="display:block;width:150px;height:auto;border:0;"></td></tr>
<tr><td style="padding:20px 24px 6px;<?= $font ?>font-size:15px;line-height:1.55;color:#1d2433;"><?= nl2br(esc($body)) ?></td></tr>
<tr><td style="padding:14px 24px 8px;" align="center">
    <a href="<?= esc($url, 'attr') ?>" style="display:inline-block;background:<?= $navy ?>;color:#ffffff;text-decoration:none;<?= $font ?>font-size:16px;font-weight:600;padding:12px 26px;border-radius:8px;">Offerte bekijken en akkoord geven</a>
</td></tr>
<tr><td style="padding:10px 24px 22px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f6fb;border-radius:8px;">
        <tr><td style="padding:7px 14px;<?= $font ?>font-size:14px;color:#6c757d;">Offerte</td><td align="right" style="padding:7px 14px;<?= $font ?>font-size:14px;font-weight:600;color:#1d2433;"><?= esc($quote['number']) ?></td></tr>
        <tr><td style="padding:7px 14px;<?= $font ?>font-size:14px;color:#6c757d;">Totaal incl. btw</td><td align="right" style="padding:7px 14px;<?= $font ?>font-size:14px;font-weight:600;color:#1d2433;"><?= euro($total) ?></td></tr>
        <tr><td style="padding:7px 14px;<?= $font ?>font-size:14px;color:#6c757d;">Geldig tot</td><td align="right" style="padding:7px 14px;<?= $font ?>font-size:14px;font-weight:600;color:#1d2433;"><?= datum($quote['valid_until']) ?></td></tr>
    </table>
</td></tr>
</table></td></tr></table>
</body></html>
