<?php
/**
 * @var string                     $tab
 * @var ?string                    $last
 * @var \App\Libraries\Moneybird   $mb
 * @var list<array>                $unassigned
 * @var array                      $suggest   regel-ID => [project_id, why]
 * @var list<array>                $projects
 * @var list<array>                $docs      (tab alles)
 * @var array                      $byDoc
 * @var string                     $month
 * @var list<array>                $ledgers   (tab grootboeken)
 */
use App\Libraries\Purchases;

$manage = user_can('billing.manage');
$open   = array_filter($projects, static fn ($p) => in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$closed = array_filter($projects, static fn ($p) => ! in_array($p['status'], ['offerte', 'lopend', 'opgeleverd'], true));
$projectSelect = static function (string $name, ?int $selected) use ($open, $closed) {
    $o = static fn ($p) => '<option value="' . (int) $p['id'] . '"' . ($selected === (int) $p['id'] ? ' selected' : '') . '>' . esc($p['number'] . ' · ' . $p['title'] . ' (' . $p['customer_name'] . ')') . '</option>';
    $h = '<select name="' . $name . '" class="form-select form-select-sm pc-select" aria-label="Project"><option value="">— niet koppelen —</option>';
    $h .= '<optgroup label="Open projecten">' . implode('', array_map($o, $open)) . '</optgroup>';
    if ($closed) {
        $h .= '<optgroup label="Afgesloten">' . implode('', array_map($o, $closed)) . '</optgroup>';
    }

    return $h . '</select>';
};
$mbLink = static fn (array $d, string $kind, string $ext) => $d['source'] === 'moneybird' && $mb->configured()
    ? ' <a href="' . esc($mb->purchaseUrl($kind, $ext), 'attr') . '" target="_blank" rel="noopener" title="Openen in Moneybird"><i class="bi bi-box-arrow-up-right"></i></a>' : '';
$tabs = ['koppelen' => 'Materiaal koppelen', 'alles' => 'Alle inkoop', 'grootboeken' => 'Grootboeken'];
?>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Inkoop</h3>
        <div class="text-muted small">Inkoopfacturen en bonnetjes. Materiaal boek je op een project, zodat de nacalculatie klopt.</div>
    </div>
    <?php if ($manage) : ?>
    <form method="post" action="<?= site_url('inkoop/ophalen') ?>" class="d-flex gap-2 align-items-center"><?= csrf_field() ?>
        <input type="date" name="from" class="form-control form-control-sm" title="Vanaf (leeg = laatste 3 maanden)" aria-label="Ophalen vanaf">
        <button class="btn btn-sm btn-primary text-nowrap" <?= $mb->configured() ? '' : 'disabled title="Moneybird is niet gekoppeld"' ?>><i class="bi bi-arrow-repeat"></i> Ophalen uit Moneybird</button>
    </form>
    <?php endif ?>
</div>
<div class="small text-muted mb-3"><?= $last ? 'Laatst opgehaald ' . esc(date('d-m-Y H:i', strtotime($last))) . ' · wordt elk uur bijgewerkt' : 'Nog niet opgehaald. Leeg datumveld = laatste 3 maanden.' ?></div>

<ul class="nav nav-tabs mb-0">
    <?php foreach ($tabs as $k => $l) : ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= site_url('inkoop?tab=' . $k) ?>"><?= $l ?><?= $k === 'koppelen' && $unassigned ? ' <span class="badge text-bg-warning">' . count($unassigned) . '</span>' : '' ?></a></li>
    <?php endforeach ?>
</ul>
<div class="card border-top-0 rounded-top-0 mb-4"><div class="card-body">

<?php if ($tab === 'koppelen') : ?>
    <?php if ($unassigned === []) : ?>
        <div class="text-muted"><i class="bi bi-check-circle text-success"></i> Alle materiaal staat op een project. Kleinmateriaal en overige kosten hoeven niet op een project; welke grootboeken materiaal zijn stel je in bij <a href="<?= site_url('inkoop?tab=grootboeken') ?>">Grootboeken</a>.</div>
    <?php elseif ($projects === []) : ?>
        <div class="text-muted"><?= count($unassigned) ?> materiaalregels wachten, maar er zijn nog geen projecten. <a href="<?= site_url('projecten/nieuw') ?>">Maak eerst een project aan</a>.</div>
    <?php else : ?>
    <form method="post" action="<?= site_url('inkoop/koppelen') ?>"><?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= esc(current_url() . '?tab=koppelen', 'attr') ?>">
        <p class="small text-muted">Regels op een grootboek voor materiaal, nog zonder project. <span class="badge text-bg-info">voorstel</span> = gevonden in een offerte van dat project; controleer en sla op.</p>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Datum</th><th>Leverancier</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th style="min-width:260px">Project</th></tr></thead>
            <tbody>
            <?php foreach ($unassigned as $l) : $s = $suggest[(int) $l['id']] ?? null; ?>
            <tr>
                <td class="small text-nowrap"><?= $l['date'] ? datum($l['date']) : '' ?></td>
                <td class="small"><?= esc($l['supplier_name']) ?><?= $mbLink($l, $l['doc_kind'], $l['doc_ext']) ?><?= $l['reference'] ? '<div class="text-muted">' . esc($l['reference']) . '</div>' : '' ?></td>
                <td class="small"><?= esc($l['description']) ?><div class="text-muted"><?= esc($l['ledger_name']) ?></div></td>
                <td class="text-end text-nowrap"><?= euro($l['total_excl']) ?></td>
                <td><?= $projectSelect('line[' . (int) $l['id'] . ']', $s['project_id'] ?? null) ?>
                    <?php if ($s) : ?><span class="badge text-bg-info mt-1"><?= esc($s['why']) ?></span><?php endif ?></td>
            </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
        <?php if ($manage) : ?><button class="btn btn-primary"><i class="bi bi-check-lg"></i> Koppelingen opslaan</button><?php endif ?>
    </form>
    <?php endif ?>

<?php elseif ($tab === 'alles') : $prev = date('Y-m', strtotime($month . '-01 -1 month')); $next = date('Y-m', strtotime($month . '-01 +1 month')); ?>
    <div class="d-flex align-items-center gap-2 mb-3">
        <a class="btn btn-sm btn-outline-secondary" href="<?= site_url('inkoop?tab=alles&maand=' . $prev) ?>" aria-label="Vorige maand"><i class="bi bi-chevron-left"></i></a>
        <strong><?= esc(maand_naam($month)) ?></strong>
        <a class="btn btn-sm btn-outline-secondary <?= $next > date('Y-m') ? 'disabled' : '' ?>" href="<?= site_url('inkoop?tab=alles&maand=' . $next) ?>" aria-label="Volgende maand"><i class="bi bi-chevron-right"></i></a>
        <span class="ms-auto small text-muted"><?= count($docs) ?> documenten · <?= euro(array_sum(array_column($docs, 'total_excl'))) ?> excl. btw</span>
    </div>
    <?php if ($docs === []) : ?><div class="text-muted">Geen inkoop in deze maand.</div><?php endif ?>
    <?php foreach ($docs as $d) : ?>
    <div class="pd-doc">
        <div class="d-flex justify-content-between flex-wrap gap-2">
            <div><span class="fw-semibold"><?= esc($d['supplier_name'] ?: 'Onbekende leverancier') ?></span><?= $mbLink($d, $d['kind'], $d['external_id']) ?>
                <span class="small text-muted"> · <?= datum($d['date']) ?><?= $d['reference'] ? ' · ' . esc($d['reference']) : '' ?> · <?= $d['kind'] === 'receipt' ? 'bonnetje' : 'factuur' ?></span></div>
            <div class="text-nowrap"><?= euro($d['total_excl']) ?> <span class="small text-muted">excl.</span></div>
        </div>
        <?php foreach ($byDoc[(int) $d['id']] ?? [] as $l) : $k = Purchases::kindOf($l['ledger_id'], $l['ledger_name']); ?>
        <div class="d-flex justify-content-between small pd-line gap-2">
            <span><?= esc($l['description'] ?: '—') ?> <span class="text-muted">· <?= esc($l['ledger_name']) ?></span>
                <?php if ($l['project_id']) : ?><a href="<?= site_url('projecten/' . $l['project_id'] . '#inkoop') ?>" class="badge text-bg-primary text-decoration-none"><?= esc($l['project_number']) ?></a>
                <?php elseif ($k === 'materiaal') : ?><span class="badge text-bg-warning">geen project</span><?php endif ?></span>
            <span class="text-nowrap"><?= euro($l['total_excl']) ?></span>
        </div>
        <?php endforeach ?>
    </div>
    <?php endforeach ?>

<?php else : ?>
    <p class="small text-muted">Bepaal per grootboek wat het is. Alleen <strong>materiaal</strong> moet op een project; kleinmateriaal (schroeven, tie-wraps …) en overige kosten niet. Grootboeken die je niet instelt worden geraden op naam (<span class="text-muted fst-italic">cursief</span>).</p>
    <?php if ($ledgers === []) : ?><div class="text-muted">Nog geen grootboeken: haal eerst inkoop op.</div><?php else : ?>
    <form method="post" action="<?= site_url('inkoop/grootboeken') ?>"><?= csrf_field() ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Grootboek</th><th class="text-end">Regels</th><th class="text-end">Totaal</th><th style="min-width:200px">Soort</th></tr></thead>
            <tbody>
            <?php foreach ($ledgers as $g) : ?>
            <tr><td class="<?= $g['set'] ? '' : 'fst-italic' ?>"><?= esc($g['ledger_name'] ?: $g['ledger_id']) ?></td><td class="text-end"><?= (int) $g['n'] ?></td><td class="text-end text-nowrap"><?= euro($g['total']) ?></td>
                <td><select name="kind[<?= esc($g['ledger_id'], 'attr') ?>]" class="form-select form-select-sm" aria-label="Soort">
                    <?php foreach (Purchases::KINDS as $k => $l) : ?><option value="<?= $k ?>" <?= $g['kind'] === $k ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?>
                </select></td></tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
        <?php if ($manage) : ?><button class="btn btn-primary">Opslaan</button><?php endif ?>
    </form>
    <?php endif ?>
<?php endif ?>

</div></div>
