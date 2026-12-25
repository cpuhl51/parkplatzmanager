<?php
// Web Push ohne fremde Bibliothek: Verschlüsselung nach RFC 8291, Absenderkennung (VAPID) nach RFC 8292.
declare(strict_types=1);

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64uDecode(mixed $s): string
{
    return is_string($s) ? (string)base64_decode(strtr(rtrim($s, '='), '-_', '+/'), true) : '';
}

final class Push
{
    // Nur die Push-Dienste der Browser; sonst könnte ein Gerät den Server beliebige Adressen aufrufen lassen.
    private const HOSTS = '/^(fcm\.googleapis\.com|([a-z0-9-]+\.)+push\.apple\.com|([a-z0-9-]+\.)*push\.services\.mozilla\.com|([a-z0-9-]+\.)+notify\.windows\.com)$/';
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** @var list<array{users: list<int>, msg: array}> */
    private array $queue = [];

    public function __construct(private Db $db, private string $tz)
    {
    }

    public static function available(): bool
    {
        return function_exists('openssl_pkey_derive') && function_exists('curl_multi_init');
    }

    /** Öffentlicher Schlüssel für den Browser; das Schlüsselpaar entsteht beim ersten Aufruf. */
    public function publicKey(): ?string
    {
        if (!self::available()) {
            return null;
        }
        $pub = $this->db->setting('vapid_pub');
        if ($pub !== '') {
            return $pub;
        }
        $key = self::newKey();
        if (!$key || !openssl_pkey_export($key, $pem)) {
            return null;
        }
        // Beide Teile in einem Eintrag, damit gleichzeitige Aufrufe kein gemischtes Paar erzeugen.
        $this->db->run('INSERT IGNORE INTO {settings} (k,v) VALUES (?,?)', ['vapid_key', $pem]);
        $key = openssl_pkey_get_private($this->db->setting('vapid_key'));
        if (!$key) {
            return null;
        }
        $pub = b64u(self::rawPublic($key));
        $this->db->setSetting('vapid_pub', $pub);
        return $pub;
    }

    public static function validSubscription(string $endpoint, string $p256dh, string $auth): bool
    {
        $u = parse_url($endpoint);
        return strlen($endpoint) <= 1000
            && preg_match('/^[\x21-\x7e]+$/', $endpoint) === 1
            && is_array($u) && ($u['scheme'] ?? '') === 'https'
            && !isset($u['port']) && !isset($u['user']) && !isset($u['pass'])
            && preg_match(self::HOSTS, $u['host'] ?? '') === 1
            && self::encrypt('x', $p256dh, $auth) !== null;
    }

    /** Nachricht vormerken. Gesendet wird erst nach erfolgreichem Abschluss der Aktion. */
    public function add(array $users, string $key, array $vars, int $start, int $end, string $url, string $tag): void
    {
        if ($users && self::available()) {
            $this->queue[] = ['users' => $users, 'msg' => ['k' => $key, 'v' => $vars, 's' => $start, 'e' => $end, 'tz' => $this->tz, 'url' => $url, 'tag' => $tag]];
        }
    }

    public function pending(): bool
    {
        return $this->queue !== [];
    }

    public function flush(): void
    {
        $jobs = [];
        foreach ($this->queue as $q) {
            $marks = implode(',', array_fill(0, count($q['users']), '?'));
            foreach ($this->db->all("SELECT p.* FROM {subs} p JOIN {sessions} s ON s.token_hash=p.token_hash WHERE s.user_id IN ($marks)", $q['users']) as $sub) {
                $jobs[] = [$sub, $q['msg']];
            }
        }
        $this->queue = [];
        $this->send($jobs);
    }

    /** Probenachricht an ein Gerät; liefert den HTTP-Status des Push-Dienstes (0 = nicht erreichbar). */
    public function test(array $sub): int
    {
        return $this->send([[$sub, ['k' => 'test', 'v' => [], 's' => 0, 'e' => time() + 300, 'tz' => $this->tz, 'url' => '#settings', 'tag' => 'test']]])[0] ?? 0;
    }

    /** @return list<int> HTTP-Status je Auftrag */
    private function send(array $jobs): array
    {
        if (!$jobs || !$this->publicKey()) {
            return [];
        }
        $status = array_fill(0, count($jobs), 0);
        $auth = [];
        foreach (array_chunk($jobs, 30, true) as $chunk) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($chunk as $i => [$sub, $msg]) {
                $body = self::encrypt((string)json_encode($msg + ['l' => $sub['lang']], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $sub['p256dh'], $sub['auth']);
                $origin = 'https://' . parse_url($sub['endpoint'], PHP_URL_HOST);
                $auth[$origin] ??= $this->authorization($origin);
                if ($body === null || $auth[$origin] === null) {
                    continue;
                }
                $ch = curl_init($sub['endpoint']);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/octet-stream',
                        'Content-Encoding: aes128gcm',
                        'Authorization: ' . $auth[$origin],
                        'TTL: ' . max(60, min(7 * 86400, $msg['e'] - time())), // nach dem Ende des Zeitraums nicht mehr zustellen
                        'Urgency: high',
                        'Expect:',
                    ],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 10,
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$i] = $ch;
            }
            do {
                $r = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($running && $r === CURLM_OK);
            foreach ($handles as $i => $ch) {
                $code = $status[$i] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($code === 404 || $code === 410) { // Gerät hat sich abgemeldet
                    $this->db->run('DELETE FROM {subs} WHERE endpoint_hash=?', [$chunk[$i][0]['endpoint_hash']]);
                } elseif ($code < 200 || $code > 299) {
                    error_log('Parkplatzmanager Push: ' . parse_url($chunk[$i][0]['endpoint'], PHP_URL_HOST) . " $code "
                        . curl_error($ch) . ' ' . substr((string)curl_multi_getcontent($ch), 0, 200));
                }
                curl_multi_remove_handle($mh, $ch);
            }
        }
        return $status;
    }

    private function authorization(string $origin): ?string
    {
        $host = explode(':', $_SERVER['HTTP_HOST'] ?? '')[0];
        $host = preg_match('/^[a-zA-Z0-9.-]+$/', $host) ? $host : 'localhost.localdomain';
        $data = b64u('{"typ":"JWT","alg":"ES256"}') . '.'
            . b64u((string)json_encode(['aud' => $origin, 'exp' => time() + 43200, 'sub' => "https://$host"], JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private($this->db->setting('vapid_key'));
        if (!$key || !openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        return 'vapid t=' . $data . '.' . b64u(self::rawSignature($der)) . ', k=' . $this->publicKey();
    }

    /** OpenSSL liefert die Signatur als DER, gebraucht werden r und s mit je 32 Byte. */
    private static function rawSignature(string $der): string
    {
        $rl = ord($der[3]);
        $r = substr($der, 4, $rl);
        $s = substr($der, 6 + $rl, ord($der[5 + $rl]));
        return self::pad32(ltrim($r, "\0")) . self::pad32(ltrim($s, "\0"));
    }

    private static function pad32(string $s): string
    {
        return str_pad($s, 32, "\0", STR_PAD_LEFT);
    }

    private static function newKey(): OpenSSLAsymmetricKey|false
    {
        return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private static function rawPublic(OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];
        return "\x04" . self::pad32($ec['x']) . self::pad32($ec['y']);
    }

    private static function encrypt(string $plain, string $p256dh, string $auth): ?string
    {
        $ua = b64uDecode($p256dh);
        $secret = b64uDecode($auth);
        if (strlen($ua) !== 65 || $ua[0] !== "\x04" || strlen($secret) !== 16) {
            return null;
        }
        $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI) . $ua), 64, "\n") . "-----END PUBLIC KEY-----\n");
        $own = self::newKey();
        $shared = $peer && $own ? openssl_pkey_derive($peer, $own) : false;
        if ($shared === false) {
            return null;
        }
        $as = self::rawPublic($own);
        $salt = random_bytes(16);
        $ikm = hash_hkdf('sha256', self::pad32($shared), 32, "WebPush: info\0" . $ua . $as, $secret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $ct = openssl_encrypt($plain . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        return $ct === false ? null : $salt . pack('N', 4096) . chr(65) . $as . $ct . $tag;
    }
}
