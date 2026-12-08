<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\Pages;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Models\Dispute;
use App\Models\DisputeMessage;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Delivery\Services\DeliveryDisputeService;

final class ViewDeliveryDispute extends ViewRecord
{
    protected static string $resource = DeliveryDisputeResource::class;

    public function getTitle(): string
    {
        return 'نزاع التوصيل '.$this->record->ticket_number;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_message')
                ->label('إضافة رسالة')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->authorize(fn (): bool => DeliveryDisputeResource::canIntervene())
                ->visible(fn (): bool => DeliveryDisputeResource::canIntervene() && ! $this->record->status->isTerminal())
                ->schema([Textarea::make('body')->label('الرسالة')->required()->maxLength(5000)])
                ->action(function (array $data): void {
                    $body = $this->nonEmpty($data['body'] ?? '', 'body', 5000);
                    DB::transaction(function () use ($body): void {
                        $dispute = $this->lockedDispute();
                        abort_if($dispute->status->isTerminal(), 403);
                        $message = $this->appendMessage($dispute, $body);
                        activity('delivery_disputes_admin')->performedOn($dispute)->causedBy(auth()->user())
                            ->withProperties(['message_id' => $message->id])->log('delivery_dispute_message_added');
                        app(DeliveryDisputeService::class)->notifyMessage($dispute);
                    }, 3);
                    $this->record->refresh();
                    Notification::make()->title('تمت إضافة الرسالة')->success()->send();
                }),
            Action::make('start_review')
                ->label('بدء المراجعة')->icon('heroicon-o-magnifying-glass')
                ->authorize(fn (): bool => DeliveryDisputeResource::canIntervene())
                ->visible(fn (): bool => DeliveryDisputeResource::canIntervene() && $this->record->status === DisputeStatus::Open)
                ->schema([Textarea::make('reason')->label('سبب المراجعة')->required()->maxLength(2000)])
                ->requiresConfirmation()
                ->action(fn (array $data) => $this->applyDisputeDecision(DisputeStatus::UnderReview, null, $data)),
            Action::make('decide')
                ->label('اتخاذ قرار')->icon('heroicon-o-check-circle')
                ->authorize(fn (): bool => DeliveryDisputeResource::canIntervene())
                ->visible(fn (): bool => DeliveryDisputeResource::canIntervene() && $this->record->status === DisputeStatus::UnderReview)
                ->schema([
                    Select::make('resolution')->label('نتيجة المراجعة')->required()
                        ->options(fn (): array => $this->decisionOptions($this->record)),
                    Textarea::make('reason')->label('الأدلة وسبب القرار')->required()->maxLength(2000),
                ])
                ->modalDescription('القرار نهائي في هذا المسار. لا يؤكد استرداد أموال العميل ولا يغير حالة الدفع.')
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    $resolution = DisputeResolution::tryFrom((string) ($data['resolution'] ?? ''));
                    if (! in_array($resolution, [DisputeResolution::Dismissed, DisputeResolution::WorkerPenalty], true)) {
                        throw ValidationException::withMessages(['resolution' => 'اختر نتيجة مراجعة صالحة.']);
                    }
                    $this->applyDisputeDecision($resolution === DisputeResolution::Dismissed ? DisputeStatus::Rejected : DisputeStatus::Resolved, $resolution, $data);
                }),
        ];
    }

    private function decisionOptions(Dispute $dispute): array
    {
        // Keep existing rejection and configured penalty semantics; no new
        // refund, appeal, or manual financial adjustments.
        $options = [DisputeResolution::Dismissed->value => 'رفض النزاع'];
        // A configured monetary penalty is a financial mutation. Do not grant
        // finance authority implicitly through an operations-only permission.
        $financialAllowed = (float) config('delivery.financial.dispute_penalty_amount', 0) <= 0
            || (\App\Filament\Support\AdminDeliveryAccess::allows('platform_finance.view')
                && \App\Filament\Support\AdminDeliveryAccess::allows('platform_finance.update'));
        if ($financialAllowed && DeliveryDisputeService::hasVerifiedParticipant($dispute)) {
            $options[DisputeResolution::WorkerPenalty->value] = 'تطبيق الجزاء المعتمد على المندوب المسجل';
        }

        return $options;
    }

    private function applyDisputeDecision(DisputeStatus $target, ?DisputeResolution $resolution, array $data): void
    {
        $reason = $this->nonEmpty($data['reason'] ?? '', 'reason', 2000);
        DB::transaction(function () use ($target, $resolution, $reason): void {
            $dispute = $this->lockedDispute();
            $before = $dispute->status;
            $valid = $target === DisputeStatus::UnderReview
                ? $before === DisputeStatus::Open && $resolution === null
                : $before === DisputeStatus::UnderReview && $resolution !== null
                    && array_key_exists($resolution->value, $this->decisionOptions($dispute));
            if (! $valid) {
                throw ValidationException::withMessages(['reason' => 'تغيرت حالة النزاع أو لم تثبت هوية الطرف المعني. أعد تحميل السجل.']);
            }

            // The observer owns existing trust, notification and ledger effects.
            // Status and outcome are persisted together in the locked transaction.
            $dispute->update(['status' => $target->value, 'resolution' => $resolution?->value]);
            $message = $this->appendMessage($dispute, 'مراجعة الإدارة: '.$reason);
            activity('delivery_disputes_admin')->performedOn($dispute)->causedBy(auth()->user())
                ->withProperties(['from' => $before->value, 'to' => $target->value, 'resolution' => $resolution?->value, 'message_id' => $message->id])
                ->log('delivery_dispute_status_changed');
        }, 3);
        $this->record->refresh();
        Notification::make()->title('تم تحديث حالة النزاع')->success()->send();
    }

    private function lockedDispute(): Dispute
    {
        abort_unless(DeliveryDisputeResource::canIntervene(), 403);
        $dispute = Dispute::query()->where('booking_type', 'delivery_order')->lockForUpdate()->findOrFail($this->record->getKey());
        abort_unless(DeliveryDisputeResource::canView($dispute), 403);

        return $dispute;
    }

    private function appendMessage(Dispute $dispute, string $body): DisputeMessage
    {
        return $dispute->messages()->create(['sender_id' => auth()->id(), 'sender_type' => 'user', 'body' => $body]);
    }

    private function nonEmpty(mixed $value, string $field, int $max): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '' || mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$field => 'أدخل نصاً صالحاً.']);
        }

        return $value;
    }
}
