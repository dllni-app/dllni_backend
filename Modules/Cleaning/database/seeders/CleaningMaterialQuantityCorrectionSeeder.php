<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use RuntimeException;

/** Update the existing local demo without resetting inventory or editing published history. */
final class CleaningMaterialQuantityCorrectionSeeder extends Seeder
{
    public function run(): void
    {
        if (! CleaningV3InventoryDemoSeeder::isTarget()) {
            throw new RuntimeException('This correction is restricted to the designated local demo database.');
        }

        $admin = User::role(['admin', 'Super Admin'])->firstOrFail();
        $previous = Auth::user();
        try {
            Auth::setUser($admin);
            DB::transaction(function (): void {
                $pointer = DB::table('cleaning_v3_catalog_publication')->where('id', 1)->lockForUpdate()->first();
                $source = CleaningV3CatalogVersion::query()->findOrFail($pointer?->catalog_version_id);
                if ($source->version_key === CleaningV3InventoryDemoSeeder::VERSION_KEY
                    || str_contains((string) $source->notes, '[material-quantities-v2]')) {
                    foreach (CleaningCatalogScenarioSeeder::materialIcons() as $name => $icon) {
                        DB::table('cleaning_material_types')->where('name', $name)->update(['icon_key' => $icon]);
                    }
                    foreach (CleaningCatalogScenarioSeeder::specialServiceIcons() as $slug => $icon) {
                        DB::table('cleaning_special_services')->where('slug', $slug)->update(['icon_key' => $icon]);
                    }
                }
                if ($source->version_key !== CleaningV3InventoryDemoSeeder::VERSION_KEY) {
                    if (str_contains((string) $source->notes, '[material-quantities-v2]')) {
                        return;
                    }
                    throw new RuntimeException('The active catalog is not the original local demo; do not replace operator-selected data.');
                }
                $types = CleaningMaterialType::query()->pluck('id', 'name');
                foreach (CleaningCatalogScenarioSeeder::materialTypeRules() as [$name, $room, $size, $mode, $quantity]) {
                    $match = [
                        'cleaning_material_type_id' => $types[$name],
                        'room_type' => $room,
                        'room_size' => $size,
                        'cleaning_mode' => $mode,
                    ];
                    $rows = DB::table('cleaning_material_type_quantity_rules')->where($match);
                    if ($rows->count() !== 1) {
                        throw new RuntimeException('Expected exactly one demo quantity rule: '.$name);
                    }
                    $rows->update(['quantity_per_room' => $quantity, 'updated_at' => now()]);
                }
                $publication = app(CleaningV3AdminCatalogPublication::class);
                // The draft model refreshes the material snapshots from the
                // canonical quantity rules when copied. Never mutate published rows.
                $draft = $publication->duplicate($source);
                $draft->update(['notes' => $source->notes.' [material-quantities-v2]']);
                foreach (CleaningCatalogScenarioSeeder::specialServiceMaterialQuantities() as $slug => $quantities) {
                    $item = $draft->items()->where('item_key', 'service.'.$slug)->firstOrFail();
                    $rules = $item->input_rules;
                    $rows = [];
                    foreach ($quantities as $name => $quantity) {
                        $rows[] = ['materialTypeId' => (int) $types[$name], 'quantityPerUnit' => $quantity];
                    }
                    $rules['materialServiceQuantities'] = $rows;
                    $item->update(['input_rules' => $rules]);
                }
                $issues = $publication->issues($draft);
                if ($issues !== []) {
                    throw new RuntimeException(json_encode($issues, JSON_THROW_ON_ERROR));
                }
                $publication->publish($draft, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
                $this->command?->info('Material quantities corrected; local catalog version '.$draft->id.' published.');
            }, 3);
        } finally {
            if ($previous !== null) {
                Auth::setUser($previous);
            } else {
                Auth::forgetGuards();
            }
        }
    }
}
