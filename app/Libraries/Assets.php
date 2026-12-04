<?php

namespace App\Libraries;

use App\Models\AssetChangeModel;
use App\Models\AssetModel;
use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use RuntimeException;

/**
 * Bezittingen (vaste activa): aanschaf, lineaire afschrijving, handmatige waardeveranderingen
 * en afvoeren (verkopen, afdanken, privé nemen). Zoals in Moneybird bestaat de waarde uit de
 * aanschafwaarde plus alle waardeveranderingen; elke verandering wordt een memoriaalboeking
 * (afschrijvingskosten aan de bezittingsrekening).
 *
 * Eigen afschrijvingsregels worden bij elke journaalsync bijgewerkt naar het plan; in een
 * afgesloten periode blijven ze staan. Een bezitting uit Moneybird volgt zolang Moneybird
 * aan staat de afschrijvingen van Moneybird (die komen met de import), zodat er niets dubbel gaat.
 */
class Assets
{
    public const COST = '4850';
    public const RESULT = '4860';
    public const TYPES = ['lineair' => 'Afschrijving', 'handmatig' => 'Waardeverandering', 'verkoop' => 'Verkocht', 'afboeking' => 'Afgeboekt'];
    public const REASONS = ['verkocht' => 'Verkocht', 'afgedankt' => 'Afgedankt / kapot', 'prive' => 'Privé genomen'];

    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= db_connect()->tableExists('asset_changes');
    }

    /** Afschrijven per maand (standaard, zoals Moneybird) of per jaar */
    public static function perYear(): bool
    {
        return Setting::get('assets.period', 'maand') === 'jaar';
    }

    /** Balansrekeningen voor bezittingen (activa onder 1000) */
    public static function balanceAccounts(): array
    {
        return array_filter(Ledgers::all(), static fn ($l) => $l['category'] === 'activa' && strcmp((string) $l['code'], '1000') < 0);
    }

    public static function changes(int $assetId): array
    {
        return model(AssetChangeModel::class)->where('asset_id', $assetId)->orderBy('date')->orderBy('id')->findAll();
    }

    public static function bookValue(array $a, ?string $date = null, ?array $changes = null): float
    {
        $v = (float) $a['purchase_value'];
        foreach ($changes ?? self::changes((int) $a['id']) as $c) {
            if ($date === null || $c['date'] <= $date) {
                $v += (float) $c['amount'];
            }
        }

        return round($v, 2);
    }

    /** Moneybird is (nog) leidend voor deze bezitting */
    public static function moneybirdLeads(array $a): bool
    {
        return ($a['external_id'] ?? null) !== null && ! Moneybird::switchedOff() && (new Moneybird())->hasCredentials();
    }

    /** Eigen regel die het plan mag bijwerken (niet geïmporteerd, niet handmatig, niet afgesloten) */
    private static function isOwnOpen(array $c, ?string $locked): bool
    {
        return $c['external_id'] === null && in_array($c['type'], ['lineair', 'verkoop', 'afboeking'], true) && ($locked === null || $c['date'] > $locked);
    }

    private static function monthsFrom(string $startYm, string $date): int
    {
        return ((int) substr($date, 0, 4) - (int) substr($startYm, 0, 4)) * 12 + (int) substr($date, 5, 2) - (int) substr($startYm, 5, 2) + 1;
    }

    /**
     * De eigen regels zoals het plan ze wil: afschrijving per periode over de resterende levensduur
     * (handmatige waardeveranderingen tellen mee) en bij afvoeren de rest van de boekwaarde eraf.
     *
     * @param list<array> $fixed regels die blijven zoals ze zijn
     *
     * @return list<array{type:string,date:string,amount:float,description:string}>
     */
    public static function desired(array $a, array $fixed, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        if (self::moneybirdLeads($a)) {
            return [];
        }
        $P     = (float) $a['purchase_value'];
        $R     = (float) $a['residual_value'];
        $N     = (int) $a['lifespan_months'];
        $disp  = $a['disposal_date'] ?: null;
        $out   = [];
        $sumTo = static function (string $d, bool $withDisposals = false) use (&$out, $fixed) {
            $s = 0.0;
            foreach (array_merge($fixed, $out) as $c) {
                if ($c['date'] <= $d && ($withDisposals || ! in_array($c['type'], ['verkoop', 'afboeking'], true))) {
                    $s += (float) $c['amount'];
                }
            }

            return $s;
        };

        if ((int) $a['depreciate'] === 1 && $N > 0 && $P - $R > 0.004) {
            $startYm = substr((string) ($a['dep_start'] ?: $a['purchase_date']), 0, 7);
            $endLife = date('Y-m-t', strtotime($startYm . '-01 +' . ($N - 1) . ' months'));
            $ends    = [];
            if (self::perYear()) {
                for ($y = (int) substr($startYm, 0, 4); $y <= (int) substr($endLife, 0, 4); $y++) {
                    $ends[] = min($y . '-12-31', $endLife);
                }
            } else {
                for ($m = 0; $m < $N; $m++) {
                    $ends[] = date('Y-m-t', strtotime($startYm . '-01 +' . $m . ' months'));
                }
            }
            if ($disp) {
                $ends   = array_values(array_filter($ends, static fn ($e) => $e < $disp));
                $ends[] = $disp;
            }
            $prevEnd = '0000-00-00';
            $prevM   = 0;
            foreach ($ends as $d) {
                if ($d > $today || $d < $startYm . '-01') {
                    break;
                }
                $mTo = min($N, self::monthsFrom($startYm, $d));
                // Vaste afschrijvingen (afgesloten, of uit Moneybird) in deze periode tellen als gedaan t/m hun maand
                $fixedIn = array_column(array_filter($fixed, static fn ($c) => $c['type'] === 'lineair' && $c['date'] > $prevEnd && $c['date'] <= $d), 'date');
                if ($fixedIn) {
                    $prevM = max($prevM, min($N, self::monthsFrom($startYm, max($fixedIn))));
                }
                $mp = $mTo - $prevM;
                if ($mp > 0) {
                    $bv  = $P + $sumTo($d);
                    $amt = round(($bv - $R) * $mp / ($N - $prevM), 2);
                    $amt = max(0.0, min($amt, round($bv - $R, 2)));
                    if ($amt >= 0.005) {
                        $out[] = ['type' => 'lineair', 'date' => $d, 'amount' => -$amt,
                            'description' => 'Afschrijving ' . (self::perYear() ? substr($d, 0, 4) : substr($d, 5, 2) . '-' . substr($d, 0, 4)) . ($mp > 1 && ! self::perYear() ? ' (' . $mp . ' mnd)' : '')];
                    }
                }
                $prevEnd = $d;
                $prevM   = $mTo;
            }
        }

        if ($disp && $disp <= $today && ! array_filter($fixed, static fn ($c) => in_array($c['type'], ['verkoop', 'afboeking'], true))) {
            $bv = round($P + $sumTo($disp, true), 2);
            if (abs($bv) >= 0.005) {
                $out[] = ['type' => $a['disposal_reason'] === 'verkocht' ? 'verkoop' : 'afboeking', 'date' => $disp, 'amount' => -$bv,
                    'description' => (self::REASONS[$a['disposal_reason']] ?? 'Afgevoerd') . ': boekwaarde eraf'];
            }
        }

        return $out;
    }

    /** Eigen regels van één bezitting bijwerken naar het plan (alleen wat verandert) */
    public static function regenerate(array $a): int
    {
        $locked = Journal::lockedUntil();
        $all    = self::changes((int) $a['id']);
        $own    = array_values(array_filter($all, static fn ($c) => self::isOwnOpen($c, $locked)));
        $fixed  = array_values(array_filter($all, static fn ($c) => ! self::isOwnOpen($c, $locked)));
        $want   = self::desired($a, $fixed);
        $m      = model(AssetChangeModel::class);
        $n      = 0;
        foreach ($want as $w) {
            $i = null;
            foreach ($own as $k => $o) {
                if ($o['type'] === $w['type'] && $o['date'] === $w['date']) {
                    $i = $k;
                    break;
                }
            }
            if ($i !== null) {
                $o = $own[$i];
                unset($own[$i]);
                if (abs((float) $o['amount'] - $w['amount']) >= 0.005 || $o['description'] !== $w['description']) {
                    $m->update($o['id'], ['amount' => $w['amount'], 'description' => $w['description']]);
                    $n++;
                }
            } else {
                $m->insert(['asset_id' => $a['id'], 'date' => $w['date'], 'type' => $w['type'], 'amount' => $w['amount'], 'description' => $w['description'], 'external' => 0]);
                $n++;
            }
        }
        foreach ($own as $o) {
            $m->delete($o['id']);
            $n++;
        }

        return $n;
    }

    public static function regenerateAll(): int
    {
        if (! self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (model(AssetModel::class)->findAll() as $a) {
            $n += self::regenerate($a);
        }

        return $n;
    }

    /** Journaalboekingen uit de waardeveranderingen */
    public static function entries(string $start): array
    {
        if (! self::ready()) {
            return [];
        }
        $assets = array_column(model(AssetModel::class)->findAll(), null, 'id');
        $out    = [];
        foreach (model(AssetChangeModel::class)->where('date >=', $start)->where('external', 0)->findAll() as $c) {
            $a = $assets[(int) $c['asset_id']] ?? null;
            if (! $a) {
                continue;
            }
            $amt     = round((float) $c['amount'], 2);
            $balance = $a['ledger_code'] ?: '0200';
            $isOut   = in_array($c['type'], ['verkoop', 'afboeking'], true);
            $counter = $isOut ? self::RESULT : ($a['cost_code'] ?: self::COST);
            $lines   = [
                ['account' => $counter, 'amount' => -$amt, 'description' => $a['name']],
                ['account' => $balance, 'amount' => $amt, 'description' => $a['name']],
            ];
            // Opbrengst bij verkoop of privé nemen: van omzet/privé naar het boekresultaat
            if ($isOut && $c['external_id'] === null && (float) $a['disposal_proceeds'] > 0 && $a['disposal_account']) {
                $p       = round((float) $a['disposal_proceeds'], 2);
                $lines[] = ['account' => $a['disposal_account'], 'amount' => $p, 'description' => 'opbrengst ' . $a['name']];
                $lines[] = ['account' => self::RESULT, 'amount' => -$p, 'description' => 'opbrengst ' . $a['name']];
            }
            $out[] = ['journal' => 'memoriaal', 'source' => 'activa', 'source_id' => (int) $c['id'], 'date' => $c['date'],
                'description' => (self::TYPES[$c['type']] ?? 'Waardeverandering') . ' ' . $a['name'] . ($c['type'] === 'lineair' ? ' (' . $c['description'] . ')' : ''),
                'reference' => 'ACT-' . $a['id'], 'lines' => $lines];
        }

        return $out;
    }

    // ------------------------------------------------------------------ investeringen zonder bezitting

    /** Rekening van een inkoopregel (eigen of via de Moneybird-vertaling) */
    public static function lineCode(array $l): ?string
    {
        if ($l['ledger_id'] === null) {
            return null;
        }

        return Ledgers::codeOf($l['ledger_id']) ?? MoneybirdImport::ledgerFor((string) $l['ledger_id'], '4990');
    }

    /** Geboekte inkoopregels op een bezittingsrekening waar (nog) geen bezitting bij hoort */
    public static function unlinkedLines(): array
    {
        if (! self::ready()) {
            return [];
        }
        $codes   = self::balanceAccounts();
        $linked  = array_map('intval', array_column(model(AssetModel::class)->select('purchase_line_id')->where('purchase_line_id IS NOT NULL', null, false)->findAll(), 'purchase_line_id'));
        $ignored = array_map('intval', json_decode((string) Setting::get('assets.ignoredLines', '[]'), true) ?: []);
        $docs    = model(PurchaseDocModel::class)->select('id, date, supplier_name, reference, review')->where('date >=', Journal::start())
            ->groupStart()->where('review', 'geboekt')->orWhere('review', null)->groupEnd()->findAll();
        if (! $docs) {
            return [];
        }
        $docs = array_column($docs, null, 'id');
        $out  = [];
        foreach (model(PurchaseDocLineModel::class)->whereIn('doc_id', array_keys($docs))->findAll() as $l) {
            $code = self::lineCode($l);
            if ($code === null || ! isset($codes[$code]) || in_array((int) $l['id'], $linked, true) || in_array((int) $l['id'], $ignored, true) || (float) $l['total_excl'] <= 0) {
                continue;
            }
            $out[] = $l + ['code' => $code, 'doc' => $docs[(int) $l['doc_id']]];
        }
        usort($out, static fn ($x, $y) => strcmp($y['doc']['date'], $x['doc']['date']));

        return $out;
    }

    /** Voorstel voor een nieuwe bezitting vanuit een inkoopregel */
    public static function fromLine(int $lineId): ?array
    {
        $l = model(PurchaseDocLineModel::class)->find($lineId);
        if (! $l) {
            return null;
        }
        $d    = model(PurchaseDocModel::class)->find($l['doc_id']);
        $code = self::lineCode($l);

        return [
            'name' => trim((string) $l['description']) !== '' ? mb_substr(trim((string) $l['description']), 0, 255) : (string) ($d['supplier_name'] ?? 'Bezitting'),
            'ledger_code' => isset(self::balanceAccounts()[$code]) ? $code : '0200', 'purchase_date' => $d['date'] ?? date('Y-m-d'),
            'purchase_value' => (float) $l['total_excl'], 'purchase_doc_id' => (int) $l['doc_id'], 'purchase_line_id' => $lineId,
            'lifespan_months' => 60, 'residual_value' => 0, 'depreciate' => 1,
        ];
    }

    /** Totale investeringen per aanschafjaar (voor de kleinschaligheidsinvesteringsaftrek) */
    public static function perYearTotals(): array
    {
        $t = [];
        foreach (model(AssetModel::class)->findAll() as $a) {
            $y = substr((string) $a['purchase_date'], 0, 4);
            if ((float) $a['purchase_value'] >= 450) {
                $t[$y] = ($t[$y] ?? 0) + (float) $a['purchase_value'];
            }
        }
        krsort($t);

        return $t;
    }

    public static function assertEditable(array $a): void
    {
        if ($a['external_id'] !== null && self::moneybirdLeads($a)) {
            throw new RuntimeException('Deze bezitting komt uit Moneybird en Moneybird staat nog aan: wijzig hem daar (de import neemt het over).');
        }
    }
}
