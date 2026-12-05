<?php
/**
 * @var list<array> $groups  ids, why, keep
 * @var array       $byId
 * @var array       $counts  klant => tabel => aantal
 */
?>
<a href="<?= site_url('klanten') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Klanten</a>
<div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3">
    <div>
        <h3 class="mb-0">Dubbele klanten</h3>
        <div class="small text-muted"><?= count($groups) ?> groep(en) gevonden op naam, e-mail, btw-nummer, Moneybird-contact, telefoon of adres.</div>
    </div>
    <a href="<?= site_url('klanten/samenvoegen?houd=' . ($groups[0]['ids'][0] ?? 0)) ?>" class="btn btn-sm btn-outline-secondary <?= $groups ? '' : 'd-none' ?>">Zelf twee klanten kiezen</a>
</div>

<?php if (! $groups) : ?>
<div class="card"><div class="card-body text-muted"><i class="bi bi-check-circle text-success"></i> Geen dubbele klanten gevonden. Zie je er toch één? Open de klant en kies <em>Samenvoegen</em>.</div></div>
<?php endif ?>

<?php foreach ($groups as $gi => $g) : ?>
<form method="post" action="<?= site_url('klanten/samenvoegen') ?>" class="card mb-3 dup-group"><?= csrf_field() ?>
    <input type="hidden" name="back" value="dubbel">
    <?php foreach ($g['ids'] as $id) : ?><input type="hidden" name="ids[]" value="<?= $id ?>"><?php endforeach ?>
    <div class="card-header d-flex flex-wrap gap-2 align-items-center">
        <span class="fw-semibold"><?= esc($byId[$g['keep']]['name']) ?></span>
        <?php foreach ($g['why'] as $w) : ?><span class="badge text-bg-light border"><?= esc($w) ?></span><?php endforeach ?>
    </div>
    <div class="table-responsive"><table class="table table-sm mb-0 align-middle">
        <thead><tr><th class="text-center" style="width:60px">Blijft</th><th class="text-center" style="width:60px">Erin</th><th>Klant</th><th class="d-none d-md-table-cell">Contact</th><th class="d-none d-lg-table-cell">Adres</th><th>Gekoppeld</th></tr></thead>
        <tbody>
        <?php foreach ($g['ids'] as $id) : $c = $byId[$id]; ?>
            <tr>
                <td class="text-center"><input class="form-check-input dup-keep" type="radio" name="keep" value="<?= $id ?>" <?= $id === $g['keep'] ? 'checked' : '' ?> aria-label="<?= esc($c['name'], 'attr') ?> blijft"></td>
                <td class="text-center"><input class="form-check-input dup-drop" type="checkbox" name="drops[]" value="<?= $id ?>" <?= $id !== $g['keep'] ? 'checked' : 'disabled' ?> aria-label="<?= esc($c['name'], 'attr') ?> samenvoegen"></td>
                <td><a href="<?= site_url('klanten/' . $id) ?>" target="_blank" class="fw-semibold text-reset"><?= esc($c['name']) ?></a>
                    <?= $c['active'] ? '' : '<span class="badge text-bg-secondary">inactief</span>' ?>
                    <?= $c['moneybird_contact_id'] ? '<span class="badge text-bg-info" title="Moneybird-contact ' . esc($c['moneybird_contact_id'], 'attr') . '">MB</span>' : '' ?>
                    <div class="small text-muted">#<?= $id ?><?= $c['vat_number'] ? ' · ' . esc($c['vat_number']) : '' ?></div></td>
                <td class="d-none d-md-table-cell small"><?= esc((string) $c['contact_name']) ?><div class="text-muted"><?= esc(trim($c['email'] . ' ' . $c['phone'])) ?></div></td>
                <td class="d-none d-lg-table-cell small"><?= esc(trim($c['address'] . ', ' . $c['zipcode'] . ' ' . $c['city'], ' ,')) ?></td>
                <td class="small"><?= view('customers/_mergecounts', ['c' => $counts[$id] ?? []]) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <div class="card-footer bg-white d-flex gap-2 flex-wrap align-items-center">
        <button class="btn btn-sm btn-primary" onclick="return confirm('Samenvoegen? Alles van de aangevinkte klanten gaat naar de klant die blijft; lege velden worden aangevuld. Dit kan niet ongedaan worden gemaakt.')"><i class="bi bi-intersect"></i> Samenvoegen</button>
        <button class="btn btn-sm btn-outline-primary" formmethod="get" formaction="<?= site_url('klanten/samenvoegen') ?>">Gegevens per veld kiezen…</button>
        <button class="btn btn-sm btn-link text-muted ms-auto" formaction="<?= site_url('klanten/dubbel/negeren') ?>" formnovalidate>Geen dubbele</button>
    </div>
</form>
<?php endforeach ?>
<script>
document.querySelectorAll('.dup-group').forEach(f => {
    f.querySelectorAll('.dup-keep').forEach(r => r.addEventListener('change', () => {
        f.querySelectorAll('.dup-drop').forEach(cb => {
            const isKeep = cb.value === r.value;
            if (isKeep) { cb.checked = false; cb.disabled = true; } else if (cb.disabled) { cb.disabled = false; cb.checked = true; }
        });
    }));
});
</script>
