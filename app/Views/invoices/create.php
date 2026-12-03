<?php
/**
 * @var list<array> $customers
 * @var ?int        $customerId
 * @var ?int        $projectId
 * @var list<array> $projects
 */
$byCustomer = [];
foreach ($projects as $p) {
    $byCustomer[$p['customer_id']][] = ['id' => (int) $p['id'], 'label' => $p['number'] . ' · ' . $p['title']];
}
?>
<a href="<?= site_url('facturen') ?>" class="small text-muted"><i class="bi bi-arrow-left"></i> Facturen</a>
<h3 class="mb-3">Nieuwe factuur</h3>
<form method="post" class="card col-lg-7"><div class="card-body"><?= csrf_field() ?>
    <div class="mb-3"><label class="form-label" for="inv-customer">Klant *</label>
        <select name="customer_id" id="inv-customer" class="form-select" required>
            <option value="">Kies een klant…</option>
            <?php foreach ($customers as $c) : ?><option value="<?= (int) $c['id'] ?>" <?= $customerId === (int) $c['id'] ? 'selected' : '' ?>><?= esc($c['name']) ?></option><?php endforeach ?>
        </select></div>
    <div class="mb-3" id="inv-project-wrap"><label class="form-label" for="inv-project">Project</label>
        <select name="project_id" id="inv-project" class="form-select"></select></div>
    <div class="mb-3"><label class="form-label">Omschrijving</label><input name="title" class="form-control" placeholder="Bijv. Installatie camerasysteem, Werkzaamheden november"></div>
    <button class="btn btn-primary">Concept maken en regels invullen</button>
    <div class="form-text mt-2">Facturen uit uren, abonnementen of een offerte maak je sneller via <a href="<?= site_url('facturen/uren') ?>">Uren factureren</a>, <a href="<?= site_url('facturatie') ?>">Abonnementen</a> of de knop op de offerte.</div>
</div></form>
<script>
(() => {
    const projects = <?= json_encode($byCustomer, JSON_UNESCAPED_UNICODE) ?>;
    const cust = document.getElementById('inv-customer'), sel = document.getElementById('inv-project'), wrap = document.getElementById('inv-project-wrap');
    const want = <?= json_encode((string) ($projectId ?? '')) ?>;
    const fill = () => {
        const list = projects[cust.value] || [];
        sel.innerHTML = '';
        sel.add(new Option('— geen project —', ''));
        list.forEach(p => sel.add(new Option(p.label, p.id)));
        if (list.some(p => String(p.id) === want)) sel.value = want;
        wrap.hidden = list.length === 0;
    };
    cust.addEventListener('change', fill);
    fill();
})();
</script>
