<?php

declare(strict_types=1);

use App\Services\DeliverySystemAlertGenerator;
use App\Services\RestaurantSystemAlertGenerator;
use App\Services\SupermarketSystemAlertGenerator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningNeighborhoodResolver;
use Modules\Delivery\Jobs\RecoverDriverTrustScoreJob;
use Modules\Supermarket\Jobs\DispatchDueSmartListSchedulesJob;
use Modules\Supermarket\Services\OpenFoodFactsMasterProductImportService;
use Modules\User\Services\RestaurantGroupOrderService;
use Modules\User\Models\UserAddress;

// Sample purging and matching reconciliation are scheduled centrally by
// CleaningServiceProvider; do not duplicate those jobs here.

Artisan::command('payments:recover', function (\App\Services\Payments\CustomerPaymentRecovery $recovery): void {
    $recovery->run();
})->purpose('Recover persisted Sham Cash sandbox payment work');

Schedule::command('payments:recover')->everyMinute()->withoutOverlapping();

// A generic status alert is not evidence of wrongdoing and never includes
// worker identities, customer addresses, or coordinates.
Artisan::command('cleaning:notify-stale-compliance-workers', function (
    Modules\Cleaning\Services\WorkerComplianceHealthAlertService $alerts
): int {
    $count = $alerts->notifyIfNeeded();
    $this->info('Compliance health accounts requiring review: '.$count);

    return 0;
})->purpose('Notify authorized cleaning administrators of pilot location outages');

Schedule::command('cleaning:notify-stale-compliance-workers')
    ->everyThirtyMinutes()->withoutOverlapping();

// Read-only V3 launch readiness: never changes configuration or lifts financial guards.
Artisan::command('cleaning:v3-readiness {--json : Output machine-readable preflight}', function (
    Modules\Cleaning\Services\CleaningV3ReleaseReadinessAuditService $audit
): int {
    $result = $audit->audit();
    if ($this->option('json')) {
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    } else {
        foreach ($result['checks'] as $check) {
            $this->line(($check['pass'] ? 'PASS' : 'BLOCKED').' '.$check['code'].': '.$check['explanation']);
        }
        $this->info('Checked: '.$result['counts']['total'].'; blocked: '.$result['counts']['blocked']);
    }

    return $result['readyForCommercialLaunch'] ? 0 : 2;
})->purpose('Read-only structural and financial readiness audit for Cleaning V3');

Artisan::command('cleaning:v3-qa-readiness {--database-only}', function (
    Modules\Cleaning\Services\CleaningV3QaEnvironment $environment
): int {
    $localDatabase = $environment->isLocalDatabase();
    $checks = ['authorizedLocalMysql' => $localDatabase];
    if (! $this->option('database-only')) {
        $checks += [
            'qaSigningConfigured' => $localDatabase && $environment->signingKey() !== null,
            'qaCatalogVerified' => $localDatabase && Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::qaDigest() !== null,
        ];
        foreach (['admin_publication_enabled', 'read_enabled', 'cash_quote_enabled',
            'new_quote_archive_enabled', 'new_booking_admission_enabled', 'operational_approval_enabled'] as $capability) {
            $checks[$capability] = config('cleaning_v3_catalog.'.$capability) === true;
        }
    }
    $ready = ! in_array(false, $checks, true);
    $this->line(json_encode(['scope' => 'local-qa-preflight', 'ready' => $ready, 'checks' => $checks], JSON_THROW_ON_ERROR));

    return $ready ? 0 : 2;
})->purpose('Check the existing local Cleaning V3 QA environment without writing data');

// Explicit operator retry; the same signed-price, funding and release checks
// as initial confirmation are always applied. No synthetic approving actor.
Artisan::command('cleaning:v3-admit-pending {--booking= : Inspect one booking ID} {--dry-run : Report blockers without approving}', function (
    Modules\Cleaning\Services\CleaningV3OperationalApprovalService $service,
    Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview $review
): int {
    $dryRun = (bool) $this->option('dry-run');
    $bookingId = $this->option('booking');
    if ($bookingId !== null && (! ctype_digit((string) $bookingId) || (int) $bookingId < 1)) {
        $this->error('A positive booking ID is required.');
        return 2;
    }
    if (! $dryRun && ! config('cleaning_v3_catalog.operational_approval_enabled', false)) {
        $this->error('V3_OPERATIONAL_APPROVAL_DISABLED');
        return 2;
    }

    $admitted = 0;
    $blocked = 0;
    $checked = 0;
    CleaningBooking::query()->where('contract_version', 'v3')->where('status', 'pending')
        ->where('property_details->v3_admission_hold', true)
        ->when($bookingId !== null, fn ($query) => $query->whereKey((int) $bookingId))
        ->orderBy('id')->chunkById(50, function ($bookings) use ($service, $review, $dryRun, &$admitted, &$blocked, &$checked): void {
            foreach ($bookings as $booking) {
                $checked++;
                try {
                    if ($dryRun) {
                        $result = $review->inspect((int) $booking->id);
                        $codes = $result['blockers'] ?? [];
                        if ($codes === [] && ($result['canDispatch'] ?? false)) {
                            $this->line('READY booking='.$booking->id);
                            continue;
                        }
                    } else {
                        $result = $service->admitAutomatically((int) $booking->id);
                        if ($result['approved'] ?? false) {
                            $admitted += (int) ! ($result['replayed'] ?? false);
                            $this->line('APPROVED booking='.$booking->id);
                            continue;
                        }
                        $codes = $result['blockers'] ?? [];
                    }
                    $blocked++;
                    $this->warn('BLOCKED booking='.$booking->id.' '.implode(',', $codes ?: ['UNKNOWN_ADMISSION_BLOCKER']));
                } catch (\DomainException $e) {
                    $blocked++;
                    $this->warn('BLOCKED booking='.$booking->id.' '.$e->getMessage());
                }
            }
        });
    $this->info('V3 bookings checked: '.$checked.'; admitted: '.$admitted.'; blocked: '.$blocked);
    return $blocked > 0 ? 2 : 0;
})->purpose('Diagnose or retry held V3 bookings through the verified operational approval policy');

// Do not schedule approval retries without an explicit operational rollout.

// V3 dispatch escalation writes only durable notice intentions. Delivery
// must be retried through an audited outbox adapter; no cancellation occurs.
Artisan::command('cleaning:v3-escalate-incomplete-visits', function (
    Modules\Cleaning\Services\CleaningV3VisitDispatchService $service
): int {
    $count = $service->escalateDue();
    $this->info('Escalated V3 visits: '.$count);

    return 0;
})->purpose('Record six-hour V3 visit shortages and enqueue customer/admin notice intentions');

Schedule::command('cleaning:v3-escalate-incomplete-visits')
    ->everyFiveMinutes()->withoutOverlapping();

// In-app database notifications only; this does not claim FCM delivery.
Artisan::command('cleaning:v3-deliver-dispatch-notices', function (
    Modules\Cleaning\Services\CleaningV3DispatchNoticeDeliveryService $service
): int {
    $stats = $service->deliverPending();
    $this->info('V3 notice inbox delivery: '.json_encode($stats));

    return 0;
})->purpose('Persist V3 search shortage alerts to customer and dashboard admin inboxes');

Schedule::command('cleaning:v3-deliver-dispatch-notices')
    ->everyFiveMinutes()->withoutOverlapping();

Artisan::command('cleaning:v3-preferred-worker-windows', function (
    Modules\Cleaning\Services\CleaningV3PreferredWorkerDispatchService $service,
    Modules\Cleaning\Services\CleaningV3DispatchNoticeDeliveryService $notices
): int {
    $this->info('Preferred-worker windows advanced: '.$service->processDue());
    $notices->deliverPending();
    return 0;
})->purpose('Advance preferred-worker response and customer replacement windows');

Schedule::command('cleaning:v3-preferred-worker-windows')->everyMinute()->withoutOverlapping();

Artisan::command('cleaning:expand-geographic-dispatch', function (): int {
    CleaningBooking::query()
        ->where(function ($query): void {
            $query->where(function ($legacy): void {
                $legacy->where(fn ($contract) => $contract->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3'))
                    ->whereIn('status', ['pending', 'worker_assigned'])
                    ->whereDate('scheduled_date', '>=', today());
            })->orWhere(function ($v3): void {
                $v3->where('contract_version', 'v3')
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->where('property_details->v3_admission_hold', false)
                    ->whereHas('sessions', fn ($visit) => $visit->whereIn('status', ['scheduled', 'worker_assigned'])
                        ->whereDate('scheduled_date', '>=', today()));
            });
        })
        ->whereNotNull('address_latitude')
        ->whereNotNull('address_longitude')
        ->where('created_at', '<=', now()->subMinutes(15))
        ->orderBy('id')
        ->chunkById(100, function ($bookings): void {
            foreach ($bookings as $booking) {
                if (app(Modules\Cleaning\Services\CleaningGeographicDispatchService::class)->hasOpenWorkerSlots($booking)) {
                    App\Jobs\NotifyEligibleWorkersNewOrderJob::dispatch((int) $booking->id);
                }
            }
        });

    return 0;
})->purpose('Expand cleaning booking dispatch radius every fifteen minutes up to 50 km; urgent same-day orders notify all eligible workers regardless of radius');

Schedule::command('cleaning:expand-geographic-dispatch')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('cleaning:resolve-last-hour-coverage', function (
    Modules\Cleaning\Services\CleaningLastHourCoverageService $service
): int {
    $outcome = $service->processDue();
    $this->info('Last-hour cleaning coverage: '.json_encode($outcome));

    return 0;
})->purpose('Cancel unmatched bookings only one hour before start, and ask customers about partial teams');

Schedule::command('cleaning:resolve-last-hour-coverage')
    ->everyMinute()->withoutOverlapping();

Artisan::command('restaurant:generate-system-alerts', function (RestaurantSystemAlertGenerator $generator): int {
    $count = $generator->handle();

    $this->info("Restaurant alerts generated: {$count}");

    return 0;
})->purpose('Generate proactive system alerts for restaurant operations');

Schedule::command('restaurant:generate-system-alerts')->everyFiveMinutes();

Artisan::command('supermarket:generate-system-alerts', function (SupermarketSystemAlertGenerator $generator): int {
    $count = $generator->handle();
    $this->info("Supermarket alerts generated: {$count}");

    return 0;
})->purpose('Generate proactive system alerts for supermarket operations');

Schedule::command('supermarket:generate-system-alerts')->everyFiveMinutes();

Artisan::command('delivery:generate-system-alerts', function (DeliverySystemAlertGenerator $generator): int {
    $count = $generator->handle();
    $this->info("Delivery alerts generated: {$count}");

    return 0;
})->purpose('Generate proactive system alerts for delivery operations');

Schedule::command('delivery:generate-system-alerts')->everyFiveMinutes()->withoutOverlapping();
Artisan::command('delivery:mark-stale-drivers-offline', function (): int {
    // Operational state, not a notification: execute in this scheduled invocation.
    app(\Modules\Delivery\Jobs\MarkStaleDriversOfflineJob::class)->handle();

    return 0;
})->purpose('Mark stale available delivery drivers offline');

Schedule::command('delivery:mark-stale-drivers-offline')->everyMinute()->withoutOverlapping();

Artisan::command('delivery:recover-dispatch', function (\Modules\Delivery\Services\DriverDispatchService $service): int {
    $result = $service->recoverDueDispatches();
    $this->info('Delivery dispatch recovery: '.json_encode($result));

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Recover due driver searches and expired offers from persisted state');

Schedule::command('delivery:recover-dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('supermarket:process-smart-list-schedules', function (): int {
    DispatchDueSmartListSchedulesJob::dispatch();

    $this->info('Smart list schedules processing job dispatched.');

    return 0;
})->purpose('Dispatch processing for due smart list schedules');

Schedule::command('supermarket:process-smart-list-schedules')->everyFiveMinutes();

Artisan::command('restaurants:process-group-orders', function (RestaurantGroupOrderService $service): int {
    $count = $service->processExpiredActiveOrders();
    $this->info("Expired restaurant group orders processed: {$count}");

    return 0;
})->purpose('Process expired restaurant group orders');

Schedule::command('restaurants:process-group-orders')->everyMinute()->withoutOverlapping();

Artisan::command('delivery:recover-driver-trust', function (): int {
    RecoverDriverTrustScoreJob::dispatch();

    $this->info('Delivery driver trust recovery job dispatched.');

    return 0;
})->purpose('Recover delivery driver trust scores for eligible drivers');

Schedule::command('delivery:recover-driver-trust')->daily();

Artisan::command('cleaning:map-legacy-zones-to-neighborhoods {--dry-run}', function (CleaningNeighborhoodResolver $resolver): int {
    $dryRun = (bool) $this->option('dry-run');
    $summary = [
        'user_addresses_mapped' => 0,
        'user_addresses_unmatched' => 0,
        'cleaning_bookings_mapped' => 0,
        'cleaning_bookings_unmatched' => 0,
    ];
    $unmatched = [
        'user_addresses' => [],
        'cleaning_bookings' => [],
    ];

    UserAddress::query()
        ->whereNull('neighborhood_id')
        ->whereNotNull('neighborhood')
        ->orderBy('id')
        ->chunkById(100, function ($addresses) use ($resolver, $dryRun, &$summary, &$unmatched): void {
            foreach ($addresses as $address) {
                $name = is_string($address->neighborhood) ? mb_trim($address->neighborhood) : '';
                $neighborhood = $name !== '' ? $resolver->resolve(null, $name, activeOnly: false) : null;

                if ($neighborhood === null) {
                    $summary['user_addresses_unmatched']++;
                    $unmatched['user_addresses'][] = ['id' => $address->id, 'name' => $address->neighborhood];

                    continue;
                }

                $summary['user_addresses_mapped']++;

                if (! $dryRun) {
                    $address->forceFill([
                        'neighborhood_id' => $neighborhood->id,
                        'neighborhood' => $neighborhood->name_ar,
                    ])->save();
                }
            }
        });

    CleaningBooking::query()
        ->whereNull('neighborhood_id')
        ->orderBy('id')
        ->chunkById(100, function ($bookings) use ($resolver, $dryRun, &$summary, &$unmatched): void {
            foreach ($bookings as $booking) {
                $propertyDetails = is_array($booking->property_details) ? $booking->property_details : [];
                $candidates = array_filter([
                    is_string($booking->neighborhood_name) ? mb_trim($booking->neighborhood_name) : null,
                    is_string($propertyDetails['address'] ?? null) ? mb_trim((string) $propertyDetails['address']) : null,
                    is_string($propertyDetails['full_address'] ?? null) ? mb_trim((string) $propertyDetails['full_address']) : null,
                ]);

                $neighborhood = null;
                foreach ($candidates as $candidate) {
                    $neighborhood = $resolver->resolve(null, $candidate, activeOnly: false);

                    if ($neighborhood !== null) {
                        break;
                    }
                }

                if ($neighborhood === null) {
                    $summary['cleaning_bookings_unmatched']++;
                    $unmatched['cleaning_bookings'][] = [
                        'id' => $booking->id,
                        'reference' => $booking->neighborhood_name ?: ($propertyDetails['address'] ?? null),
                    ];

                    continue;
                }

                $summary['cleaning_bookings_mapped']++;

                if (! $dryRun) {
                    $booking->forceFill([
                        'neighborhood_id' => $neighborhood->id,
                        'neighborhood_name' => $neighborhood->name_ar,
                    ])->save();
                }
            }
        });

    $this->info($dryRun ? 'Legacy neighborhood mapping dry run completed.' : 'Legacy neighborhood mapping completed.');
    foreach ($summary as $key => $value) {
        $this->line(str_replace('_', ' ', $key).": {$value}");
    }

    foreach ($unmatched as $bucket => $rows) {
        if ($rows === []) {
            continue;
        }

        $this->newLine();
        $this->warn(str_replace('_', ' ', $bucket).' unmatched preview:');

        foreach (array_slice($rows, 0, 20) as $row) {
            $this->line('- '.json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        if (count($rows) > 20) {
            $this->line('...and '.(count($rows) - 20).' more');
        }
    }

    return 0;
})->purpose('Map legacy worker zones, addresses, and bookings to seeded cleaning neighborhoods');

Artisan::command(
    'supermarket:import-openfoodfacts-master-products {source?} {--country=en:syria} {--limit=} {--chunk=500} {--skip-images} {--dry-run}',
    function (OpenFoodFactsMasterProductImportService $service): int {
        $source = $this->argument('source');
        $country = mb_trim((string) ($this->option('country') ?? 'en:syria'));
        $country = $country !== '' ? $country : 'en:syria';

        $chunkOption = $this->option('chunk');
        $chunk = is_numeric($chunkOption) ? (int) $chunkOption : 500;
        if ($chunk < 1) {
            $this->error('The --chunk option must be greater than or equal to 1.');

            return 1;
        }

        $limitOption = $this->option('limit');
        $limit = null;
        if ($limitOption !== null && $limitOption !== '') {
            if (! is_numeric($limitOption) || (int) $limitOption < 1) {
                $this->error('The --limit option must be a positive integer.');

                return 1;
            }

            $limit = (int) $limitOption;
        }

        $skipImages = (bool) $this->option('skip-images');
        $dryRun = (bool) $this->option('dry-run');

        try {
            $stats = $service->import(
                source: is_string($source) ? $source : null,
                countryTag: $country,
                limit: $limit,
                chunkSize: $chunk,
                skipImages: $skipImages,
                dryRun: $dryRun
            );
        } catch (Throwable $exception) {
            $this->error('OpenFoodFacts import failed: '.$exception->getMessage());

            return 1;
        }

        $this->newLine();
        $this->line('OpenFoodFacts import summary:');
        $this->line('  scanned rows: '.$stats['scanned_rows']);
        $this->line('  matched country rows: '.$stats['matched_country_rows']);
        $this->line('  created: '.$stats['created']);
        $this->line('  updated: '.$stats['updated']);
        $this->line('  skipped missing barcode/name: '.$stats['skipped_missing_barcode_or_name']);
        $this->line('  skipped unchanged hash: '.$stats['skipped_unchanged_hash']);
        $this->line('  image imported: '.$stats['image_imported']);
        $this->line('  image failed: '.$stats['image_failed']);
        $this->line('  JSON parse errors: '.$stats['json_parse_errors']);
        $this->newLine();

        $this->info('OpenFoodFacts master product import completed.');

        return 0;
    }
)->purpose('Import Syrian OpenFoodFacts products into the master catalog');

if (app()->environment('local') && config('telescope.enabled') && class_exists(Laravel\Telescope\Telescope::class)) {
    Schedule::command('telescope:prune --hours=48')->daily();
}

// Experimental search synchronization is local-only and explicitly enabled.
// Periodic reconciliation also covers bulk SQL updates and related-model changes.
if (\App\Services\Search\MeilisearchCatalogGateway::enabled() && config('meilisearch_catalog.sync_enabled')) {
    Schedule::command('search:catalog-reconcile --apply')->everyFiveMinutes()->withoutOverlapping(20);
}
