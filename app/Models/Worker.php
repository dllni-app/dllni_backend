<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserModuleType;
use App\Traits\FilterQueries\WorkerFilterQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\WorkerComplianceState;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

final class Worker extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;
    use LogsActivity;
    use WorkerFilterQuery;

    protected $fillable = [
        'user_id',
        'first_name',
        'gender',
        'birthday',
        'preferred_work_types',
        'bio',
        'average_rating',
        'total_completed_jobs',
        'trust_score',
        'acceptance_rate',
        'cancellation_rate',
        'open_disputes_count',
        'is_active',
        'is_suspended',
        'is_verified',
        'is_featured',
        'featured_until',
        'suspended_until',
        'home_address',
        'home_latitude',
        'home_longitude',
        'security_deposit_status',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['is_active', 'is_suspended', 'security_deposit_status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gpsHealth(): HasOne
    {
        return $this->hasOne(WorkerComplianceState::class, 'worker_id');
    }

    /**
     * Workers who are fully active: enabled, not suspended, and not financially restricted.
     */
    public function scopeActiveAvailable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('is_suspended', false)
            ->where(function (Builder $status): void {
                $status->whereNull('security_deposit_status')
                    ->orWhere('security_deposit_status', 'active');
            });
    }

    /**
     * Workers who are restricted from taking new work: deactivated, suspended,
     * or blocked by their deposit balance / commission utilization.
     */
    public function scopeRestricted(Builder $query): Builder
    {
        return $query->where(function (Builder $restricted): void {
            $restricted->where('is_active', false)
                ->orWhere('is_suspended', true)
                ->orWhere(function (Builder $status): void {
                    $status->whereNotNull('security_deposit_status')
                        ->where('security_deposit_status', '!=', 'active');
                });
        });
    }

    public function trustLogs(): HasMany
    {
        return $this->hasMany(WorkerTrustLog::class);
    }

    public function cleaningBookings(): HasMany
    {
        return $this->hasMany(CleaningBooking::class);
    }

    public function customerRatings(): HasMany
    {
        return $this->hasMany(WorkerCustomerRating::class);
    }

    public function deposit()
    {
        return $this->hasOne(CleaningWorkerDeposit::class);
    }

    public function depositTransactions(): HasMany
    {
        return $this->hasMany(CleaningDepositTransaction::class);
    }

    public function casts(): array
    {
        return [
            'average_rating' => 'decimal:2',
            'acceptance_rate' => 'decimal:2',
            'cancellation_rate' => 'decimal:2',
            'birthday' => 'date',
            'preferred_work_types' => 'array',
            'home_latitude' => 'decimal:8',
            'home_longitude' => 'decimal:8',
            'is_active' => 'boolean',
            'is_suspended' => 'boolean',
            'is_verified' => 'boolean',
            'is_featured' => 'boolean',
            'featured_until' => 'datetime',
            'suspended_until' => 'datetime',
            'security_deposit_status' => 'string',
        ];
    }

    /**
     * Preferences removed in November 2026 cannot be reconstructed, so
     * existing workers receive all categories until they save a selection.
     *
     * @return array<int, string>
     */
    public function preferredWorkTypes(): array
    {
        $allowed = ['cleaning', 'events', 'hourly'];
        if (! is_array($this->preferred_work_types)) {
            return $allowed;
        }

        $types = [];
        foreach ($this->preferred_work_types as $value) {
            if (! is_string($value)) {
                continue;
            }
            $type = mb_strtolower(mb_trim($value));
            if (in_array($type, $allowed, true) && ! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        return $types !== [] ? $types : $allowed;
    }

    public function acceptsBookingType(CleaningBooking $booking): bool
    {
        $type = (string) ($booking->booking_kind ?? 'standard') === 'open_time' || $booking->property_type === 'hourly_worker'
            ? 'hourly'
            : ((string) $booking->property_type === 'event_assistance' ? 'events' : 'cleaning');

        return in_array($type, $this->preferredWorkTypes(), true);
    }

    public function registerMediaConversions(?\Spatie\MediaLibrary\MediaCollections\Models\Media $media = null): void
    {
        \App\Support\ImageVariants::register($this, $media);
    }

    protected static function booted(): void
    {
        self::updated(function (self $worker): void {
            if (! $worker->wasChanged('first_name')) {
                return;
            }

            $user = $worker->user;
            if (! $user || $user->module_type !== UserModuleType::CleaningWorker) {
                return;
            }

            if ($user->name === $worker->first_name) {
                return;
            }

            $user->forceFill([
                'name' => $worker->first_name,
            ])->saveQuietly();
        });
    }

}
