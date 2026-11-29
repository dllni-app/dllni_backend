<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Cleaning\Http\Resources\CleaningSpecialServiceCatalogResource;
use Modules\Cleaning\Models\CleaningSpecialService;

final class CleaningSpecialServiceCatalogController
{
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'perPage' => 'sometimes|integer|min:1|max:100',
            'filter.isActive' => 'sometimes|boolean',
            'filter.search' => 'sometimes|string|max:255',
        ]);

        $query = CleaningSpecialService::query()->with([
            'category',
            'dirtinessRules',
            'dirtinessLevels' => fn ($levels) => $levels->where('is_active', true)->orderBy('sort_order'),
            'equipment' => fn ($equipment) => $equipment->where('is_active', true),
        ])->where('is_active', $request->boolean('filter.isActive', true));

        $search = trim((string) $request->input('filter.search', ''));
        if ($search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return CleaningSpecialServiceCatalogResource::collection(
            $query->orderBy('name')->orderBy('id')->paginate($request->integer('perPage', 100))
        );
    }
}
