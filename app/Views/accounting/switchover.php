<?php
/**
 * @var array $items  groep => lijst [title, ok, detail, url, action, actionLabel]
 * @var bool  $off
 */
$groups = [
    'gegevens' => ['1', 'Gegevens overnemen', 'Alles uit Moneybird in klantbeheer, sluitend op de bank.'],
    'btw'      => ['2', 'Btw vergelijken en afsluiten', 'Per kwartaal: klopt de aangifte uit klantbeheer met wat je bij de Belastingdienst hebt ingediend?'],
    'zelf'     => ['3', 'Zelf doen wat Moneybird deed', 'Factureren, offertes, inkoop en bank vanuit klantbeheer.'],
    'uit'      => ['4', 'Moneybird uitzetten', 'Als alles hierboven groen is.'],
];
$all  = array_merge(...array_values($items));
$done = count(array_filter($all, static fn ($i) => $i['ok']));
$pct  = $all ? round($done / count($all) * 100) : 0;
?>
<?= view('accounting/_nav', ['tab' => $tab, 'start' => $start, 'locked' => $locked]) ?>

<div class="card mb-3"><div class="card-body d-flex align-items-center gap-3 flex-wrap">
    <div class="flex-grow-1">
        <div class="fw-semibold">Overstap van Moneybird: <?= $done ?> van <?= count($all) ?> klaar</div>
        <div class="progress mt-1" style="height:8px"><div class="progress-bar <?= $pct === 100 ? 'bg-success' : '' ?>" style="width:<?= $pct ?>%"></div></div>
    </div>
    <span class="badge <?= $off ? 'text-bg-success' : 'text-bg-secondary' ?> fs-6"><?= $off ? 'Moneybird staat uit' : 'Moneybird staat aan' ?></span>
</div></div>

<?php foreach ($groups as $g => [$n, $title, $sub]) : if (empty($items[$g])) { continue; } ?>
<div class="card mb-3 so-card">
    <div class="card-header"><span class="so-num"><?= $n ?></span> <?= $title ?> <span class="small text-muted fw-normal">· <?= $sub ?></span></div>
    <ul class="list-group list-group-flush">
    <?php foreach ($items[$g] as $i) : ?>
        <li class="list-group-item d-flex gap-3 align-items-start">
            <span class="so-icon"><?= $i['ok'] ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-circle text-muted"></i>' ?></span>
            <div class="flex-grow-1">
                <div class="fw-semibold"><?= esc($i['title']) ?></div>
                <div class="small text-muted"><?= esc($i['detail']) ?></div>
            </div>
            <div class="d-flex gap-2 flex-wrap justify-content-end">
                <?php if ($i['action'] && user_can('billing.manage')) : ?>
                <form method="post" action="<?= site_url('boekhouding/overstap') ?>" <?= $i['action'] === 'mbOff' ? 'onsubmit="return confirm(\'Moneybird uitzetten? Er gaat dan niets meer naar of uit Moneybird. Terugzetten kan altijd.\')"' : '' ?>><?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= esc($i['action'], 'attr') ?>">
                    <button class="btn btn-sm <?= $i['action'] === 'mbOff' ? 'btn-danger' : 'btn-outline-primary' ?> text-nowrap"><?= esc($i['actionLabel']) ?></button>
                </form>
                <?php endif ?>
                <?php if ($i['url']) : ?><a href="<?= $i['url'] ?>" class="btn btn-sm btn-outline-secondary text-nowrap">Openen</a><?php endif ?>
            </div>
        </li>
    <?php endforeach ?>
    </ul>
</div>
<?php endforeach ?>
<div class="small text-muted mb-4">Moneybird zelf opzeggen doe je pas als alles groen is en je accountant de auditfile van het laatste Moneybird-jaar heeft ontvangen. Je kunt een periode parallel laten lopen: zolang Moneybird aan staat, werkt alles zoals nu.</div>
