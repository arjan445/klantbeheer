<?php
/**
 * @var array  $values  instelling => waarde
 * @var string $next    volgende factuurnummer
 */
$v   = static fn (string $k) => esc($values[$k] ?? '', 'attr');
$f   = static fn (string $k) => str_replace('.', '_', $k);
$in  = static fn (string $k, string $label, string $ph = '', string $cls = 'col-md-6') => '<div class="' . $cls . '"><label class="form-label">' . $label . '</label><input name="' . str_replace('.', '_', $k) . '" class="form-control" value="' . esc($values[$k] ?? '', 'attr') . '" placeholder="' . esc($ph, 'attr') . '"></div>';
$ta  = static fn (string $k, string $label, int $rows = 7) => '<div class="col-12"><label class="form-label">' . $label . '</label><textarea name="' . str_replace('.', '_', $k) . '" class="form-control" rows="' . $rows . '">' . esc($values[$k] ?? '') . '</textarea></div>';
$num = (int) substr($next, -4);
?>
<a href="<?= site_url('facturen') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Facturen</a>
<h3 class="mb-3">Factuurinstellingen</h3>
<form method="post" class="col-xl-9"><?= csrf_field() ?>

<div class="card mb-3"><div class="card-header">Je bedrijf <span class="small text-muted fw-normal">· komt op elke factuur</span></div><div class="card-body"><div class="row g-3">
    <?= $in('company.name', 'Bedrijfsnaam *') ?>
    <?= $in('company.address', 'Adres *') ?>
    <?= $in('company.zipcode', 'Postcode *', '', 'col-4 col-md-2') ?>
    <?= $in('company.city', 'Plaats *', '', 'col-8 col-md-4') ?>
    <?= $in('company.phone', 'Telefoon', '', 'col-md-3') ?>
    <?= $in('company.email', 'E-mail (antwoorden komen hier)', '', 'col-md-3') ?>
    <?= $in('company.website', 'Website', '', 'col-md-6') ?>
    <?= $in('company.kvk', 'KvK-nummer *', '', 'col-md-3') ?>
    <?= $in('company.vat', 'Btw-identificatienummer *', 'NL…B01', 'col-md-3') ?>
    <?= $in('company.iban', 'IBAN *', 'NL00 BUNQ 0000 0000 00', 'col-md-4') ?>
    <?= $in('company.bic', 'BIC', 'BUNQNL2A', 'col-md-2') ?>
</div></div></div>

<div class="card mb-3"><div class="card-header">Factuur</div><div class="card-body"><div class="row g-3">
    <div class="col-md-3"><label class="form-label">Voorvoegsel nummer</label><input name="<?= $f('invoice.prefix') ?>" class="form-control" value="<?= $v('invoice.prefix') ?>" placeholder="(geen)"><div class="form-text">Nummer: voorvoegsel + jaar + volgnummer.</div></div>
    <div class="col-md-3"><label class="form-label">Volgende nummer (<?= date('Y') ?>)</label><input type="number" min="1" name="next_number" class="form-control" value="<?= $num ?>"><div class="form-text">Wordt: <strong><?= esc($next) ?></strong>. Ga je verder na Moneybird, zet dit dan op het volgende nummer daar.</div></div>
    <div class="col-md-3"><label class="form-label">Betaaltermijn (dagen)</label><input type="number" min="0" max="365" name="<?= $f('invoice.term') ?>" class="form-control" value="<?= $v('invoice.term') ?>"></div>
    <div class="col-md-3"><label class="form-label">Abonnementen factureren in</label>
        <select name="<?= $f('invoice.mode') ?>" class="form-select">
            <option value="moneybird" <?= ($values['invoice.mode'] ?? '') !== 'crm' ? 'selected' : '' ?>>Moneybird (zoals nu)</option>
            <option value="crm" <?= ($values['invoice.mode'] ?? '') === 'crm' ? 'selected' : '' ?>>Klantbeheer</option>
        </select><div class="form-text">Welke knop voorop staat bij Facturatie.</div></div>
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="<?= $f('invoice.shadow') ?>" value="1" id="inv-shadow" <?= ($values['invoice.shadow'] ?? '') === '1' ? 'checked' : '' ?>>
        <label class="form-check-label" for="inv-shadow"><strong>Schaduw met Moneybird</strong>: facturen maak je hier, en bij definitief maken worden ze in Moneybird aangemaakt en door Moneybird gemaild, met het nummer van Moneybird (één nummerreeks)</label></div>
        <div class="form-text">Voor de periode dat Moneybird nog leidend is. De klant moet gekoppeld zijn aan een Moneybird-contact. Uitzetten = klantbeheer nummert en mailt zelf.</div></div>
    <?= $ta('invoice.footer', 'Voettekst onder de factuur', 2) ?>
</div></div></div>

<div class="card mb-3"><div class="card-header">Mail</div><div class="card-body"><div class="row g-3">
    <div class="col-12 small text-muted">Velden: <code>{nummer}</code> <code>{datum}</code> <code>{vervaldatum}</code> <code>{bedrag}</code> <code>{openstaand}</code> <code>{klant}</code> <code>{aanhef}</code> <code>{bedrijf}</code> <code>{iban}</code> <code>{omschrijving}</code></div>
    <?= $in('invoice.mailSubject', 'Onderwerp factuurmail', '', 'col-12') ?>
    <?= $ta('invoice.mailBody', 'Tekst factuurmail') ?>
    <?= $in('invoice.remindSubject', 'Onderwerp herinnering', '', 'col-12') ?>
    <?= $ta('invoice.remindBody', 'Tekst herinnering') ?>
</div></div></div>

<div class="card mb-3"><div class="card-header">Offertes</div><div class="card-body"><div class="row g-3">
    <div class="col-md-3"><label class="form-label">Voorvoegsel nummer</label><input name="<?= $f('quote.prefix') ?>" class="form-control" value="<?= $v('quote.prefix') ?>"><div class="form-text">Bijv. O2026-0001.</div></div>
    <div class="col-md-3"><label class="form-label">Geldig (dagen)</label><input type="number" min="1" max="365" name="<?= $f('quote.validDays') ?>" class="form-control" value="<?= $v('quote.validDays') ?>"></div>
    <div class="col-12 small text-muted">Velden: <code>{nummer}</code> <code>{omschrijving}</code> <code>{bedrag}</code> <code>{bedragexcl}</code> <code>{geldig}</code> <code>{aanhef}</code> <code>{klant}</code> <code>{bedrijf}</code>. De knop naar de akkoordpagina komt er automatisch onder.</div>
    <?= $in('quote.mailSubject', 'Onderwerp offertemail', '', 'col-12') ?>
    <?= $ta('quote.mailBody', 'Tekst offertemail') ?>
</div></div></div>

<div class="card mb-3"><div class="card-header">Automatische herinneringen</div><div class="card-body"><div class="row g-3 align-items-end">
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="<?= $f('invoice.autoRemind') ?>" value="1" id="ar" <?= ($values['invoice.autoRemind'] ?? '') === '1' ? 'checked' : '' ?>><label class="form-check-label" for="ar">Herinneringen automatisch versturen (geplande taak "facturen", dagelijks)</label></div></div>
    <div class="col-4 col-md-3"><label class="form-label small">Dagen na vervaldatum</label><input type="number" min="1" name="<?= $f('invoice.remindAfter') ?>" class="form-control" value="<?= $v('invoice.remindAfter') ?>"></div>
    <div class="col-4 col-md-3"><label class="form-label small">Dagen ertussen</label><input type="number" min="1" name="<?= $f('invoice.remindEvery') ?>" class="form-control" value="<?= $v('invoice.remindEvery') ?>"></div>
    <div class="col-4 col-md-3"><label class="form-label small">Maximaal</label><input type="number" min="1" max="10" name="<?= $f('invoice.remindMax') ?>" class="form-control" value="<?= $v('invoice.remindMax') ?>"></div>
    <div class="col-12 small text-muted">Alleen voor facturen die per mail verstuurd zijn. Handmatig kan altijd via de knop Herinnering op de factuur.</div>
</div></div></div>

<button class="btn btn-primary mb-4">Opslaan</button>
</form>
