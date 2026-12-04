<?php
/** Jaarkeuze: @var int $year  @var string $base (url) */
$years = range((int) date('Y'), max(2024, (int) substr(\App\Libraries\Journal::start(), 0, 4) - 1));
?>
<select class="form-select form-select-sm" style="width:auto" onchange="location.href='<?= esc($base, 'js') ?>' + (<?= json_encode(str_contains($base, '?')) ?> ? '&' : '?') + 'jaar=' + this.value" aria-label="Boekjaar">
    <?php foreach ($years as $y) : ?><option <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach ?>
</select>
