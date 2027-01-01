<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningFinancialPenalties\Widgets;

use App\Enums\UserModuleType;
use App\Models\Worker;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Cleaning\Services\AdminCleaningTransactionService;

final class CleaningWorkersBulkFinance extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('العمال — المعاملات المالية الجماعية')
            ->description('اختر العمال بمربعات الاختيار، ثم أنشئ معاملة مالية مستقلة لكل عامل محدّد.')
            ->query(fn (): Builder => Worker::query()
                ->whereHas('user', fn (Builder $query): Builder => $query->where('module_type', UserModuleType::CleaningWorker))
                ->with('user'))
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('first_name')->label('اسم العامل')->searchable()->sortable(),
                TextColumn::make('user.name')->label('اسم الحساب')->searchable(),
                TextColumn::make('user.phone')->label('رقم الهاتف')->placeholder('-'),
            ])
            ->toolbarActions([
                BulkAction::make('create_financial_transactions')
                    ->label('إنشاء معاملة مالية للمحدّدين')
                    ->icon('heroicon-o-banknotes')
                    ->modalHeading('معاملة مالية للعمال المحدّدين')
                    ->modalDescription('المبلغ المدخل يُطبّق على كل عامل على حدة، وليس إجمالي المجموعة. عند فشل أي عملية تُلغى المجموعة كاملة.')
                    ->form([
                        Select::make('type')
                            ->label('نوع المعاملة')
                            ->options([
                                'deposit' => 'إيداع',
                                'allowance_limit_update' => 'تحديث حد السماح',
                                'refund' => 'إعادة كامل الرصيد المتاح',
                            ])
                            ->required()->live(),
                        TextInput::make('amount')
                            ->label('المبلغ لكل عامل (ليرة سورية)')
                            ->numeric()
                            ->minValue(fn ($get): float => $get('type') === 'allowance_limit_update' ? 0 : 0.01)
                            ->required(fn ($get): bool => $get('type') !== 'refund')
                            ->visible(fn ($get): bool => $get('type') !== 'refund'),
                        Textarea::make('notes')->label('ملاحظات')->rows(3)->maxLength(1000),
                    ])
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, array $data): void {
                        $ids = $records->modelKeys();
                        $type = (string) ($data['type'] ?? '');
                        $amount = (float) ($data['amount'] ?? 0);
                        $notes = trim((string) ($data['notes'] ?? '')) ?: null;

                        if ($ids === [] || ! in_array($type, AdminCleaningTransactionService::TYPES, true)) {
                            throw ValidationException::withMessages(['data.type' => 'اختر العمال ونوع المعاملة الصحيح.']);
                        }

                        try {
                            DB::transaction(function () use ($ids, $type, $amount, $notes): void {
                                $service = app(AdminCleaningTransactionService::class);
                                foreach ($ids as $id) {
                                    $worker = $service->findWorker((int) $id);
                                    if ($type === 'refund') {
                                        $service->refundFullBalance($worker, $notes, auth()->id());
                                    } elseif ($type === 'allowance_limit_update') {
                                        $service->recordAllowanceLimitUpdate($worker, $amount, $notes, auth()->id());
                                    } else {
                                        $service->create($worker, $type, $amount, $notes, auth()->id());
                                    }
                                }
                            });
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages([
                                'data.amount' => 'فشلت معاملة أحد العمال، وأُلغيت المجموعة كاملة: '.$exception->getMessage(),
                            ]);
                        }

                        Notification::make()->title('تم إنشاء المعاملات المالية بنجاح')
                            ->body('عدد العمال: '.count($ids).'، معاملة مستقلة لكل عامل.')
                            ->success()->send();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([10, 25, 50])
            ->emptyStateHeading('لا يوجد عمال تنظيف');
    }
}
