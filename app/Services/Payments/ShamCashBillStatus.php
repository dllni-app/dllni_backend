<?php

declare(strict_types=1);

namespace App\Services\Payments;

enum ShamCashBillStatus: int
{
    case Pending = 1;
    case Refunded = 2;
    case Expired = 3;
    case Paid = 4;
    case PartiallyRefunded = 5;
}
