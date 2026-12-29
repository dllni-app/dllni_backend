<?php

declare(strict_types=1);

use App\Enums\AlertType;
use App\Enums\SystemAlertStatus;
use App\Enums\UserModuleType;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use App\Models\SystemAlert;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('records live worker coordinates, alerts admins immediately when GPS is turned off, and auto-resolves when re-enabled', function (): void {
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['is_active' => true, 'module_type' => null]);
    $admin->assignRole($adminRole);

    $workerUser = User::factory()->create([
        'name' => 'أحمد العامل',
        'phone' => '+963944112233',
        'is_active' => true,
        'module_type' => UserModuleType::CleaningWorker,
    ]);
    $worker = Worker::query()->create([
        'user_id' => $workerUser->id,
        'first_name' => 'أحمد',
        'is_active' => true,
        'is_suspended' => false,
    ]);

    Sanctum::actingAs($workerUser);

    // 1. Live coordinate update
    $this->postJson('/api/v1/cleaning/worker/current-location', [
        'latitude' => 33.5138,
        'longitude' => 36.2765,
        'location_services_enabled' => true,
        'permission_state' => 'always',
        'accuracy_m' => 12.5,
        'app_state' => 'background',
    ])->assertOk()
        ->assertJsonPath('locationServicesEnabled', true)
        ->assertJsonPath('alertActive', false);

    $row = DB::table('worker_latest_locations')->where('worker_id', $worker->id)->first();
    expect($row)->not->toBeNull()
        ->and((float) $row->latitude)->toBe(33.5138)
        ->and((float) $row->longitude)->toBe(36.2765)
        ->and((bool) $row->location_services_enabled)->toBeTrue()
        ->and($row->location_disabled_at)->toBeNull();

    // 2. Worker disables GPS -> preserves last coordinates, triggers immediate deduplicated SystemAlert + admin notification
    $this->postJson('/api/v1/cleaning/worker/current-location', [
        'location_services_enabled' => false,
        'permission_state' => 'always',
        'app_state' => 'background',
    ])->assertOk()
        ->assertJsonPath('locationServicesEnabled', false)
        ->assertJsonPath('alertActive', true);

    // Second report while still disabled must not spam duplicate alerts
    $this->postJson('/api/v1/cleaning/worker/current-location', [
        'location_services_enabled' => false,
        'permission_state' => 'always',
        'app_state' => 'background',
    ])->assertOk();

    $rowAfterOff = DB::table('worker_latest_locations')->where('worker_id', $worker->id)->first();
    expect((float) $rowAfterOff->latitude)->toBe(33.5138)
        ->and((bool) $rowAfterOff->location_services_enabled)->toBeFalse()
        ->and($rowAfterOff->location_disabled_at)->not->toBeNull();

    $alerts = SystemAlert::query()
        ->where('booking_type', 'worker')
        ->where('booking_id', $worker->id)
        ->where('alert_type', AlertType::WorkerLocationDisabled->value)
        ->get();

    expect($alerts)->toHaveCount(1)
        ->and($alerts->first()->status)->toBe(SystemAlertStatus::New)
        ->and($alerts->first()->payload['worker_name'])->toBe('أحمد العامل')
        ->and($alerts->first()->payload['worker_phone'])->toBe('+963944112233');

    expect($admin->fresh()->notifications()->count())->toBe(1);

    // 3. Admin live map endpoint shows worker with GPS disabled status
    $this->actingAs($admin, 'web')
        ->getJson(route('admin.cleaning-workers.live-locations'))
        ->assertOk()
        ->assertJsonPath('data.summary.disabled', 1)
        ->assertJsonPath('data.workers.0.workerId', $worker->id)
        ->assertJsonPath('data.workers.0.phone', '+963944112233')
        ->assertJsonPath('data.workers.0.gpsStatus', 'disabled');

    // 4. Worker re-enables GPS -> alert is automatically resolved and live map shows 'live'
    Sanctum::actingAs($workerUser);
    $this->postJson('/api/v1/cleaning/worker/current-location', [
        'latitude' => 33.5200,
        'longitude' => 36.2800,
        'location_services_enabled' => true,
        'permission_state' => 'always',
    ])->assertOk()
        ->assertJsonPath('locationServicesEnabled', true)
        ->assertJsonPath('alertActive', false);

    expect($alerts->first()->fresh()->status)->toBe(SystemAlertStatus::Resolved);

    $this->actingAs($admin, 'web')
        ->getJson(route('admin.cleaning-workers.live-locations'))
        ->assertOk()
        ->assertJsonPath('data.summary.live', 1)
        ->assertJsonPath('data.summary.disabled', 0)
        ->assertJsonPath('data.workers.0.gpsStatus', 'live');
});

it('registers all nine customer history relation managers on SystemUserResource', function (): void {
    expect(SystemUserResource::getRelations())->toHaveCount(9);
});
