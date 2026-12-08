<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\CleaningWorkerDeposit;
use App\Models\Dispute;
use App\Models\MasterProduct;
use App\Models\SystemAlert;
use App\Models\User;
use App\Models\Worker;
use App\Observers\CleaningWorkerDepositObserver;
use App\Services\Notifications\CachedFcmService;
use App\Services\Notifications\CachedFirebaseMessagingClient;
use DevKandil\NotiFire\Contracts\FcmServiceInterface;
use DevKandil\NotiFire\FcmService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\WorkerComplianceReviewCase;
use Modules\Cleaning\Observers\CleaningBookingCancellationAuditObserver;
use Modules\Cleaning\Policies\WorkerComplianceReviewCasePolicy;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Policies\DeliveryDriverPolicy;
use Modules\Delivery\Policies\DeliveryOrderPolicy;
use Modules\Resturants\Models\Category;
use Modules\Resturants\Models\Offer;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Product;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Models\RestaurantGroupOrder;
use Modules\Resturants\Models\RestaurantGroupOrderParticipant;
use Modules\Resturants\Models\RestaurantOrderDispute;
use Modules\Resturants\Policies\OrderPolicy;
use Modules\Resturants\Policies\RestaurantOrderDisputePolicy;
use Modules\Resturants\Policies\RestaurantPolicy;
use Modules\Supermarket\Models\SmCoupon;
use Modules\Supermarket\Models\SmOffer;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmOrderDispute;
use Modules\Supermarket\Models\SmOrderDisputeMessage;
use Modules\Supermarket\Models\SmProduct;
use Modules\Supermarket\Models\SmStore;
use Modules\Supermarket\Models\SmStoreDailyStat;
use Modules\Supermarket\Models\SmStoreDocument;
use Modules\Supermarket\Models\SmStoreTrustLog;
use Modules\Supermarket\Policies\SmCouponPolicy;
use Modules\Supermarket\Policies\SmOfferPolicy;
use Modules\Supermarket\Policies\SmOrderDisputeMessagePolicy;
use Modules\Supermarket\Policies\SmOrderDisputePolicy;
use Modules\Supermarket\Policies\SmOrderPolicy;
use Modules\Supermarket\Policies\SmProductPolicy;
use Modules\Supermarket\Policies\SmStoreDailyStatPolicy;
use Modules\Supermarket\Policies\SmStoreDocumentPolicy;
use Modules\Supermarket\Policies\SmStorePolicy;
use Modules\Supermarket\Policies\SmStoreTrustLogPolicy;
use Modules\User\Models\MarketingOffer;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CachedFirebaseMessagingClient::class);
        $this->app->bind(FcmService::class, CachedFcmService::class);
        $this->app->bind(FcmServiceInterface::class, CachedFcmService::class);
        $this->app->useLangPath(base_path('lang'));
    }

    public function boot(): void
    {
        Gate::policy(WorkerComplianceReviewCase::class, WorkerComplianceReviewCasePolicy::class);

        $this->app->useLangPath(base_path('lang'));

        $this->configureLocalPublicStorageUrl();

        RateLimiter::for('cleaning-start-verification', function (Request $request): Limit {
            $userId = $request->user()?->id ?? 'guest';
            $orderId = (string) $request->route('order');

            return Limit::perMinute(5)->by($userId.'|'.$orderId);
        });

        CleaningBooking::observe(CleaningBookingCancellationAuditObserver::class);
        CleaningWorkerDeposit::observe(CleaningWorkerDepositObserver::class);

        $this->bootModelsDefaults();
        $this->bootMorphMap();
        $this->bootBroadcastChannels();
        $this->bootRestaurantPolicies();
        $this->bootSupermarketPolicies();
        $this->bootDeliveryPolicies();
    }

    /**
     * A browser on the development host uses 127.0.0.1, while Android emulator
     * requests use the emulator-only alias 10.0.2.2. An absolute public-disk
     * URL frozen to either host makes the same asset inaccessible to the other.
     * Keep production disk URLs unchanged and limit request-host reflection to
     * an explicit allowlist of loopback/emulator names in the local environment.
     */
    private function configureLocalPublicStorageUrl(): void
    {
        if (! $this->app->environment('local') || ! $this->app->bound('request')) {
            return;
        }

        $request = $this->app->make('request');
        if (! $request instanceof Request
            || ! in_array($request->getHost(), ['127.0.0.1', 'localhost', '10.0.2.2'], true)) {
            return;
        }

        config()->set('filesystems.disks.public.url', $request->getSchemeAndHttpHost().'/storage');
    }

    private function bootDeliveryPolicies(): void
    {
        Gate::policy(DeliveryOrder::class, DeliveryOrderPolicy::class);
        Gate::policy(DeliveryDriver::class, DeliveryDriverPolicy::class);
    }

    private function bootRestaurantPolicies(): void
    {
        Gate::policy(Restaurant::class, RestaurantPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(RestaurantOrderDispute::class, RestaurantOrderDisputePolicy::class);
    }

    private function bootSupermarketPolicies(): void
    {
        Gate::policy(SmStore::class, SmStorePolicy::class);
        Gate::policy(SmStoreDocument::class, SmStoreDocumentPolicy::class);
        Gate::policy(SmStoreTrustLog::class, SmStoreTrustLogPolicy::class);
        Gate::policy(SmProduct::class, SmProductPolicy::class);
        Gate::policy(SmOffer::class, SmOfferPolicy::class);
        Gate::policy(SmCoupon::class, SmCouponPolicy::class);
        Gate::policy(SmOrder::class, SmOrderPolicy::class);
        Gate::policy(SmOrderDispute::class, SmOrderDisputePolicy::class);
        Gate::policy(SmOrderDisputeMessage::class, SmOrderDisputeMessagePolicy::class);
        Gate::policy(SmStoreDailyStat::class, SmStoreDailyStatPolicy::class);
    }

    private function bootBroadcastChannels(): void
    {
        Broadcast::channel('vote.{voteId}', function (User $user, int $voteId): bool {
            return (int) $user->id !== 0;
        }, ['guards' => ['sanctum']]);

        Broadcast::channel('group-order.{groupOrderId}', function (User $user, int $groupOrderId): bool {
            $isOrganizer = RestaurantGroupOrder::query()
                ->whereKey($groupOrderId)
                ->where('user_id', $user->id)
                ->exists();

            if ($isOrganizer) {
                return true;
            }

            return RestaurantGroupOrderParticipant::query()
                ->where('group_order_id', $groupOrderId)
                ->where('user_id', $user->id)
                ->exists();
        }, ['guards' => ['sanctum']]);

        Broadcast::channel('cleaning-booking.{bookingId}', function (User $user, int $bookingId): bool {
            $booking = CleaningBooking::query()->find($bookingId);

            if (! $booking) {
                return false;
            }

            if ($booking->customer_id === $user->id) {
                return true;
            }

            // Custody is now held by the active booking-level supervisor.
            // Session-level supervisor assignments belonged to retired visits.
            if ($user->is_active && $booking->supervisorAssignments()
                ->where('supervisor_user_id', $user->id)
                ->where('active_slot', 1)
                ->whereNull('released_at')
                ->exists()) {
                return true;
            }

            if ($user->worker && $booking->worker_id === $user->worker->id) {
                return true;
            }

            if ($user->worker && $booking->workerAssignments()
                ->where('worker_id', $user->worker->id)
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
                ->exists()) {
                return true;
            }

            return false;
        }, ['guards' => ['sanctum']]);

        Broadcast::channel('cleaning-supervisor.{supervisorUserId}', function (User $user, int $supervisorUserId): bool {
            return $user->is_active && (int) $user->id === $supervisorUserId
                && $user->hasRole(\Modules\Cleaning\Services\SupervisedTeamService::ROLE);
        }, ['guards' => ['sanctum']]);

        Broadcast::channel('cleaning-worker.{workerId}', function (User $user, int $workerId): bool {
            return (int) ($user->worker?->id ?? 0) === $workerId;
        }, ['guards' => ['sanctum']]);

        Broadcast::channel('cleaning-customer.{customerId}', function (User $user, int $customerId): bool {
            return (int) $user->id === $customerId;
        }, ['guards' => ['sanctum']]);

        Broadcast::routes(['middleware' => ['auth:sanctum']]);
    }

    private function bootMorphMap(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
            'worker' => Worker::class,
            'dispute' => Dispute::class,
            'master_product' => MasterProduct::class,
            'category' => Category::class,
            'restaurant_food_category' => \Modules\Resturants\Models\FoodDiscoveryCategory::class,
            'offer' => Offer::class,
            'product' => Product::class,
            'restaurant' => Restaurant::class,
            'restaurant_order' => Order::class,
            'restaurant_order_dispute' => RestaurantOrderDispute::class,
            'sm_store' => SmStore::class,
            'supermarket_order' => SmOrder::class,
            'sm_product' => SmProduct::class,
            'sm_offer' => SmOffer::class,
            'sm_coupon' => SmCoupon::class,
            'sm_order_dispute' => SmOrderDispute::class,
            'sm_store_document' => SmStoreDocument::class,
            'marketing_offer' => MarketingOffer::class,
            'cleaning_booking' => CleaningBooking::class,
            'cleaning_booking_session' => CleaningBookingSession::class,
            'event_booking' => \Modules\Cleaning\Models\EventBooking::class,
            'delivery_company' => DeliveryCompany::class,
            'delivery_company_staff' => \Modules\Delivery\Models\DeliveryCompanyStaff::class,
            'delivery_driver' => DeliveryDriver::class,
            'delivery_order' => DeliveryOrder::class,
            'system_alert' => SystemAlert::class,
            'cleaning_worker_deposit' => CleaningWorkerDeposit::class,
            'cleaning_deposit_transaction' => \App\Models\CleaningDepositTransaction::class,
            'cleaning_deposit_setting' => \App\Models\CleaningDepositSetting::class,
            'cleaning_financial_setting' => \App\Models\CleaningFinancialSetting::class,
            'restaurant_financial_setting' => \App\Models\RestaurantFinancialSetting::class,
        ]);
    }

    private function bootModelsDefaults(): void
    {
        Model::unguard();
    }
}
