<?php

namespace App\Filament\Resources\CustomerFines\Pages;

use App\Filament\Resources\CustomerFines\CustomerFineResource;
use Filament\Resources\Pages\ListRecords;

final class ListCustomerFines extends ListRecords
{
    protected static string $resource = CustomerFineResource::class;
}
