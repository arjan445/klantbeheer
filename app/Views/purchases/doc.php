<?php
/**
 * Eigen inkoopdocument controleren en boeken.
 *
 * @var array       $doc
 * @var list<array> $lines
 * @var array       $ledgers   code => rekening (voor inkoop)
 * @var list<array> $projects
 * @var ?array      $dup       ander document met hetzelfde nummer
 * @var ?int        $next      volgende in het postvak
 * @var bool        $ai
 * @var ?array      $ai_data
 */
use App\Libraries\Ledgers;

$d       = $doc;
$manage  = user_can('billing.manage');
$booked  = $d['review'] === 'geboekt';
$ro      = $booked || ! $manage ? 'disabled' : '';
$isImg   = str_starts_with((string) $d['file_mime'], 'image/');
$hasFile = (string) $d['file_path'] !== '';
$money   = static fn ($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2, ',', '');
$how     = $ai_data['_how'] ?? null;
$openP   = array_filter($projects, static fn ($p) => in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$restP   = array_filter($projects, static fn ($p) => ! in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$byKind  = ['inkoop' => [], 'kosten' => [], 'activa' => []];
foreach ($ledgers as $code => $l) {
    $byKind[$l['category']][$code] = $l;
}
$catLabel = ['inkoop' => 'Inkoop (kostprijs)', 'kosten' => 'Bedrijfskosten', 'activa' => 'Investeringen'];
$kindOf   = array_map(static fn ($l) => $l['kind'], $ledgers);
$lineRows = $lines ?: [['id' => '', 'description' => '', 'quantity' => null, 'price' => null, 'total_excl' => null, 'vat_code' => '21', 'ledger_id' => null, 'project_id' => null]];
?>
<a href="<?= site_url('inkoop?tab=' . ($booked ? 'alles&maand=' . substr((string) $d['date'], 0, 7) : 'postvak')) ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Inkoop</a>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0"><?= esc($d['supplier_name'] ?: 'Nieuw inkoopdocument') ?>
            <?= $booked ? '<span class="badge text-bg-success fs-6 align-middle">geboekt</span>' : ($d['review'] === 'herkend' ? '<span class="badge text-bg-info fs-6 align-middle">controleren</span>' : '<span class="badge text-bg-secondary fs-6 align-middle">nieuw</span>') ?></h3>
        <div class="text-muted small">
            <?= ['upload' => 'Geüpload', 'mail' => 'Per mail', 'ubl' => 'E-factuur (UBL)'][$d['source']] ?? esc($d['source']) ?> op <?= date('d-m-Y H:i', strtotime((string) $d['created_at'])) ?>
            <?= $d['mail_from'] ? ' van ' . esc($d['mail_from']) : '' ?>
            <?= $how === 'ai' ? ' · <i class="bi bi-stars"></i> herkend met AI' : ($how === 'ubl' ? ' · exact ingelezen uit de e-factuur' : '') ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($hasFile) : ?><a href="<?= site_url('inkoop/document/' . $d['id'] . '/bestand?download=1') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download"></i> Bestand</a><?php endif ?>
        <?php if ($manage && ! $booked && $ai && $d['file_mime'] !== 'application/xml') : ?>
            <form method="post" action="<?= site_url('inkoop/document/' . $d['id'] . '/herkennen') ?>" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').innerHTML='<span class=\'spinner-border spinner-border-sm\'></span> Herkennen…'"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary"><i class="bi bi-stars"></i> <?= $how ? 'Opnieuw herkennen' : 'Herkennen met AI' ?></button></form>
        <?php endif ?>
        <?php if ($manage && $booked) : ?>
            <form method="post" action="<?= site_url('inkoop/document/' . $d['id'] . '/terug') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-unlock"></i> Terug naar controle</button></form>
        <?php endif ?>
        <?php if ($manage && ! $booked) : ?>
            <form method="post" action="<?= site_url('inkoop/document/' . $d['id'] . '/verwijderen') ?>" onsubmit="return confirm('Dit document en het bestand verwijderen?')"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        <?php endif ?>
        <?php if ($next) : ?><a href="<?= site_url('inkoop/document/' . $next) ?>" class="btn btn-sm btn-outline-secondary">Volgende <i class="bi bi-chevron-right"></i></a><?php endif ?>
    </div>
</div>

<?php if ($d['ai_error']) : ?><div class="alert alert-danger small"><i class="bi bi-exclamation-triangle"></i> Herkennen mislukt: <?= esc($d['ai_error']) ?></div><?php endif ?>
<?php if ($dup) : ?><div class="alert alert-warning small"><i class="bi bi-files"></i> Er is al een document van <?= esc($dup['supplier_name']) ?> met nummer <?= esc($dup['reference']) ?><?= $dup['source'] === 'moneybird' ? ' (uit Moneybird)' : '' ?>. Mogelijk dubbel<?= $dup['review'] !== null ? ': <a href="' . site_url('inkoop/document/' . $dup['id']) . '">bekijken</a>' : '' ?>.</div><?php endif ?>
<?php if (! empty($ai_data['remarks'])) : ?><div class="alert alert-info small pd-ai"><i class="bi bi-stars"></i> <?= esc($ai_data['remarks']) ?></div><?php endif ?>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="pd-viewer">
            <?php if (! $hasFile) : ?>
                <div class="card card-body text-muted">Geen bestand.</div>
            <?php elseif ($isImg) : ?>
                <a href="<?= site_url('inkoop/document/' . $d['id'] . '/bestand') ?>" target="_blank" rel="noopener"><img src="<?= site_url('inkoop/document/' . $d['id'] . '/bestand') ?>" alt="Bon of factuur"></a>
            <?php elseif ($d['file_mime'] === 'application/pdf') : ?>
                <iframe src="<?= site_url('inkoop/document/' . $d['id'] . '/bestand') ?>#view=FitH&navpanes=0" title="Factuur" class="d-none d-md-block"></iframe>
                <a href="<?= site_url('inkoop/document/' . $d['id'] . '/bestand') ?>" target="_blank" rel="noopener" class="btn btn-outline-primary w-100 d-md-none"><i class="bi bi-file-earmark-pdf"></i> PDF bekijken</a>
            <?php else : ?>
                <div class="card card-body small">E-factuur zonder PDF. <a href="<?= site_url('inkoop/document/' . $d['id'] . '/bestand') ?>" target="_blank" rel="noopener">XML bekijken</a></div>
            <?php endif ?>
        </div>
    </div>
    <div class="col-lg-7">
    <form method="post" action="<?= site_url('inkoop/document/' . $d['id']) ?>" id="pd-form"><?= csrf_field() ?>
        <div class="card mb-3"><div class="card-body"><div class="row g-2">
            <div class="col-md-6"><label class="form-label small">Leverancier</label><input name="supplier_name" class="form-control" value="<?= esc((string) $d['supplier_name'], 'attr') ?>" <?= $ro ?> required></div>
            <div class="col-6 col-md-3"><label class="form-label small">Soort</label><select name="kind" class="form-select" <?= $ro ?>><option value="invoice">Factuur</option><option value="receipt" <?= $d['kind'] === 'receipt' ? 'selected' : '' ?>>Bon</option></select></div>
            <div class="col-6 col-md-3"><label class="form-label small">Nummer</label><input name="reference" class="form-control" value="<?= esc((string) $d['reference'], 'attr') ?>" <?= $ro ?>></div>
            <div class="col-6 col-md-3"><label class="form-label small">Datum</label><input type="date" name="date" class="form-control" value="<?= esc((string) $d['date'], 'attr') ?>" <?= $ro ?> required></div>
            <div class="col-6 col-md-3"><label class="form-label small">Vervaldatum</label><input type="date" name="due_date" class="form-control" value="<?= esc((string) $d['due_date'], 'attr') ?>" <?= $ro ?>></div>
            <div class="col-md-6"><label class="form-label small">IBAN leverancier</label><input name="supplier_iban" class="form-control mono" value="<?= esc((string) $d['supplier_iban'], 'attr') ?>" <?= $ro ?>></div>
            <div class="col-6"><label class="form-label small">Btw-nummer</label><input name="supplier_vat" class="form-control mono" value="<?= esc((string) $d['supplier_vat'], 'attr') ?>" <?= $ro ?>></div>
            <div class="col-6"><label class="form-label small">KvK</label><input name="supplier_kvk" class="form-control mono" value="<?= esc((string) $d['supplier_kvk'], 'attr') ?>" <?= $ro ?>></div>
        </div></div></div>

        <div class="card mb-3"><div class="card-body">
            <div class="table-responsive"><table class="table table-sm pd-lines mb-2">
                <thead><tr><th style="min-width:200px">Omschrijving</th><th style="width:100px">Excl. btw</th><th style="width:82px">Btw</th><th style="width:165px">Grootboek</th><th style="width:140px">Project</th><th style="width:20px"></th></tr></thead>
                <tbody id="pd-rows">
                <?php foreach ($lineRows as $i => $l) : $code = Ledgers::codeOf($l['ledger_id']); ?>
                <tr>
                    <td><input type="hidden" name="lines[<?= $i ?>][id]" value="<?= esc((string) $l['id'], 'attr') ?>">
                        <input name="lines[<?= $i ?>][description]" class="form-control form-control-sm" value="<?= esc((string) $l['description'], 'attr') ?>" <?= $ro ?>>
                        <?php if ($l['quantity'] !== null && (float) $l['quantity'] != 1) : ?><div class="small text-muted"><?= aantal($l['quantity']) ?> × <?= $l['price'] !== null ? euro($l['price']) : '' ?></div><?php endif ?>
                        <input type="hidden" name="lines[<?= $i ?>][quantity]" value="<?= esc((string) $l['quantity'], 'attr') ?>"><input type="hidden" name="lines[<?= $i ?>][price]" value="<?= esc((string) $l['price'], 'attr') ?>"></td>
                    <td><input name="lines[<?= $i ?>][total_excl]" class="form-control form-control-sm text-end" inputmode="decimal" value="<?= $money($l['total_excl']) ?>" data-sum <?= $ro ?>></td>
                    <td><select name="lines[<?= $i ?>][vat_code]" class="form-select form-select-sm" <?= $ro ?>><?php foreach (['21' => '21%', '9' => '9%', '0' => '0%', 'verlegd' => 'verlegd', 'eu' => 'EU (verlegd)', 'vrij' => 'geen'] as $k => $lb) : ?><option value="<?= $k ?>" <?= ($l['vat_code'] ?? '21') === $k ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></td>
                    <td><select name="lines[<?= $i ?>][ledger]" class="form-select form-select-sm" data-ledger <?= $ro ?>>
                        <option value="">— kies —</option>
                        <?php foreach ($byKind as $cat => $list) : if (! $list) { continue; } ?><optgroup label="<?= $catLabel[$cat] ?>">
                            <?php foreach ($list as $c => $lg) : ?><option value="<?= esc($c, 'attr') ?>" <?= $code === (string) $c ? 'selected' : '' ?>><?= esc($c . ' ' . $lg['name']) ?></option><?php endforeach ?>
                        </optgroup><?php endforeach ?>
                    </select></td>
                    <td><select name="lines[<?= $i ?>][project_id]" class="form-select form-select-sm" data-project <?= $ro ?>>
                        <option value="">—</option>
                        <?php foreach ($openP as $p) : ?><option value="<?= (int) $p['id'] ?>" <?= (int) $l['project_id'] === (int) $p['id'] ? 'selected' : '' ?>><?= esc($p['number'] . ' · ' . $p['customer_name']) ?></option><?php endforeach ?>
                        <?php if ($restP) : ?><optgroup label="Afgesloten"><?php foreach ($restP as $p) : ?><option value="<?= (int) $p['id'] ?>" <?= (int) $l['project_id'] === (int) $p['id'] ? 'selected' : '' ?>><?= esc($p['number'] . ' · ' . $p['customer_name']) ?></option><?php endforeach ?></optgroup><?php endif ?>
                    </select><div class="small text-warning pd-need" hidden>materiaal: kies een project</div></td>
                    <td><?php if (! $ro) : ?><button type="button" class="btn btn-sm btn-link text-muted p-0" data-del title="Regel weg"><i class="bi bi-x-lg"></i></button><?php endif ?></td>
                </tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
            <?php if (! $ro) : ?><button type="button" class="btn btn-sm btn-outline-secondary" id="pd-add"><i class="bi bi-plus-lg"></i> Regel</button><?php endif ?>
            <div class="small text-muted mt-2">Materiaal (grootboek <?= esc(implode(', ', array_keys(array_filter($kindOf, static fn ($k) => $k === 'materiaal')))) ?>) hoort op een project; kleinmateriaal en kosten niet.</div>
        </div></div>

        <?php
        $invest = [];
        if (\App\Libraries\Assets::ready()) {
            $bal = \App\Libraries\Assets::balanceAccounts();
            foreach ($lines as $l) {
                if (isset($bal[(string) Ledgers::codeOf($l['ledger_id'])])) {
                    $invest[] = $l;
                }
            }
        }
        ?>
        <?php if ($invest) : ?>
        <div class="card mb-3 border-info"><div class="card-header bg-info-subtle"><i class="bi bi-box-seam"></i> Investering <span class="small text-muted fw-normal">· wordt over meerdere jaren afgeschreven</span></div>
        <ul class="list-group list-group-flush small">
            <?php foreach ($invest as $l) : $as = $assets[$l['id']] ?? null; ?>
            <li class="list-group-item d-flex gap-2 align-items-center flex-wrap"><span class="flex-grow-1"><?= esc($l['description'] ?: '(regel)') ?> · <?= euro($l['total_excl']) ?></span>
                <?php if ($as) : ?><a href="<?= site_url('boekhouding/bezittingen/' . $as['id']) ?>"><i class="bi bi-check2-circle text-success"></i> Bezitting: <?= esc($as['name']) ?></a>
                <?php elseif (! $booked) : ?><span class="text-muted">Na het boeken kun je er een bezitting van maken.</span>
                <?php elseif ($manage) : ?><a href="<?= site_url('boekhouding/bezittingen/nieuw?regel=' . $l['id']) ?>" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Bezitting maken</a><?php endif ?></li>
            <?php endforeach ?>
        </ul></div>
        <?php endif ?>

        <div class="card mb-3"><div class="card-body"><div class="row g-2 align-items-end">
            <div class="col-4"><label class="form-label small">Totaal excl.</label><input name="total_excl" class="form-control text-end" inputmode="decimal" value="<?= $money($d['total_excl']) ?>" id="pd-excl" <?= $ro ?>></div>
            <div class="col-4"><label class="form-label small">Btw</label><input name="total_vat" class="form-control text-end" inputmode="decimal" value="<?= $money($d['total_vat']) ?>" <?= $ro ?>></div>
            <div class="col-4"><label class="form-label small">Totaal incl.</label><input name="total_incl" class="form-control text-end fw-semibold" inputmode="decimal" value="<?= $money($d['total_incl']) ?>" <?= $ro ?> required></div>
            <div class="col-12 small" id="pd-check"></div>
            <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="paid" value="1" id="pd-paid" <?= $d['paid_at'] ? 'checked' : '' ?> <?= $ro ?: ($d['paid_method'] === 'bunq' ? 'disabled' : '') ?>><label class="form-check-label" for="pd-paid">Al betaald</label></div></div>
            <div class="col-6 col-md-4"><input type="date" name="paid_at" class="form-control form-control-sm" value="<?= esc((string) $d['paid_at'], 'attr') ?>" <?= $ro ?> aria-label="Betaald op"></div>
            <div class="col-6 col-md-4"><select name="paid_method" class="form-select form-select-sm" <?= $ro ?> aria-label="Betaald met"><?php foreach (['bank' => 'Bank', 'kaart' => 'Pin/creditcard', 'contant' => 'Contant', 'prive' => 'Privé voorgeschoten', 'bunq' => 'bunq'] as $k => $lb) : ?><option value="<?= $k ?>" <?= $d['paid_method'] === $k ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach ?></select></div>
            <?php if ($d['paid_method'] === 'bunq') : ?><div class="col-12 small text-muted"><i class="bi bi-bank"></i> Betaald volgens bunq op <?= datum($d['paid_at']) ?>.</div><?php endif ?>
            <div class="col-12"><label class="form-label small">Notitie</label><textarea name="notes" class="form-control form-control-sm" rows="1" <?= $ro ?>><?= esc((string) $d['notes']) ?></textarea></div>
        </div></div></div>

        <?php if ($manage && ! $booked) : ?>
        <div class="d-flex gap-2 flex-wrap mb-4">
            <button class="btn btn-primary" name="after" value="boeken"><i class="bi bi-check2-circle"></i> Goedkeuren en boeken</button>
            <button class="btn btn-outline-primary" name="after" value=""><i class="bi bi-save"></i> Opslaan</button>
        </div>
        <?php endif ?>
    </form>
    </div>
</div>

<?php if (! $ro) : ?>
<script>
(() => {
    const KIND = <?= json_encode($kindOf) ?>;
    const rows = document.getElementById('pd-rows');
    const num = v => { let s = String(v || '').trim().replace(/[€\s]/g, ''); if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.'); const n = parseFloat(s); return isNaN(n) ? 0 : n; };
    const eur = v => '€ ' + v.toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    function check() {
        let sum = 0;
        rows.querySelectorAll('tr').forEach(tr => {
            sum += num(tr.querySelector('[data-sum]').value);
            const need = KIND[tr.querySelector('[data-ledger]').value] === 'materiaal' && !tr.querySelector('[data-project]').value;
            tr.querySelector('.pd-need').hidden = !need;
        });
        const excl = num(document.getElementById('pd-excl').value);
        document.getElementById('pd-check').innerHTML = Math.abs(sum - excl) > 0.02
            ? '<span class="text-warning"><i class="bi bi-exclamation-triangle"></i> Regels samen ' + eur(sum) + ', totaal excl. ' + eur(excl) + '</span>'
            : '<span class="text-success"><i class="bi bi-check2"></i> Regels kloppen met het totaal</span>';
    }
    let n = rows.querySelectorAll('tr').length;
    document.getElementById('pd-add').addEventListener('click', () => {
        const tpl = rows.querySelector('tr').cloneNode(true);
        const i = n++;
        tpl.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/lines\[\d+\]/, 'lines[' + i + ']'); if (el.type === 'hidden' || el.tagName === 'INPUT') el.value = ''; });
        tpl.querySelectorAll('.small.text-muted').forEach(el => el.remove());
        rows.appendChild(tpl);
        check();
    });
    rows.addEventListener('click', e => { if (e.target.closest('[data-del]') && rows.querySelectorAll('tr').length > 1) { e.target.closest('tr').remove(); check(); } });
    document.getElementById('pd-form').addEventListener('input', check);
    document.getElementById('pd-form').addEventListener('change', check);
    check();
})();
</script>
<?php endif ?>
