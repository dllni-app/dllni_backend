<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\RestaurantAdminReadinessFilter;
use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use App\Filament\Resources\Restaurants\RestaurantResource;

final class RestaurantAdminUrls
{
    public static function restaurantsIndex(?RestaurantAdminReadinessFilter $readiness = null): string
    {
        $url = RestaurantResource::getUrl('index');
        if ($readiness === null) {
            return $url;
        }

        return $url.'?'.http_build_query([
            'filters' => [
                'readiness' => ['value' => $readiness->value],
            ],
        ]);
    }

    public static function disputesOpenOrReview(): string
    {
        return RestaurantOrderDisputeResource::getUrl('index', ['tab' => 'attention']);
    }
}
