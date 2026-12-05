<?php
/** @var array $c  tabel => aantal */
use App\Libraries\CustomerMerge;

$parts = [];
foreach ($c as $t => $n) {
    if ($t !== 'vault_log' && $n > 0) {
        $parts[] = $n . ' ' . (CustomerMerge::LABELS[$t] ?? $t);
    }
}
echo $parts ? esc(implode(' · ', $parts)) : '<span class="text-muted">niets gekoppeld</span>';
