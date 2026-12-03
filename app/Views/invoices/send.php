<?php
/**
 * @var array  $invoice
 * @var bool   $reminder
 * @var string $to
 * @var string $subject
 * @var string $body
 */
use App\Libraries\Invoices;

$inv = $invoice;
?>
<a href="<?= site_url('facturen/' . $inv['id']) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> <?= $inv['kind'] === 'creditnota' ? 'Creditnota' : 'Factuur' ?> <?= esc($inv['number']) ?></a>
<h3 class="mb-3"><?= $reminder ? 'Herinnering versturen' : ($inv['kind'] === 'creditnota' ? 'Creditnota versturen' : 'Factuur versturen') ?></h3>
<form method="post" class="card col-lg-8"><div class="card-body"><?= csrf_field() ?>
    <?php if ($reminder) : ?><input type="hidden" name="herinnering" value="1"><?php endif ?>
    <div class="mb-3"><label class="form-label">Aan</label>
        <input name="to" class="form-control" value="<?= esc($to, 'attr') ?>" required placeholder="naam@klant.nl; meerdere met ;">
        <?php if ($to === '') : ?><div class="form-text text-warning">Bij de klant staat geen (factuur-)e-mailadres.</div><?php endif ?></div>
    <div class="mb-3"><label class="form-label">Onderwerp</label><input name="subject" class="form-control" value="<?= esc($subject, 'attr') ?>" required></div>
    <div class="mb-3"><label class="form-label">Bericht</label><textarea name="body" class="form-control" rows="11" required><?= esc($body) ?></textarea></div>
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <button class="btn btn-primary"><i class="bi bi-send"></i> Versturen</button>
        <a href="<?= site_url('facturen/' . $inv['id'] . '/pdf') ?>" target="_blank" rel="noopener" class="small"><i class="bi bi-paperclip"></i> <?= esc(Invoices::fileName($inv)) ?></a>
    </div>
    <div class="form-text mt-2">De teksten pas je blijvend aan bij <a href="<?= site_url('facturen/instellingen') ?>">Factuurinstellingen</a>. Verzonden via de mailinstellingen (Beheer › E-mail).</div>
</div></form>
