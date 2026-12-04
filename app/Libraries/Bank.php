<?php

namespace App\Libraries;

use App\Models\BankAccountModel;
use App\Models\BankTransactionModel;
use App\Models\InvoiceModel;
use App\Models\PurchaseDocModel;
use RuntimeException;
use Throwable;

/**
 * Bankmutaties ophalen (bunq) en koppelen aan verkoopfacturen (ontvangsten) en
 * inkoopdocumenten (betalingen). Zeker = automatisch; twijfel = voorstel om te bevestigen.
 */
class Bank
{
    public static function ready(): bool
    {
        return db_connect()->tableExists('bank_transactions');
    }

    /** Ophalen en koppelen; voor de geplande taak en de knop */
    public static function sync(): array
    {
        if (! Bunq::connected()) {
            throw new RuntimeException('bunq is nog niet verbonden (Bank › Instellingen).');
        }
        $since = date('Y-m-d', strtotime('-' . max(1, (int) Setting::get('bank.days', '90')) . ' days'));
        $new   = 0;
        foreach (Bunq::accounts() as $a) {
            $acc = model(BankAccountModel::class)->where('source', 'bunq')->where('external_id', $a['id'])->first();
            $row = ['source' => 'bunq', 'external_id' => $a['id'], 'iban' => $a['iban'], 'name' => $a['name'], 'balance' => $a['balance'], 'currency' => $a['currency'], 'synced_at' => date('Y-m-d H:i:s')];
            if ($acc) {
                model(BankAccountModel::class)->update($acc['id'], $row);
                $accId = (int) $acc['id'];
                if (! $acc['active']) {
                    continue;
                }
            } else {
                $accId = (int) model(BankAccountModel::class)->insert($row + ['active' => 1]);
            }
            $last = model(BankTransactionModel::class)->selectMax('external_id', 'm')->where('account_id', $accId)->first()['m'] ?? null;
            // external_id is tekst; hoogste numerieke ID zoeken
            $lastId = null;
            if ($last !== null) {
                $r      = db_connect()->query('SELECT MAX(CAST(external_id AS UNSIGNED)) AS m FROM ' . db_connect()->prefixTable('bank_transactions') . ' WHERE account_id = ?', [$accId])->getRowArray();
                $lastId = $r['m'] ? (string) $r['m'] : null;
            }
            $mbUntil = db_connect()->query('SELECT MAX(date) AS d FROM ' . db_connect()->prefixTable('bank_transactions') . " WHERE account_id = ? AND external_id LIKE 'mb%'", [$accId])->getRowArray()['d'] ?? null;
            foreach (Bunq::payments($a['id'], $lastId, $since) as $p) {
                $ext = (string) $p['id'];
                if ($mbUntil !== null && substr((string) $p['created'], 0, 10) <= $mbUntil) {
                    continue; // deze periode komt al uit de Moneybird-import
                }
                if (model(BankTransactionModel::class)->where('account_id', $accId)->where('external_id', $ext)->first()) {
                    continue;
                }
                $cp = $p['counterparty_alias'] ?? [];
                model(BankTransactionModel::class)->insert([
                    'account_id'        => $accId,
                    'external_id'       => $ext,
                    'date'              => substr((string) $p['created'], 0, 10),
                    'booked_at'         => substr((string) $p['created'], 0, 19),
                    'amount'            => round((float) ($p['amount']['value'] ?? 0), 2),
                    'currency'          => (string) ($p['amount']['currency'] ?? 'EUR'),
                    'counterparty'      => mb_substr((string) ($cp['display_name'] ?? ''), 0, 255) ?: null,
                    'counterparty_iban' => PurchaseIntake::normIban($cp['iban'] ?? null),
                    'description'       => (string) ($p['description'] ?? ''),
                    'type'              => mb_substr((string) ($p['type'] ?? ''), 0, 30),
                ]);
                $new++;
            }
        }
        Setting::set('bank.syncedAt', date('Y-m-d H:i:s'));
        $m = self::matchAll();

        return ['new' => $new] + $m;
    }

    public static function cron(): string
    {
        if (! self::ready() || ! Bunq::connected()) {
            return 'Bank: bunq niet verbonden.';
        }
        try {
            $r = self::sync();

            return 'Bank: ' . $r['new'] . ' nieuwe mutaties, ' . $r['auto'] . ' automatisch gekoppeld, ' . $r['suggest'] . ' voorstellen.';
        } catch (Throwable $e) {
            return 'Bank ophalen mislukt: ' . $e->getMessage();
        }
    }

    // ------------------------------------------------------------------ koppelen

    /** Alle ongekoppelde mutaties proberen te koppelen */
    public static function matchAll(): array
    {
        $own  = array_filter(array_map(static fn ($a) => PurchaseIntake::normIban($a['iban']), model(BankAccountModel::class)->findAll()));
        $auto = $sug = 0;
        foreach (model(BankTransactionModel::class)->where('match_type', null)->orderBy('date')->findAll(2000) as $t) {
            // Overboekingen tussen eigen rekeningen
            if ($t['counterparty_iban'] && in_array($t['counterparty_iban'], $own, true)) {
                model(BankTransactionModel::class)->update($t['id'], ['match_type' => 'genegeerd', 'match_by' => 'auto', 'suggest_why' => 'eigen rekening']);

                continue;
            }
            $m = (float) $t['amount'] > 0 ? self::findSales($t) : self::findPurchase($t);
            if ($m === null) {
                if ($t['suggest_type']) {
                    model(BankTransactionModel::class)->update($t['id'], ['suggest_type' => null, 'suggest_id' => null, 'suggest_why' => null]);
                }

                continue;
            }
            if ($m['sure'] && Setting::get('bank.autoMatch', '1') === '1') {
                self::link((int) $t['id'], $m['type'], $m['id'], 'auto');
                $auto++;
            } else {
                model(BankTransactionModel::class)->update($t['id'], ['suggest_type' => $m['type'], 'suggest_id' => $m['id'], 'suggest_why' => $m['why']]);
                $sug++;
            }
        }

        return ['auto' => $auto, 'suggest' => $sug];
    }

    private static function compact(string $s): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s));
    }

    /** Ontvangst → openstaande verkoopfactuur */
    private static function findSales(array $t): ?array
    {
        if (! Invoices::ready()) {
            return null;
        }
        $amount = (float) $t['amount'];
        $desc   = self::compact((string) $t['description']);
        $open   = model(InvoiceModel::class)->where('status', 'open')->where('kind', 'factuur')->findAll();
        foreach ($open as $i) {
            $num = self::compact((string) $i['number']);
            if ($num !== '' && str_contains($desc, $num) && $amount <= Invoices::openAmount($i) + 0.01) {
                return ['type' => 'verkoop', 'id' => (int) $i['id'], 'sure' => true, 'why' => 'factuurnummer in omschrijving'];
            }
        }
        $same = array_values(array_filter($open, static fn ($i) => abs(Invoices::openAmount($i) - $amount) < 0.005));
        $byName = array_values(array_filter($same, static fn ($i) => self::similar((string) $t['counterparty'], (string) $i['cust_name'])));
        if (count($byName) === 1) {
            return ['type' => 'verkoop', 'id' => (int) $byName[0]['id'], 'sure' => false, 'why' => 'zelfde bedrag en naam'];
        }
        if (count($same) === 1) {
            return ['type' => 'verkoop', 'id' => (int) $same[0]['id'], 'sure' => false, 'why' => 'zelfde bedrag'];
        }

        return null;
    }

    /** Betaling → onbetaald inkoopdocument */
    private static function findPurchase(array $t): ?array
    {
        $amount = -(float) $t['amount'];
        $desc   = self::compact((string) $t['description']);
        // "Betaald" volgens Moneybird telt niet meer zodra bunq de bank is (parallel draaien):
        // dan betaalt juist deze bunq-mutatie het document.
        $bs     = MoneybirdImport::bunqStart();
        $docs   = model(PurchaseDocModel::class)->where('paid_at', null)->where('total_incl IS NOT NULL', null, false)
            ->groupStart()->where('state', null)->orWhereNotIn('state', ['paid', 'pending_payment']);
        if ($bs !== null) {
            $docs->orWhere('date >=', date('Y-m-d', strtotime($bs . ' -60 days')));
        }
        $docs = $docs->groupEnd()->findAll();
        $same = array_values(array_filter($docs, static fn ($d) => abs((float) $d['total_incl'] - $amount) < 0.005));
        foreach ($same as $d) {
            $ref = self::compact((string) $d['reference']);
            if (($t['counterparty_iban'] && $d['supplier_iban'] && $t['counterparty_iban'] === $d['supplier_iban']) || ($ref !== '' && strlen($ref) >= 4 && str_contains($desc, $ref))) {
                return ['type' => 'inkoop', 'id' => (int) $d['id'], 'sure' => true, 'why' => $t['counterparty_iban'] === $d['supplier_iban'] ? 'zelfde bedrag en IBAN' : 'factuurnummer in omschrijving'];
            }
        }
        $byName = array_values(array_filter($same, static fn ($d) => self::similar((string) $t['counterparty'], (string) $d['supplier_name'])));
        if (count($byName) === 1) {
            return ['type' => 'inkoop', 'id' => (int) $byName[0]['id'], 'sure' => false, 'why' => 'zelfde bedrag en naam'];
        }
        if (count($same) === 1) {
            return ['type' => 'inkoop', 'id' => (int) $same[0]['id'], 'sure' => false, 'why' => 'zelfde bedrag'];
        }

        return null;
    }

    private static function similar(string $a, string $b): bool
    {
        $a = PurchaseIntake::normName($a);
        $b = PurchaseIntake::normName($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if (str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }
        similar_text($a, $b, $pct);

        return $pct >= 75;
    }

    /**
     * Mutatie koppelen: verkoop → betaling op de factuur; inkoop → document betaald.
     */
    public static function link(int $txId, string $type, int $targetId, string $by = 'hand', ?string $ledgerCode = null): void
    {
        $t = model(BankTransactionModel::class)->find($txId);
        if (! $t || $t['match_type'] !== null) {
            throw new RuntimeException('Deze mutatie is al gekoppeld.');
        }
        if ($by === 'hand') {
            Journal::assertOpen($t['date'], 'Deze bankmutatie');
        }
        $ref = 'bunq ' . $t['date'] . ($t['counterparty'] ? ' ' . $t['counterparty'] : '');
        if ($type === 'verkoop') {
            $inv = model(InvoiceModel::class)->find($targetId);
            if (! $inv || ((float) $t['amount'] > 0) !== ($inv['kind'] === 'factuur')) {
                throw new RuntimeException((float) $t['amount'] > 0 ? 'Een ontvangst koppel je aan een factuur, niet aan een creditnota.' : 'Een afschrijving koppel je aan een creditnota (terugbetaling) of aan inkoop.');
            }
            Invoices::addPayment($targetId, $t['date'], (float) $t['amount'], 'bunq', mb_substr($ref, 0, 255));
        } elseif ($type === 'inkoop') {
            $d = model(PurchaseDocModel::class)->find($targetId);
            if (! $d) {
                throw new RuntimeException('Inkoopdocument niet gevonden.');
            }
            model(PurchaseDocModel::class)->update($targetId, ['paid_at' => $t['date'], 'paid_total' => -(float) $t['amount'], 'paid_method' => 'bunq']);
        } elseif ($type === 'grootboek') {
            if ($ledgerCode === null || ! isset(Ledgers::all()[$ledgerCode])) {
                throw new RuntimeException('Kies een grootboekrekening.');
            }
        } elseif ($type !== 'genegeerd') {
            throw new RuntimeException('Onbekende koppeling.');
        }
        model(BankTransactionModel::class)->update($txId, ['match_type' => $type, 'match_id' => in_array($type, ['genegeerd', 'grootboek'], true) ? null : $targetId, 'match_by' => $by,
            'suggest_type' => null, 'suggest_id' => null, 'ledger_code' => $type === 'grootboek' ? $ledgerCode : null]);
    }

    /** Koppeling ongedaan maken */
    public static function unlink(int $txId): void
    {
        $t = model(BankTransactionModel::class)->find($txId);
        if (! $t || $t['match_type'] === null) {
            return;
        }
        Journal::assertOpen($t['date'], 'Deze bankmutatie');
        if ($t['match_type'] === 'verkoop' && $t['match_id']) {
            foreach (model(\App\Models\InvoicePaymentModel::class)->where('invoice_id', $t['match_id'])->where('method', 'bunq')->where('date', $t['date'])->findAll() as $p) {
                if (abs((float) $p['amount'] - (float) $t['amount']) < 0.005) {
                    Invoices::deletePayment((int) $t['match_id'], (int) $p['id']);
                    break;
                }
            }
        } elseif ($t['match_type'] === 'inkoop' && $t['match_id']) {
            model(PurchaseDocModel::class)->update($t['match_id'], ['paid_at' => null, 'paid_total' => null, 'paid_method' => null]);
        }
        model(BankTransactionModel::class)->update($txId, ['match_type' => null, 'match_id' => null, 'match_by' => null, 'ledger_code' => null]);
    }
}
