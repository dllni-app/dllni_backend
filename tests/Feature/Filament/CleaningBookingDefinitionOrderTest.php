<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningEventTypes\Pages\ListCleaningEventTypes;
use App\Filament\Resources\CleaningHomeTypes\Pages\ListCleaningHomeTypes;
use App\Filament\Resources\CleaningRoomTypes\Pages\ListCleaningRoomTypes;
use App\Models\User;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningRoomType;
use Spatie\Permission\Models\Role;

it('reorders each booking definition within its own catalog and exposes the order to the app', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);

    foreach ([
        [ListCleaningHomeTypes::class, CleaningHomeType::query()->forSection('property')],
        [ListCleaningRoomTypes::class, CleaningRoomType::query()],
        [ListCleaningEventTypes::class, CleaningEventType::query()],
    ] as [$component, $query]) {
        $ids = (clone $query)->orderBy('sort_order')->orderBy('id')->pluck('id')->reverse()->values()->all();
        expect(count($ids))->toBeGreaterThan(1);
        Livewire::test($component)->call('reorderTable', $ids)->assertHasNoErrors();
        expect((clone $query)->orderBy('sort_order')->orderBy('id')->pluck('id')->all())->toBe($ids);
    }
    $events = CleaningEventType::query()->where('is_active', true)->orderBy('sort_order')->pluck('id')->all();
    $result = $this->getJson('/api/v1/user/cleaning/home/content')->assertOk()->json('occasionTypes');
    expect(collect($result)->pluck('eventTypeId')->all())->toBe($events);
});
