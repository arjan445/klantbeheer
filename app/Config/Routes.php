<?php

use App\Controllers\Account;
use App\Controllers\Billing;
use App\Controllers\CostPools;
use App\Controllers\Customers;
use App\Controllers\Dashboard;
use App\Controllers\Devices;
use App\Controllers\Hours;
use App\Controllers\Networks;
use App\Controllers\PurchaseInvoices;
use App\Controllers\Scan;
use App\Controllers\Topologies;
use App\Controllers\CustomerMaps;
use App\Controllers\Maintenance;
use App\Controllers\Domains;
use App\Controllers\Products;
use App\Controllers\Quotes;
use App\Controllers\DsdLicenses;
use App\Controllers\Search;
use App\Controllers\Services;
use App\Controllers\Settings;
use App\Controllers\Sites;
use App\Controllers\Subscriptions;
use App\Controllers\Todos;
use App\Controllers\Users;
use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Inloggen (Shield). Registreren staat uit: gebruikers maak je aan via Beheer.
service('auth')->routes($routes, ['except' => ['register']]);

$routes->get('/', [Dashboard::class, 'index']);
$routes->get('norights', [Dashboard::class, 'norights']);
$routes->get('klantkeuze', [Customers::class, 'pick']); // zoekgegevens voor het klant-zoekveld
$routes->get('zoeken', [Search::class, 'index'], ['filter' => 'can:customers.view']);
$routes->match(['GET', 'POST'], 'account', [Account::class, 'index']);

// Klanten
$routes->group('klanten', ['filter' => 'can:customers.view'], static function ($routes) {
    $routes->get('/', [Customers::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Customers::class, 'create'], ['filter' => 'can:customers.manage']);
    $routes->get('dubbel', [Customers::class, 'duplicates'], ['filter' => 'can:customers.manage']);
    $routes->post('dubbel/negeren', [Customers::class, 'ignoreDuplicates'], ['filter' => 'can:customers.manage']);
    $routes->match(['GET', 'POST'], 'samenvoegen', [Customers::class, 'merge'], ['filter' => 'can:customers.manage']);
    $routes->get('(:num)', [Customers::class, 'show/$1']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Customers::class, 'edit/$1'], ['filter' => 'can:customers.manage']);
    $routes->post('(:num)/verwijderen', [Customers::class, 'delete/$1'], ['filter' => 'can:customers.manage']);

    // Locaties
    $routes->match(['GET', 'POST'], '(:num)/locaties/nieuw', [Sites::class, 'create/$1'], ['filter' => 'can:customers.manage']);
    $routes->match(['GET', 'POST'], 'locaties/(:num)/bewerken', [Sites::class, 'edit/$1'], ['filter' => 'can:customers.manage']);
    $routes->post('locaties/(:num)/verwijderen', [Sites::class, 'delete/$1'], ['filter' => 'can:customers.manage']);
});

// Diensten (catalogus)
$routes->group('diensten', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Services::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Services::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->get('marge', [\App\Controllers\Margins::class, 'index']);
    $routes->get('(:num)/marge', [\App\Controllers\Margins::class, 'show/$1']);
    $routes->post('(:num)/marge/schatting', [\App\Controllers\Margins::class, 'estimate/$1'], ['filter' => 'can:billing.manage']);
    $routes->get('vimexx', [\App\Controllers\VimexxPrices::class, 'index'], ['filter' => 'can:billing.manage']);
    $routes->post('vimexx', [\App\Controllers\VimexxPrices::class, 'apply'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Services::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/verwijderen', [Services::class, 'delete/$1'], ['filter' => 'can:billing.manage']);
});

// Kostprijzen (kostenposten per leverancier, verdeeld over diensten)
$routes->group('kostprijzen', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [CostPools::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [CostPools::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [CostPools::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/verwijderen', [CostPools::class, 'delete/$1'], ['filter' => 'can:billing.manage']);
});

// Abonnementen
$routes->group('abonnementen', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Subscriptions::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Subscriptions::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Subscriptions::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/verwijderen', [Subscriptions::class, 'delete/$1'], ['filter' => 'can:billing.manage']);
});

// Domeinen
$routes->group('domeinen', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Domains::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Domains::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], 'snel', [Domains::class, 'quick'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Domains::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/verwijderen', [Domains::class, 'delete/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('wordpress/bijgewerkt', [Domains::class, 'wpUpdated'], ['filter' => 'can:billing.manage']);
    $routes->post('wordpress/instellingen', [Domains::class, 'wpSettings'], ['filter' => 'can:billing.manage']);
});

// DSD Europe-licenties
$routes->group('dsd', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [DsdLicenses::class, 'index']);
    $routes->post('ophalen', [DsdLicenses::class, 'sync'], ['filter' => 'can:billing.manage']);
    $routes->post('klant', [DsdLicenses::class, 'linkClient'], ['filter' => 'can:billing.manage']);
    $routes->post('koppel', [DsdLicenses::class, 'linkItem'], ['filter' => 'can:billing.manage']);
    $routes->post('aantal', [DsdLicenses::class, 'takeQuantity'], ['filter' => 'can:billing.manage']);
    $routes->post('ontkoppel', [DsdLicenses::class, 'unlink'], ['filter' => 'can:billing.manage']);
});

// Producten (catalogus voor offertes)
$routes->group('producten', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Products::class, 'index']);
    $routes->get('zoek', [Products::class, 'lookup']);
    $routes->match(['GET', 'POST'], 'nieuw', [Products::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Products::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], 'leveranciers', [Products::class, 'suppliers'], ['filter' => 'can:billing.manage']);
    $routes->post('import/osec', [Products::class, 'importOsec'], ['filter' => 'can:billing.manage']);
    $routes->post('import/wimood', [Products::class, 'syncWimood'], ['filter' => 'can:billing.manage']);
});

// Offertes
// Projecten en nacalculatie
// Verkoopfacturen (eigen administratie)
$routes->group('facturen', ['filter' => 'can:billing.view'], static function ($routes) {
    $c = \App\Controllers\InvoicesController::class;
    $m = ['filter' => 'can:billing.manage'];
    $routes->get('/', [$c, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [$c, 'create'], $m);
    $routes->get('uren', [$c, 'hours']);
    $routes->post('uren', [$c, 'fromHours'], $m);
    $routes->post('offerte/(:num)', [$c, 'fromQuote/$1'], $m);
    $routes->match(['GET', 'POST'], 'instellingen', [$c, 'settings'], $m);
    $routes->get('export', [$c, 'export']);
    $routes->get('(:num)', [$c, 'show/$1']);
    $routes->post('(:num)', [$c, 'save/$1'], $m);
    $routes->get('(:num)/pdf', [$c, 'pdf/$1']);
    $routes->post('(:num)/definitief', [$c, 'finalize/$1'], $m);
    $routes->post('(:num)/verwijderen', [$c, 'delete/$1'], $m);
    $routes->match(['GET', 'POST'], '(:num)/versturen', [$c, 'send/$1'], $m);
    $routes->post('(:num)/betaling', [$c, 'payment/$1'], $m);
    $routes->post('(:num)/betaling/(:num)/verwijderen', [$c, 'deletePayment/$1/$2'], $m);
    $routes->post('(:num)/crediteren', [$c, 'credit/$1'], $m);
    $routes->post('(:num)/naar-moneybird', [$c, 'toMoneybird/$1'], $m);
    $routes->post('(:num)/oninbaar', [$c, 'uncollectible/$1'], $m);
});

$routes->group('projecten', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [\App\Controllers\ProjectsController::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [\App\Controllers\ProjectsController::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->post('instellingen', [\App\Controllers\ProjectsController::class, 'settings'], ['filter' => 'can:billing.manage']);
    $routes->get('(:num)', [\App\Controllers\ProjectsController::class, 'show/$1']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [\App\Controllers\ProjectsController::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/status', [\App\Controllers\ProjectsController::class, 'status/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/offertes', [\App\Controllers\ProjectsController::class, 'linkQuotes/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/offertes/(:num)/los', [\App\Controllers\ProjectsController::class, 'unlinkQuote/$1/$2'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/uren', [\App\Controllers\ProjectsController::class, 'linkHours/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/uren/(:num)/los', [\App\Controllers\ProjectsController::class, 'unlinkHours/$1/$2'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/kosten', [\App\Controllers\ProjectsController::class, 'addCost/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/kosten/(:num)/verwijderen', [\App\Controllers\ProjectsController::class, 'deleteCost/$1/$2'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/inkoop/(:num)/los', [\App\Controllers\ProjectsController::class, 'unlink/$1/$2'], ['filter' => 'can:billing.manage']);
});

// Inkoop (eerste bron: Moneybird)
$routes->group('inkoop', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [\App\Controllers\PurchasesController::class, 'index']);
    $routes->post('ophalen', [\App\Controllers\PurchasesController::class, 'import'], ['filter' => 'can:billing.manage']);
    $routes->post('koppelen', [\App\Controllers\PurchasesController::class, 'assign'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], 'regel/(:num)/verdelen', [\App\Controllers\PurchasesController::class, 'split/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('grootboeken', [\App\Controllers\PurchasesController::class, 'ledgers'], ['filter' => 'can:billing.manage']);
    $d = \App\Controllers\PurchaseDocsController::class;
    $m = ['filter' => 'can:billing.manage'];
    $routes->post('upload', [$d, 'upload'], $m);
    $routes->match(['GET', 'POST'], 'instellingen', [$d, 'settings'], $m);
    $routes->post('rekeningen', [$d, 'ledgerAccounts'], $m);
    $routes->get('document/(:num)', [$d, 'show/$1']);
    $routes->post('document/(:num)', [$d, 'save/$1'], $m);
    $routes->get('document/(:num)/bestand', [$d, 'file/$1']);
    $routes->post('document/(:num)/herkennen', [$d, 'recognize/$1'], $m);
    $routes->post('document/(:num)/terug', [$d, 'unbook/$1'], $m);
    $routes->post('document/(:num)/verwijderen', [$d, 'delete/$1'], $m);
});

// Boekhouding (journaal, btw, rapporten)
$routes->group('boekhouding', ['filter' => 'can:billing.view'], static function ($routes) {
    $c = \App\Controllers\AccountingController::class;
    $m = ['filter' => 'can:billing.manage'];
    $routes->get('/', [$c, 'index']);
    $routes->get('btw', [$c, 'vat']);
    $routes->post('btw/vastleggen', [$c, 'fileVat'], $m);
    $routes->post('btw/heropenen', [$c, 'reopenVat'], $m);
    $routes->get('grootboek', [$c, 'ledger']);
    $routes->get('grootboek/(:segment)', [$c, 'account/$1']);
    $routes->get('journaal', [$c, 'journal']);
    $routes->match(['GET', 'POST'], 'memoriaal/nieuw', [$c, 'memorial'], $m);
    $routes->match(['GET', 'POST'], 'memoriaal/(:num)', [$c, 'memorial/$1'], $m);
    $routes->post('memoriaal/(:num)/verwijderen', [$c, 'deleteMemorial/$1'], $m);
    $routes->get('openstaand', [$c, 'open']);
    $routes->get('export', [$c, 'export']);
    $routes->match(['GET', 'POST'], 'instellingen', [$c, 'settings'], $m);
    $routes->get('import', [$c, 'import'], $m);
    $routes->get('overstap', [$c, 'switchover']);
    $routes->post('overstap', [$c, 'switchoverAction'], $m);
    $routes->post('btw/ingediend', [$c, 'vatFiled'], $m);
    $routes->post('import/(:segment)', [$c, 'importStep/$1'], $m);
    $a = \App\Controllers\AssetsController::class;
    $routes->get('bezittingen', [$a, 'index']);
    $routes->post('bezittingen/instellingen', [$a, 'settings'], $m);
    $routes->match(['GET', 'POST'], 'bezittingen/nieuw', [$a, 'edit'], $m);
    $routes->post('bezittingen/regel/(:num)/negeren', [$a, 'ignoreLine/$1'], $m);
    $routes->get('bezittingen/(:num)', [$a, 'edit/$1']);
    $routes->post('bezittingen/(:num)', [$a, 'edit/$1'], $m);
    $routes->post('bezittingen/(:num)/waarde', [$a, 'change/$1'], $m);
    $routes->post('bezittingen/(:num)/waarde/(:num)/verwijderen', [$a, 'deleteChange/$1/$2'], $m);
    $routes->post('bezittingen/(:num)/afvoeren', [$a, 'dispose/$1'], $m);
    $routes->post('bezittingen/(:num)/verwijderen', [$a, 'delete/$1'], $m);
});

// Bank (bunq, alleen lezen)
$routes->group('bank', ['filter' => 'can:billing.view'], static function ($routes) {
    $c = \App\Controllers\BankController::class;
    $m = ['filter' => 'can:billing.manage'];
    $routes->get('/', [$c, 'index']);
    $routes->post('ophalen', [$c, 'sync'], $m);
    $routes->match(['GET', 'POST'], 'instellingen', [$c, 'settings'], $m);
    $routes->post('(:num)/koppelen', [$c, 'link/$1'], $m);
    $routes->post('(:num)/negeren', [$c, 'ignore/$1'], $m);
    $routes->post('(:num)/rekening', [$c, 'book/$1'], $m);
    $routes->post('(:num)/los', [$c, 'unlink/$1'], $m);
});

$routes->group('offertes', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Quotes::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Quotes::class, 'create'], ['filter' => 'can:billing.manage']);
    $routes->get('(:num)', [Quotes::class, 'edit/$1']);
    $routes->post('(:num)', [Quotes::class, 'edit/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/moneybird', [Quotes::class, 'toMoneybird/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/status', [Quotes::class, 'status/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/project', [Quotes::class, 'setProject/$1'], ['filter' => 'can:billing.manage']);
    $routes->get('(:num)/pdf', [Quotes::class, 'pdf/$1']);
    $routes->match(['GET', 'POST'], '(:num)/versturen', [Quotes::class, 'send/$1'], ['filter' => 'can:billing.manage']);
    $routes->match(['GET', 'POST'], '(:num)/apparaten', [Quotes::class, 'devices/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('(:num)/kopie', [Quotes::class, 'copy/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/prijzen', [Quotes::class, 'refreshPrices/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('(:num)/verwijderen', [Quotes::class, 'delete/$1'], ['filter' => 'can:billing.manage']);
    $routes->post('verwijderen', [Quotes::class, 'deleteBulk'], ['filter' => 'can:billing.manage']);
});

// Facturatie
$routes->group('facturatie', ['filter' => 'can:billing.view'], static function ($routes) {
    $routes->get('/', [Billing::class, 'index']);
    $routes->post('factureren', [Billing::class, 'invoice'], ['filter' => 'can:billing.manage']);
    $routes->get('historie', [Billing::class, 'history']);
});

// Kluis: apparaten en wachtwoorden
$routes->group('apparaten', ['filter' => 'can:vault.view'], static function ($routes) {
    $routes->get('/', [Devices::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Devices::class, 'create'], ['filter' => 'can:vault.manage']);
    $routes->get('(:num)', [Devices::class, 'show/$1']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [Devices::class, 'edit/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('(:num)/verwijderen', [Devices::class, 'delete/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('(:num)/geheim', [Devices::class, 'reveal/$1'], ['filter' => 'throttle:60,60']);
});

// Netwerk: UniFi/UISP-status, sites koppelen, inbox
$routes->group('netwerk', ['filter' => 'can:vault.view'], static function ($routes) {
    $routes->get('/', [Networks::class, 'index']);
    $routes->post('synchroniseren', [Networks::class, 'sync'], ['filter' => 'can:vault.manage']);
    $routes->post('site/(:num)', [Networks::class, 'linkSite/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('site/(:num)/combineren', [Networks::class, 'combine/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('koppelen', [Networks::class, 'assign'], ['filter' => 'can:vault.manage']);
    $routes->post('apparaat/(:num)/bewaken', [Networks::class, 'monitor/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('apparaat/(:num)/ontkoppelen', [Networks::class, 'unlink/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('apparaat/(:num)/terugzetten', [Networks::class, 'restore/$1'], ['filter' => 'can:vault.manage']);
    $routes->get('kaart', [CustomerMaps::class, 'index']);
    $routes->get('kaart/data', [CustomerMaps::class, 'data']);
    $routes->post('kaart/adressen', [CustomerMaps::class, 'geocode']);
    $routes->get('topologie/(:num)', [Topologies::class, 'show/$1']);
    $routes->get('topologie/(:num)/pdf', [Topologies::class, 'pdf/$1']);
    $routes->post('topologie/(:num)/verbinding', [Topologies::class, 'save/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/automatisch', [Topologies::class, 'auto/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/toevoegen', [Topologies::class, 'add/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/ophalen', [Topologies::class, 'refresh/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/eigen', [Topologies::class, 'addManual/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/kluis', [Topologies::class, 'addVault/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/hernoemen', [Topologies::class, 'rename/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/locatie/(:num)', [Topologies::class, 'createForLocation/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/samenvoegen', [Topologies::class, 'absorb/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/vervangen', [Topologies::class, 'replace/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/eigen-topologie-verwijderen', [Topologies::class, 'deleteManual/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('topologie/(:num)/verwijderen', [Topologies::class, 'remove/$1'], ['filter' => 'can:vault.manage']);
});

// Doosscan (mobiel): serienummers/MAC scannen en aan apparaten koppelen
$routes->group('scan', ['filter' => 'can:vault.manage'], static function ($routes) {
    $routes->get('/', [Scan::class, 'index']);
    $routes->post('zoek', [Scan::class, 'lookup']);
    $routes->post('opslaan', [Scan::class, 'save']);
});

// Inkoopfacturen (waarop is een apparaat geleverd?)
$routes->group('inkoopfacturen', ['filter' => 'can:vault.view'], static function ($routes) {
    $routes->get('/', [PurchaseInvoices::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [PurchaseInvoices::class, 'create'], ['filter' => 'can:vault.manage']);
    $routes->post('snel', [PurchaseInvoices::class, 'quick'], ['filter' => 'can:vault.manage']);
    $routes->get('(:num)', [PurchaseInvoices::class, 'show/$1']);
    $routes->match(['GET', 'POST'], '(:num)/bewerken', [PurchaseInvoices::class, 'edit/$1'], ['filter' => 'can:vault.manage']);
    $routes->post('(:num)/verwijderen', [PurchaseInvoices::class, 'delete/$1'], ['filter' => 'can:vault.manage']);
});

// Beheer
// Taken (+ openbare iCal-feed met geheime sleutel)
$routes->get('agenda/(:segment)', [Todos::class, 'ical/$1']);
// Offerte bekijken en akkoord geven (publiek, met persoonlijke link)
$routes->get('offerte-bekijken/(:segment)', [\App\Controllers\QuotePortal::class, 'show/$1']);
$routes->get('offerte-bekijken/(:segment)/pdf', [\App\Controllers\QuotePortal::class, 'pdf/$1']);
$routes->post('offerte-bekijken/(:segment)', [\App\Controllers\QuotePortal::class, 'answer/$1']);
$routes->group('taken', static function ($routes) {
    $routes->get('/', [Todos::class, 'index']);
    $routes->post('nieuw', [Todos::class, 'create']);
    $routes->post('agenda-link', [Todos::class, 'newToken']);
    $routes->post('agenda-uren', [Todos::class, 'hoursSetting']);
    $routes->match(['GET', 'POST'], '(:num)', [Todos::class, 'edit/$1']);
    $routes->post('(:num)/afvinken', [Todos::class, 'toggle/$1']);
    $routes->post('(:num)/verwijderen', [Todos::class, 'delete/$1']);
});

// Uren & kilometers
$routes->group('uren', ['filter' => 'can:hours.manage'], static function ($routes) {
    $routes->get('/', [Hours::class, 'index']);
    $routes->match(['GET', 'POST'], 'nieuw', [Hours::class, 'create']);
    $routes->match(['GET', 'POST'], '(:num)', [Hours::class, 'edit/$1']);
    $routes->post('(:num)/verwijderen', [Hours::class, 'delete/$1']);
    $routes->post('(:num)/moneybird', [Hours::class, 'resync/$1']);
    $routes->post('dag/(:segment)/km', [Hours::class, 'dayKm/$1']);
    $routes->post('dag/(:segment)/boeken', [Hours::class, 'dayBook/$1']);
    $routes->post('maand/boeken', [Hours::class, 'monthBook']);
});

$routes->group('beheer', static function ($routes) {
    $routes->match(['GET', 'POST'], 'uren', [Hours::class, 'settings'], ['filter' => 'can:settings.manage']);
    $routes->get('gebruikers', [Users::class, 'index'], ['filter' => 'can:users.manage']);
    $routes->match(['GET', 'POST'], 'gebruikers/nieuw', [Users::class, 'create'], ['filter' => 'can:users.manage']);
    $routes->match(['GET', 'POST'], 'gebruikers/(:num)', [Users::class, 'edit/$1'], ['filter' => 'can:users.manage']);
    $routes->match(['GET', 'POST'], 'netwerk', [Networks::class, 'settings'], ['filter' => 'can:settings.manage']);
    $routes->get('netwerk/melding-voorbeeld', [Networks::class, 'alertPreview'], ['filter' => 'can:settings.manage']);
    $routes->post('netwerk/melding-test', [Networks::class, 'alertTest'], ['filter' => 'can:settings.manage']);
    $routes->match(['GET', 'POST'], 'mail', [\App\Controllers\MailSettings::class, 'index'], ['filter' => 'can:settings.manage']);
    $routes->post('mail/test', [\App\Controllers\MailSettings::class, 'test'], ['filter' => 'can:settings.manage']);
    $routes->get('onderhoud', [Maintenance::class, 'index'], ['filter' => 'can:settings.manage']);
    $routes->post('onderhoud/migreren', [Maintenance::class, 'migrate'], ['filter' => 'can:settings.manage']);
    $routes->post('onderhoud/cron-sleutel', [Maintenance::class, 'newToken'], ['filter' => 'can:settings.manage']);
    $routes->get('moneybird', [Settings::class, 'moneybird'], ['filter' => 'can:settings.manage']);
    $routes->post('moneybird/contacten', [Settings::class, 'importContacts'], ['filter' => 'can:settings.manage']);
    $routes->get('kluislog', [Settings::class, 'vaultLog'], ['filter' => 'can:settings.manage']);
    $routes->get('diagnose', [Settings::class, 'diagnose'], ['filter' => 'can:settings.manage']);
});

// Geplande taken via een URL (Plesk "URL ophalen"), beveiligd met een geheime sleutel
$routes->get('cron/(:segment)/(:segment)', [Maintenance::class, 'cron/$1/$2']);
