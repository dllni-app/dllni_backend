<?php

declare(strict_types=1);

use App\Actions\Sms\SendMtnConcatenatedSmsAction;
use App\Jobs\Sms\SendRegistrationSmsJob;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Modules\User\Services\Sms\SmsMessageBuilder;

it('builds registration otp sms in arabic for english locale too', function (): void {
    $payload = app(SmsMessageBuilder::class)->registrationOtp('123456', 'en');

    expect($payload)->toBe([
        'message' => 'رمز التحقق الخاص بك: 123456',
        'lang' => 0,
    ]);
});

it('sends registration sms from the legacy queued job', function (): void {
    config(['services.mtn_sms.base_url' => 'https://sms.example.test/ConcatenatedSender.aspx', 'services.mtn_sms.from' => "\u{0639}\u{0020}\u{0627}\u{0644}\u{0646}\u{062F}\u{0647}\u{0629}"]);
    $user = User::factory()->create([
        'phone' => '+963944000111',
    ]);

    $smsPayload = app(SmsMessageBuilder::class)->registrationOtp('123456', 'ar');

    $smsMessage = $user->smsMessages()->create([
        'provider' => 'mtn',
        'gsm' => '963944000111',
        'message' => $smsPayload['message'],
        'lang' => $smsPayload['lang'],
        'status' => 'pending',
        'attempts_count' => 0,
    ]);

    Http::fake([
        '*' => Http::response('raw provider response', 200),
    ]);

    $job = new SendRegistrationSmsJob($smsMessage->id);
    $job->handle(app(SendMtnConcatenatedSmsAction::class));

    $smsMessage->refresh();

    expect($smsMessage->status)->toBe('sent');
    expect($smsMessage->provider_status_code)->toBe(200);
    expect($smsMessage->provider_response)->toBe('raw provider response');
    expect($smsMessage->sent_at)->not->toBeNull();
    expect($smsMessage->failed_at)->toBeNull();

    Http::assertSent(function (HttpRequest $request) use ($smsPayload): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET'
            && str_contains($request->url(), 'ConcatenatedSender.aspx')
            && ($query['From'] ?? null) === 'ع الندهة'
            && ($query['Gsm'] ?? null) === '963944000111'
            && ($query['Lang'] ?? null) === (string) $smsPayload['lang']
            && ($query['Msg'] ?? null) === strtoupper(bin2hex(mb_convert_encoding($smsPayload['message'], 'UTF-16BE', 'UTF-8')));
    });
});

it('does not resend delivered or expired legacy OTP messages', function (): void {
    $user = User::factory()->create();
    Http::fake(['*' => Http::response('accepted', 200)]);
    $base = [
        'provider' => 'mtn',
        'gsm' => '963944000111',
        'message' => '123456',
        'lang' => 1,
        'attempts_count' => 0,
    ];
    $sent = $user->smsMessages()->create([...$base, 'status' => 'sent', 'sent_at' => now()]);
    $expired = $user->smsMessages()->create([...$base, 'status' => 'pending']);
    $expired->forceFill(['created_at' => now()->subMinutes(6)])->save();
    $action = app(SendMtnConcatenatedSmsAction::class);

    (new SendRegistrationSmsJob($sent->id))->handle($action);
    (new SendRegistrationSmsJob($expired->id))->handle($action);

    Http::assertNothingSent();
    expect($sent->fresh()->status)->toBe('sent')
        ->and($expired->fresh()->status)->toBe('failed')
        ->and($expired->fresh()->provider_response)->toBe('OTP_EXPIRED');
});
