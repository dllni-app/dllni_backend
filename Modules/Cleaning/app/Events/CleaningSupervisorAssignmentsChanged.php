<?php

declare(strict_types=1);

namespace Modules\Cleaning\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Refresh hint only; clients re-read their currently authorized assignments. */
final class CleaningSupervisorAssignmentsChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private readonly int $supervisorUserId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('cleaning-supervisor.'.$this->supervisorUserId)];
    }

    public function broadcastAs(): string
    {
        return 'CleaningSupervisorAssignmentsChanged';
    }

    public function broadcastWith(): array
    {
        return ['version' => 1];
    }
}
