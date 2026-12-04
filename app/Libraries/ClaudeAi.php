<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Herkenning van inkoopfacturen en bonnetjes met de Claude API (Anthropic).
 * De PDF of foto gaat mee als document/afbeelding; het antwoord komt gestructureerd
 * terug via een verplicht "tool"-schema, zodat we geen vrije tekst hoeven te ontleden.
 */
class ClaudeAi
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    public static function configured(): bool
    {
        return Network::secret('ai.apiKey') !== '';
    }

    public static function model(): string
    {
        return (string) Setting::get('ai.model', self::DEFAULT_MODEL) ?: self::DEFAULT_MODEL;
    }

    /**
     * Gegevens uit een inkoopfactuur/bon halen.
     *
     * @param string $content  bestand (PDF of afbeelding)
     * @param string $mime
     * @param string $context  extra tekst voor de prompt (grootboeken, bekende leveranciers)
     *
     * @return array het ingevulde schema
     */
    public static function extractInvoice(string $content, string $mime, string $context = ''): array
    {
        $key = Network::secret('ai.apiKey');
        if ($key === '') {
            throw new RuntimeException('Geen Claude API-sleutel ingesteld (Inkoop › Instellingen).');
        }
        $block = self::fileBlock($content, $mime);
        $body  = [
            'model'       => self::model(),
            'max_tokens'  => 4096,
            'system'      => 'Je leest Nederlandse en buitenlandse inkoopfacturen, creditnota\'s en kassabonnen voor de boekhouding van een klein installatiebedrijf (netwerk, camera\'s, alarm). '
                . 'Neem bedragen exact over zoals ze op het document staan; reken niets zelf uit wat er niet staat, behalve als een totaal ontbreekt. Datums als JJJJ-MM-DD. '
                . 'Bedragen als getal met punt als decimaalteken, positief, ook bij een creditnota (die geef je aan met document_type). Vul alleen in wat je kunt lezen; laat de rest leeg.',
            'tools'       => [['name' => 'inkoopdocument', 'description' => 'Sla de gegevens van het inkoopdocument op.', 'input_schema' => self::schema()]],
            'tool_choice' => ['type' => 'tool', 'name' => 'inkoopdocument'],
            'messages'    => [['role' => 'user', 'content' => [
                $block,
                ['type' => 'text', 'text' => "Lees dit document uit.\n\n" . $context],
            ]]],
        ];
        $base = rtrim((string) env('claude.apiURL', 'https://api.anthropic.com'), '/');
        $res  = \Config\Services::curlrequest([], null, null, false)->post($base . '/v1/messages', [
            'headers'     => ['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'],
            'body'        => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'http_errors' => false,
            'timeout'     => 120,
        ]);
        $data = json_decode((string) $res->getBody(), true);
        if ($res->getStatusCode() >= 300) {
            $msg = (string) ($data['error']['message'] ?? ('HTTP ' . $res->getStatusCode()));
            throw new RuntimeException('Claude API: ' . $msg . match ($res->getStatusCode()) {
                401 => ' (API-sleutel klopt niet)',
                429, 529 => ' (even te druk, het wordt later opnieuw geprobeerd)',
                default => '',
            });
        }
        foreach ($data['content'] ?? [] as $c) {
            if (($c['type'] ?? '') === 'tool_use' && is_array($c['input'] ?? null)) {
                return $c['input'];
            }
        }

        throw new RuntimeException('Claude gaf geen gestructureerd antwoord.');
    }

    /** PDF als document, foto als (zo nodig verkleinde) afbeelding */
    private static function fileBlock(string $content, string $mime): array
    {
        if ($mime === 'application/pdf') {
            if (strlen($content) > 30 * 1024 * 1024) {
                throw new RuntimeException('PDF is te groot voor herkenning (max. 30 MB).');
            }

            return ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($content)]];
        }
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new RuntimeException('Dit bestandstype kan niet herkend worden (' . $mime . '). Upload een PDF, JPG of PNG.');
        }
        [$content, $mime] = self::shrink($content, $mime);

        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($content)]];
    }

    /** Grote telefoonfoto's verkleinen (lange zijde max. 2400 px, onder 4,5 MB) */
    private static function shrink(string $content, string $mime): array
    {
        $info = @getimagesizefromstring($content);
        if (! $info || ! function_exists('imagecreatefromstring')) {
            return [$content, $mime];
        }
        $long = max($info[0], $info[1]);
        if ($long <= 2400 && strlen($content) < 4.5 * 1024 * 1024) {
            return [$content, $mime];
        }
        $src = @imagecreatefromstring($content);
        if (! $src) {
            return [$content, $mime];
        }
        $f   = min(1, 2400 / $long);
        $dst = imagescale($src, max(1, (int) round($info[0] * $f)), max(1, (int) round($info[1] * $f)));
        ob_start();
        imagejpeg($dst ?: $src, null, 85);

        return [(string) ob_get_clean(), 'image/jpeg'];
    }

    private static function schema(): array
    {
        $num = static fn (string $d) => ['type' => 'number', 'description' => $d];
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];

        return [
            'type'       => 'object',
            'properties' => [
                'document_type'  => ['type' => 'string', 'enum' => ['factuur', 'creditnota', 'bon'], 'description' => 'factuur, creditnota, of bon (kassabon/pinbon)'],
                'supplier'       => ['type' => 'object', 'properties' => [
                    'name' => $str('Naam van de leverancier/winkel'),
                    'vat'  => $str('Btw-nummer leverancier, bijv. NL123456789B01'),
                    'kvk'  => $str('KvK-nummer'),
                    'iban' => $str('IBAN van de leverancier (waar betaald moet worden)'),
                ], 'required' => ['name']],
                'number'         => $str('Factuurnummer of bonnummer'),
                'date'           => $str('Factuurdatum JJJJ-MM-DD'),
                'due_date'       => $str('Vervaldatum JJJJ-MM-DD, als die er staat'),
                'currency'       => $str('Valuta, bijv. EUR'),
                'total_excl'     => $num('Totaal exclusief btw'),
                'total_vat'      => $num('Totaal btw'),
                'total_incl'     => $num('Totaal inclusief btw (te betalen)'),
                'paid'           => ['type' => 'boolean', 'description' => 'Al betaald (bijv. pinbon, "voldaan", "betaald met iDEAL")'],
                'lines'          => ['type' => 'array', 'description' => 'De regels van het document. Bij een bon zonder duidelijke regels: één regel met het totaal.', 'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'description' => $str('Omschrijving, inclusief typenummer/artikelnummer'),
                        'quantity'    => $num('Aantal'),
                        'unit_price'  => $num('Prijs per stuk excl. btw'),
                        'total_excl'  => $num('Regeltotaal excl. btw'),
                        'vat_rate'    => ['type' => 'string', 'enum' => ['21', '9', '0', 'verlegd', 'vrij'], 'description' => 'Btw-tarief van de regel'],
                        'ledger_code' => $str('Best passende grootboekcode uit de lijst'),
                    ],
                    'required'   => ['description', 'total_excl'],
                ]],
                'remarks'        => $str('Opvallend of onzeker (kort), bijv. "totaal onleesbaar"'),
            ],
            'required'   => ['document_type', 'supplier', 'total_incl', 'lines'],
        ];
    }
}
