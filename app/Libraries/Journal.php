<?php

namespace App\Libraries;

use App\Models\BankAccountModel;
use App\Models\BankTransactionModel;
use App\Models\InvoiceItemModel;
use App\Models\InvoiceModel;
use App\Models\InvoicePaymentModel;
use App\Models\JournalEntryModel;
use App\Models\JournalLineModel;
use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use App\Models\VatReturnModel;
use RuntimeException;

/**
 * Het journaal (dubbel boekhouden).
 *
 * Boekingen uit facturen, ontvangsten, inkoop en de bank worden automatisch gemaakt en
 * bijgewerkt (sync) zolang hun periode open is. Afgesloten periodes (na een btw-aangifte)
 * veranderen nooit meer; een document dat daarna nog binnenkomt wordt op de eerste open
 * dag geboekt (late). Memoriaal is handwerk.
 *
 * Bedragen per regel met teken: + debet, - credit. Elke boeking telt op tot 0.
 */
class Journal
{
    /** Vaste rekeningen */
    public const KAS = '1000';
    public const KRUIS = '1050';
    public const BANK = '1100';
    public const DEBITEUREN = '1300';
    public const VOORBELASTING = '1500';
    public const BTW_HOOG = '1510';
    public const BTW_LAAG = '1511';
    public const BTW_VERLEGD = '1520';
    public const BTW_AFDRACHT = '1590';
    public const CREDITEUREN = '1600';
    public const VRAAGPOSTEN = '2999';
    public const PRIVE_STORT = '0920';
    public const EIGEN_VERMOGEN = '0900';
    public const AFRONDING = '9999';

    /** Omzetrekening en btw-rubriek per btw-code (verkoop) */
    public const SALES = [
        '21'      => ['8000', '1a', self::BTW_HOOG],
        '9'       => ['8010', '1b', self::BTW_LAAG],
        '0'       => ['8020', '1e', null],
        'verlegd' => ['8030', '1e', null],
        'vrij'    => ['8040', null, null],
    ];

    public const JOURNALS = ['verkoop' => 'Verkoop', 'inkoop' => 'Inkoop', 'bank' => 'Bank', 'kas' => 'Kas', 'memoriaal' => 'Memoriaal', 'begin' => 'Beginbalans'];

    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= db_connect()->tableExists('journal_entries');
    }

    /** Vanaf deze datum boekt klantbeheer (daarvoor: Moneybird / beginbalans) */
    public static function start(): string
    {
        $s = (string) Setting::get('journal.start', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : date('Y') . '-01-01';
    }

    /** Tot en met deze datum is de administratie afgesloten */
    public static function lockedUntil(): ?string
    {
        $s = (string) Setting::get('journal.lockedUntil', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : null;
    }

    public static function isLocked(?string $date): bool
    {
        $l = self::lockedUntil();

        return $date !== null && $l !== null && $date <= $l;
    }

    /** Fout als een datum in een afgesloten periode valt */
    public static function assertOpen(?string $date, string $what = 'Deze wijziging'): void
    {
        if (self::ready() && self::isLocked($date)) {
            throw new RuntimeException($what . ' valt in een afgesloten periode (t/m ' . datum(self::lockedUntil()) . ', na de btw-aangifte). Kies een latere datum of heropen de periode bij Boekhouding › Btw.');
        }
    }

    // ------------------------------------------------------------------ bijwerken

    /**
     * Alle automatische boekingen in open periodes bijwerken.
     *
     * @return array{created:int, updated:int, deleted:int}
     */
    public static function sync(): array
    {
        if (! self::ready()) {
            return ['created' => 0, 'updated' => 0, 'deleted' => 0];
        }
        if (Assets::ready()) {
            Assets::regenerateAll(); // afschrijvingen tot vandaag bijwerken
        }
        $want = [];
        foreach (self::expected() as $e) {
            $want[$e['source'] . ':' . $e['source_id']] = $e;
        }
        $stats = ['created' => 0, 'updated' => 0, 'deleted' => 0];
        $have  = [];
        foreach (model(JournalEntryModel::class)->where('source IS NOT NULL', null, false)->whereNotIn('source', ['btw'])->findAll() as $h) {
            $have[$h['source'] . ':' . $h['source_id']] = $h;
        }
        $db = db_connect();
        $db->transStart();
        foreach ($want as $k => $e) {
            $hash = sha1(json_encode([$e['date'], $e['description'], $e['lines']]));
            $old  = $have[$k] ?? null;
            if ($old) {
                if ($old['hash'] === $hash || self::isLocked($old['date'])) {
                    continue; // ongewijzigd, of vast in een afgesloten periode
                }
                if (self::isLocked($e['date'])) {
                    $e['date'] = date('Y-m-d', strtotime(self::lockedUntil() . ' +1 day'));
                    $e['late'] = 1;
                }
                model(JournalEntryModel::class)->update($old['id'], ['date' => $e['date'], 'journal' => $e['journal'], 'description' => $e['description'], 'reference' => $e['reference'], 'hash' => $hash, 'late' => $e['late'] ?? 0]);
                model(JournalLineModel::class)->where('entry_id', $old['id'])->delete();
                self::insertLines((int) $old['id'], $e['lines']);
                $stats['updated']++;
            } else {
                if (self::isLocked($e['date'])) {
                    $e['date'] = date('Y-m-d', strtotime(self::lockedUntil() . ' +1 day'));
                    $e['late'] = 1;
                }
                $id = (int) model(JournalEntryModel::class)->insert([
                    'date' => $e['date'], 'journal' => $e['journal'], 'source' => $e['source'], 'source_id' => $e['source_id'],
                    'description' => $e['description'], 'reference' => $e['reference'], 'hash' => $hash, 'late' => $e['late'] ?? 0,
                ]);
                self::insertLines($id, $e['lines']);
                $stats['created']++;
            }
        }
        foreach ($have as $k => $h) {
            if (! isset($want[$k]) && ! self::isLocked($h['date'])) {
                model(JournalLineModel::class)->where('entry_id', $h['id'])->delete();
                model(JournalEntryModel::class)->delete($h['id']);
                $stats['deleted']++;
            }
        }
        $db->transComplete();
        Setting::set('journal.syncedAt', date('Y-m-d H:i:s'));

        return $stats;
    }

    private static function insertLines(int $entryId, array $lines): void
    {
        foreach ($lines as $l) {
            if (abs($l['amount']) < 0.005) {
                continue;
            }
            model(JournalLineModel::class)->insert([
                'entry_id'     => $entryId,
                'account_code' => $l['account'],
                'amount'       => round($l['amount'], 2),
                'description'  => isset($l['description']) ? mb_substr((string) $l['description'], 0, 255) : null,
                'relation'     => $l['relation'] ?? null,
                'vat_box'      => $l['box'] ?? null,
                'vat_part'     => $l['part'] ?? null,
            ]);
        }
    }

    /** Alle boekingen zoals ze uit de documenten volgen */
    private static function expected(): array
    {
        $start = self::start();
        $out   = [];
        // Bankmutaties uit de Moneybird-import (dan boekt de bank de betaling al)
        $mbMut = [];
        if (Bank::ready()) {
            foreach (db_connect()->query('SELECT external_id FROM ' . db_connect()->prefixTable('bank_transactions') . " WHERE external_id LIKE 'mb%'")->getResultArray() as $r) {
                $mbMut[preg_replace('/^mb(\d+).*$/', '$1', $r['external_id'])] = true;
            }
        }
        if (Invoices::ready()) {
            foreach (model(InvoiceModel::class)->where('status !=', 'concept')->where('invoice_date >=', $start)->findAll() as $inv) {
                $out[] = self::forInvoice($inv);
            }
            foreach (model(InvoicePaymentModel::class)->select('invoice_payments.*, invoices.number, invoices.customer_id, invoices.cust_name')
                ->join('invoices', 'invoices.id = invoice_payments.invoice_id')
                ->whereIn('invoice_payments.method', ['bank', 'pin', 'contant', 'prive', 'afronding', 'mbbank'])->where('invoice_payments.date >=', $start)->findAll() as $p) {
                if ($p['method'] === 'mbbank' && isset($mbMut[substr((string) $p['reference'], 11)])) {
                    continue; // zit in de geïmporteerde bankmutatie
                }
                $acc   = match ($p['method']) { 'contant' => self::KAS, 'prive' => '0910', 'afronding' => self::AFRONDING, default => self::BANK };
                $out[] = ['journal' => $p['method'] === 'contant' ? 'kas' : 'bank', 'source' => 'ontvangst', 'source_id' => (int) $p['id'], 'date' => $p['date'],
                    'description' => 'Ontvangst factuur ' . $p['number'] . ' ' . $p['cust_name'], 'reference' => $p['number'], 'lines' => [
                        ['account' => $acc, 'amount' => (float) $p['amount']],
                        ['account' => self::DEBITEUREN, 'amount' => -(float) $p['amount'], 'relation' => 'C' . $p['customer_id']],
                    ]];
            }
        }
        $own = db_connect()->fieldExists('review', 'purchase_docs');
        $q   = model(PurchaseDocModel::class)->where('date >=', $start)->where('total_incl IS NOT NULL', null, false);
        if ($own) {
            $q->groupStart()->where('review', 'geboekt');
            if (Setting::get('journal.moneybird', '1') === '1') {
                $q->orWhere('review', null);
            }
            $q->groupEnd();
        }
        $docs = $q->findAll();
        if ($docs) {
            $lines = [];
            foreach (model(PurchaseDocLineModel::class)->whereIn('doc_id', array_column($docs, 'id'))->findAll() as $l) {
                $lines[(int) $l['doc_id']][] = $l;
            }
            foreach ($docs as $d) {
                $out[] = self::forPurchase($d, $lines[(int) $d['id']] ?? []);
                if ($d['paid_method'] === 'mbbank' && isset($mbMut[(string) ($d['paid_ref'] ?? '')])) {
                    continue; // betaling zit in de geïmporteerde bankmutatie
                }
                if ($own && $d['paid_at'] && in_array($d['paid_method'], ['kaart', 'bank', 'contant', 'prive', 'mbbank'], true) && $d['paid_at'] >= $start) {
                    $acc   = match ($d['paid_method']) { 'contant' => self::KAS, 'prive' => self::PRIVE_STORT, default => self::BANK };
                    $amt   = (float) ($d['paid_total'] ?? $d['total_incl']);
                    $out[] = ['journal' => $d['paid_method'] === 'contant' ? 'kas' : ($d['paid_method'] === 'prive' ? 'memoriaal' : 'bank'), 'source' => 'inkoopbetaling', 'source_id' => (int) $d['id'],
                        'date' => $d['paid_at'], 'description' => 'Betaling ' . ($d['supplier_name'] ?: 'inkoop') . ($d['reference'] ? ' ' . $d['reference'] : '') . ($d['paid_method'] === 'prive' ? ' (privé voorgeschoten)' : ''),
                        'reference' => $d['reference'] ? mb_substr($d['reference'], 0, 60) : null, 'lines' => [
                            ['account' => self::CREDITEUREN, 'amount' => $amt, 'relation' => self::supplierRel($d)],
                            ['account' => $acc, 'amount' => -$amt],
                        ]];
                }
            }
        }
        // Kilometers (na de overstap): per werkdag kosten tegen privé
        $superseded = [];
        if (db_connect()->tableExists('work_days')) {
            [$kmCost, $kmPriv] = Mileage::ownLedgers();
            foreach (model(\App\Models\WorkDayModel::class)->where('date >=', $start)->where('amount >', 0)->where('booked_sig IS NOT NULL', null, false)->findAll() as $d) {
                $jid = (string) $d['journal_id'];
                if ($jid !== '' && ! str_starts_with($jid, 'x')) {
                    continue; // staat in Moneybird (komt via de import)
                }
                if ($jid !== '') {
                    $superseded[substr($jid, 1)] = true;
                }
                $amt   = round((float) $d['amount'], 2);
                $desc  = mb_substr(Mileage::description($d), 0, 200);
                $out[] = ['journal' => 'memoriaal', 'source' => 'kilometers', 'source_id' => (int) $d['id'], 'date' => $d['date'], 'description' => 'Kilometers ' . datum($d['date']) . ' (' . aantal($d['km']) . ' km)',
                    'reference' => Mileage::reference($d['date']), 'lines' => [
                        ['account' => $kmCost, 'amount' => $amt, 'description' => $desc],
                        ['account' => $kmPriv, 'amount' => -$amt, 'description' => $desc],
                    ]];
            }
        }
        if (db_connect()->tableExists('mb_journal_docs')) {
            foreach (model(\App\Models\MbJournalDocModel::class)->where('date >=', $start)->findAll() as $j) {
                if (isset($superseded[$j['external_id']])) {
                    continue; // vervangen door de eigen kilometerboeking
                }
                $lines = [];
                foreach (json_decode((string) $j['entries'], true) ?: [] as $e) {
                    $lines[] = ['account' => MoneybirdImport::ledgerFor((string) $e['ledger']), 'amount' => round((float) $e['debit'] - (float) $e['credit'], 2), 'description' => $e['description'] ?: null];
                }
                $out[] = ['journal' => 'memoriaal', 'source' => 'mbmemoriaal', 'source_id' => (int) $j['id'], 'date' => $j['date'],
                    'description' => 'Memoriaal (Moneybird)' . ($j['reference'] ? ': ' . $j['reference'] : ''), 'reference' => $j['reference'] ? mb_substr($j['reference'], 0, 60) : null, 'lines' => $lines];
            }
        }
        foreach (Assets::entries($start) as $e) {
            $out[] = $e;
        }
        if (Bank::ready()) {
            $accCode = [];
            foreach (model(BankAccountModel::class)->findAll() as $a) {
                $accCode[(int) $a['id']] = $a['active'] ? ($a['ledger_code'] ?: self::BANK) : null;
            }
            foreach (model(BankTransactionModel::class)->where('date >=', $start)->findAll() as $t) {
                $bank = $accCode[(int) $t['account_id']] ?? null;
                if ($bank === null) {
                    continue;
                }
                $out[] = self::forBank($t, $bank);
            }
        }

        return $out;
    }

    private static function forInvoice(array $inv): array
    {
        $items = model(InvoiceItemModel::class)->where('invoice_id', $inv['id'])->findAll();
        $t     = Invoices::totals($items);
        $rel   = 'C' . $inv['customer_id'];
        $lines = [['account' => self::DEBITEUREN, 'amount' => (float) $inv['total_incl'], 'relation' => $rel, 'description' => $inv['cust_name']]];
        $sum   = 0.0;
        foreach ($t['rates'] as $code => $r) {
            [$acc, $box, $vatAcc] = self::SALES[$code] ?? self::SALES['21'];
            $lines[] = ['account' => self::account('verkoop', $code, $acc), 'amount' => -$r['base'], 'box' => $box, 'part' => $box ? 'base' : null, 'relation' => $rel];
            $sum += $r['base'];
            if ($vatAcc && abs($r['vat']) > 0.004) {
                $lines[] = ['account' => $vatAcc, 'amount' => -$r['vat'], 'box' => $box, 'part' => 'vat'];
                $sum += $r['vat'];
            }
        }
        $diff = round((float) $inv['total_incl'] - $sum, 2);
        if (abs($diff) >= 0.005) {
            $lines[] = ['account' => self::AFRONDING, 'amount' => -$diff];
        }
        $what = $inv['kind'] === 'creditnota' ? 'Creditnota ' : 'Factuur ';

        return ['journal' => 'verkoop', 'source' => 'factuur', 'source_id' => (int) $inv['id'], 'date' => $inv['invoice_date'],
            'description' => $what . $inv['number'] . ' ' . $inv['cust_name'], 'reference' => $inv['number'], 'lines' => $lines];
    }

    private static function supplierRel(array $d): ?string
    {
        return ! empty($d['supplier_id']) ? 'S' . $d['supplier_id'] : null;
    }

    private static function forPurchase(array $d, array $docLines): array
    {
        $rel   = self::supplierRel($d);
        $incl  = (float) $d['total_incl'];
        $lines = [['account' => self::CREDITEUREN, 'amount' => -$incl, 'relation' => $rel, 'description' => $d['supplier_name']]];
        $sum   = 0.0;
        $rc    = 0.0; // verlegd/EU: btw zelf berekenen
        foreach ($docLines as $l) {
            $amt  = (float) $l['total_excl'];
            $code = Ledgers::codeOf($l['ledger_id']) ?? self::mapForeignLedger($l);
            $vc   = (string) ($l['vat_code'] ?? '');
            $box  = $vc === 'verlegd' ? '2a' : ($vc === 'eu' ? '4b' : null);
            $lines[] = ['account' => $code, 'amount' => $amt, 'description' => $l['description'], 'box' => $box, 'part' => $box ? 'base' : null];
            $sum += $amt;
            if ($box) {
                $v = round($amt * 0.21, 2);
                $lines[] = ['account' => self::BTW_VERLEGD, 'amount' => -$v, 'box' => $box, 'part' => 'vat'];
                $rc += $v;
            }
        }
        if ($docLines === []) {
            $excl    = (float) ($d['total_excl'] ?? $incl);
            $lines[] = ['account' => self::VRAAGPOSTEN, 'amount' => $excl, 'description' => 'zonder regels'];
            $sum += $excl;
        }
        $vat = $d['total_vat'] !== null && isset($d['total_vat']) ? (float) $d['total_vat'] : round($incl - (float) ($d['total_excl'] ?? $sum), 2);
        if (abs($vat + $rc) > 0.004) {
            $lines[] = ['account' => self::VOORBELASTING, 'amount' => $vat + $rc, 'box' => '5b', 'part' => 'vat'];
        }
        $diff = round($incl - $sum - $vat, 2);
        if (abs($diff) >= 0.005) {
            $lines[] = ['account' => abs($diff) < 1 ? self::AFRONDING : self::VRAAGPOSTEN, 'amount' => $diff, 'description' => 'verschil regels en totaal'];
        }

        return ['journal' => 'inkoop', 'source' => 'inkoop', 'source_id' => (int) $d['id'], 'date' => $d['date'],
            'description' => ($d['kind'] === 'receipt' ? 'Bon ' : 'Inkoop ') . ($d['supplier_name'] ?: '?') . ($d['reference'] ? ' ' . $d['reference'] : ''),
            'reference' => $d['reference'] ? mb_substr($d['reference'], 0, 60) : null, 'lines' => $lines];
    }

    /** Moneybird-grootboek → eigen rekening (ingesteld, anders op soort) */
    private static function mapForeignLedger(array $l): string
    {
        $byKind = match (Purchases::kindOf($l['ledger_id'], $l['ledger_name'])) {
            'materiaal'      => '7000',
            'kleinmateriaal' => '7010',
            default          => '4990',
        };
        if ($l['ledger_id'] === null) {
            return $byKind;
        }
        // Ingesteld, of geraden; materiaal/kleinmateriaal volgen de soort uit Inkoop › Grootboeken
        static $map = null;
        $map ??= json_decode((string) Setting::get('journal.ledgerMap', '{}'), true) ?: [];
        if (isset($map[$l['ledger_id']]) && isset(Ledgers::all(false)[$map[$l['ledger_id']]])) {
            return $map[$l['ledger_id']];
        }

        return $byKind !== '4990' ? $byKind : MoneybirdImport::ledgerFor((string) $l['ledger_id'], '4990');
    }

    private static function forBank(array $t, string $bank): array
    {
        $amt = (float) $t['amount'];
        [$counter, $rel] = match ($t['match_type']) {
            'verkoop'   => [self::DEBITEUREN, self::relForInvoice((int) $t['match_id'])],
            'inkoop'    => [self::CREDITEUREN, self::relForPurchase((int) $t['match_id'])],
            'grootboek' => [str_starts_with((string) $t['ledger_code'], 'mb:') ? MoneybirdImport::ledgerFor(substr((string) $t['ledger_code'], 3)) : ($t['ledger_code'] ?: self::VRAAGPOSTEN), null],
            'genegeerd' => [$t['suggest_why'] === 'eigen rekening' ? self::KRUIS : self::VRAAGPOSTEN, null],
            default     => [self::VRAAGPOSTEN, null],
        };
        $desc = trim(($t['counterparty'] ?: '') . ' ' . mb_substr((string) $t['description'], 0, 140));

        return ['journal' => 'bank', 'source' => 'bank', 'source_id' => (int) $t['id'], 'date' => $t['date'], 'description' => $desc ?: 'Bankmutatie',
            'reference' => null, 'lines' => [
                ['account' => $bank, 'amount' => $amt],
                ['account' => $counter, 'amount' => -$amt, 'relation' => $rel, 'description' => $t['counterparty']],
            ]];
    }

    private static function relForInvoice(int $id): ?string
    {
        static $c = [];
        if (! array_key_exists($id, $c)) {
            $c[$id] = ($i = model(InvoiceModel::class)->select('customer_id')->find($id)) ? 'C' . $i['customer_id'] : null;
        }

        return $c[$id];
    }

    private static function relForPurchase(int $id): ?string
    {
        static $c = [];
        if (! array_key_exists($id, $c)) {
            $d      = model(PurchaseDocModel::class)->find($id);
            $c[$id] = $d ? self::supplierRel($d) : null;
        }

        return $c[$id];
    }

    /** Omzetrekening per btw-code (instelbaar later; nu vast) */
    private static function account(string $kind, string $code, string $default): string
    {
        return $default;
    }

    // ------------------------------------------------------------------ memoriaal

    /**
     * Handmatige boeking. $lines: [account, debit, credit, description]
     */
    public static function memorial(string $date, string $description, array $lines, string $journal = 'memoriaal', ?int $replaceId = null): int
    {
        self::assertOpen($date, 'Deze boeking');
        $rows = [];
        $sum  = 0.0;
        foreach ($lines as $l) {
            $acc = (string) ($l['account'] ?? '');
            $amt = round((float) ($l['debit'] ?? 0) - (float) ($l['credit'] ?? 0), 2);
            if ($acc === '' || abs($amt) < 0.005) {
                continue;
            }
            if (! isset(Ledgers::all(false)[$acc])) {
                throw new RuntimeException('Onbekende rekening ' . $acc . '.');
            }
            $rows[] = ['account' => $acc, 'amount' => $amt, 'description' => trim((string) ($l['description'] ?? '')) ?: null];
            $sum += $amt;
        }
        if (count($rows) < 2) {
            throw new RuntimeException('Een boeking heeft minstens twee regels.');
        }
        if (abs($sum) >= 0.005) {
            throw new RuntimeException('Debet en credit zijn niet gelijk (verschil ' . euro(abs($sum)) . ').');
        }
        $db = db_connect();
        $db->transStart();
        $data = ['date' => $date, 'journal' => isset(self::JOURNALS[$journal]) ? $journal : 'memoriaal', 'description' => mb_substr($description, 0, 255) ?: 'Memoriaal',
            'user_id' => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null];
        if ($replaceId) {
            $old = model(JournalEntryModel::class)->find($replaceId);
            if (! $old || $old['source'] !== null) {
                throw new RuntimeException('Alleen handmatige boekingen kunnen gewijzigd worden.');
            }
            self::assertOpen($old['date'], 'De oorspronkelijke boeking');
            model(JournalEntryModel::class)->update($replaceId, $data);
            model(JournalLineModel::class)->where('entry_id', $replaceId)->delete();
            $id = $replaceId;
        } else {
            $id = (int) model(JournalEntryModel::class)->insert($data);
        }
        self::insertLines($id, $rows);
        $db->transComplete();

        return $id;
    }

    public static function deleteMemorial(int $id): void
    {
        $e = model(JournalEntryModel::class)->find($id);
        if (! $e || $e['source'] !== null) {
            throw new RuntimeException('Alleen handmatige boekingen kunnen verwijderd worden.');
        }
        self::assertOpen($e['date'], 'Deze boeking');
        model(JournalLineModel::class)->where('entry_id', $id)->delete();
        model(JournalEntryModel::class)->delete($id);
    }

    // ------------------------------------------------------------------ rapporten

    /** Saldo per rekening over een periode (of tot en met $to als $from null is) */
    public static function balances(?string $from, string $to): array
    {
        $b = db_connect()->table('journal_lines l')->select('l.account_code, SUM(l.amount) AS total, SUM(CASE WHEN l.amount > 0 THEN l.amount ELSE 0 END) AS debit, SUM(CASE WHEN l.amount < 0 THEN -l.amount ELSE 0 END) AS credit')
            ->join('journal_entries e', 'e.id = l.entry_id')->where('e.date <=', $to);
        if ($from !== null) {
            $b->where('e.date >=', $from);
        }
        $out = [];
        foreach ($b->groupBy('l.account_code')->get()->getResultArray() as $r) {
            $out[$r['account_code']] = ['total' => round((float) $r['total'], 2), 'debit' => round((float) $r['debit'], 2), 'credit' => round((float) $r['credit'], 2)];
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** Winst & verlies over een periode */
    public static function profitLoss(string $from, string $to): array
    {
        $acc  = Ledgers::all(false);
        $bal  = self::balances($from, $to);
        $rows = ['omzet' => [], 'inkoop' => [], 'kosten' => []];
        foreach ($bal as $code => $b) {
            $cat = $acc[$code]['category'] ?? (str_starts_with((string) $code, '8') ? 'omzet' : 'kosten');
            if (isset($rows[$cat])) {
                $rows[$cat][$code] = $cat === 'omzet' ? -$b['total'] : $b['total'];
            }
        }
        $sum = array_map('array_sum', $rows);

        return ['rows' => $rows, 'omzet' => round($sum['omzet'], 2), 'inkoop' => round($sum['inkoop'], 2), 'bruto' => round($sum['omzet'] - $sum['inkoop'], 2),
            'kosten' => round($sum['kosten'], 2), 'resultaat' => round($sum['omzet'] - $sum['inkoop'] - $sum['kosten'], 2)];
    }

    /** Balans per datum; het resultaat van het lopende boekjaar staat bij het eigen vermogen */
    public static function balanceSheet(string $date): array
    {
        $acc = Ledgers::all(false);
        $bal = self::balances(null, $date);
        $act = $pas = [];
        $res = 0.0;
        foreach ($bal as $code => $b) {
            $cat = $acc[$code]['category'] ?? 'kosten';
            if ($cat === 'activa') {
                $act[$code] = $b['total'];
            } elseif ($cat === 'passiva') {
                $pas[$code] = -$b['total'];
            } else {
                $res -= $b['total']; // omzet (credit) - kosten (debet)
            }
        }
        $act = array_filter($act, static fn ($v) => abs($v) >= 0.005);
        $pas = array_filter($pas, static fn ($v) => abs($v) >= 0.005);

        return ['activa' => $act, 'passiva' => $pas, 'resultaat' => round($res, 2),
            'totaalActiva' => round(array_sum($act), 2), 'totaalPassiva' => round(array_sum($pas) + $res, 2)];
    }

    /** Btw-aangifte (rubrieken) over een periode, uit het journaal */
    public static function vatReturn(string $from, string $to): array
    {
        $rows = db_connect()->table('journal_lines l')->select('l.vat_box, l.vat_part, SUM(l.amount) AS total')
            ->join('journal_entries e', 'e.id = l.entry_id')
            ->where('e.date >=', $from)->where('e.date <=', $to)->where('l.vat_box IS NOT NULL', null, false)
            ->groupBy(['l.vat_box', 'l.vat_part'])->get()->getResultArray();
        $box = [];
        foreach (['1a', '1b', '1c', '1d', '1e', '2a', '3a', '3b', '4a', '4b'] as $k) {
            $box[$k] = ['base' => 0.0, 'vat' => 0.0];
        }
        $box['5b'] = ['base' => 0.0, 'vat' => 0.0];
        foreach ($rows as $r) {
            $k = $r['vat_box'];
            $v = (float) $r['total'];
            if (! isset($box[$k])) {
                continue;
            }
            if ($k === '5b') {
                $box[$k]['vat'] += $v;
            } elseif (in_array($k, ['2a', '4a', '4b'], true) && $r['vat_part'] === 'base') {
                $box[$k]['base'] += $v; // inkoop: debet
            } else {
                $box[$k][$r['vat_part'] === 'vat' ? 'vat' : 'base'] += -$v; // verkoop en verlegde btw: credit
            }
        }
        foreach ($box as &$b) {
            $b = ['base' => round($b['base'], 2), 'vat' => round($b['vat'], 2)];
        }
        unset($b);
        $owed = 0.0;
        foreach (['1a', '1b', '1c', '1d', '2a', '4a', '4b'] as $k) {
            $owed += $box[$k]['vat'];
        }
        $pre = $box['5b']['vat'];

        return ['boxes' => $box, '5a' => round($owed, 2), '5b' => round($pre, 2), '5c' => round($owed - $pre, 2),
            // Belastingdienst: omzet en btw in hele euro's, afronden in uw voordeel
            'rounded' => ['5a' => (int) floor($owed), '5b' => (int) ceil($pre), '5c' => (int) floor($owed) - (int) ceil($pre)]];
    }

    /**
     * Btw-aangifte vastleggen: btw-rekeningen naar 1590 Btw-afdracht en de periode afsluiten.
     */
    public static function fileVatReturn(string $from, string $to): int
    {
        if (model(VatReturnModel::class)->where('period_start', $from)->first()) {
            throw new RuntimeException('Deze aangifte is al vastgelegd.');
        }
        $locked = self::lockedUntil();
        if ($locked !== null && $from <= $locked) {
            throw new RuntimeException('Deze periode is al afgesloten.');
        }
        if ($to >= date('Y-m-d')) {
            throw new RuntimeException('De periode is nog niet voorbij.');
        }
        self::sync();
        $vr  = self::vatReturn($from, $to);
        $bal = self::balances($from, $to);
        $lines = [];
        $sum   = 0.0;
        foreach ([self::BTW_HOOG, self::BTW_LAAG, self::BTW_VERLEGD, self::VOORBELASTING] as $acc) {
            $v = $bal[$acc]['total'] ?? 0.0;
            if (abs($v) >= 0.005) {
                $lines[] = ['account' => $acc, 'debit' => $v < 0 ? -$v : 0, 'credit' => $v > 0 ? $v : 0];
                $sum += $v;
            }
        }
        if (abs($sum) >= 0.005) {
            $lines[] = ['account' => self::BTW_AFDRACHT, 'debit' => $sum > 0 ? $sum : 0, 'credit' => $sum < 0 ? -$sum : 0];
        }
        $db = db_connect();
        $db->transStart();
        $entry = null;
        if (count($lines) >= 2) {
            $entry = (int) model(JournalEntryModel::class)->insert(['date' => $to, 'journal' => 'memoriaal', 'source' => 'btw', 'source_id' => null,
                'description' => 'Btw-aangifte ' . self::periodLabel($from, $to), 'user_id' => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null]);
            self::insertLines($entry, array_map(static fn ($l) => ['account' => $l['account'], 'amount' => round($l['debit'] - $l['credit'], 2)], $lines));
        }
        $id = (int) model(VatReturnModel::class)->insert(['period_start' => $from, 'period_end' => $to, 'boxes' => json_encode($vr), 'total' => $vr['5c'], 'entry_id' => $entry,
            'user_id' => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null]);
        if ($entry) {
            model(JournalEntryModel::class)->update($entry, ['source_id' => $id]);
        }
        Setting::set('journal.lockedUntil', $to);
        $db->transComplete();

        return $id;
    }

    /** Laatste aangifte ongedaan maken (periode weer open) */
    public static function reopenLast(): void
    {
        $last = model(VatReturnModel::class)->orderBy('period_end', 'DESC')->first();
        if (! $last) {
            throw new RuntimeException('Er is geen vastgelegde aangifte.');
        }
        $db = db_connect();
        $db->transStart();
        if ($last['entry_id']) {
            model(JournalLineModel::class)->where('entry_id', $last['entry_id'])->delete();
            model(JournalEntryModel::class)->delete($last['entry_id']);
        }
        model(VatReturnModel::class)->delete($last['id']);
        $prev = model(VatReturnModel::class)->orderBy('period_end', 'DESC')->first();
        Setting::set('journal.lockedUntil', $prev['period_end'] ?? '');
        $db->transComplete();
    }

    public static function quarters(int $year): array
    {
        $out = [];
        for ($q = 1; $q <= 4; $q++) {
            $from  = sprintf('%d-%02d-01', $year, ($q - 1) * 3 + 1);
            $out[] = ['q' => $q, 'from' => $from, 'to' => date('Y-m-t', strtotime(sprintf('%d-%02d-01', $year, $q * 3)))];
        }

        return $out;
    }

    public static function periodLabel(string $from, string $to): string
    {
        $m1 = (int) substr($from, 5, 2);
        $m2 = (int) substr($to, 5, 2);
        if (substr($from, 0, 4) === substr($to, 0, 4) && substr($from, 8) === '01' && $to === date('Y-m-t', strtotime($to)) && $m2 - $m1 === 2 && $m1 % 3 === 1) {
            return 'Q' . (($m1 + 2) / 3) . ' ' . substr($from, 0, 4);
        }

        return datum($from) . ' t/m ' . datum($to);
    }

    /** Controle: tellen alle boekingen op tot 0? */
    public static function unbalanced(): array
    {
        return db_connect()->query('SELECT e.id, e.date, e.description, SUM(l.amount) AS diff FROM ' . db_connect()->prefixTable('journal_entries') . ' e JOIN '
            . db_connect()->prefixTable('journal_lines') . ' l ON l.entry_id = e.id GROUP BY e.id, e.date, e.description HAVING ABS(SUM(l.amount)) >= 0.005')->getResultArray();
    }
}
