<?php
/**
 * @var list<array> $deb  open verkoopfacturen
 * @var list<array> $cre  onbetaalde inkoop
 * @var float       $ledgerDeb
 * @var float       $ledgerCre
 */
use App\Libraries\Invoices;

$age = static function (?string $due): array {
    if (! $due) {
        return ['', ''];
    }
    $d = (int) floor((time() - strtotime($due)) / 86400);

    return $d > 0 ? [$d . ' dagen over', $d > 30 ? 'text-danger' : 'text-warning'] : ['vervalt ' . datum($due), 'text-muted'];
};
$sumDeb = array_sum(array_map(static fn ($i) => Invoices::openAmount($i), $deb));
$sumCre = array_sum(array_map(static fn ($d) => (float) $d['total_incl'] - (float) ($d['paid_total'] ?? 0), $cre));
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>
<div class="row g-3">
    <div class="col-xl-6">
        <div class="card mb-3"><div class="card-header d-flex justify-content-between"><span>Debiteuren · te ontvangen</span><strong><?= euro($sumDeb) ?></strong></div>
        <div class="table-responsive"><table class="table table-sm mb-0 acc-table">
            <?php foreach ($deb as $i) : [$t, $c] = $age($i['kind'] === 'factuur' ? $i['due_date'] : null); ?>
            <tr><td class="text-nowrap"><a href="<?= site_url('facturen/' . $i['id']) ?>"><?= esc($i['number']) ?></a></td><td class="small"><?= esc($i['cust_name']) ?></td><td class="small <?= $c ?>"><?= $t ?></td><td class="text-end"><?= euro(Invoices::openAmount($i)) ?></td></tr>
            <?php endforeach ?>
            <?php if ($deb === []) : ?><tr><td class="text-muted">Niets open.</td></tr><?php endif ?>
        </table></div>
        <div class="card-footer bg-white small text-muted">Saldo 1300 Debiteuren in het grootboek: <?= euro($ledgerDeb) ?><?= abs($ledgerDeb - $sumDeb) >= 0.01 ? ' <span class="text-warning">(wijkt af: facturen van vóór de startdatum of uit Moneybird staan alleen in de beginbalans)</span>' : ' <i class="bi bi-check2 text-success"></i>' ?></div></div>
    </div>
    <div class="col-xl-6">
        <div class="card mb-3"><div class="card-header d-flex justify-content-between"><span>Crediteuren · te betalen</span><strong><?= euro($sumCre) ?></strong></div>
        <div class="table-responsive"><table class="table table-sm mb-0 acc-table">
            <?php foreach ($cre as $d) : [$t, $c] = $age($d['due_date']); $url = ($d['review'] ?? null) !== null ? site_url('inkoop/document/' . $d['id']) : site_url('inkoop?tab=alles&maand=' . substr((string) $d['date'], 0, 7)); ?>
            <tr><td class="small text-nowrap"><?= $d['date'] ? datum($d['date']) : '' ?></td><td class="small"><a href="<?= $url ?>"><?= esc($d['supplier_name'] ?: '?') ?></a><?= $d['reference'] ? ' <span class="text-muted">' . esc($d['reference']) . '</span>' : '' ?></td><td class="small <?= $c ?>"><?= $t ?></td><td class="text-end"><?= euro((float) $d['total_incl'] - (float) ($d['paid_total'] ?? 0)) ?></td></tr>
            <?php endforeach ?>
            <?php if ($cre === []) : ?><tr><td class="text-muted">Niets open.</td></tr><?php endif ?>
        </table></div>
        <div class="card-footer bg-white small text-muted">Saldo 1600 Crediteuren in het grootboek: <?= euro($ledgerCre) ?>. Inkoop die uit Moneybird komt en daar als betaald staat, telt hier niet mee; koppel de bijbehorende bankbetaling op 1600.</div></div>
    </div>
</div>
