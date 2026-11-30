<?php

declare(strict_types=1);

namespace Tests\Unit\Cleaning;

use App\Notifications\Cleaning\SupervisorBookingAssignedNotification;
use Modules\Cleaning\Events\CleaningSupervisorAssignmentsChanged;
use Modules\Cleaning\Events\CleaningV3WorkerOffersChanged;
use PHPUnit\Framework\TestCase;

final class SupervisorAssignmentNotificationContractTest extends TestCase
{
    public function test_supervisor_invalidation_is_private_and_payload_free(): void
    {
        $event = new CleaningSupervisorAssignmentsChanged(17);
        self::assertSame('CleaningSupervisorAssignmentsChanged', $event->broadcastAs());
        self::assertSame('private-cleaning-supervisor.17', $event->broadcastOn()[0]->name);
        self::assertSame(['version' => 1], $event->broadcastWith());
    }

    public function test_worker_invalidation_does_not_expose_booking_data(): void
    {
        $event = new CleaningV3WorkerOffersChanged(31);
        self::assertSame('private-cleaning-worker.31', $event->broadcastOn()[0]->name);
        self::assertSame(['version' => 1], $event->broadcastWith());
    }

    public function test_assignment_notification_is_persistent_and_booking_scoped(): void
    {
        $notification = new SupervisorBookingAssignedNotification(42);
        $recipient = new \stdClass;
        self::assertSame(['database'], $notification->via($recipient));
        $data = $notification->toArray($recipient);
        self::assertSame(42, $data['bookingId']);
        self::assertSame('supervisor_assigned', $data['action']);
        self::assertArrayNotHasKey('customer', $data);
        self::assertArrayNotHasKey('address', $data);
    }
}
