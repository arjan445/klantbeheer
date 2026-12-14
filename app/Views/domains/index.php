<?php use App\Controllers\Domains; ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Domeinen</h3>
        <div class="text-muted small">Per domein: is het bij jou geregistreerd, wordt het bij jou gehost, en wat hangt er nog meer aan?</div>
    </div>
    <?php if (user_can('billing.manage')) : ?>
        <div class="d-flex gap-2">
            <a href="<?= site_url('domeinen/nieuw') ?>" class="btn btn-outline-secondary"><i class="bi bi-plus-lg"></i> Nieuw domein</a>
            <a href="<?= site_url('domeinen/snel') ?>" class="btn btn-primary"><i class="bi bi-lightning-charge"></i> Snel invoeren</a>
        </div>
    <?php endif ?>
</div>
<div class="d-flex gap-2 mb-3 flex-wrap">
    <a href="<?= site_url('domeinen') ?>" class="btn btn-sm <?= $status || $wp ? 'btn-outline-secondary' : 'btn-secondary' ?>">Alle <span class="badge text-bg-light"><?= array_sum($counts) ?></span></a>
    <?php foreach (Domains::STATUSES as $key => [$label, $color]) : ?>
        <a href="<?= site_url('domeinen?status=' . $key) ?>" class="btn btn-sm <?= $status === $key ? 'btn-' . $color : 'btn-outline-' . $color ?>"><?= esc($label) ?> <span class="badge text-bg-light"><?= (int) ($counts[$key] ?? 0) ?></span></a>
    <?php endforeach ?>
    <?php if (\App\Libraries\WordpressUpdates::ready()) : ?>
    <a href="<?= site_url('domeinen?wp=1') ?>" class="btn btn-sm <?= $wp ? 'btn-dark' : 'btn-outline-dark' ?> ms-md-auto"><i class="bi bi-wordpress"></i> WordPress <span class="badge text-bg-light"><?= (int) $wpCount ?></span></a>
    <?php endif ?>
</div>
<?php if ($wp) : $W = \App\Libraries\WordpressUpdates::class; $sites = $W::sites(); $done = array_filter($sites, [$W, 'doneThisMonth']); ?>
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-wordpress"></i> Updates <?= $W::MONTHS[(int) date('n')] ?>: <strong><?= count($done) ?> van <?= count($sites) ?></strong> bijgewerkt</span>
        <?php if ($wpTodo) : ?><a href="<?= site_url('taken/' . $wpTodo) ?>" class="small">Taak in de agenda</a><?php endif ?>
    </div>
    <?php if ($sites) : ?>
    <form method="post" action="<?= site_url('domeinen/wordpress/bijgewerkt') ?>"><?= csrf_field() ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($sites as $s) : $ok = $W::doneThisMonth($s); ?>
        <li class="list-group-item d-flex gap-2 align-items-center flex-wrap">
            <input class="form-check-input mt-0 wp-cb" type="checkbox" name="ids[]" value="<?= $s['id'] ?>" aria-label="<?= esc($s['name'], 'attr') ?> bijgewerkt" <?= $ok ? 'disabled' : '' ?>>
            <span class="flex-grow-1"><?= $ok ? '<i class="bi bi-check-circle-fill text-success"></i> ' : '' ?><strong><?= esc($s['name']) ?></strong> <span class="text-muted small"><?= esc((string) $s['customer_name']) ?><?= $s['wp_updated_at'] ? ' · laatst ' . datum($s['wp_updated_at']) : ' · nog nooit' ?></span></span>
            <a href="<?= esc($W::adminUrl($s), 'attr') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-secondary">wp-admin <i class="bi bi-box-arrow-up-right small"></i></a>
            <?php if (! $ok && user_can('billing.manage')) : ?><button class="btn btn-sm btn-outline-success" name="ids[]" value="<?= $s['id'] ?>" formnovalidate onclick="document.querySelectorAll('.wp-cb').forEach(c => c.checked = false)">Bijgewerkt</button><?php endif ?>
        </li>
        <?php endforeach ?>
    </ul>
    <?php if (user_can('billing.manage') && count($done) < count($sites)) : ?><div class="card-footer bg-white"><button class="btn btn-sm btn-success">Aangevinkte bijgewerkt</button></div><?php endif ?>
    </form>
    <?php else : ?><div class="card-body small text-muted">Nog geen WordPress-sites. Open een domein en zet "WordPress-site" aan.</div><?php endif ?>
    <?php if (user_can('billing.manage')) : ?>
    <form method="post" action="<?= site_url('domeinen/wordpress/instellingen') ?>" class="card-footer bg-white small d-flex gap-2 align-items-center flex-wrap"><?= csrf_field() ?>
        <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" name="reminder" value="1" id="wp-rem" <?= $W::enabled() ? 'checked' : '' ?>><label class="form-check-label" for="wp-rem">Elke maand een taak in de agenda</label></div>
        <span>op de</span><input type="number" name="day" min="1" max="28" value="<?= $W::day() ?>" class="form-control form-control-sm" style="width:70px" aria-label="Dag van de maand"><span>e om</span>
        <input type="time" name="time" value="<?= esc($W::time(), 'attr') ?>" class="form-control form-control-sm" style="width:110px" aria-label="Tijd">
        <button class="btn btn-sm btn-outline-secondary">Opslaan</button>
        <span class="text-muted">Te laat? Dan schuift hij in de agenda mee naar vandaag. Zijn alle sites bijgewerkt, dan is de taak klaar.</span>
    </form>
    <?php endif ?>
</div>
<?php endif ?>
<div class="card"><div class="card-body">
    <?= view('domains/_table', ['domains' => $domains, 'showCustomer' => true]) ?>
</div></div>
