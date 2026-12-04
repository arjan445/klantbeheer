<?php

namespace App\Libraries;

use App\Models\CustomerModel;
use App\Models\JournalEntryModel;
use App\Models\JournalLineModel;
use App\Models\PurchaseSupplierModel;
use XMLWriter;

/**
 * Auditfile Financieel (XAF 3.2) voor de accountant of de Belastingdienst:
 * bedrijf, relaties, rekeningschema, btw-codes, periodes en alle boekingen van een boekjaar.
 */
class Xaf
{
    private const JOURNAL_TYPES = ['verkoop' => 'S', 'inkoop' => 'P', 'bank' => 'B', 'kas' => 'C', 'memoriaal' => 'M', 'begin' => 'O'];
    private const MONTHS = ['januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];

    public static function export(int $year): string
    {
        $from = $year . '-01-01';
        $to   = $year . '-12-31';
        Journal::sync();
        $entries = model(JournalEntryModel::class)->where('date >=', $from)->where('date <=', $to)->orderBy('date')->orderBy('id')->findAll();
        $lines   = [];
        if ($entries) {
            foreach (model(JournalLineModel::class)->whereIn('entry_id', array_column($entries, 'id'))->orderBy('id')->findAll() as $l) {
                $lines[(int) $l['entry_id']][] = $l;
            }
        }
        $co   = Invoices::company();
        $acc  = Ledgers::all(false);
        $rels = [];
        foreach ($lines as $ls) {
            foreach ($ls as $l) {
                if ($l['relation']) {
                    $rels[$l['relation']] = true;
                }
            }
        }

        $x = new XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('auditfile');
        $x->writeAttribute('xmlns', 'http://www.auditfiles.nl/XAF/3.2');

        $x->startElement('header');
        self::el($x, 'fiscalYear', (string) $year);
        self::el($x, 'startDate', $from);
        self::el($x, 'endDate', $to);
        self::el($x, 'curCode', 'EUR');
        self::el($x, 'dateCreated', date('Y-m-d'));
        self::el($x, 'softwareDesc', 'klantbeheer');
        self::el($x, 'softwareVersion', '1.0');
        $x->endElement();

        $x->startElement('company');
        self::el($x, 'companyIdent', $co['kvk'] ?: '-');
        self::el($x, 'companyName', $co['name'] ?: '-');
        self::el($x, 'taxRegistrationCountry', 'NL');
        self::el($x, 'taxRegIdent', $co['vat'] ?: '-');
        $x->startElement('streetAddress');
        self::el($x, 'streetname', $co['address']);
        self::el($x, 'city', $co['city']);
        self::el($x, 'postalCode', $co['zipcode']);
        self::el($x, 'country', 'NL');
        $x->endElement();

        // Relaties
        $x->startElement('customersSuppliers');
        foreach (array_keys($rels) as $r) {
            $id = (int) substr($r, 1);
            if ($r[0] === 'C' && ($c = model(CustomerModel::class)->find($id))) {
                self::relation($x, $r, $c['name'], 'C', $c['vat_number'] ?? '', $c['address'] ?? '', $c['city'] ?? '', $c['zipcode'] ?? '');
            } elseif ($r[0] === 'S' && ($s = model(PurchaseSupplierModel::class)->find($id))) {
                self::relation($x, $r, $s['name'], 'S', (string) $s['vat'], '', '', '');
            }
        }
        $x->endElement();

        // Rekeningschema (alle rekeningen die gebruikt zijn of actief)
        $used = [];
        foreach ($lines as $ls) {
            foreach ($ls as $l) {
                $used[$l['account_code']] = true;
            }
        }
        $x->startElement('generalLedger');
        foreach ($acc as $code => $a) {
            if (! $a['active'] && ! isset($used[$code])) {
                continue;
            }
            $x->startElement('ledgerAccount');
            self::el($x, 'accID', (string) $code);
            self::el($x, 'accDesc', $a['name']);
            self::el($x, 'accTp', in_array($a['category'], ['activa', 'passiva'], true) ? 'B' : 'P');
            $x->endElement();
        }
        foreach (array_keys(array_diff_key($used, $acc)) as $code) {
            $x->startElement('ledgerAccount');
            self::el($x, 'accID', (string) $code);
            self::el($x, 'accDesc', 'Rekening ' . $code);
            self::el($x, 'accTp', 'P');
            $x->endElement();
        }
        $x->endElement();

        $x->startElement('vatCodes');
        foreach (['1a' => 'Leveringen/diensten belast met hoog tarief', '1b' => 'Leveringen/diensten belast met laag tarief', '1e' => 'Leveringen/diensten belast met 0% of niet bij u belast',
            '2a' => 'Leveringen/diensten waarbij de btw naar u is verlegd', '4b' => 'Leveringen/diensten uit landen binnen de EU', '5b' => 'Voorbelasting'] as $k => $d) {
            $x->startElement('vatCode');
            self::el($x, 'vatID', $k);
            self::el($x, 'vatDesc', $d);
            $x->endElement();
        }
        $x->endElement();

        $x->startElement('periods');
        for ($m = 1; $m <= 12; $m++) {
            $x->startElement('period');
            self::el($x, 'periodNumber', (string) $m);
            self::el($x, 'periodDesc', self::MONTHS[$m - 1] . ' ' . $year);
            self::el($x, 'startDatePeriod', sprintf('%d-%02d-01', $year, $m));
            self::el($x, 'endDatePeriod', date('Y-m-t', strtotime(sprintf('%d-%02d-01', $year, $m))));
            $x->endElement();
        }
        $x->endElement();

        // Boekingen per dagboek
        $count = $deb = $cre = 0;
        $byJournal = [];
        foreach ($entries as $e) {
            $byJournal[$e['journal']][] = $e;
            foreach ($lines[(int) $e['id']] ?? [] as $l) {
                $count++;
                $a = (float) $l['amount'];
                $a > 0 ? $deb += $a : $cre -= $a;
            }
        }
        $x->startElement('transactions');
        self::el($x, 'linesCount', (string) $count);
        self::el($x, 'totalDebit', self::n($deb));
        self::el($x, 'totalCredit', self::n($cre));
        foreach ($byJournal as $j => $list) {
            $x->startElement('journal');
            self::el($x, 'jrnID', strtoupper(substr($j, 0, 3)));
            self::el($x, 'desc', Journal::JOURNALS[$j] ?? $j);
            self::el($x, 'jrnTp', self::JOURNAL_TYPES[$j] ?? 'M');
            foreach ($list as $e) {
                $ls  = $lines[(int) $e['id']] ?? [];
                $tot = array_sum(array_map(static fn ($l) => max(0, (float) $l['amount']), $ls));
                $x->startElement('transaction');
                self::el($x, 'nr', (string) $e['id']);
                self::el($x, 'desc', mb_substr((string) $e['description'], 0, 200));
                self::el($x, 'periodNumber', (string) (int) substr($e['date'], 5, 2));
                self::el($x, 'trDt', $e['date']);
                self::el($x, 'amnt', self::n($tot));
                self::el($x, 'amntTp', 'D');
                foreach ($ls as $i => $l) {
                    $a = (float) $l['amount'];
                    $x->startElement('trLine');
                    self::el($x, 'nr', (string) ($i + 1));
                    self::el($x, 'accID', $l['account_code']);
                    self::el($x, 'docRef', $e['reference'] ?: (string) $e['id']);
                    self::el($x, 'effDate', $e['date']);
                    self::el($x, 'desc', mb_substr((string) ($l['description'] ?: $e['description']), 0, 200));
                    self::el($x, 'amnt', self::n(abs($a)));
                    self::el($x, 'amntTp', $a >= 0 ? 'D' : 'C');
                    if ($l['relation']) {
                        self::el($x, 'custSupID', $l['relation']);
                    }
                    if ($l['vat_box'] && $l['vat_part'] === 'vat') {
                        $x->startElement('vat');
                        self::el($x, 'vatID', $l['vat_box']);
                        self::el($x, 'vatAmnt', self::n(abs($a)));
                        self::el($x, 'vatAmntTp', $a >= 0 ? 'D' : 'C');
                        $x->endElement();
                    }
                    $x->endElement();
                }
                $x->endElement();
            }
            $x->endElement();
        }
        $x->endElement(); // transactions
        $x->endElement(); // company
        $x->endElement(); // auditfile
        $x->endDocument();

        return $x->outputMemory();
    }

    private static function relation(XMLWriter $x, string $id, string $name, string $tp, string $vat, string $street, string $city, string $zip): void
    {
        $x->startElement('customerSupplier');
        self::el($x, 'custSupID', $id);
        self::el($x, 'custSupName', $name ?: $id);
        self::el($x, 'custSupTp', $tp);
        if (trim($vat) !== '') {
            self::el($x, 'taxRegIdent', $vat);
        }
        if (trim($street . $city) !== '') {
            $x->startElement('streetAddress');
            self::el($x, 'streetname', $street);
            self::el($x, 'city', $city);
            self::el($x, 'postalCode', $zip);
            self::el($x, 'country', 'NL');
            $x->endElement();
        }
        $x->endElement();
    }

    private static function el(XMLWriter $x, string $name, ?string $value): void
    {
        $x->writeElement($name, (string) $value);
    }

    private static function n(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
