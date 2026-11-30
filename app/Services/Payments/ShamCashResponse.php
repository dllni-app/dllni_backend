<?php

declare(strict_types=1);

namespace App\Services\Payments;

use JsonException;
use RuntimeException;
use SensitiveParameter;

final readonly class ShamCashResponse
{
    private function __construct(
        public int $result,
        public bool $succeeded,
        #[SensitiveParameter] public mixed $data,
    ) {}

    /** Never expose provider data (including payable URLs) in debug output. */
    public function __debugInfo(): array
    {
        return ['result' => $this->result, 'succeeded' => $this->succeeded];
    }

    /** API success is not payment confirmation. Preserve decimal JSON lexemes. */
    public static function fromJson(#[SensitiveParameter] string $json): self
    {
        try {
            json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            $lossless = preg_replace_callback(
                '~"(?:[^"\\\\]|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                static fn (array $match): string => $match[0][0] !== '"' && strpbrk($match[0], '.eE') !== false
                    ? '"'.$match[0].'"'
                    : $match[0],
                $json,
            );
            if ($lossless === null) {
                throw new RuntimeException('Invalid Sham Cash response.');
            }
            $body = json_decode($lossless, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new RuntimeException('Invalid Sham Cash response.');
        }
        if (! is_array($body) || ! is_int($body['result'] ?? null)
            || ! is_bool($body['succeeded'] ?? null) || ! array_key_exists('data', $body)
            || (($body['result'] === 2500) !== $body['succeeded'])) {
            throw new RuntimeException('Invalid Sham Cash response envelope.');
        }

        return new self($body['result'], $body['succeeded'], $body['data']);
    }

    public function successful(): bool
    {
        return $this->result === 2500 && $this->succeeded;
    }
}
