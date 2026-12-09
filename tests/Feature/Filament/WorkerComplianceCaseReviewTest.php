<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Filament\Resources\WorkerComplianceCases\WorkerComplianceCaseResource;
use App\Filament\Resources\Workers\Support\WorkerGpsIndicator;
use App\Models\User;
use App\Models\Worker;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Models\WorkerComplianceReviewCase;
use Modules\Cleaning\Services\WorkerComplianceCaseReviewService;
use Modules\Cleaning\Services\WorkerComplianceReviewerNotificationService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(filament()->getPanel('admin'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function complianceReviewer(array $permissions = []): User
{
    $role = Role::findOrCreate('Cleaning Ops Manager', 'web');
    $user = User::factory()->create();
    $user->assignRole($role);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user->fresh();
}

function complianceCase(): WorkerComplianceReviewCase
{
    $workerUser = User::factory()->create(['module_type' => UserModuleType::CleaningWorker->value]);
    $worker = Worker::factory()->create(['user_id' => $workerUser->id]);

    return WorkerComplianceReviewCase::query()->create([
        'worker_id' => $worker->id,
        'site_key' => hash('sha256', 'test-site'),
        'observation_started_at' => now()->subMinutes(15),
        'observation_ended_at' => now(),
        'sample_count' => 5,
        'distance_band' => 'within_25m',
        'accuracy_band' => 'within_10m',
        'rule_version' => 'pilot-v1',
        'reason_code' => 'potential_visit_needs_review',
        'status' => 'new',
        'public_reference' => (string) Illuminate\Support\Str::uuid(),
        'dedupe_key' => hash('sha256', Illuminate\Support\Str::uuid()->toString()),
    ]);
}

it('denies direct queue and case URLs without the dedicated review permission', function (): void {
    $case = complianceCase();
    $reviewer = complianceReviewer();
    $this->actingAs($reviewer);

    $this->get(WorkerComplianceCaseResource::getUrl('index', [], isAbsolute: false))->assertForbidden();
    $this->get(WorkerComplianceCaseResource::getUrl('view', ['record' => $case], isAbsolute: false))->assertForbidden();
});

it('shows the previous customer name without exposing addresses or technical evidence', function (): void {
    $case = complianceCase();
    $customer = User::factory()->create(['name' => 'Proximity Customer Fixture']);
    $booking = \Tests\Support\HistoricalCleaningBookingFixture::create([
        'customer_id' => $customer->id,
        'status' => \Modules\Cleaning\Enums\CleaningBookingStatus::Completed->value,
        'address_latitude' => 33.5138,
        'address_longitude' => 36.2765,
    ]);
    $case->update(['cleaning_booking_id' => $booking->id]);
    $reviewer = complianceReviewer(['cleaning.worker_compliance.cases.view']);
    $this->actingAs($reviewer);

    $this->get(WorkerComplianceCaseResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee($case->worker->user->name)
        ->assertSee($customer->name)
        ->assertSee($case->observedDurationLabel())
        ->assertDontSee(__('worker_compliance.fields.booking_reference'))
        ->assertDontSee('33.5138')
        ->assertDontSee(__('worker_compliance.fields.samples'))
        ->assertDontSee($case->site_key);

    \Livewire\Livewire::test(\App\Filament\Resources\WorkerComplianceCases\Pages\ListWorkerComplianceCases::class)
        ->searchTable($case->worker->user->name)
        ->assertCanSeeTableRecords([$case]);
    \Livewire\Livewire::test(\App\Filament\Resources\WorkerComplianceCases\Pages\ListWorkerComplianceCases::class)
        ->searchTable($customer->name)
        ->assertCanSeeTableRecords([$case]);

    $this->get(WorkerComplianceCaseResource::getUrl('view', ['record' => $case], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee($customer->name)
        ->assertSee($case->observedDurationLabel())
        ->assertDontSee(__('worker_compliance.fields.booking_reference'))
        ->assertDontSee('33.5138')
        ->assertDontSee(__('worker_compliance.fields.samples'))
        ->assertDontSee($case->site_key);

    $event = $case->events()->where('event_type', 'evidence_viewed')->first();
    expect($event)->not->toBeNull()
        ->and($event->actor_user_id)->toBe($reviewer->id)
        ->and($event->case_reference)->toBe($case->public_reference);
});

it('locks claims, requires the assigned reviewer for resolution, and requires an independent second reviewer to confirm', function (): void {
    $case = complianceCase();
    $case->forceFill(['created_at' => now()->subMinutes(2)])->save();
    $firstReviewer = complianceReviewer([
        'cleaning.worker_compliance.cases.view',
        'cleaning.worker_compliance.cases.claim',
        'cleaning.worker_compliance.cases.review',
        'cleaning.worker_compliance.cases.confirm',
    ]);
    $secondReviewer = complianceReviewer([
        'cleaning.worker_compliance.cases.view',
        'cleaning.worker_compliance.cases.claim',
        'cleaning.worker_compliance.cases.confirm',
    ]);
    $service = app(WorkerComplianceCaseReviewService::class);

    $service->claim($case, $firstReviewer);

    expect(fn () => $service->claim($case->fresh(), $secondReviewer))
        ->toThrow(ValidationException::class);
    expect(fn () => $service->confirmViolation($case->fresh(), $firstReviewer, 'Location proximity only.', 'evidence-42', now()))
        ->toThrow(ValidationException::class);

    $opportunityAt = now()->subMinute()->startOfSecond();
    $service->confirmViolation($case->fresh(), $secondReviewer, 'Independent evidence reviewed.', 'evidence-42', $opportunityAt);

    $case->refresh();
    $event = $case->events()->where('event_type', 'confirmed_violation')->firstOrFail();

    expect($case->status)->toBe('confirmed_violation')
        ->and($case->expires_at)->not->toBeNull()
        ->and($event->actor_user_id)->toBe($secondReviewer->id)
        ->and($event->independent_evidence_reference)->toBe('evidence-42')
        ->and($event->worker_response_opportunity_at->equalTo($opportunityAt))->toBeTrue()
        ->and($event->case_reference)->toBe($case->public_reference)
        ->and($event->expires_at)->not->toBeNull();
});

it('rejects confirmation when the worker response opportunity predates the case', function (): void {
    $case = complianceCase();
    $firstReviewer = complianceReviewer([
        'cleaning.worker_compliance.cases.view',
        'cleaning.worker_compliance.cases.claim',
    ]);
    $secondReviewer = complianceReviewer([
        'cleaning.worker_compliance.cases.view',
        'cleaning.worker_compliance.cases.confirm',
    ]);
    $service = app(WorkerComplianceCaseReviewService::class);
    $service->claim($case, $firstReviewer);

    expect(fn () => $service->confirmViolation(
        $case->fresh(),
        $secondReviewer,
        'Independent evidence reviewed.',
        'evidence-42',
        now()->subDay(),
    ))->toThrow(ValidationException::class);
});

it('notifies only authorized active administrators without exposing locations', function (): void {
    config()->set('cleaning.worker_compliance.enabled', true);
    $authorized = complianceReviewer(['cleaning.worker_compliance.cases.view']);
    $unauthorized = complianceReviewer();
    $inactive = complianceReviewer(['cleaning.worker_compliance.cases.view']);
    $inactive->forceFill(['is_active' => false])->save();
    $workerUser = User::factory()->create(['module_type' => UserModuleType::CleaningWorker->value]);
    $workerUser->givePermissionTo(Permission::findOrCreate('cleaning.worker_compliance.cases.view', 'web'));
    $reference = (string) Illuminate\Support\Str::uuid();

    app(WorkerComplianceReviewerNotificationService::class)->notifyForNewCase($reference);

    expect($authorized->notifications()->count())->toBe(1)
        ->and($unauthorized->notifications()->count())->toBe(0)
        ->and($inactive->notifications()->count())->toBe(0)
        ->and($workerUser->notifications()->count())->toBe(0);
    $message = json_encode($authorized->notifications()->firstOrFail()->data, JSON_THROW_ON_ERROR);
    expect($message)->toContain($reference)
        ->not->toContain('latitude')
        ->not->toContain('longitude')
        ->not->toContain('site_key');
});


it('renders only proximity observations without the retired aggregate statistics', function (): void {
    $reviewer = complianceReviewer([
        'cleaning.worker_compliance.cases.view',
        'cleaning.worker_compliance.overview.view',
    ]);
    $this->actingAs($reviewer);

    // The review workspace is available independently of collection rollout.
    config()->set('cleaning.worker_compliance.enabled', false);

    $this->get(WorkerComplianceCaseResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee(__('worker_compliance.empty'))
        ->assertDontSee(__('worker_compliance.overview.enrolled'))
        ->assertDontSee(__('worker_compliance.overview.recent_contact'))
        ->assertDontSee(__('worker_compliance.overview.unresolved'));

    expect(array_key_exists('matching_enabled', config('cleaning.worker_compliance')))->toBeFalse()
        ->and(array_key_exists('notifications_enabled', config('cleaning.worker_compliance')))->toBeFalse();

    $this->actingAs(complianceReviewer(['cleaning.worker_compliance.cases.view']));
    $this->get(WorkerComplianceCaseResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertDontSee(__('worker_compliance.overview.enrolled'));
});

it('shows GPS health only from a current authorized device report', function (): void {
    config()->set('cleaning.worker_compliance.enabled', true);
    config()->set('cleaning.worker_compliance.privacy_policy_url', 'https://example.test/worker-privacy');
    config()->set('cleaning.worker_compliance.enabled_platforms', ['android']);
    config()->set('cleaning.worker_compliance.minimum_supported_build', '1');
    config()->set('cleaning.worker_compliance.notice_version', 'notice-test');

    $this->actingAs(complianceReviewer(['cleaning.worker_compliance.overview.view']));
    $createState = function (array $overrides = [], array $workerOverrides = []): Worker {
        $user = User::factory()->create(['module_type' => UserModuleType::CleaningWorker->value]);
        $worker = Worker::factory()->create([
            'user_id' => $user->id, 'is_active' => true, 'is_suspended' => false,
            ...$workerOverrides,
        ]);

        \Illuminate\Support\Facades\DB::table('worker_compliance_states')->insert([
            'worker_id' => $worker->id,
            'is_enrolled' => true,
            'platform' => 'android',
            'build' => '1',
            'epoch' => (string) \Illuminate\Support\Str::uuid(),
            'notice_version' => 'notice-test',
            'lease_expires_at' => now()->addHour(),
            'last_contact_at' => now()->subMinute(),
            'last_reported_permission_state' => 'always',
            'last_reported_location_services_enabled' => true,
            ...$overrides,
        ]);
        return WorkerGpsIndicator::withHealth(Worker::query()->with('user'))->findOrFail($worker->id);
    };

    $enabled = $createState();
    expect(WorkerGpsIndicator::status($enabled))->toBe('enabled')
        ->and(WorkerGpsIndicator::status($createState(['last_reported_location_services_enabled' => false])))->toBe('disabled')
        ->and(WorkerGpsIndicator::status($createState(['last_reported_permission_state' => 'denied'])))->toBe('permission')
        ->and(WorkerGpsIndicator::status($createState(['last_reported_location_services_enabled' => null])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['revoked_at' => now()])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['lease_expires_at' => now()->subMinute()])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['notice_version' => 'old-notice'])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState([], ['is_suspended' => true])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['last_contact_at' => now()->subMinutes(6)])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['epoch' => null])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['build' => '0.9'])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['platform' => 'ios'])))->toBe('unknown')
        ->and(WorkerGpsIndicator::status($createState(['is_enrolled' => false])))->toBe('unknown');

    expect((string) WorkerGpsIndicator::name($enabled, '<script>alert(1)</script>'))
        ->toContain('#22c55e', '&lt;script&gt;')
        ->not->toContain('<script>');

    // Exercise the real Filament worker list as well as the status resolver.
    $admin = complianceReviewer(['workers.view', 'cleaning.worker_compliance.overview.view']);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    $this->get(\App\Filament\Resources\Workers\WorkerResource::getUrl('index', [], isAbsolute: false))
        ->assertSuccessful()
        ->assertSee('role="img" aria-label="'.__('worker_compliance.gps.enabled').'"', false)
        ->assertSee('role="img" aria-label="'.__('worker_compliance.gps.disabled').'"', false)
        ->assertSee('role="img" aria-label="'.__('worker_compliance.gps.permission').'"', false)
        ->assertSee('role="img" aria-label="'.__('worker_compliance.gps.unknown').'"', false);

    config()->set('cleaning.worker_compliance.privacy_policy_url', '');
    expect(WorkerGpsIndicator::status($enabled))->toBe('unknown');

    $this->actingAs(complianceReviewer());
    expect(WorkerGpsIndicator::status($enabled))->toBe('unknown')
        ->and(WorkerGpsIndicator::name($enabled, 'Worker'))->toBe('Worker');
});
