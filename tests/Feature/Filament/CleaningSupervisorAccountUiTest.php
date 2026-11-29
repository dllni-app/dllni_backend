<?php

declare(strict_types=1);

use App\Filament\Resources\SystemUsers\Pages\ListSystemUsers;
use App\Filament\Resources\SystemUsers\SystemUserResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Workers\Pages\CreateWorker;
use App\Filament\Resources\Workers\Pages\ListWorkers;
use App\Models\CleaningWorkerDeposit;
use App\Models\User;
use App\Models\Worker;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Cleaning\Services\SupervisedTeamService;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::findOrCreate(SupervisedTeamService::ROLE, 'web');
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('presents a separate supervisor creation form without a worker or finance form', function (): void {
    $url = UserResource::getUrl('create', ['account' => 'supervisor'], isAbsolute: false);
    $this->get($url)->assertOk()->assertSee(__('cleaning_admin.supervisors.add'))
        ->assertSee(__('cleaning_admin.supervisors.description'))
        ->assertDontSee('worker_debt_limit')
        ->assertDontSee('initial_financial_transaction_type');
    Livewire::test(ListWorkers::class)
        ->assertActionExists('createWorker')
        ->assertActionExists('createSupervisor')
        ->assertActionExists('manageSupervisors');
    expect(Livewire::test(ListWorkers::class)->instance()->getCachedHeaderActions())
        ->not->toHaveKey('createCleaningWorker');
});

it('creates a supervisor identity without any worker or deposit row and authenticates through the existing supervisor app contract', function (): void {
    $secret = Str::random(24);
    $phone = '+963900123456';
    $workers = Worker::query()->count();
    $deposits = CleaningWorkerDeposit::query()->count();
    Livewire::withQueryParams(['account' => 'supervisor'])->test(CreateUser::class)
        ->assertSet('supervisorMode', true)
        ->fillForm([
            'name' => 'QA supervisor account',
            'phone' => $phone,
            'email' => null,
            'password' => $secret,
            'password_confirmation' => $secret,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $account = User::query()->where('phone', $phone)->firstOrFail();
    expect($account->getRoleNames()->all())->toBe([SupervisedTeamService::ROLE])
        ->and($account->module_type)->toBeNull()
        ->and($account->is_active)->toBeTrue()
        ->and($account->worker()->exists())->toBeFalse()
        ->and(Worker::query()->count())->toBe($workers)
        ->and(CleaningWorkerDeposit::query()->count())->toBe($deposits)
        ->and($account->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    Livewire::test(ListSystemUsers::class)->filterTable('module_type', 'supervisor')
        ->assertCanSeeTableRecords([$account]);
    $this->get(SystemUserResource::getUrl('index', ['filters' => ['module_type' => ['value' => 'supervisor']]], isAbsolute: false))
        ->assertOk()->assertSee('QA supervisor account');

    $this->postJson('/api/v1/supervisor/login', ['phone' => $phone, 'password' => $secret])
        ->assertOk()->assertJsonPath('data.user.id', $account->id);
});

it('prevents unrelated staff from opening supervisor creation and refuses a duplicate account phone', function (): void {
    $existing = User::factory()->create(['phone' => '0900123456', 'module_type' => null]);
    $existing->assignRole(SupervisedTeamService::ROLE);
    $secret = Str::random(24);
    Livewire::withQueryParams(['account' => 'supervisor'])->test(CreateUser::class)
        ->fillForm([
            'name' => 'Duplicate account',
            'phone' => '+963900123456',
            'password' => $secret,
            'password_confirmation' => $secret,
        ])
        ->call('create')->assertHasFormErrors(['phone']);
    Livewire::test(CreateWorker::class)->fillForm([
        'first_name' => 'Conflicting worker',
        'user_phone' => '+963900123456',
        'user_password' => $secret,
        'worker_debt_limit' => 1,
    ])->call('create')->assertHasFormErrors(['user_phone']);
    expect($existing->fresh()->hasRole(SupervisedTeamService::ROLE))->toBeTrue()
        ->and($existing->worker()->exists())->toBeFalse();

    $staff = User::factory()->create(['is_active' => true]);
    $staff->assignRole(Role::findOrCreate('Customer Support', 'web'));
    $this->actingAs($staff);
    $this->get(UserResource::getUrl('create', ['account' => 'supervisor'], isAbsolute: false))
        ->assertForbidden();
});
