<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Enums\WorkerCustomerRatingType;
use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Filament\Resources\Workers\Pages\ViewWorker;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerCustomerRating;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app()->setLocale('ar');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $adminRole = Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $this->actingAs($admin);
});

it('shares the operational worker profile and keeps financial details in a separate tab', function (): void {
    $workerUser = User::factory()->create([
        'name' => 'رنا أحمد',
        'email' => 'rana.worker@example.com',
        'phone' => '0999000001',
        'module_type' => UserModuleType::CleaningWorker->value,
    ]);

    $customer = User::factory()->create([
        'name' => 'آلاء محمود',
        'phone' => '0999000002',
    ]);

    $worker = Worker::factory()->create([
        'user_id' => $workerUser->id,
        'first_name' => 'رنا',
        'total_completed_jobs' => 42,
        'trust_score' => 91,
        'acceptance_rate' => 87.5,
        'cancellation_rate' => 4.5,
        'open_disputes_count' => 2,
        'default_working_hours' => json_encode([
            'sunday' => [
                'available' => true,
                'data' => [
                    ['08:00' => '17:00'],
                ],
            ],
            'monday' => [
                'available' => false,
                'data' => [],
            ],
        ], JSON_THROW_ON_ERROR),
    ]);

    WorkerCustomerRating::query()->create([
        'booking_id' => 501,
        'booking_type' => CleaningBooking::class,
        'worker_id' => $worker->id,
        'customer_id' => $customer->id,
        'rating_type' => WorkerCustomerRatingType::CustomerToWorker->value,
        'rating' => 5,
        'comment' => 'التزام ممتاز بالمواعيد وجودة العمل.',
    ]);

    WorkerCustomerRating::query()->create([
        'booking_id' => 501,
        'booking_type' => CleaningBooking::class,
        'worker_id' => $worker->id,
        'customer_id' => $customer->id,
        'rating_type' => WorkerCustomerRatingType::WorkerToCustomer->value,
        'rating' => 2,
        'comment' => 'تقييم داخلي يجب ألا يظهر في ملف العامل.',
    ]);

    $url = WorkerResource::getUrl('view', ['record' => $worker], isAbsolute: false);
    $this->get(CleaningWorkerResource::getUrl('view', ['record' => $worker], isAbsolute: false))->assertRedirect($url);
    $this->get($url)
        ->assertSuccessful()
        ->assertSee('إحصائيات')
        ->assertSee(__('cleaning_admin.worker_workspace.completed_records'))
        ->assertDontSee('أوقات العمل')
        ->assertDontSee('موقع بدء المهمة')
        ->assertDontSee('مناطق العمل')
        ->assertDontSee(__('cleaning_admin.worker_workspace.administration'))
        ->assertDontSee('تقييم داخلي يجب ألا يظهر في ملف العامل.')
        ->assertDontSee('ملخص المبالغ')
        ->assertDontSee('قيمة الدين')
        ->assertDontSee('حالة مبلغ التأمين')
        ->assertDontSee('الإجراءات المالية')
        ->assertDontSee('الإيرادات')
        ->assertDontSee('إجمالي الإيداع');

    Livewire::test(ViewWorker::class, ['record' => $worker->getRouteKey()])
        ->set('workerSection', 'reviews')
        ->assertSee('التقييمات والتعليقات')
        ->assertSee('العميل')
        ->assertSee('آلاء محمود')
        ->assertSee('تقييم العميل للعامل')
        ->assertSee('التزام ممتاز بالمواعيد وجودة العمل.')
        ->assertSee('طلب تنظيف #501')
        ->assertDontSee('تقييم داخلي يجب ألا يظهر في ملف العامل.')
        ->call('selectRatingDirection', 'worker_to_customer')
        ->assertSee('تقييم داخلي يجب ألا يظهر في ملف العامل.')
        ->assertDontSee('التزام ممتاز بالمواعيد وجودة العمل.')
        ->call('selectRatingDirection', 'customer_to_worker')
        ->assertSee('التزام ممتاز بالمواعيد وجودة العمل.')
        ->assertDontSee('ملخص المبالغ')
        ->set('workerSection', 'finance')
        ->assertSee('ملخص المبالغ')
        ->assertSee('ملخص التأمين')
        ->assertDontSee(__('cleaning_admin.worker_workspace.settlement_history'))
        ->assertDontSee(__('cleaning_admin.worker_workspace.account_finance'))
        ->set('workerSection', 'profile')
        ->assertDontSee('ملخص المبالغ');

    $this->get(WorkerResource::getUrl('view', ['record' => $worker, 'section' => 'finance'], isAbsolute: false))
        ->assertOk()->assertSee('ملخص التأمين');
});
