<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Employee creation must never change an existing account's identity or permissions. */
final class MerchantEmployeeIdentityGuard
{
    public static function ensureUnused(?string $email, ?string $phone): void
    {
        if (! $email && ! $phone) {
            return;
        }

        $query = User::query()->where(function ($query) use ($email, $phone): void {
            if ($email) {
                $query->where('email', $email);
            }

            if ($phone) {
                $aliases = SyrianPhoneNumber::aliases($phone);
                $canonical = SyrianPhoneNumber::normalize($phone);
                if ($canonical && preg_match('/^\+9639[0-9]{8}$/', $canonical)) {
                    $aliases[] = '00'.substr($canonical, 1);
                }

                $method = $email ? 'orWhereIn' : 'whereIn';
                $query->{$method}('phone', array_unique($aliases));
            }
        });

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'employee' => 'البريد الإلكتروني أو رقم الهاتف مستخدم بالفعل. استخدم بيانات حساب جديدة أو عدّل الموظف من صفحة إدارته.',
            ]);
        }
    }
}