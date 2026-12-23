<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Models\Worker;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Modules\Cleaning\Services\CleaningWorkerBulkDebtSettlement;
use Throwable;

final class CleaningWorkerDebtSettlements extends Page
{
    use WithPagination;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;
    protected static ?int $navigationSort = 35;
    protected string $view = 'filament.cleaning-admin.pages.worker-debt-settlements';

    public string $search = '';
    public array $selected = [];
    #[Locked]
    public array $reviewed = [];

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::cleaning();
    }

    public static function getNavigationLabel(): string
    {
        return 'تسديد أرصدة العمال';
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        return CleaningWorkerResource::canViewAny() && WorkerResource::canViewAny();
    }

    private function authorizeWorker(Worker $worker): void
    {
        abort_unless(static::canAccess() && CleaningWorkerResource::canEdit($worker)
            && WorkerResource::canEdit($worker), 403);
    }

    private function query(bool $applySearch = true): Builder
    {
        abort_unless(static::canAccess(), 403);
        $search = trim($this->search);
        return CleaningWorkerBulkDebtSettlement::workers()->with(['user', 'deposit'])
            ->when($applySearch && $search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('first_name', 'like', '%'.$search.'%')
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%'))))
            ->orderBy('id');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function selectPage(): void
    {
        $workers = $this->query()->paginate(30)->getCollection();
        foreach ($workers as $worker) {
            $this->authorizeWorker($worker);
        }
        $this->selected = array_values(array_unique(array_merge($this->selected, $workers->pluck('id')->all())));
        $this->reviewed = [];
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->reviewed = [];
    }

    public function reviewSelection(): void
    {
        abort_unless(static::canAccess(), 403);
        $ids = array_values(array_unique($this->selected));
        if ($ids === [] || count($ids) > 100 || collect($ids)->contains(fn ($id) => ! ctype_digit((string) $id))) {
            $this->addError('selected', 'اختر من 1 إلى 100 عامل.');
            return;
        }
        $workers = $this->query(false)->whereKey($ids)->get();
        if ($workers->count() !== count($ids)) {
            $this->addError('selected', 'تغيرت قائمة الأرصدة. أعد الاختيار.');
            return;
        }
        foreach ($workers as $worker) {
            $this->authorizeWorker($worker);
        }
        $this->resetErrorBag();
        $this->reviewed = $workers->mapWithKeys(fn (Worker $worker) => [
            $worker->id => ['name' => $worker->user?->name ?? $worker->first_name, 'amount' => $worker->deposit->debt_balance],
        ])->all();
    }

    public function cancelReview(): void
    {
        $this->reviewed = [];
    }

    public function settleSelection(): void
    {
        abort_unless(static::canAccess() && $this->reviewed !== [], 403);
        $workers = $this->query(false)->whereKey(array_keys($this->reviewed))->get();
        foreach ($workers as $worker) {
            $this->authorizeWorker($worker);
        }
        try {
            $amounts = array_map(fn (array $row): string => $row['amount'], $this->reviewed);
            $count = app(CleaningWorkerBulkDebtSettlement::class)->settle($amounts, (int) auth()->id());
            $this->clearSelection();
            $this->resetPage();
            Notification::make()->title("تم تسديد أرصدة {$count} عامل")->success()->send();
        } catch (InvalidArgumentException $exception) {
            $this->reviewed = [];
            Notification::make()->title('تعذر التسديد')->body($exception->getMessage())->warning()->send();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('تعذر التسديد')->body('لم تُحفظ العملية. أعد المحاولة بعد المراجعة.')->danger()->send();
        }
    }

    public function getViewData(): array
    {
        return ['workers' => $this->query()->paginate(30)];
    }
}
