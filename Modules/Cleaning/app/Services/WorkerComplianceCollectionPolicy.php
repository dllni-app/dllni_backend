<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

/** Existing collection safety gates shared by ingestion and delayed processing. */
final class WorkerComplianceCollectionPolicy
{
    public static function hasSecureConfiguration(): bool
    {
        $url = (string) config('cleaning.worker_compliance.privacy_policy_url', '');

        return (bool) config('cleaning.worker_compliance.enabled', false)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    public static function allows(?string $platform, ?string $build): bool
    {
        return self::hasSecureConfiguration()
            && $platform !== null && $build !== null
            && in_array($platform, config('cleaning.worker_compliance.enabled_platforms', []), true)
            && version_compare($build, (string) config('cleaning.worker_compliance.minimum_supported_build', '0'), '>=');
    }

    public static function hasLocationPermission(?string $permission, bool $servicesEnabled): bool
    {
        return $permission === 'always' && $servicesEnabled;
    }
}
