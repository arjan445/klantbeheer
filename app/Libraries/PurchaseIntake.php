<?php

namespace App\Libraries;

use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use App\Models\PurchaseSupplierModel;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * Binnenkomst van eigen inkoopdocumenten: uploaden/foto, doorgestuurde mail (Office 365)
 * en e-facturen (UBL). Herkenning met AI of exact uit UBL, daarna controleren en boeken.
 *
 * review: nieuw (nog niet herkend) → herkend (controleren) → geboekt.
 */
class PurchaseIntake
{
    public const TYPES = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'application/xml' => 'xml', 'text/xml' => 'xml',
    ];

    // ------------------------------------------------------------------ bestanden

    /**
     * Bestand opslaan en een nieuw document maken (of het bestaande teruggeven als het al binnen is).
     *
     * @return array{id:int, new:bool}
     */
    public static function addFile(string $content, string $name, ?string $mime = null, string $source = 'upload', array $extra = []): array
    {
        $mime = self::mime($content, $name, $mime);
        if (! isset(self::TYPES[$mime])) {
            throw new RuntimeException($name . ': dit bestandstype wordt niet ondersteund (PDF, JPG, PNG of UBL-XML).');
        }
        $hash = hash('sha256', $content);
        if ($dup = model(PurchaseDocModel::class)->where('file_hash', $hash)->first()) {
            return ['id' => (int) $dup['id'], 'new' => false];
        }

        // UBL: meteen exact inlezen
        if (self::TYPES[$mime] === 'xml') {
            $ubl = self::parseUbl($content);
            if ($ubl === null) {
                throw new RuntimeException($name . ': geen UBL-factuur.');
            }
            $pdf  = $ubl['_pdf'] ?? null;
            $path = $pdf !== null ? self::store($pdf, 'pdf') : self::store($content, 'xml');
            $id   = (int) model(PurchaseDocModel::class)->insert([
                'source' => $source === 'upload' ? 'ubl' : $source, 'kind' => 'invoice', 'review' => 'nieuw', 'currency' => 'EUR',
                'file_path' => $path, 'file_name' => $pdf !== null ? preg_replace('/\.xml$/i', '.pdf', $name) : $name,
                'file_mime' => $pdf !== null ? 'application/pdf' : 'application/xml', 'file_hash' => $hash,
            ] + $extra);
            self::apply($id, $ubl, 'ubl');

            return ['id' => $id, 'new' => true];
        }

        $id = (int) model(PurchaseDocModel::class)->insert([
            'source' => $source, 'kind' => 'invoice', 'review' => 'nieuw', 'currency' => 'EUR',
            'file_path' => self::store($content, self::TYPES[$mime]), 'file_name' => mb_substr($name, 0, 255), 'file_mime' => $mime, 'file_hash' => $hash,
        ] + $extra);

        return ['id' => $id, 'new' => true];
    }

    private static function mime(string $content, string $name, ?string $given): string
    {
        $m = function_exists('finfo_buffer') ? (string) finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $content) : '';
        if ($m === '' || $m === 'application/octet-stream' || $m === 'text/plain') {
            $m = (string) $given;
        }
        if (str_ends_with(strtolower($name), '.xml') || $m === 'text/xml') {
            return 'application/xml';
        }

        return $m;
    }

    /** writable/purchases/JJJJ/MM/<willekeurig>.<ext>; pad relatief aan WRITEPATH */
    private static function store(string $content, string $ext): string
    {
        $dir = 'purchases/' . date('Y/m');
        if (! is_dir(WRITEPATH . $dir)) {
            mkdir(WRITEPATH . $dir, 0o775, true);
        }
        $rel = $dir . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
        file_put_contents(WRITEPATH . $rel, $content);

        return $rel;
    }

    public static function file(array $doc): ?string
    {
        $p = (string) $doc['file_path'];

        return $p !== '' && ! str_contains($p, '..') && is_file(WRITEPATH . $p) ? (string) file_get_contents(WRITEPATH . $p) : null;
    }

    // ------------------------------------------------------------------ herkennen

    /** Herkennen met AI (of UBL is al herkend); zet review op herkend */
    public static function recognize(int $id): array
    {
        $doc = model(PurchaseDocModel::class)->find($id);
        if (! $doc || $doc['review'] === 'geboekt' || $doc['review'] === null) {
            throw new RuntimeException('Dit document kan niet (meer) herkend worden.');
        }
        $content = self::file($doc);
        if ($content === null) {
            throw new RuntimeException('Het bestand is niet gevonden.');
        }
        if ($doc['file_mime'] === 'application/xml') {
            $ubl = self::parseUbl($content);
            if ($ubl) {
                self::apply($id, $ubl, 'ubl');
            }

            return model(PurchaseDocModel::class)->find($id);
        }
        try {
            $data = ClaudeAi::extractInvoice($content, (string) $doc['file_mime'], self::context());
        } catch (Throwable $e) {
            model(PurchaseDocModel::class)->update($id, ['ai_error' => mb_substr($e->getMessage(), 0, 500), 'ai_at' => date('Y-m-d H:i:s')]);

            throw $e;
        }
        self::apply($id, $data, 'ai');

        return model(PurchaseDocModel::class)->find($id);
    }

    /** Extra uitleg voor de AI: rekeningschema en wat we van leveranciers weten */
    private static function context(): string
    {
        $t = "Grootboekrekeningen (kies per regel de best passende ledger_code):\n";
        foreach (Ledgers::forPurchases() as $l) {
            $t .= '- ' . $l['code'] . ' ' . $l['name'] . ($l['kind'] === 'materiaal' ? ' (materiaal dat bij een klant geïnstalleerd/doorverkocht wordt)' : ($l['kind'] === 'kleinmateriaal' ? ' (verbruiksmateriaal: schroeven, pluggen, tie-wraps, tape)' : '')) . "\n";
        }
        $sup = model(PurchaseSupplierModel::class)->where('ledger_code IS NOT NULL', null, false)->orderBy('doc_count', 'DESC')->findAll(60);
        if ($sup) {
            $t .= "\nZo boeken we bekende leveranciers meestal:\n";
            foreach ($sup as $s) {
                $t .= '- ' . $s['name'] . ': ' . $s['ledger_code'] . "\n";
            }
        }

        return $t;
    }

    /**
     * Herkende gegevens (AI-schema of UBL) in het document zetten. Regels worden vervangen.
     */
    public static function apply(int $id, array $d, string $how): void
    {
        $doc = model(PurchaseDocModel::class)->find($id);
        if (! $doc || $doc['review'] === 'geboekt') {
            return;
        }
        $credit = ($d['document_type'] ?? '') === 'creditnota';
        $sign   = $credit ? -1 : 1;
        $amt    = static fn ($v) => is_numeric($v) ? round((float) $v, 2) : null;
        $date   = static fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $sup    = is_array($d['supplier'] ?? null) ? $d['supplier'] : [];
        $vat    = self::normVat($sup['vat'] ?? null);
        $iban   = self::normIban($sup['iban'] ?? null);
        $name   = trim((string) ($sup['name'] ?? '')) ?: null;
        $known  = self::findSupplier($vat, $iban, $name);

        $incl = $amt($d['total_incl'] ?? null);
        $excl = $amt($d['total_excl'] ?? null);
        $tvat = $amt($d['total_vat'] ?? null);
        $lines = [];
        foreach ((array) ($d['lines'] ?? []) as $l) {
            if (! is_array($l)) {
                continue;
            }
            $code = trim((string) ($l['ledger_code'] ?? ''));
            if ($code === '' || ! isset(Ledgers::all()[$code])) {
                $code = $known['ledger_code'] ?? '';
            }
            $tot = $amt($l['total_excl'] ?? null);
            if ($tot === null && is_numeric($l['quantity'] ?? null) && is_numeric($l['unit_price'] ?? null)) {
                $tot = round((float) $l['quantity'] * (float) $l['unit_price'], 2);
            }
            $lines[] = [
                'description' => mb_substr(trim((string) ($l['description'] ?? '')), 0, 500) ?: null,
                'quantity'    => is_numeric($l['quantity'] ?? null) ? (float) $l['quantity'] : null,
                'price'       => $amt($l['unit_price'] ?? null),
                'total_excl'  => $tot === null ? 0 : $sign * abs($tot),
                'vat_code'    => in_array((string) ($l['vat_rate'] ?? ''), ['21', '9', '0', 'verlegd', 'vrij'], true) ? (string) $l['vat_rate'] : null,
                'ledger_id'   => $code !== '' && isset(Ledgers::all()[$code]) ? Ledgers::id($code) : null,
                'ledger_name' => $code !== '' && isset(Ledgers::all()[$code]) ? Ledgers::label($code) : null,
            ];
        }
        if ($excl === null && $lines) {
            $excl = round(array_sum(array_map(static fn ($l) => abs((float) $l['total_excl']), $lines)), 2);
        }
        if ($tvat === null && $incl !== null && $excl !== null) {
            $tvat = round($incl - $excl, 2);
        }
        if ($incl === null && $excl !== null && $tvat !== null) {
            $incl = round($excl + $tvat, 2);
        }
        if ($lines === [] && $excl !== null) {
            $lines[] = ['description' => 'Totaal', 'quantity' => 1, 'price' => $excl, 'total_excl' => $sign * $excl, 'vat_code' => null,
                'ledger_id' => isset($known['ledger_code']) ? Ledgers::id($known['ledger_code']) : null, 'ledger_name' => isset($known['ledger_code']) ? Ledgers::label($known['ledger_code']) : null];
        }
        $paid = ! empty($d['paid']) && $incl !== null;

        $set = [
            'kind'          => ($d['document_type'] ?? '') === 'bon' ? 'receipt' : 'invoice',
            'supplier_name' => $name !== null ? mb_substr($known['name'] ?? $name, 0, 255) : $doc['supplier_name'],
            'supplier_id'   => $known['id'] ?? null,
            'supplier_vat'  => $vat ?? ($known['vat'] ?? null),
            'supplier_iban' => $iban ?? ($known['iban'] ?? null),
            'supplier_kvk'  => trim((string) ($sup['kvk'] ?? '')) ?: ($known['kvk'] ?? null),
            'reference'     => trim((string) ($d['number'] ?? '')) !== '' ? mb_substr(trim((string) $d['number']), 0, 255) : null,
            'date'          => $date($d['date'] ?? null),
            'due_date'      => $date($d['due_date'] ?? null),
            'currency'      => strtoupper(substr((string) ($d['currency'] ?? 'EUR'), 0, 3)) ?: 'EUR',
            'total_excl'    => $excl === null ? null : $sign * abs($excl),
            'total_vat'     => $tvat === null ? null : $sign * abs($tvat),
            'total_incl'    => $incl === null ? null : $sign * abs($incl),
            'ai_json'       => json_encode(array_diff_key($d, ['_pdf' => 1]) + ['_how' => $how], JSON_UNESCAPED_UNICODE),
            'ai_error'      => null,
            'ai_at'         => date('Y-m-d H:i:s'),
            'review'        => 'herkend',
            'notes'         => trim((string) ($d['remarks'] ?? '')) ?: $doc['notes'],
        ];
        if ($paid && ! $doc['paid_at']) {
            $set += ['paid_at' => $set['date'] ?? date('Y-m-d'), 'paid_total' => $set['total_incl'], 'paid_method' => 'kaart'];
        }
        $db = db_connect();
        $db->transStart();
        model(PurchaseDocModel::class)->update($id, $set);
        model(PurchaseDocLineModel::class)->where('doc_id', $id)->delete();
        foreach ($lines as $i => $l) {
            model(PurchaseDocLineModel::class)->insert($l + ['doc_id' => $id, 'external_id' => (string) ($i + 1)]);
        }
        $db->transComplete();
    }

    // ------------------------------------------------------------------ UBL

    /**
     * UBL 2.x Invoice of CreditNote inlezen (Peppol/SI-UBL) naar hetzelfde formaat als de AI.
     * Een ingesloten PDF komt mee als _pdf.
     */
    public static function parseUbl(string $xml): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $x    = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($x === false || ! in_array($x->getName(), ['Invoice', 'CreditNote'], true)) {
            return null;
        }
        $x->registerXPathNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $x->registerXPathNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $one = static function (SimpleXMLElement $n, string $path): ?string {
            $n->registerXPathNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $n->registerXPathNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $r = $n->xpath($path);

            return $r && trim((string) $r[0]) !== '' ? trim((string) $r[0]) : null;
        };
        $credit = $x->getName() === 'CreditNote';
        $sp     = 'cac:AccountingSupplierParty/cac:Party/';
        $lines  = [];
        foreach ($x->xpath($credit ? 'cac:CreditNoteLine' : 'cac:InvoiceLine') ?: [] as $l) {
            $pct = $one($l, 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent');
            $cat = $one($l, 'cac:Item/cac:ClassifiedTaxCategory/cbc:ID');
            $lines[] = [
                'description' => trim(($one($l, 'cac:Item/cbc:Name') ?? '') . ' ' . ($one($l, 'cac:Item/cac:SellersItemIdentification/cbc:ID') ? '(' . $one($l, 'cac:Item/cac:SellersItemIdentification/cbc:ID') . ')' : '')) ?: $one($l, 'cac:Item/cbc:Description'),
                'quantity'    => (float) ($one($l, $credit ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity') ?? 1),
                'unit_price'  => (float) ($one($l, 'cac:Price/cbc:PriceAmount') ?? 0),
                'total_excl'  => (float) ($one($l, 'cbc:LineExtensionAmount') ?? 0),
                'vat_rate'    => $cat === 'AE' ? 'verlegd' : ($cat === 'E' ? 'vrij' : ($pct !== null ? (string) (int) round((float) $pct) : '21')),
            ];
        }
        $pdf = null;
        foreach ($x->xpath('cac:AdditionalDocumentReference/cac:Attachment/cbc:EmbeddedDocumentBinaryObject') ?: [] as $b) {
            if (str_contains((string) $b['mimeCode'], 'pdf')) {
                $pdf = base64_decode(preg_replace('/\s+/', '', (string) $b), true) ?: null;
                break;
            }
        }

        return [
            'document_type' => $credit ? 'creditnota' : 'factuur',
            'supplier'      => [
                'name' => $one($x, $sp . 'cac:PartyName/cbc:Name') ?? $one($x, $sp . 'cac:PartyLegalEntity/cbc:RegistrationName') ?? 'Onbekend',
                'vat'  => $one($x, $sp . 'cac:PartyTaxScheme/cbc:CompanyID'),
                'kvk'  => $one($x, $sp . 'cac:PartyLegalEntity/cbc:CompanyID'),
                'iban' => $one($x, 'cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID'),
            ],
            'number'     => $one($x, 'cbc:ID'),
            'date'       => $one($x, 'cbc:IssueDate'),
            'due_date'   => $one($x, 'cbc:DueDate') ?? $one($x, 'cac:PaymentMeans/cbc:PaymentDueDate'),
            'currency'   => $one($x, 'cbc:DocumentCurrencyCode') ?? 'EUR',
            'total_excl' => (float) ($one($x, 'cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount') ?? 0),
            'total_vat'  => (float) ($one($x, 'cac:TaxTotal/cbc:TaxAmount') ?? 0),
            'total_incl' => (float) ($one($x, 'cac:LegalMonetaryTotal/cbc:PayableAmount') ?? $one($x, 'cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount') ?? 0),
            'lines'      => $lines,
            '_pdf'       => $pdf,
        ];
    }

    // ------------------------------------------------------------------ boeken en leren

    /**
     * Gecontroleerd document boeken. Geeft waarschuwingen terug (bijv. materiaal zonder project).
     *
     * @return list<string>
     */
    public static function book(int $id): array
    {
        $doc = model(PurchaseDocModel::class)->find($id);
        if (! $doc || $doc['review'] === null) {
            throw new RuntimeException('Dit document komt uit Moneybird en wordt daar geboekt.');
        }
        $lines = model(PurchaseDocLineModel::class)->where('doc_id', $id)->findAll();
        $miss  = [];
        foreach (['supplier_name' => 'leverancier', 'date' => 'datum', 'total_incl' => 'totaal'] as $f => $l) {
            if ($doc[$f] === null || $doc[$f] === '') {
                $miss[] = $l;
            }
        }
        if ($lines === []) {
            $miss[] = 'regels';
        }
        if (array_filter($lines, static fn ($l) => ! $l['ledger_id'])) {
            $miss[] = 'grootboek op elke regel';
        }
        if ($miss) {
            throw new RuntimeException('Nog niet compleet: ' . implode(', ', $miss) . '.');
        }
        $warn = [];
        $sum  = round(array_sum(array_column($lines, 'total_excl')), 2);
        if ($doc['total_excl'] !== null && abs($sum - (float) $doc['total_excl']) > 0.02) {
            $warn[] = 'De regels (' . euro($sum) . ') tellen niet op tot het totaal excl. btw (' . euro($doc['total_excl']) . ').';
        }
        $mat = array_filter($lines, static fn ($l) => Purchases::kindOf($l['ledger_id'], $l['ledger_name']) === 'materiaal' && ! $l['project_id'] && ($l['project_set_by'] ?? null) !== 'verdeeld');
        if ($mat) {
            $warn[] = count($mat) . ' materiaalregel' . (count($mat) === 1 ? '' : 's') . ' nog zonder project; die staat bij Inkoop › Materiaal koppelen.';
        }
        model(PurchaseDocModel::class)->update($id, ['review' => 'geboekt', 'booked_at' => date('Y-m-d H:i:s'), 'booked_by' => function_exists('auth') && auth()->loggedIn() ? auth()->id() : null]);
        self::learn($doc, $lines);

        return $warn;
    }

    /** Leverancier onthouden: btw-nummer, IBAN en het grootboek dat het meest gebruikt wordt */
    private static function learn(array $doc, array $lines): void
    {
        $byLedger = [];
        foreach ($lines as $l) {
            if ($code = Ledgers::codeOf($l['ledger_id'])) {
                $byLedger[$code] = ($byLedger[$code] ?? 0) + abs((float) $l['total_excl']);
            }
        }
        arsort($byLedger);
        $code = array_key_first($byLedger);
        $s    = self::findSupplier($doc['supplier_vat'], $doc['supplier_iban'], $doc['supplier_name']);
        $data = array_filter([
            'name' => $doc['supplier_name'], 'vat' => $doc['supplier_vat'], 'iban' => $doc['supplier_iban'], 'kvk' => $doc['supplier_kvk'], 'ledger_code' => $code,
        ], static fn ($v) => $v !== null && $v !== '');
        if ($s) {
            model(PurchaseSupplierModel::class)->update($s['id'], $data + ['doc_count' => (int) $s['doc_count'] + 1]);
            $sid = (int) $s['id'];
        } else {
            $sid = (int) model(PurchaseSupplierModel::class)->insert($data + ['doc_count' => 1]);
        }
        model(PurchaseDocModel::class)->update($doc['id'], ['supplier_id' => $sid]);
    }

    public static function findSupplier(?string $vat, ?string $iban, ?string $name): ?array
    {
        $m = model(PurchaseSupplierModel::class);
        if ($vat && ($s = $m->where('vat', self::normVat($vat))->first())) {
            return $s;
        }
        if ($iban && ($s = $m->where('iban', self::normIban($iban))->first())) {
            return $s;
        }
        if ($name) {
            $n = self::normName($name);
            foreach ($m->findAll() as $s) {
                if (self::normName($s['name']) === $n) {
                    return $s;
                }
            }
        }

        return null;
    }

    public static function normVat(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));

        return $v !== '' ? $v : null;
    }

    public static function normIban(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));

        return strlen($v) >= 15 ? $v : null;
    }

    public static function normName(string $v): string
    {
        $v = mb_strtolower($v);
        $v = preg_replace('/\b(b\.?v\.?|v\.?o\.?f\.?|n\.?v\.?|gmbh|ltd|inc|holding)\b/u', '', $v);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $v));
    }

    /** Ander document met dezelfde leverancier en hetzelfde nummer (ook uit Moneybird) */
    public static function duplicateOf(array $doc): ?array
    {
        if (! $doc['reference'] || ! $doc['supplier_name']) {
            return null;
        }
        foreach (model(PurchaseDocModel::class)->where('id !=', $doc['id'])->where('reference', $doc['reference'])->findAll() as $o) {
            if (self::normName((string) $o['supplier_name']) === self::normName((string) $doc['supplier_name'])) {
                return $o;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ mail (Office 365)

    /**
     * Ongelezen mail in de inkoop-mailbox ophalen: bijlagen (PDF, foto, UBL) worden documenten,
     * de mail wordt als gelezen gemarkeerd.
     *
     * @return array{mails:int, docs:int, skipped:int}
     */
    public static function fetchMail(): array
    {
        $box = trim((string) Setting::get('purchase.mailbox', ''));
        if ($box === '') {
            return ['mails' => 0, 'docs' => 0, 'skipped' => 0];
        }
        $base  = rtrim((string) env('graph.baseURL', 'https://graph.microsoft.com'), '/') . '/v1.0/users/' . rawurlencode($box);
        $token = Mailer::graphToken(Mailer::settings());
        $http  = \Config\Services::curlrequest([], null, null, false);
        $get   = static function (string $url) use ($http, $token) {
            $r = $http->get($url, ['headers' => ['Authorization' => 'Bearer ' . $token], 'http_errors' => false, 'timeout' => 30]);
            $d = json_decode((string) $r->getBody(), true);
            if ($r->getStatusCode() >= 300) {
                $msg = (string) ($d['error']['message'] ?? 'HTTP ' . $r->getStatusCode());
                throw new RuntimeException('Office 365 (inkoopmailbox): ' . $msg . ($r->getStatusCode() === 403 ? ' (geef de app het recht Mail.ReadWrite (Toepassing) met beheerderstoestemming)' : ''));
            }

            return $d;
        };
        $out  = ['mails' => 0, 'docs' => 0, 'skipped' => 0];
        $list = $get($base . '/mailFolders/inbox/messages?' . http_build_query(['$filter' => 'isRead eq false', '$top' => 25, '$select' => 'id,subject,from,receivedDateTime,hasAttachments']));
        foreach ($list['value'] ?? [] as $m) {
            $out['mails']++;
            $from  = (string) ($m['from']['emailAddress']['address'] ?? '');
            $extra = ['mail_from' => mb_substr($from, 0, 255), 'mail_subject' => mb_substr((string) ($m['subject'] ?? ''), 0, 255)];
            $files = [];
            if (! empty($m['hasAttachments'])) {
                foreach ($get($base . '/messages/' . rawurlencode($m['id']) . '/attachments')['value'] ?? [] as $a) {
                    if (($a['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment' || ! empty($a['isInline'])) {
                        continue;
                    }
                    $content = base64_decode((string) ($a['contentBytes'] ?? ''), true);
                    $name    = (string) ($a['name'] ?? 'bijlage');
                    if ($content === false || $content === '') {
                        continue;
                    }
                    $isImg = str_starts_with((string) ($a['contentType'] ?? ''), 'image/');
                    if ($isImg && strlen($content) < 20000) {
                        continue; // logo's en handtekeningen
                    }
                    $files[] = [$content, $name, (string) ($a['contentType'] ?? '')];
                }
            }
            // UBL eerst (de PDF ernaast is dan dezelfde factuur)
            usort($files, static fn ($a, $b) => (int) str_ends_with(strtolower($b[1]), '.xml') <=> (int) str_ends_with(strtolower($a[1]), '.xml'));
            $hadUbl = false;
            foreach ($files as [$content, $name, $type]) {
                $isXml = str_ends_with(strtolower($name), '.xml');
                if (! $isXml && $hadUbl && str_ends_with(strtolower($name), '.pdf')) {
                    continue;
                }
                try {
                    $r = self::addFile($content, $name, $type, 'mail', $extra);
                    $out['docs'] += $r['new'] ? 1 : 0;
                    $hadUbl = $hadUbl || $isXml;
                } catch (Throwable $e) {
                    $out['skipped']++;
                }
            }
            $http->patch($base . '/messages/' . rawurlencode($m['id']), [
                'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], 'body' => '{"isRead":true}', 'http_errors' => false, 'timeout' => 20,
            ]);
        }

        return $out;
    }

    /** Nog niet herkende documenten herkennen (geplande taak) */
    public static function recognizePending(int $limit = 10): array
    {
        $ok = $fail = 0;
        if (! ClaudeAi::configured()) {
            return ['ok' => 0, 'fail' => 0];
        }
        foreach (model(PurchaseDocModel::class)->where('review', 'nieuw')->groupStart()->where('ai_at', null)->orWhere('ai_at <', date('Y-m-d H:i:s', strtotime('-1 hour')))->groupEnd()->findAll($limit) as $d) {
            try {
                self::recognize((int) $d['id']);
                $ok++;
            } catch (Throwable $e) {
                $fail++;
            }
        }

        return ['ok' => $ok, 'fail' => $fail];
    }
}
