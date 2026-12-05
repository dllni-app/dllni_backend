<?php

declare(strict_types=1);

namespace App\Jobs\Sms;

use App\Actions\Sms\SendMtnConcatenatedSmsAction;
use App\Models\SmsMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SendRegistrationSmsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public readonly int $smsMessageId,
    ) {
        $this->afterCommit();
    }

    public function handle(SendMtnConcatenatedSmsAction $action): void
    {
        // Compatibility only: new OTP requests invoke the action directly.
        $action->sendStoredOtp($this->smsMessageId);
    }

    public function failed(Throwable $exception): void
    {
        SmsMessage::query()
            ->whereKey($this->smsMessageId)
            ->where('status', '!=', 'sent')
            ->update([
                'status' => 'failed',
                'failed_at' => now(),
                'provider_response' => 'OTP_DELIVERY_UNAVAILABLE',
            ]);
    }
}
