<?php
/**
 * @var string      $from
 * @var string      $to
 * @var int         $year
 * @var string      $dagboek
 * @var list<array> $entries
 * @var array       $lines       entry-ID => regels
 * @var array       $acc
 * @var array       $unbalanced  entry-ID => verschil
 */
use App\Controllers\AccountingController;
use App\Libraries\Journal;

$q = static fn (array $extra) => site_url('boekhouding/journaal?' . http_build_query(array_merge(['van' => $from, 'tot' => $to, 'dagboek' => $dagboek], $extra)));
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <ul class="nav nav-pills small">
        <li class="nav-item"><a class="nav-link <?= $dagboek === '' ? 'active' : '' ?>" href="<?= $q(['dagboek' => '']) ?>">Alle</a></li>
        <?php foreach (Journal::JOURNALS as $k => $l) : ?><li class="nav-item"><a class="nav-link <?= $dagboek === $k ? 'active' : '' ?>" href="<?= $q(['dagboek' => $k]) ?>"><?= $l ?></a></li><?php endforeach ?>
    </ul>
    <form method="get" class="d-flex gap-2 align-items-center small">
        <input type="hidden" name="dagboek" value="<?= esc($dagboek, 'attr') ?>">
        <input type="date" name="van" value="<?= esc($from, 'attr') ?>" class="form-control form-control-sm" style="width:auto" aria-label="Van">
        <input type="date" name="tot" value="<?= esc($to, 'attr') ?>" class="form-control form-control-sm" style="width:auto" aria-label="Tot en met">
        <button class="btn btn-sm btn-outline-primary">Tonen</button>
    </form>
</div>

<?php foreach ($entries as $e) : $url = AccountingController::sourceUrl($e); $lock = Journal::isLocked($e['date']); ?>
<div class="card mb-2 je-card <?= isset($unbalanced[$e['id']]) ? 'border-danger' : '' ?>">
    <div class="card-header d-flex justify-content-between gap-2 flex-wrap small">
        <span><span class="text-muted"><?= datum($e['date']) ?> · <?= esc(Journal::JOURNALS[$e['journal']] ?? $e['journal']) ?> · #<?= (int) $e['id'] ?></span>
            <?= $url ? '<a href="' . $url . '" class="fw-semibold">' . esc($e['description']) . '</a>' : '<span class="fw-semibold">' . esc($e['description']) . '</span>' ?>
            <?= $e['late'] ? ' <span class="badge text-bg-warning" title="Document kwam binnen na het afsluiten; geboekt in de eerste open periode">na afsluiten</span>' : '' ?>
            <?= $e['source'] === null ? ' <span class="badge text-bg-light">handmatig</span>' : '' ?></span>
        <span><?= $lock ? '<i class="bi bi-lock text-muted" title="Afgesloten periode"></i>' : '' ?><?= isset($unbalanced[$e['id']]) ? ' <span class="text-danger">verschil ' . euro($unbalanced[$e['id']]) . '</span>' : '' ?></span>
    </div>
    <table class="table table-sm mb-0 acc-table je-lines">
        <?php foreach ($lines[(int) $e['id']] ?? [] as $l) : $a = (float) $l['amount']; ?>
        <tr><td class="<?= $a < 0 ? 'ps-4' : '' ?>"><span class="mono"><?= esc($l['account_code']) ?></span> <?= esc($acc[$l['account_code']]['name'] ?? '?') ?><?= $l['description'] ? ' <span class="text-muted small">· ' . esc($l['description']) . '</span>' : '' ?><?= $l['vat_box'] ? ' <span class="badge text-bg-light">' . esc($l['vat_box']) . '</span>' : '' ?></td>
            <td class="text-end" style="width:120px"><?= $a > 0 ? euro($a) : '' ?></td><td class="text-end" style="width:120px"><?= $a < 0 ? euro(-$a) : '' ?></td></tr>
        <?php endforeach ?>
    </table>
</div>
<?php endforeach ?>
<?php if ($entries === []) : ?><div class="card card-body text-muted">Geen boekingen in deze periode.</div><?php endif ?>
<?php if (count($entries) >= 500) : ?><div class="small text-muted mt-2">De eerste 500 boekingen; kies een kortere periode.</div><?php endif ?>
