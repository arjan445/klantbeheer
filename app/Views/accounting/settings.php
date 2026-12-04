<?php
/**
 * @var array       $acc
 * @var list<array> $banks
 * @var bool        $moneybird
 * @var list<array> $mbLedgers
 * @var array       $map
 */
$opt = static function (array $acc, ?string $sel, array $cats, bool $empty = true): string {
    $h = $empty ? '<option value="">— automatisch —</option>' : '';
    foreach ($acc as $c => $a) {
        if (in_array($a['category'], $cats, true)) {
            $h .= '<option value="' . esc($c, 'attr') . '"' . ((string) $sel === (string) $c ? ' selected' : '') . '>' . esc($c . ' ' . $a['name']) . '</option>';
        }
    }

    return $h;
};
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<form method="post" class="col-xl-9"><?= csrf_field() ?>
<div class="card mb-3"><div class="card-header">Algemeen</div><div class="card-body"><div class="row g-3">
    <div class="col-md-4"><label class="form-label">Boekhouden vanaf</label><input type="date" name="start" class="form-control" value="<?= esc($start, 'attr') ?>" <?= $locked ? 'disabled' : '' ?>>
        <div class="form-text">Alles vanaf deze datum komt in het journaal. Daarvoor: beginbalans.</div></div>
    <div class="col-md-8 d-flex align-items-center"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="moneybird" value="1" id="mb" <?= $moneybird ? 'checked' : '' ?>><label class="form-check-label" for="mb">Inkoop uit Moneybird meeboeken (overgangsperiode)</label></div></div>
    <div class="col-12 small text-muted">Het rekeningschema beheer je bij <a href="<?= site_url('inkoop/instellingen#rekeningen') ?>">Inkoop › Instellingen</a>.</div>
</div></div></div>

<?php if ($banks) : ?>
<div class="card mb-3"><div class="card-header">Bankrekeningen</div><ul class="list-group list-group-flush">
    <?php foreach ($banks as $b) : ?>
    <li class="list-group-item d-flex justify-content-between align-items-center gap-2 flex-wrap"><span><?= esc($b['name']) ?> <span class="mono small text-muted"><?= esc($b['iban']) ?></span><?= $b['active'] ? '' : ' <span class="badge text-bg-light">niet actief</span>' ?></span>
        <select name="bank[<?= (int) $b['id'] ?>]" class="form-select form-select-sm" style="width:auto"><?= $opt($acc, $b['ledger_code'] ?: '1100', ['activa'], false) ?></select></li>
    <?php endforeach ?>
</ul><div class="card-footer bg-white small text-muted">Geef een spaarrekening een eigen rekening (1110), anders lopen de saldi door elkaar.</div></div>
<?php endif ?>

<?php if ($mbLedgers) : ?>
<div class="card mb-3"><div class="card-header">Grootboeken uit Moneybird → eigen rekening</div><div class="table-responsive"><table class="table table-sm mb-0 align-middle">
    <?php foreach ($mbLedgers as $l) : ?>
    <tr><td class="small"><?= esc($l['ledger_name'] ?: $l['ledger_id']) ?> <span class="text-muted">(<?= (int) $l['n'] ?>)</span></td>
        <td style="width:340px"><select name="map[<?= esc($l['ledger_id'], 'attr') ?>]" class="form-select form-select-sm"><?= str_replace('— automatisch —', '— automatisch: ' . esc($l['guess'] . ' ' . ($acc[$l['guess']]['name'] ?? '')) . ' —', $opt($acc, $map[$l['ledger_id']] ?? null, ['inkoop', 'kosten', 'activa', 'passiva', 'omzet'])) ?></select></td></tr>
    <?php endforeach ?>
</table></div><div class="card-footer bg-white small text-muted">Automatisch = geraden op nummer en naam (inkoop: materiaal → 7000, kleinmateriaal → 7010). Controleer vooral btw-, privé- en bankrekeningen: die bepalen of de balans klopt.</div></div>
<?php endif ?>

<button class="btn btn-primary mb-4">Opslaan</button>
</form>
