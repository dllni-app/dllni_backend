<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerFineRules;

use App\Filament\Resources\CustomerFineRules\Pages\ListCustomerFineRules;
use App\Filament\Resources\CustomerFines\CustomerFineResource;
use App\Models\CustomerFineRule;
use App\Models\User;
use App\Services\Fines\CustomerFineService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

final class CustomerFineRuleResource extends Resource
{
    protected static ?string $model = CustomerFineRule::class;

    public static function canViewAny(): bool
    {
        return \App\Services\Fines\CustomerFineAccess::allows('rules');
    }

    public static function getNavigationLabel(): string { return 'قواعد غرامات العملاء'; }
    public static function getModelLabel(): string { return 'قاعدة غرامة'; }
    public static function getPluralModelLabel(): string { return 'قواعد غرامات العملاء'; }
    public static function canCreate(): bool { return false; }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('section')->label('القسم')->formatStateUsing(fn ($s) => CustomerFineResource::sections()[$s] ?? $s),
            TextColumn::make('name')->label('السبب'),
            TextColumn::make('code')->label('رمز الواقعة'),
            TextColumn::make('amount')->label('المبلغ')->money('SYP'),
            TextColumn::make('version')->label('الإصدار'),
            TextColumn::make('mode')->label('الطريقة'),
            TextColumn::make('active')->label('فعالة')->badge(),
        ])->headerActions([
            Action::make('publish')->label('إضافة إصدار')->schema([
                Select::make('section')->label('القسم')->options(CustomerFineResource::sections())->required(),
                Select::make('suggestion')->label('سبب مقترح')->options(function () {
                    $options = [];
                    foreach (CustomerFineService::suggestions() as $section => $reasons) {
                        foreach ($reasons as $code => $name) {
                            $options[$section.'|'.$code] = CustomerFineResource::sections()[$section].' · '.$name;
                        }
                    }
                    return $options;
                })->live()->afterStateUpdated(function (?string $state, Set $set) {
                    if (! $state) { return; }
                    [$section, $code] = explode('|', $state, 2);
                    $name = CustomerFineService::suggestions()[$section][$code];
                    $set('section', $section);
                    $set('code', $code);
                    $set('name', $name);
                    $set('description', $name);
                }),
                Select::make('order_type')->label('نوع الطلب')->options(['order' => 'الكل', 'pickup' => 'استلام', 'delivery' => 'توصيل'])->default('order')->required(),
                TextInput::make('grace_minutes')->label('مهلة السماح بالدقائق')->numeric()->minValue(0)->default(0),
                TextInput::make('code')->label('رمز الواقعة')->required()->regex('/^[a-z0-9_]{1,80}$/')
                    ->helperText('للإلغاء التلقائي في المطعم استخدم cancel_accepted أو cancel_preparing.'),
                TextInput::make('name')->label('اسم المخالفة')->required(),
                Textarea::make('description')->label('شرح العميل')->required(),
                TextInput::make('amount')->label('المبلغ ل.س')->numeric()->minValue(0.01)->required(),
                Select::make('mode')->label('الطريقة')->options(['manual' => 'يدوية', 'automatic' => 'تلقائية', 'both' => 'يدوية وتلقائية'])->default('manual')->required(),
                DateTimePicker::make('starts_at')->label('بداية السريان'),
                Toggle::make('active')->label('تفعيل الإصدار')->default(false),
            ])->action(function (array $data) {
                \App\Services\Fines\CustomerFineAccess::authorize('rules');
                unset($data['suggestion']);
                if (in_array($data['mode'], ['automatic', 'both'], true) && ($data['section'] !== 'restaurant'
                    || ! in_array($data['code'], ['cancel_accepted', 'cancel_preparing'], true))) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('FINE_EVENT_REQUIRES_MANUAL_REVIEW');
                }
                DB::transaction(function () use ($data) {
                    $previous = DB::table('customer_fine_rules')->where('section', $data['section'])
                        ->where('code', $data['code'])->orderByDesc('version')->lockForUpdate()->first();
                    if ($data['active']) {
                        $effective = $data['starts_at'] ?? now();
                        DB::table('customer_fine_rules')->where('section', $data['section'])->where('code', $data['code'])
                            ->where('active', true)->whereNull('ends_at')
                            ->update(['ends_at' => $effective, 'updated_at' => now()]);
                    }
                    $grace = (int) ($data['grace_minutes'] ?? 0);
                    unset($data['grace_minutes']);
                    $id = DB::table('customer_fine_rules')->insertGetId($data + [
                        'version' => (int) ($previous->version ?? 0) + 1,
                        'updated_by' => auth()->id(),
                        'conditions' => json_encode(['verifiedCancellationOnly' => true, 'graceMinutes' => $grace], JSON_THROW_ON_ERROR),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    app(CustomerFineService::class)->audit(null, (int) auth()->id(), 'rule_published', null, ['ruleId' => $id]);
                }, 3);
            }),
        ])->recordActions([
            Action::make('disable')->label('تعطيل')->visible(fn ($record) => $record->active)
                ->requiresConfirmation()->action(function (CustomerFineRule $record) {
                    \App\Services\Fines\CustomerFineAccess::authorize('rules');
                    $record->forceFill(['active' => false, 'updated_by' => auth()->id()])->save();
                    app(CustomerFineService::class)->audit(null, (int) auth()->id(), 'rule_disabled', null, ['ruleId' => $record->id]);
                }),
        ]);
    }

    public static function getPages(): array { return ['index' => ListCustomerFineRules::route('/')]; }
}
