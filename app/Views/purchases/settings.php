<?php
/**
 * @var bool        $aiSet
 * @var string      $model
 * @var string      $mailbox
 * @var bool        $graph    mail gaat via Office 365
 * @var list<array> $ledgers
 */
use App\Libraries\Ledgers;

$kinds = ['materiaal' => 'Materiaal (op project)', 'kleinmateriaal' => 'Kleinmateriaal', 'overig' => 'Overig'];
?>
<a href="<?= site_url('inkoop') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Inkoop</a>
<h3 class="mb-3">Inkoop-instellingen</h3>

<form method="post" class="col-xl-9"><?= csrf_field() ?>
<div class="card mb-3"><div class="card-header"><i class="bi bi-stars"></i> Herkennen met AI (Claude)</div><div class="card-body"><div class="row g-3">
    <div class="col-md-7"><label class="form-label">Claude API-sleutel</label>
        <input type="password" name="ai_key" class="form-control" autocomplete="new-password" placeholder="<?= $aiSet ? '•••••••• (ingesteld; leeg laten = zo houden)' : 'sk-ant-…' ?>">
        <?php if ($aiSet) : ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="ai_key_clear" value="1" id="aic"><label class="form-check-label small" for="aic">Sleutel verwijderen</label></div><?php endif ?>
        <div class="form-text">Maak een sleutel in de Claude Console (console.anthropic.com › API keys). Wordt versleuteld opgeslagen. Kosten: enkele centen per document.</div></div>
    <div class="col-md-5"><label class="form-label">Model</label>
        <input name="ai_model" class="form-control mono" value="<?= esc($model, 'attr') ?>" list="ai-models">
        <datalist id="ai-models"><option value="claude-sonnet-5-5"><option value="claude-haiku-5-5"><option value="claude-opus-5-5"></datalist>
        <div class="form-text">Sonnet is een goede balans; Haiku is goedkoper, Opus het nauwkeurigst.</div></div>
</div></div></div>

<div class="card mb-3"><div class="card-header"><i class="bi bi-envelope"></i> Doorsturen per mail</div><div class="card-body"><div class="row g-3">
    <div class="col-md-7"><label class="form-label">Inkoop-mailbox (Office 365)</label>
        <input type="email" name="mailbox" class="form-control" value="<?= esc($mailbox, 'attr') ?>" placeholder="inkoop@jouwdomein.nl">
        <div class="form-text">Facturen die je hierheen doorstuurt (of die leveranciers rechtstreeks sturen) worden elk uur opgehaald: PDF's, foto's en UBL-bijlagen worden documenten in het postvak, de mail wordt als gelezen gemarkeerd.</div></div>
    <div class="col-md-5 small">
        <?php if (! $graph) : ?><div class="alert alert-warning small mb-0">Werkt via Office 365 (Microsoft Graph). Stel bij Beheer › E-mail eerst Office 365 in.</div>
        <?php else : ?><div class="text-muted">Gebruikt dezelfde app-registratie als het versturen. Die heeft daarvoor ook het recht <strong>Mail.ReadWrite</strong> (Toepassing) nodig, met beheerderstoestemming. Beperk het eventueel tot deze mailbox met een toegangsbeleid in Exchange.</div><?php endif ?>
    </div>
</div></div></div>

<div class="d-flex gap-2 mb-4">
    <button class="btn btn-primary">Opslaan</button>
    <?php if ($graph) : ?><button class="btn btn-outline-secondary" name="test" value="mail"><i class="bi bi-envelope-check"></i> Opslaan en mailbox nu lezen</button><?php endif ?>
</div>
</form>

<form method="post" action="<?= site_url('inkoop/rekeningen') ?>" class="col-xl-9" id="rekeningen"><?= csrf_field() ?>
<div class="card mb-4"><div class="card-header">Rekeningschema <span class="small text-muted fw-normal">· grootboekrekeningen voor eigen inkoop</span></div>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th style="width:70px">Code</th><th>Naam</th><th style="width:170px">Soort rekening</th><th style="width:190px">Materiaal?</th><th style="width:60px" class="text-center">Actief</th></tr></thead>
        <tbody>
        <?php foreach ($ledgers as $l) : ?>
        <tr class="<?= $l['active'] ? '' : 'text-muted' ?>"><td class="mono"><?= esc($l['code']) ?></td>
            <td><input name="acc[<?= (int) $l['id'] ?>][name]" class="form-control form-control-sm" value="<?= esc($l['name'], 'attr') ?>"></td>
            <td><select name="acc[<?= (int) $l['id'] ?>][category]" class="form-select form-select-sm"><?php foreach (Ledgers::CATEGORIES as $k => $lb) : ?><option value="<?= $k ?>" <?= $l['category'] === $k ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></td>
            <td><select name="acc[<?= (int) $l['id'] ?>][kind]" class="form-select form-select-sm"><?php foreach ($kinds as $k => $lb) : ?><option value="<?= $k ?>" <?= $l['kind'] === $k ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></td>
            <td class="text-center"><input type="checkbox" class="form-check-input" name="acc[<?= (int) $l['id'] ?>][active]" value="1" <?= $l['active'] ? 'checked' : '' ?> aria-label="Actief"></td></tr>
        <?php endforeach ?>
        <tr class="table-light"><td><input name="new[code]" class="form-control form-control-sm mono" placeholder="4320" inputmode="numeric" aria-label="Nieuwe code"></td>
            <td><input name="new[name]" class="form-control form-control-sm" placeholder="Nieuwe rekening" aria-label="Naam nieuwe rekening"></td>
            <td><select name="new[category]" class="form-select form-select-sm" aria-label="Soort"><?php foreach (Ledgers::CATEGORIES as $k => $lb) : ?><option value="<?= $k ?>" <?= $k === 'kosten' ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></td>
            <td><select name="new[kind]" class="form-select form-select-sm" aria-label="Materiaal"><?php foreach ($kinds as $k => $lb) : ?><option value="<?= $k ?>" <?= $k === 'overig' ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></td>
            <td></td></tr>
        </tbody>
    </table></div></div>
    <div class="card-footer bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span class="small text-muted">Een basis voor een installatiebedrijf; stem het af met je boekhouder. In deel 4 komen balans- en omzetrekeningen erbij.</span>
        <button class="btn btn-sm btn-primary">Rekeningschema opslaan</button>
    </div>
</div>
</form>
