<?php
/**
 * Statusbalk in Odoo-stijl (pijltjes). Wordt door app.js naar de besturingsbalk verplaatst.
 *
 * @var array<string,string> $stages  sleutel => label, in volgorde
 * @var string               $current
 * @var array<string,string> $bad     eindstatussen die alleen getoond worden als ze actueel zijn (sleutel => label)
 * @var bool                 $danger  huidige stap rood (bijv. te laat)
 */
$bad ??= [];
$danger ??= false;
$keys = array_keys($stages);
$pos  = array_search($current, $keys, true);
$list = $stages;
if (isset($bad[$current])) {
    $list = array_slice($stages, 0, max(1, count($stages) - 1), true) + [$current => $bad[$current]];
    $pos  = count($list) - 1;
}
?>
<div class="o-statusbar-wrap"><div class="o-statusbar" role="list" aria-label="Status">
    <?php $i = 0; foreach ($list as $k => $label) : $cls = $k === $current ? (isset($bad[$k]) || $danger ? 'current bad' : 'current') : ($pos !== false && $i < $pos ? 'done' : ''); ?>
        <span class="o-stage <?= $cls ?>" role="listitem"<?= $k === $current ? ' aria-current="step"' : '' ?>><?= esc($label) ?></span>
    <?php $i++; endforeach ?>
</div></div>
