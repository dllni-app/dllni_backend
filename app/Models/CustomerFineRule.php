<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CustomerFineRule extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['conditions' => 'array', 'active' => 'boolean', 'starts_at' => 'datetime'];
    }
}
