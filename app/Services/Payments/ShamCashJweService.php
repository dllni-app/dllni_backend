<?php

declare(strict_types=1);

namespace App\Services\Payments;

use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

/**
 * Narrow JOSE profile: RFC 7516/7518 compact direct A256GCM.
 * No algorithm negotiation, compression or key selection from incoming headers.
 */
final class ShamCashJweService
{
    private const HEADER = '{"alg":"dir","enc":"A256GCM","cty":"json"}';

    private const TTL = 300;

    public function encrypt(array $payload, #[SensitiveParameter] string $encodedKey, int $now): string
    {
        $payload['iat'] = $now;
        $payload['exp'] = $now + self::TTL;
        // Serialize exact amounts as JSON numbers without PHP float conversion.
        $members = [];
        foreach ($payload as $name => $value) {
            $encoded = $name === 'amount'
                ? ShamCashAmount::positive($value)
                : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $members[] = json_encode($name, JSON_THROW_ON_ERROR).':'.$encoded;
        }
        $plaintext = '{'.implode(',', $members).'}';
        $header = self::encode(self::HEADER);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext, 'aes-256-gcm', self::key($encodedKey), OPENSSL_RAW_DATA,
            $iv, $tag, $header, 16,
        );
        if ($ciphertext === false || mb_strlen($tag, '8bit') !== 16) {
            throw new InvalidArgumentException('Payment encryption failed.');
        }

        return implode('.', [$header, '', self::encode($iv), self::encode($ciphertext), self::encode($tag)]);
    }

    public function decrypt(#[SensitiveParameter] string $token, #[SensitiveParameter] string $encodedKey, int $now): array
    {
        if (mb_strlen($token, '8bit') > 16384) {
            throw new InvalidArgumentException('Invalid payment token.');
        }
        $parts = explode('.', $token);
        if (count($parts) !== 5 || $parts[1] !== '') {
            throw new InvalidArgumentException('Invalid payment token.');
        }
        [$protected, , $encodedIv, $encodedCiphertext, $encodedTag] = $parts;
        $headerJson = self::decode($protected);
        // The narrow profile accepts exactly the three named string members,
        // in any order. Reject duplicate keys, critical headers and extensions.
        if (preg_match('/\A\s*\{\s*"(?:(?:alg)|(?:enc)|(?:cty))"\s*:\s*"(?:dir|A256GCM|json)"\s*(?:,\s*"(?:alg|enc|cty)"\s*:\s*"(?:dir|A256GCM|json)"\s*){2}\}\s*\z/D', $headerJson) !== 1) {
            throw new InvalidArgumentException('Unsupported payment token header.');
        }
        $header = json_decode($headerJson, true, 4, JSON_THROW_ON_ERROR);
        if (count($header) !== 3 || ($header['alg'] ?? null) !== 'dir'
            || ($header['enc'] ?? null) !== 'A256GCM' || ($header['cty'] ?? null) !== 'json') {
            throw new InvalidArgumentException('Unsupported payment token header.');
        }

        $iv = self::decode($encodedIv);
        $tag = self::decode($encodedTag);
        if (mb_strlen($iv, '8bit') !== 12 || mb_strlen($tag, '8bit') !== 16) {
            throw new InvalidArgumentException('Invalid payment token.');
        }
        $plaintext = openssl_decrypt(
            self::decode($encodedCiphertext), 'aes-256-gcm', self::key($encodedKey),
            OPENSSL_RAW_DATA, $iv, $tag, $protected,
        );
        if ($plaintext === false) {
            throw new InvalidArgumentException('Payment token authentication failed.');
        }

        try {
            $payload = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid payment token payload.');
        }
        if (! is_array($payload) || array_is_list($payload)
            || ! is_int($payload['iat'] ?? null) || ! is_int($payload['exp'] ?? null)
            || $payload['iat'] < 0 || $payload['iat'] > $now + 30
            || $payload['exp'] <= $now || $payload['exp'] <= $payload['iat']
            || $payload['exp'] - $payload['iat'] > self::TTL) {
            throw new InvalidArgumentException('Invalid or expired payment claims.');
        }

        return $payload;
    }

    private static function key(#[SensitiveParameter] string $encoded): string
    {
        $key = base64_decode($encoded, true);
        if ($key === false || mb_strlen($key, '8bit') !== 32 || base64_encode($key) !== $encoded) {
            throw new InvalidArgumentException('Invalid payment encryption key configuration.');
        }

        return $key;
    }

    private static function encode(string $bytes): string
    {
        return mb_rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(#[SensitiveParameter] string $segment): string
    {
        if ($segment === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $segment) !== 1) {
            throw new InvalidArgumentException('Invalid payment token encoding.');
        }
        $bytes = base64_decode(strtr($segment, '-_', '+/'), true);
        if ($bytes === false || self::encode($bytes) !== $segment) {
            throw new InvalidArgumentException('Invalid payment token encoding.');
        }

        return $bytes;
    }
}
