<?php

namespace App\Libraries;

use App\Models\CustomerModel;
use App\Models\InvoiceModel;
use RuntimeException;
use Throwable;

/**
 * Schaduw met Moneybird: je maakt de factuur in klantbeheer, en bij "definitief" wordt hij
 * in Moneybird aangemaakt en daar verstuurd. Moneybird geeft het nummer (één nummerreeks)
 * en mailt de klant; klantbeheer bewaart de PDF van Moneybird. De factuur heeft dan
 * external_id "mb:<id>", zodat de import hem als dezelfde factuur ziet (geen dubbele) en de
 * betalingen uit Moneybird erbij zet.
 */
class MoneybirdShadow
{
    public static function enabled(): bool
    {
        return Setting::get('invoice.shadow', '0') === '1' && (new Moneybird())->configured();
    }

    /** Btw-code van klantbeheer → btw-tarief (verkoop) in Moneybird */
    public static function taxRateId(string $code): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach ((new Moneybird())->taxRates() as $t) {
                if (($t['active'] ?? true) === false) {
                    continue;
                }
                $c = MoneybirdImport::vatCodeFor($t + ['tax_rate_type' => 'sales_invoice']);
                $map[$c] ??= (string) $t['id'];
            }
        }

        return $map[$code] ?? ($code === '21' ? Moneybird::defaultTaxRateId() : null);
    }

    /** Factuur in Moneybird-velden */
    public static function payload(array $inv, array $items, string $contactId): array
    {
        $details = [];
        foreach ($items as $i) {
            if ($i['quantity'] === null) {
                $details[] = ['description' => (string) $i['description']];

                continue;
            }
            $rate = self::taxRateId((string) $i['vat_code']);
            if ($rate === null) {
                throw new RuntimeException('Geen btw-tarief in Moneybird voor "' . (Invoices::VAT[$i['vat_code']][0] ?? $i['vat_code']) . '". Maak dat tarief aan in Moneybird.');
            }
            $details[] = array_filter([
                'description' => trim((string) $i['description']) . ($i['unit'] ? ' (' . $i['unit'] . ')' : ''),
                'amount'      => rtrim(rtrim(number_format((float) $i['quantity'], 4, '.', ''), '0'), '.'),
                'price'       => number_format((float) $i['price'], 4, '.', ''),
                'tax_rate_id' => $rate,
                'period'      => $i['period_start'] && $i['period_end'] ? str_replace('-', '', $i['period_start']) . '..' . str_replace('-', '', $i['period_end']) : null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return array_filter([
            'contact_id' => $contactId, 'reference' => $inv['title'] ?: null, 'invoice_date' => $inv['invoice_date'] ?: date('Y-m-d'),
            'prices_are_incl_tax' => false, 'details_attributes' => $details,
        ], static fn ($v) => $v !== null);
    }

    /**
     * Definitieve factuur naar Moneybird: aanmaken, versturen (Moneybird mailt bij "Email"),
     * nummer en PDF overnemen.
     *
     * @return array{number:string, warning:?string}
     */
    public static function push(int $id, string $delivery = 'Email'): array
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] === 'concept') {
            throw new RuntimeException('Maak de factuur eerst definitief.');
        }
        if ($inv['external_id']) {
            throw new RuntimeException('Deze factuur staat al in Moneybird.');
        }
        $c = model(CustomerModel::class)->find($inv['customer_id']);
        if (! $c || trim((string) $c['moneybird_contact_id']) === '') {
            throw new RuntimeException('Deze klant is niet gekoppeld aan een Moneybird-contact. Koppel hem bij Beheer › Moneybird (Contacten koppelen) of bewerk de klant.');
        }
        $mb      = new Moneybird();
        $old     = $inv['number'];
        $created = $mb->createSalesInvoice(self::payload($inv, Invoices::items($id), (string) $c['moneybird_contact_id']));
        $mbId    = (string) $created['id'];
        try {
            $sent = $mb->sendSalesInvoice($mbId, $delivery === 'Manual' ? 'Manual' : 'Email', $delivery === 'Manual' ? null : ($inv['cust_email'] ?: null));
        } catch (Throwable $e) {
            // Concept laten staan in Moneybird zou bij de volgende poging een tweede maken: koppel het alvast
            model(InvoiceModel::class)->update($id, ['external_id' => 'mb:' . $mbId]);
            Invoices::log($id, 'In Moneybird aangemaakt als concept, versturen mislukt: ' . $e->getMessage());

            throw new RuntimeException('In Moneybird aangemaakt, maar versturen lukte niet: ' . $e->getMessage() . ' Verstuur hem in Moneybird; de import neemt het nummer over.');
        }
        $number = mb_substr((string) ($sent['invoice_id'] ?? ''), 0, 30);
        if ($number === '') {
            throw new RuntimeException('Moneybird gaf geen factuurnummer terug.');
        }
        if (($same = model(InvoiceModel::class)->where('number', $number)->first()) && (int) $same['id'] !== $id) {
            model(InvoiceModel::class)->update($same['id'], ['number' => $same['number'] . '-oud']);
        }
        $set = [
            'number' => $number, 'external_id' => 'mb:' . $mbId, 'sent_at' => date('Y-m-d H:i:s'),
            'sent_to' => $delivery === 'Manual' ? 'via Moneybird (niet gemaild)' : 'via Moneybird' . ($inv['cust_email'] ? ': ' . $inv['cust_email'] : ''),
        ];
        if (! empty($sent['due_date'])) {
            $set['due_date'] = substr((string) $sent['due_date'], 0, 10);
        }
        model(InvoiceModel::class)->update($id, $set);
        $diff    = round((float) ($sent['total_price_incl_tax'] ?? $inv['total_incl']) - (float) $inv['total_incl'], 2);
        $warning = abs($diff) > 0.02 ? 'Let op: het totaal in Moneybird wijkt ' . euro($diff) . ' af. Controleer de factuur in Moneybird.' : null;
        Invoices::log($id, 'Naar Moneybird' . ($delivery === 'Manual' ? ' (niet gemaild)' : ' en door Moneybird verstuurd') . ' als ' . $number . ($old && $old !== $number && ! str_starts_with($old, 'MB-') ? ' (was ' . $old . ')' : '') . ($warning ? '. ' . $warning : ''));
        // PDF van Moneybird bewaren (dat is wat de klant krijgt)
        try {
            $pdf = $mb->salesInvoicePdf($mbId);
            $dir = 'invoices/' . substr((string) $inv['invoice_date'], 0, 4);
            if (! is_dir(WRITEPATH . $dir)) {
                mkdir(WRITEPATH . $dir, 0o775, true);
            }
            $rel = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $number) . '-mb.pdf';
            file_put_contents(WRITEPATH . $rel, $pdf);
            model(InvoiceModel::class)->update($id, ['pdf_path' => $rel]);
        } catch (Throwable $e) {
            log_message('error', 'PDF uit Moneybird ophalen mislukt: ' . $e->getMessage());
            Invoices::storePdf($id);
        }

        return ['number' => $number, 'warning' => $warning];
    }
}
