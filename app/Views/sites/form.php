<?php $s = $site ?? []; $isNew = empty($s['id']); ?>
<a href="<?= site_url('klanten/' . $customer['id']) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> <?= esc($customer['name']) ?></a>
<h3 class="mb-3"><?= $isNew ? 'Nieuwe locatie' : 'Locatie bewerken' ?></h3>
<form method="post" class="card"><div class="card-body">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Naam *</label><input name="name" class="form-control" required value="<?= esc($s['name'] ?? '') ?>" placeholder="Bijv. Hoofdkantoor, Magazijn, Woonhuis"></div>
        <div class="col-12"><label class="form-label" for="addr-zoek">Adres zoeken</label>
            <div class="input-group addr-search"><span class="input-group-text"><i class="bi bi-search"></i></span>
                <div class="cpick flex-grow-1"><input id="addr-zoek" type="search" class="form-control rounded-start-0" autocomplete="off" placeholder="Typ postcode + huisnummer (5954NK 30) of straat en plaats" data-address-search="<?= esc(rtrim((string) env('pdok.baseURL', 'https://api.pdok.nl'), '/'), 'attr') ?>"></div></div>
            <div class="form-text addr-status">Kies een adres uit de lijst: straat, postcode en plaats worden ingevuld. Je kunt ze daarna nog aanpassen.</div></div>
        <?php if (! empty($customer['address']) || ! empty($customer['city'])) : ?>
        <div class="col-12 small mt-1"><a href="#" data-copy-address="<?= esc(json_encode(['address' => $customer['address'], 'zipcode' => $customer['zipcode'], 'city' => $customer['city']]), 'attr') ?>"><i class="bi bi-arrow-down-left"></i> Zelfde adres als <?= esc($customer['name']) ?> (<?= esc(trim($customer['address'] . ', ' . $customer['city'], ', ')) ?>)</a></div>
        <?php endif ?>
        <div class="col-md-6"><label class="form-label">Adres</label><input name="address" class="form-control" value="<?= esc($s['address'] ?? '') ?>"></div>
        <div class="col-md-2"><label class="form-label">Postcode</label><input name="zipcode" class="form-control" value="<?= esc($s['zipcode'] ?? '') ?>"></div>
        <div class="col-md-4"><label class="form-label">Plaats</label><input name="city" class="form-control" value="<?= esc($s['city'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">Notities</label><textarea name="notes" rows="3" class="form-control" placeholder="Bijv. sleutelkluis, meterkast, IP-bereik, contactpersoon ter plaatse"><?= esc($s['notes'] ?? '') ?></textarea></div>
    </div>
    <div class="mt-4 d-flex gap-2">
        <button class="btn btn-primary">Opslaan</button>
        <a href="<?= site_url('klanten/' . $customer['id']) ?>" class="btn btn-outline-secondary">Annuleren</a>
    </div>
</div></form>
<?php if (! $isNew) : ?>
<div class="mt-3"><?= post_link(site_url('klanten/locaties/' . $s['id'] . '/verwijderen'), '<i class="bi bi-trash"></i> Locatie verwijderen', 'Locatie verwijderen?') ?></div>
<?php endif ?>
