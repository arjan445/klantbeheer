<?php $c = $customer ?? []; $isNew = empty($c['id']); ?>
<h3 class="mb-3"><?= $isNew ? 'Nieuwe klant' : 'Klant bewerken' ?></h3>
<form method="post" class="card"><div class="card-body">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Naam (bedrijf of persoon) *</label><input name="name" class="form-control" required value="<?= esc($c['name'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Contactpersoon</label><input name="contact_name" class="form-control" value="<?= esc($c['contact_name'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">E-mail</label><input name="email" type="email" class="form-control" value="<?= esc($c['email'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Telefoon</label><input name="phone" class="form-control" value="<?= esc($c['phone'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Factuur-e-mail <span class="small text-muted fw-normal">(leeg = e-mail hierboven)</span></label><input name="invoice_email" class="form-control" value="<?= esc($c['invoice_email'] ?? '') ?>" placeholder="bijv. administratie@klant.nl; meerdere met ;"></div>
        <div class="col-md-6"><label class="form-label">Btw-nummer klant <span class="small text-muted fw-normal">(nodig bij btw verlegd)</span></label><input name="vat_number" class="form-control mono" value="<?= esc($c['vat_number'] ?? '') ?>" placeholder="NL123456789B01"></div>
        <div class="col-12"><label class="form-label" for="addr-zoek">Adres zoeken</label>
            <div class="input-group addr-search"><span class="input-group-text"><i class="bi bi-search"></i></span>
                <div class="cpick flex-grow-1"><input id="addr-zoek" type="search" class="form-control rounded-start-0" autocomplete="off" placeholder="Typ postcode + huisnummer (5954NK 30) of straat en plaats" data-address-search="<?= esc(rtrim((string) env('pdok.baseURL', 'https://api.pdok.nl'), '/'), 'attr') ?>"></div></div>
            <div class="form-text addr-status">Kies een adres uit de lijst: straat, postcode en plaats worden ingevuld. Je kunt ze daarna nog aanpassen.</div></div>
        <div class="col-md-6"><label class="form-label">Adres</label><input name="address" class="form-control" value="<?= esc($c['address'] ?? '') ?>"></div>
        <div class="col-md-2"><label class="form-label">Postcode</label><input name="zipcode" class="form-control" value="<?= esc($c['zipcode'] ?? '') ?>"></div>
        <div class="col-md-4"><label class="form-label">Plaats</label><input name="city" class="form-control" value="<?= esc($c['city'] ?? '') ?>"></div>
        <div class="col-md-6">
            <label class="form-label">Moneybird contact-ID</label>
            <input name="moneybird_contact_id" class="form-control mono" value="<?= esc($c['moneybird_contact_id'] ?? '') ?>">
            <div class="form-text">Het getal uit de URL van het contact in Moneybird. Of importeer alle contacten via Beheer &gt; Moneybird.</div>
        </div>
        <div class="col-md-6 d-flex align-items-end">
            <div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="active" value="1" id="active" <?= ($c['active'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="active">Actieve klant</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="internal" value="1" id="internal" <?= ! empty($c['internal']) ? 'checked' : '' ?>><label class="form-check-label" for="internal">Eigen gebruik <span class="text-muted small">(bijhouden, maar nooit factureren en niet als omzet tellen)</span></label></div>
                <?php if ($isNew) : ?>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="create_site" value="1" id="cs" checked><label class="form-check-label" for="cs">Maak meteen een locatie "Hoofdlocatie" op dit adres</label></div>
                <?php endif ?>
            </div>
        </div>
        <div class="col-12"><label class="form-label">Notities</label><textarea name="notes" rows="3" class="form-control"><?= esc($c['notes'] ?? '') ?></textarea></div>
    </div>
    <div class="mt-4 d-flex gap-2">
        <button class="btn btn-primary">Opslaan</button>
        <a href="<?= site_url($isNew ? 'klanten' : 'klanten/' . $c['id']) ?>" class="btn btn-outline-secondary">Annuleren</a>
    </div>
</div></form>
