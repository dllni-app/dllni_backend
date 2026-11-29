<?php

declare(strict_types=1);

namespace App\Notifications\Cleaning;

use Illuminate\Notifications\Notification;

final class SupervisorBookingAssignedNotification extends Notification
{
    public function __construct(private readonly int $bookingId) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'cleaning.supervisor.assigned',
            'title' => 'مهمة إشراف جديدة',
            'body' => 'تم إسناد طلب خدمات منزلية إليك. افتح طلباتك للاطلاع على التفاصيل.',
            'bookingId' => $this->bookingId,
            'action' => 'supervisor_assigned',
        ];
    }
}
