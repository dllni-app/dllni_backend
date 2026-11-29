<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningWorkers\Schemas;

use App\Enums\WorkerCustomerRatingType;
use App\Filament\Resources\Workers\Pages\ViewWorker;
use Filament\Actions\Action;
use App\Filament\Resources\Workers\Support\WorkerDashboardData as Data;
use App\Filament\Resources\Workers\Support\WorkerDashboardHistory as History;
use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\Disputes\DisputeResource;
use App\Models\Worker;
use App\Models\WorkerCustomerRating;
use BackedEnum;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

final class CleaningWorkerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::sections());
    }

    /** The shared operational profile, excluding administrative finance. */
    public static function sections(): array
    {
        return [
            'summary' => Section::make('ملخص العامل')
                ->description('البيانات الأساسية وحالة حساب العامل في تطبيق التنظيف.')
                ->schema([
                    Grid::make(4)
                        ->schema([
                            ImageEntry::make('avatar_preview')
                                ->label('الصورة')
                                ->getStateUsing(fn (Worker $record): ?string => self::workerAvatarUrl($record))
                                ->defaultImageUrl(fn (Worker $record): string => self::fallbackAvatarUrl($record))
                                ->circular()
                                ->imageHeight(96),
                            Group::make()
                                ->schema([
                                    TextEntry::make('worker_display_name')
                                        ->label('الاسم')
                                        ->state(fn (Worker $record): string => $record->user?->name ?: $record->first_name ?: '-')
                                        ->weight('bold')
                                        ->size('lg'),
                                    TextEntry::make('account_status')
                                        ->label('حالة الحساب')
                                        ->state(fn (Worker $record): string => Data::accountStatus($record))
                                        ->formatStateUsing(fn (string $state): string => __('cleaning_admin.worker_workspace.account.'.$state))
                                        ->badge()
                                        ->color(fn (mixed $state): string => $state === 'active' ? 'success' : 'gray'),
                                    TextEntry::make('id')->label(__('cleaning_admin.workers.fields.id')),
                                    TextEntry::make('work_services')
                                        ->label(__('cleaning_admin.worker_workspace.services'))
                                        ->state(fn (Worker $record): array => Data::services($record))->badge()
                                        ->helperText(fn (Worker $record): ?string => $record->preferred_work_types === null ? __('cleaning_admin.worker_workspace.default_services') : null),
                                    TextEntry::make('request_readiness')
                                        ->label(__('cleaning_admin.worker_workspace.dispatch'))
                                        ->state(fn (Worker $record): string => Data::dispatchReason($record))
                                        ->formatStateUsing(fn (string $state): string => __('cleaning_admin.worker_workspace.reasons.'.$state))
                                        ->helperText(__('cleaning_admin.worker_workspace.dispatch_note'))
                                        ->badge()->color(fn (string $state): string => $state === 'eligible' ? 'success' : 'warning'),
                                    TextEntry::make('user.phone')
                                        ->label('رقم الهاتف')
                                        ->placeholder('-')
                                        ->copyable(),
                                    TextEntry::make('user.email')
                                        ->label('البريد الإلكتروني')
                                        ->placeholder('-')
                                        ->copyable(),
                                ])
                                ->columns(3)
                                ->columnSpan(3),
                        ]),
                ])
                ->columnSpanFull(),
            'statistics' => Section::make('إحصائيات')
                ->schema([
                    TextEntry::make('completed_work_records')
                        ->label(__('cleaning_admin.worker_workspace.completed_records'))
                        ->state(fn (Worker $record): int => History::completedCount($record))
                        ->visible(fn (): bool => CleaningBookingResource::canViewAny())->weight('bold'),
                    TextEntry::make('statistics_average_rating')
                        ->label('متوسط التقييم')
                        ->state(fn (Worker $record): string => self::ratingLabel($record))
                        ->icon(Heroicon::OutlinedStar)
                        ->weight('bold'),
                    TextEntry::make('statistics_trust_score')
                        ->label('درجة الثقة')
                        ->state(fn (Worker $record): string => self::formatInteger($record->trust_score))
                        ->suffix(__('cleaning_admin.worker_workspace.points'))
                        ->icon(Heroicon::OutlinedShieldCheck)
                        ->weight('bold'),
                    TextEntry::make('statistics_reviews_count')
                        ->label(__('cleaning_admin.worker_workspace.customer_rating_count'))
                        ->state(fn (Worker $record): int => Data::ratingCount($record)),
                    TextEntry::make('historical_recorded_rating')
                        ->label(__('cleaning_admin.worker_workspace.legacy_average'))
                        ->state(fn (Worker $record): ?string => $record->average_rating === null ? null : number_format((float) $record->average_rating, 1))
                        ->visible(fn (Worker $record): bool => Data::ratingCount($record) === 0 && (float) $record->average_rating > 0),
                    TextEntry::make('statistics_acceptance_rate')
                        ->label('نسبة قبول الطلبات')
                        ->label(__('cleaning_admin.worker_workspace.recorded_acceptance_rate'))
                        ->state(fn (Worker $record): ?float => self::performance($record)['acceptance_rate'])
                        ->formatStateUsing(fn ($state): string => number_format((float) $state, 1).'%')
                        ->helperText(fn (Worker $record): string => __('cleaning_admin.worker_workspace.accepted_rejected', self::performance($record)))
                        ->placeholder('—')
                        ->visible(fn (): bool => CleaningBookingResource::canViewAny())
                        ->icon(Heroicon::OutlinedArrowTrendingUp)
                        ->weight('bold'),
                    TextEntry::make('statistics_cancellation_rate')
                        ->label('نسبة إلغاء الطلبات')
                        ->label(__('cleaning_admin.worker_workspace.accepted_cancellation_rate'))
                        ->state(fn (Worker $record): ?float => self::performance($record)['cancellation_rate'])
                        ->formatStateUsing(fn ($state): string => number_format((float) $state, 1).'%')
                        ->helperText(fn (Worker $record): string => __('cleaning_admin.worker_workspace.cancelled_accepted', self::performance($record)))
                        ->placeholder('—')
                        ->visible(fn (): bool => CleaningBookingResource::canViewAny())
                        ->icon(Heroicon::OutlinedArrowTrendingDown)
                        ->weight('bold'),
                    TextEntry::make('statistics_open_disputes_count')
                        ->label('النزاعات المفتوحة')
                        ->label(__('cleaning_admin.worker_workspace.related_open_disputes'))
                        ->state(fn (Worker $record): ?int => self::performance($record)['open_disputes'])
                        ->visible(fn (): bool => CleaningBookingResource::canViewAny() && DisputeResource::canViewAny())
                        ->icon(Heroicon::OutlinedExclamationTriangle)
                        ->weight('bold'),
                ])
                ->columns(3)
                ->columnSpanFull(),
            'reviews' => Section::make('التقييمات والتعليقات')
                ->headerActions([
                    Action::make('customerToWorkerRatings')
                        ->label(__('cleaning_admin.worker_workspace.customer_to_worker'))
                        ->visible(fn ($livewire): bool => $livewire instanceof ViewWorker)
                        ->color(fn ($livewire): string => self::direction($livewire) === 'customer_to_worker' ? 'primary' : 'gray')
                        ->action(fn ($livewire) => $livewire->selectRatingDirection('customer_to_worker')),
                    Action::make('workerToCustomerRatings')
                        ->label(__('cleaning_admin.worker_workspace.worker_to_customer'))
                        ->visible(fn ($livewire): bool => $livewire instanceof ViewWorker)
                        ->color(fn ($livewire): string => self::direction($livewire) === 'worker_to_customer' ? 'primary' : 'gray')
                        ->action(fn ($livewire) => $livewire->selectRatingDirection('worker_to_customer')),
                ])
                ->schema([
                    TextEntry::make('reviews_average')
                        ->label('متوسط التقييم')
                        ->state(fn (Worker $record): string => self::ratingLabel($record))
                        ->icon(Heroicon::OutlinedStar)
                        ->weight('bold'),
                    TextEntry::make('reviews_total')
                        ->label('إجمالي التقييمات')
                        ->state(fn (Worker $record): string => self::formatInteger(Data::ratingCount($record)))
                        ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                        ->weight('bold'),
                    TextEntry::make('reviews_distribution')
                        ->label('توزيع التقييمات')
                        ->state(fn (Worker $record): array => self::ratingDistribution($record))
                        ->listWithLineBreaks()
                        ->placeholder('لا توجد تقييمات بعد.'),
                    TextEntry::make('reviews_empty_state')
                        ->hiddenLabel()
                        ->state(__('cleaning_admin.worker_workspace.no_ratings'))
                        ->visible(fn (Worker $record, $livewire): bool => self::directReviews($record, self::direction($livewire))->isEmpty())
                        ->color('gray')
                        ->columnSpanFull(),
                    RepeatableEntry::make('customer_reviews')
                        ->label('تفاصيل التقييمات')
                        ->getStateUsing(fn (Worker $record, $livewire): array => self::reviewEntries($record, self::direction($livewire)))
                        ->visible(fn (Worker $record, $livewire): bool => self::directReviews($record, self::direction($livewire))->isNotEmpty())
                        ->schema([
                            TextEntry::make('customer_name')
                                ->label(__('cleaning_admin.booking_workspace.customer'))
                                ->weight('bold'),
                            TextEntry::make('customer_phone')
                                ->label('رقم العميل')
                                ->placeholder('-')
                                ->copyable(),
                            TextEntry::make('rating')
                                ->label('التقييم')
                                ->formatStateUsing(fn (mixed $state): string => self::formatStars((float) $state))
                                ->badge()
                                ->color(fn (mixed $state): string => self::ratingColor($state)),
                            TextEntry::make('rating_type')
                                ->label('نوع التقييم')
                                ->badge()
                                ->color('info'),
                            TextEntry::make('booking_reference')
                                ->label('الطلب'),
                            TextEntry::make('created_at')
                                ->label('تاريخ التقييم'),
                            TextEntry::make('comment')
                                ->label('بماذا قيّم العامل؟')
                                ->placeholder('لم يكتب العميل تعليقاً.')
                                ->columnSpanFull(),
                        ])
                        ->columns(3)
                        ->columnSpanFull(),
                ])
                ->columns(3)
                ->columnSpanFull(),
        ];
    }

    private static function workerAvatarUrl(Worker $worker): ?string
    {
        $url = $worker->getFirstMediaUrl('avatar');

        return $url !== '' ? $url : null;
    }

    private static function fallbackAvatarUrl(Worker $worker): string
    {
        $name = rawurlencode($worker->user?->name ?: $worker->first_name ?: 'Worker');

        return "https://ui-avatars.com/api/?name={$name}&background=f3f4f6&color=111827";
    }

    private static function accountStatusLabel(Worker $worker): string
    {
        if ($worker->is_suspended) {
            return 'موقوف';
        }

        return $worker->is_active ? 'نشط' : 'غير نشط';
    }

    private static function accountStatusColor(mixed $state): string
    {
        return match ((string) $state) {
            'نشط' => 'success',
            'موقوف' => 'danger',
            default => 'gray',
        };
    }

    /**
     * @return Collection<int, WorkerCustomerRating>
     */
    private static function customerReviews(Worker $worker): Collection
    {
        return self::directReviews($worker, WorkerCustomerRatingType::CustomerToWorker->value);
    }

    private static function direction($livewire): string
    {
        return $livewire instanceof ViewWorker && $livewire->ratingDirection === 'worker_to_customer'
            ? 'worker_to_customer' : 'customer_to_worker';
    }

    private static function directReviews(Worker $worker, string $direction): Collection
    {
        $worker->loadMissing(['customerRatings.customer']);

        return $worker->customerRatings
            ->filter(
                fn (WorkerCustomerRating $rating): bool => self::enumValue($rating->rating_type)
                    === $direction,
            )
            ->sortByDesc('created_at')
            ->values();
    }

    /**
     * @return array{average:float,total:int,counts:array<int, int>}
     */
    private static function reviewsSummary(Worker $worker): array
    {
        $reviews = self::customerReviews($worker);
        $counts = array_fill(1, 5, 0);

        foreach ($reviews as $review) {
            $rating = (int) $review->rating;
            if ($rating >= 1 && $rating <= 5) {
                $counts[$rating]++;
            }
        }

        $average = $reviews->isNotEmpty()
            ? round((float) $reviews->avg('rating'), 1)
            : (float) ($worker->average_rating ?? 0);

        return [
            'average' => $average,
            'total' => $reviews->count(),
            'counts' => $counts,
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function ratingDistribution(Worker $worker): array
    {
        $summary = self::reviewsSummary($worker);

        if ($summary['total'] === 0) {
            return [];
        }

        $distribution = [];
        for ($rating = 5; $rating >= 1; $rating--) {
            $distribution[] = $rating.' نجوم: '.($summary['counts'][$rating] ?? 0);
        }

        return $distribution;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function reviewEntries(Worker $worker, string $direction): array
    {
        return self::directReviews($worker, $direction)
            ->map(fn (WorkerCustomerRating $review): array => [
                'customer_name' => $review->customer?->name ?: 'مستخدم غير متاح',
                'customer_phone' => $review->customer?->phone,
                'rating' => (int) $review->rating,
                'rating_type' => self::ratingTypeLabel($review->rating_type),
                'booking_reference' => self::bookingReference($review),
                'created_at' => $review->created_at?->format('Y-m-d H:i') ?: '-',
                'comment' => $review->comment,
            ])
            ->all();
    }

    private static function ratingTypeLabel(mixed $ratingType): string
    {
        return match (self::enumValue($ratingType)) {
            WorkerCustomerRatingType::CustomerToWorker->value => __('cleaning_admin.worker_workspace.customer_to_worker'),
            WorkerCustomerRatingType::WorkerToCustomer->value => __('cleaning_admin.worker_workspace.worker_to_customer'),
            default => 'غير محدد',
        };
    }

    private static function bookingReference(WorkerCustomerRating $review): string
    {
        $bookingType = class_basename((string) $review->booking_type);
        $typeLabel = match ($bookingType) {
            'CleaningBooking' => 'طلب تنظيف',
            'EventBooking' => 'طلب فعالية',
            default => 'طلب',
        };

        return $typeLabel.' #'.$review->booking_id;
    }

    private static function ratingColor(mixed $state): string
    {
        $rating = (int) $state;

        return match (true) {
            $rating >= 4 => 'success',
            $rating === 3 => 'warning',
            default => 'danger',
        };
    }

    private static function enumValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    private static function formatInteger(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 0, '.', ',');
    }

    private static function formatDecimal(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 1, '.', ',');
    }

    private static function ratingLabel(Worker $worker): string
    {
        $rating = Data::rating($worker);
        return $rating === null ? __('cleaning_admin.worker_workspace.unrated') : self::formatStars($rating);
    }

    private static function performance(Worker $worker): array
    {
        return once(fn () => History::performance($worker));
    }

    private static function formatStars(float $rating): string
    {
        $clamped = max(0, min(5, (int) round($rating)));
        $filled = str_repeat('★', $clamped);
        $empty = str_repeat('☆', 5 - $clamped);

        return $filled.$empty.' ('.self::formatDecimal($rating).')';
    }
}
