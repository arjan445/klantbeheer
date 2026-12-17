<?php

namespace Config;

/**
 * De "apps" van klantbeheer (Odoo-stijl): elk met een tegel in het app-overzicht en een eigen
 * menu in de bovenbalk. De app van een pagina wordt bepaald door het eerste URL-deel dat in
 * 'match' staat (langste match wint).
 *
 * Menu-items: [label, url, recht (of null), icoon (optioneel)]; null als item = scheidingslijn.
 */
class Apps
{
    public static function all(): array
    {
        return [
            'dashboard' => ['label' => 'Dashboard', 'icon' => 'bi-speedometer2', 'color' => '#714B67', 'url' => '/', 'perm' => null, 'match' => [''], 'menu' => []],
            'klanten' => ['label' => 'Klanten', 'icon' => 'bi-people', 'color' => '#017E84', 'url' => 'klanten', 'perm' => 'customers.view', 'match' => ['klanten', 'zoeken'],
                'menu' => [['Klanten', 'klanten', null], ['Dubbele klanten', 'klanten/dubbel', 'customers.manage']]],
            'projecten' => ['label' => 'Projecten', 'icon' => 'bi-kanban', 'color' => '#E46E78', 'url' => 'projecten', 'perm' => 'billing.view', 'match' => ['projecten', 'offertes', 'producten'],
                'menu' => [['Projecten', 'projecten', null], ['Offertes', 'offertes', null], ['Producten', 'producten', null]]],
            'facturatie' => ['label' => 'Facturatie', 'icon' => 'bi-receipt', 'color' => '#F4A261', 'url' => 'facturen', 'perm' => 'billing.view', 'match' => ['facturen', 'facturatie'],
                'menu' => [['Facturen', 'facturen', null], ['Uren factureren', 'facturen/uren', null], ['Abonnementen factureren', 'facturatie', null], ['Instellingen', 'facturen/instellingen', 'billing.manage']]],
            'inkoop' => ['label' => 'Inkoop', 'icon' => 'bi-box-seam', 'color' => '#6C8EBF', 'url' => 'inkoop', 'perm' => 'billing.view', 'match' => ['inkoop'],
                'menu' => [['Postvak', 'inkoop', null], ['Materiaal koppelen', 'inkoop?tab=koppelen', null], ['Alle inkoop', 'inkoop?tab=alles', null], ['Instellingen', 'inkoop/instellingen', 'billing.manage']]],
            'bank' => ['label' => 'Bank', 'icon' => 'bi-bank', 'color' => '#2A9D8F', 'url' => 'bank', 'perm' => 'billing.view', 'match' => ['bank'],
                'menu' => [['Mutaties', 'bank', null], ['Instellingen', 'bank/instellingen', 'billing.manage']]],
            'boekhouding' => ['label' => 'Boekhouding', 'icon' => 'bi-journal-text', 'color' => '#5E548E', 'url' => 'boekhouding', 'perm' => 'billing.view', 'match' => ['boekhouding'],
                'menu' => [['Overzicht', 'boekhouding', null], ['Journaal', 'boekhouding/journaal', null], ['Grootboek', 'boekhouding/grootboek', null], ['Btw', 'boekhouding/btw', null],
                    ['Openstaand', 'boekhouding/openstaand', null], ['Bezittingen', 'boekhouding/bezittingen', null], ['Export', 'boekhouding/export', null],
                    ['Import', 'boekhouding/import', null], ['Overstap', 'boekhouding/overstap', null], ['Instellingen', 'boekhouding/instellingen', null]]],
            'abonnementen' => ['label' => 'Abonnementen', 'icon' => 'bi-arrow-repeat', 'color' => '#3D8BD9', 'url' => 'abonnementen', 'perm' => 'billing.view', 'match' => ['abonnementen', 'domeinen', 'dsd', 'diensten', 'kostprijzen'],
                'menu' => [['Abonnementen', 'abonnementen', null], ['Domeinen', 'domeinen', null], ['Licenties (DSD)', 'dsd', null], null, ['Diensten', 'diensten', null], ['Kostprijzen', 'kostprijzen', null]]],
            'taken' => ['label' => 'Taken', 'icon' => 'bi-check2-square', 'color' => '#43A047', 'url' => 'taken', 'perm' => null, 'match' => ['taken'], 'menu' => []],
            'uren' => ['label' => 'Uren', 'icon' => 'bi-clock-history', 'color' => '#00A3A1', 'url' => 'uren', 'perm' => 'hours.manage', 'match' => ['uren'],
                'menu' => [['Uren', 'uren', null], ['Nieuwe uren', 'uren/nieuw', null]]],
            'apparaten' => ['label' => 'Apparaten', 'icon' => 'bi-hdd-network', 'color' => '#264653', 'url' => 'apparaten', 'perm' => 'vault.view', 'match' => ['apparaten', 'scan', 'inkoopfacturen'],
                'menu' => [['Apparaten & wachtwoorden', 'apparaten', null], ['Doosscan', 'scan', 'vault.manage'], ['Inkoopfacturen', 'inkoopfacturen', null]]],
            'netwerk' => ['label' => 'Netwerk', 'icon' => 'bi-diagram-3', 'color' => '#7B61FF', 'url' => 'netwerk', 'perm' => 'vault.view', 'match' => ['netwerk'],
                'menu' => [['Overzicht', 'netwerk', null], ['Kaart', 'netwerk/kaart', null], ['Sites', 'netwerk?tab=sites', null]]],
            'beheer' => ['label' => 'Beheer', 'icon' => 'bi-gear', 'color' => '#6B7280', 'url' => 'beheer/onderhoud', 'perm' => ['users.manage', 'settings.manage'], 'match' => ['beheer', 'account'],
                'menu' => [['Gebruikers', 'beheer/gebruikers', 'users.manage'], ['Moneybird', 'beheer/moneybird', 'settings.manage'], ['E-mail', 'beheer/mail', 'settings.manage'],
                    ['Netwerk (UniFi & UISP)', 'beheer/netwerk', 'settings.manage'], null, ['Onderhoud', 'beheer/onderhoud', 'settings.manage'], ['Uren & kilometers', 'beheer/uren', 'settings.manage'],
                    ['Kluislogboek', 'beheer/kluislog', 'settings.manage'], ['Diagnose', 'beheer/diagnose', 'settings.manage']]],
        ];
    }

    /** Mag de gebruiker deze app/dit item zien */
    public static function allowed($perm): bool
    {
        if ($perm === null) {
            return true;
        }
        foreach ((array) $perm as $p) {
            if (user_can($p)) {
                return true;
            }
        }

        return false;
    }

    /** Key van de huidige app op basis van de URL */
    public static function current(): string
    {
        $path = trim((string) service('request')->getUri()->getPath(), '/');
        // Basis-pad van de site eraf (bijv. index.php)
        $path = preg_replace('#^index\.php/?#', '', $path);
        $first = explode('/', $path)[0] ?? '';
        $best  = 'dashboard';
        $len   = -1;
        foreach (self::all() as $key => $app) {
            foreach ($app['match'] as $m) {
                if ($m === $first && strlen($m) > $len) {
                    $best = $key;
                    $len  = strlen($m);
                }
            }
        }

        return $best;
    }
}
