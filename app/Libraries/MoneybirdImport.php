<?php

namespace App\Libraries;

use App\Models\AssetChangeModel;
use App\Models\AssetModel;
use App\Models\BankAccountModel;
use App\Models\BankTransactionModel;
use App\Models\CustomerModel;
use App\Models\InvoiceItemModel;
use App\Models\InvoiceModel;
use App\Models\InvoicePaymentModel;
use App\Models\MbJournalDocModel;
use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use RuntimeException;
use Throwable;

/**
 * Een periode (bijv. 2025) uit Moneybird overnemen in de eigen administratie:
 * verkoopfacturen met betalingen, inkoop, memoriaal en bankmutaties met hun koppelingen.
 * Opnieuw importeren werkt bij (op Moneybird-ID); niets wordt dubbel.
 *
 * Stappen (elk een eigen verzoek, i.v.m. tijd en de limiet van Moneybird):
 * voorbereiden → verkoop → inkoop → memoriaal → bank → (pdf's)
 */
class MoneybirdImport
{
    public const STEPS = ['voorbereiden' => 'Grootboeken en btw-tarieven', 'verkoop' => 'Verkoopfacturen en betalingen', 'inkoop' => 'Inkoopfacturen en bonnetjes',
        'memoriaal' => 'Memoriaalboekingen', 'activa' => 'Bezittingen en afschrijvingen', 'bank' => 'Bankmutaties en koppelingen'];

    private static function mb(): Moneybird
    {
        $mb = new Moneybird();
        if (! $mb->configured()) {
            throw new RuntimeException('Moneybird is niet ingesteld.');
        }

        return $mb;
    }

    private static function period(string $from, string $to): string
    {
        return str_replace('-', '', $from) . '..' . str_replace('-', '', $to);
    }

    // ------------------------------------------------------------------ grootboeken en btw

    /** Grootboeken en btw-tarieven van Moneybird bewaren (voor de vertaling naar eigen rekeningen) */
    public static function prepare(): array
    {
        $mb  = self::mb();
        $led = [];
        foreach ($mb->ledgerAccounts() as $l) {
            $led[(string) $l['id']] = ['name' => (string) ($l['name'] ?? ''), 'code' => (string) ($l['account_id'] ?? ''), 'type' => (string) ($l['account_type'] ?? '')];
        }
        Setting::set('mb.ledgers', json_encode($led, JSON_UNESCAPED_UNICODE));
        $tax = [];
        foreach ($mb->allTaxRates() as $t) {
            $tax[(string) $t['id']] = self::vatCodeFor($t);
        }
        Setting::set('mb.taxRates', json_encode($tax));

        return ['grootboeken' => count($led), 'btw-tarieven' => count($tax)];
    }

    /** Moneybird-btw-tarief → eigen btw-code */
    public static function vatCodeFor(array $t): string
    {
        $n = mb_strtolower((string) ($t['name'] ?? ''));
        $p = (float) ($t['percentage'] ?? 0);
        if (str_contains($n, 'verlegd') && ! str_contains($n, 'eu') && ! str_contains($n, 'intracom')) {
            return 'verlegd';
        }
        if (str_contains($n, 'binnen de eu') || str_contains($n, 'binnen eu') || str_contains($n, 'intracom') || preg_match('/\beu\b/u', $n)) {
            return ($t['tax_rate_type'] ?? '') === 'purchase_invoice' ? 'eu' : '0';
        }
        if (str_contains($n, 'vrijgesteld') || str_contains($n, 'geen btw') || str_contains($n, 'buiten de btw')) {
            return 'vrij';
        }
        if ($p >= 20) {
            return '21';
        }
        if ($p >= 5) {
            return '9';
        }

        return '0';
    }

    public static function vatCode(?string $taxRateId): ?string
    {
        static $map = null;
        $map ??= json_decode((string) Setting::get('mb.taxRates', '{}'), true) ?: [];

        return $taxRateId !== null ? ($map[$taxRateId] ?? null) : null;
    }

    /**
     * Moneybird-grootboek → eigen rekening: ingesteld, anders geraden op nummer, naam en soort.
     */
    public static function guessLedger(string $mbId, ?string $fallback = null): string
    {
        static $led = null;
        $led ??= json_decode((string) Setting::get('mb.ledgers', '{}'), true) ?: [];
        $l    = $led[$mbId] ?? null;
        $own  = Ledgers::all(false);
        if (! $l) {
            return $fallback ?? Journal::VRAAGPOSTEN;
        }
        $n = mb_strtolower($l['name']);
        // Specifiek vóór algemeen ("bankkosten" vóór "bank", "btw verlegd" vóór "btw")
        $rules = [
            ['cumulatie', '0200'], ['afschrijving', '4850'], ['boekwinst', '4860'], ['boekverlies', '4860'], ['boekresultaat', '4860'],
            ['inventaris', '0200'], ['machine', '0200'], ['vervoermiddel', '0300'], ['bedrijfsauto', '0300'],
            ['debiteur', '1300'], ['crediteur', '1600'], ['vorderen', '1500'], ['voorbelasting', '1500'],
            ['aangifte', '1590'], ['afdracht', '1590'], ['belastingdienst', '1590'], ['verlegd', '1520'], ['btw laag', '1511'], ['laag tarief', '1511'],
            ['privé-opname', '0910'], ['prive-opname', '0910'], ['privéopname', '0910'], ['storting', '0920'],
            ['bankkosten', '4900'], ['rente', '4900'], ['kruispost', '1050'], ['spaar', '1110'], ['eigen vermogen', '0900'], ['kapitaal', '0900'],
            ['vraagpost', '2999'], ['nog te verwerken', '2999'], ['tussenrekening', '2999'], ['afronding', '9999'], ['oninbaar', '4980'],
            ['kilometer', '4610'], ['reiskosten', '4610'], ['brandstof', '4200'], ['onderhoud auto', '4210'], ['telefoon', '4300'], ['internet', '4300'],
            ['software', '4310'], ['abonnement', '4310'], ['kantoor', '4400'], ['reclame', '4500'], ['website', '4500'], ['representatie', '4600'],
            ['opleiding', '4620'], ['verzekering', '4700'], ['advies', '4800'], ['administratie', '4800'], ['gereedschap', '4000'],
            ['huisvesting', '4100'], ['huur', '4100'], ['kleinmateriaal', '7010'], ['onderaanneming', '7030'], ['licentie', '7020'], ['inkoop', '7000'], ['materiaal', '7000'],
            // algemeen
            ['btw', '1510'], ['privé', '0910'], ['prive', '0910'], ['bank', '1100'], ['kas', '1000'],
        ];
        foreach ($rules as [$word, $code]) {
            if (str_contains($n, $word) && isset($own[$code])) {
                return $code;
            }
        }
        // Zelfde nummer én een woord gemeen (Moneybird-nummers betekenen niet hetzelfde als de onze)
        if ($l['code'] !== '' && isset($own[$l['code']])) {
            $a = preg_split('/[^a-z]+/', $n, -1, PREG_SPLIT_NO_EMPTY);
            $b = preg_split('/[^a-z]+/', mb_strtolower($own[$l['code']]['name']), -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect(array_filter($a, static fn ($w) => strlen($w) > 3), $b)) {
                return $l['code'];
            }
        }

        return match ($l['type']) {
            'revenue'                         => '8000',
            'direct_costs'                    => '7000',
            'expenses', 'other_income_expenses' => '4990',
            'equity'                          => '0900',
            'non_current_assets'              => '0200',
            default                           => $fallback ?? Journal::VRAAGPOSTEN,
        };
    }

    /** De vertaling zoals het journaal hem gebruikt (ingesteld wint) */
    public static function ledgerFor(?string $mbId, ?string $fallback = null): string
    {
        static $map = null;
        $map ??= json_decode((string) Setting::get('journal.ledgerMap', '{}'), true) ?: [];
        if ($mbId !== null && isset($map[$mbId]) && isset(Ledgers::all(false)[$map[$mbId]])) {
            return $map[$mbId];
        }

        return $mbId !== null ? self::guessLedger($mbId, $fallback) : ($fallback ?? Journal::VRAAGPOSTEN);
    }

    // ------------------------------------------------------------------ bezittingen

    /**
     * Vaste activa uit Moneybird: bezitting, plan en alle waardeveranderingen (zoals Moneybird ze
     * boekte). Niet de periode, maar alles: een bezitting loopt over jaren.
     */
    public static function assets(): array
    {
        if (! Assets::ready()) {
            throw new RuntimeException('Draai eerst migratie 000031 (Beheer › Onderhoud).');
        }
        $mb   = self::mb();
        $out  = ['bezittingen' => 0, 'nieuw' => 0, 'waardeveranderingen' => 0, 'aan inkoop gekoppeld' => 0];
        $accs = Assets::balanceAccounts();
        for ($page = 1; $page <= 20; $page++) {
            $list = $mb->assets($page);
            foreach ($list as $x) {
                if (! array_key_exists('value_changes', $x)) {
                    $x = $mb->asset((string) $x['id']);
                }
                $ext  = 'mb:' . $x['id'];
                $plan = $x['value_change_plan'] ?? null;
                $code = isset($x['ledger_account_id']) ? self::ledgerFor((string) $x['ledger_account_id'], '0200') : '0200';
                $vcs  = $x['value_changes'] ?? [];
                $sold = (bool) array_filter($vcs, static fn ($v) => ($v['type'] ?? '') === 'divestment');
                $row  = [
                    'name' => mb_substr(trim((string) ($x['name'] ?? '')) ?: 'Bezitting', 0, 255), 'external_id' => $ext,
                    'ledger_code' => isset($accs[$code]) ? $code : '0200', 'cost_code' => Assets::COST,
                    'purchase_date' => substr((string) $x['purchase_date'], 0, 10),
                    'purchase_value' => round((float) ($x['calculated_purchase_value'] ?? $x['purchase_value'] ?? 0), 2),
                    'residual_value' => round((float) ($plan['residual_value'] ?? 0), 2),
                    'lifespan_months' => $plan && isset($plan['lifespan_in_years']) ? (int) round((float) $plan['lifespan_in_years'] * 12) : null,
                    'depreciate' => $plan && ($plan['active'] ?? true) !== false ? 1 : 0,
                    'disposal_date' => ! empty($x['disposal']['date']) ? substr((string) $x['disposal']['date'], 0, 10) : null,
                    'disposal_reason' => ! empty($x['disposal']) ? ($sold ? 'verkocht' : 'afgedankt') : null,
                ];
                foreach ($x['sources'] ?? [] as $s) {
                    if (! empty($s['detail_id']) && ($l = model(PurchaseDocLineModel::class)->where('external_id', (string) $s['detail_id'])->first())) {
                        $row['purchase_line_id'] = (int) $l['id'];
                        $row['purchase_doc_id']  = (int) $l['doc_id'];
                        $out['aan inkoop gekoppeld']++;
                        break;
                    }
                }
                $have = model(AssetModel::class)->where('external_id', $ext)->first();
                if ($have) {
                    model(AssetModel::class)->update($have['id'], $row);
                    $id = (int) $have['id'];
                } else {
                    $id = (int) model(AssetModel::class)->insert($row);
                    $out['nieuw']++;
                }
                $out['bezittingen']++;
                // Waardeveranderingen
                $seen = [];
                foreach (array_values($vcs) as $i => $v) {
                    $type = match ((string) ($v['type'] ?? '')) {
                        'linear' => 'lineair', 'divestment' => 'verkoop', 'full_depreciation' => 'afboeking', default => 'handmatig',
                    };
                    $amt  = round((float) ($v['amount'] ?? 0), 2);
                    $amt  = $type === 'handmatig' ? $amt : -abs($amt);
                    $date = substr((string) ($v['date'] ?? ''), 0, 10);
                    $vext = mb_substr('mb:' . (! empty($v['id']) ? $v['id'] : $x['id'] . ':' . $i . ':' . ($v['type'] ?? '') . ':' . $date), 0, 60);
                    $seen[] = $vext;
                    $crow = ['asset_id' => $id, 'date' => $date, 'type' => $type, 'amount' => $amt, 'external_id' => $vext, 'external' => ! empty($v['externally_booked']) ? 1 : 0,
                        'description' => mb_substr(trim((string) ($v['description'] ?? '')) ?: ($type === 'lineair' ? 'Afschrijving ' . substr($date, 5, 2) . '-' . substr($date, 0, 4) : (Assets::TYPES[$type] ?? '')), 0, 255)];
                    if ($c = model(AssetChangeModel::class)->where('external_id', $vext)->first()) {
                        model(AssetChangeModel::class)->update($c['id'], $crow);
                    } else {
                        model(AssetChangeModel::class)->insert($crow);
                    }
                    $out['waardeveranderingen']++;
                }
                $q = model(AssetChangeModel::class)->where('asset_id', $id)->where('external_id IS NOT NULL', null, false);
                if ($seen) {
                    $q->whereNotIn('external_id', $seen);
                }
                $q->delete();
            }
            if (count($list) < 100) {
                break;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ verkoop

    public static function sales(string $from, string $to): array
    {
        $mb  = self::mb();
        $out = ['facturen' => 0, 'nieuw' => 0, 'betalingen' => 0, 'klanten aangemaakt' => 0, 'overgeslagen' => 0];
        $warn = [];
        for ($page = 1; $page <= 100; $page++) {
            $list = $mb->salesInvoices(self::period($from, $to), $page);
            foreach ($list as $d) {
                if (in_array($d['state'] ?? '', ['draft'], true) || empty($d['invoice_id'])) {
                    continue;
                }
                try {
                    $r = self::saveSalesInvoice($d, $out);
                    $out['facturen']++;
                    $out['nieuw'] += $r ? 1 : 0;
                } catch (Throwable $e) {
                    $out['overgeslagen']++;
                    $warn[] = ($d['invoice_id'] ?? '?') . ': ' . $e->getMessage();
                }
            }
            if (count($list) < 100) {
                break;
            }
        }

        return $out + ($warn ? ['meldingen' => array_slice($warn, 0, 10)] : []);
    }

    /** @return bool nieuw */
    private static function saveSalesInvoice(array $d, array &$out): bool
    {
        $ext  = 'mb:' . $d['id'];
        $inv  = model(InvoiceModel::class)->where('external_id', $ext)->first();
        $num  = mb_substr((string) $d['invoice_id'], 0, 30);
        $same = model(InvoiceModel::class)->where('number', $num)->first();
        if ($same && (! $inv || (int) $same['id'] !== (int) $inv['id'])) {
            throw new RuntimeException('factuurnummer bestaat al in klantbeheer');
        }
        $c        = is_array($d['contact'] ?? null) ? $d['contact'] : [];
        $customer = self::customerFor($c, (string) ($d['contact_id'] ?? ''), $out);
        $incl     = round((float) ($d['total_price_incl_tax'] ?? 0), 2);
        $excl     = round((float) ($d['total_price_excl_tax'] ?? 0), 2);
        $name     = trim((string) ($c['company_name'] ?? '')) ?: trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? ''));
        $contact  = trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? ''));
        $date     = (string) $d['invoice_date'];
        $due      = (string) ($d['due_date'] ?? $date);
        $row = [
            'number' => $num, 'kind' => $incl < 0 ? 'creditnota' : 'factuur', 'customer_id' => (int) $customer['id'], 'external_id' => $ext,
            'title' => mb_substr(trim((string) ($d['reference'] ?? '')), 0, 255) ?: null,
            'invoice_date' => $date, 'due_date' => $due, 'term_days' => max(0, (int) round((strtotime($due) - strtotime($date)) / 86400)),
            'cust_name' => $name ?: $customer['name'], 'cust_contact' => $contact !== '' && $contact !== $name ? $contact : null,
            'cust_address' => trim(($c['address1'] ?? '') . ' ' . ($c['address2'] ?? '')) ?: null, 'cust_zipcode' => $c['zipcode'] ?? null, 'cust_city' => $c['city'] ?? null,
            'cust_email' => $c['email'] ?? null, 'cust_vat' => ($c['tax_number'] ?? '') ?: null,
            'total_excl' => $excl, 'total_vat' => round($incl - $excl, 2), 'total_incl' => $incl,
            'finalized_at' => $date . ' 00:00:00', 'sent_at' => $date . ' 00:00:00', 'sent_to' => 'via Moneybird',
        ];
        $db = db_connect();
        $db->transStart();
        // Gemaakt in klantbeheer en via Moneybird verstuurd (schaduw)? Dan blijven klant, regels en
        // koppelingen van klantbeheer; alleen nummer, datums en betalingen komen uit Moneybird.
        $own = $inv && model(InvoiceItemModel::class)->where('invoice_id', $inv['id'])->where('source !=', 'moneybird')->countAllResults() > 0;
        if ($inv) {
            if ($inv['status'] === 'concept') {
                throw new RuntimeException('staat als concept in klantbeheer');
            }
            model(InvoiceModel::class)->update($inv['id'], $own ? ['number' => $num, 'invoice_date' => $date, 'due_date' => $due] : $row);
            $id = (int) $inv['id'];
            $new = false;
        } else {
            $id  = (int) model(InvoiceModel::class)->insert($row + ['status' => 'open', 'log' => json_encode([['at' => date('Y-m-d H:i:s'), 'what' => 'Overgenomen uit Moneybird', 'by' => null]])]);
            $new = true;
        }
        // Regels: per Moneybird-regel het exacte bedrag excl. btw (aantal × prijs staat in de omschrijving)
        if (! $own) {
            model(InvoiceItemModel::class)->where('invoice_id', $id)->delete();
        }
        $incTax = ! empty($d['prices_are_incl_tax']);
        foreach ($own ? [] : array_values($d['details'] ?? []) as $i => $det) {
            $tot  = $det['total_price_excl_tax_with_discount'] ?? null;
            $qty  = (float) ($det['amount_decimal'] ?? (is_numeric($det['amount'] ?? null) ? $det['amount'] : 1));
            $code = self::vatCode(isset($det['tax_rate_id']) ? (string) $det['tax_rate_id'] : null) ?? '21';
            if ($tot === null) {
                $p   = (float) ($det['price'] ?? 0);
                $tot = $incTax ? $p * $qty / (1 + Invoices::VAT[$code][1]) : $p * $qty;
            }
            $tot  = round((float) $tot, 2);
            $desc = trim((string) ($det['description'] ?? ''));
            if (abs($tot) < 0.005 && (float) ($det['price'] ?? 0) == 0.0) {
                model(InvoiceItemModel::class)->insert(['invoice_id' => $id, 'sort' => $i, 'description' => $desc ?: '-', 'quantity' => null, 'price' => null, 'vat_code' => $code, 'total_excl' => 0, 'source' => 'moneybird']);

                continue;
            }
            if (abs($qty - 1) > 0.0001 && $qty != 0.0) {
                $desc .= "\n(" . aantal($qty) . ' × ' . euro($tot / $qty) . ')';
            }
            model(InvoiceItemModel::class)->insert(['invoice_id' => $id, 'sort' => $i, 'description' => $desc ?: 'Regel', 'quantity' => 1, 'price' => $tot, 'vat_code' => $code,
                'total_excl' => $tot, 'source' => 'moneybird', 'period_start' => self::periodPart($det['period'] ?? null, 0), 'period_end' => self::periodPart($det['period'] ?? null, 1)]);
        }
        // Betalingen
        $seen  = [];
        $viaBq = [];
        foreach ($d['payments'] ?? [] as $p) {
            $pext = 'mb:' . $p['id'];
            $pdat = substr((string) $p['payment_date'], 0, 10);
            if (! empty($p['financial_mutation_id']) && ($bs = self::bunqStart()) !== null && $pdat >= $bs) {
                // Na de bunq-start komt deze ontvangst al uit bunq: daar koppelen, niet dubbel boeken
                $viaBq[] = ['date' => $pdat, 'amount' => round(abs((float) ($p['price'] ?? 0)) * ($incl < 0 ? -1 : 1), 2)];

                continue;
            }
            $seen[] = $pext;
            $method = ! empty($p['financial_mutation_id']) ? 'mbbank' : match ((string) ($p['manual_payment_action'] ?? '')) {
                'cash_payment' => 'contant', 'private_payment' => 'prive', 'rounding_error' => 'afronding',
                'invoices_settlement', 'balance_settlement' => 'verrekend', default => 'bank',
            };
            $prow = ['invoice_id' => $id, 'date' => substr((string) $p['payment_date'], 0, 10), 'amount' => round(abs((float) ($p['price'] ?? 0)) * ($incl < 0 ? -1 : 1), 2), 'method' => $method,
                'reference' => ! empty($p['financial_mutation_id']) ? 'mb-mutatie:' . $p['financial_mutation_id'] : 'Moneybird', 'external_id' => $pext];
            if ($have = model(InvoicePaymentModel::class)->where('external_id', $pext)->first()) {
                model(InvoicePaymentModel::class)->update($have['id'], $prow);
            } else {
                model(InvoicePaymentModel::class)->insert($prow);
            }
            $out['betalingen']++;
        }
        $q = model(InvoicePaymentModel::class)->where('invoice_id', $id)->like('external_id', 'mb:', 'after');
        if ($seen) {
            $q->whereNotIn('external_id', $seen);
        }
        $q->delete();
        model(InvoiceModel::class)->update($id, ['status' => ($d['state'] ?? '') === 'uncollectible' ? 'oninbaar' : 'open']);
        Invoices::refreshPaid($id);
        foreach ($viaBq as $vp) {
            if (self::linkBunq($id, $vp['date'], $vp['amount'])) {
                $out['via bunq gekoppeld'] = ($out['via bunq gekoppeld'] ?? 0) + 1;
            } else {
                $out['wacht op bunq'] = ($out['wacht op bunq'] ?? 0) + 1;
            }
        }
        $db->transComplete();

        return $new;
    }

    /** Eerste dag met eigen (bunq-)mutaties; vanaf dan is bunq de bron voor de bank */
    public static function bunqStart(): ?string
    {
        static $d = false;
        if ($d === false) {
            $d = db_connect()->tableExists('bank_transactions')
                ? (db_connect()->query('SELECT MIN(date) AS d FROM ' . db_connect()->prefixTable('bank_transactions') . " WHERE external_id NOT LIKE 'mb%'")->getRowArray()['d'] ?? null)
                : null;
        }

        return $d;
    }

    /**
     * Moneybird zegt "betaald via de bank" na de bunq-start: zoek de bunq-ontvangst (zelfde bedrag,
     * hooguit 5 dagen ernaast) en koppel die. Al gekoppeld telt ook. Niet gevonden: factuur blijft
     * open, zodat de bank-koppeling hem later vindt.
     */
    private static function linkBunq(int $invoiceId, string $date, float $amount): bool
    {
        $m    = model(BankTransactionModel::class);
        $from = date('Y-m-d', strtotime($date . ' -5 days'));
        $to   = date('Y-m-d', strtotime($date . ' +5 days'));
        $done = $m->where('match_type', 'verkoop')->where('match_id', $invoiceId)->notLike('external_id', 'mb', 'after')
            ->where('date >=', $from)->where('date <=', $to)->where('amount', $amount)->first();
        if ($done) {
            return true;
        }
        $inv = model(InvoiceModel::class)->find($invoiceId);
        if (! $inv || $inv['status'] !== 'open' || Invoices::openAmount($inv) + 0.005 < $amount) {
            return false;
        }
        $cands = $m->where('match_type', null)->notLike('external_id', 'mb', 'after')->where('date >=', $from)->where('date <=', $to)->findAll();
        $cands = array_values(array_filter($cands, static fn ($t) => abs((float) $t['amount'] - $amount) < 0.005));
        if ($cands === []) {
            return false;
        }
        usort($cands, static fn ($a, $b) => abs(strtotime($a['date']) - strtotime($date)) <=> abs(strtotime($b['date']) - strtotime($date)));
        try {
            Bank::link((int) $cands[0]['id'], 'verkoop', $invoiceId, 'auto');

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function periodPart(?string $p, int $i): ?string
    {
        if (! $p || ! preg_match('/^(\d{8})\.\.(\d{8})$/', $p, $m)) {
            return null;
        }
        $d = $m[$i + 1];

        return substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
    }

    /** Klant bij een Moneybird-contact: gekoppeld, op naam, of nieuw (inactief) */
    private static function customerFor(array $c, string $contactId, array &$out): array
    {
        $m = model(CustomerModel::class);
        if ($contactId !== '' && ($cu = $m->where('moneybird_contact_id', $contactId)->first())) {
            return $cu;
        }
        // Samengevoegde klant: dit Moneybird-contact hoort bij een andere klant
        if ($contactId !== '' && ($to = CustomerMerge::aliasFor($contactId)) && ($cu = $m->find($to))) {
            return $cu;
        }
        $name = trim((string) ($c['company_name'] ?? '')) ?: trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? ''));
        if ($name === '') {
            $name = 'Moneybird-contact ' . $contactId;
        }
        // Op naam, ongevoelig voor hoofdletters, leestekens en B.V./V.O.F. (maar alleen bij precies één klant)
        $norm  = CustomerMerge::normName($name);
        $match = $norm === '' ? [] : array_values(array_filter($m->select('id, name, moneybird_contact_id')->findAll(), static fn ($x) => CustomerMerge::normName((string) $x['name']) === $norm));
        if (count($match) === 1 && ($cu = $m->find($match[0]['id']))) {
            if ($contactId !== '' && ! $cu['moneybird_contact_id']) {
                $m->update($cu['id'], ['moneybird_contact_id' => $contactId]);
            }

            return $cu;
        }
        $id = (int) $m->insert([
            'name' => mb_substr($name, 0, 255), 'contact_name' => trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? '')) ?: null,
            'email' => ($c['email'] ?? '') ?: null, 'address' => ($c['address1'] ?? '') ?: null, 'zipcode' => ($c['zipcode'] ?? '') ?: null, 'city' => ($c['city'] ?? '') ?: null,
            'moneybird_contact_id' => $contactId ?: null, 'vat_number' => ($c['tax_number'] ?? '') ?: null, 'active' => 0,
            'notes' => 'Aangemaakt bij de import uit Moneybird.',
        ]);
        $out['klanten aangemaakt']++;

        return $m->find($id);
    }

    // ------------------------------------------------------------------ inkoop

    public static function purchases(string $from, string $to): array
    {
        $r = Purchases::importMoneybird($from, $to);

        return ['documenten' => $r['docs'], 'nieuw' => $r['new'], 'regels' => $r['lines']];
    }

    // ------------------------------------------------------------------ memoriaal

    public static function journals(string $from, string $to): array
    {
        $mb  = self::mb();
        $out = ['memoriaalboekingen' => 0];
        $seen = [];
        for ($page = 1; $page <= 50; $page++) {
            $list = $mb->generalJournals(self::period($from, $to), $page);
            foreach ($list as $d) {
                $entries = [];
                foreach ($d['general_journal_document_entries'] ?? [] as $e) {
                    $entries[] = ['ledger' => (string) $e['ledger_account_id'], 'debit' => round((float) ($e['debit'] ?? 0), 2), 'credit' => round((float) ($e['credit'] ?? 0), 2),
                        'description' => mb_substr(trim((string) ($e['description'] ?? '')), 0, 200)];
                }
                $row = ['external_id' => (string) $d['id'], 'date' => (string) $d['date'], 'reference' => mb_substr(trim((string) ($d['reference'] ?? '')), 0, 255) ?: null, 'entries' => json_encode($entries, JSON_UNESCAPED_UNICODE)];
                if ($have = model(MbJournalDocModel::class)->where('external_id', $row['external_id'])->first()) {
                    model(MbJournalDocModel::class)->update($have['id'], $row);
                } else {
                    model(MbJournalDocModel::class)->insert($row);
                }
                $seen[] = $row['external_id'];
                $out['memoriaalboekingen']++;
            }
            if (count($list) < 100) {
                break;
            }
        }
        // In Moneybird verwijderd
        $q = model(MbJournalDocModel::class)->where('date >=', $from)->where('date <=', $to);
        if ($seen) {
            $q->whereNotIn('external_id', $seen);
        }
        $q->delete();

        return $out;
    }

    // ------------------------------------------------------------------ bank

    public static function bank(string $from, string $to): array
    {
        $mb   = self::mb();
        $out  = ['rekeningen' => 0, 'mutaties' => 0, 'nieuw' => 0, 'gekoppeld' => 0, 'na bunq-start overgeslagen' => 0];
        $accs = [];
        foreach ($mb->financialAccounts() as $fa) {
            $iban = PurchaseIntake::normIban($fa['identifier'] ?? null);
            $acc  = $iban ? model(BankAccountModel::class)->where('iban', $iban)->first() : null;
            $acc ??= model(BankAccountModel::class)->where('source', 'moneybird')->where('external_id', (string) $fa['id'])->first();
            if (! $acc) {
                $id  = (int) model(BankAccountModel::class)->insert(['source' => 'moneybird', 'external_id' => (string) $fa['id'], 'iban' => $iban, 'name' => mb_substr((string) ($fa['name'] ?? 'Moneybird-rekening'), 0, 150),
                    'balance' => null, 'currency' => (string) ($fa['currency'] ?? 'EUR'), 'active' => 1, 'ledger_code' => str_contains((string) ($fa['type'] ?? ''), 'Cash') ? Journal::KAS : Journal::BANK]);
                $acc = model(BankAccountModel::class)->find($id);
            }
            $accs[(string) $fa['id']] = $acc;
            $out['rekeningen']++;
        }
        // Eerste eigen (bunq) mutatie per rekening: daarna niet meer uit Moneybird
        $bunqStart = [];
        foreach (db_connect()->query('SELECT account_id, MIN(date) AS d FROM ' . db_connect()->prefixTable('bank_transactions') . " WHERE external_id NOT LIKE 'mb%' GROUP BY account_id")->getResultArray() as $r) {
            $bunqStart[(int) $r['account_id']] = $r['d'];
        }
        $docIds = [];
        foreach ($mb->financialMutations(self::period($from, $to)) as $m) {
            $acc = $accs[(string) ($m['financial_account_id'] ?? '')] ?? null;
            if (! $acc) {
                continue;
            }
            $date = substr((string) $m['date'], 0, 10);
            if (isset($bunqStart[(int) $acc['id']]) && $date >= $bunqStart[(int) $acc['id']]) {
                $out['na bunq-start overgeslagen']++;

                continue;
            }
            $out['mutaties']++;
            $amount = round((float) ($m['amount'] ?? 0), 2);
            $sign   = $amount < 0 ? -1 : 1;
            $parts  = [];
            foreach ($m['payments'] ?? [] as $p) {
                $price = round(abs((float) ($p['price'] ?? 0)) * $sign, 2);
                $type  = (string) ($p['invoice_type'] ?? '');
                if ($type === 'SalesInvoice' && ($inv = model(InvoiceModel::class)->where('external_id', 'mb:' . $p['invoice_id'])->first())) {
                    $parts[] = ['amount' => $price, 'match_type' => 'verkoop', 'match_id' => (int) $inv['id']];
                } elseif ($type === 'SalesInvoice') {
                    $parts[] = ['amount' => $price, 'match_type' => 'grootboek', 'ledger_code' => Journal::DEBITEUREN]; // factuur van buiten de periode
                } elseif (($doc = model(PurchaseDocModel::class)->where('source', 'moneybird')->where('external_id', (string) $p['invoice_id'])->first())) {
                    $parts[] = ['amount' => $price, 'match_type' => 'inkoop', 'match_id' => (int) $doc['id']];
                    $docIds[(int) $doc['id']] = ['date' => $date, 'ref' => (string) $m['id']];
                } else {
                    $parts[] = ['amount' => $price, 'match_type' => 'grootboek', 'ledger_code' => Journal::CREDITEUREN];
                }
            }
            foreach ($m['ledger_account_bookings'] ?? [] as $b) {
                $parts[] = ['amount' => round(abs((float) ($b['price'] ?? 0)) * $sign, 2), 'match_type' => 'grootboek', 'ledger_code' => 'mb:' . $b['ledger_account_id'],
                    'note' => trim((string) ($b['description'] ?? ''))];
            }
            $rest = round($amount - array_sum(array_column($parts, 'amount')), 2);
            if (abs($rest) >= 0.005) {
                $parts[] = ['amount' => $rest, 'match_type' => null];
            }
            $base = [
                'account_id' => (int) $acc['id'], 'date' => $date, 'booked_at' => $date . ' 00:00:00', 'currency' => 'EUR',
                'counterparty' => mb_substr(trim((string) ($m['contra_account_name'] ?? '')), 0, 255) ?: null,
                'counterparty_iban' => PurchaseIntake::normIban($m['contra_account_number'] ?? null),
                'description' => (string) ($m['message'] ?? ''), 'type' => 'MONEYBIRD',
            ];
            $keep = [];
            foreach (array_values($parts) as $i => $p) {
                $ext = 'mb' . $m['id'] . (count($parts) > 1 ? '-' . ($i + 1) : '');
                $row = $base + ['external_id' => $ext, 'amount' => $p['amount'], 'match_type' => $p['match_type'], 'match_id' => $p['match_id'] ?? null,
                    'match_by' => $p['match_type'] ? 'import' : null, 'ledger_code' => $p['ledger_code'] ?? null, 'suggest_type' => null, 'suggest_id' => null, 'suggest_why' => $p['note'] ?? null];
                if (count($parts) > 1) {
                    $row['description'] = trim($row['description'] . ' (deel ' . ($i + 1) . ' van ' . count($parts) . ')');
                }
                $have = model(BankTransactionModel::class)->where('account_id', $acc['id'])->where('external_id', $ext)->first();
                if ($have && $have['match_by'] === 'hand') {
                    $keep[] = $ext; // zelf aangepast: laten staan

                    continue;
                }
                if ($have) {
                    model(BankTransactionModel::class)->update($have['id'], $row);
                } else {
                    model(BankTransactionModel::class)->insert($row);
                    $out['nieuw']++;
                }
                $keep[] = $ext;
                $out['gekoppeld'] += $p['match_type'] ? 1 : 0;
            }
            // Oude delen van deze mutatie die er niet meer zijn
            $old = model(BankTransactionModel::class)->where('account_id', $acc['id'])->groupStart()->where('external_id', 'mb' . $m['id'])->orLike('external_id', 'mb' . $m['id'] . '-', 'after')->groupEnd();
            $old->whereNotIn('external_id', $keep)->delete();
        }
        // Inkoop: betaald volgens Moneybird-bank
        foreach ($docIds as $docId => $info) {
            $doc = model(PurchaseDocModel::class)->find($docId);
            if ($doc && $doc['paid_method'] !== 'bunq') {
                model(PurchaseDocModel::class)->update($docId, ['paid_at' => $info['date'], 'paid_total' => $doc['total_incl'], 'paid_method' => 'mbbank', 'paid_ref' => $info['ref']]);
            }
        }
        Setting::set('mb.importedBankUntil', $to);

        return $out;
    }

    // ------------------------------------------------------------------ PDF's

    /** PDF's van geïmporteerde facturen ophalen (per keer een aantal, i.v.m. de limiet van Moneybird) */
    public static function pdfs(int $limit = 25): array
    {
        $mb   = self::mb();
        $todo = model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->where('pdf_path', null)->orderBy('invoice_date')->findAll($limit);
        $ok   = $fail = 0;
        foreach ($todo as $inv) {
            try {
                $pdf = $mb->salesInvoicePdf(substr((string) $inv['external_id'], 3));
                $dir = 'invoices/' . substr((string) $inv['invoice_date'], 0, 4);
                if (! is_dir(WRITEPATH . $dir)) {
                    mkdir(WRITEPATH . $dir, 0o775, true);
                }
                $rel = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $inv['number']) . '.pdf';
                file_put_contents(WRITEPATH . $rel, $pdf);
                model(InvoiceModel::class)->update($inv['id'], ['pdf_path' => $rel]);
                $ok++;
            } catch (Throwable $e) {
                $fail++;
                model(InvoiceModel::class)->update($inv['id'], ['pdf_path' => '']); // niet blijven proberen
            }
        }

        return ['opgehaald' => $ok, 'mislukt' => $fail, 'nog te doen' => model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->where('pdf_path', null)->countAllResults()];
    }
}
