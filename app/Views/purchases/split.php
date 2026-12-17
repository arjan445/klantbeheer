<?php
/**
 * Eén inkoopregel verdelen over projecten.
 *
 * @var array                    $line
 * @var list<array>              $splits   [project_id, quantity, amount]
 * @var list<array>              $projects
 * @var string                   $back
 * @var \App\Libraries\Moneybird $mb
 */
$open   = array_filter($projects, static fn ($p) => in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$closed = array_filter($projects, static fn ($p) => ! in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$select = static function (int $selected) use ($open, $closed) {
    $o = static fn ($p) => '<option value="' . (int) $p['id'] . '"' . ($selected === (int) $p['id'] ? ' selected' : '') . '>' . esc($p['number'] . ' · ' . $p['title'] . ' (' . $p['customer_name'] . ')') . '</option>';
    $h = '<select name="project[]" class="form-select form-select-sm" aria-label="Project"><option value="">— kies project —</option>';
    $h .= '<optgroup label="Open projecten">' . implode('', array_map($o, $open)) . '</optgroup>';
    if ($closed) {
        $h .= '<optgroup label="Afgesloten">' . implode('', array_map($o, $closed)) . '</optgroup>';
    }

    return $h . '</select>';
};
$qty   = (float) ($line['quantity'] ?? 0);
$total = (float) $line['total_excl'];
$unit  = $qty > 0 ? $total / $qty : 0;
$num   = static fn ($v) => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
$hasSplit = ($line['project_set_by'] ?? null) === 'verdeeld';
?>
<div class="mb-3">
    <a href="<?= esc($back, 'attr') ?>" class="text-decoration-none small"><i class="bi bi-arrow-left"></i> Inkoop</a>
    <h3 class="mb-0">Regel verdelen over projecten</h3>
</div>

<div class="card mb-3"><div class="card-body py-2">
    <div class="d-flex justify-content-between flex-wrap gap-2">
        <div>
            <div class="fw-semibold"><?= esc($line['description'] ?: '—') ?></div>
            <div class="small text-muted"><?= esc($line['supplier_name'] ?: 'Onbekende leverancier') ?><?= $line['reference'] ? ' · ' . esc($line['reference']) : '' ?> · <?= $line['date'] ? datum($line['date']) : '' ?> · <?= esc($line['ledger_name'] ?? '') ?></div>
        </div>
        <div class="text-end">
            <div class="fs-5"><?= euro($total) ?> <span class="small text-muted">excl.</span></div>
            <?php if ($qty > 0) : ?><div class="small text-muted"><?= esc($num($qty)) ?> × <?= euro($unit) ?></div><?php endif ?>
        </div>
    </div>
</div></div>

<form method="post" id="sp-form"><?= csrf_field() ?>
    <input type="hidden" name="return" value="<?= esc($back, 'attr') ?>">
    <p class="small text-muted mb-2">Kies per deel het project<?= $qty > 0 ? ' en het aantal; het bedrag rekent mee (stukprijs ' . euro($unit) . ')' : ' en het bedrag' ?>. Wat je niet verdeelt, blijft zonder project. De boeking in de boekhouding verandert niet; alleen de nacalculatie van de projecten.</p>
    <div class="table-responsive"><table class="table table-sm align-middle" id="sp-table">
        <thead><tr><th>Project</th><?php if ($qty > 0) : ?><th style="width:7rem">Aantal</th><?php endif ?><th style="width:9rem" class="text-end">Bedrag excl.</th><th style="width:2rem"></th></tr></thead>
        <tbody>
        <?php foreach ($splits as $s) : ?>
        <tr>
            <td><?= $select((int) ($s['project_id'] ?? 0)) ?></td>
            <?php if ($qty > 0) : ?><td><input name="quantity[]" class="form-control form-control-sm sp-qty" inputmode="decimal" value="<?= esc($num($s['quantity'] ?? null), 'attr') ?>"></td><?php else : ?><input type="hidden" name="quantity[]" value=""><?php endif ?>
            <td><input name="amount[]" class="form-control form-control-sm text-end sp-amt" inputmode="decimal" value="<?= $s['amount'] === '' ? '' : esc(number_format((float) $s['amount'], 2, '.', ''), 'attr') ?>"></td>
            <td><button type="button" class="btn btn-sm btn-link text-muted p-0 sp-del" title="Deel weghalen"><i class="bi bi-x-lg"></i></button></td>
        </tr>
        <?php endforeach ?>
        </tbody>
        <tfoot>
            <tr><td colspan="<?= $qty > 0 ? 4 : 3 ?>"><button type="button" class="btn btn-sm btn-outline-secondary" id="sp-add"><i class="bi bi-plus-lg"></i> Deel toevoegen</button></td></tr>
            <tr><td class="text-end small text-muted" colspan="<?= $qty > 0 ? 2 : 1 ?>">Verdeeld</td><td class="text-end" id="sp-sum"></td><td></td></tr>
            <tr><td class="text-end small text-muted" colspan="<?= $qty > 0 ? 2 : 1 ?>">Zonder project</td><td class="text-end" id="sp-rest"></td><td></td></tr>
        </tfoot>
    </table></div>
    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Verdeling opslaan</button>
        <a href="<?= esc($back, 'attr') ?>" class="btn btn-secondary">Annuleren</a>
        <?php if ($hasSplit) : ?><button name="clear" value="1" class="btn btn-outline-danger ms-auto" formnovalidate><i class="bi bi-trash"></i> Verdeling weghalen</button><?php endif ?>
    </div>
</form>

<script>
(() => {
    const total = <?= json_encode(round($total, 2)) ?>, unit = <?= json_encode($unit) ?>;
    const tbody = document.querySelector('#sp-table tbody');
    const eur = v => new Intl.NumberFormat('nl-NL', {style: 'currency', currency: 'EUR'}).format(v);
    const num = v => parseFloat(String(v).replace(',', '.')) || 0;
    const update = () => {
        const sum = [...tbody.querySelectorAll('.sp-amt')].reduce((a, i) => a + num(i.value), 0);
        const rest = Math.round((total - sum) * 100) / 100;
        document.getElementById('sp-sum').textContent = eur(sum);
        const r = document.getElementById('sp-rest');
        r.textContent = eur(rest);
        r.className = 'text-end ' + (Math.abs(sum) > Math.abs(total) + 0.009 ? 'text-danger fw-semibold' : (Math.abs(rest) < 0.01 ? 'text-success' : 'text-muted'));
    };
    tbody.addEventListener('input', e => {
        if (e.target.classList.contains('sp-qty') && unit) {
            const amt = e.target.closest('tr').querySelector('.sp-amt');
            amt.value = e.target.value === '' ? '' : (Math.round(num(e.target.value) * unit * 100) / 100).toFixed(2);
        }
        update();
    });
    tbody.addEventListener('click', e => {
        const b = e.target.closest('.sp-del');
        if (!b) return;
        if (tbody.rows.length > 1) b.closest('tr').remove(); else b.closest('tr').querySelectorAll('input').forEach(i => i.value = '');
        update();
    });
    document.getElementById('sp-add').addEventListener('click', () => {
        const tr = tbody.rows[0].cloneNode(true);
        tr.querySelectorAll('input').forEach(i => i.value = '');
        tr.querySelector('select').value = '';
        tbody.appendChild(tr);
        update();
    });
    update();
})();
</script>
