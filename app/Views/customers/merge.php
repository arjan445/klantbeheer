<?php
/**
 * @var int         $keep
 * @var list<int>   $drops
 * @var array       $customers  id => klant
 * @var array       $counts
 * @var list<array> $all        alle klanten (voor de keuzelijst)
 */
use App\Libraries\CustomerMerge;

$cols = array_merge([$keep], $drops);
$qs   = static fn (int $k, array $d) => site_url('klanten/samenvoegen?' . http_build_query(['houd' => $k, 'met' => array_values($d)]));
?>
<a href="<?= site_url('klanten/dubbel') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Dubbele klanten</a>
<h3 class="mb-1">Klanten samenvoegen</h3>
<p class="small text-muted mb-3">Alles van de andere klant(en) gaat naar <strong><?= esc($customers[$keep]['name']) ?></strong>: locaties, apparaten, abonnementen, domeinen, offertes, projecten, uren, facturen en taken. Kies per veld welke gegevens blijven. Moneybird-contacten worden onthouden, zodat een import de dubbele klant niet opnieuw aanmaakt.</p>

<form method="get" action="<?= site_url('klanten/samenvoegen') ?>" class="card mb-3"><div class="card-body d-flex gap-2 align-items-center flex-wrap">
    <input type="hidden" name="houd" value="<?= $keep ?>">
    <?php foreach ($drops as $d) : ?><input type="hidden" name="met[]" value="<?= $d ?>"><?php endforeach ?>
    <span class="small">Klant toevoegen om samen te voegen:</span>
    <div style="min-width:280px;flex:1 1 280px"><select name="met[]" class="form-select form-select-sm" data-customer-picker aria-label="Klant toevoegen">
        <option value="">Kies een klant…</option>
        <?php foreach ($all as $c) : if (in_array((int) $c['id'], $cols, true)) { continue; } ?>
            <option value="<?= $c['id'] ?>"><?= esc($c['name'] . ($c['city'] ? ' (' . $c['city'] . ')' : '') . ($c['active'] ? '' : ' · inactief')) ?></option>
        <?php endforeach ?>
    </select></div>
    <button class="btn btn-sm btn-outline-primary">Toevoegen</button>
</div></form>

<?php if ($drops) : ?>
<form method="post" action="<?= site_url('klanten/samenvoegen') ?>" onsubmit="return confirm('Samenvoegen? Dit kan niet ongedaan worden gemaakt.')"><?= csrf_field() ?>
<input type="hidden" name="keep" value="<?= $keep ?>">
<?php foreach ($drops as $d) : ?><input type="hidden" name="drops[]" value="<?= $d ?>"><?php endforeach ?>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0 align-middle merge-table">
    <thead><tr><th style="width:150px"></th>
    <?php foreach ($cols as $i => $id) : $c = $customers[$id]; ?>
        <th class="<?= $i === 0 ? 'table-success' : '' ?>">
            <div class="small text-uppercase <?= $i === 0 ? 'text-success' : 'text-muted' ?>"><?= $i === 0 ? 'Blijft' : 'Gaat erin op' ?></div>
            <a href="<?= site_url('klanten/' . $id) ?>" target="_blank" class="text-reset"><?= esc($c['name']) ?></a> <span class="small text-muted fw-normal">#<?= $id ?></span>
            <?= $c['active'] ? '' : '<span class="badge text-bg-secondary">inactief</span>' ?>
            <div class="fw-normal small mt-1">
                <?php if ($i > 0) : ?><a href="<?= $qs($id, array_merge([$keep], array_diff($drops, [$id]))) ?>">Deze laten blijven</a> · <a href="<?= $qs($keep, array_diff($drops, [$id])) ?>" class="text-muted">weghalen</a><?php endif ?>
            </div>
        </th>
    <?php endforeach ?>
    </tr></thead>
    <tbody>
    <?php foreach (CustomerMerge::FIELDS as $f => $label) :
        $vals = [];
        foreach ($cols as $id) {
            $vals[$id] = $f === 'adres' ? CustomerMerge::addressText($customers[$id]) : trim((string) $customers[$id][$f]);
        }
        $filled = array_filter($vals, static fn ($v) => $v !== '');
        if (! $filled) {
            continue;
        }
        $same = count(array_unique(array_map('mb_strtolower', $filled))) === 1;
        $def  = $f === 'adres' ? CustomerMerge::bestAddress(array_map(static fn ($i) => $customers[$i], $cols)) : ($vals[$keep] !== '' ? $keep : array_key_first($filled));
    ?>
        <tr><th class="small text-muted fw-normal"><?= $label ?></th>
        <?php foreach ($cols as $i => $id) : $v = $vals[$id]; ?>
            <td class="<?= $i === 0 ? 'table-success' : '' ?>">
            <?php if ($v === '') : ?><span class="text-muted">—</span>
            <?php elseif ($same) : ?><?= esc($v) ?>
            <?php else : ?>
                <div class="form-check mb-0"><input class="form-check-input" type="radio" name="f_<?= $f ?>" value="<?= $id ?>" id="f_<?= $f ?>_<?= $id ?>" <?= $def === $id ? 'checked' : '' ?>>
                <label class="form-check-label" for="f_<?= $f ?>_<?= $id ?>"><?= esc($v) ?></label></div>
            <?php endif ?>
            </td>
        <?php endforeach ?>
        </tr>
    <?php endforeach ?>
    <tr><th class="small text-muted fw-normal">Notities</th>
        <?php foreach ($cols as $i => $id) : ?><td class="small <?= $i === 0 ? 'table-success' : '' ?>"><?= nl2br(esc(mb_strimwidth((string) $customers[$id]['notes'], 0, 160, '…'))) ?: '<span class="text-muted">—</span>' ?></td><?php endforeach ?></tr>
    <tr><th class="small text-muted fw-normal">Gekoppeld</th>
        <?php foreach ($cols as $i => $id) : ?><td class="small <?= $i === 0 ? 'table-success' : '' ?>"><?= view('customers/_mergecounts', ['c' => $counts[$id] ?? []]) ?></td><?php endforeach ?></tr>
    </tbody>
</table></div>
<div class="card-footer bg-white small text-muted">Notities worden samengevoegd. Locaties met hetzelfde adres (postcode + huisnummer) worden één locatie. De klant blijft actief als één van de klanten actief was. Oude links naar een samengevoegde klant gaan voortaan naar deze klant.</div>
</div>
<button class="btn btn-primary mb-4"><i class="bi bi-intersect"></i> <?= count($drops) + 1 ?> klanten samenvoegen tot één</button>
</form>
<?php else : ?>
<div class="text-muted small">Kies hierboven de klant die in <strong><?= esc($customers[$keep]['name']) ?></strong> moet opgaan.</div>
<?php endif ?>
