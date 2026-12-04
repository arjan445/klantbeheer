<?php

namespace App\Libraries;

use RuntimeException;

/**
 * bunq API, alleen lezen: rekeningen en betalingen.
 *
 * Verbinden (eenmalig): eigen sleutelpaar → installation → device-server (met de API-sleutel)
 * → session-server. Sleutels en tokens staan versleuteld in de instellingen; een verlopen
 * sessie wordt automatisch vernieuwd.
 */
class Bunq
{
    public static function configured(): bool
    {
        return Network::secret('bank.apiKey') !== '';
    }

    public static function connected(): bool
    {
        return self::configured() && Network::secret('bunq.installationToken') !== '' && (string) Setting::get('bunq.userId', '') !== '';
    }

    private static function base(): string
    {
        $env = (string) env('bunq.apiURL', '');
        if ($env !== '') {
            return rtrim($env, '/');
        }

        return Setting::get('bank.env', 'production') === 'sandbox' ? 'https://public-api.sandbox.bunq.com/v1' : 'https://api.bunq.com/v1';
    }

    /** Sleutelpaar, installatie, apparaat en sessie opnieuw opzetten (na nieuwe API-sleutel) */
    public static function connect(): array
    {
        $key = Network::secret('bank.apiKey');
        if ($key === '') {
            throw new RuntimeException('Vul eerst de bunq API-sleutel in.');
        }
        $pk = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $pk) {
            throw new RuntimeException('Kon geen sleutelpaar maken (OpenSSL).');
        }
        openssl_pkey_export($pk, $private);
        $public = openssl_pkey_get_details($pk)['key'];
        Network::saveSecret('bunq.privateKey', $private);

        $r     = self::call('POST', '/installation', ['client_public_key' => $public], null);
        $token = self::pick($r, 'Token')['token'] ?? '';
        if ($token === '') {
            throw new RuntimeException('bunq: installatie mislukt.');
        }
        Network::saveSecret('bunq.installationToken', $token);
        Setting::set('bunq.serverKey', (string) (self::pick($r, 'ServerPublicKey')['server_public_key'] ?? ''));

        $ips = trim((string) Setting::get('bank.ips', '')) ?: '*';
        self::call('POST', '/device-server', ['description' => 'klantbeheer ' . parse_url(site_url(), PHP_URL_HOST), 'secret' => $key, 'permitted_ips' => array_map('trim', explode(',', $ips))], $token);

        return self::session();
    }

    /** Nieuwe sessie; geeft gebruiker terug */
    public static function session(): array
    {
        $r    = self::call('POST', '/session-server', ['secret' => Network::secret('bank.apiKey')], Network::secret('bunq.installationToken'));
        $tok  = self::pick($r, 'Token')['token'] ?? '';
        $user = self::pick($r, 'UserCompany') ?? self::pick($r, 'UserPerson') ?? self::pick($r, 'UserApiKey') ?? [];
        if ($tok === '' || empty($user['id'])) {
            throw new RuntimeException('bunq: geen sessie gekregen.');
        }
        Network::saveSecret('bunq.sessionToken', $tok);
        Setting::set('bunq.userId', (string) $user['id']);
        Setting::set('bunq.userName', (string) ($user['display_name'] ?? $user['name'] ?? ''));

        return $user;
    }

    /** Rekeningen (actief) */
    public static function accounts(): array
    {
        $out = [];
        foreach (self::get('/user/' . Setting::get('bunq.userId') . '/monetary-account', ['count' => 50])['Response'] ?? [] as $row) {
            foreach ($row as $type => $a) {
                if (($a['status'] ?? '') !== 'ACTIVE') {
                    continue;
                }
                $iban = null;
                foreach ($a['alias'] ?? [] as $al) {
                    if (($al['type'] ?? '') === 'IBAN') {
                        $iban = $al['value'];
                    }
                }
                $out[] = ['id' => (string) $a['id'], 'type' => $type, 'name' => (string) ($a['description'] ?? $type), 'iban' => $iban,
                    'balance' => (float) ($a['balance']['value'] ?? 0), 'currency' => (string) ($a['balance']['currency'] ?? 'EUR')];
            }
        }

        return $out;
    }

    /**
     * Betalingen van een rekening: nieuwer dan $newerId, of (eerste keer) terug tot $since.
     *
     * @return list<array>
     */
    public static function payments(string $accountId, ?string $newerId, string $since): array
    {
        $path = '/user/' . Setting::get('bunq.userId') . '/monetary-account/' . rawurlencode($accountId) . '/payment';
        $out  = [];
        $q    = ['count' => 200] + ($newerId ? ['newer_id' => $newerId] : []);
        for ($page = 0; $page < 50; $page++) {
            $r    = self::get($path, $q);
            $list = [];
            foreach ($r['Response'] ?? [] as $row) {
                if (isset($row['Payment'])) {
                    $list[] = $row['Payment'];
                }
            }
            if ($list === []) {
                break;
            }
            $out = array_merge($out, $list);
            $ids = array_map(static fn ($p) => (int) $p['id'], $list);
            if ($newerId) {
                if (count($list) < 200) {
                    break;
                }
                $q = ['count' => 200, 'newer_id' => (string) max($ids)];
            } else {
                $oldest = min(array_map(static fn ($p) => substr((string) $p['created'], 0, 10), $list));
                if ($oldest < $since || count($list) < 200) {
                    break;
                }
                $q = ['count' => 200, 'older_id' => (string) min($ids)];
            }
            usleep(400000); // bunq: max. 3 GET-verzoeken per 3 seconden
        }

        return array_values(array_filter($out, static fn ($p) => substr((string) $p['created'], 0, 10) >= $since || $newerId));
    }

    // ------------------------------------------------------------------ HTTP

    private static function get(string $path, array $query = []): array
    {
        try {
            return self::call('GET', $path . ($query ? '?' . http_build_query($query) : ''), null, Network::secret('bunq.sessionToken'));
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), '[401]')) {
                throw $e;
            }
            self::session(); // sessie verlopen: vernieuwen en nog eens

            return self::call('GET', $path . ($query ? '?' . http_build_query($query) : ''), null, Network::secret('bunq.sessionToken'));
        }
    }

    private static function call(string $method, string $path, ?array $body, ?string $token): array
    {
        $json    = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES);
        $headers = [
            'Cache-Control'             => 'no-cache',
            'User-Agent'                => 'klantbeheer/1.0',
            'X-Bunq-Language'           => 'nl_NL',
            'X-Bunq-Region'             => 'nl_NL',
            'X-Bunq-Geolocation'        => '0 0 0 0 000',
            'X-Bunq-Client-Request-Id'  => bin2hex(random_bytes(12)),
            'Content-Type'              => 'application/json',
        ];
        if ($token) {
            $headers['X-Bunq-Client-Authentication'] = $token;
        }
        if ($json !== '' && ($priv = Network::secret('bunq.privateKey')) !== '') {
            openssl_sign($json, $sig, $priv, OPENSSL_ALGO_SHA256);
            $headers['X-Bunq-Client-Signature'] = base64_encode($sig);
        }
        $opt = ['headers' => $headers, 'http_errors' => false, 'timeout' => 30];
        if ($json !== '') {
            $opt['body'] = $json;
        }
        $res  = \Config\Services::curlrequest([], null, null, false)->request($method, self::base() . $path, $opt);
        $data = json_decode((string) $res->getBody(), true);
        if ($res->getStatusCode() >= 300) {
            $msg = (string) ($data['Error'][0]['error_description_translated'] ?? $data['Error'][0]['error_description'] ?? 'HTTP ' . $res->getStatusCode());
            throw new RuntimeException('bunq [' . $res->getStatusCode() . ']: ' . $msg);
        }

        return is_array($data) ? $data : [];
    }

    /** Eerste object van een soort uit een bunq-antwoord */
    private static function pick(array $r, string $type): ?array
    {
        foreach ($r['Response'] ?? [] as $row) {
            if (isset($row[$type])) {
                return $row[$type];
            }
        }

        return null;
    }
}
