<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningHomeTypes\RelationManagers;

use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use App\Filament\Support\CleaningCatalogPricingAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Services\CleaningV3CatalogDraftEstimateService;
use Modules\Cleaning\Services\CleaningV3CatalogDraftValidator;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use Throwable;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Modules\Cleaning\Models\CleaningV3CatalogItem;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;

final class CatalogPricingEditor extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = null;

    protected static ?string $recordTitleAttribute = 'label_ar';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('item_key')->label('المعرّف الثابت')->required()->regex('/^[a-z][a-z0-9_.-]{0,99}$/')->maxLength(100),
            TextInput::make('label_ar')->label('العنوان بالعربية')->required()->maxLength(180),
            TextInput::make('label_en')->label('العنوان بالإنجليزية')->maxLength(180),
            Textarea::make('input_rules.descriptionAr')->label('وصف البند بالعربية')->rows(2)->maxLength(1000)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['property', 'special_service', 'event_type', 'material', 'equipment'], true)),
            Textarea::make('input_rules.descriptionEn')->label('وصف البند بالإنجليزية')->rows(2)->maxLength(1000)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['material', 'equipment'], true)),
            Select::make('source_type')->label('المصدر الأصلي')->required()->options([
                'property' => 'نوع العقار',
                'room' => 'غرفة أو منطقة',
                'special_service' => 'خدمة تخصصية',
                'material' => 'مواد مطلوبة',
                'equipment' => 'معدات تنظيف من المنصة (قابلة للإرجاع)',
                'event_type' => 'نوع مناسبة',
                'hourly_worker' => 'عامل بالساعة (مدة مدفوعة مسبقاً)',
            ])->live(),
            Select::make('source_id')->live()->label('العنصر من الكتالوج الحالي')->required()->searchable()
                ->options(static fn (Get $get): array => self::sourceChoices((string) $get('source_type')))
                ->helperText(static function (Get $get): ?string {
                    if ($get('source_type') !== 'material') {
                        return null;
                    }
                    $type = CleaningMaterialType::query()->with('unit')->find($get('source_id'));
                    return $type === null ? 'اختر نوع المادة من كتالوج المواد.'
                        : 'السعر: '.$type->catalogUnitPrice().' ل.س / '.$type->unit?->name.' — الكمية محسوبة من قواعد نوع المادة، دون جهد عمل.';
                }),
            Select::make('measurement_mode')->live()->label('وحدة القياس')->required()->options([
                'count' => 'عدد',
                'sqm' => 'متر مربع',
                'linear_meter' => 'متر طولي',
                'piece' => 'قطعة',
                'hour' => 'ساعة',
                'fixed' => 'ثابت (التسعير غير مفعل)',
            ])->visible(static fn (Get $get): bool => $get('source_type') !== 'material'),
            Select::make('input_rules.materialRoomSize')->label('حجم الغرفة لحساب المواد')
                ->options(['small' => 'صغيرة', 'medium' => 'متوسطة', 'large' => 'كبيرة', 'very_large' => 'كبيرة جداً'])
                ->helperText('يجب تحديد الحجم الصريح لبند الغرفة المعدود لتوفير مواد التنظيف.')
                ->visible(static fn (Get $get): bool => $get('source_type') === 'room' && $get('measurement_mode') === 'count'),
            Toggle::make('required')->label('إلزامي')->default(false)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['material', 'equipment'], true)),
            Toggle::make('is_enabled')->label('مفعّل في المسودة')->default(true),
            TextInput::make('sort_order')->label('الترتيب')->numeric()->minValue(0)->maxValue(65535)->default(0),
            Repeater::make('presets')
                ->visible(static fn (Get $get): bool => $get('source_type') !== 'material')
                ->label('نطاقات القياس (لا تتضمن أسعاراً)')
                ->relationship('presets')
                ->schema([
                    TextInput::make('preset_key')->label('رمز النطاق')->required()->regex('/^[a-z][a-z0-9_.-]{0,59}$/')->maxLength(60),
                    TextInput::make('label_ar')->label('الاسم')->required()->maxLength(150),
                    TextInput::make('label_en')->label('English')->maxLength(150),
                    TextInput::make('minimum_value')->label('من')->numeric()->minValue(0)->required(),
                    TextInput::make('maximum_value')->label('إلى')->numeric()->gt('minimum_value')->required(),
                    TextInput::make('sort_order')->label('الترتيب')->numeric()->minValue(0)->default(0),
                ])
                ->columns(3)
                ->defaultItems(0),
            TextInput::make('input_rules.min')->label('أقل كمية مسموحة')->numeric()->minValue(0.01)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'event_type', 'hourly_worker', 'material'], true)),
            TextInput::make('input_rules.max')->label('أكبر كمية مسموحة')->numeric()->minValue(0.01)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'event_type', 'hourly_worker', 'material'], true)),
            TextInput::make('input_rules.step')->label('خطوة تغيير الكمية')->numeric()->minValue(0.01)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'event_type', 'hourly_worker', 'material'], true)),
            TagsInput::make('input_rules.propertyKeys')
                ->label('المنشآت التي يظهر فيها البند (رموز الكتالوج)')
                ->helperText('اتركه فارغاً للبند المشترك. استخدم رموز بنود المنشآت الموجودة في المسودة.')
                ->dehydrateStateUsing(static fn ($state) => array_values($state ?? []))
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['property', 'hourly_worker'], true))
                ->columnSpanFull(),
            TextInput::make('input_rules.splitUnitQuantity')
                ->label('أقصى كمية للمهمة الواحدة القابلة للتوزيع')
                ->helperText('اتركها فارغة إذا كان البند لا يقبل التقسيم. تطبق على الكمية وليس على السعر.')
                ->numeric()->minValue(0.01)->maxValue(9999999999)
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'material', 'hourly_worker'], true)
                    && in_array($get('measurement_mode'), ['sqm', 'linear_meter', 'hour'], true)),
            Repeater::make('input_rules.materialServiceQuantities')
                ->label('مواد الخدمة الخاصة')
                ->visible(static fn (Get $get): bool => $get('source_type') === 'special_service')
                ->schema([
                    Select::make('materialTypeId')->label('نوع المادة')
                        ->options(fn (): array => CleaningMaterialType::query()->where('is_active', true)
                            ->orderBy('name')->pluck('name', 'id')->all())
                        ->required()->searchable(),
                    TextInput::make('quantityPerUnit')->label('الكمية لكل وحدة من الخدمة')
                        ->numeric()->minValue(0.001)->step(0.001)->required(),
                ])->columns(2)->defaultItems(0)->reorderable(false)->columnSpanFull(),
            Select::make('input_rules.equipmentAssetIds')
                ->label('معدات إضافية مماثلة في المخزون')
                ->multiple()->searchable()
                ->options(static fn (Get $get): array => self::equipmentChoices((int) $get('source_id')))
                ->helperText('اختر الأصول المتطابقة فقط. الأصل الرئيسي محسوب تلقائياً.')
                ->visible(static fn (Get $get): bool => $get('source_type') === 'equipment')
                ->columnSpanFull(),
            Select::make('input_rules.equipmentServiceKeys')
                ->label('الخدمات التي تتطلب هذه المعدة')
                ->multiple()->searchable()->preload()
                ->options(fn (): array => $this->getOwnerRecord()->items()
                    ->where('source_type', 'special_service')->where('is_enabled', true)
                    ->orderBy('sort_order')->pluck('label_ar', 'item_key')->all())
                ->required(static fn (Get $get): bool => $get('source_type') === 'equipment')
                ->visible(static fn (Get $get): bool => $get('source_type') === 'equipment')
                ->helperText('تُضاف المعدة تلقائياً عند اختيار أي خدمة مرتبطة، مرة واحدة لكل زيارة.')
                ->columnSpanFull(),
            TextInput::make('input_rules.equipmentUnitPriceSyp')
                ->label('سعر طلب قطعة من المعدات لكل زيارة (ل.س)')
                ->numeric()->minValue(0.01)->maxValue(9999999999)
                ->required(static fn (Get $get): bool => $get('source_type') === 'equipment')
                ->visible(static fn (Get $get): bool => $get('source_type') === 'equipment'),
            KeyValue::make('input_rules.scopeLabels')
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'material'], true))
                ->label('أسماء نطاقات التعزيل المخصصة')
                ->keyLabel('رمز النطاق المطابق للتعرفة')
                ->valueLabel('الاسم الظاهر للعميل')
                ->helperText('النطاقات الشائعة لها أسماء عربية افتراضية. أضف اسماً لكل نطاق جديد غير معروف.')
                ->columnSpanFull(),
            Repeater::make('tariffRules')
                ->visible(static fn (Get $get): bool => ! in_array($get('source_type'), ['equipment', 'material'], true))
                ->label('قواعد السعر والجهد (مسودة — غير قابلة للتحصيل)')
                ->helperText(static fn (Get $get): ?string => $get('source_type') === 'event_type'
                    ? 'للمناسبات: اختر القياس بالساعة، حوسة، whole، وجهد 60 دقيقة للوحدة. الكمية مجموع ساعات العمال للمناسبة كاملة، وسعر الوحدة سعر ساعة عامل واحد. الحد الأعلى للشريحة غير شامل.'
                    : null)
                ->relationship('tariffRules')
                ->schema([
                    TextInput::make('rule_key')->label('المعرّف الثابت للقاعدة')
                        ->required()->regex('/^[a-z][a-z0-9_.-]{0,99}$/')->maxLength(100),
                    Select::make('cleaning_mode')->label('نمط التنظيف')->required()->options([
                        'regular' => 'حوسة',
                        'deep' => 'تعزيل',
                    ]),
                    TextInput::make('scope_key')->label('رمز النطاق (whole أو جزء محدد)')
                        ->required()->regex('/^[a-z][a-z0-9_.-]{0,99}$/')->default('whole')->maxLength(100),
                    TextInput::make('quantity_min')->label('الكمية من')
                        ->numeric()->minValue(0)->required(),
                    TextInput::make('quantity_max')->label('الكمية إلى')
                        ->numeric()->gt('quantity_min')->required(),
                    TextInput::make('unit_price')->label('سعر الوحدة للعميل (ل.س)')->helperText('السعر شامل حصة الإدارة؛ لا تُضاف العمولة فوقه.')
                        ->numeric()->minValue(0.01)
                        ->disabled(static fn (Get $get): bool => $get('../../source_type') === 'material')
                        ->required(static fn (Get $get): bool => $get('../../source_type') !== 'material')
                        ->helperText(static function (Get $get): ?string {
                            if ($get('../../source_type') !== 'material') {
                                return null;
                            }
                            $price = CleaningMaterialType::query()->with('unit')->find($get('../../source_id'))?->catalogUnitPrice();
                            return $price === null ? 'حدد سعر نوع المادة في كتالوج المواد أولاً.'
                                : 'السعر الحالي من نوع المادة: '.$price.' ل.س. يُحفظ تلقائياً عند حفظ المسودة.';
                        }),
                    TextInput::make('unit_effort_minutes')->label('جهد الوحدة (دقيقة عمل)')
                        ->numeric()->minValue(0.01)->maxValue(480)->required(),
                    Toggle::make('is_enabled')->label('مفعّل في المسودة')->default(true),
                ])
                ->columns(3)
                ->defaultItems(0),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('label_ar')
            ->columns([
                TextColumn::make('item_key')->label('المعرّف'),
                TextColumn::make('label_ar')->label('العنصر'),
                TextColumn::make('source_type')->label('المصدر')->badge(),
                TextColumn::make('measurement_mode')->label('وحدة القياس'),
                TextColumn::make('presets_count')->counts('presets')->label('الأحجام'),
                TextColumn::make('tariff_rules_count')->counts('tariffRules')->label('قواعد السعر والجهد'),
            ])
            ->headerActions([
                ...$this->pricingActions(),
                CreateAction::make()->label('إضافة عنصر')->mutateDataUsing(static function (array $data): array {
                    if (empty($data['input_rules']['propertyKeys'])) {
                        unset($data['input_rules']['propertyKeys']);
                    }
                    return self::normalizeItemRules($data);
                })->visible(fn (): bool => $this->editable())->authorize(fn (): bool => $this->editable()),
            ])
            ->recordActions([
                EditAction::make()->visible(fn (): bool => $this->editable())->authorize(fn (): bool => $this->editable())
                    ->modalDescription(static fn (CleaningV3CatalogItem $record): ?string => $record->source_type === 'material'
                        ? 'حفظ بند المادة في المسودة يعتمد قواعد الكمية والسعر من نوع المادة ويلغي قواعد الجهد القديمة لهذا البند. النسخ المنشورة لا تتغير.'
                        : null)
                    ->using(static function (CleaningV3CatalogItem $record, array $data): void {
                        // Editing scope labels must preserve existing input constraints.
                        if (array_key_exists('input_rules', $data)) {
                            $data['input_rules'] = array_replace($record->input_rules ?? [], $data['input_rules'] ?? []);
                        }
                        if (empty($data['input_rules']['propertyKeys'])) {
                            unset($data['input_rules']['propertyKeys']);
                        }
                        $data = self::normalizeItemRules($data);
                        DB::transaction(static function () use ($record, $data): void {
                            $version = CleaningV3CatalogVersion::query()->whereKey($record->catalog_version_id)->lockForUpdate()->firstOrFail();
                            if ($version->status !== CleaningV3CatalogVersion::DRAFT) {
                                throw new \LogicException('Only a draft catalog can be changed.');
                            }
                            if (($data['source_type'] ?? null) === 'material') {
                                $record->tariffRules()->delete();
                                $record->presets()->delete();
                            }
                            $record->update($data);
                        });
                    }),
                DeleteAction::make()->requiresConfirmation()->visible(fn (): bool => $this->editable())->authorize(fn (): bool => $this->editable()),
            ]);
    }

    private static function sourceChoices(string $type): array
    {
        return match ($type) {
            'property' => CleaningHomeType::query()->forSection(CleaningHomeType::SECTION_PROPERTY)->active()->pluck('title', 'id')->all(),
            'room' => CleaningRoomType::query()->where('is_active', true)->pluck('name', 'id')->all(),
            'special_service' => CleaningSpecialService::query()->where('is_active', true)->pluck('name', 'id')->all(),
            'material' => CleaningMaterialType::query()->where('is_active', true)->pluck('name', 'id')->all(),
            'equipment' => self::equipmentChoices(),
            'event_type' => CleaningEventType::query()->where('is_active', true)->pluck('name', 'id')->all(),
            'hourly_worker' => \Modules\Cleaning\Models\CleaningBillingPolicy::query()
                ->where('is_active', true)->where('billing_mode', 'full_booked_time')->pluck('name', 'id')->all(),
            default => [],
        };
    }

    private static function equipmentChoices(int $except = 0): array
    {
        return CleaningSpecialServiceEquipment::query()->where('is_active', true)
            ->when($except > 0, fn ($query) => $query->whereKeyNot($except))
            ->orderBy('name')->get()->mapWithKeys(static fn ($asset) => [
                $asset->id => $asset->name.' ('.($asset->asset_code ?? $asset->id).')',
            ])->all();
    }

    private static function normalizeItemRules(array $data): array
    {
        if (($data['source_type'] ?? null) === 'material') {
            $propertyKeys = $data['input_rules']['propertyKeys'] ?? [];
            $data['measurement_mode'] = 'fixed';
            $data['required'] = false;
            $data['input_rules'] = ['materialSupply' => true];
            if ($propertyKeys !== []) {
                $data['input_rules']['propertyKeys'] = $propertyKeys;
            }
            return $data;
        }
        unset($data['input_rules']['materialSupply']);
        if (($data['source_type'] ?? null) !== 'room' || ($data['measurement_mode'] ?? null) !== 'count'
            || blank($data['input_rules']['materialRoomSize'] ?? null)) {
            unset($data['input_rules']['materialRoomSize'], $data['input_rules']['materialRoomCode']);
        }
        foreach (['min', 'max', 'step'] as $key) {
            if (blank($data['input_rules'][$key] ?? null)) {
                unset($data['input_rules'][$key]);
            }
        }
        if (in_array($data['source_type'] ?? null, ['event_type', 'hourly_worker'], true)) {
            $data['measurement_mode'] = 'hour';
            $data['required'] = false;
            $data['input_rules']['componentId'] = 'numeric';
            $data['input_rules']['min'] = 1;
            $data['input_rules']['max'] = $data['source_type'] === 'hourly_worker' ? 160 : 470;
            $data['input_rules']['step'] = 0.5;
            if ($data['source_type'] === 'hourly_worker') {
                unset($data['input_rules']['propertyKeys'], $data['input_rules']['splitUnitQuantity']);
            }
        }
        if (($data['measurement_mode'] ?? null) === 'fixed' && ($data['source_type'] ?? null) !== 'event_type') {
            $data['input_rules']['componentId'] = 'stepper';
            $data['input_rules']['min'] = 1;
            $data['input_rules']['max'] = 1;
            $data['input_rules']['step'] = 1;
        }
        if (blank($data['input_rules']['splitUnitQuantity'] ?? null)
            || ! in_array($data['measurement_mode'] ?? null, ['sqm', 'linear_meter', 'hour'], true)
            || ($data['source_type'] ?? null) === 'equipment') {
            unset($data['input_rules']['splitUnitQuantity']);
        }
        if (($data['source_type'] ?? null) === 'special_service') {
            $data['input_rules']['materialServiceQuantities'] = array_values($data['input_rules']['materialServiceQuantities'] ?? []);
        } else {
            unset($data['input_rules']['materialServiceQuantities']);
        }
        if (($data['source_type'] ?? null) === 'equipment') {
            $data['measurement_mode'] = 'piece';
            $data['required'] = false;
            foreach (['scopeLabels', 'min', 'max', 'step', 'maxSelections', 'propertyKeys'] as $key) {
                unset($data['input_rules'][$key]);
            }
            $data['input_rules']['componentId'] = 'stepper';
        } else {
            unset($data['input_rules']['equipmentAssetIds'], $data['input_rules']['equipmentUnitPriceSyp'], $data['input_rules']['equipmentServiceKeys']);
        }

        return $data;
    }

    private function editable(): bool
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof CleaningV3CatalogVersion
            && CleaningCatalogPricingAccess::canEdit($owner);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof CleaningV3CatalogVersion
            && $ownerRecord->status === CleaningV3CatalogVersion::DRAFT
            && $ownerRecord->version_key !== \Modules\Cleaning\Services\CleaningV3QaEnvironment::CATALOG_KEY
            && CleaningCatalogPricingAccess::canViewAny();
    }

    private function pricingActions(): array
    {
        return [
            Action::make('syncMissingCatalogDefinitions')
                ->label('إضافة التعريفات الناقصة إلى مسودة V3')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->editable())
                ->authorize(fn (): bool => $this->editable())
                ->requiresConfirmation()
                ->modalDescription('تضاف التعريفات النشطة الناقصة كبنود معطلة للمراجعة. اضبط وحداتها وأسعارها ثم فعّلها قبل النشر.')
                ->action(function (): void {
                    $count = DB::transaction(function (): int {
                        $version = CleaningV3CatalogVersion::query()
                            ->whereKey($this->getOwnerRecord()->id)->lockForUpdate()->firstOrFail();
                        $version->assertEditable();
                        $count = 0;
                        foreach (['property', 'room', 'special_service', 'event_type', 'material', 'equipment', 'hourly_worker'] as $type) {
                            $existing = $version->items()->where('source_type', $type)->pluck('source_id')->all();
                            foreach (self::sourceChoices($type) as $id => $label) {
                                if (in_array((int) $id, array_map('intval', $existing), true)) {
                                    continue;
                                }
                                $key = 'source.'.$type.'.'.$id;
                                if ($version->items()->where('item_key', $key)->exists()) {
                                    throw new \DomainException('V3_SOURCE_KEY_CONFLICT:'.$key);
                                }
                                $data = self::normalizeItemRules([
                                    'item_key' => $key, 'source_type' => $type, 'source_id' => (int) $id,
                                    'label_ar' => (string) $label, 'measurement_mode' => 'fixed',
                                    'required' => false, 'is_enabled' => false, 'input_rules' => [],
                                ]);
                                $version->items()->create($data);
                                $count++;
                            }
                        }

                        return $count;
                    });
                    Notification::make()->title('تمت إضافة '.$count.' تعريفات إلى المسودة')->success()->send();
                }),
            Action::make('importRoomAreaDefinitions')
                ->label('استيراد إعدادات المساحات والمنشآت')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->editable())
                ->authorize(fn (): bool => $this->editable())
                ->requiresConfirmation()
                ->modalDescription('تنسخ الإعدادات إلى مسودة الكتالوج فقط وتدخل في بصمة المراجعة. لا تغير النسخة المنشورة.')
                ->action(function (): void {
                    try {
                        app(\Modules\Cleaning\Services\CleaningV3AreaCatalog::class)->syncDraft($this->getOwnerRecord());
                        Notification::make()->title('تم استيراد إعدادات المساحات إلى المسودة')->success()->send();
                    } catch (\DomainException $error) {
                        Notification::make()->title('إعدادات المساحات غير مكتملة')->body($error->getMessage())->danger()->persistent()->send();
                    }
                }),
            Action::make('publishCatalog')
                ->label('اعتماد الأسعار ونشر الكتالوج')
                ->icon('heroicon-o-check-circle')
                ->visible(fn (): bool => config('cleaning_v3_catalog.admin_publication_enabled', false)
                    && \Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::authorized()
                    && CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->authorize(fn (): bool => \Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::authorized())
                ->requiresConfirmation()
                ->form([
                    TextInput::make('reviewedFingerprint')->label('بصمة النسخة التي تمت مراجعتها')
                        ->default(fn () => app(CleaningV3CatalogReviewManifestService::class)->fingerprint($this->getOwnerRecord()))
                        ->readOnly()->required(),
                    \Filament\Forms\Components\Checkbox::make('approved')
                        ->label('راجعت الأسعار والمدد ونطاقات القياس وأوافق على نشر هذه النسخة للعملاء')
                        ->rule('accepted')->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        if (($data['approved'] ?? false) !== true) {
                            throw new \DomainException('V3_PUBLICATION_APPROVAL_REQUIRED');
                        }
                        app(\Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::class)->publish($this->getOwnerRecord(), $data['reviewedFingerprint']);
                        Notification::make()->title('تم اعتماد ونشر الكتالوج')->success()->send();
                        $this->redirect(CleaningHomeTypeResource::getUrl('index'));
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        Notification::make()->title('تعذر النشر')->body(implode(' — ', array_map(
                            fn (string $issue): string => $this->readinessIssueLabel($issue), $e->errors()['catalog'] ?? [],
                        )))->danger()->persistent()->send();
                    } catch (\DomainException|\LogicException $e) {
                        Notification::make()->title('تعذر النشر، أعد مراجعة النسخة')->danger()->send();
                    }
                }),
            Action::make('reviewDraftManifest')
                ->label('بصمة مراجعة الكتالوج')
                ->icon('heroicon-o-finger-print')
                ->color('gray')
                ->visible(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->authorize(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->action(function (): void {
                    $manifest = app(CleaningV3CatalogReviewManifestService::class)->inspect($this->getOwnerRecord());
                    Notification::make()
                        ->title('بصمة المسودة للمراجعة فقط')
                        ->body('SHA-256: '.$manifest['fingerprint'].' — البنود: '.$manifest['itemCount']
                            .' — قواعد السعر والجهد: '.$manifest['tariffRuleCount']
                            .' — عوائق الاعتماد: '.count($manifest['issueCodes'])
                            .'. لا تسمح هذه البصمة بالنشر أو الحجز أو التحصيل.')
                        ->warning()->persistent()->send();
                }),
            Action::make('reviewDraftReadiness')
                ->label('فحص جاهزية نشر الكتالوج')
                ->icon('heroicon-o-clipboard-document-check')
                ->color('warning')
                ->visible(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->authorize(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->action(function (): void {
                    /** @var CleaningV3CatalogVersion $version */
                    $version = $this->getOwnerRecord();
                    $problems = config('cleaning_v3_catalog.admin_publication_enabled', false)
                        ? app(\Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::class)->issues($version)
                        : app(CleaningV3CatalogDraftValidator::class)->review($version);
                    // All reads are fresh. This action NEVER publishes,
                    // approves financing, or changes a saved price.
                    Notification::make()
                        ->title($problems === []
                            ? 'لا توجد مشاكل بنيوية مكتشفة'
                            : 'الكتالوج غير جاهز للنشر: '.count($problems).' مشكلة')
                        ->body($problems === []
                            ? 'هذا الفحص لا يعتبر موافقة مالية أو إذناً بالنشر.'
                            : implode(' — ', array_map(
                                fn (string $problem): string => $this->readinessIssueLabel($problem),
                                array_slice($problems, 0, 12),
                            )))
                        ->warning()
                        ->persistent()
                        ->send();
                }),
            Action::make('previewDraftTariff')
                ->label('معاينة السعر والجهد دون حجز')
                ->icon('heroicon-o-calculator')
                ->color('gray')
                ->visible(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->authorize(fn (): bool => CleaningCatalogPricingAccess::canEdit($this->getOwnerRecord()))
                ->modalDescription('هذه معاينة حسابية للمسودة فقط؛ لا تنشئ عرض سعر معتمداً ولا حجزاً أو تحصيلاً.')
                ->form([
                    Select::make('itemKey')
                        ->label('بند الخدمة')
                        ->options(fn (): array => $this->getOwnerRecord()->items()
                            ->where('is_enabled', true)->where('source_type', '!=', 'material')->pluck('label_ar', 'item_key')->all())
                        ->required()->searchable(),
                    Select::make('cleaningMode')->label('نمط التنظيف')->options([
                        'regular' => 'حوسة',
                        'deep' => 'تعزيل',
                    ])->required(),
                    TextInput::make('scopeKey')
                        ->label('رمز الجزء (whole أو floors...)')
                        ->required()->default('whole')
                        ->regex('/^[a-z][a-z0-9_.-]{0,99}$/'),
                    TextInput::make('quantity')->label('الكمية')
                        ->required()
                        ->regex('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'),
                ])
                ->action(function (array $data): void {
                    try {
                        /** @var CleaningV3CatalogVersion $version */
                        $version = $this->getOwnerRecord();
                        $result = app(CleaningV3CatalogDraftEstimateService::class)->estimate(
                            $version,
                            [[
                                'itemKey' => (string) $data['itemKey'],
                                'cleaningMode' => (string) $data['cleaningMode'],
                                'scopeKey' => (string) $data['scopeKey'],
                                'quantity' => (string) $data['quantity'],
                            ]],
                        );

                        Notification::make()
                            ->title('نتيجة المعاينة غير الملزمة')
                            ->body(
                                'السعر التقديري: '.$result['estimatedBaseAmountSyp']
                                .' ل.س — الجهد التقديري: '.$result['estimatedEffortMinutes']
                                .' دقيقة. يلزم اعتماد القدرة والتمويل قبل الحجز.'
                            )
                            ->success()
                            ->send();
                    } catch (Throwable) {
                        Notification::make()
                            ->title('لا يمكن معاينة هذه القاعدة')
                            ->body('تحقق من البند والنطاق والكمية وعدم تداخل شرائح الأسعار.')
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    private function readinessIssueLabel(string $problem): string
    {
        [$code, $itemKey] = array_pad(explode(':', $problem, 2), 2, null);
        $message = match ($code) {
            'CATALOG_NO_BOOKABLE_SERVICE' => 'لا توجد خدمة قابلة للحجز ضمن هذا النموذج',
            'EVENT_FORM_REQUIRES_TASK_FIELDS' => 'افصل نموذج المناسبة الزمنية عن بنود التنظيف الإلزامية',
            'EVENT_TYPE_MUST_BE_OPTIONAL' => 'نوع المناسبة يحدد من جدول المناسبة وليس كحقل إلزامي',
            'TASK_QUANTITY_LIMIT_EXCEEDED' => 'عدد القطع أكبر من حد التخطيط المدعوم',
            'FINITE_QUANTITY_RANGE_REQUIRED' => 'حدد أقل وأكبر كمية مسموحة للبند',
            'FIXED_QUANTITY_REQUIRED' => 'السعر الثابت يتطلب كمية واحدة',
            'INTEGER_QUANTITY_REQUIRED' => 'العدد والقطعة يتطلبان كميات وخطوة صحيحة',
            'TARIFF_COVERAGE_INCOMPLETE' => 'التعرفة لا تغطي كل الكميات أو نطاق التنظيف',
            'EVENT_COVERAGE_INCOMPLETE' => 'تعرفة المناسبة لا تغطي ساعات العمال المسموحة',
            'UNSUPPORTED_PRICED_COMPONENT' => 'البند المسعر يتطلب حقل كمية مدعوماً',
            'CATALOG_FIELD_LIMIT_EXCEEDED' => 'عدد البنود أكبر من الحد المدعوم',
            'INVALID_EVENT_HOURLY_TARIFF' => 'تعرفة المناسبة يجب أن تكون بالساعة وجهد 60 دقيقة',
            'CATALOG_EMPTY' => 'لا توجد بنود في المسودة',
            'INVALID_SOURCE' => 'مصدر البند غير صالح أو غير مفعّل',
            'INVALID_PRESET' => 'حدود قياس غير صحيحة',
            'OVERLAPPING_PRESETS' => 'تداخل نطاقات القياس',
            'UNSUPPORTED_INPUT_RULES' => 'قواعد إدخال غير مدعومة',
            'REQUIRED_COMPONENT_UNSUPPORTED' => 'حقل إلزامي لا يستطيع الخادم التحقق منه',
            'INVALID_INPUT_CONSTRAINTS' => 'قيود الحقل غير صحيحة',
            'TARIFF_MISSING' => 'سعر أو جهد البند غير محدد',
            'INVALID_TARIFF' => 'سعر أو جهد غير صالح',
            'MATERIAL_TYPE_PRICE_UNAVAILABLE' => 'سعر نوع المادة أو وحدته غير متاحين',
            'MATERIAL_TYPE_PRICE_CHANGED' => 'تغير سعر نوع المادة، أعد حفظ التعرفة في المسودة قبل اعتمادها',
            'OVERLAPPING_TARIFFS' => 'شرائح أسعار متداخلة',
            'TARIFF_GAP' => 'فجوة بين شرائح الأسعار',
            'TARIFF_START_GAP' => 'شرائح الأسعار لا تغطي أقل كمية مسموحة',
            'TARIFF_END_GAP' => 'شرائح الأسعار لا تغطي أعلى كمية مسموحة',
            'APPROVED_CATALOG_COVERAGE_MATRIX_MISSING' => 'مصفوفة تغطية الكتالوج غير معتمدة',
            'APPROVED_V3_PRICING_AND_FUNDING_PROOF_MISSING' => 'اعتماد التسعير والتمويل لم يكتمل',
            default => 'حالة تتطلب مراجعة فنية: '.$code,
        };

        return $itemKey === null ? $message : $message.' ('.$itemKey.')';
    }
}
