<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerFines;

use App\Filament\Resources\CustomerFines\Pages\ListCustomerFines;
use App\Models\CustomerFine;
use App\Models\User;
use App\Services\Fines\CustomerFineService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Forms\Components\DatePicker;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Table;

final class CustomerFineResource extends Resource
{
    protected static ?string $model = CustomerFine::class;

    public static function canViewAny(): bool
    {
        return \App\Services\Fines\CustomerFineAccess::allows('view');
    }

    public static function getNavigationLabel(): string { return 'غرامات العملاء'; }
    public static function getModelLabel(): string { return 'غرامة عميل'; }
    public static function getPluralModelLabel(): string { return 'غرامات العملاء'; }
    public static function canCreate(): bool { return false; }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('رقم الغرامة')->sortable(),
            TextColumn::make('user_id')->label('العميل')->searchable(),
            TextColumn::make('section')->label('القسم')->formatStateUsing(fn ($state) => self::sections()[$state] ?? $state),
            TextColumn::make('order_id')->label('الطلب')->searchable(),
            TextColumn::make('reason')->label('السبب')->searchable(),
            TextColumn::make('amount')->label('المبلغ')->money('SYP')->sortable(),
            TextColumn::make('status')->label('الحالة')->badge()->formatStateUsing(fn ($state) => self::statuses()[$state] ?? $state),
            TextColumn::make('deferrals')->label('التأجيلات المستخدمة'),
            TextColumn::make('collection_order_id')->label('طلب السداد'),
            TextColumn::make('created_at')->label('تاريخ الفرض')->dateTime()->sortable(),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('status')->label('الحالة')->options(self::statuses()),
            SelectFilter::make('section')->label('القسم')->options(self::sections()),
            Filter::make('period')->label('الفترة')->schema([
                DatePicker::make('from')->label('من'), DatePicker::make('until')->label('إلى'),
            ])->query(function (Builder $query, array $data): Builder {
                return $query->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
                    ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date));
            }),
        ])->headerActions([
            Action::make('impose')->label('فرض غرامة')->visible(fn () => \App\Services\Fines\CustomerFineAccess::allows('impose'))->schema([
                Select::make('section')->label('القسم')->options(self::sections())->required(),
                TextInput::make('user_id')->label('رقم العميل')->numeric()->required(),
                TextInput::make('order_id')->label('رقم طلب المخالفة')->required(),
                Select::make('rule_id')->label('قاعدة معتمدة')->options(fn () => \App\Models\CustomerFineRule::query()
                    ->where('active', true)->whereIn('mode', ['manual', 'both'])
                    ->orderBy('section')->pluck('name', 'id')->all()),
                TextInput::make('incident')->label('رمز الواقعة للسبب المخصص')->maxLength(80)
                    ->helperText('استخدم cancel للإلغاء، ورمزاً ثابتاً للواقعة نفسها لمنع التكرار.'),
                TextInput::make('reason')->label('اسم المخالفة المخصصة')->maxLength(255),
                Textarea::make('description')->label('شرح السبب المخصص للعميل'),
                TextInput::make('amount')->label('المبلغ المخصص ل.س')->numeric()->minValue(0.01),
                Textarea::make('evidence')->label('الدليل الداخلي'),
            ])->action(function (array $data) {
                \App\Services\Fines\CustomerFineAccess::authorize('impose');
                if (! empty($data['rule_id'])) {
                    app(CustomerFineService::class)->imposeRule((int) $data['user_id'], $data['section'],
                        (string) $data['order_id'], (int) $data['rule_id'], (int) auth()->id(), $data['evidence'] ?? null);
                    return;
                }
                abort_if(empty($data['incident']) || empty($data['reason']) || empty($data['description'])
                    || empty($data['amount']), 422, 'FINE_INVALID');
                app(CustomerFineService::class)->impose((int) $data['user_id'], $data['section'],
                    (string) $data['order_id'], $data['section'].':'.$data['order_id'].':'.$data['incident'],
                    $data['reason'], $data['description'], (string) $data['amount'], (int) auth()->id(), null, $data['evidence'] ?? null);
            }),
        ])->recordActions([
            Action::make('decide')->label('مراجعة')->visible(fn (CustomerFine $record) => $record->status === 'due' && $record->reserved_checkout_id === null)
                ->schema([
                    Select::make('action')->label('القرار')->options(['edit' => 'تعديل المبلغ', 'cancel' => 'إلغاء',
                        'exempt' => 'إعفاء', 'manual_payment' => 'تسديد يدوي'])->required(),
                    TextInput::make('amount')->label('المبلغ الجديد')->numeric()->minValue(0.01),
                    TextInput::make('new_reason')->label('اسم المخالفة الجديد'),
                    Textarea::make('description')->label('الشرح الجديد'),
                    TextInput::make('reference')->label('مرجع الإيصال'),
                    Textarea::make('reason')->label('مبرر القرار')->required(),
                ])->action(function (CustomerFine $record, array $data) {
                    $permission = match ($data['action']) {
                        'manual_payment' => 'collect', 'cancel' => 'cancel', 'exempt' => 'exempt', default => 'edit',
                    };
                    \App\Services\Fines\CustomerFineAccess::authorize($permission);
                    app(CustomerFineService::class)->decide((int) $record->id, (int) auth()->id(), $data['action'],
                        $data['reason'], $data['reference'] ?? null, isset($data['amount']) ? (string) $data['amount'] : null,
                        $data['new_reason'] ?? null, $data['description'] ?? null);
                }),
        ]);
    }

    public static function sections(): array
    {
        return ['cleaning' => 'التنظيف', 'restaurant' => 'المطاعم', 'supermarket' => 'المتاجر'];
    }

    public static function statuses(): array
    {
        return ['due' => 'مستحقة', 'paid' => 'مدفوعة', 'cancelled' => 'ملغاة', 'exempt' => 'إعفاء'];
    }

    public static function getPages(): array { return ['index' => ListCustomerFines::route('/')]; }
}
