<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CleaningCustomerIncident extends Model
{
    protected $table = 'cleaning_customer_incidents';

    protected $fillable = [
        'booking_id', 'visit_key', 'customer_id', 'reporter_user_id',
        'reporter_role', 'categories', 'description',
    ];

    protected $casts = ['categories' => 'array'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(CleaningBooking::class, 'booking_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }
}
