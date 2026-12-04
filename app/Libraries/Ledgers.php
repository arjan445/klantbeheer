<?php

namespace App\Libraries;

use App\Models\LedgerAccountModel;

/**
 * Eigen rekeningschema (grootboekrekeningen). Inkoopregels verwijzen ernaar met
 * ledger_id "gb:<code>"; regels uit Moneybird houden hun Moneybird-grootboek-ID.
 */
class Ledgers
{
    public const CATEGORIES = ['inkoop' => 'Inkoop (kostprijs)', 'kosten' => 'Bedrijfskosten', 'activa' => 'Investering (balans)', 'omzet' => 'Omzet', 'passiva' => 'Passiva'];

    /** @return array<string,array> code => rekening (actief, of alles) */
    public static function all(bool $activeOnly = true): array
    {
        static $cache = [];
        $key = $activeOnly ? 'a' : 'x';
        if (! isset($cache[$key])) {
            $cache[$key] = [];
            if (db_connect()->tableExists('ledger_accounts')) {
                $q = model(LedgerAccountModel::class)->orderBy('code');
                if ($activeOnly) {
                    $q->where('active', 1);
                }
                foreach ($q->findAll() as $l) {
                    $cache[$key][$l['code']] = $l;
                }
            }
        }

        return $cache[$key];
    }

    /** Rekeningen voor inkoopregels (inkoop, kosten, investeringen) */
    public static function forPurchases(): array
    {
        return array_filter(self::all(), static fn ($l) => in_array($l['category'], ['inkoop', 'kosten', 'activa'], true));
    }

    public static function id(string $code): string
    {
        return 'gb:' . $code;
    }

    public static function codeOf(?string $ledgerId): ?string
    {
        return $ledgerId !== null && str_starts_with($ledgerId, 'gb:') ? substr($ledgerId, 3) : null;
    }

    public static function label(string $code): string
    {
        $l = self::all(false)[$code] ?? null;

        return $l ? $code . ' ' . $l['name'] : $code;
    }

    /** Soort (materiaal/kleinmateriaal/overig) van een eigen rekening, of null */
    public static function kind(string $code): ?string
    {
        return self::all(false)[$code]['kind'] ?? null;
    }
}
