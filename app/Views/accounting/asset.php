<?php
/**
 * @var array       $a
 * @var list<array> $changes
 * @var ?array      $doc       inkoopdocument
 * @var array       $accounts  balansrekeningen voor bezittingen
 * @var array       $costs     kostenrekeningen
 * @var bool        $mbLeads
 */
use App\Libraries\Assets;
use App\Libraries\Ledgers;

$manage = user_can('billing.manage');
$ro     = ! $manage || $mbLeads ? 'disabled' : '';
$new    = $a['id'] === null;
$old    = static fn (string $k, $def = '') => old($k) ?? $def;
$money  = static fn ($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2, ',', '');
$years  = $a['lifespan_months'] ? rtrim(rtrim(number_format($a['lifespan_months'] / 12, 2, ',', ''), '0'), ',') : '';
$book   = $new ? null : Assets::bookValue($a, null, $changes);
$atStart = ! $new && $a['purchase_date'] < $start ? Assets::bookValue($a, date('Y-m-d', strtotime($start . ' -1 day')), $changes) : null;
// Wat er nog komt
$plan = null;
if (! $new && ! $a['disposal_date'] && $a['depreciate'] && $a['lifespan_months'] && $book !== null && $book - (float) $a['residual_value'] > 0.004) {
    $startYm = substr((string) ($a['dep_start'] ?: $a['purchase_date']), 0, 7);
    $endLife = date('Y-m-t', strtotime($startYm . '-01 +' . ((int) $a['lifespan_months'] - 1) . ' months'));
    $left    = max(1, (int) $a['lifespan_months'] - max(0, ((int) date('Y') - (int) substr($startYm, 0, 4)) * 12 + (int) date('n') - (int) substr($startYm, 5, 2)));
    $plan    = ['end' => $endLife, 'month' => round(($book - (float) $a['residual_value']) / $left, 2)];
}
$run = 0.0 + (float) $a['purchase_value'];
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<a href="<?= site_url('boekhouding/bezittingen') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Bezittingen</a>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h4 class="mb-0"><?= $new ? 'Nieuwe bezitting' : esc($a['name']) ?>
        <?php if ($a['disposal_date']) : ?><span class="badge text-bg-secondary align-middle"><?= esc(Assets::REASONS[$a['disposal_reason']] ?? 'afgevoerd') ?> <?= datum($a['disposal_date']) ?></span><?php endif ?>
        <?php if ($a['external_id']) : ?><span class="badge text-bg-info align-middle">uit Moneybird</span><?php endif ?></h4>
    <?php if ($book !== null) : ?><div class="text-end"><div class="small text-muted">Boekwaarde nu</div><div class="fs-4 fw-semibold"><?= euro($book) ?></div></div><?php endif ?>
</div>
<?php if ($mbLeads) : ?><div class="alert alert-info small">Deze bezitting komt uit Moneybird en Moneybird staat nog aan: daar wordt afgeschreven, en de import neemt het over. Wijzigen doe je in Moneybird. Zet je Moneybird uit (Boekhouding › Overstap), dan schrijft klantbeheer verder af.</div><?php endif ?>

<div class="row g-3">
<div class="col-xl-5">
<form method="post" action="<?= site_url($new ? 'boekhouding/bezittingen/nieuw' : 'boekhouding/bezittingen/' . $a['id']) ?>" class="card mb-3"><?= csrf_field() ?>
    <input type="hidden" name="purchase_doc_id" value="<?= (int) $a['purchase_doc_id'] ?>"><input type="hidden" name="purchase_line_id" value="<?= (int) $a['purchase_line_id'] ?>">
    <div class="card-body"><div class="row g-3">
        <div class="col-12"><label class="form-label">Omschrijving *</label><input name="name" class="form-control" value="<?= esc($old('name', $a['name']), 'attr') ?>" placeholder="Bijv. Bus Ford Transit, laptop, hoogwerker" required <?= $ro ?>></div>
        <div class="col-md-6"><label class="form-label">Soort (balans)</label><select name="ledger_code" class="form-select" <?= $ro ?>>
            <?php foreach ($accounts as $c => $l) : ?><option value="<?= esc($c, 'attr') ?>" <?= $old('ledger_code', $a['ledger_code']) === (string) $c ? 'selected' : '' ?>><?= esc($c . ' ' . $l['name']) ?></option><?php endforeach ?></select></div>
        <div class="col-md-6"><label class="form-label">Aanschafdatum *</label><input type="date" name="purchase_date" class="form-control" value="<?= esc($old('purchase_date', $a['purchase_date']), 'attr') ?>" required <?= $ro ?>></div>
        <div class="col-6"><label class="form-label">Aanschafwaarde *</label><div class="input-group"><span class="input-group-text">€</span><input name="purchase_value" class="form-control text-end" inputmode="decimal" value="<?= esc($old('purchase_value', $money($a['purchase_value'])), 'attr') ?>" required <?= $ro ?>></div><div class="form-text">Excl. btw (die trek je af als voorbelasting).</div></div>
        <div class="col-6"><label class="form-label">Restwaarde</label><div class="input-group"><span class="input-group-text">€</span><input name="residual_value" class="form-control text-end" inputmode="decimal" value="<?= esc($old('residual_value', $money($a['residual_value'])), 'attr') ?>" <?= $ro ?>></div><div class="form-text">Wat hij aan het eind nog waard is.</div></div>
        <div class="col-6"><label class="form-label">Levensduur (jaar)</label><input name="years" class="form-control" inputmode="decimal" value="<?= esc($old('years', $years), 'attr') ?>" <?= $ro ?>><div class="form-text">Fiscaal minimaal 5 jaar (max. 20% per jaar).</div></div>
        <div class="col-6"><label class="form-label">Afschrijven vanaf</label><input type="date" name="dep_start" class="form-control" value="<?= esc($old('dep_start', $a['dep_start'] ?? ''), 'attr') ?>" <?= $ro ?>><div class="form-text">Leeg = de aanschafmaand.</div></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="depreciate" value="1" id="as-dep" <?= $old('depreciate', $a['depreciate']) ? 'checked' : '' ?> <?= $ro ?>><label class="form-check-label" for="as-dep">Lineair afschrijven</label></div><div class="form-text">Uit voor bijvoorbeeld grond, of iets wat je niet afschrijft.</div></div>
        <div class="col-12"><label class="form-label small">Afschrijvingskosten op</label><select name="cost_code" class="form-select form-select-sm" <?= $ro ?>>
            <?php foreach ($costs as $c => $l) : ?><option value="<?= esc($c, 'attr') ?>" <?= $old('cost_code', $a['cost_code']) === (string) $c ? 'selected' : '' ?>><?= esc($c . ' ' . $l['name']) ?></option><?php endforeach ?></select></div>
        <div class="col-12"><label class="form-label small">Notitie</label><textarea name="note" class="form-control form-control-sm" rows="2" placeholder="Kenteken, serienummer, garantie…" <?= $ro ?>><?= esc($old('note', $a['note'] ?? '')) ?></textarea></div>
        <?php if ($doc) : ?><div class="col-12 small"><i class="bi bi-receipt"></i> Aanschaf: <a href="<?= ($doc['review'] ?? null) !== null ? site_url('inkoop/document/' . $doc['id']) : site_url('inkoop?tab=alles&maand=' . substr((string) $doc['date'], 0, 7)) ?>"><?= esc($doc['supplier_name'] ?: 'inkoopdocument') ?> <?= esc((string) $doc['reference']) ?></a> (<?= datum($doc['date']) ?>)</div><?php endif ?>
    </div></div>
    <?php if (! $ro) : ?><div class="card-footer bg-white"><button class="btn btn-primary"><?= $new ? 'Toevoegen' : 'Opslaan' ?></button></div><?php endif ?>
</form>
<?php if ($atStart !== null) : ?><div class="small text-muted mb-3"><i class="bi bi-info-circle"></i> Gekocht vóór de start van de boekhouding (<?= datum($start) ?>): de boekwaarde op die dag (<?= euro($atStart) ?>) hoort in de <a href="<?= site_url('boekhouding/memoriaal/nieuw?dagboek=begin') ?>">beginbalans</a> op <?= esc(Ledgers::label($a['ledger_code'])) ?>.</div><?php endif ?>
</div>

<?php if (! $new) : ?>
<div class="col-xl-7">
<div class="card mb-3"><div class="card-header d-flex justify-content-between"><span>Waardeverloop</span><?php if ($plan) : ?><span class="small text-muted">nog ± <?= euro($plan['month']) ?> per maand, t/m <?= datum($plan['end']) ?></span><?php endif ?></div>
<div class="table-responsive"><table class="table table-sm mb-0 acc-table">
    <thead><tr><th>Datum</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th class="text-end">Boekwaarde</th><th></th></tr></thead>
    <tbody>
    <tr><td class="text-nowrap"><?= datum($a['purchase_date']) ?></td><td>Aanschaf</td><td class="text-end"><?= euro($a['purchase_value']) ?></td><td class="text-end"><?= euro($run) ?></td><td></td></tr>
    <?php foreach ($changes as $c) : $run += (float) $c['amount']; ?>
    <tr>
        <td class="text-nowrap"><?= datum($c['date']) ?></td>
        <td><?= esc($c['type'] === 'lineair' ? $c['description'] : (Assets::TYPES[$c['type']] ?? $c['type']) . ($c['description'] && $c['type'] === 'handmatig' ? ': ' . $c['description'] : '')) ?>
            <?php if ($c['external']) : ?><span class="badge text-bg-light">elders geboekt</span><?php elseif ($c['date'] < $start) : ?><span class="badge text-bg-light">vóór start</span><?php endif ?>
            <?php if ($locked && $c['date'] <= $locked) : ?><i class="bi bi-lock small text-muted" title="Afgesloten periode"></i><?php endif ?></td>
        <td class="text-end text-nowrap"><?= euro($c['amount']) ?></td>
        <td class="text-end text-nowrap"><?= euro($run) ?></td>
        <td class="text-end"><?php if ($manage && $c['type'] === 'handmatig' && $c['external_id'] === null && (! $locked || $c['date'] > $locked)) : ?>
            <form method="post" action="<?= site_url('boekhouding/bezittingen/' . $a['id'] . '/waarde/' . $c['id'] . '/verwijderen') ?>" onsubmit="return confirm('Deze waardeverandering verwijderen?')"><?= csrf_field() ?><button class="btn btn-link btn-sm p-0 text-muted" title="Verwijderen"><i class="bi bi-x-lg"></i></button></form>
        <?php endif ?></td>
    </tr>
    <?php endforeach ?>
    </tbody>
</table></div>
<div class="card-footer bg-white small text-muted">Elke regel is een memoriaalboeking: afschrijving op <?= esc(Ledgers::label($a['cost_code'] ?: Assets::COST)) ?> aan <?= esc(Ledgers::label($a['ledger_code'])) ?>. Bij afvoeren gaat de rest naar <?= esc(Ledgers::label(Assets::RESULT)) ?>.</div>
</div>

<?php if ($manage && ! $mbLeads) : ?>
<div class="row g-3">
<?php if (! $a['disposal_date']) : ?>
<div class="col-md-6"><form method="post" action="<?= site_url('boekhouding/bezittingen/' . $a['id'] . '/waarde') ?>" class="card h-100"><?= csrf_field() ?>
    <div class="card-header">Waardeverandering</div>
    <div class="card-body"><div class="row g-2">
        <div class="col-6"><input type="date" name="date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" aria-label="Datum"></div>
        <div class="col-6"><select name="dir" class="form-select form-select-sm" aria-label="Richting"><option value="af">omlaag</option><option value="op">omhoog</option></select></div>
        <div class="col-12"><div class="input-group input-group-sm"><span class="input-group-text">€</span><input name="amount" class="form-control text-end" inputmode="decimal" placeholder="bedrag" aria-label="Bedrag"></div></div>
        <div class="col-12"><input name="description" class="form-control form-control-sm" placeholder="Reden, bijv. schade" aria-label="Omschrijving"></div>
    </div><div class="form-text">De afschrijving daarna wordt over de resterende looptijd herverdeeld.</div></div>
    <div class="card-footer bg-white"><button class="btn btn-sm btn-outline-primary">Boeken</button></div>
</form></div>
<div class="col-md-6"><form method="post" action="<?= site_url('boekhouding/bezittingen/' . $a['id'] . '/afvoeren') ?>" class="card h-100" onsubmit="return confirm('Bezitting afvoeren? De afschrijving stopt en de rest van de boekwaarde wordt geboekt.')"><?= csrf_field() ?>
    <div class="card-header">Afvoeren</div>
    <div class="card-body"><div class="row g-2">
        <div class="col-6"><input type="date" name="disposal_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" aria-label="Datum"></div>
        <div class="col-6"><select name="disposal_reason" class="form-select form-select-sm" id="as-reason" aria-label="Reden"><?php foreach (Assets::REASONS as $k => $l) : ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach ?></select></div>
        <div class="col-12" id="as-proc"><div class="input-group input-group-sm"><span class="input-group-text">€</span><input name="disposal_proceeds" class="form-control text-end" inputmode="decimal" placeholder="opbrengst / waarde excl. btw" aria-label="Opbrengst"></div></div>
        <input type="hidden" name="disposal_account" value="8000">
    </div><div class="form-text" id="as-hint">Verkocht: maak de verkoopfactuur gewoon op omzet (hoog tarief, met btw). Deze boeking zet de opbrengst van de omzet naar het boekresultaat.</div></div>
    <div class="card-footer bg-white"><button class="btn btn-sm btn-outline-danger">Afvoeren</button></div>
</form></div>
<?php else : ?>
<div class="col-12"><div class="card"><div class="card-body small d-flex gap-3 align-items-center flex-wrap">
    <span><?= esc(Assets::REASONS[$a['disposal_reason']] ?? 'Afgevoerd') ?> op <?= datum($a['disposal_date']) ?><?= $a['disposal_proceeds'] ? ' voor ' . euro($a['disposal_proceeds']) . ' (van ' . esc(Ledgers::label((string) $a['disposal_account'])) . ' naar het boekresultaat)' : '' ?>.</span>
    <?php if (! $a['external_id']) : ?><form method="post" action="<?= site_url('boekhouding/bezittingen/' . $a['id'] . '/afvoeren') ?>"><?= csrf_field() ?><input type="hidden" name="undo" value="1"><button class="btn btn-sm btn-outline-secondary">Ongedaan maken</button></form><?php endif ?>
</div></div></div>
<?php endif ?>
</div>
<?php if (! $a['external_id']) : ?>
<form method="post" action="<?= site_url('boekhouding/bezittingen/' . $a['id'] . '/verwijderen') ?>" class="mt-3 mb-4" onsubmit="return confirm('Bezitting en alle afschrijvingen verwijderen? Alleen bedoeld voor een vergissing; verkocht of weg? Gebruik dan Afvoeren.')"><?= csrf_field() ?>
    <button class="btn btn-sm btn-link text-danger p-0"><i class="bi bi-trash"></i> Verwijderen (vergissing)</button></form>
<?php endif ?>
<?php endif ?>
</div>
<?php endif ?>
</div>
<script>
(() => {
    const r = document.getElementById('as-reason'); if (!r) return;
    const hints = { verkocht: 'Verkocht: maak de verkoopfactuur gewoon op omzet (hoog tarief, met btw). Deze boeking zet de opbrengst van de omzet naar het boekresultaat.',
        afgedankt: 'Afgedankt of kapot: de rest van de boekwaarde gaat in één keer naar de kosten (boekverlies).',
        prive: 'Privé genomen: vul de waarde in het economisch verkeer in (excl. btw); die gaat naar privé-opnamen. Let op: over privé nemen is vaak btw verschuldigd (rubriek 1d).' };
    const upd = () => { document.getElementById('as-proc').hidden = r.value === 'afgedankt'; document.getElementById('as-hint').textContent = hints[r.value]; };
    r.addEventListener('change', upd); upd();
})();
</script>
