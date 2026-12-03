<?php
/**
 * @var array       $service
 * @var array       $yearly   jaar => [revenue, purchase, lines, estimated, missing]
 * @var list<array> $history  prijswijzigingen (nieuwste eerst)
 * @var ?array      $now      [revenue, purchase, subs] per jaar met prijzen van nu
 */
use App\Libraries\PriceHistory;

$s      = $service;
$pct    = static fn (float $rev, float $m) => $rev > 0 ? round($m / $rev * 100) : null;
$curM   = $s['purchase_price'] !== null ? (float) $s['price'] - (float) $s['purchase_price'] : null;
$per    = static fn (int $m) => match ($m) { 1 => 'maand', 3 => 'kwartaal', 12 => 'jaar', default => $m . ' maanden' };

// Prijsverloop: per wijziging ook de vorige waarde
$asc  = array_reverse($history);
$last = [];
$rows = [];
foreach ($asc as $h) {
    $k      = $h['entity'] . ':' . $h['entity_id'] . ':' . $h['field'];
    $h['from'] = $last[$k] ?? null;
    $h['first'] = ! array_key_exists($k, $last);
    $last[$k] = $h['value'];
    $rows[]   = $h;
}
$rows = array_reverse($rows);

// Grafiek
$chartYears = array_keys($yearly);
$maxV       = max(1, ...array_map(static fn ($c) => $c['revenue'], $yearly ?: [['revenue' => 1]]));
$W = 640; $H = 220; $padL = 8; $padB = 28; $padT = 22;
$bw = $chartYears ? min(70, ($W - $padL * 2) / count($chartYears) * 0.55) : 0;
?>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <a href="<?= site_url('diensten/marge') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Marge per jaar</a>
        <h3 class="mb-0"><?= esc($s['name']) ?></h3>
        <div class="text-muted small"><?= esc(service_type_label($s['type'])) ?> · per <?= $per((int) ($s['interval_months'] ?: 12)) ?><?= $s['supplier'] ? ' · ' . esc($s['supplier']) : '' ?></div>
    </div>
    <?php if (user_can('billing.manage')) : ?><a href="<?= site_url('diensten/' . $s['id'] . '/bewerken') ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil"></i> Dienst bewerken</a><?php endif ?>
</div>

<div class="row g-3 mb-3 km-hide">
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Verkoop nu</div><div class="tile-value"><?= euro($s['price']) ?></div><div class="tile-sub">per <?= $per((int) ($s['interval_months'] ?: 12)) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Inkoop nu</div><div class="tile-value"><?= $s['purchase_price'] !== null ? euro($s['purchase_price']) : '—' ?></div><div class="tile-sub"><?= $s['cost_pool_id'] ? 'uit kostenpool' : 'per ' . $per((int) ($s['interval_months'] ?: 12)) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile <?= $curM !== null && $curM < 0 ? 'tile-bad' : '' ?>"><div class="tile-label">Marge nu</div><div class="tile-value"><?= $curM !== null ? euro($curM) : '—' ?></div><div class="tile-sub"><?= $curM !== null && (float) $s['price'] > 0 ? $pct((float) $s['price'], $curM) . '% van de verkoop' : '' ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Per jaar (nu)</div><div class="tile-value"><?= $now ? euro($now['revenue'] - $now['purchase']) : '—' ?></div><div class="tile-sub"><?= $now ? 'marge op ' . euro($now['revenue']) . ' · ' . $now['subs'] . ' abonnementen' : 'geen actieve abonnementen' ?></div></div></div>
</div>

<div class="row g-3 km-hide">
    <div class="col-xl-7">
        <div class="card mb-3 dash-card">
            <div class="card-header">Per jaar <span class="text-muted small fw-normal">gefactureerd (factuurdatum)</span></div>
            <div class="card-body">
                <?php if ($yearly === []) : ?>
                    <div class="text-muted small">Nog niets gefactureerd voor deze dienst.</div>
                <?php else : ?>
                <svg viewBox="0 0 <?= $W ?> <?= $H ?>" class="mg-chart" role="img" aria-label="Omzet en marge per jaar">
                    <?php foreach ($chartYears as $i => $y) : $c = $yearly[$y]; $m = $c['revenue'] - $c['purchase'];
                        $slot = ($W - $padL * 2) / count($chartYears); $x = $padL + $slot * $i + ($slot - $bw) / 2;
                        $hR = ($H - $padB - $padT) * $c['revenue'] / $maxV; $hM = ($H - $padB - $padT) * max(0, $m) / $maxV; ?>
                        <rect x="<?= round($x, 1) ?>" y="<?= round($H - $padB - $hR, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hR, 1) ?>" rx="4" class="mg-rev"><title><?= $y ?>: omzet <?= euro($c['revenue']) ?></title></rect>
                        <rect x="<?= round($x, 1) ?>" y="<?= round($H - $padB - $hM, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hM, 1) ?>" rx="4" class="mg-mar"><title><?= $y ?>: marge <?= euro($m) ?></title></rect>
                        <text x="<?= round($x + $bw / 2, 1) ?>" y="<?= round($H - $padB - $hR - 6, 1) ?>" text-anchor="middle" class="mg-lbl"><?= $pct($c['revenue'], $m) !== null ? $pct($c['revenue'], $m) . '%' : '' ?><?= $c['estimated'] ? '*' : '' ?></text>
                        <text x="<?= round($x + $bw / 2, 1) ?>" y="<?= $H - 8 ?>" text-anchor="middle" class="mg-year"><?= $y ?></text>
                    <?php endforeach ?>
                </svg>
                <div class="small text-muted d-flex gap-3"><span><span class="mg-key mg-rev"></span> omzet</span><span><span class="mg-key mg-mar"></span> marge</span><span>% = marge van de omzet</span></div>

                <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0 mg-years">
                    <thead><tr><th>Jaar</th><th class="text-end">Regels</th><th class="text-end">Omzet</th><th class="text-end">Inkoop</th><th class="text-end">Marge</th><th class="text-end">%</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach (array_reverse($chartYears) as $y) : $c = $yearly[$y]; $m = $c['revenue'] - $c['purchase']; ?>
                    <tr>
                        <td class="fw-semibold"><?= $y ?></td>
                        <td class="text-end"><?= (int) $c['lines'] ?></td>
                        <td class="text-end"><?= euro($c['revenue']) ?></td>
                        <td class="text-end"><?= euro($c['purchase']) ?><?= $c['estimated'] ? '<sup>*</sup>' : ($c['manual'] ? ' <i class="bi bi-check2 text-success" title="Inkoop door jou ingevuld"></i>' : '') ?></td>
                        <td class="text-end <?= $m < 0 ? 'text-danger' : '' ?>"><?= euro($m) ?></td>
                        <td class="text-end"><?= $pct($c['revenue'], $m) !== null ? $pct($c['revenue'], $m) . '%' : '—' ?></td>
                        <td class="text-end">
                            <?php if (($c['estimated'] || $c['manual']) && user_can('billing.manage')) : ?>
                            <form method="post" action="<?= site_url('diensten/' . $s['id'] . '/marge/schatting') ?>" class="d-inline-flex gap-1 align-items-center">
                                <?= csrf_field() ?><input type="hidden" name="year" value="<?= $y ?>">
                                <input name="purchase" class="form-control form-control-sm" style="width:90px" placeholder="inkoop" inputmode="decimal" aria-label="Inkoop per eenheid in <?= $y ?>" title="Inkoop per eenheid (per <?= $per((int) ($s['interval_months'] ?: 12)) ?>) in <?= $y ?>">
                                <button class="btn btn-sm btn-outline-primary text-nowrap">Zet</button>
                            </form>
                            <?php endif ?>
                        </td>
                    </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
                </div>
                <?php if (array_sum(array_column($yearly, 'estimated')) + array_sum(array_column($yearly, 'manual')) > 0) : ?>
                    <div class="form-text">* Geschat: gefactureerd vóór de prijsgeschiedenis, met de inkoopprijs van nu. Vul per jaar de inkoop per eenheid in om het te corrigeren (<i class="bi bi-check2 text-success"></i> = door jou ingevuld, nog aan te passen).</div>
                <?php endif ?>
                <?php endif ?>
            </div>
        </div>
    </div>

    <div class="col-xl-5">
        <div class="card mb-3 dash-card">
            <div class="card-header">Prijsverloop</div>
            <?php if ($rows === []) : ?>
                <div class="card-body text-muted small">Nog geen prijzen vastgelegd.</div>
            <?php else : ?>
            <ul class="ph-list">
                <?php foreach ($rows as $h) : $v = $h['value'] !== null ? (float) $h['value'] : null; $f = $h['from'] !== null ? (float) $h['from'] : null; ?>
                <li>
                    <span class="ph-date"><?= date('d-m-Y', strtotime($h['valid_from'])) ?></span>
                    <span class="ph-main">
                        <span class="ph-what"><?= PriceHistory::FIELDS[$h['field']] ?? esc($h['field']) ?></span>
                        <?php if ($h['first']) : ?>
                            <?= $v !== null ? euro($v) : '—' ?>
                        <?php else : ?>
                            <span class="text-muted"><?= $f !== null ? euro($f) : '—' ?></span> → <strong><?= $v !== null ? euro($v) : '—' ?></strong>
                            <?php if ($f !== null && $v !== null && $f > 0) : $d = round(($v - $f) / $f * 100, 1); ?>
                                <span class="ph-delta <?= ($h['field'] === 'purchase_price') === ($d > 0) ? 'bad' : 'good' ?>"><?= $d > 0 ? '+' : '' ?><?= str_replace('.', ',', (string) $d) ?>%</span>
                            <?php endif ?>
                        <?php endif ?>
                        <span class="ph-src"><?= esc($h['label']) ?> · <?= esc(PriceHistory::SOURCES[$h['source']] ?? $h['source']) ?></span>
                    </span>
                </li>
                <?php endforeach ?>
            </ul>
            <?php endif ?>
        </div>
    </div>
</div>
