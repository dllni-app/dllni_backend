<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use RuntimeException;

/** Activate the reviewable demo catalog only in the explicitly designated local QA database. */
final class CleaningV3InventoryDemoSeeder extends Seeder
{
    public const VERSION_KEY = 'a1aad1a0-0000-4000-8000-000000000004';

    public static function isTarget(): bool
    {
        $db = DB::connection();
        return app()->environment('local')
            && $db->getDriverName() === 'mysql'
            && in_array((string) $db->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)
            && $db->getDatabaseName() === 'alnadha_worker_test'
            && $db->selectOne('SELECT DATABASE() AS db')->db === 'alnadha_worker_test';
    }

    public function run(): void
    {
        if (! self::isTarget()) {
            return;
        }
        // Do not replace an existing operator-selected publication.
        if (DB::table('cleaning_v3_catalog_publication')->where('id', 1)->whereNotNull('catalog_version_id')->exists()) {
            return;
        }
        $draft = CleaningV3CatalogVersion::query()->where('version_key', self::VERSION_KEY)->firstOrFail();
        $admin = User::role(['admin', 'Super Admin'])->firstOrFail();
        $previous = Auth::user();
        try {
            Auth::setUser($admin);
            $publisher = app(CleaningV3AdminCatalogPublication::class);
            $issues = $publisher->issues($draft);
            if ($issues !== []) {
                throw new RuntimeException('Cleaning demo catalog invalid: '.json_encode($issues, JSON_THROW_ON_ERROR));
            }
            $publisher->publish($draft, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
        } finally {
            if ($previous !== null) {
                Auth::setUser($previous);
            } else {
                Auth::forgetGuards();
            }
        }
    }
}
