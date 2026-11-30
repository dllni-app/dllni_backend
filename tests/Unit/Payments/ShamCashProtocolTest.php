<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Services\Payments\ShamCashAmount;
use App\Services\Payments\ShamCashBillStatus;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use App\Services\Payments\ShamCashResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ShamCashProtocolTest extends TestCase
{
    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private const NOW = 1700000000;

    // Independent fixture generated using Python cryptography AESGCM,
    // a fixed 32-byte test key and 12-byte IV. Never used for encryption in production.
    private const VECTOR = 'eyJhbGciOiJkaXIiLCJlbmMiOiJBMjU2R0NNIiwiY3R5IjoianNvbiJ9..AAECAwQFBgcICQoL.PCC0cqmJjHSve7X_1JoMQLPmtwXSV30ISgaLzHlLOosxIJnNlvggrUCTS92xvhsUzCoU7C6j0JNbtRAtNMGcj4Qe_Evk4RZRLGSaXt-jLI1A-utYR1RjWM3Nrv9IwMQ.QbKZ5XPmvckSqs8Y2MXKAw';

    public static function invalidAmounts(): array
    {
        return [['-0.01'], ['01'], ['0.001'], ['1e3'], ['10000000000000000'], ['1,50'], [' 1']];
    }

    public static function badTokens(): array
    {
        $parts = explode('.', self::VECTOR);
        $tag = $parts;
        $tag[4][0] = $tag[4][0] === 'A' ? 'B' : 'A';
        $header = $parts;
        $header[0] = mb_rtrim(strtr(base64_encode('{"alg":"dir","enc":"A128GCM","cty":"json"}'), '+/', '-_'), '=');
        $nonempty = $parts;
        $nonempty[1] = 'AA';

        return [
            [implode('.', $tag), self::KEY, self::NOW],
            [implode('.', $header), self::KEY, self::NOW],
            [implode('.', $nonempty), self::KEY, self::NOW],
            [self::VECTOR, base64_encode(str_repeat('x', 32)), self::NOW],
            [self::VECTOR, base64_encode(str_repeat('x', 31)), self::NOW],
            [self::VECTOR, self::KEY, self::NOW + 300],
            [self::VECTOR, self::KEY, self::NOW - 31],
        ];
    }

    public function test_independent_jwe_vector_and_lossless_transaction_identity(): void
    {
        $event = ShamCashProviderEvent::decode(new ShamCashJweService, self::VECTOR, self::KEY, self::NOW);
        self::assertSame('test-0001', $event->billNo);
        self::assertSame('9007199254740993', $event->transactionId);
        self::assertSame(ShamCashBillStatus::Paid, $event->status);
    }

    public function test_request_uses_fresh_nonce_and_exact_decimal_json_number(): void
    {
        $jwe = new ShamCashJweService;
        $payload = ['billNo' => 'test-0001', 'amount' => '9999999999999999.99'];
        $token = $jwe->encrypt($payload, self::KEY, self::NOW);
        self::assertNotSame($token, $jwe->encrypt($payload, self::KEY, self::NOW));
        [$header, $encryptedKey, $iv, $ciphertext, $tag] = explode('.', $token);
        self::assertSame('', $encryptedKey);
        $decode = static fn (string $s): string => base64_decode(strtr($s, '-_', '+/'), true);
        $raw = openssl_decrypt($decode($ciphertext), 'aes-256-gcm', base64_decode(self::KEY, true),
            OPENSSL_RAW_DATA, $decode($iv), $decode($tag), $header);
        self::assertStringContainsString('"amount":9999999999999999.99', $raw);
        self::assertStringContainsString('"exp":1700000300', $raw);
    }

    #[DataProvider('invalidAmounts')]
    public function test_noncanonical_amount_is_rejected(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        ShamCashAmount::normalize($amount);
    }

    public function test_exact_amount_and_zero_provider_bill(): void
    {
        self::assertSame('12.30', ShamCashAmount::normalize('12.3'));
        self::assertSame(999999999999999999, ShamCashAmount::minorUnits('9999999999999999.99'));
        $this->expectException(InvalidArgumentException::class);
        ShamCashAmount::positive('0.00');
    }

    public function test_binary_key_nonce_and_tag_are_measured_in_bytes(): void
    {
        $jwe = new ShamCashJweService;
        $key = base64_encode(str_repeat("\xC3\xA9", 16));
        for ($i = 0; $i < 16; $i++) {
            $token = $jwe->encrypt(['billNo' => 'binary-fixture', 'statusId' => 3, 'tranId' => null], $key, self::NOW);
            $event = ShamCashProviderEvent::decode($jwe, $token, $key, self::NOW);
            self::assertSame('binary-fixture', $event->billNo);
            self::assertSame(ShamCashBillStatus::Expired, $event->status);
        }
    }

    #[DataProvider('badTokens')]
    public function test_invalid_jwe_is_rejected(string $token, string $key, int $now): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ShamCashJweService)->decrypt($token, $key, $now);
    }

    public function test_notification_requires_paid_transaction_and_expired_null_transaction(): void
    {
        $jwe = new ShamCashJweService;
        $expired = $jwe->encrypt(['billNo' => 'test-0001', 'statusId' => 3, 'tranId' => null], self::KEY, self::NOW);
        self::assertSame(ShamCashBillStatus::Expired, ShamCashProviderEvent::decode($jwe, $expired, self::KEY, self::NOW)->status);
        $missing = $jwe->encrypt(['billNo' => 'test-0001', 'statusId' => 4, 'tranId' => null], self::KEY, self::NOW);
        $this->expectException(InvalidArgumentException::class);
        ShamCashProviderEvent::decode($jwe, $missing, self::KEY, self::NOW);
    }

    public function test_provider_response_preserves_amount_and_business_failure(): void
    {
        $success = ShamCashResponse::fromJson('{"result":2500,"succeeded":true,"data":{"amount":9999999999999999.99,"tranId":9007199254740993,"note":"text 1.25"},"message":null}');
        self::assertTrue($success->successful());
        self::assertSame('9999999999999999.99', $success->data['amount']);
        self::assertSame(9007199254740993, $success->data['tranId']);
        self::assertSame('text 1.25', $success->data['note']);
        foreach ([1704, 1304, 1703] as $code) {
            $error = ShamCashResponse::fromJson('{"result":'.$code.',"succeeded":false,"data":null}');
            self::assertFalse($error->successful());
            self::assertSame($code, $error->result);
        }
    }

    public function test_inconsistent_provider_envelope_is_not_success(): void
    {
        $this->expectException(RuntimeException::class);
        ShamCashResponse::fromJson('{"result":2500,"succeeded":false,"data":{}}');
    }
}
