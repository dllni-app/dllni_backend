<?php

declare(strict_types=1);

namespace App\Actions\Sms;

use App\Data\Sms\MtnSmsPayloadData;
use App\Models\SmsMessage;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class SendMtnConcatenatedSmsAction
{
    /**
     * @return array{success: bool, status_code: int, body: string, gsm_count: int, lang: int}
     */
    public function execute(MtnSmsPayloadData $payload): array
    {
        $response = $this->sendRequest($payload);

        return [
            'success' => $response->successful(),
            'status_code' => $response->status(),
            'body' => $response->body(),
            'gsm_count' => count($payload->gsm),
            'lang' => $payload->lang,
        ];
    }

    /** Send the persisted OTP immediately; the legacy queued job uses this same action. */
    public function sendStoredOtp(int $smsMessageId): bool
    {
        $smsMessage = SmsMessage::query()->findOrFail($smsMessageId);
        if ($smsMessage->status === 'sent') {
            return true;
        }
        if ($smsMessage->created_at->lte(now()->subMinutes(5))) {
            $smsMessage->update(['status' => 'failed', 'failed_at' => now(), 'provider_response' => 'OTP_EXPIRED']);

            return false;
        }

        $smsMessage->increment('attempts_count');
        try {
            $result = $this->execute(new MtnSmsPayloadData(
                gsm: [$smsMessage->gsm],
                message: $smsMessage->message,
                lang: (int) $smsMessage->lang,
                smsMessageId: $smsMessage->id,
            ));
            $smsMessage->update([
                'status' => $result['success'] ? 'sent' : 'failed',
                'provider_status_code' => $result['status_code'],
                'provider_response' => $result['body'],
                'sent_at' => $result['success'] ? now() : null,
                'failed_at' => $result['success'] ? null : now(),
            ]);
            if (! $result['success']) {
                throw new RuntimeException('OTP_DELIVERY_UNAVAILABLE');
            }
        } catch (Throwable) {
            // HTTP exception messages can contain MTN credentials and the OTP.
            $smsMessage->update([
                'status' => 'failed',
                'failed_at' => now(),
                'provider_response' => 'OTP_DELIVERY_UNAVAILABLE',
            ]);
            throw new RuntimeException('OTP_DELIVERY_UNAVAILABLE');
        }

        return true;
    }

    private function sendRequest(MtnSmsPayloadData $payload): Response
    {
        $baseUrl = config('services.mtn_sms.base_url');

        if (! is_string($baseUrl) || $baseUrl === '') {
            throw new RuntimeException('MTN SMS base URL is not configured.');
        }

        return Http::timeout((int) config('services.mtn_sms.timeout', 15))
            ->retry(
                (int) config('services.mtn_sms.retry_times', 2),
                (int) config('services.mtn_sms.retry_sleep', 500)
            )
            ->get($baseUrl, [
                'User' => config('services.mtn_sms.user'),
                'Pass' => config('services.mtn_sms.password'),
                'From' => config('services.mtn_sms.from', 'ع الندهة'),
                'Gsm' => $payload->gsmString(),
                'Msg' => $this->encodeMessage($payload->message, $payload->lang),
                'Lang' => $payload->lang,
            ]);
    }

    private function encodeMessage(string $message, int $lang): string
    {
        if ($lang === 1) {
            return $message;
        }

        $utf16 = mb_convert_encoding($message, 'UTF-16BE', 'UTF-8');

        return mb_strtoupper(bin2hex($utf16));
    }
}
