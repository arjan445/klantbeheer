<?php
/**
 * @var bool        $keySet
 * @var bool        $connected
 * @var string      $user
 * @var string      $env
 * @var string      $ips
 * @var int         $days
 * @var bool        $auto
 * @var list<array> $accounts
 * @var string      $serverIp
 */
?>
<a href="<?= site_url('bank') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Bank</a>
<h3 class="mb-3">Bank-instellingen</h3>
<form method="post" class="col-xl-8"><?= csrf_field() ?>
<div class="card mb-3"><div class="card-header d-flex justify-content-between"><span><i class="bi bi-bank"></i> bunq</span>
    <?= $connected ? '<span class="badge text-bg-success">verbonden' . ($user !== '' ? ' als ' . esc($user) : '') . '</span>' : '<span class="badge text-bg-secondary">niet verbonden</span>' ?></div>
<div class="card-body"><div class="row g-3">
    <div class="col-12 small text-muted">Maak in de bunq-app een API-sleutel: <em>Profiel › Instellingen › Ontwikkelaars › API-sleutels › Sleutel toevoegen</em>. Klantbeheer gebruikt hem alleen om rekeningen en betalingen te <strong>lezen</strong>; er worden nooit betalingen gedaan. De sleutel wordt versleuteld opgeslagen.</div>
    <div class="col-md-8"><label class="form-label">API-sleutel</label>
        <input type="password" name="api_key" class="form-control" autocomplete="new-password" placeholder="<?= $keySet ? '•••••••• (ingesteld; leeg laten = zo houden)' : 'plak hier de sleutel uit de bunq-app' ?>">
        <?php if ($keySet) : ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="api_key_clear" value="1" id="kc"><label class="form-check-label small" for="kc">Sleutel en verbinding verwijderen</label></div><?php endif ?></div>
    <div class="col-md-4"><label class="form-label">Omgeving</label>
        <select name="env" class="form-select"><option value="production">bunq (echt)</option><option value="sandbox" <?= $env === 'sandbox' ? 'selected' : '' ?>>Sandbox (test)</option></select></div>
    <div class="col-md-8"><label class="form-label">Toegestane IP-adressen</label>
        <input name="ips" class="form-control mono" value="<?= esc($ips, 'attr') ?>" placeholder="<?= esc($serverIp ?: '*', 'attr') ?>">
        <div class="form-text">Het IP-adres van de server; leeg = elk adres (alleen kiezen als de sleutel dat toestaat). Geldt bij verbinden.</div></div>
    <div class="col-md-4"><label class="form-label">Eerste keer terug</label><div class="input-group"><input type="number" name="days" min="7" max="730" class="form-control" value="<?= $days ?>"><span class="input-group-text">dagen</span></div></div>
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="auto" value="1" id="am" <?= $auto ? 'checked' : '' ?>><label class="form-check-label" for="am">Zekere matches automatisch koppelen (factuurnummer in de omschrijving, of zelfde bedrag en IBAN)</label></div></div>
</div></div></div>

<?php if ($accounts) : ?>
<div class="card mb-3"><div class="card-header">Rekeningen</div><ul class="list-group list-group-flush">
    <?php foreach ($accounts as $a) : ?>
    <li class="list-group-item d-flex justify-content-between align-items-center"><div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="active[]" value="<?= (int) $a['id'] ?>" id="a<?= (int) $a['id'] ?>" <?= $a['active'] ? 'checked' : '' ?>><label class="form-check-label" for="a<?= (int) $a['id'] ?>"><?= esc($a['name']) ?> <span class="mono small text-muted"><?= esc($a['iban']) ?></span></label></div><span><?= euro($a['balance']) ?></span></li>
    <?php endforeach ?>
</ul><div class="card-footer bg-white small text-muted">Alleen aangevinkte rekeningen worden opgehaald (bijv. de privérekening uitzetten).</div></div>
<?php endif ?>

<div class="d-flex gap-2 mb-4">
    <button class="btn btn-primary">Opslaan<?= $keySet ? '' : ' en verbinden' ?></button>
    <?php if ($keySet) : ?><button class="btn btn-outline-secondary" name="connect" value="1"><i class="bi bi-plug"></i> Opnieuw verbinden</button><?php endif ?>
</div>
</form>
