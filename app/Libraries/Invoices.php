<?php

namespace App\Libraries;

use App\Controllers\Quotes;
use App\Models\CustomerModel;
use App\Models\InvoiceItemModel;
use App\Models\InvoiceLineModel;
use App\Models\InvoiceModel;
use App\Models\InvoicePaymentModel;
use App\Models\QuoteLineModel;
use App\Models\QuoteModel;
use App\Models\SubscriptionModel;
use App\Models\TimeEntryModel;
use RuntimeException;
use Throwable;

/**
 * Eigen verkoopfacturen: concept → definitief (doorlopend nummer, vastgelegde gegevens,
 * PDF bewaard) → versturen → betalingen → betaald. Corrigeren gaat met een creditnota.
 */
class Invoices
{
    /** btw-code => [label op de factuur, tarief] */
    public const VAT = [
        '21'      => ['21%', 0.21],
        '9'       => ['9%', 0.09],
        '0'       => ['0%', 0.0],
        'verlegd' => ['verlegd', 0.0],
        'vrij'    => ['vrijgesteld', 0.0],
    ];

    public const STATUSES = [
        'concept'  => ['Concept', 'secondary'],
        'open'     => ['Open', 'primary'],
        'betaald'  => ['Betaald', 'success'],
        'oninbaar' => ['Oninbaar', 'dark'],
    ];

    public const METHODS = ['bank' => 'Bank', 'bunq' => 'bunq', 'contant' => 'Contant', 'pin' => 'Pin', 'creditnota' => 'Creditnota', 'verrekend' => 'Verrekend',
        'mbbank' => 'Bank (Moneybird)', 'prive' => 'Privé ontvangen', 'afronding' => 'Afronding'];

    /** Instellingen met standaardwaarde (Facturen › Instellingen) */
    public const SETTINGS = [
        'company.name'     => '',
        'company.address'  => '',
        'company.zipcode'  => '',
        'company.city'     => '',
        'company.phone'    => '',
        'company.email'    => '',
        'company.website'  => '',
        'company.kvk'      => '',
        'company.vat'      => '',
        'company.iban'     => '',
        'company.bic'      => '',
        'invoice.prefix'   => '',
        'invoice.term'     => '14',
        'invoice.footer'   => 'Op al onze diensten zijn onze algemene voorwaarden van toepassing.',
        'invoice.mode'     => 'moneybird', // abonnementen factureren via moneybird | crm
        'invoice.shadow'   => '0', // 1 = schaduw met Moneybird: definitief = in Moneybird aanmaken en daar versturen
        'invoice.mailSubject'  => 'Factuur {nummer} van {bedrijf}',
        'invoice.mailBody'     => "Beste {aanhef},\n\nIn de bijlage vind je factuur {nummer} van {datum} voor een bedrag van {bedrag}.\nWil je dit bedrag vóór {vervaldatum} overmaken op {iban} t.n.v. {bedrijf}, onder vermelding van het factuurnummer?\n\nMet vriendelijke groet,\n{bedrijf}",
        'invoice.remindSubject' => 'Herinnering: factuur {nummer} van {bedrijf}',
        'invoice.remindBody'    => "Beste {aanhef},\n\nVolgens onze administratie staat factuur {nummer} van {datum} nog open: {openstaand}. De vervaldatum was {vervaldatum}.\nWil je het bedrag zo snel mogelijk overmaken op {iban} t.n.v. {bedrijf}, onder vermelding van het factuurnummer? Heb je al betaald, dan kun je deze herinnering als niet verzonden beschouwen.\n\nMet vriendelijke groet,\n{bedrijf}",
        'invoice.autoRemind'    => '0',
        'invoice.remindAfter'   => '7',  // dagen na vervaldatum
        'invoice.remindEvery'   => '14', // dagen tussen herinneringen
        'invoice.remindMax'     => '2',
    ];

    public static function setting(string $key): string
    {
        return (string) Setting::get($key, self::SETTINGS[$key] ?? '');
    }

    public static function company(): array
    {
        $c = [];
        foreach (self::SETTINGS as $k => $d) {
            if (str_starts_with($k, 'company.')) {
                $c[substr($k, 8)] = self::setting($k);
            }
        }

        return $c;
    }

    public static function hourlyRate(): float
    {
        return Quotes::hourlyRate();
    }

    // ------------------------------------------------------------------ bedragen

    public static function itemTotal(?float $qty, ?float $price): float
    {
        return $qty === null || $price === null ? 0.0 : round($qty * $price, 2);
    }

    /**
     * Totalen met btw per tarief (btw per tarief over het totaal, zoals de Belastingdienst het rekent).
     *
     * @return array{excl:float, vat:float, incl:float, rates:array<string,array{base:float,vat:float}>}
     */
    public static function totals(array $items): array
    {
        $rates = [];
        $excl  = 0.0;
        foreach ($items as $it) {
            if ($it['quantity'] === null || $it['quantity'] === '') {
                continue;
            }
            $t    = self::itemTotal((float) $it['quantity'], (float) $it['price']);
            $code = isset(self::VAT[$it['vat_code'] ?? '']) ? $it['vat_code'] : '21';
            $rates[$code]['base'] = round(($rates[$code]['base'] ?? 0) + $t, 2);
            $excl += $t;
        }
        $vat = 0.0;
        foreach ($rates as $code => &$r) {
            $r['vat'] = round($r['base'] * self::VAT[$code][1], 2);
            $vat += $r['vat'];
        }
        unset($r);
        uksort($rates, static fn ($a, $b) => array_search($a, array_keys(self::VAT), true) <=> array_search($b, array_keys(self::VAT), true));

        return ['excl' => round($excl, 2), 'vat' => round($vat, 2), 'incl' => round($excl + $vat, 2), 'rates' => $rates];
    }

    public static function openAmount(array $inv): float
    {
        return round((float) $inv['total_incl'] - (float) $inv['paid_total'], 2);
    }

    public static function isOverdue(array $inv): bool
    {
        return $inv['status'] === 'open' && $inv['kind'] === 'factuur' && $inv['due_date'] && $inv['due_date'] < date('Y-m-d') && self::openAmount($inv) > 0.004;
    }

    public static function items(int $invoiceId): array
    {
        return model(InvoiceItemModel::class)->where('invoice_id', $invoiceId)->orderBy('sort')->orderBy('id')->findAll();
    }

    // ------------------------------------------------------------------ concepten

    /**
     * Nieuw concept met regels.
     *
     * @param list<array> $items  description, quantity (null = tekst), unit, price, vat_code, cost_price, source, source_id, period_start, period_end
     */
    public static function create(int $customerId, array $data, array $items = []): int
    {
        $customer = model(CustomerModel::class)->find($customerId);
        if (! $customer) {
            throw new RuntimeException('Klant niet gevonden.');
        }
        $term = (int) ($data['term_days'] ?? self::setting('invoice.term'));
        $id   = (int) model(InvoiceModel::class)->insert([
            'kind'         => $data['kind'] ?? 'factuur',
            'credit_of'    => $data['credit_of'] ?? null,
            'status'       => 'concept',
            'customer_id'  => $customerId,
            'project_id'   => $data['project_id'] ?? null,
            'quote_id'     => $data['quote_id'] ?? null,
            'title'        => isset($data['title']) ? mb_substr((string) $data['title'], 0, 255) : null,
            'intro'        => $data['intro'] ?? null,
            'invoice_date' => $data['invoice_date'] ?? null,
            'term_days'    => $term > 0 ? $term : 14,
            'user_id'      => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null,
        ]);
        self::setItems($id, $items);
        self::log($id, ($data['kind'] ?? 'factuur') === 'creditnota' ? 'Creditnota als concept aangemaakt' : 'Concept aangemaakt');

        return $id;
    }

    /** Regels vervangen (alleen bij concept) en totalen bijwerken */
    public static function setItems(int $invoiceId, array $items): void
    {
        $m = model(InvoiceItemModel::class);
        $m->where('invoice_id', $invoiceId)->delete();
        $sort = 0;
        foreach ($items as $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            $qty  = ($it['quantity'] ?? null) === null || $it['quantity'] === '' ? null : round((float) $it['quantity'], 2);
            if ($desc === '' && $qty === null) {
                continue;
            }
            $price = $qty === null ? null : round((float) ($it['price'] ?? 0), 2);
            $m->insert([
                'invoice_id'   => $invoiceId,
                'sort'         => $sort++,
                'description'  => $desc,
                'quantity'     => $qty,
                'unit'         => ($it['unit'] ?? '') !== '' ? mb_substr((string) $it['unit'], 0, 20) : null,
                'price'        => $price,
                'vat_code'     => isset(self::VAT[$it['vat_code'] ?? '']) ? $it['vat_code'] : '21',
                'total_excl'   => self::itemTotal($qty, $price),
                'cost_price'   => isset($it['cost_price']) && $it['cost_price'] !== '' && $it['cost_price'] !== null ? round((float) $it['cost_price'], 2) : null,
                'source'       => $it['source'] ?? 'handmatig',
                'source_id'    => $it['source_id'] ?? null,
                'period_start' => $it['period_start'] ?? null,
                'period_end'   => $it['period_end'] ?? null,
            ]);
        }
        self::recalc($invoiceId);
    }

    public static function recalc(int $id): array
    {
        $t = self::totals(self::items($id));
        model(InvoiceModel::class)->update($id, ['total_excl' => $t['excl'], 'total_vat' => $t['vat'], 'total_incl' => $t['incl']]);

        return $t;
    }

    /** Concept verwijderen: gekoppelde uren en abonnementsperiodes komen weer vrij */
    public static function deleteConcept(int $id): void
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] !== 'concept') {
            throw new RuntimeException('Alleen een concept kan verwijderd worden; een definitieve factuur corrigeer je met een creditnota.');
        }
        $db = db_connect();
        $db->transStart();
        self::releaseSources($id);
        model(InvoiceItemModel::class)->where('invoice_id', $id)->delete();
        model(InvoiceModel::class)->delete($id);
        $db->transComplete();
    }

    /** Uren en abonnementsperiodes van een concept loskoppelen (abonnement schuift terug) */
    private static function releaseSources(int $id): void
    {
        model(TimeEntryModel::class)->where('invoice_id', $id)->set(['invoice_id' => null])->update();
        foreach (model(InvoiceLineModel::class)->where('invoice_id', $id)->findAll() as $l) {
            $sub = $l['subscription_id'] ? model(SubscriptionModel::class)->find($l['subscription_id']) : null;
            if ($sub && $sub['next_invoice_date'] === date('Y-m-d', strtotime($l['period_end'] . ' +1 day'))) {
                model(SubscriptionModel::class)->update($sub['id'], ['next_invoice_date' => $l['period_start']]);
            }
            model(InvoiceLineModel::class)->delete($l['id']);
        }
    }

    // ------------------------------------------------------------------ definitief

    /** Volgende doorlopende nummer, bijv. 2026-0001 (of F2026-0001 met voorvoegsel) */
    public static function peekNumber(?string $date = null): string
    {
        return self::format(self::counterFor(substr($date ?: date('Y-m-d'), 0, 4)) + 1, substr($date ?: date('Y-m-d'), 0, 4));
    }

    private static function format(int $n, string $year): string
    {
        return self::setting('invoice.prefix') . $year . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /** Laatst gebruikte volgnummer van een jaar (hoogste uit instelling en bestaande facturen) */
    private static function counterFor(string $year): int
    {
        $set  = (int) Setting::get('invoice.counter.' . $year, '0');
        $pre  = self::setting('invoice.prefix') . $year . '-';
        $max  = 0;
        foreach (model(InvoiceModel::class)->select('number')->like('number', $pre, 'after')->findAll() as $r) {
            $n = substr((string) $r['number'], strlen($pre));
            if (ctype_digit($n)) {
                $max = max($max, (int) $n);
            }
        }

        return max($set, $max);
    }

    /** "Volgende factuurnummer" instellen (bijv. om door te nummeren na Moneybird) */
    public static function setNext(string $year, int $next): void
    {
        Setting::set('invoice.counter.' . $year, (string) max(0, $next - 1));
    }

    /**
     * Concept definitief maken: nummer, datum, vervaldatum, klantgegevens vastleggen, PDF bewaren.
     */
    /**
     * @param bool $viaMoneybird schaduw met Moneybird: tijdelijk nummer "MB-<id>" (geen eigen
     *                           nummer verbruikt); MoneybirdShadow::push() zet het Moneybird-nummer erop
     */
    public static function finalize(int $id, ?string $date = null, bool $viaMoneybird = false): array
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] !== 'concept') {
            throw new RuntimeException('Deze factuur is al definitief.');
        }
        $items = self::items($id);
        if (array_filter($items, static fn ($i) => $i['quantity'] !== null) === []) {
            throw new RuntimeException('De factuur heeft nog geen regels met een bedrag.');
        }
        $c = model(CustomerModel::class)->find($inv['customer_id']);
        if (array_filter($items, static fn ($i) => $i['vat_code'] === 'verlegd') && trim((string) ($c['vat_number'] ?? '')) === '') {
            throw new RuntimeException('Bij btw verlegd moet het btw-nummer van de klant op de factuur. Vul het in bij de klant.');
        }
        $date = $date ?: ($inv['invoice_date'] ?: date('Y-m-d'));
        Journal::assertOpen($date, 'De factuurdatum');
        $t    = self::totals($items);
        $year = substr($date, 0, 4);

        $db = db_connect();
        for ($try = 0; $try < 5; $try++) {
            $n      = self::counterFor($year) + 1;
            $number = $viaMoneybird ? 'MB-' . $id : self::format($n, $year);
            $ok = false;
            try {
                $db->transStart();
                $ok = model(InvoiceModel::class)->where('status', 'concept')->update($id, [
                    'number'       => $number,
                    'status'       => 'open',
                    'invoice_date' => $date,
                    'due_date'     => date('Y-m-d', strtotime($date . ' +' . (int) $inv['term_days'] . ' days')),
                    'cust_name'    => $c['name'],
                    'cust_contact' => $c['contact_name'],
                    'cust_address' => $c['address'],
                    'cust_zipcode' => $c['zipcode'],
                    'cust_city'    => $c['city'],
                    'cust_email'   => trim((string) ($c['invoice_email'] ?: $c['email'])) ?: null,
                    'cust_vat'     => $c['vat_number'] ?? null,
                    'total_excl'   => $t['excl'],
                    'total_vat'    => $t['vat'],
                    'total_incl'   => $t['incl'],
                    'finalized_at' => date('Y-m-d H:i:s'),
                ]);
                if (! $viaMoneybird) {
                    Setting::set('invoice.counter.' . $year, (string) $n);
                }
                $db->transComplete();
            } catch (Throwable $e) {
                log_message('warning', 'Factuurnummer ' . $number . ' bezet, volgende proberen: ' . $e->getMessage());
                $ok = false;
                if ($db->transDepth > 0) {
                    $db->transRollback();
                }
            }
            if ($ok && $db->transStatus() && model(InvoiceModel::class)->find($id)['number'] === $number) {
                break;
            }
            if ($try === 4) {
                throw new RuntimeException('Kon geen uniek factuurnummer vastleggen, probeer het opnieuw.');
            }
        }
        $inv = model(InvoiceModel::class)->find($id);
        if ($viaMoneybird) {
            self::log($id, 'Definitief gemaakt, naar Moneybird');

            return $inv; // verrekenen en PDF na het versturen via Moneybird (settle())
        }
        self::log($id, 'Definitief gemaakt als ' . $inv['number']);

        return self::settle($id);
    }

    /** Na definitief: creditnota verrekenen, nul-factuur betaald, PDF bewaren */
    public static function settle(int $id): array
    {
        $inv  = model(InvoiceModel::class)->find($id);
        $date = (string) $inv['invoice_date'];
        // Creditnota: verrekenen met de oorspronkelijke factuur
        if ($inv['kind'] === 'creditnota' && $inv['credit_of']) {
            $orig = model(InvoiceModel::class)->find($inv['credit_of']);
            if ($orig && $orig['status'] === 'open') {
                $settle = min(self::openAmount($orig), -(float) $inv['total_incl']);
                if ($settle > 0.004) {
                    self::addPayment((int) $orig['id'], $date, $settle, 'creditnota', $inv['number'], false);
                    self::addPayment($id, $date, -$settle, 'verrekend', $orig['number'], false);
                }
            }
        }
        if ((float) $inv['total_incl'] === 0.0) {
            model(InvoiceModel::class)->update($id, ['status' => 'betaald', 'paid_at' => $date]);
        }
        if (! $inv['external_id']) {
            self::storePdf($id);
        }

        return model(InvoiceModel::class)->find($id);
    }

    /** Definitief maken ongedaan (alleen als het versturen via Moneybird mislukte) */
    public static function unfinalize(int $id): void
    {
        model(InvoiceModel::class)->update($id, ['status' => 'concept', 'number' => null, 'finalized_at' => null]);
        self::log($id, 'Terug naar concept (Moneybird mislukt)');
    }

    // ------------------------------------------------------------------ PDF

    public static function pdf(int $id): string
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv) {
            throw new RuntimeException('Factuur niet gevonden.');
        }

        return InvoicePdf::render($inv, self::items($id), self::liveCustomer($inv), self::company());
    }

    /** Bij een concept de actuele klantgegevens, anders de vastgelegde */
    public static function liveCustomer(array $inv): array
    {
        if ($inv['status'] !== 'concept') {
            return ['name' => $inv['cust_name'], 'contact' => $inv['cust_contact'], 'address' => $inv['cust_address'], 'zipcode' => $inv['cust_zipcode'], 'city' => $inv['cust_city'], 'email' => $inv['cust_email'], 'vat' => $inv['cust_vat'], 'id' => $inv['customer_id']];
        }
        $c = model(CustomerModel::class)->find($inv['customer_id']) ?? [];

        return ['name' => $c['name'] ?? '', 'contact' => $c['contact_name'] ?? '', 'address' => $c['address'] ?? '', 'zipcode' => $c['zipcode'] ?? '', 'city' => $c['city'] ?? '',
            'email' => trim((string) (($c['invoice_email'] ?? '') ?: ($c['email'] ?? ''))), 'vat' => $c['vat_number'] ?? '', 'id' => $inv['customer_id']];
    }

    /** PDF van een definitieve factuur bewaren (bewaarplicht); pad relatief aan WRITEPATH */
    public static function storePdf(int $id): ?string
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] === 'concept') {
            return null;
        }
        try {
            $dir = 'invoices/' . substr((string) $inv['invoice_date'], 0, 4);
            if (! is_dir(WRITEPATH . $dir)) {
                mkdir(WRITEPATH . $dir, 0o775, true);
            }
            $rel = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $inv['number']) . '.pdf';
            file_put_contents(WRITEPATH . $rel, self::pdf($id));
            model(InvoiceModel::class)->update($id, ['pdf_path' => $rel]);

            return $rel;
        } catch (Throwable $e) {
            log_message('error', 'Factuur-PDF bewaren mislukt: ' . $e->getMessage());

            return null;
        }
    }

    /** De bewaarde PDF (of opnieuw opgemaakt als die ontbreekt) */
    public static function storedPdf(array $inv): string
    {
        if ($inv['pdf_path'] && is_file(WRITEPATH . $inv['pdf_path'])) {
            return (string) file_get_contents(WRITEPATH . $inv['pdf_path']);
        }
        $rel = self::storePdf((int) $inv['id']);

        return $rel ? (string) file_get_contents(WRITEPATH . $rel) : self::pdf((int) $inv['id']);
    }

    public static function fileName(array $inv): string
    {
        $what = $inv['kind'] === 'creditnota' ? 'Creditnota' : 'Factuur';

        return $what . ' ' . ($inv['number'] ?: 'concept-' . $inv['id']) . '.pdf';
    }

    // ------------------------------------------------------------------ mail

    /** Teksten met {velden} invullen */
    public static function fill(string $text, array $inv): string
    {
        $co   = self::company();
        $cust = self::liveCustomer($inv);
        $map  = [
            '{nummer}'      => (string) $inv['number'],
            '{datum}'       => datum($inv['invoice_date']),
            '{vervaldatum}' => datum($inv['due_date']),
            '{bedrag}'      => euro($inv['total_incl']),
            '{openstaand}'  => euro(self::openAmount($inv)),
            '{klant}'       => (string) $cust['name'],
            '{aanhef}'      => trim((string) $cust['contact']) !== '' ? trim((string) $cust['contact']) : (string) $cust['name'],
            '{bedrijf}'     => $co['name'] !== '' ? $co['name'] : 'ons',
            '{iban}'        => $co['iban'] !== '' ? $co['iban'] : 'onze rekening',
            '{omschrijving}' => (string) $inv['title'],
        ];

        return strtr($text, $map);
    }

    /** E-mailadressen uit een tekstveld (komma, puntkomma of spatie) */
    public static function addresses(?string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[;,\s]+/', (string) $s)), static fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    }

    /**
     * Factuur (of herinnering) mailen met de PDF als bijlage.
     */
    public static function send(int $id, array $to, string $subject, string $body, bool $reminder = false): void
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] === 'concept') {
            throw new RuntimeException('Maak de factuur eerst definitief.');
        }
        $to = array_values(array_filter($to, static fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
        if ($to === []) {
            throw new RuntimeException('Geen geldig e-mailadres. Vul een factuur-e-mail of e-mail in bij de klant.');
        }
        $co   = self::company();
        $html = view('emails/invoice', ['body' => $body, 'invoice' => $inv, 'company' => $co, 'reminder' => $reminder]);
        Mailer::send($to, $subject, $html, [
            'text'        => $body,
            'replyTo'     => $co['email'] ?: null,
            'attachments' => [['content' => self::storedPdf($inv), 'name' => self::fileName($inv), 'type' => 'application/pdf']],
        ]);
        $now = date('Y-m-d H:i:s');
        if ($reminder) {
            model(InvoiceModel::class)->update($id, ['reminders' => (int) $inv['reminders'] + 1, 'reminded_at' => $now]);
            self::log($id, 'Herinnering ' . ((int) $inv['reminders'] + 1) . ' verstuurd naar ' . implode(', ', $to));
        } else {
            model(InvoiceModel::class)->update($id, ['sent_at' => $now, 'sent_to' => mb_substr(implode(', ', $to), 0, 255)]);
            self::log($id, 'Verstuurd naar ' . implode(', ', $to));
        }
    }

    /** Geplande taak: automatische herinneringen (als ingeschakeld) */
    public static function cron(): string
    {
        if (self::setting('invoice.autoRemind') !== '1') {
            return 'Automatische herinneringen staan uit.';
        }
        $after = max(1, (int) self::setting('invoice.remindAfter'));
        $every = max(1, (int) self::setting('invoice.remindEvery'));
        $max   = max(1, (int) self::setting('invoice.remindMax'));
        $sent  = $fail = 0;
        $q = model(InvoiceModel::class);
        if (db_connect()->fieldExists('external_id', 'invoices')) {
            $q->where('external_id', null); // uit Moneybird: daar herinneren
        }
        foreach ($q->where('status', 'open')->where('kind', 'factuur')->where('due_date <=', date('Y-m-d', strtotime('-' . $after . ' days')))->findAll() as $inv) {
            if (self::openAmount($inv) <= 0.004 || (int) $inv['reminders'] >= $max || ! $inv['sent_at']) {
                continue;
            }
            if ($inv['reminded_at'] && strtotime($inv['reminded_at']) > strtotime('-' . $every . ' days')) {
                continue;
            }
            try {
                self::send((int) $inv['id'], self::addresses($inv['cust_email']), self::fill(self::setting('invoice.remindSubject'), $inv), self::fill(self::setting('invoice.remindBody'), $inv), true);
                $sent++;
            } catch (Throwable $e) {
                $fail++;
                self::log((int) $inv['id'], 'Herinnering mislukt: ' . $e->getMessage());
            }
        }

        return 'Herinneringen: ' . $sent . ' verstuurd' . ($fail ? ', ' . $fail . ' mislukt' : '') . '.';
    }

    // ------------------------------------------------------------------ betalingen

    public static function addPayment(int $id, string $date, float $amount, string $method = 'bank', ?string $reference = null, bool $log = true): void
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] === 'concept') {
            throw new RuntimeException('Betalingen kunnen alleen op een definitieve factuur.');
        }
        model(InvoicePaymentModel::class)->insert([
            'invoice_id' => $id,
            'date'       => $date,
            'amount'     => round($amount, 2),
            'method'     => isset(self::METHODS[$method]) ? $method : 'bank',
            'reference'  => $reference ? mb_substr($reference, 0, 255) : null,
            'user_id'    => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null,
        ]);
        if ($log) {
            self::log($id, 'Betaling ' . euro($amount) . ' (' . (self::METHODS[$method] ?? $method) . ') geregistreerd');
        }
        self::refreshPaid($id);
    }

    public static function deletePayment(int $id, int $paymentId): void
    {
        $p = model(InvoicePaymentModel::class)->where('invoice_id', $id)->find($paymentId);
        if ($p) {
            model(InvoicePaymentModel::class)->delete($paymentId);
            self::log($id, 'Betaling ' . euro($p['amount']) . ' van ' . datum($p['date']) . ' verwijderd');
            self::refreshPaid($id);
        }
    }

    public static function refreshPaid(int $id): void
    {
        $inv  = model(InvoiceModel::class)->find($id);
        $pays = model(InvoicePaymentModel::class)->where('invoice_id', $id)->orderBy('date')->findAll();
        $sum  = round(array_sum(array_map(static fn ($p) => (float) $p['amount'], $pays)), 2);
        $set  = ['paid_total' => $sum];
        if ($inv['status'] !== 'oninbaar') {
            $settled = abs((float) $inv['total_incl'] - $sum) < 0.005 || ((float) $inv['total_incl'] > 0 && $sum >= (float) $inv['total_incl']);
            $set['status']  = $settled ? 'betaald' : 'open';
            $set['paid_at'] = $settled && $pays ? end($pays)['date'] : null;
        }
        model(InvoiceModel::class)->update($id, $set);
    }

    // ------------------------------------------------------------------ crediteren

    /** Creditnota (concept) met dezelfde regels, negatief */
    public static function credit(int $id): int
    {
        $inv = model(InvoiceModel::class)->find($id);
        if (! $inv || $inv['status'] === 'concept' || $inv['kind'] !== 'factuur') {
            throw new RuntimeException('Alleen een definitieve factuur kan gecrediteerd worden.');
        }
        $items = array_map(static fn ($i) => [
            'description' => $i['description'], 'quantity' => $i['quantity'] === null ? null : -(float) $i['quantity'], 'unit' => $i['unit'],
            'price' => $i['price'], 'vat_code' => $i['vat_code'], 'cost_price' => $i['cost_price'], 'source' => 'credit', 'source_id' => $i['id'],
            'period_start' => $i['period_start'], 'period_end' => $i['period_end'],
        ], self::items($id));
        $new = self::create((int) $inv['customer_id'], [
            'kind' => 'creditnota', 'credit_of' => $id, 'project_id' => $inv['project_id'], 'quote_id' => $inv['quote_id'],
            'title' => 'Creditnota voor factuur ' . $inv['number'], 'term_days' => $inv['term_days'],
        ], $items);
        self::log($id, 'Creditnota (concept) aangemaakt');

        return $new;
    }

    // ------------------------------------------------------------------ bronnen

    /**
     * Concept uit uren van één klant (alleen factureerbare, nog niet gefactureerde uren).
     *
     * @param bool $grouped true = één regel per dag, false = één regel per urenregel
     */
    public static function fromHours(int $customerId, array $entryIds, bool $grouped = false, ?int $projectId = null): int
    {
        $entries = model(TimeEntryModel::class)->where('customer_id', $customerId)->where('billable', 1)->where('invoice_id', null)
            ->whereIn('id', $entryIds ?: [0])->orderBy('date')->orderBy('start_time')->findAll();
        if ($entries === []) {
            throw new RuntimeException('Geen factureerbare uren geselecteerd.');
        }
        $rate  = self::hourlyRate();
        $items = [];
        if ($grouped) {
            $byDay = [];
            foreach ($entries as $e) {
                $byDay[$e['date']][] = $e;
            }
            foreach ($byDay as $day => $list) {
                $min     = array_sum(array_map([TimeEntryModel::class, 'minutes'], $list));
                $items[] = ['description' => datum($day) . ': ' . implode('; ', array_unique(array_map(static fn ($e) => trim((string) $e['description']), $list))),
                    'quantity' => round($min / 60, 2), 'unit' => 'uur', 'price' => $rate, 'vat_code' => '21', 'source' => 'uren', 'period_start' => $day, 'period_end' => $day];
            }
        } else {
            foreach ($entries as $e) {
                $items[] = ['description' => datum($e['date']) . ': ' . trim((string) $e['description']), 'quantity' => round(TimeEntryModel::minutes($e) / 60, 2),
                    'unit' => 'uur', 'price' => $rate, 'vat_code' => '21', 'source' => 'uren', 'source_id' => $e['id'], 'period_start' => $e['date'], 'period_end' => $e['date']];
            }
        }
        $first = reset($entries)['date'];
        $last  = end($entries)['date'];
        $db    = db_connect();
        $db->transStart();
        $id = self::create($customerId, ['title' => 'Werkzaamheden ' . ($first === $last ? datum($first) : datum($first) . ' t/m ' . datum($last)), 'project_id' => $projectId], $items);
        model(TimeEntryModel::class)->whereIn('id', array_column($entries, 'id'))->set(['invoice_id' => $id])->update();
        $db->transComplete();

        return $id;
    }

    /**
     * Concept uit een offerte: volledig (alle regels) of een termijn (percentage van het totaal).
     */
    public static function fromQuote(int $quoteId, string $mode = 'volledig', float $percent = 100): int
    {
        $q = model(QuoteModel::class)->find($quoteId);
        if (! $q) {
            throw new RuntimeException('Offerte niet gevonden.');
        }
        $lines = model(QuoteLineModel::class)->where('quote_id', $quoteId)->orderBy('sort')->orderBy('id')->findAll();
        $items = [];
        if ($mode === 'termijn') {
            $percent = max(1, min(100, $percent));
            $sell    = Quotes::totals($lines)['sell'];
            $already = self::invoicedForQuote($quoteId);
            $items[] = ['description' => 'Termijn ' . rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',') . '% van offerte #' . $quoteId . ': ' . $q['title']
                . ($already > 0 ? "\n(eerder gefactureerd: " . euro($already) . ' van ' . euro($sell) . ')' : ''),
                'quantity' => 1, 'price' => round($sell * $percent / 100, 2), 'vat_code' => '21', 'source' => 'termijn', 'source_id' => $quoteId];
        } else {
            foreach ($lines as $l) {
                if ($l['type'] === 'text') {
                    $items[] = ['description' => $l['description'], 'quantity' => null, 'source' => 'offerte', 'source_id' => $l['id']];

                    continue;
                }
                $items[] = ['description' => $l['description'], 'quantity' => (float) $l['quantity'], 'unit' => $l['type'] === 'labor' ? 'uur' : null,
                    'price' => (float) $l['sell_price'], 'vat_code' => '21', 'cost_price' => $l['cost_price'], 'source' => 'offerte', 'source_id' => $l['id']];
            }
        }

        return self::create((int) $q['customer_id'], [
            'title'      => ($mode === 'termijn' ? 'Termijnfactuur: ' : '') . $q['title'],
            'project_id' => $q['project_id'] ?? null,
            'quote_id'   => $quoteId,
        ], $items);
    }

    /** Wat er al gefactureerd is op een offerte (definitief, excl. btw, creditnota's eraf) */
    public static function invoicedForQuote(int $quoteId): float
    {
        $r = db_connect()->table('invoices')->selectSum('total_excl', 't')->where('quote_id', $quoteId)->where('status !=', 'concept')->get()->getRowArray();

        return round((float) ($r['t'] ?? 0), 2);
    }

    /** Gefactureerd op een project (definitief, excl. btw) */
    public static function invoicedForProject(int $projectId): array
    {
        if (! self::ready()) {
            return ['rows' => [], 'total' => 0.0];
        }
        $rows = model(InvoiceModel::class)->where('project_id', $projectId)->orderBy('invoice_date', 'DESC')->orderBy('id', 'DESC')->findAll();
        $sum  = 0.0;
        foreach ($rows as $r) {
            if ($r['status'] !== 'concept') {
                $sum += (float) $r['total_excl'];
            }
        }

        return ['rows' => $rows, 'total' => round($sum, 2)];
    }

    /** Is de migratie voor facturen al gedraaid? */
    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= db_connect()->tableExists('invoices');
    }

    // ------------------------------------------------------------------ log

    public static function log(int $id, string $what): void
    {
        $inv = model(InvoiceModel::class)->select('log')->find($id);
        $log = json_decode((string) ($inv['log'] ?? ''), true) ?: [];
        $who = null;
        if (function_exists('auth') && auth()->loggedIn()) {
            $who = auth()->user()->username ?: auth()->user()->email;
        }
        $log[] = ['at' => date('Y-m-d H:i:s'), 'what' => $what, 'by' => $who];
        model(InvoiceModel::class)->update($id, ['log' => json_encode($log, JSON_UNESCAPED_UNICODE)]);
    }
}
