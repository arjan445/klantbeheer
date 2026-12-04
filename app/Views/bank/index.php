<?php
/**
 * @var string      $tab
 * @var list<array> $rows
 * @var list<array> $accounts
 * @var int         $account
 * @var array       $sales      id => factuur
 * @var array       $purch      id => inkoopdocument
 * @var list<array> $openSales
 * @var list<array> $openPurch
 * @var array       $counts
 * @var bool        $connected
 * @var ?string     $syncedAt
 * @var array       $ledgers   code => rekening
 */
use App\Controllers\BankController;
use App\Libraries\Invoices;

$manage = user_can('billing.manage');
$ret    = current_url() . '?' . http_build_query(array_filter(['tab' => $tab, 'rekening' => $account ?: null]));
$target = static function (?string $type, ?int $id) use ($sales, $purch): string {
    if ($type === 'verkoop' && isset($sales[$id])) {
        $i = $sales[$id];

        return '<a href="' . site_url('facturen/' . $id) . '">Factuur ' . esc($i['number']) . '</a> <span class="text-muted">· ' . esc($i['cust_name']) . ' · ' . euro($i['total_incl']) . '</span>';
    }
    if ($type === 'inkoop' && isset($purch[$id])) {
        $d = $purch[$id];
        $url = $d['review'] !== null ? site_url('inkoop/document/' . $id) : site_url('inkoop?tab=alles&maand=' . substr((string) $d['date'], 0, 7));

        return '<a href="' . $url . '">' . esc($d['supplier_name'] ?: 'Inkoop') . ($d['reference'] ? ' ' . esc($d['reference']) : '') . '</a> <span class="text-muted">· ' . ($d['date'] ? datum($d['date']) . ' · ' : '') . euro($d['total_incl']) . '</span>';
    }

    return $type === 'genegeerd' ? '<span class="text-muted">niet te koppelen</span>' : '';
};
$total = array_sum(array_map(static fn ($a) => $a['active'] ? (float) $a['balance'] : 0, $accounts));
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h3 class="mb-0">Bank</h3>
        <div class="text-muted small">bunq, alleen lezen. Ontvangsten worden gekoppeld aan verkoopfacturen, betalingen aan inkoop.<?= $syncedAt ? ' Laatst opgehaald ' . date('d-m-Y H:i', strtotime($syncedAt)) . '.' : '' ?></div>
    </div>
    <div class="d-flex gap-2">
        <?php if ($manage) : ?><a href="<?= site_url('bank/instellingen') ?>" class="btn btn-outline-secondary"><i class="bi bi-gear"></i> Instellingen</a><?php endif ?>
        <?php if ($manage && $connected) : ?><form method="post" action="<?= site_url('bank/ophalen') ?>" onsubmit="this.querySelector('button').disabled=true"><?= csrf_field() ?><button class="btn btn-primary"><i class="bi bi-arrow-repeat"></i> Ophalen</button></form><?php endif ?>
    </div>
</div>

<?php if (! $connected) : ?>
<div class="alert alert-info">bunq is nog niet verbonden. <a href="<?= site_url('bank/instellingen') ?>">Verbind bunq met een API-sleutel</a> (alleen lezen: klantbeheer kan geen betalingen doen).</div>
<?php endif ?>

<?php if ($accounts) : ?>
<div class="row g-3 mb-3">
    <?php foreach ($accounts as $a) : if (! $a['active']) { continue; } ?>
    <div class="col-6 col-lg-3"><a class="tile <?= $account === (int) $a['id'] ? 'tile-good' : '' ?>" href="<?= site_url('bank?tab=' . $tab . ($account === (int) $a['id'] ? '' : '&rekening=' . $a['id'])) ?>">
        <div class="tile-label"><?= esc($a['name']) ?></div><div class="tile-value"><?= euro($a['balance']) ?></div><div class="tile-sub mono"><?= esc($a['iban']) ?></div></a></div>
    <?php endforeach ?>
    <?php if (count(array_filter($accounts, static fn ($a) => $a['active'])) > 1) : ?><div class="col-6 col-lg-3"><div class="tile"><div class="tile-label">Totaal</div><div class="tile-value"><?= euro($total) ?></div><div class="tile-sub">alle actieve rekeningen</div></div></div><?php endif ?>
</div>
<?php endif ?>

<ul class="nav nav-pills small mb-2">
    <?php foreach (BankController::TABS as $k => $l) : ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= site_url('bank?tab=' . $k . ($account ? '&rekening=' . $account : '')) ?>"><?= $l ?><?= $k === 'open' && $counts['open'] ? ' <span class="badge text-bg-light">' . $counts['open'] . '</span>' : '' ?></a></li>
    <?php endforeach ?>
</ul>
<?php if ($tab === 'open' && $counts['suggest']) : ?><div class="small text-muted mb-2"><i class="bi bi-lightbulb text-warning"></i> <?= $counts['suggest'] ?> voorstel<?= $counts['suggest'] === 1 ? '' : 'len' ?> staan bovenaan: controleer en bevestig.</div><?php endif ?>

<div class="card"><div class="card-body p-0"><div class="table-responsive">
<table class="table align-middle mb-0 bank-table">
    <thead><tr><th>Datum</th><th>Tegenpartij</th><th>Omschrijving</th><th class="text-end">Bedrag</th><th style="min-width:300px">Koppeling</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r) : $in = (float) $r['amount'] > 0; ?>
    <tr class="<?= $r['suggest_type'] && ! $r['match_type'] ? 'bank-suggest' : '' ?>">
        <td class="small text-nowrap"><?= datum($r['date']) ?></td>
        <td class="small"><?= esc($r['counterparty'] ?: '—') ?><div class="text-muted mono"><?= esc($r['counterparty_iban']) ?></div></td>
        <td class="small bank-desc"><?= esc($r['description']) ?></td>
        <td class="text-end text-nowrap fw-semibold <?= $in ? 'text-success' : '' ?>"><?= ($in ? '+ ' : '') . euro($r['amount']) ?></td>
        <td class="small">
            <?php if ($r['match_type']) : ?>
                <div class="d-flex justify-content-between gap-2 align-items-center"><span><i class="bi bi-link-45deg text-success"></i> <?= $r['match_type'] === 'grootboek' ? 'Geboekt op <span class="mono">' . esc($r['ledger_code']) . '</span> ' . esc($ledgers[$r['ledger_code']]['name'] ?? '') : $target($r['match_type'], $r['match_id'] ? (int) $r['match_id'] : null) ?><?= $r['match_by'] === 'auto' ? ' <span class="badge text-bg-light">auto</span>' : '' ?></span>
                <?php if ($manage) : ?><form method="post" action="<?= site_url('bank/' . $r['id'] . '/los') ?>" onsubmit="return confirm('Koppeling ongedaan maken? Bij een verkoopfactuur wordt de betaling weer verwijderd.')"><?= csrf_field() ?><input type="hidden" name="return" value="<?= esc($ret, 'attr') ?>"><button class="btn btn-sm btn-link text-muted p-0" title="Loskoppelen"><i class="bi bi-x-lg"></i></button></form><?php endif ?></div>
            <?php elseif ($manage) : ?>
                <?php if ($r['suggest_type']) : ?>
                <form method="post" action="<?= site_url('bank/' . $r['id'] . '/koppelen') ?>" class="d-flex gap-2 align-items-center mb-1"><?= csrf_field() ?><input type="hidden" name="return" value="<?= esc($ret, 'attr') ?>">
                    <span class="flex-grow-1"><i class="bi bi-lightbulb text-warning"></i> <?= $target($r['suggest_type'], (int) $r['suggest_id']) ?> <span class="text-muted">(<?= esc($r['suggest_why']) ?>)</span></span>
                    <button class="btn btn-sm btn-success text-nowrap">Bevestigen</button></form>
                <?php endif ?>
                <form method="post" action="<?= site_url('bank/' . $r['id'] . '/koppelen') ?>" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="return" value="<?= esc($ret, 'attr') ?>">
                    <select name="target" class="form-select form-select-sm" aria-label="Koppelen aan">
                        <option value=""><?= $r['suggest_type'] ? 'of iets anders…' : 'Koppelen aan…' ?></option>
                        <?php if ($in) : ?>
                            <?php foreach ($openSales as $i) : if ($i['kind'] !== 'factuur' || Invoices::openAmount($i) <= 0) { continue; } ?><option value="verkoop:<?= (int) $i['id'] ?>" <?= abs(Invoices::openAmount($i) - (float) $r['amount']) < 0.005 ? 'class="fw-bold"' : '' ?>><?= esc($i['number'] . ' · ' . $i['cust_name'] . ' · open ' . euro(Invoices::openAmount($i))) ?></option><?php endforeach ?>
                        <?php else : ?>
                            <?php foreach ($openSales as $i) : if ($i['kind'] !== 'creditnota' || Invoices::openAmount($i) >= 0) { continue; } ?><option value="verkoop:<?= (int) $i['id'] ?>"><?= esc('Terugbetaling creditnota ' . $i['number'] . ' · ' . $i['cust_name'] . ' · ' . euro(-Invoices::openAmount($i))) ?></option><?php endforeach ?>
                            <?php foreach ($openPurch as $d) : ?><option value="inkoop:<?= (int) $d['id'] ?>"><?= esc(($d['supplier_name'] ?: '?') . ($d['reference'] ? ' ' . $d['reference'] : '') . ' · ' . ($d['date'] ? datum($d['date']) : '') . ' · ' . euro($d['total_incl'])) ?></option><?php endforeach ?>
                        <?php endif ?>
                    </select>
                    <button class="btn btn-sm btn-outline-primary">Koppel</button>
                </form>
                <form method="post" action="<?= site_url('bank/' . $r['id'] . '/rekening') ?>" class="d-flex gap-1 mt-1"><?= csrf_field() ?><input type="hidden" name="return" value="<?= esc($ret, 'attr') ?>">
                    <select name="ledger" class="form-select form-select-sm" aria-label="Boeken op rekening">
                        <option value="">of boeken op rekening… (bankkosten, privé, btw, …)</option>
                        <?php foreach ($ledgers as $c => $lg) : if (in_array($c, ['1300', '1100', '2999'], true)) { continue; } ?><option value="<?= esc($c, 'attr') ?>"><?= esc($c . ' ' . $lg['name']) ?></option><?php endforeach ?>
                    </select>
                    <button class="btn btn-sm btn-outline-secondary">Boek</button>
                </form>
            <?php endif ?>
        </td>
    </tr>
    <?php endforeach ?>
    <?php if ($rows === []) : ?><tr><td colspan="5" class="text-muted p-3"><?= $tab === 'open' ? 'Alles is gekoppeld.' : 'Geen mutaties.' ?></td></tr><?php endif ?>
    </tbody>
</table>
</div></div></div>
