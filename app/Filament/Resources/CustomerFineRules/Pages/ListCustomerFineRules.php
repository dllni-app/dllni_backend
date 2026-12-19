<?php

namespace App\Filament\Resources\CustomerFineRules\Pages;

use App\Filament\Resources\CustomerFineRules\CustomerFineRuleResource;
use Filament\Resources\Pages\ListRecords;

final class ListCustomerFineRules extends ListRecords
{
    protected static string $resource = CustomerFineRuleResource::class;
}
