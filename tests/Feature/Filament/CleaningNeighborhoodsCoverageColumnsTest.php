<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningNeighborhoods\Pages\ListCleaningNeighborhoods;
use App\Filament\Resources\CleaningNeighborhoods\Tables\CleaningNeighborhoodsTable;
use Filament\Tables\Table;
use App\Models\User;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningNeighborhood;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $guardName = (string) config('auth.defaults.guard', 'web');
    Role::findOrCreate('admin', $guardName);

    $adminUser = User::factory()->create(['email' => 'neighborhoods-coverage-admin@example.com']);
    $adminUser->assignRole('admin');
    $this->actingAs($adminUser);
});

it('preserves the neighborhood catalog without worker coverage columns', function (): void {
    $first = CleaningNeighborhood::factory()->create();
    $second = CleaningNeighborhood::factory()->create();

    $table = CleaningNeighborhoodsTable::configure(Table::make(new ListCleaningNeighborhoods()));
    expect($table->getColumn('name_ar'))->not->toBeNull()
        ->and($table->getColumn('workers_count'))->toBeNull()
        ->and($table->getColumn('coverage_level'))->toBeNull();
    expect(CleaningNeighborhood::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});
