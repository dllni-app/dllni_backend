<?php

namespace App\Filament\Resources\CustomerFineAudits\Pages;

use App\Filament\Resources\CustomerFineAudits\CustomerFineAuditResource;
use Filament\Resources\Pages\ListRecords;

final class ListCustomerFineAudits extends ListRecords
{
    protected static string $resource = CustomerFineAuditResource::class;
}
