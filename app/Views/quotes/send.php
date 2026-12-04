<?php
/**
 * @var array  $quote
 * @var string $to
 * @var string $subject
 * @var string $body
 * @var string $url
 */
?>
<a href="<?= site_url('offertes/' . $quote['id']) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Offerte</a>
<h3 class="mb-3">Offerte <?= esc($quote['number']) ?> versturen</h3>
<form method="post" class="card col-lg-8"><div class="card-body"><?= csrf_field() ?>
    <div class="mb-3"><label class="form-label">Aan</label><input name="to" class="form-control" value="<?= esc($to, 'attr') ?>" required placeholder="naam@klant.nl; meerdere met ;"></div>
    <div class="mb-3"><label class="form-label">Onderwerp</label><input name="subject" class="form-control" value="<?= esc($subject, 'attr') ?>" required></div>
    <div class="mb-3"><label class="form-label">Bericht</label><textarea name="body" class="form-control" rows="11" required><?= esc($body) ?></textarea></div>
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <button class="btn btn-primary"><i class="bi bi-send"></i> Versturen</button>
        <a href="<?= site_url('offertes/' . $quote['id'] . '/pdf') ?>" target="_blank" rel="noopener" class="small"><i class="bi bi-paperclip"></i> <?= esc(\App\Libraries\QuoteSender::fileName($quote)) ?></a>
    </div>
    <div class="form-text mt-2">Onder het bericht staat een knop naar een persoonlijke pagina waar de klant de offerte bekijkt en online akkoord geeft of afwijst (<a href="<?= esc($url, 'attr') ?>" target="_blank" rel="noopener">voorbeeld</a>). Geldig tot <?= datum($quote['valid_until']) ?>. De standaardtekst pas je aan bij Facturen › Instellingen.</div>
</div></form>
