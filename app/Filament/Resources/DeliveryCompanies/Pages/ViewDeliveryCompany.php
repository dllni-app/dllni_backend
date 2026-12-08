<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryCompanies\Pages;

use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Illuminate\Support\Str;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Services\DeliveryCollectionService;
use App\Filament\Support\AdminDeliveryAccess;

final class ViewDeliveryCompany extends ViewRecord
{
    protected static string $resource = DeliveryCompanyResource::class;

    public function getTitle(): string
    {
        return (string) $this->record->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pause_dispatch')
                ->label(__('delivery_admin.governance.pause'))
                ->icon('heroicon-o-pause-circle')->color('warning')
                ->visible(fn (): bool => $this->canGovern() && $this->record->platform_dispatch_paused_at === null)
                ->authorize(fn (): bool => $this->canGovern())
                ->schema([Textarea::make('reason')->label(__('delivery_admin.governance.reason'))->required()->maxLength(1000)])
                ->modalDescription(__('delivery_admin.governance.pause_help'))->requiresConfirmation()
                ->action(fn (array $data) => $this->changeDispatchPause(true, (string) ($data['reason'] ?? ''))),
            Action::make('resume_dispatch')
                ->label(__('delivery_admin.governance.resume'))
                ->icon('heroicon-o-play-circle')->color('success')
                ->visible(fn (): bool => $this->canGovern() && $this->record->platform_dispatch_paused_at !== null)
                ->authorize(fn (): bool => $this->canGovern())
                ->schema([Textarea::make('reason')->label(__('delivery_admin.governance.reason'))->required()->maxLength(1000)])
                ->modalDescription(__('delivery_admin.governance.resume_help'))->requiresConfirmation()
                ->action(fn (array $data) => $this->changeDispatchPause(false, (string) ($data['reason'] ?? ''))),
            Action::make('record_collection')
                ->label(__('delivery_admin.collection.action'))
                ->icon('heroicon-o-banknotes')
                ->color('success')
                ->visible(fn (): bool => $this->canRecordCollection())
                ->authorize(fn (): bool => $this->canRecordCollection())
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'تحصيل من الشركة وليس من العميل — '.config('delivery.pricing.default_currency', 'SYP'))
                ->fillForm(function (): array {
                    $currency = (string) config('delivery.pricing.default_currency', 'SYP');
                    $account = $this->record->financialAccounts()->where('currency', $currency)->first();
                    return ['settlement_intent' => (string) Str::uuid(), 'currency' => $currency, 'expected_balance' => $account?->current_balance ?? '0.00'];
                })
                ->form([
                    Hidden::make('settlement_intent')->required(),
                    Hidden::make('currency')->required(),
                    Hidden::make('expected_balance')->required(),
                    TextInput::make('amount')
                        ->label(__('delivery_admin.collection.fields.amount'))
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->step(0.01)
                        ->rule('regex:/^\\d{1,12}(?:\\.\\d{1,2})?$/'),
                    TextInput::make('evidence_reference')->label(__('delivery_admin.collection.fields.evidence_reference'))
                        ->helperText(__('delivery_admin.collection.evidence_help'))->required()->maxLength(160),
                    Checkbox::make('evidence_reviewed')->label(__('delivery_admin.collection.evidence_reviewed'))->accepted()->required(),
                    Textarea::make('note')
                        ->label(__('delivery_admin.collection.fields.note'))
                        ->maxLength(1000)
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    /** @var DeliveryCompany $company */
                    abort_unless($this->canRecordCollection(), 403);
                    $company = DeliveryCompanyResource::getEloquentQuery()->findOrFail($this->record->getKey());
                    abort_unless(DeliveryCompanyResource::canView($company), 403);

                    try {
                        $transaction = app(DeliveryCollectionService::class)->recordManualCollection(
                            company: $company,
                            amount: (string) $data['amount'],
                            note: isset($data['note']) ? (string) $data['note'] : null,
                            recordedByUserId: auth()->id(),
                            settlementIntent: (string) ($data['settlement_intent'] ?? ''),
                            expectedBalance: (string) ($data['expected_balance'] ?? ''),
                            currency: (string) ($data['currency'] ?? ''),
                            evidenceReference: (string) ($data['evidence_reference'] ?? ''),
                            evidenceReviewed: ($data['evidence_reviewed'] ?? false) === true,
                        );
                        Notification::make()
                            ->title($transaction->wasRecentlyCreated ? __('delivery_admin.collection.success') : 'تم تسجيل هذه العملية مسبقاً')
                            ->success()->send();
                    } catch (\InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('تعذر تسجيل التحصيل')
                            ->body(__('delivery_admin.collection.invalid_evidence'))->send();
                    }

                    $this->record = DeliveryCompanyResource::getEloquentQuery()->findOrFail($company->id);
                }),
        ];
    }

    private function canGovern(): bool
    {
        return AdminDeliveryAccess::allows('delivery_companies.view') && AdminDeliveryAccess::allows('delivery_companies.update');
    }

    private function changeDispatchPause(bool $pause, string $reason): void
    {
        abort_unless($this->canGovern(), 403);
        $company = DeliveryCompanyResource::getEloquentQuery()->findOrFail($this->record->getKey());
        app(\Modules\Delivery\Services\DeliveryCompanyGovernanceService::class)->setDispatchPaused($company, $pause, $reason);
        $this->record = DeliveryCompanyResource::getEloquentQuery()->findOrFail($company->id);
        Notification::make()->title(__($pause ? 'delivery_admin.governance.paused' : 'delivery_admin.governance.resumed'))->success()->send();
    }

    private function canRecordCollection(): bool
    {
        return AdminDeliveryAccess::allows('delivery_companies.update')
            && AdminDeliveryAccess::allows('platform_finance.view')
            && AdminDeliveryAccess::allows('platform_finance.update');
    }
}
