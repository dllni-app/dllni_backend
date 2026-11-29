<?php

declare(strict_types=1);

namespace Modules\Cleaning\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

final class CleaningV3WorkerOffersChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private readonly int $workerId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('cleaning-worker.'.$this->workerId)];
    }

    public function broadcastAs(): string
    {
        return 'CleaningV3WorkerOffersChanged';
    }

    public function broadcastWith(): array
    {
        return ['version' => 1];
    }
}
