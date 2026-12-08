<?php

declare(strict_types=1);

namespace App\Filament\Resources\RestaurantDisputes\Pages;

use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use App\Filament\Support\RestaurantDisputeReview;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Modules\Resturants\Enums\RestaurantDisputeStatus;

final class ViewRestaurantOrderDispute extends ViewRecord
{
    protected static string $resource = RestaurantOrderDisputeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('start_review')->label('بدء المراجعة')
                ->authorize(fn (): bool => $this->canReview())
                ->visible(fn (): bool => $this->canReview() && $this->record->status === RestaurantDisputeStatus::Open)
                ->schema([$this->reason('سبب المراجعة')])
                ->action(function (array $data): void {
                    app(RestaurantDisputeReview::class)->start($this->record, $data['reason']);
                    $this->refreshDispute();
                }),
            Action::make('add_note')->label('تحديث ملاحظة المراجعة')
                ->authorize(fn (): bool => $this->canReview())
                ->visible(fn (): bool => $this->canReview() && RestaurantDisputeReview::isOpen($this->record))
                ->schema([$this->reason('الملاحظة')->default(fn (): ?string => $this->record->admin_note)])
                ->action(function (array $data): void {
                    app(RestaurantDisputeReview::class)->note($this->record, $data['reason']);
                    $this->refreshDispute();
                }),
            Action::make('close_without_adjustment')->label('إغلاق دون تعديل مالي')
                ->authorize(fn (): bool => $this->canReview())
                ->visible(fn (): bool => $this->canReview() && RestaurantDisputeReview::canCloseWithoutAdjustment($this->record))
                ->schema([$this->reason('الأدلة وسبب الإغلاق')])
                ->modalDescription('هذا الإجراء لا ينفذ استرداداً أو خصماً أو تحويلاً مالياً.')
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    app(RestaurantDisputeReview::class)->close($this->record, $data['reason']);
                    $this->refreshDispute();
                }),
        ];
    }

    private function canReview(): bool
    {
        return RestaurantOrderDisputeResource::canView($this->record) && RestaurantOrderDisputeResource::canEdit($this->record);
    }

    private function reason(string $label): Textarea
    {
        return Textarea::make('reason')->label($label)->required()->maxLength(2000)->rows(3);
    }

    private function refreshDispute(): void
    {
        Notification::make()->title('تم تحديث النزاع')->success()->send();
        $this->redirect(RestaurantOrderDisputeResource::getUrl('view', ['record' => $this->record]));
    }
}
