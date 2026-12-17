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
 * @var bool                       $own       migratie deel 3 gedraaid
 * @var list<array>                $queue     eigen documenten te controleren
 * @var bool                       $aiSet
 * @var string                     $mailbox
 * @var array                      $splits    (tab alles) regel-ID => verdeelde delen
 * @var bool                       $splitsOk  migratie verdelen gedraaid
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
$splitLink = static fn (int $lineId, string $back) => $manage && $splitsOk
    ? '<a href="' . site_url('inkoop/regel/' . $lineId . '/verdelen?terug=' . urlencode($back)) . '" class="btn btn-sm btn-link text-muted p-0" title="Verdelen over meerdere projecten"><i class="bi bi-diagram-2"></i></a>' : '';
$mbLink = static fn (array $d, ?string $kind, ?string $ext) => $d['source'] === 'moneybird' && $mb->configured()
    ? ' <a href="' . esc($mb->purchaseUrl($kind, $ext), 'attr') . '" target="_blank" rel="noopener" title="Openen in Moneybird"><i class="bi bi-box-arrow-up-right"></i></a>' : '';
$tabs = ($own ? ['postvak' => 'Postvak'] : []) + ['koppelen' => 'Materiaal koppelen', 'alles' => 'Alle inkoop', 'grootboeken' => 'Grootboeken Moneybird'];
?>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Inkoop</h3>
        <div class="text-muted small">Inkoopfacturen en bonnetjes. Materiaal boek je op een project, zodat de nacalculatie klopt.</div>
    </div>
    <?php if ($manage) : ?>
    <div class="d-flex gap-2 align-items-center flex-wrap">
    <?php if ($own) : ?><a href="<?= site_url('inkoop/instellingen') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-gear"></i> Instellingen</a><?php endif ?>
    <form method="post" action="<?= site_url('inkoop/ophalen') ?>" class="d-flex gap-2 align-items-center"><?= csrf_field() ?>
        <input type="date" name="from" class="form-control form-control-sm" title="Vanaf (leeg = laatste 3 maanden)" aria-label="Ophalen vanaf">
        <button class="btn btn-sm btn-outline-primary text-nowrap" <?= $mb->configured() ? '' : 'disabled title="Moneybird is niet gekoppeld"' ?>><i class="bi bi-arrow-repeat"></i> Ophalen uit Moneybird</button>
    </form>
    </div>
    <?php endif ?>
</div>
<div class="small text-muted mb-3"><?= $last ? 'Laatst opgehaald ' . esc(date('d-m-Y H:i', strtotime($last))) . ' · wordt elk uur bijgewerkt' : 'Nog niet opgehaald. Leeg datumveld = laatste 3 maanden.' ?></div>

<ul class="nav nav-tabs mb-0">
    <?php foreach ($tabs as $k => $l) : ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= site_url('inkoop?tab=' . $k) ?>"><?= $l ?><?= $k === 'koppelen' && $unassigned ? ' <span class="badge text-bg-warning">' . count($unassigned) . '</span>' : '' ?><?= $k === 'postvak' && $queue ? ' <span class="badge text-bg-primary">' . count($queue) . '</span>' : '' ?></a></li>
    <?php endforeach ?>
</ul>
<div class="card border-top-0 rounded-top-0 mb-4"><div class="card-body">

<?php if ($tab === 'postvak' && $own) : ?>
    <?php if ($manage) : ?>
    <form method="post" action="<?= site_url('inkoop/upload') ?>" enctype="multipart/form-data" class="pv-drop mb-3" id="pv-drop"><?= csrf_field() ?>
        <input type="file" name="files[]" id="pv-files" multiple accept="application/pdf,image/*,.xml" class="d-none">
        <i class="bi bi-cloud-arrow-up fs-2 text-primary"></i>
        <div class="fw-semibold">Sleep facturen en bonnetjes hierheen</div>
        <div class="small text-muted mb-2">PDF, foto of e-factuur (UBL-XML) · meerdere tegelijk</div>
        <div class="d-flex gap-2 justify-content-center flex-wrap">
            <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('pv-files').click()"><i class="bi bi-folder2-open"></i> Bestanden kiezen</button>
            <label class="btn btn-outline-primary btn-sm mb-0 d-md-none"><i class="bi bi-camera"></i> Foto maken<input type="file" name="photo" accept="image/*" capture="environment" class="d-none" id="pv-camera"></label>
        </div>
        <div class="small mt-2 pv-status" id="pv-status"></div>
    </form>
    <div class="small text-muted mb-3">
        <?= $aiSet ? '<i class="bi bi-stars text-primary"></i> Wordt automatisch herkend met AI.' : '<i class="bi bi-exclamation-circle text-warning"></i> AI-herkenning staat uit: vul een Claude API-sleutel in bij <a href="' . site_url('inkoop/instellingen') . '">Instellingen</a>, of vul de gegevens zelf in.' ?>
        <?= $mailbox !== '' ? ' Doorsturen kan naar <strong>' . esc($mailbox) . '</strong> (elk uur opgehaald).' : '' ?>
    </div>
    <?php endif ?>
    <?php if ($queue === []) : ?>
        <div class="text-muted"><i class="bi bi-check-circle text-success"></i> Niets te controleren.</div>
    <?php else : ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Binnen</th><th>Leverancier</th><th>Nummer</th><th>Datum</th><th class="text-end">Totaal</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($queue as $d) : ?>
        <tr onclick="location.href='<?= site_url('inkoop/document/' . $d['id']) ?>'" style="cursor:pointer">
            <td class="small text-nowrap"><?= date('d-m H:i', strtotime((string) $d['created_at'])) ?><div class="text-muted"><?= ['upload' => 'upload', 'mail' => 'mail', 'ubl' => 'e-factuur'][$d['source']] ?? esc($d['source']) ?></div></td>
            <td><a href="<?= site_url('inkoop/document/' . $d['id']) ?>" class="fw-semibold text-decoration-none"><?= esc($d['supplier_name'] ?: ($d['file_name'] ?: 'Document ' . $d['id'])) ?></a>
                <?= $d['mail_subject'] ? '<div class="small text-muted">' . esc($d['mail_subject']) . '</div>' : '' ?></td>
            <td class="small"><?= esc($d['reference']) ?></td>
            <td class="small text-nowrap"><?= $d['date'] ? datum($d['date']) : '' ?></td>
            <td class="text-end text-nowrap"><?= $d['total_incl'] !== null ? euro($d['total_incl']) : '' ?></td>
            <td><?= $d['review'] === 'herkend' ? '<span class="badge text-bg-info">controleren</span>' : ($d['ai_error'] ? '<span class="badge text-bg-danger" title="' . esc($d['ai_error'], 'attr') . '">herkennen mislukt</span>' : '<span class="badge text-bg-secondary">nieuw</span>') ?></td>
        </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
    <script>
    (() => {
        const form = document.getElementById('pv-drop');
        if (!form) return;
        const input = document.getElementById('pv-files'), cam = document.getElementById('pv-camera'), status = document.getElementById('pv-status');
        const send = files => {
            if (!files.length) return;
            const dt = new DataTransfer();
            Array.from(files).forEach(f => dt.items.add(f));
            input.files = dt.files;
            if (cam) cam.value = '';
            status.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + files.length + ' bestand' + (files.length === 1 ? '' : 'en') + ' uploaden en herkennen…';
            form.submit();
        };
        input.addEventListener('change', () => send(input.files));
        if (cam) cam.addEventListener('change', () => send(cam.files));
        ['dragenter', 'dragover'].forEach(ev => form.addEventListener(ev, e => { e.preventDefault(); form.classList.add('over'); }));
        ['dragleave', 'drop'].forEach(ev => form.addEventListener(ev, e => { e.preventDefault(); form.classList.remove('over'); }));
        form.addEventListener('drop', e => send(e.dataTransfer.files));
    })();
    </script>

<?php elseif ($tab === 'koppelen') : ?>
    <?php if ($unassigned === []) : ?>
        <div class="text-muted"><i class="bi bi-check-circle text-success"></i> Alle materiaal staat op een project. Kleinmateriaal en overige kosten hoeven niet op een project; welke grootboeken materiaal zijn stel je in bij <a href="<?= site_url('inkoop?tab=grootboeken') ?>">Grootboeken</a>.</div>
    <?php elseif ($projects === []) : ?>
        <div class="text-muted"><?= count($unassigned) ?> materiaalregels wachten, maar er zijn nog geen projecten. <a href="<?= site_url('projecten/nieuw') ?>">Maak eerst een project aan</a>.</div>
    <?php else : ?>
    <form method="post" action="<?= site_url('inkoop/koppelen') ?>"><?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= esc(current_url() . '?tab=koppelen', 'attr') ?>">
        <p class="small text-muted">Regels op een grootboek voor materiaal, nog zonder project. <span class="badge text-bg-info">voorstel</span> = gevonden in een offerte van dat project; controleer en sla op. Hoort een regel bij meerdere projecten (bijv. 2 switches voor twee klanten)? Klik op <i class="bi bi-diagram-2"></i> om hem te verdelen.</p>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Datum</th><th>Leverancier</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th style="min-width:260px">Project</th></tr></thead>
            <tbody>
            <?php foreach ($unassigned as $l) : $s = $suggest[(int) $l['id']] ?? null; ?>
            <tr>
                <td class="small text-nowrap"><?= $l['date'] ? datum($l['date']) : '' ?></td>
                <td class="small"><?= esc($l['supplier_name']) ?><?= $mbLink($l, $l['doc_kind'], $l['doc_ext']) ?><?= $l['reference'] ? '<div class="text-muted">' . esc($l['reference']) . '</div>' : '' ?></td>
                <td class="small"><?= esc($l['description']) ?><div class="text-muted"><?= esc($l['ledger_name']) ?></div></td>
                <td class="text-end text-nowrap"><?= euro($l['total_excl']) ?><?php if (($l['split_sum'] ?? 0) != 0) : ?><div class="small text-warning-emphasis">nog <?= euro((float) $l['total_excl'] - $l['split_sum']) ?> te verdelen</div><?php endif ?></td>
                <td><?php if (($l['split_sum'] ?? 0) != 0) : ?><a href="<?= site_url('inkoop/regel/' . $l['id'] . '/verdelen?terug=' . urlencode(site_url('inkoop?tab=koppelen'))) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-diagram-2"></i> Verdeling afmaken</a><?php else : ?>
                    <div class="d-flex align-items-center gap-2"><?= $projectSelect('line[' . (int) $l['id'] . ']', $s['project_id'] ?? null) ?><?= $splitLink((int) $l['id'], site_url('inkoop?tab=koppelen')) ?></div><?php endif ?>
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
    <?php if ($docs !== [] && $projects !== []) : ?>
    <form method="post" action="<?= site_url('inkoop/koppelen') ?>" id="pd-all"><?= csrf_field() ?>
    <input type="hidden" name="mode" value="alles"><input type="hidden" name="return" value="<?= site_url('inkoop?tab=alles&maand=' . $month) ?>">
    <p class="small text-muted mb-2">Kies per regel het project, ook voor regels die niet op een materiaal-grootboek staan. Hoort één regel bij meerdere projecten (bijv. 2 switches)? Klik op <i class="bi bi-diagram-2"></i> om hem te verdelen.</p>
    <?php endif ?>
    <?php foreach ($docs as $d) : ?>
    <div class="pd-doc">
        <div class="d-flex justify-content-between flex-wrap gap-2">
            <div><?php if (($d['review'] ?? null) !== null) : ?><a href="<?= site_url('inkoop/document/' . $d['id']) ?>" class="fw-semibold"><?= esc($d['supplier_name'] ?: 'Onbekende leverancier') ?></a><?php else : ?><span class="fw-semibold"><?= esc($d['supplier_name'] ?: 'Onbekende leverancier') ?></span><?php endif ?><?= $mbLink($d, $d['kind'], $d['external_id']) ?>
                <?php if (($d['review'] ?? null) === 'geboekt') : ?><span class="badge text-bg-light">eigen</span><?php elseif (($d['review'] ?? null) !== null) : ?><span class="badge text-bg-info">controleren</span><?php endif ?>
                <?php if (! empty($d['paid_at']) || in_array($d['state'] ?? '', ['paid'], true)) : ?><span class="badge text-bg-success">betaald</span><?php endif ?>
                <span class="small text-muted"> · <?= datum($d['date']) ?><?= $d['reference'] ? ' · ' . esc($d['reference']) : '' ?> · <?= $d['kind'] === 'receipt' ? 'bonnetje' : 'factuur' ?></span></div>
            <div class="text-nowrap"><?= euro($d['total_excl']) ?> <span class="small text-muted">excl.</span></div>
        </div>
        <?php foreach ($byDoc[(int) $d['id']] ?? [] as $l) : $k = Purchases::kindOf($l['ledger_id'], $l['ledger_name']); $sp = $splits[(int) $l['id']] ?? []; $back = site_url('inkoop?tab=alles&maand=' . $month); ?>
        <div class="d-flex justify-content-between small pd-line gap-2">
            <span><?= esc($l['description'] ?: '—') ?> <span class="text-muted">· <?= esc($l['ledger_name']) ?></span>
                <?php if ($l['project_id']) : ?><a href="<?= site_url('projecten/' . $l['project_id'] . '#inkoop') ?>" class="badge text-bg-primary text-decoration-none"><?= esc($l['project_number']) ?></a>
                <?php elseif ($sp === [] && $k === 'materiaal') : ?><span class="badge text-bg-warning">geen project</span><?php endif ?>
                <?php foreach ($sp as $s) : ?><a href="<?= site_url('projecten/' . $s['project_id'] . '#inkoop') ?>" class="badge text-bg-primary text-decoration-none" title="<?= esc($s['project_title'] ?? '', 'attr') ?>"><?= esc($s['project_number'] ?? '?') ?> · <?= euro($s['amount']) ?></a> <?php endforeach ?>
                <?php $rest = round((float) $l['total_excl'] - array_sum(array_column($sp, 'amount')), 2); if ($sp !== [] && abs($rest) >= 0.01) : ?><span class="badge text-bg-warning"><?= euro($rest) ?> zonder project</span><?php endif ?></span>
            <span class="d-flex align-items-center gap-2 text-nowrap"><?php if ($sp !== []) : ?><a href="<?= site_url('inkoop/regel/' . $l['id'] . '/verdelen?terug=' . urlencode($back)) ?>" class="small"><i class="bi bi-diagram-2"></i> verdeeld · wijzigen</a><?php elseif ($projects !== []) : ?><input type="hidden" name="orig[<?= (int) $l['id'] ?>]" value="<?= (int) $l['project_id'] ?>"><span class="pd-proj"><?= $projectSelect('line[' . (int) $l['id'] . ']', $l['project_id'] ? (int) $l['project_id'] : null) ?></span><?= $splitLink((int) $l['id'], $back) ?><?php endif ?><?= euro($l['total_excl']) ?></span>
        </div>
        <?php endforeach ?>
    </div>
    <?php endforeach ?>
    <?php if ($docs !== [] && $projects !== []) : ?>
    <div class="pd-save"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> Projecten opslaan</button></div>
    </form>
    <style>.pd-proj .form-select{width:13rem;padding-top:.1rem;padding-bottom:.1rem}.pd-line{align-items:center;padding:.2rem 0}.pd-save{position:sticky;bottom:0;background:var(--bs-body-bg);padding:.6rem 0;border-top:1px solid var(--bs-border-color);margin-top:.5rem}</style>
    <?php endif ?>

<?php else : ?>
    <p class="small text-muted"><?= $own ? 'Dit zijn de grootboeken uit Moneybird. Je eigen rekeningschema beheer je bij <a href="' . site_url('inkoop/instellingen#rekeningen') . '">Instellingen</a>. ' : '' ?>Bepaal per grootboek wat het is. Alleen <strong>materiaal</strong> moet op een project; kleinmateriaal (schroeven, tie-wraps …) en overige kosten niet. Grootboeken die je niet instelt worden geraden op naam (<span class="text-muted fst-italic">cursief</span>).</p>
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
