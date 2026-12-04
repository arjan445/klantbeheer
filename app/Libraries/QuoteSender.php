<?php

namespace App\Libraries;

use App\Controllers\Quotes;
use App\Models\CustomerModel;
use App\Models\QuoteLineModel;
use App\Models\QuoteModel;
use RuntimeException;
use Throwable;

/**
 * Offertes zelf versturen (zonder Moneybird): nummer, PDF in huisstijl, mail met een
 * persoonlijke link waar de klant de offerte bekijkt en online akkoord geeft of afwijst.
 */
class QuoteSender
{
    public const SETTINGS = [
        'quote.prefix'      => 'O',
        'quote.validDays'   => '30',
        'quote.mailSubject' => 'Offerte {nummer}: {omschrijving}',
        'quote.mailBody'    => "Beste {aanhef},\n\nHierbij ontvang je onze offerte {nummer} voor {omschrijving}, totaal {bedrag} incl. btw. De offerte is geldig tot en met {geldig}.\n\nVia de knop hieronder bekijk je de offerte en geef je direct akkoord. De PDF zit ook als bijlage bij deze mail.\n\nHeb je vragen, reageer dan gerust op deze mail.\n\nMet vriendelijke groet,\n{bedrijf}",
    ];

    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= db_connect()->fieldExists('token', 'quotes');
    }

    public static function setting(string $key): string
    {
        return (string) Setting::get($key, self::SETTINGS[$key] ?? '');
    }

    public static function lines(int $quoteId): array
    {
        return model(QuoteLineModel::class)->where('quote_id', $quoteId)->orderBy('sort')->orderBy('id')->findAll();
    }

    /** Volgend offertenummer, bijv. O2026-0001 */
    public static function nextNumber(string $year): string
    {
        $pre = self::setting('quote.prefix') . $year . '-';
        $max = 0;
        foreach (model(QuoteModel::class)->select('number')->like('number', $pre, 'after')->findAll() as $r) {
            $n = substr((string) $r['number'], strlen($pre));
            if (ctype_digit($n)) {
                $max = max($max, (int) $n);
            }
        }

        return $pre . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    public static function acceptUrl(array $q): ?string
    {
        return $q['token'] ? site_url('offerte-bekijken/' . $q['token']) : null;
    }

    /** Offerte → het formaat van de factuur-PDF */
    public static function asDocument(array $q): array
    {
        $items = [];
        foreach (self::lines((int) $q['id']) as $l) {
            if ($l['type'] === 'text') {
                $items[] = ['description' => $l['description'], 'quantity' => null, 'unit' => null, 'price' => null, 'vat_code' => '21', 'total_excl' => 0, 'period_start' => null, 'period_end' => null, 'source' => 'offerte'];

                continue;
            }
            $qty     = (float) $l['quantity'];
            $price   = round((float) $l['sell_price'], 2);
            $items[] = ['description' => Quotes::describeWithPlacements($l), 'quantity' => $qty, 'unit' => $l['type'] === 'labor' ? 'uur' : null, 'price' => $price,
                'vat_code' => '21', 'total_excl' => round($qty * $price, 2), 'period_start' => null, 'period_end' => null, 'source' => 'offerte'];
        }
        $days = max(1, (int) self::setting('quote.validDays'));
        $doc  = [
            'kind' => 'offerte', 'status' => $q['number'] ? 'verstuurd' : 'concept', 'number' => $q['number'], 'credit_of' => null,
            'invoice_date' => $q['quote_date'] ?: date('Y-m-d'), 'due_date' => $q['valid_until'] ?: date('Y-m-d', strtotime('+' . $days . ' days')), 'term_days' => $days,
            'title' => $q['title'], 'intro' => $q['intro'] ?? null, 'accept_url' => self::acceptUrl($q),
        ];

        return [$doc, $items];
    }

    public static function customer(array $q): array
    {
        $c = model(CustomerModel::class)->find($q['customer_id']) ?? [];

        return ['name' => $c['name'] ?? '', 'contact' => $c['contact_name'] ?? '', 'address' => $c['address'] ?? '', 'zipcode' => $c['zipcode'] ?? '', 'city' => $c['city'] ?? '',
            'email' => trim((string) (($c['email'] ?? '') ?: ($c['invoice_email'] ?? ''))), 'vat' => $c['vat_number'] ?? '', 'id' => $q['customer_id']];
    }

    public static function pdf(array $q): string
    {
        [$doc, $items] = self::asDocument($q);

        return InvoicePdf::render($doc, $items, self::customer($q), Invoices::company());
    }

    public static function fileName(array $q): string
    {
        return 'Offerte ' . ($q['number'] ?: 'concept ' . $q['id']) . '.pdf';
    }

    public static function fill(string $text, array $q): string
    {
        $co   = Invoices::company();
        $cust = self::customer($q);
        $sell = Quotes::totals(self::lines((int) $q['id']))['sell'];

        return strtr($text, [
            '{nummer}' => (string) $q['number'], '{omschrijving}' => (string) $q['title'], '{bedrag}' => euro($sell * 1.21), '{bedragexcl}' => euro($sell),
            '{geldig}' => $q['valid_until'] ? datum($q['valid_until']) : '', '{link}' => (string) self::acceptUrl($q),
            '{aanhef}' => trim((string) $cust['contact']) !== '' ? trim((string) $cust['contact']) : (string) $cust['name'], '{klant}' => (string) $cust['name'],
            '{bedrijf}' => $co['name'] !== '' ? $co['name'] : 'ons',
        ]);
    }

    /** Nummer, datum, geldigheid en link vastleggen (eenmalig; daarna blijven ze gelijk) */
    public static function prepare(int $id): array
    {
        $q = model(QuoteModel::class)->find($id);
        if (! $q || ($q['kind'] ?? 'offerte') === 'calculatie') {
            throw new RuntimeException('Een calculatie is intern; maak er eerst een offerte van.');
        }
        if (self::lines($id) === []) {
            throw new RuntimeException('De offerte heeft nog geen regels.');
        }
        $set = [];
        if (! $q['number']) {
            $set['number']     = self::nextNumber(date('Y'));
            $set['quote_date'] = date('Y-m-d');
        }
        if (! $q['valid_until'] || ($q['valid_until'] < date('Y-m-d') && ! in_array($q['status'], ['geaccepteerd', 'afgewezen'], true))) {
            $set['valid_until'] = date('Y-m-d', strtotime('+' . max(1, (int) self::setting('quote.validDays')) . ' days'));
        }
        if (! $q['token']) {
            $set['token'] = bin2hex(random_bytes(20));
        }
        if ($set) {
            model(QuoteModel::class)->update($id, $set);
        }

        return model(QuoteModel::class)->find($id);
    }

    public static function send(int $id, array $to, string $subject, string $body): void
    {
        $q  = self::prepare($id);
        $to = array_values(array_filter($to, static fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
        if ($to === []) {
            throw new RuntimeException('Geen geldig e-mailadres.');
        }
        $pdf = self::pdf($q);
        $dir = 'quotes/' . substr((string) $q['quote_date'], 0, 4);
        if (! is_dir(WRITEPATH . $dir)) {
            mkdir(WRITEPATH . $dir, 0o775, true);
        }
        $rel = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $q['number']) . '-' . date('YmdHis') . '.pdf';
        file_put_contents(WRITEPATH . $rel, $pdf);
        $co   = Invoices::company();
        $html = view('emails/quote', ['body' => $body, 'quote' => $q, 'company' => $co, 'url' => self::acceptUrl($q), 'total' => Quotes::totals(self::lines($id))['sell'] * 1.21]);
        Mailer::send($to, $subject, $html, [
            'text' => $body . "\n\nOfferte bekijken en akkoord geven: " . self::acceptUrl($q), 'replyTo' => $co['email'] ?: null,
            'attachments' => [['content' => $pdf, 'name' => self::fileName($q), 'type' => 'application/pdf']],
        ]);
        model(QuoteModel::class)->update($id, [
            'sent_at' => date('Y-m-d H:i:s'), 'sent_to' => mb_substr(implode(', ', $to), 0, 255), 'pdf_path' => $rel,
            'status'  => in_array($q['status'], ['geaccepteerd', 'afgewezen'], true) ? $q['status'] : 'verstuurd',
        ]);
        self::log($id, 'Verstuurd naar ' . implode(', ', $to));
    }

    /**
     * Antwoord van de klant via de link: akkoord of afgewezen.
     */
    public static function answer(string $token, bool $accept, string $name, string $note, string $ip): array
    {
        $q = self::byToken($token);
        if (! $q) {
            throw new RuntimeException('Deze offerte is niet gevonden.');
        }
        if (in_array($q['status'], ['geaccepteerd', 'afgewezen'], true)) {
            throw new RuntimeException('Op deze offerte is al gereageerd.');
        }
        if ($accept && $q['valid_until'] && $q['valid_until'] < date('Y-m-d')) {
            throw new RuntimeException('Deze offerte is verlopen. Neem contact met ons op voor een nieuwe.');
        }
        $name = trim($name);
        if ($accept && mb_strlen($name) < 2) {
            throw new RuntimeException('Vul je naam in.');
        }
        model(QuoteModel::class)->update($q['id'], [
            'status' => $accept ? 'geaccepteerd' : 'afgewezen', 'answered_at' => date('Y-m-d H:i:s'), 'answered_by' => mb_substr($name, 0, 255) ?: null,
            'answer_ip' => mb_substr($ip, 0, 45), 'answer_note' => trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null,
        ]);
        self::log((int) $q['id'], ($accept ? 'Online akkoord gegeven' : 'Online afgewezen') . ($name !== '' ? ' door ' . $name : '') . ' (IP ' . $ip . ')' . (trim($note) !== '' ? ': ' . trim($note) : ''));
        // Melding naar ons
        $co = Invoices::company();
        $q  = model(QuoteModel::class)->find($q['id']);
        if ($co['email'] !== '') {
            try {
                $c    = self::customer($q);
                $text = ($accept ? 'Akkoord' : 'Afgewezen') . ': offerte ' . $q['number'] . ' (' . $q['title'] . ') van ' . $c['name'] . ($name !== '' ? ', door ' . $name : '') . '.'
                    . (trim($note) !== '' ? "\n\nOpmerking: " . trim($note) : '') . "\n\n" . site_url('offertes/' . $q['id']);
                Mailer::send([$co['email']], ($accept ? '✔ Offerte geaccepteerd: ' : 'Offerte afgewezen: ') . $q['number'] . ' ' . $c['name'], nl2br(esc($text)), ['text' => $text]);
            } catch (Throwable $e) {
                log_message('error', 'Melding offerte-antwoord mislukt: ' . $e->getMessage());
            }
        }

        return $q;
    }

    public static function byToken(string $token): ?array
    {
        if (! preg_match('/^[a-f0-9]{40}$/', $token) || ! self::ready()) {
            return null;
        }

        return model(QuoteModel::class)->where('token', $token)->first();
    }

    public static function log(int $id, string $what): void
    {
        $q   = model(QuoteModel::class)->select('log')->find($id);
        $log = json_decode((string) ($q['log'] ?? ''), true) ?: [];
        $who = function_exists('auth') && auth()->loggedIn() ? (auth()->user()->username ?: auth()->user()->email) : null;
        $log[] = ['at' => date('Y-m-d H:i:s'), 'what' => $what, 'by' => $who];
        model(QuoteModel::class)->update($id, ['log' => json_encode($log, JSON_UNESCAPED_UNICODE)]);
    }
}
