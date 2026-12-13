<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Web Push (RFC 8030) with VAPID (RFC 8292) and aes128gcm payload encryption (RFC 8291),
 * using PHP's openssl only, so no extra package is needed on the server.
 * Keys: BILLTRIX_VAPID_PUBLIC_KEY / BILLTRIX_VAPID_PRIVATE_KEY (make them with `php artisan billtrix:vapid`).
 */
class WebPush
{
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function configured(): bool
    {
        return (bool) (config('billtrix.push.public_key') && config('billtrix.push.private_key'));
    }

    /** New VAPID key pair, base64url: [public (65-byte point), private (32-byte d)]. */
    public static function generateKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];

        return [self::b64(self::point($ec['x'], $ec['y'])), self::b64(self::pad($ec['d']))];
    }

    /** Send one message. Returns false when the subscription is gone (the caller deletes it). */
    public function send(PushSubscription $sub, array $message): bool
    {
        if (! self::configured()) {
            return true;
        }
        $body = $this->encrypt(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::unb64($sub->public_key), self::unb64($sub->auth_token));

        $response = Http::timeout(10)->withHeaders([
            'Authorization' => 'vapid t='.$this->jwt($sub->endpoint).', k='.config('billtrix.push.public_key'),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => '86400',
            'Urgency' => 'normal',
        ])->withBody($body, 'application/octet-stream')->post($sub->endpoint);

        if (in_array($response->status(), [404, 410], true)) {
            return false;
        }
        if ($response->successful()) {
            $sub->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return true;
    }

    /** RFC 8291 aes128gcm: header (salt, record size, our public key) + encrypted payload. */
    public function encrypt(string $payload, string $uaPublic, string $authSecret, ?string $salt = null, $ephemeral = null): string
    {
        if (strlen($uaPublic) !== 65 || strlen($authSecret) !== 16) {
            throw new RuntimeException('Invalid push subscription keys.');
        }
        $ephemeral ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($ephemeral)['ec'];
        $asPublic = self::point($ec['x'], $ec['y']);

        $peer = openssl_pkey_get_public(self::pem(hex2bin(self::P256_SPKI_PREFIX).$uaPublic, 'PUBLIC KEY'));
        $shared = openssl_pkey_derive($peer, $ephemeral, 32);
        if ($shared === false) {
            throw new RuntimeException('Could not derive the push encryption key.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $salt ??= random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    /** VAPID JWT (ES256) for the push service's origin. */
    public function jwt(string $endpoint, ?int $expires = null): string
    {
        $parts = parse_url($endpoint);
        $claims = ['aud' => $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''),
            'exp' => $expires ?? time() + 12 * 3600, 'sub' => config('billtrix.push.subject')];
        $input = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));

        openssl_sign($input, $der, $this->privateKey(), OPENSSL_ALGO_SHA256);

        return $input.'.'.self::b64(self::derToRaw($der));
    }

    private function privateKey()
    {
        $d = self::unb64(config('billtrix.push.private_key'));
        $pub = self::unb64(config('billtrix.push.public_key'));
        // SEC1 ECPrivateKey: version 1, d, [0] prime256v1, [1] public point.
        $der = "\x30\x77\x02\x01\x01\x04\x20".$d."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00".$pub;

        return openssl_pkey_get_private(self::pem($der, 'EC PRIVATE KEY')) ?: throw new RuntimeException('Invalid VAPID private key.');
    }

    /** ASN.1 DER ECDSA signature → 64-byte r||s. */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT);
            $pos += 2 + $len;
        }

        return $out;
    }

    private static function point(string $x, string $y): string
    {
        return "\x04".self::pad($x).self::pad($y);
    }

    private static function pad(string $v): string
    {
        return str_pad($v, 32, "\x00", STR_PAD_LEFT);
    }

    private static function pem(string $der, string $label): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";
    }

    public static function b64(string $v): string
    {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }

    public static function unb64(string $v): string
    {
        return base64_decode(strtr($v, '-_', '+/').str_repeat('=', (4 - strlen($v) % 4) % 4));
    }
}
