<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\Pages;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

final class ListDeliveryDisputes extends ListRecords
{
    protected static string $resource=DeliveryDisputeResource::class;
    public function getTitle():string{return 'نزاعات التوصيل';}

    public function getDefaultActiveTab(): string|int|null
    {
        $filters = request()->query('filters', []);
        return filled(data_get($filters, 'status.value')) || filled(data_get($filters, 'open_cases.value'))
            || filled(data_get($filters, 'resolution.value')) ? 'all' : 'inbox';
    }

    public function getTabs(): array
    {
        $tabs = [];
        foreach (['inbox' => 'تحتاج متابعة', 'open' => 'مفتوحة', 'under_review' => 'قيد المراجعة', 'history' => 'السجل', 'all' => 'الكل'] as $key => $label) {
            $tabs[$key] = Tab::make($label)->modifyQueryUsing(function (Builder $query) use ($key): Builder {
                if (filled(data_get($this->tableFilters, 'status.value')) || filled(data_get($this->tableFilters, 'open_cases.value'))
                    || filled(data_get($this->tableFilters, 'resolution.value'))) {
                    return $query;
                }
                return match ($key) {
                    'inbox' => $query->whereIn('status', ['open', 'under_review']),
                    'open', 'under_review' => $query->where('status', $key),
                    'history' => $query->whereNotIn('status', ['open', 'under_review']),
                    default => $query,
                };
            });
        }
        return $tabs;
    }
}
