<?php

namespace App\Libraries;

use App\Models\CustomerModel;
use RuntimeException;

/**
 * Dubbele klanten vinden en samenvoegen.
 *
 * Alles wat aan een klant hangt (elke tabel met een kolom customer_id: locaties, apparaten,
 * abonnementen, domeinen, offertes, projecten, uren, facturen, taken, meldingen, kluislog…)
 * gaat naar de klant die blijft. Velden kies je per veld; lege velden worden aangevuld.
 *
 * Moneybird-contacten van de weggevallen klant worden onthouden (customers.mbAlias), zodat
 * een volgende import niet opnieuw een dubbele klant aanmaakt. Oude links naar een
 * weggevallen klant sturen door (customers.merged).
 */
class CustomerMerge
{
    /** Velden die je per veld kiest */
    public const FIELDS = [
        'name' => 'Naam', 'contact_name' => 'Contactpersoon', 'email' => 'E-mail', 'invoice_email' => 'Factuur-e-mail', 'phone' => 'Telefoon',
        'adres' => 'Adres', 'vat_number' => 'Btw-nummer', 'moneybird_contact_id' => 'Moneybird-contact', 'dsd_client_id' => 'DSD-klant',
    ];

    /** Adres is één keuze: straat, postcode en plaats (en de coördinaten) komen van dezelfde klant */
    public const ADDRESS = ['address', 'zipcode', 'city'];

    public static function addressText(array $c): string
    {
        return trim(trim((string) $c['address']) . ', ' . trim(trim((string) $c['zipcode']) . ' ' . trim((string) $c['city'])), ' ,');
    }

    /** Klant met het meest complete adres (bij gelijk: de eerste) */
    public static function bestAddress(array $customers): ?int
    {
        $best = null;
        $max  = 0;
        foreach ($customers as $c) {
            $n = count(array_filter(self::ADDRESS, static fn ($f) => trim((string) $c[$f]) !== '')) + (trim((string) $c['address']) !== '' ? 1 : 0);
            if ($n > $max) {
                $max  = $n;
                $best = (int) $c['id'];
            }
        }

        return $best;
    }

    private const LEGAL = ['bv', 'b v', 'vof', 'v o f', 'nv', 'n v', 'cv', 'c v', 'eenmanszaak', 'holding'];

    // ------------------------------------------------------------------ hulpjes

    /** Tabellen met een kolom customer_id (behalve customers zelf) */
    public static function tables(): array
    {
        static $t = null;
        if ($t === null) {
            $db = db_connect();
            $t  = [];
            foreach ($db->listTables() as $tbl) {
                $plain = $db->DBPrefix !== '' && str_starts_with($tbl, $db->DBPrefix) ? substr($tbl, strlen($db->DBPrefix)) : $tbl;
                if ($plain !== 'customers' && in_array('customer_id', $db->getFieldNames($plain), true)) {
                    $t[] = $plain;
                }
            }
            sort($t);
        }

        return $t;
    }

    public const LABELS = [
        'sites' => 'locaties', 'devices' => 'apparaten', 'subscriptions' => 'abonnementen', 'domains' => 'domeinen', 'quotes' => 'offertes',
        'projects' => 'projecten', 'time_entries' => 'uren', 'invoices' => 'facturen', 'invoice_lines' => 'factuurhistorie', 'todos' => 'taken',
        'network_alerts' => 'netwerkmeldingen', 'vault_log' => 'kluislog',
    ];

    /** Per klant: aantal gekoppelde regels per tabel */
    public static function counts(array $ids): array
    {
        $out = array_fill_keys(array_map('intval', $ids), []);
        if (! $ids) {
            return $out;
        }
        foreach (self::tables() as $t) {
            foreach (db_connect()->table($t)->select('customer_id, COUNT(*) AS n')->whereIn('customer_id', $ids)->groupBy('customer_id')->get()->getResultArray() as $r) {
                $out[(int) $r['customer_id']][$t] = (int) $r['n'];
            }
        }

        return $out;
    }

    public static function normName(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ü' => 'u', '&' => ' en ']);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        $s = ' ' . trim($s) . ' ';
        foreach (self::LEGAL as $l) {
            $s = str_replace(' ' . $l . ' ', ' ', $s);
        }

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    private static function digits(?string $s): string
    {
        return preg_replace('/\D+/', '', (string) $s);
    }

    /** Postcode + huisnummer, bijv. 5954NK30 */
    private static function addrKey(array $c): string
    {
        $zip = strtoupper(str_replace(' ', '', (string) $c['zipcode']));
        if (! preg_match('/^\d{4}[A-Z]{2}$/', $zip) || ! preg_match('/(\d+)\s*([a-z]?)\b/i', (string) $c['address'], $m)) {
            return '';
        }

        return $zip . $m[1] . strtolower($m[2]);
    }

    // ------------------------------------------------------------------ dubbelen vinden

    /**
     * Groepen klanten die waarschijnlijk dezelfde zijn, met de reden(en).
     *
     * @return list<array{ids:list<int>, why:list<string>}>
     */
    public static function duplicates(): array
    {
        $all     = model(CustomerModel::class)->findAll();
        $by      = array_column($all, null, 'id');
        $ignored = array_flip(json_decode((string) Setting::get('customers.notDuplicate', '[]'), true) ?: []);
        $parent  = [];
        $find    = static function (int $x) use (&$parent, &$find): int {
            return ($parent[$x] ?? $x) === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $why  = [];
        $keys = [];
        foreach ($all as $c) {
            $id = (int) $c['id'];
            $n  = self::normName((string) $c['name']);
            if (mb_strlen($n) >= 3) {
                $keys['naam:' . $n][] = $id;
            }
            foreach (['email', 'invoice_email'] as $f) {
                $e = mb_strtolower(trim((string) $c[$f]));
                if ($e !== '' && str_contains($e, '@')) {
                    $keys['e-mail:' . $e][] = $id;
                }
            }
            if (($v = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $c['vat_number']))) !== '' && strlen($v) >= 8) {
                $keys['btw-nummer:' . $v][] = $id;
            }
            if (($mbId = trim((string) $c['moneybird_contact_id'])) !== '') {
                $keys['Moneybird-contact:' . $mbId][] = $id;
            }
            if (strlen($p = self::digits($c['phone'])) >= 9) {
                $keys['telefoon:' . substr($p, -9)][] = $id;
            }
            if (($a = self::addrKey($c)) !== '') {
                $keys['adres:' . $a][] = $id;
            }
        }
        $label = ['naam' => 'zelfde naam', 'e-mail' => 'zelfde e-mail', 'btw-nummer' => 'zelfde btw-nummer', 'Moneybird-contact' => 'zelfde Moneybird-contact', 'telefoon' => 'zelfde telefoon', 'adres' => 'zelfde adres'];
        foreach ($keys as $k => $ids) {
            $ids = array_values(array_unique($ids));
            if (count($ids) < 2) {
                continue;
            }
            $kind = substr($k, 0, strpos($k, ':'));
            // Een adres of telefoon alleen is te zwak bij grote groepen (bijv. bedrijfsverzamelgebouw)
            if (in_array($kind, ['adres', 'telefoon'], true) && count($ids) > 3) {
                continue;
            }
            for ($i = 1, $n = count($ids); $i < $n; $i++) {
                $a = min($ids[0], $ids[$i]);
                $b = max($ids[0], $ids[$i]);
                if (isset($ignored[$a . '-' . $b])) {
                    continue;
                }
                $ra = $find($a);
                $rb = $find($b);
                if ($ra !== $rb) {
                    $parent[max($ra, $rb)] = min($ra, $rb);
                }
                $why[$a . '-' . $b][$label[$kind]] = true;
            }
        }
        $groups = [];
        foreach (array_keys($by) as $id) {
            $r = $find((int) $id);
            if ($r !== (int) $id || isset($parent[(int) $id])) {
                $groups[$r][] = (int) $id;
            }
        }
        $out = [];
        foreach ($groups as $r => $ids) {
            $ids = array_values(array_unique(array_merge([$r], $ids)));
            if (count($ids) < 2) {
                continue;
            }
            sort($ids);
            $reasons = [];
            foreach ($why as $pair => $ws) {
                [$a, $b] = array_map('intval', explode('-', $pair));
                if (in_array($a, $ids, true) && in_array($b, $ids, true)) {
                    $reasons += $ws;
                }
            }
            $out[] = ['ids' => $ids, 'why' => array_keys($reasons)];
        }
        usort($out, static fn ($x, $y) => strcasecmp((string) $by[$x['ids'][0]]['name'], (string) $by[$y['ids'][0]]['name']));

        return $out;
    }

    /** Welke klant blijft: actief, meeste koppelingen, dan de oudste */
    public static function suggestKeep(array $customers, array $counts): int
    {
        usort($customers, static function ($a, $b) use ($counts) {
            $ca = array_sum($counts[(int) $a['id']] ?? []) - ($counts[(int) $a['id']]['vault_log'] ?? 0);
            $cb = array_sum($counts[(int) $b['id']] ?? []) - ($counts[(int) $b['id']]['vault_log'] ?? 0);

            return [(int) $b['active'], $cb, (int) $a['id']] <=> [(int) $a['active'], $ca, (int) $b['id']];
        });

        return (int) $customers[0]['id'];
    }

    /** Pagina's "geen dubbel": deze klanten niet meer samen voorstellen */
    public static function ignore(array $ids): void
    {
        $ids  = array_values(array_unique(array_map('intval', $ids)));
        $list = json_decode((string) Setting::get('customers.notDuplicate', '[]'), true) ?: [];
        foreach ($ids as $a) {
            foreach ($ids as $b) {
                if ($a < $b) {
                    $list[] = $a . '-' . $b;
                }
            }
        }
        Setting::set('customers.notDuplicate', json_encode(array_values(array_unique($list))));
    }

    // ------------------------------------------------------------------ samenvoegen

    /**
     * @param list<int>          $drops   klanten die opgaan in $keep
     * @param array<string, int> $choices veld => klant-id waarvan de waarde komt
     *
     * @return array{moved: array<string,int>, sites: int}
     */
    public static function merge(int $keep, array $drops, array $choices = []): array
    {
        $m     = model(CustomerModel::class);
        $drops = array_values(array_diff(array_unique(array_map('intval', $drops)), [$keep]));
        $k     = $m->find($keep);
        $ds    = $drops ? $m->whereIn('id', $drops)->findAll() : [];
        if (! $k || count($ds) !== count($drops) || ! $ds) {
            throw new RuntimeException('Kies de klant die blijft en minstens één andere klant.');
        }
        $all  = [$keep => $k] + array_column($ds, null, 'id');
        $db   = db_connect();
        $out  = ['moved' => [], 'sites' => 0];

        // Nieuwe gegevens van de klant die blijft
        $set = [];
        foreach (array_keys(self::FIELDS) as $f) {
            if ($f === 'adres') {
                continue;
            }
            $src = isset($choices[$f], $all[(int) $choices[$f]]) ? (int) $choices[$f] : null;
            if ($src !== null) {
                $set[$f] = $all[$src][$f];
            } elseif (trim((string) $k[$f]) === '') {
                foreach ($ds as $d) {
                    if (trim((string) $d[$f]) !== '') {
                        $set[$f] = $d[$f];
                        break;
                    }
                }
            }
        }
        // Adres als geheel (met de coördinaten), van de gekozen klant of de klant met het meest complete adres
        $addrFrom = isset($choices['adres'], $all[(int) $choices['adres']]) ? (int) $choices['adres'] : self::bestAddress(array_values($all));
        if ($addrFrom !== null && $addrFrom !== $keep) {
            foreach (array_merge(self::ADDRESS, ['lat', 'lng', 'geo_query']) as $f) {
                if (array_key_exists($f, $k)) {
                    $set[$f] = $all[$addrFrom][$f];
                }
            }
        }
        if (array_key_exists('alert_mail', $k)) {
            $set['alert_mail'] = max(array_map(static fn ($c) => (int) $c['alert_mail'], $all));
        }
        $notes = [];
        foreach ($all as $c) {
            $n = trim((string) $c['notes']);
            if ($n !== '' && $n !== 'Aangemaakt bij de import uit Moneybird.' && ! in_array($n, $notes, true)) {
                $notes[] = $n;
            }
        }
        $notes[]          = 'Samengevoegd op ' . date('d-m-Y') . ' met: ' . implode(', ', array_map(static fn ($d) => $d['name'] . ' (#' . $d['id'] . ')', $ds)) . '.';
        $set['notes']     = implode("\n\n", $notes);
        $set['active']    = max(array_map(static fn ($c) => (int) $c['active'], $all));
        if (array_key_exists('internal', $k)) {
            $set['internal'] = max(array_map(static fn ($c) => (int) $c['internal'], $all));
        }

        $db->transStart();
        foreach (self::tables() as $t) {
            $n = $db->table($t)->whereIn('customer_id', $drops)->countAllResults();
            if ($n) {
                $db->table($t)->whereIn('customer_id', $drops)->update(['customer_id' => $keep]);
                $out['moved'][$t] = $n;
            }
        }
        $out['sites'] = self::mergeSites($keep);

        // Onthouden voor imports en oude links
        $alias  = json_decode((string) Setting::get('customers.mbAlias', '{}'), true) ?: [];
        $merged = json_decode((string) Setting::get('customers.merged', '{}'), true) ?: [];
        $finalMb = (string) ($set['moneybird_contact_id'] ?? $k['moneybird_contact_id'] ?? '');
        foreach ($all as $c) {
            $mb = trim((string) $c['moneybird_contact_id']);
            if ($mb !== '' && $mb !== $finalMb) {
                $alias[$mb] = $keep;
            }
        }
        foreach ($alias as $mb => $to) {
            if (in_array((int) $to, $drops, true)) {
                $alias[$mb] = $keep;
            }
        }
        foreach ($merged as $from => $to) {
            if (in_array((int) $to, $drops, true)) {
                $merged[$from] = $keep;
            }
        }
        foreach ($drops as $d) {
            $merged[$d] = $keep;
        }

        $m->whereIn('id', $drops)->delete();
        $m->update($keep, $set);
        Setting::set('customers.mbAlias', json_encode($alias));
        Setting::set('customers.merged', json_encode($merged));
        $db->transComplete();
        if (! $db->transStatus()) {
            throw new RuntimeException('Samenvoegen mislukt; er is niets veranderd.');
        }

        return $out;
    }

    /**
     * Locaties van één klant met hetzelfde adres (postcode + huisnummer) samenvoegen:
     * alles met die site_id gaat naar de oudste locatie.
     */
    public static function mergeSites(int $customerId): int
    {
        $db    = db_connect();
        $sites = $db->table('sites')->where('customer_id', $customerId)->orderBy('id')->get()->getResultArray();
        $first = [];
        $n     = 0;
        $refs  = null;
        foreach ($sites as $s) {
            $key = self::addrKey($s);
            if ($key === '') {
                continue;
            }
            if (! isset($first[$key])) {
                $first[$key] = $s;

                continue;
            }
            if ($refs === null) {
                $refs = [];
                foreach ($db->listTables() as $tbl) {
                    $plain = $db->DBPrefix !== '' && str_starts_with($tbl, $db->DBPrefix) ? substr($tbl, strlen($db->DBPrefix)) : $tbl;
                    if ($plain !== 'sites' && in_array('site_id', $db->getFieldNames($plain), true)) {
                        $refs[] = $plain;
                    }
                }
            }
            $keepS = $first[$key];
            foreach ($refs as $t) {
                $db->table($t)->where('site_id', $s['id'])->update(['site_id' => $keepS['id']]);
            }
            $fill = [];
            foreach ($s as $f => $v) {
                if (! in_array($f, ['id', 'customer_id', 'created_at', 'updated_at'], true) && ($keepS[$f] === null || $keepS[$f] === '') && $v !== null && $v !== '') {
                    $fill[$f] = $v;
                }
            }
            if ($fill) {
                $db->table('sites')->where('id', $keepS['id'])->update($fill);
                $first[$key] = $keepS + $fill;
            }
            $db->table('sites')->where('id', $s['id'])->delete();
            $n++;
        }

        return $n;
    }

    /** Klant die bij dit Moneybird-contact hoort na samenvoegen */
    public static function aliasFor(string $mbContactId): ?int
    {
        $alias = json_decode((string) Setting::get('customers.mbAlias', '{}'), true) ?: [];

        return isset($alias[$mbContactId]) ? (int) $alias[$mbContactId] : null;
    }

    /** Doorverwijzing van een samengevoegde klant */
    public static function mergedInto(int $id): ?int
    {
        $merged = json_decode((string) Setting::get('customers.merged', '{}'), true) ?: [];

        return isset($merged[$id]) ? (int) $merged[$id] : null;
    }
}
