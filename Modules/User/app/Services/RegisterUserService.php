<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Models\User;
use App\Services\DashboardUserAccountNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\User\Enums\OtpPurpose;

final class RegisterUserService
{
    public function __construct(
        private readonly OtpService $otpService,
        private readonly DashboardUserAccountNotificationService $dashboardNotificationService,
    ) {}

    public function register(array $data): CarbonImmutable
    {
        $user = DB::transaction(function () use ($data): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => null,
                'phone' => $data['phone'],
                'password' => $data['password'],
            ]);

            $this->dashboardNotificationService->registered($user);

            return $user;
        });

        // Provider I/O must not hold the registration transaction open.
        // A failed send leaves the unverified account eligible for the existing resend flow.
        return $this->otpService->send($user->phone, OtpPurpose::Register);
    }
}
