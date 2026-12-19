<?php

declare(strict_types=1);

namespace App\Notifications;

use DevKandil\NotiFire\FcmMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class CustomerFineNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $fineId)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        $token = is_callable([$notifiable, 'routeNotificationForFcm']) ? $notifiable->routeNotificationForFcm(null) : null;
        return is_string($token) && $token !== '' ? ['database', 'fcm'] : ['database'];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        $data = $this->toArray($notifiable);
        return FcmMessage::create($data['title'], $data['message'])->data([
            'type' => $data['type'], 'fineId' => (string) $this->fineId, 'deep_link_target' => 'customer_fine',
        ]);
    }

    public function toArray(object $notifiable): array
    {
        $fine = DB::table('customer_fines')->where('id', $this->fineId)->where('user_id', $notifiable->id)->first();
        return ['type' => 'customer.fine.applied', 'title' => 'تم تسجيل غرامة',
            'message' => $fine ? 'أُضيفت غرامة بقيمة '.$fine->amount.' ل.س على الطلب رقم '.$fine->order_id.'. اضغط للاطلاع على السبب.' : 'تم تحديث حسابك.',
            'fineId' => $this->fineId, 'deep_link_target' => 'customer_fine'];
    }
}
