<?php

namespace App\Libraries;

use Throwable;

/**
 * Prijsgeschiedenis van diensten en abonnementen.
 *
 * Prijzen worden op veel plekken aangepast (handmatig, Vimexx-import, DSD,
 * kostenpools). In plaats van elke plek apart te laten loggen, vergelijkt sync()
 * de huidige prijzen met de laatst bekende waarde en legt elk verschil vast, met
 * de bron die de aanroeper meegeeft. Een sync zonder bron (achtergrond) vangt wat
 * er verder nog veranderd is.
 */
class PriceHistory
{
    public const FIELDS  = ['price' => 'verkoop', 'purchase_price' => 'inkoop'];
    public const SOURCES = [
        'begin'      => 'beginstand',
        'handmatig'  => 'handmatig',
        'vimexx'     => 'Vimexx-import',
        'dsd'        => 'DSD',
        'kostenpool' => 'kostenpool',
        'auto'       => 'automatisch',
    ];

    /**
     * Verschillen met de laatst vastgelegde waarde opslaan.
     *
     * @return int aantal vastgelegde wijzigingen
     */
    public static function sync(string $source = 'auto'): int
    {
        try {
            $db     = db_connect();
            $latest = [];
            // Laatste waarde per (soort, id, veld)
            $rows = $db->query('SELECT h.entity, h.entity_id, h.field, h.value FROM ' . $db->prefixTable('price_history') . ' h
                JOIN (SELECT entity, entity_id, field, MAX(id) AS id FROM ' . $db->prefixTable('price_history') . ' GROUP BY entity, entity_id, field) m ON m.id = h.id')->getResultArray();
            foreach ($rows as $r) {
                $latest[$r['entity'] . ':' . $r['entity_id'] . ':' . $r['field']] = $r['value'];
            }
            $now  = date('Y-m-d H:i:s');
            $user = null;
            if (! is_cli()) {
                try {
                    $user = auth()->id(); // geplande taak: niemand ingelogd
                } catch (Throwable $e) {
                    $user = null;
                }
            }
            $new  = [];
            foreach (['service' => 'services', 'subscription' => 'subscriptions'] as $entity => $table) {
                foreach ($db->table($table)->select('id, price, purchase_price')->get()->getResultArray() as $r) {
                    foreach (array_keys(self::FIELDS) as $field) {
                        $key = $entity . ':' . $r['id'] . ':' . $field;
                        if (array_key_exists($key, $latest) && self::same($latest[$key], $r[$field])) {
                            continue;
                        }
                        if (! array_key_exists($key, $latest) && $r[$field] === null) {
                            continue; // nooit een waarde gehad
                        }
                        $new[] = ['entity' => $entity, 'entity_id' => $r['id'], 'field' => $field, 'value' => $r[$field],
                            'valid_from' => $now, 'source' => array_key_exists($key, $latest) ? $source : 'begin', 'user_id' => $user];
                    }
                }
            }
            foreach (array_chunk($new, 200) as $chunk) {
                $db->table('price_history')->insertBatch($chunk);
            }

            return count($new);
        } catch (Throwable $e) {
            log_message('error', 'Prijsgeschiedenis: ' . $e->getMessage()); // bv. migratie nog niet gedraaid

            return 0;
        }
    }

    private static function same($a, $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return abs((float) $a - (float) $b) < 0.00005;
    }

    /**
     * Verloop van een dienst: de dienst zelf en (optioneel) zijn abonnementen.
     *
     * @return list<array{entity:string, entity_id:int, field:string, value:?float, valid_from:string, source:string, label:string}>
     */
    public static function forService(int $serviceId, bool $withSubscriptions = true): array
    {
        $db   = db_connect();
        $subs = [];
        if ($withSubscriptions) {
            foreach ($db->table('subscriptions s')->select('s.id, s.label, c.name AS customer')->join('customers c', 'c.id = s.customer_id')
                ->where('s.service_id', $serviceId)->get()->getResultArray() as $s) {
                $subs[(int) $s['id']] = $s['customer'] . ($s['label'] ? ' · ' . $s['label'] : '');
            }
        }
        $q = $db->table('price_history')->groupStart()->where('entity', 'service')->where('entity_id', $serviceId)->groupEnd();
        if ($subs !== []) {
            $q->orGroupStart()->where('entity', 'subscription')->whereIn('entity_id', array_keys($subs))->groupEnd();
        }
        $out = [];
        foreach ($q->orderBy('valid_from', 'DESC')->orderBy('id', 'DESC')->get()->getResultArray() as $r) {
            if ($r['entity'] === 'subscription' && $r['source'] === 'begin' && $r['value'] === null) {
                continue; // abonnement zonder eigen prijs: niet interessant
            }
            $r['label'] = $r['entity'] === 'service' ? 'dienst' : ($subs[(int) $r['entity_id']] ?? 'abonnement');
            $out[]      = $r;
        }

        return $out;
    }

    /**
     * Marge per jaar (factuurdatum) per dienst, uit de vastgelegde factuurregels.
     *
     * @return array<int,array<int,array{revenue:float,purchase:float,lines:int,estimated:int,manual:int,missing:int}>> dienst-ID => jaar => cijfers
     */
    public static function yearly(?int $serviceId = null): array
    {
        $db = db_connect();
        $q  = $db->table('invoice_lines')->select('service_id, created_at, total, purchase_total, purchase_estimated');
        if ($serviceId !== null) {
            $q->where('service_id', $serviceId);
        }
        $out = [];
        foreach ($q->get()->getResultArray() as $l) {
            $sid  = (int) $l['service_id'];
            $year = (int) substr((string) $l['created_at'], 0, 4) ?: (int) date('Y');
            $c    = &$out[$sid][$year];
            $c ??= ['revenue' => 0.0, 'purchase' => 0.0, 'lines' => 0, 'estimated' => 0, 'manual' => 0, 'missing' => 0];
            $c['revenue'] += (float) $l['total'];
            $c['purchase'] += (float) $l['purchase_total'];
            $c['lines']++;
            $c['estimated'] += (int) $l['purchase_estimated'] === 1 ? 1 : 0; // inkoop van nu ingevuld
            $c['manual'] += (int) $l['purchase_estimated'] === 2 ? 1 : 0;    // door jou opgegeven
            $c['missing'] += $l['purchase_total'] === null ? 1 : 0;
            unset($c);
        }

        return $out;
    }

    /**
     * Geschatte inkoop van oude factuurregels van één dienst en één jaar vervangen
     * door een opgegeven prijs per eenheid (blijft gemarkeerd als handmatig geschat).
     */
    public static function setEstimated(int $serviceId, int $year, float $unitPurchase): int
    {
        $db = db_connect();
        $db->table('invoice_lines')->where('service_id', $serviceId)->whereIn('purchase_estimated', [1, 2])
            ->where('created_at >=', $year . '-01-01 00:00:00')->where('created_at <=', $year . '-12-31 23:59:59')
            ->set('purchase_price', round($unitPurchase, 2))
            ->set('purchase_total', 'ROUND(' . round($unitPurchase, 2) . ' * quantity, 2)', false)
            ->set('purchase_estimated', 2) // 2 = door jou opgegeven
            ->update();

        return $db->affectedRows();
    }
}
