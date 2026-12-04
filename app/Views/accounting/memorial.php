<?php
/**
 * @var ?array      $entry
 * @var list<array> $lines
 * @var array       $acc
 * @var string      $journal
 * @var string      $defaultDate
 */
use App\Libraries\Journal;

$old  = old('lines');
$rows = is_array($old) ? $old : array_map(static fn ($l) => [
    'account' => $l['account_code'], 'debit' => (float) $l['amount'] > 0 ? number_format((float) $l['amount'], 2, ',', '') : '',
    'credit' => (float) $l['amount'] < 0 ? number_format(-(float) $l['amount'], 2, ',', '') : '', 'description' => $l['description'],
], $lines);
while (count($rows) < ($journal === 'begin' ? 8 : 4)) {
    $rows[] = ['account' => '', 'debit' => '', 'credit' => '', 'description' => ''];
}
$readonly = $entry && Journal::isLocked($entry['date']);
$byCat = [];
foreach ($acc as $code => $a) {
    $byCat[$a['category']][$code] = $a;
}
$catLabel = ['activa' => 'Activa', 'passiva' => 'Passiva', 'omzet' => 'Omzet', 'inkoop' => 'Inkoop', 'kosten' => 'Kosten'];
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<h4 class="mb-1"><?= $entry ? 'Boeking #' . (int) $entry['id'] : ($journal === 'begin' ? 'Beginbalans' : 'Memoriaalboeking') ?></h4>
<?php if ($journal === 'begin' && ! $entry) : ?>
<div class="small text-muted mb-3">De stand per <?= datum($defaultDate) ?>: banksaldo (1100), openstaande debiteuren (1300) en crediteuren (1600), nog af te dragen btw, en het verschil als eigen vermogen (0900). Je boekhouder of de eindbalans uit Moneybird geeft deze bedragen.</div>
<?php else : ?>
<div class="small text-muted mb-3">Voor correcties, afschrijvingen, privé, jaarafsluiting. Debet en credit moeten gelijk zijn.</div>
<?php endif ?>
<?php if ($readonly) : ?><div class="alert alert-secondary small"><i class="bi bi-lock"></i> Deze boeking valt in een afgesloten periode en kan niet meer veranderen.</div><?php endif ?>

<form method="post" class="col-xl-10" id="mem-form"><?= csrf_field() ?>
<fieldset <?= $readonly || ! user_can('billing.manage') ? 'disabled' : '' ?>>
<div class="card mb-3"><div class="card-body"><div class="row g-2">
    <div class="col-6 col-md-3"><label class="form-label small">Datum</label><input type="date" name="date" class="form-control" value="<?= esc(old('date') ?? ($entry['date'] ?? $defaultDate), 'attr') ?>" required></div>
    <div class="col-6 col-md-3"><label class="form-label small">Dagboek</label><select name="journal" class="form-select"><?php foreach (['memoriaal' => 'Memoriaal', 'begin' => 'Beginbalans', 'kas' => 'Kas'] as $k => $l) : ?><option value="<?= $k ?>" <?= (old('journal') ?? $journal) === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></div>
    <div class="col-md-6"><label class="form-label small">Omschrijving</label><input name="description" class="form-control" value="<?= esc(old('description') ?? ($entry['description'] ?? ($journal === 'begin' ? 'Beginbalans ' . substr($defaultDate, 0, 4) : '')), 'attr') ?>" required></div>
</div></div></div>

<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0 align-middle">
    <thead><tr><th style="min-width:260px">Rekening</th><th style="width:130px" class="text-end">Debet</th><th style="width:130px" class="text-end">Credit</th><th>Omschrijving</th></tr></thead>
    <tbody id="mem-rows">
    <?php foreach ($rows as $i => $r) : ?>
    <tr><td><select name="lines[<?= $i ?>][account]" class="form-select form-select-sm"><option value="">—</option>
            <?php foreach ($catLabel as $cat => $cl) : if (empty($byCat[$cat])) { continue; } ?><optgroup label="<?= $cl ?>"><?php foreach ($byCat[$cat] as $c => $a) : ?><option value="<?= esc($c, 'attr') ?>" <?= (string) $r['account'] === (string) $c ? 'selected' : '' ?>><?= esc($c . ' ' . $a['name']) ?></option><?php endforeach ?></optgroup><?php endforeach ?>
        </select></td>
        <td><input name="lines[<?= $i ?>][debit]" class="form-control form-control-sm text-end" inputmode="decimal" value="<?= esc((string) $r['debit'], 'attr') ?>" data-d></td>
        <td><input name="lines[<?= $i ?>][credit]" class="form-control form-control-sm text-end" inputmode="decimal" value="<?= esc((string) $r['credit'], 'attr') ?>" data-c></td>
        <td><input name="lines[<?= $i ?>][description]" class="form-control form-control-sm" value="<?= esc((string) $r['description'], 'attr') ?>"></td></tr>
    <?php endforeach ?>
    </tbody>
    <tfoot><tr><th class="text-end">Totaal</th><th class="text-end" id="mem-d"></th><th class="text-end" id="mem-c"></th><th id="mem-diff" class="small"></th></tr></tfoot>
</table></div></div>
<div class="d-flex gap-2 mb-4 flex-wrap">
    <button class="btn btn-primary">Boeken</button>
    <button type="button" class="btn btn-outline-secondary" id="mem-add"><i class="bi bi-plus-lg"></i> Regel</button>
</div>
</fieldset>
</form>
<?php if ($entry && ! $readonly && user_can('billing.manage')) : ?>
<form method="post" action="<?= site_url('boekhouding/memoriaal/' . $entry['id'] . '/verwijderen') ?>" onsubmit="return confirm('Deze boeking verwijderen?')"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Boeking verwijderen</button></form>
<?php endif ?>
<script>
(() => {
    const rows = document.getElementById('mem-rows');
    const num = v => { let s = String(v || '').trim(); if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.'); const n = parseFloat(s); return isNaN(n) ? 0 : n; };
    const eur = v => '€ ' + v.toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const sum = () => {
        let d = 0, c = 0;
        rows.querySelectorAll('[data-d]').forEach(i => d += num(i.value));
        rows.querySelectorAll('[data-c]').forEach(i => c += num(i.value));
        document.getElementById('mem-d').textContent = eur(d);
        document.getElementById('mem-c').textContent = eur(c);
        const diff = Math.round((d - c) * 100) / 100;
        document.getElementById('mem-diff').innerHTML = diff === 0 ? '<span class="text-success"><i class="bi bi-check2"></i> in balans</span>' : '<span class="text-danger">verschil ' + eur(Math.abs(diff)) + '</span>';
    };
    rows.addEventListener('input', sum);
    document.getElementById('mem-add').addEventListener('click', () => {
        const tr = rows.querySelector('tr').cloneNode(true), i = rows.children.length;
        tr.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/\[\d+\]/, '[' + i + ']'); el.value = ''; });
        rows.appendChild(tr);
    });
    sum();
})();
</script>
