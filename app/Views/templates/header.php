<!doctype html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <title><?= esc($title ?: 'Klantbeheer') ?> · Klantbeheer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="<?= base_url('favicon.ico') ?>" sizes="any">
    <link rel="icon" type="image/png" href="<?= base_url('favicon.png') ?>">
    <link rel="apple-touch-icon" href="<?= base_url('img/apple-touch-icon.png') ?>">
    <link href="<?= base_url('assets/bootstrap/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= base_url('assets/bootstrap-icons/bootstrap-icons.min.css') ?>" rel="stylesheet">
    <link href="<?= base_url('assets/datatables/dataTables.bootstrap5.min.css') ?>" rel="stylesheet">
    <script src="<?= base_url('assets/jquery/jquery.min.js') ?>"></script>
    <script src="<?= base_url('assets/bootstrap/bootstrap.bundle.min.js') ?>"></script>
    <script src="<?= base_url('assets/datatables/dataTables.min.js') ?>"></script>
    <script src="<?= base_url('assets/datatables/dataTables.bootstrap5.min.js') ?>"></script>
    <link href="<?= base_url('scripts/style.css?ver=27') ?>" rel="stylesheet">
    <link href="<?= base_url('scripts/odoo.css?ver=2') ?>" rel="stylesheet">
    <meta name="base-url" content="<?= esc(site_url(), 'attr') ?>">
    <meta name="csrf-name" content="<?= csrf_token() ?>">
    <meta name="csrf-hash" content="<?= csrf_hash() ?>">
</head>
<body class="<?= klantmodus() ? 'klantmodus' : '' ?>">
<?php if (auth()->loggedIn()) : ?>
<?php
$apps    = array_filter(\Config\Apps::all(), static fn ($a) => \Config\Apps::allowed($a['perm']));
$appKey  = \Config\Apps::current();
$app     = $apps[$appKey] ?? $apps['dashboard'];
$req     = service('request');
$route   = trim(method_exists($req->getUri(), 'getRoutePath') ? $req->getUri()->getRoutePath() : $req->getUri()->getPath(), '/');
$query   = (string) $req->getUri()->getQuery();
$activeU = null;
$bestLen = -1;
foreach ($app['menu'] as $it) {
    if ($it === null || ! \Config\Apps::allowed($it[2])) {
        continue;
    }
    [$ip, $iq] = array_pad(explode('?', $it[1], 2), 2, '');
    $hit = $iq !== '' ? ($route === $ip && str_contains('&' . $query, '&' . $iq)) : ($route === $ip || str_starts_with($route, $ip . '/'));
    $len = strlen($it[1]) + ($iq !== '' ? 100 : 0);
    if ($hit && $len > $bestLen) {
        $bestLen = $len;
        $activeU = $it[1];
    }
}
$user    = auth()->user();
$uname   = $user->username ?: $user->email;
?>
<header class="o-navbar" id="o-navbar">
<script>
document.addEventListener('DOMContentLoaded', () => {
    const b = document.getElementById('km-toggle');
    if (!b) return;
    b.addEventListener('click', () => {
        const on = !document.body.classList.contains('klantmodus');
        document.body.classList.toggle('klantmodus', on);
        document.cookie = 'klantmodus=' + (on ? '1' : '0') + '; path=/; max-age=31536000; SameSite=Lax';
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        b.querySelector('i').className = 'bi ' + (on ? 'bi-eye-slash' : 'bi-eye');
        document.dispatchEvent(new CustomEvent('klantmodus', { detail: on }));
    });
});
</script>
    <button type="button" class="o-apps-btn" id="o-apps-toggle" aria-label="Alle apps" aria-expanded="false" aria-controls="o-home" title="Alle apps"><i class="bi bi-grid-3x3-gap-fill"></i></button>
    <a class="o-brand" href="<?= site_url($app['url']) ?>"><span class="o-brand-icon" style="--app:<?= $app['color'] ?>"><i class="bi <?= $app['icon'] ?>"></i></span><span class="o-brand-name"><?= esc($app['label']) ?></span></a>
    <?php if ($app['menu']) : ?>
    <nav class="o-menu" aria-label="<?= esc($app['label'], 'attr') ?>">
        <?php foreach ($app['menu'] as $it) : if ($it === null) { continue; } if (! \Config\Apps::allowed($it[2])) { continue; } ?>
            <a href="<?= site_url($it[1]) ?>" class="o-menu-item <?= $it[1] === $activeU ? 'active' : '' ?>"><?= esc($it[0]) ?></a>
        <?php endforeach ?>
    </nav>
    <div class="dropdown o-menu-mobile">
        <button class="o-icon-btn" type="button" data-bs-toggle="dropdown" aria-label="Menu <?= esc($app['label'], 'attr') ?>"><i class="bi bi-list"></i></button>
        <ul class="dropdown-menu">
            <?php foreach ($app['menu'] as $it) : ?>
                <?php if ($it === null) : ?><li><hr class="dropdown-divider"></li><?php continue; endif ?>
                <?php if (! \Config\Apps::allowed($it[2])) { continue; } ?>
                <li><a class="dropdown-item <?= $it[1] === $activeU ? 'active' : '' ?>" href="<?= site_url($it[1]) ?>"><?= esc($it[0]) ?></a></li>
            <?php endforeach ?>
        </ul>
    </div>
    <?php endif ?>
    <div class="o-nav-right">
        <?php if (user_can('customers.view')) : ?>
        <form class="o-search" action="<?= site_url('zoeken') ?>" method="get" role="search">
            <i class="bi bi-search"></i>
            <input type="search" name="q" placeholder="Zoek klant, IP, apparaat…" aria-label="Zoeken" value="<?= esc($req->getGet('q') ?? '') ?>">
        </form>
        <?php endif ?>
        <button type="button" id="km-toggle" class="o-icon-btn km-btn<?= klantmodus() ? ' active' : '' ?>"
                title="Klantmodus: inkoopprijzen en marges verbergen" aria-pressed="<?= klantmodus() ? 'true' : 'false' ?>">
            <i class="bi <?= klantmodus() ? 'bi-eye-slash' : 'bi-eye' ?>"></i><span class="km-label visually-hidden"> Klantmodus</span>
        </button>
        <div class="dropdown">
            <button class="o-avatar" type="button" data-bs-toggle="dropdown" aria-label="Account <?= esc($uname, 'attr') ?>" title="<?= esc($uname, 'attr') ?>"><?= esc(mb_strtoupper(mb_substr($uname, 0, 1))) ?></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><span class="dropdown-item-text small text-muted"><?= esc($uname) ?></span></li>
                <li><a class="dropdown-item" href="<?= site_url('account') ?>"><i class="bi bi-key"></i> Wachtwoord wijzigen</a></li>
                <li><a class="dropdown-item" href="<?= site_url('logout') ?>"><i class="bi bi-box-arrow-right"></i> Uitloggen</a></li>
            </ul>
        </div>
    </div>
</header>
<div class="o-home" id="o-home" hidden>
    <div class="o-home-inner">
        <div class="o-home-top">
            <img src="<?= base_url('img/logo.png') ?>" alt="bongersonline" class="o-home-logo">
            <button type="button" class="o-icon-btn" id="o-home-close" aria-label="Sluiten"><i class="bi bi-x-lg"></i></button>
        </div>
        <?php if (user_can('customers.view')) : ?>
        <form class="o-home-search" action="<?= site_url('zoeken') ?>" method="get" role="search">
            <i class="bi bi-search"></i><input type="search" name="q" placeholder="Zoek klant, IP, apparaat…" aria-label="Zoeken">
        </form>
        <?php endif ?>
        <div class="o-home-grid">
            <?php foreach ($apps as $k => $a) : ?>
            <a href="<?= site_url($a['url']) ?>" class="o-app <?= $k === $appKey ? 'current' : '' ?>">
                <span class="o-app-icon" style="--app:<?= $a['color'] ?>"><i class="bi <?= $a['icon'] ?>"></i></span>
                <span class="o-app-name"><?= esc($a['label']) ?></span>
            </a>
            <?php endforeach ?>
        </div>
    </div>
</div>
<div class="o-cp" id="o-cp-bar" hidden><div class="o-cp-inner" id="o-cp"></div></div>
<?php endif ?>
<main class="container-fluid kb-main py-3" id="o-main">
    <?php if ($msg = session()->getFlashdata('message')) : ?>
        <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle"></i> <?= esc($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif ?>
    <?php if ($err = session()->getFlashdata('error')) : ?>
        <div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle"></i> <?= esc($err) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif ?>
    <?php if (isset($validation) || session('errors')) : ?>
        <?php $errs = session('errors') ?? (function_exists('validation_errors') ? validation_errors() : []); ?>
        <?php if (! empty($errs)) : ?>
        <div class="alert alert-danger"><?php foreach ((array) $errs as $e) : ?><div><?= esc($e) ?></div><?php endforeach ?></div>
        <?php endif ?>
    <?php endif ?>
