<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;

final class WorkerComplianceState extends Model
{
    protected $table = 'worker_compliance_states';

    protected $primaryKey = 'worker_id';

    public $incrementing = false;

    protected $guarded = ['*'];

    protected $hidden = ['epoch', 'installation_hash', 'access_token_hash'];

    protected function casts(): array
    {
        return [
            'is_enrolled' => 'boolean',
            'revoked_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'last_contact_at' => 'datetime',
            'last_reported_location_services_enabled' => 'boolean',
        ];
    }
}
