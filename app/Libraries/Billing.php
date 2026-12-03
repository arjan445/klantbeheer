<?php

namespace App\Libraries;

use App\Models\CustomerModel;
use App\Models\InvoiceLineModel;
use App\Models\SubscriptionModel;
use DateTimeImmutable;
use RuntimeException;

/**
 * Facturatie van abonnementen.
 *
 * Een abonnement wordt vooraf gefactureerd: de periode loopt van
 * next_invoice_date tot en met (next_invoice_date + interval - 1 dag).
 * Na het factureren schuift next_invoice_date één interval op.
 */
class Billing
{
    public static function daysAhead(): int
    {
        return max(0, (int) env('billing.daysAhead', 30));
    }

    /**
     * Abonnementen die binnen $days dagen (of eerder) gefactureerd moeten worden.
     */
    public static function due(?int $days = null, ?int $customerId = null): array
    {
        $until = date('Y-m-d', strtotime('+' . ($days ?? self::daysAhead()) . ' days'));

        $model = model(SubscriptionModel::class)->withDetails()
            ->where('subscriptions.status', 'active')
            ->where('customers.internal', 0)
            ->where('subscriptions.next_invoice_date <=', $until)
            ->groupStart()
                ->where('subscriptions.end_date', null)
                ->orWhere('subscriptions.end_date >= subscriptions.next_invoice_date', null, false)
            ->groupEnd()
            ->orderBy('customers.name')->orderBy('subscriptions.next_invoice_date');

        if ($customerId !== null) {
            $model->where('subscriptions.customer_id', $customerId);
        }

        return $model->findAll();
    }

    /** @return array{0:string,1:string} periode [start, eind] */
    public static function period(array $sub): array
    {
        $start = new DateTimeImmutable($sub['next_invoice_date']);
        $end   = self::addMonths($start, (int) $sub['interval_months'])->modify('-1 day');

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /**
     * Maanden optellen zonder overloop: 31 januari + 1 maand = 28/29 februari
     * (PHP zou 3 maart geven).
     */
    public static function addMonths(DateTimeImmutable $date, int $months): DateTimeImmutable
    {
        $first  = $date->modify('first day of this month')->modify('+' . $months . ' months');
        $day    = min((int) $date->format('j'), (int) $first->format('t'));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }

    public static function lineDescription(array $sub): string
    {
        [$start, $end] = self::period($sub);
        $text  = $sub['service_name'];
        $extra = array_filter([$sub['domain_name'] ?? null, $sub['label'] ?? null]);
        if ($extra !== []) {
            $text .= ' - ' . implode(' ', $extra);
        }

        return $text . ' (' . datum($start) . ' t/m ' . datum($end) . ')';
    }

    /** Jaarbedrag van een abonnement (verkoop of inkoop) */
    public static function yearly(array $sub, string $priceField = 'eff_price'): float
    {
        $months = max(1, (int) $sub['interval_months']);

        return (float) $sub[$priceField] * (float) $sub['quantity'] * 12 / $months;
    }

    /**
     * Factureert de gegeven abonnementen van één klant.
     *
     * @param list<int> $subscriptionIds
     * @param string    $method  moneybird (concept in Moneybird) | crm (eigen conceptfactuur) | manual (alleen markeren)
     *
     * @return array{count:int, total:float, invoice_id:?string, crm_id:?int}
     */
    public static function invoice(int $customerId, array $subscriptionIds, string|bool $method = 'moneybird'): array
    {
        $method       = $method === true ? 'moneybird' : ($method === false ? 'manual' : $method);
        $viaMoneybird = $method === 'moneybird';
        $customer = model(CustomerModel::class)->find($customerId);
        if ($customer === null) {
            throw new RuntimeException('Klant niet gevonden.');
        }
        if (! empty($customer['internal'])) {
            throw new RuntimeException('Dit is een klant voor eigen gebruik; die wordt niet gefactureerd.');
        }

        $subs = model(SubscriptionModel::class)->withDetails()
            ->where('subscriptions.customer_id', $customerId)
            ->whereIn('subscriptions.id', $subscriptionIds ?: [0])
            ->where('subscriptions.status', 'active')
            ->findAll();

        if ($subs === []) {
            throw new RuntimeException('Geen (actieve) abonnementen geselecteerd.');
        }

        $lines = [];
        $total = 0.0;
        foreach ($subs as $sub) {
            [$start, $end] = self::period($sub);
            $lines[] = [
                'sub'         => $sub,
                'start'       => $start,
                'end'         => $end,
                'description' => self::lineDescription($sub),
                'price'       => (float) $sub['eff_price'],
                'amount'      => (float) $sub['quantity'],
                'period'      => str_replace('-', '', $start) . '..' . str_replace('-', '', $end),
                'product_id'  => $sub['moneybird_product_id'] ?: null,
                'tax_rate_id' => $sub['tax_rate_id'] ?: Moneybird::defaultTaxRateId(),
            ];
            $total += (float) $sub['eff_price'] * (float) $sub['quantity'];
        }

        $invoiceId = null;
        if ($viaMoneybird) {
            if (empty($customer['moneybird_contact_id'])) {
                throw new RuntimeException('Deze klant is nog niet gekoppeld aan een Moneybird-contact.');
            }
            $invoice   = (new Moneybird())->createDraftInvoice($customer['moneybird_contact_id'], $lines, 'Abonnementen ' . date('Y'));
            $invoiceId = (string) ($invoice['id'] ?? '');
        }

        // Pas na een geslaagde Moneybird-aanroep vastleggen en doorschuiven
        PriceHistory::sync('auto');
        $db = db_connect();
        $db->transStart();
        $crmId = null;
        if ($method === 'crm') {
            $crmId = Invoices::create($customerId, ['title' => 'Abonnementen'], array_map(static fn ($l) => [
                'description'  => $l['description'],
                'quantity'     => $l['amount'],
                'price'        => $l['price'],
                'vat_code'     => '21',
                'cost_price'   => $l['sub']['eff_purchase'] !== null ? round((float) $l['sub']['eff_purchase'], 2) : null,
                'source'       => 'abonnement',
                'source_id'    => $l['sub']['id'],
                'period_start' => $l['start'],
                'period_end'   => $l['end'],
            ], $lines));
        }
        foreach ($lines as $line) {
            $sub = $line['sub'];
            model(InvoiceLineModel::class)->insert([
                'subscription_id'      => $sub['id'],
                'customer_id'          => $customerId,
                'description'          => $line['description'],
                'period_start'         => $line['start'],
                'period_end'           => $line['end'],
                'quantity'             => $line['amount'],
                'price'                => $line['price'],
                'total'                => round($line['price'] * $line['amount'], 2),
                'method'               => $method,
                'moneybird_invoice_id' => $invoiceId,
                'invoice_id'           => $crmId,
                'user_id'              => auth()->id(),
                // Inkoop van dit moment: de marge van deze regel blijft vaststaan
                'service_id'           => $sub['service_id'],
                'purchase_price'       => $sub['eff_purchase'] !== null ? round((float) $sub['eff_purchase'], 2) : null,
                'purchase_total'       => $sub['eff_purchase'] !== null ? round((float) $sub['eff_purchase'] * $line['amount'], 2) : null,
                'purchase_estimated'   => 0,
            ]);
            model(SubscriptionModel::class)->update($sub['id'], [
                'next_invoice_date' => date('Y-m-d', strtotime($line['end'] . ' +1 day')),
            ]);
        }
        $db->transComplete();

        return ['count' => count($lines), 'total' => $total, 'invoice_id' => $invoiceId, 'crm_id' => $crmId];
    }
}
