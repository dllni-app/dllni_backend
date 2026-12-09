<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningHomeTypes\Pages;

use App\Filament\Resources\CleaningHomeTypes\CleaningHomeTypeResource;
use App\Filament\Resources\CleaningHomeTypes\RelationManagers\CatalogPricingEditor;
use App\Filament\Support\CleaningCatalogPricingAccess;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3QaEnvironment;
use Modules\Cleaning\Services\CleaningBookingPresentation;

final class ListCleaningHomeTypes extends ListRecords
{
    protected static string $resource = CleaningHomeTypeResource::class;

    #[Url(as: 'pricing')]
    public ?int $pricingDraft = null;

    public function getTitle(): string|Htmlable
    {
        return __('cleaning_catalog.approval.definitions');
    }

    public function content(Schema $schema): Schema
    {
        if ($this->pricingDraft === null) {
            return parent::content($schema);
        }

        abort_unless(CleaningCatalogPricingAccess::canViewAny(), 403);
        $draft = self::drafts()->findOrFail($this->pricingDraft);

        return $schema->components([
            Livewire::make(CatalogPricingEditor::class, [
                'ownerRecord' => $draft,
                'pageClass' => self::class,
            ])->key('catalog-pricing-'.$draft->id),
        ]);
    }

    protected function getHeaderActions(): array
    {
        if ($this->pricingDraft !== null) {
            return [
                Action::make('backToDefinitions')->label(__('cleaning_catalog.approval.back'))
                    ->color('gray')->url(CleaningHomeTypeResource::getUrl('index')),
            ];
        }

        return [
            CreateAction::make()->label(__('cleaning_catalog.approval.add_property')),
            Action::make('editBookingPresentation')
                ->label('نصوص تطبيق التنظيف')
                ->icon('heroicon-o-document-text')
                ->visible(fn (): bool => CleaningHomeTypeResource::canReorderTypes())
                ->authorize(fn (): bool => CleaningHomeTypeResource::canReorderTypes())
                ->modalHeading('تعديل النصوص الموجودة في مسار الحجز')
                ->fillForm(fn (): array => CleaningBookingPresentation::texts())
                ->schema(array_map(
                    static fn (string $key, array $definition): Textarea => Textarea::make($key)
                        ->label($definition['label'])->rows(2)->required()->maxLength(1000),
                    array_keys(CleaningBookingPresentation::DEFINITIONS),
                    array_values(CleaningBookingPresentation::DEFINITIONS),
                ))
                ->action(function (array $data): void {
                    CleaningBookingPresentation::update($data);
                    Notification::make()->title('تم حفظ نصوص تطبيق التنظيف')->success()->send();
                }),
            Action::make('reviewPricing')
                ->label(__('cleaning_catalog.approval.review'))
                ->icon('heroicon-o-clipboard-document-check')
                ->visible(fn (): bool => CleaningCatalogPricingAccess::canViewAny() && self::drafts()->exists())
                ->authorize(fn (): bool => CleaningCatalogPricingAccess::canViewAny())
                ->schema([
                    Select::make('draft')->label(__('cleaning_catalog.approval.pending'))
                        ->options(fn (): array => self::drafts()->orderByDesc('updated_at')->pluck('title', 'id')->all())
                        ->default(fn () => self::drafts()->count() === 1 ? self::drafts()->value('id') : null)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $draft = self::drafts()->findOrFail($data['draft']);
                    $this->redirect(CleaningHomeTypeResource::getUrl('index', ['pricing' => $draft->id]));
                }),
            Action::make('preparePricing')
                ->label(__('cleaning_catalog.approval.prepare'))
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => CleaningCatalogPricingAccess::canCreate() && ! self::drafts()->exists())
                ->authorize(fn (): bool => CleaningCatalogPricingAccess::canCreate())
                ->requiresConfirmation()
                ->action(function (): void {
                    try {
                        $draft = DB::transaction(function (): CleaningV3CatalogVersion {
                            $pointer = DB::table('cleaning_v3_catalog_publication')->where('id', 1)->lockForUpdate()->first();
                            if ($pointer === null) {
                                throw new \DomainException('V3_PUBLICATION_REGISTRY_UNAVAILABLE');
                            }
                            $existing = self::drafts()->first();
                            if ($existing !== null) {
                                return $existing;
                            }
                            if ($pointer->catalog_version_id !== null) {
                                abort_unless(CleaningV3AdminCatalogPublication::authorized(), 403);
                                return app(CleaningV3AdminCatalogPublication::class)->duplicate(
                                    CleaningV3CatalogVersion::query()->findOrFail($pointer->catalog_version_id)
                                );
                            }
                            return CleaningV3CatalogVersion::query()->create(['title' => __('cleaning_catalog.approval.pending')]);
                        });
                        $this->redirect(CleaningHomeTypeResource::getUrl('index', ['pricing' => $draft->id]));
                    } catch (\DomainException|\Illuminate\Validation\ValidationException $e) {
                        Notification::make()->title(__('cleaning_catalog.approval.unavailable'))->danger()->send();
                    }
                }),
        ];
    }

    private static function drafts(): \Illuminate\Database\Eloquent\Builder
    {
        return CleaningV3CatalogVersion::query()->where('status', CleaningV3CatalogVersion::DRAFT)
            ->where('version_key', '!=', CleaningV3QaEnvironment::CATALOG_KEY);
    }
}
