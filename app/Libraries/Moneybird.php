<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Kleine client voor de Moneybird API v2.
 *
 * Instellingen in .env:
 *   moneybird.token, moneybird.administrationId, moneybird.taxRateId (optioneel)
 */
class Moneybird
{
    private string $token;
    private string $administrationId;

    public function __construct(?string $token = null, ?string $administrationId = null)
    {
        $this->token            = (string) ($token ?? env('moneybird.token', ''));
        $this->administrationId = (string) ($administrationId ?? env('moneybird.administrationId', ''));
    }

    public function configured(): bool
    {
        return $this->token !== '' && $this->administrationId !== '' && ! self::switchedOff();
    }

    /** Ingesteld, maar bewust uitgezet na de overstap (Beheer › Moneybird) */
    public static function switchedOff(): bool
    {
        return Setting::get('moneybird.off', '') === '1';
    }

    /** Token en administratie staan in .env (ook als hij uit staat) */
    public function hasCredentials(): bool
    {
        return $this->token !== '' && $this->administrationId !== '';
    }

    public static function defaultTaxRateId(): ?string
    {
        $id = (string) env('moneybird.taxRateId', '');

        return $id === '' ? null : $id;
    }

    /** Link naar een factuur in Moneybird */
    public function invoiceUrl(string $invoiceId): string
    {
        return 'https://moneybird.com/' . rawurlencode($this->administrationId) . '/sales_invoices/' . rawurlencode($invoiceId);
    }

    public function contactUrl(string $contactId): string
    {
        return 'https://moneybird.com/' . rawurlencode($this->administrationId) . '/contacts/' . rawurlencode($contactId);
    }

    /** @return list<array> alle contacten (alle pagina's) */
    public function contacts(): array
    {
        $all = [];
        for ($page = 1; $page <= 100; $page++) {
            $batch = $this->request('GET', 'contacts', ['page' => $page, 'per_page' => 100]);
            if ($batch === []) {
                break;
            }
            array_push($all, ...$batch);
            if (count($batch) < 100) {
                break;
            }
        }

        return $all;
    }

    public function taxRates(): array
    {
        return $this->request('GET', 'tax_rates', ['filter' => 'tax_rate_type:sales_invoice']);
    }

    public function products(): array
    {
        return $this->request('GET', 'products', ['per_page' => 100]);
    }

    /**
     * Maakt een conceptfactuur aan.
     *
     * @param list<array{description:string, price:float|string, amount:float|string, period?:string, product_id?:string, tax_rate_id?:string}> $lines
     */
    public function createDraftInvoice(string $contactId, array $lines, ?string $reference = null): array
    {
        $details = [];
        foreach ($lines as $line) {
            $details[] = array_filter([
                'description' => $line['description'],
                'price'       => number_format((float) $line['price'], 2, '.', ''),
                'amount'      => rtrim(rtrim(number_format((float) $line['amount'], 2, '.', ''), '0'), '.'),
                'period'      => $line['period'] ?? null,
                'product_id'  => $line['product_id'] ?? null,
                'tax_rate_id' => $line['tax_rate_id'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return $this->request('POST', 'sales_invoices', null, [
            'sales_invoice' => array_filter([
                'contact_id'          => $contactId,
                'reference'           => $reference,
                'prices_are_incl_tax' => false,
                'details_attributes'  => $details,
            ], static fn ($v) => $v !== null),
        ]);
    }

    /** Verkoopfactuur aanmaken (concept) met de velden zoals Moneybird ze kent */
    public function createSalesInvoice(array $invoice): array
    {
        return $this->request('POST', 'sales_invoices', null, ['sales_invoice' => $invoice]);
    }

    /**
     * Factuur versturen: Moneybird geeft hem zijn nummer. delivery_method Email (Moneybird mailt)
     * of Manual (alleen als verstuurd zetten).
     */
    public function sendSalesInvoice(string $id, string $deliveryMethod = 'Email', ?string $email = null): array
    {
        return $this->request('PATCH', 'sales_invoices/' . rawurlencode($id) . '/send_invoice', null, ['sales_invoice_sending' => array_filter([
            'delivery_method' => $deliveryMethod, 'email_address' => $email,
        ], static fn ($v) => $v !== null && $v !== '')]);
    }

    public function estimateUrl(string $estimateId): string
    {
        return 'https://moneybird.com/' . rawurlencode($this->administrationId) . '/estimates/' . rawurlencode($estimateId);
    }

    /** Offerteregels in Moneybird-formaat */
    private static function estimateDetails(array $lines): array
    {
        $details = [];
        foreach ($lines as $line) {
            if (! empty($line['text'])) {
                $details[] = ['description' => $line['description']]; // tekstregel / kopje
                continue;
            }
            $details[] = array_filter([
                'description' => $line['description'],
                'price'       => number_format((float) $line['price'], 2, '.', ''),
                'amount'      => rtrim(rtrim(number_format((float) $line['amount'], 2, '.', ''), '0'), '.'),
                'tax_rate_id' => $line['tax_rate_id'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return $details;
    }

    /**
     * Maakt een conceptofferte aan.
     *
     * @param list<array{description:string, price?:float|string, amount?:float|string, tax_rate_id?:?string, text?:bool}> $lines
     */
    public function createEstimate(string $contactId, array $lines, ?string $reference = null): array
    {
        return $this->request('POST', 'estimates', null, [
            'estimate' => array_filter([
                'contact_id'          => $contactId,
                'reference'           => $reference,
                'prices_are_incl_tax' => false,
                'details_attributes'  => self::estimateDetails($lines),
            ], static fn ($v) => $v !== null),
        ]);
    }

    /** Offerte ophalen; null als hij in Moneybird niet (meer) bestaat */
    public function getEstimate(string $estimateId): ?array
    {
        try {
            return $this->request('GET', 'estimates/' . rawurlencode($estimateId));
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Werkt een bestaande offerte bij: alle oude regels eruit, de nieuwe erin.
     * Het offertenummer en de link blijven hetzelfde.
     */
    public function updateEstimate(array $existing, string $contactId, array $lines, ?string $reference = null): array
    {
        $details = array_map(static fn ($d) => ['id' => $d['id'], '_destroy' => true], $existing['details'] ?? []);
        array_push($details, ...self::estimateDetails($lines));

        return $this->request('PATCH', 'estimates/' . rawurlencode((string) $existing['id']), null, [
            'estimate' => array_filter([
                'contact_id'          => $contactId,
                'reference'           => $reference,
                'prices_are_incl_tax' => false,
                'details_attributes'  => $details,
            ], static fn ($v) => $v !== null),
        ]);
    }

    /** Offerte in Moneybird verwijderen; true als hij weg is (of al niet meer bestond) */
    public function deleteEstimate(string $estimateId): bool
    {
        try {
            $this->request('DELETE', 'estimates/' . rawurlencode($estimateId));
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }

        return true;
    }

    // ---------------------------------------------------------------- Uren & memoriaal

    /** @return list<array{id:string,name:string}> */
    public function users(): array
    {
        return array_map(static fn ($u) => ['id' => (string) $u['id'], 'name' => (string) ($u['name'] ?? $u['email'] ?? $u['id'])], $this->request('GET', 'users'));
    }

    /** @return list<array> grootboekrekeningen */
    public function ledgerAccounts(): array
    {
        $list = $this->request('GET', 'ledger_accounts');
        usort($list, static fn ($a, $b) => strcmp((string) ($a['account_id'] ?? $a['name']), (string) ($b['account_id'] ?? $b['name'])));

        return $list;
    }

    /**
     * Inkoopfacturen of bonnetjes in een periode (documentdatum), één pagina.
     *
     * @param string $type purchase_invoices | receipts
     * @param string $period bijv. "20250101..20261231"
     * @return list<array>
     */
    public function purchaseDocuments(string $type, string $period, int $page = 1): array
    {
        if (! in_array($type, ['purchase_invoices', 'receipts'], true)) {
            throw new RuntimeException('Onbekend soort inkoopdocument.');
        }

        return $this->request('GET', 'documents/' . $type, ['filter' => 'period:' . $period . ',state:all', 'page' => $page, 'per_page' => 100]);
    }

    // ------------------------------------------------------------------ import (alleen lezen)

    /** Alle btw-tarieven (verkoop, inkoop, memoriaal) */
    public function allTaxRates(): array
    {
        return $this->request('GET', 'tax_rates', ['per_page' => 100]);
    }

    /** Verkoopfacturen in een periode (factuurdatum), één pagina; concepten zitten er ook in */
    public function salesInvoices(string $period, int $page = 1): array
    {
        return $this->request('GET', 'sales_invoices', ['filter' => 'period:' . $period . ',state:all', 'page' => $page, 'per_page' => 100]);
    }

    /** Memoriaalboekingen in een periode, één pagina */
    public function generalJournals(string $period, int $page = 1): array
    {
        return $this->request('GET', 'documents/general_journal_documents', ['filter' => 'period:' . $period, 'page' => $page, 'per_page' => 100]);
    }

    /** Vaste activa (bezittingen) met afschrijvingsplan en waardeveranderingen, één pagina */
    public function assets(int $page = 1): array
    {
        return $this->request('GET', 'assets', ['page' => $page, 'per_page' => 100]);
    }

    public function asset(string $id): array
    {
        return $this->request('GET', 'assets/' . rawurlencode($id));
    }

    public function financialAccounts(): array
    {
        return $this->request('GET', 'financial_accounts');
    }

    /** Bankmutaties in een periode: eerst de ID's, dan per 100 de volledige mutaties */
    public function financialMutations(string $period): array
    {
        $ids = array_map(static fn ($r) => (string) $r['id'], $this->request('GET', 'financial_mutations/synchronization', ['filter' => 'period:' . $period]));
        $out = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $out = array_merge($out, $this->request('POST', 'financial_mutations/synchronization', null, ['ids' => $chunk]));
        }

        return $out;
    }

    /** PDF van een verkoopfactuur (Moneybird stuurt door naar een tijdelijke downloadlink) */
    public function salesInvoicePdf(string $id): string
    {
        $url = rtrim((string) (env('moneybird.apiURL') ?: 'https://moneybird.com/api/v2'), '/') . '/' . rawurlencode($this->administrationId) . '/sales_invoices/' . rawurlencode($id) . '/download_pdf.json';
        $res = \Config\Services::curlrequest([], null, null, false)->get($url, [
            'headers' => ['Authorization' => 'Bearer ' . $this->token], 'http_errors' => false, 'timeout' => 60, 'allow_redirects' => false,
        ]);
        if (in_array($res->getStatusCode(), [301, 302, 303, 307], true) && ($loc = $res->getHeaderLine('Location')) !== '') {
            // Tijdelijke downloadlink: zonder onze sleutel ophalen
            $res = \Config\Services::curlrequest([], null, null, false)->get($loc, ['http_errors' => false, 'timeout' => 60]);
        }
        $body = (string) $res->getBody();
        if ($res->getStatusCode() >= 300 || ! str_starts_with($body, '%PDF')) {
            throw new RuntimeException('PDF ophalen mislukt (' . $res->getStatusCode() . ').');
        }

        return $body;
    }

    public function purchaseUrl(string $type, string $id): string
    {
        // De webapp opent elk document (factuur of bon) op /documents/<id>; /documents/purchase_invoices/ is alleen de API
        return 'https://moneybird.com/' . rawurlencode($this->administrationId) . '/documents/' . rawurlencode($id);
    }

    /** Uren aanmaken of bijwerken; geeft het Moneybird-id terug */
    public function saveTimeEntry(?string $id, array $entry): string
    {
        if ($id) {
            try {
                return (string) $this->request('PATCH', 'time_entries/' . rawurlencode($id), null, ['time_entry' => $entry])['id'];
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }
                // in Moneybird verwijderd: opnieuw aanmaken
            }
        }

        return (string) $this->request('POST', 'time_entries', null, ['time_entry' => $entry])['id'];
    }

    public function deleteTimeEntry(string $id): void
    {
        try {
            $this->request('DELETE', 'time_entries/' . rawurlencode($id));
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * Memoriaalboeking aanmaken, of de bestaande bijwerken (oude regels weg, nieuwe erin, zelfde boeking).
     *
     * @param list<array{ledger_account_id:string,debit:string,credit:string,description:string}> $entries
     */
    public function saveJournal(?string $id, string $date, string $reference, array $entries): string
    {
        $doc = ['reference' => $reference, 'date' => $date];
        if ($id) {
            try {
                $old = $this->request('GET', 'documents/general_journal_documents/' . rawurlencode($id));
                $attrs = [];
                foreach ($old['general_journal_document_entries'] ?? [] as $e) {
                    $attrs[] = ['id' => $e['id'], '_destroy' => true];
                }
                $doc['general_journal_document_entries_attributes'] = array_merge($attrs, $entries);

                return (string) $this->request('PATCH', 'documents/general_journal_documents/' . rawurlencode($id), null, ['general_journal_document' => $doc])['id'];
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }
            }
        }
        $doc['general_journal_document_entries_attributes'] = $entries;

        return (string) $this->request('POST', 'documents/general_journal_documents', null, ['general_journal_document' => $doc])['id'];
    }

    public function deleteJournal(string $id): void
    {
        try {
            $this->request('DELETE', 'documents/general_journal_documents/' . rawurlencode($id));
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function journalUrl(string $id): string
    {
        return 'https://moneybird.com/' . $this->administrationId . '/documents/' . rawurlencode($id);
    }

    public function timeEntryUrl(): string
    {
        return 'https://moneybird.com/' . $this->administrationId . '/time_entries';
    }

    private function request(string $method, string $path, ?array $query = null, ?array $body = null): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Moneybird is niet ingesteld (moneybird.token en moneybird.administrationId in .env).');
        }

        $url = rtrim((string) (env('moneybird.apiURL') ?: 'https://moneybird.com/api/v2'), '/') . '/' . rawurlencode($this->administrationId) . '/' . $path . '.json';

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept'        => 'application/json',
            ],
            'http_errors' => false,
            'timeout'     => 20,
        ];
        if ($query !== null) {
            $options['query'] = $query;
        }
        if ($body !== null) {
            $options['json'] = $body;
        }

        $response = \Config\Services::curlrequest([], null, null, false)->request($method, $url, $options);
        $status   = $response->getStatusCode();
        $data     = json_decode((string) $response->getBody(), true);

        if ($status >= 400) {
            $error = is_array($data) ? ($data['error'] ?? $data['message'] ?? json_encode($data)) : (string) $response->getBody();
            if (is_array($error)) {
                $error = json_encode($error, JSON_UNESCAPED_UNICODE);
            }

            throw new RuntimeException('Moneybird gaf een fout (' . $status . '): ' . $error, $status);
        }

        return is_array($data) ? $data : [];
    }
}
